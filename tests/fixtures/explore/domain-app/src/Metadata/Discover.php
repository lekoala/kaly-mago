<?php

declare(strict_types=1);

namespace Fixture\Metadata;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final class Discover
{
    public function __construct(
        public readonly string $association,
        public readonly string ...$additionalAssociations,
    ) {}
}
