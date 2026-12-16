<?php

declare(strict_types=1);

namespace Fixture\Notification;

use Fixture\Booking\Appointment;
use Fixture\Metadata\Discover;
use Fixture\Metadata\Domain;

#[Domain('notification')]
final class ReminderPlanner
{
    #[Discover('booking:confirm', 'booking:import')]
    public function planFor(Appointment $appointment): void {}
}
