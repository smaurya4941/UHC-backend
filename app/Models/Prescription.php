<?php

namespace App\Models;

use App\Enums\DocumentScanStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One uploaded version of a prescription. Versions are never overwritten or deleted (FR-RX). */
class Prescription extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['storage_key'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'size_bytes' => 'integer',
            'scan_status' => DocumentScanStatus::class,
            'superseded_at' => 'datetime',
        ];
    }

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function extension(): string
    {
        return ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'][$this->mime] ?? 'bin';
    }
}
