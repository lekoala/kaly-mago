<?php

declare(strict_types=1);

namespace Fixture\Metadata;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final class Domain
{
    public function __construct(
        public readonly string $domain,
    ) {}
}
