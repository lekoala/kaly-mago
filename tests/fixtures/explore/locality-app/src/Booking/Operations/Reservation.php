<?php

declare(strict_types=1);

namespace LocalityFixture\Booking\Operations;

final class Reservation
{
    public function __construct(
        public readonly string $id,
    ) {}
}
