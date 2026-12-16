<?php

declare(strict_types=1);

namespace LocalityFixture\Billing;

use LocalityFixture\Booking\Operations\Reservation;

final class ReservationInvoice
{
    public function invoice(Reservation $reservation): string
    {
        return $reservation->id;
    }
}
