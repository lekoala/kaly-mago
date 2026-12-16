<?php

declare(strict_types=1);

namespace Fixture\Booking;

enum BookingStatus
{
    case Pending;
    case Confirmed;
    case Cancelled;
}
