<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Specialization extends Model
{
    public function doctors()
    {
        return $this->belongsToMany(DoctorProfile::class, 'doctor_specializations', 'specialization_id', 'doctor_id');
    }

    protected $guarded = ['id'];
}
