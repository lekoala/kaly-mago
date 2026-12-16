<?php

declare(strict_types=1);

namespace Fixture\Shared;

use function strlen;

/**
 * Creates a normalized booking window.
 */
function booking_window(\DateTimeImmutable $startsAt, \DateTimeImmutable $endsAt): TimeWindow
{
    return new TimeWindow($startsAt, $endsAt);
}
