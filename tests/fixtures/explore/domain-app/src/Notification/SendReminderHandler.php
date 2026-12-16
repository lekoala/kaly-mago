<?php

declare(strict_types=1);

namespace Fixture\Notification;

use Fixture\Booking\Appointment;

final class SendReminderHandler
{
    public function __construct(
        private readonly ReminderPlanner $reminders,
    ) {}

    public function __invoke(Appointment $appointment): void
    {
        $this->reminders->planFor($appointment);
    }
}
