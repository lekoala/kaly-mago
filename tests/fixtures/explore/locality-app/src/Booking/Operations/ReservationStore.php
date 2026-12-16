<?php

declare(strict_types=1);

namespace LocalityFixture\Booking\Operations;

interface ReservationStore
{
    public function save(Reservation $reservation): void;
}
