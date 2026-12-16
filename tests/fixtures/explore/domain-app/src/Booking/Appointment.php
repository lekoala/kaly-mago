<?php

declare(strict_types=1);

namespace Fixture\Booking;

use Fixture\Metadata\Domain;
use Fixture\Metadata\Entity;

#[Domain('booking')]
#[Entity]
final class Appointment
{
    public function __construct(
        public readonly string $id,
        public readonly BookingStatus $status,
    ) {}
}
