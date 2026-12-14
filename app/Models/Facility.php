<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Reusable amenity (master data). Adding one needs no code (FR-CLN-006). */
class Facility extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
