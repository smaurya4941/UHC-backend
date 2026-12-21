<?php

namespace App\Http\Requests\Contact;

use App\Models\ContactMessage;
use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** POST /contact-messages (guest). Email or phone is needed so the team can reply. */
class ContactMessageRequest extends FormRequest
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
        return [
            'name' => 'required|string|min:2|max:150',
            'email' => 'nullable|required_without:phone|email|max:254',
            'phone' => ['nullable', 'required_without:email', 'string', 'regex:'.Phone::PATTERN],
            'topic' => ['required', Rule::in(ContactMessage::TOPICS)],
            'subject' => 'nullable|string|max:150',
            'message' => 'required|string|min:10|max:3000',
            'consent' => 'accepted',
            'consent_version' => 'required|string|max:40',
            // Honeypot: hidden from people; bots that fill it are told it worked and nothing is stored.
            'website' => 'nullable|string|max:200',
        ];
    }

    public function messages(): array
    {
        return [
            'consent.accepted' => 'Please agree to be contacted about your message.',
            'phone.regex' => 'Enter a valid Indian mobile number.',
            'email.required_without' => 'Give an email address or a mobile number so we can reply.',
            'phone.required_without' => 'Give a mobile number or an email address so we can reply.',
            'message.min' => 'Please write at least a sentence (10 characters).',
        ];
    }
}
