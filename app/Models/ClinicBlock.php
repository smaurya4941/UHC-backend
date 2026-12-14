<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A maintenance period [starts_on, ends_on). Released blocks no longer block anything. */
class ClinicBlock extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['emergency' => 'boolean', 'released_at' => 'datetime'];
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function scopeUnreleased($query)
    {
        return $query->whereNull('released_at');
    }
}
