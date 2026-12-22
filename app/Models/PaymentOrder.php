<?php

namespace App\Models;

use App\Enums\PaymentOrderStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One Razorpay order: the gateway's side of an online payment for an appointment. The money itself is
 * recorded in the appointment's ledger (payment_events) once Razorpay confirms the payment is captured.
 */
class PaymentOrder extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'status' => PaymentOrderStatus::class,
            'amount_minor' => 'integer',
            'failed_attempts' => 'integer',
            'duplicate' => 'boolean',
            'paid_at' => 'datetime',
        ];
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }
}
