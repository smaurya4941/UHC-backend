<?php

namespace App\Http\Requests\Consultation;

use Illuminate\Foundation\Http\FormRequest;

/** PUT /appointments/{reference}/meeting-link. The host allowlist is checked by ManageMeetingLink (it is a setting). */
class SetMeetingLinkRequest extends FormRequest
{
    public function rules(): array
    {
        return ['url' => 'required|string|max:500'];
    }
}
