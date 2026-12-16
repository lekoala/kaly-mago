<?php

declare(strict_types=1);

namespace Fixture\Shared;

use Fixture\Metadata\Discover;
use Fixture\Metadata\ValueObject;

#[Discover('booking', 'availability')]
#[ValueObject]
final readonly class TimeWindow
{
    public function __construct(
        public \DateTimeImmutable $startsAt,
        public \DateTimeImmutable $endsAt,
    ) {}
}
