<?php

namespace App\Http\Requests;

use App\Support\Settings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DoctorMutationRequest extends FormRequest
{
    public function rules(): array
    {
        $rules = match ($this->route('action')) {
            'edit' => [
                'legal_name' => 'sometimes|required|string|max:200', 'registration_number' => 'sometimes|required|string|max:100', 'council' => 'sometimes|required|string|max:120',
                'qualifications' => 'sometimes|required|string|max:2000', 'biography' => 'sometimes|required|string|max:4000', 'experience_years' => 'sometimes|integer|min:0|max:100',
                'languages' => 'sometimes|array|max:30', 'languages.*' => 'distinct|integer|exists:languages,id',
                'services' => 'sometimes|array|max:2', 'services.*' => 'array:mode,fee_minor,duration_minutes,enabled', 'services.*.mode' => 'required|distinct|in:online,in_clinic',
                'services.*.fee_minor' => 'required|integer|min:0|max:2147483647', 'services.*.duration_minutes' => ['required', 'integer', Rule::in(Settings::get('doctor.durations'))], 'services.*.enabled' => 'required|boolean',
            ],
            'upload' => ['kind' => 'required|in:registration,qualification,photo', 'file' => 'required|file|max:5120|mimetypes:application/pdf,image/jpeg,image/png'],
            'location' => ['consultation_room_id' => 'present|nullable|exists:consultation_rooms,id,active,1'],
            'specializations' => ['specializations' => 'present|array|max:30', 'specializations.*' => 'integer|distinct|exists:specializations,id,active,1'],
            'reject','revoke','unpublish' => ['reason' => 'required|string|max:500'],
            'schedule' => [
                'date' => 'nullable|date_format:Y-m-d', 'weekday' => 'required_without:date|prohibits:date|integer|between:1,7', 'reason' => 'nullable|string|max:255',
                'remove_exception' => 'sometimes|boolean', 'intervals' => 'present|array|max:100', 'intervals.*' => 'array:starts_at,ends_at,allows_online,allows_in_clinic',
                'intervals.*.starts_at' => 'required|date_format:H:i', 'intervals.*.ends_at' => 'required|date_format:H:i',
                'intervals.*.allows_online' => 'required|boolean', 'intervals.*.allows_in_clinic' => 'required|boolean',
            ],
            default => [],
        };

        return ['version' => 'required|integer|min:1', ...$rules];
    }
}
