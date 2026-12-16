<?php

declare(strict_types=1);

namespace Fixture\Booking;

enum BookingRefusal
{
    case SlotUnavailable;
    case CustomerBlacklisted;
    case HoldExpired;
    case InvalidState;
}
