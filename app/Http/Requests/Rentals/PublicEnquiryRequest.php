<?php

namespace App\Http\Requests\Rentals;

use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;

/** POST /rental-enquiries (guest, FR-ENQ-001…004). No documents, no identity proof: contact details and consent only. */
class PublicEnquiryRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge([
            'phone' => Phone::normalize($this->input('phone')),
            'email' => is_string($this->input('email')) ? (mb_strtolower(trim($this->input('email'))) ?: null) : $this->input('email'),
        ]);
    }

    public function rules(): array
    {
        $today = now(config('uhc.business_timezone'))->toDateString();

        return [
            'name' => 'required|string|min:2|max:150',
            'phone' => ['required', 'string', 'regex:'.Phone::PATTERN],
            'email' => 'nullable|email|max:254',
            'specialty' => 'required|string|min:2|max:150',
            'clinic_id' => 'nullable|integer|min:1',
            'requirements' => 'nullable|string|max:2000',
            'budget_minor' => 'nullable|integer|min:0|max:100000000000',
            'move_in' => 'nullable|date_format:Y-m-d|after_or_equal:'.$today,
            'preferred_visit' => 'nullable|date|after:now',
            'consent' => 'accepted',
            'consent_version' => 'required|string|max:40',
            // Honeypot: real people never see or fill this field (FR-ENQ-014). Bots do; they are told it worked.
            'website' => 'nullable|string|max:200',
        ];
    }

    public function messages(): array
    {
        return ['consent.accepted' => 'Please agree to be contacted about your enquiry.', 'phone.regex' => 'Enter a valid Indian mobile number.'];
    }
}
