<?php

namespace App\Http\Requests\Rentals;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /admin/clinics and PATCH /admin/clinics/{id}. Only descriptive fields are allowed here.
 * Status, publication, price, facilities and photos have their own actions and are never read from this body.
 */
class ClinicRequest extends FormRequest
{
    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $clinic = $this->route('clinic');
        $req = $creating ? 'required' : 'sometimes';
        $floor = $this->input('floor_id', $clinic?->floor_id);

        return [
            'floor_id' => [$req, 'integer', 'exists:floors,id'],
            'room_number' => [$req, 'string', 'max:30', 'regex:/^[A-Za-z0-9][A-Za-z0-9 \-\/]*$/',
                // Unique within a building, not across the whole site (FR-CLN-004).
                Rule::unique('clinics', 'room_number')->where(fn ($q) => $q->where('building_id', \App\Models\Floor::whereKey($floor)->value('building_id') ?? 0))->ignore($clinic?->id)],
            'title' => [$req, 'string', 'min:3', 'max:150'],
            'area_sqft' => [$req, 'numeric', 'gt:0', 'max:999999.99'],
            'description' => ['nullable', 'string', 'max:5000'],
            'furnishing' => ['nullable', 'string', 'max:80'],
            'available_from' => ['nullable', 'date_format:Y-m-d'],
            'internal_notes' => ['nullable', 'string', 'max:5000'],
            'consultation_room_id' => ['nullable', 'integer', 'exists:consultation_rooms,id', Rule::unique('clinics', 'consultation_room_id')->ignore($clinic?->id)],
            // Stale-edit guard: the version the screen loaded (PATCH only).
            'version' => [$creating ? 'prohibited' : 'required', 'integer', 'min:1'],
        ];
    }
}
