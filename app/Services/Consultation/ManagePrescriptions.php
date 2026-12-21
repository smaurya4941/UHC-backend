<?php

namespace App\Services\Consultation;

use App\Enums\DocumentScanStatus;
use App\Enums\PrescriptionFormat;
use App\Exceptions\ApiException;
use App\Models\Appointment;
use App\Models\DoctorProfile;
use App\Models\Prescription;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use App\Services\Notifications\NotificationIntents;
use App\Support\Audit;
use App\Support\Settings;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Prescriptions (FR-RX): an uploaded file or a prescription written in the app. Clinical content: only the owning patient and the assigned doctor may read it;
 * reception and admin never can (RULE-SEC-02). Versions are append-only. There is no malware scanner in V1
 * (P4-17), so the substitute is strictness: PDF/JPEG/PNG only, type read from the bytes, size cap,
 * random private file name, and never rendered inline.
 */
class ManagePrescriptions
{
    private const TYPES = [
        'application/pdf' => ['pdf', '%PDF-'],
        'image/jpeg' => ['jpg', "\xFF\xD8\xFF"],
        'image/png' => ['png', "\x89PNG\r\n\x1A\n"],
    ];

    public function __construct(private AppointmentPolicy $policy) {}

    public function mayRead(User $user, Appointment $a): bool
    {
        return $this->policy->isOwner($user, $a) || $this->policy->isAssignedDoctor($user, $a);
    }

    /** @return array{0: string, 1: string} sniffed MIME type and the file bytes */
    private function inspect(UploadedFile $file): array
    {
        $bad = fn (string $m) => new ApiException(422, 'INVALID_FILE', $m, ['file' => [$m]]);
        $maxKb = (int) Settings::get('prescription.max_upload_kb');
        if (! $file->isValid() || $file->getSize() === 0 || $file->getSize() > $maxKb * 1024) {
            throw $bad('Upload a PDF, JPEG or PNG file up to '.round($maxKb / 1024, 1).' MB.');
        }
        $raw = (string) file_get_contents($file->getRealPath());
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($raw);
        if (! isset(self::TYPES[$mime]) || ! str_starts_with($raw, self::TYPES[$mime][1])) {
            throw $bad('Only PDF, JPEG or PNG files are accepted.');
        }
        if ($mime === 'application/pdf' && ! str_contains(substr($raw, -2048), '%%EOF')) {
            throw $bad('That PDF looks damaged. Please export it again.');
        }

        return [$mime, $raw];
    }

    public function upload(User $actor, Appointment $appointment, UploadedFile $file, ?string $correctionReason): Prescription
    {
        [$mime, $raw] = $this->inspect($file);
        $key = 'prescriptions/'.Str::uuid()->toString().'.'.self::TYPES[$mime][0];
        $disk = Storage::disk('local');
        $written = false;

        try {
            return $this->addVersion($actor, $appointment, $correctionReason, 'prescription.uploaded', ['mime' => $mime],
                function () use ($disk, $key, $raw, $mime, &$written) {
                    $disk->put($key, $raw);
                    $written = true;

                    return [
                        'format' => PrescriptionFormat::File->value, 'storage_key' => $key, 'mime' => $mime, 'size_bytes' => strlen($raw),
                        'sha256' => hash('sha256', $raw), 'scan_status' => DocumentScanStatus::Pending->value,
                    ];
                });
        } catch (Throwable $e) {
            if ($written) {
                $disk->delete($key);
            }
            throw $e;
        }
    }

