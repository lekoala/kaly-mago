<?php

declare(strict_types=1);

namespace Fixture\Booking;

enum BookingChannel
{
    case Online;
    case Staff;
    case Import;
}
