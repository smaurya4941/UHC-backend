<?php

namespace App\Models;

use App\Enums\VisitStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A property tour. Not a consultation, and it reserves nothing. */
class RentalVisit extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['status' => VisitStatus::class, 'requested_at' => 'datetime', 'scheduled_at' => 'datetime'];
    }

    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(RentalEnquiry::class, 'enquiry_id');
    }

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }
}
