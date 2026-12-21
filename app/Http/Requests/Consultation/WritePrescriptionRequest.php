<?php

namespace App\Http\Requests\Consultation;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /appointments/{reference}/prescriptions/written (JSON). Who may write and when is checked by the service
 * under the appointment lock; this only shapes the clinical content. At least one medicine or some advice is required.
 */
class WritePrescriptionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'complaints' => 'nullable|string|max:1000',
            'diagnosis' => 'nullable|string|max:1000',
            'medicines' => 'present|array|max:30',
            'medicines.*' => 'array:name,dosage,frequency,duration,instructions',
            'medicines.*.name' => 'required|string|max:200',
            'medicines.*.dosage' => 'nullable|string|max:100',
            'medicines.*.frequency' => 'nullable|string|max:100',
            'medicines.*.duration' => 'nullable|string|max:100',
            'medicines.*.instructions' => 'nullable|string|max:300',
            'investigations' => 'nullable|string|max:1000',
            'advice' => 'required_without:medicines.0|nullable|string|max:2000',
            'follow_up' => 'nullable|string|max:300',
            'correction_reason' => 'nullable|string|max:500',
        ];
    }

    public function messages(): array
    {
        return ['advice.required_without' => 'Add at least one medicine or some advice.'];
    }
}
