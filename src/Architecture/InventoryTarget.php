<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use InvalidArgumentException;

/**
 * Selects a method for the experimental architectural reference inventory.
 */
final class InventoryTarget
{
    /** @var class-string */
    public readonly string $class;

    public readonly string $method;

    /**
     * @param array{0: class-string, 1: string} $target `[SomeClass::class, 'method']`
     * @mago-expect analysis:redundant-condition-given-docblock-type — array-shape validation guards runtime consumers.
     */
    public function __construct(array $target)
    {
        $class = $target[0] ?? null;
        $method = $target[1] ?? null;
        if (count($target) !== 2 || !is_string($class) || $class === '' || !is_string($method) || $method === '') {
            throw new InvalidArgumentException('An inventory target must be `[ClassName::class, \'method\']`.');
        }

        $this->class = $class;
        $this->method = $method;
    }
}
