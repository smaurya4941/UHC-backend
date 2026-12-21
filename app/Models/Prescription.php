<?php

namespace App\Models;

use App\Enums\DocumentScanStatus;
use App\Enums\PrescriptionFormat;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of a prescription: an uploaded file or a prescription written in the app (`format`).
 * Versions are never overwritten or deleted (FR-RX). Written content is clinical and stored encrypted.
 */
class Prescription extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['storage_key', 'content'];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'format' => PrescriptionFormat::class,
            'content' => 'encrypted:array',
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

    public function isWritten(): bool
    {
        return $this->format === PrescriptionFormat::Written;
    }

    public function extension(): string
    {
        return ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'][$this->mime] ?? 'bin';
    }
}
