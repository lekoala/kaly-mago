<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\SourceLocation;

/**
 * A malformed architectural restriction declaration.
 *
 * @internal
 */
final class InvalidRestriction
{
    public function __construct(
        public readonly string $message,
        public readonly SourceLocation $location,
    ) {}
}
