<?php

declare(strict_types=1);

namespace Fixture\Booking;

use Fixture\Metadata\Entity;
use Fixture\Shared\TimeWindow;

#[Entity]
final class BookingHold
{
    public function __construct(
        public readonly string $id,
        public readonly TimeWindow $window,
    ) {}
}
