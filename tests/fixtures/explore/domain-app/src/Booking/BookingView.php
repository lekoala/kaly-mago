<?php

declare(strict_types=1);

namespace Fixture\Booking;

final class BookingView
{
    public string $template {
        get => 'booking/confirmation.html.twig';
    }

    public string $label {
        get => BookingService::class;
    }
}
