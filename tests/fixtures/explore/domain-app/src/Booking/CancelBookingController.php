<?php

declare(strict_types=1);

namespace Fixture\Booking;

final class CancelBookingController
{
    public function __construct(
        private readonly BookingService $bookings,
    ) {}

    public function __invoke(Appointment $appointment): void
    {
        $this->bookings->cancel($appointment);
    }

    public function __toString(): string
    {
        return 'cancel-booking';
    }
}
