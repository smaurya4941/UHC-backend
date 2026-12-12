<?php

namespace App\Services\Doctors;

use App\Exceptions\ApiException;
use App\Models\Specialization;
use App\Support\Audit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SaveSpecialization
{
    public function run(?Specialization $record, array $data): Specialization
    {
        try {
            return DB::transaction(function () use ($record, $data) {
                $s = $record ? Specialization::lockForUpdate()->findOrFail($record->id) : new Specialization;
                $s->fill($data);
                $s->slug = Str::slug($data['name']) ?: 'specialization-'.substr(hash('sha256', $data['name']), 0, 10);
                $s->save();
                if (! $s->active) {
                    $affected = $s->doctors()->whereNotNull('published_at')
                        ->whereDoesntHave('specializations', fn ($q) => $q->where('active', true))
                        ->orderBy('doctor_profiles.id')->lockForUpdate()->get();
                    foreach ($affected as $doctor) {
                        $doctor->published_at = null;
                        $doctor->version++;
                        $doctor->save();
                        Audit::record('doctor.unpublish', $doctor, ['published' => true], ['published' => false], 'Last active specialization disabled.');
                    }
                }
                Audit::record('specialization.saved', $s, after: $data);

                return $s;
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw new ApiException(409, 'DUPLICATE_SPECIALIZATION', 'Specialization already exists.');
        }
    }
}
