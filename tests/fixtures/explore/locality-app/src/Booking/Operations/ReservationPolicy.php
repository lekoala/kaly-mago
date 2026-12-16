<?php

declare(strict_types=1);

namespace LocalityFixture\Booking\Operations;

final class ReservationPolicy
{
    public function canSave(Reservation $reservation): bool
    {
        return $reservation->id !== '';
    }
}
