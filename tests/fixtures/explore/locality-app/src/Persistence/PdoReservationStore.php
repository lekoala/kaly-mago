<?php

declare(strict_types=1);

namespace LocalityFixture\Persistence;

use LocalityFixture\Booking\Operations\Reservation;
use LocalityFixture\Booking\Operations\ReservationStore;

final class PdoReservationStore implements ReservationStore
{
    public function save(Reservation $reservation): void {}
}
