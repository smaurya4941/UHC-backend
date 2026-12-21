<?php

namespace App\Models;

use App\Enums\ContactMessageStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A contact-us message from a visitor (patient, doctor or anyone). Contact details stay out of the audit log. */
class ContactMessage extends Model
{
    public const TOPICS = ['general', 'appointment', 'doctor_joining', 'clinic_rental', 'feedback', 'other'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => ContactMessageStatus::class,
            'consent_at' => 'datetime',
            'handled_at' => 'datetime',
        ];
    }

    /** Idempotent replays look the message up by its public reference. */
    public function getRouteKeyName(): string
    {
        return 'reference';
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(User::class, 'handled_by');
    }
}
