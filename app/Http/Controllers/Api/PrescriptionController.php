<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Requests\Consultation\UploadPrescriptionRequest;
use App\Http\Requests\Consultation\WritePrescriptionRequest;
use App\Models\Appointment;
use App\Models\PatientProfile;
use App\Models\Prescription;
use App\Services\Appointments\AppointmentLookup;
use App\Services\Consultation\ManagePrescriptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** Prescriptions (Phase 8): only the owning patient and the assigned doctor; never reception or admin. */
class PrescriptionController
{
    public function __construct(private AppointmentLookup $lookup, private ManagePrescriptions $prescriptions) {}

    public function index(Request $r, string $reference): JsonResponse
    {
        $a = $this->lookup->forUser($r->user(), $reference);
        $this->assertMayRead($r, $a);
        $a->load('prescriptions.uploader');

        return response()->json(['data' => $a->prescriptions->map(fn (Prescription $p) => $this->shape($p))->reverse()->values()])
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * GET /prescriptions (UI-PAT-006): the signed-in patient's prescriptions on every appointment of theirs,
     * grouped by appointment, newest appointment first. Metadata only; files go through the audited download.
     */
    public function mine(Request $r): JsonResponse
    {
        $r->validate(['page' => 'integer|min:1', 'per_page' => 'integer|between:1,50']);
        $patientId = PatientProfile::where('user_id', $r->user()->id)->value('id') ?? 0;
        $page = Appointment::with(['doctor', 'prescriptions.uploader'])
            ->where('patient_id', $patientId)
            ->whereHas('prescriptions')
            ->orderByDesc('starts_at')->orderByDesc('id')
            ->paginate($r->integer('per_page', 20));

        return response()->json([
            'data' => collect($page->items())->map(fn (Appointment $a) => [
                'appointment' => [
                    'reference' => $a->reference, 'starts_at' => $a->starts_at->toIso8601String(), 'mode' => $a->mode,
                    'doctor' => ['slug' => $a->doctor->slug, 'name' => $a->doctor->legal_name],
                ],
                'versions' => $a->prescriptions->map(fn (Prescription $p) => $this->shape($p))->reverse()->values(),
            ]),
            'meta' => ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(UploadPrescriptionRequest $r, string $reference): JsonResponse
    {
        $a = $this->lookup->forUser($r->user(), $reference);
        $p = $this->prescriptions->upload($r->user(), $a, $r->file('file'), $r->validated('correction_reason'));

        return response()->json(['data' => $this->shape($p->load('uploader'))], 201);
    }

    /** POST /appointments/{reference}/prescriptions/written: the assigned doctor writes the prescription in the app. */
    public function write(WritePrescriptionRequest $r, string $reference): JsonResponse
    {
        $a = $this->lookup->forUser($r->user(), $reference);
        $p = $this->prescriptions->write($r->user(), $a, $r->validated());

        return response()->json(['data' => $this->shape($p->load('uploader'))], 201)->header('Cache-Control', 'no-store, private');
    }

    public function download(Request $r, int $id): BinaryFileResponse
    {
        $p = Prescription::find($id);
        // Anyone who may not read it gets the same 404 as a missing file: no existence leak.
        $a = $p ? Appointment::with(['doctor', 'patient.user'])->find($p->appointment_id) : null;
        if (! $p || ! $a || ! $this->prescriptions->mayRead($r->user(), $a)) {
            throw new ApiException(404, 'NOT_FOUND', 'File not found.');
        }
        $path = $this->prescriptions->download($r->user(), $a, $p);
        $name = 'prescription-'.$a->reference.'-v'.$p->version.'.'.$p->extension();

        return response()->download($path, $name, [
            'Content-Type' => 'application/octet-stream', // attachment only: never rendered in the browser
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function assertMayRead(Request $r, Appointment $a): void
    {
        if (! $this->prescriptions->mayRead($r->user(), $a)) {
            throw new ApiException(403, 'FORBIDDEN', 'Prescriptions are visible only to the patient and their doctor.');
        }
    }

    /**
     * Only ever sent to the owning patient and the assigned doctor. Written versions carry their content
     * (the clinical text the doctor wrote); file versions carry the file metadata and are downloaded separately.
     *
     * @return array<string, mixed>
     */
    private function shape(Prescription $p): array
    {
        return [
            'id' => (string) $p->id, 'version' => $p->version, 'format' => $p->format->value,
            'mime' => $p->mime, 'size_bytes' => $p->size_bytes, 'content' => $p->isWritten() ? $p->content : null,
            'superseded' => $p->superseded_at !== null, 'correction_reason' => $p->correction_reason,
            'uploaded_by' => $p->uploader?->name, 'uploaded_at' => $p->created_at->toIso8601String(),
        ];
    }
}
