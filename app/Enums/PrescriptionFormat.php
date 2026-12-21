<?php

namespace App\Enums;

/** How a prescription version was issued: an uploaded file, or written by the doctor in the app (21 Dec 2026). */
enum PrescriptionFormat: string
{
    case File = 'file';
    case Written = 'written';
}
