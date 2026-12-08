<?php

namespace App\Models;

use App\Enums\DocumentScanStatus;
use Illuminate\Database\Eloquent\Model;

class DoctorDocument extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['scan_status' => DocumentScanStatus::class];
    }
}
