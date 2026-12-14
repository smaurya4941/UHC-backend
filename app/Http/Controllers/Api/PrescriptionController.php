<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Requests\Consultation\UploadPrescriptionRequest;
use App\Models\Appointment;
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

    public function store(UploadPrescriptionRequest $r, string $reference): JsonResponse
    {
        $a = $this->lookup->forUser($r->user(), $reference);
        $p = $this->prescriptions->upload($r->user(), $a, $r->file('file'), $r->validated('correction_reason'));

        return response()->json(['data' => $this->shape($p->load('uploader'))], 201);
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

    /** @return array<string, mixed> */
    private function shape(Prescription $p): array
    {
        return [
            'id' => (string) $p->id, 'version' => $p->version, 'mime' => $p->mime, 'size_bytes' => $p->size_bytes,
            'superseded' => $p->superseded_at !== null, 'correction_reason' => $p->correction_reason,
            'uploaded_by' => $p->uploader?->name, 'uploaded_at' => $p->created_at->toIso8601String(),
        ];
    }
}
