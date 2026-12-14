<?php

namespace App\Http\Requests\Consultation;

use Illuminate\Foundation\Http\FormRequest;

/** POST /appointments/{reference}/prescriptions (multipart). Type and size are checked from the bytes by the service. */
class UploadPrescriptionRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'file' => 'required|file',
            'correction_reason' => 'nullable|string|max:500',
        ];
    }
}
