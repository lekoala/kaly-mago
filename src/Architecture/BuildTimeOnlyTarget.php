<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use InvalidArgumentException;

/**
 * Validates the application-owned tuple representation of one method target.
 *
 * @internal
 */
final class BuildTimeOnlyTarget
{
    /**
     * @param array{0: class-string, 1: string} $target
     * @return array{class: string, method: string, label: string}
     *
     * @mago-expect analysis:redundant-condition-given-docblock-type — array-shape validation guards runtime consumers.
     */
    public static function normalize(array $target): array
    {
        $class = $target[0] ?? null;
        $method = $target[1] ?? null;
        if (count($target) !== 2 || !is_string($class) || $class === '' || !is_string($method) || $method === '') {
            throw new InvalidArgumentException('Build-time-only method targets must be `[ClassName::class, \'method\']` tuples.');
        }
        if (str_contains($class, '*') || str_contains($method, '*')) {
            throw new InvalidArgumentException('Build-time-only method targets must name one explicit class-like and method.');
        }

        $class = ltrim($class, '\\');

        return [
            'class' => $class,
            'method' => $method,
            'label' => $class . '::' . $method,
        ];
    }
}
