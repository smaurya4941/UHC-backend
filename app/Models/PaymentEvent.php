<?php

namespace App\Models;

use App\Enums\PaymentEventType;
use App\Enums\PaymentMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Append-only payment ledger row (FR-PAY). Corrections are new events that reference the receipt. */
class PaymentEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'type' => PaymentEventType::class,
            'method' => PaymentMethod::class,
            'amount_minor' => 'integer',
            'received_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Payment events are append-only.'));
        static::deleting(fn () => throw new LogicException('Payment events are append-only.'));
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function isOnline(): bool
    {
        return $this->method === PaymentMethod::Razorpay;
    }

    /** Null for online payments: the gateway recorded them, not a staff member. */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
