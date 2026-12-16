<?php

declare(strict_types=1);

namespace Fixture\Availability;

use Fixture\Shared\TimeWindow;

final class AvailabilityService
{
    public function isAvailable(TimeWindow $window): bool
    {
        return true;
    }
}
