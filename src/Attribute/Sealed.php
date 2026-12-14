<?php

declare(strict_types=1);

namespace Kaly\Mago\Attribute;

use Attribute;
use InvalidArgumentException;

/**
 * Restricts direct extension or implementation of a class-like declaration.
 *
 * Authorization is exact and applies only to direct descendants. An empty list
 * intentionally permits no direct extension or implementation.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Sealed
{
    /** @var list<string> */
    public readonly array $classes;

    /**
     * @param string ...$classes Fully qualified permitted descendant names, normally written as `ClassName::class`
     */
    public function __construct(string ...$classes)
    {
        foreach ($classes as $class) {
            if ($class === '') {
                throw new InvalidArgumentException('Sealed permitted class names cannot be empty.');
            }
        }

        $this->classes = array_values($classes);
    }
}
