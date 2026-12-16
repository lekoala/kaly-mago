<?php

declare(strict_types=1);

namespace Fixture\Booking;

use Fixture\Metadata\ValueObject;
use Fixture\Shared\TimeWindow;

#[ValueObject]
final readonly class BookingRequest
{
    public function __construct(
        public string $customerId,
        public TimeWindow $window,
        public BookingChannel $channel,
    ) {}
}
