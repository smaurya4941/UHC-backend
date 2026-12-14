<?php

namespace App\Enums;

/** Stored reservation status. A stored `active` hold past expires_at is NOT effective (see ClinicReservation::isEffective). */
enum ReservationStatus: string
{
    case Active = 'active';
    case Converted = 'converted';
    case Released = 'released';
    case Expired = 'expired';
}
