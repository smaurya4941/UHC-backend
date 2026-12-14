<?php

namespace App\Services\Consultation;

use App\Enums\DocumentScanStatus;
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
 * Prescriptions (FR-RX). Clinical content: only the owning patient and the assigned doctor may read it;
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
            return DB::transaction(function () use ($actor, $appointment, $mime, $raw, $key, $disk, $correctionReason, &$written) {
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
                $disk->put($key, $raw);
                $written = true;
                $now = now();
                $current?->forceFill(['superseded_at' => $now])->save();
                $p = Prescription::create([
                    'appointment_id' => $a->id, 'version' => ($current->version ?? 0) + 1, 'storage_key' => $key, 'mime' => $mime,
                    'size_bytes' => strlen($raw), 'sha256' => hash('sha256', $raw), 'scan_status' => DocumentScanStatus::Pending->value,
                    'correction_reason' => $reason, 'uploaded_by' => $actor->id,
                ]);
                // No file name, no content, no reason text in the audit row.
                Audit::record('prescription.uploaded', $a, null, ['version' => $p->version, 'reference' => $a->reference, 'mime' => $mime], null, $actor->id);
                NotificationIntents::add($current ? 'prescription.corrected' : 'prescription.uploaded', [$a->patient->user_id], $a, null, $actor->id);

                return $p;
            });
        } catch (Throwable $e) {
            if ($written) {
                $disk->delete($key);
            }
            throw $e;
        }
    }

    /** Streams from the private disk; the caller sends it as an attachment. Every download is audited. */
    public function download(User $actor, Appointment $a, Prescription $p): string
    {
        $disk = Storage::disk('local');
        if (! $disk->exists($p->storage_key)) {
            throw new ApiException(404, 'NOT_FOUND', 'File not found.');
        }
        Audit::record('prescription.downloaded', $a, null, ['version' => $p->version, 'reference' => $a->reference], null, $actor->id);

        return $disk->path($p->storage_key);
    }
}
