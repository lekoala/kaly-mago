<?php

declare(strict_types=1);

namespace Fixture\Customer;

use Fixture\Metadata\Entity;

#[Entity]
final class Customer
{
    public function __construct(
        public readonly string $id,
    ) {}
}
