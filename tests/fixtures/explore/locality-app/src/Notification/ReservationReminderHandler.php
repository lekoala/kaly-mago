<?php

declare(strict_types=1);

namespace LocalityFixture\Notification;

use LocalityFixture\Booking\Operations\Reservation;

final class ReservationReminderHandler
{
    public function reserve(Reservation $reservation): void {}
}
