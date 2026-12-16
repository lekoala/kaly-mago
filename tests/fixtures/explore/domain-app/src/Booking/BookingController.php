<?php

declare(strict_types=1);

namespace Fixture\Booking;

final class BookingController
{
    public function __construct(
        private readonly BookingService $booking,
    ) {}

    public function start(): string
    {
        return $this->render('booking/start.php');
    }

    public function confirm(BookingHold $hold): string
    {
        $this->booking->confirm($hold);

        return $this->render('booking/confirmation.html.twig');
    }

    private function render(string $template): string
    {
        return $template;
    }
}
