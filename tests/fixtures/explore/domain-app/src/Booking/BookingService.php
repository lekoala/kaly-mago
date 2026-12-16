<?php

declare(strict_types=1);

namespace Fixture\Booking;

use Fixture\Availability\AvailabilityService;
use Fixture\Notification\ReminderPlanner;

final class BookingService
{
    public function __construct(
        private readonly BookingRepository $bookings,
        private readonly AvailabilityService $availability,
        private readonly ReminderPlanner $reminders,
    ) {}

    public function hold(BookingRequest $request): BookingHold
    {
        return new BookingHold('hold-1', $request->window);
    }

    /**
     * Confirms a booking hold and schedules its reminder.
     */
    public function confirm(BookingHold $hold, BookingChannel $channel = BookingChannel::Online): Appointment|BookingRefusal
    {
        if (!$this->availability->isAvailable($hold->window)) {
            return BookingRefusal::SlotUnavailable;
        }

        $appointment = new Appointment('appointment-1', BookingStatus::Confirmed);
        $this->bookings->save($appointment);
        $this->reminders->planFor($appointment);

        return $appointment;
    }

    public function confirmRefusal(BookingRefusal $refusal): string
    {
        return $refusal->name;
    }

    public function cancel(Appointment $appointment): void {}

    private function validateRequest(BookingRequest $request): bool
    {
        return $request->customerId !== '';
    }
}