    /**
     * A prescription written in the app. The doctor's and patient's identity details are copied in at issue time,
     * so the record keeps showing what was true when it was issued (a prescription is a dated clinical document).
     *
     * @param  array<string, mixed>  $input  validated by WritePrescriptionRequest
     */
    public function write(User $actor, Appointment $appointment, array $input): Prescription
    {
        $text = fn (string $key): ?string => isset($input[$key]) && trim((string) $input[$key]) !== '' ? trim((string) $input[$key]) : null;
        $medicines = collect($input['medicines'] ?? [])->map(fn (array $m) => [
            'name' => trim((string) $m['name']),
            ...collect(['dosage', 'frequency', 'duration', 'instructions'])
                ->mapWithKeys(fn ($k) => [$k => isset($m[$k]) && trim((string) $m[$k]) !== '' ? trim((string) $m[$k]) : null])->all(),
        ])->values()->all();
        if ($medicines === [] && $text('advice') === null) {
            throw new ApiException(422, 'VALIDATION_FAILED', 'Add at least one medicine or some advice.', ['advice' => ['Add at least one medicine or some advice.']]);
        }

        return $this->addVersion($actor, $appointment, $input['correction_reason'] ?? null, 'prescription.written', [],
            function (Appointment $a, DoctorProfile $doctor) use ($text, $medicines) {
                $doctor->loadMissing('specializations');
                $patient = $a->patient->loadMissing('user');
                $dob = $patient->date_of_birth;

                return [
                    'format' => PrescriptionFormat::Written->value,
                    'content' => [
                        'doctor' => [
                            'name' => $doctor->legal_name, 'qualifications' => $doctor->qualifications,
                            'registration_number' => $doctor->registration_number, 'council' => $doctor->council,
                            'specializations' => $doctor->specializations->where('active', true)->pluck('name')->values()->all(),
                        ],
                        'patient' => [
                            'name' => $patient->displayName(),
                            'age' => $dob ? (int) $dob->diffInYears(now(), true) : null,
                            'gender' => $patient->gender?->value,
                        ],
                        'complaints' => $text('complaints'),
                        'diagnosis' => $text('diagnosis'),
                        'medicines' => $medicines,
                        'investigations' => $text('investigations'),
                        'advice' => $text('advice'),
                        'follow_up' => $text('follow_up'),
                    ],
                ];
            });
    }

    /**
     * Appends the next version under the doctor and appointment locks (lock order: doctor → appointment), marks the
     * previous one superseded, audits it (never the clinical content) and notifies the patient.
     *
     * @param  array<string, mixed>  $auditExtra
     * @param  callable(Appointment, DoctorProfile): array<string, mixed>  $attributes  runs inside the transaction
     */
    private function addVersion(User $actor, Appointment $appointment, ?string $correctionReason, string $auditAction, array $auditExtra, callable $attributes): Prescription
    {
        return DB::transaction(function () use ($actor, $appointment, $correctionReason, $auditAction, $auditExtra, $attributes) {
            $doctor = DoctorProfile::whereKey($appointment->doctor_id)->lockForUpdate()->firstOrFail();
            $a = Appointment::with('patient')->whereKey($appointment->id)->lockForUpdate()->firstOrFail();
            $a->setRelation('doctor', $doctor);
            if ($code = $this->policy->block($actor, $a, 'upload_prescription', CarbonImmutable::now())) {
                throw new ApiException(AppointmentPolicy::status($code), $code, AppointmentPolicy::message($code));
            }
            $current = Prescription::where('appointment_id', $a->id)->orderByDesc('version')->first();
            $reason = $correctionReason !== null && trim($correctionReason) !== '' ? trim($correctionReason) : null;
            if ($current && $reason === null) {
                throw new ApiException(422, 'CORRECTION_REASON_REQUIRED', 'Explain what changed in this corrected version.', ['correction_reason' => ['Explain what changed.']]);
            }
            $fields = $attributes($a, $doctor);
            $current?->forceFill(['superseded_at' => now()])->save();
            $p = Prescription::create([
                ...$fields, 'appointment_id' => $a->id, 'version' => ($current->version ?? 0) + 1,
                'correction_reason' => $reason, 'uploaded_by' => $actor->id,
            ]);
            // No file name, no clinical content, no reason text in the audit row.
            Audit::record($auditAction, $a, null, ['version' => $p->version, 'reference' => $a->reference, ...$auditExtra], null, $actor->id);
            NotificationIntents::add($current ? 'prescription.corrected' : 'prescription.uploaded', [$a->patient->user_id], $a, null, $actor->id);

            return $p;
        });
    }

    /** Streams from the private disk; the caller sends it as an attachment. Every download is audited. */
    public function download(User $actor, Appointment $a, Prescription $p): string
    {
        if ($p->isWritten()) {
            throw new ApiException(409, 'NOT_A_FILE', 'This prescription was written online. Open it to view or print it.');
        }
        $disk = Storage::disk('local');
        if (! $disk->exists($p->storage_key)) {
            throw new ApiException(404, 'NOT_FOUND', 'File not found.');
        }
        Audit::record('prescription.downloaded', $a, null, ['version' => $p->version, 'reference' => $a->reference], null, $actor->id);

        return $disk->path($p->storage_key);
    }
}
