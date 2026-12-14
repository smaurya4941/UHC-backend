<?php

namespace App\Http\Requests\Consultation;

use Illuminate\Foundation\Http\FormRequest;

/** POST /appointments/{reference}/meeting-link/extend. The upper bound is a setting, checked by the service. */
class ExtendMeetingLinkRequest extends FormRequest
{
    public function rules(): array
    {
        return ['minutes' => 'required|integer|min:1|max:1440'];
    }
}
