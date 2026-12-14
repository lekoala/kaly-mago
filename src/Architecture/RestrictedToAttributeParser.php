<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Kaly\Mago\Attribute\RestrictedTo;
use Mago\Sdk\Analyzer\Metadata\AttributeMetadata;

/**
 * Parses RestrictedTo attribute metadata without guessing malformed declarations.
 *
 * @internal
 */
final class RestrictedToAttributeParser
{
    /**
     * @param list<AttributeMetadata> $attributes
     * @return array{restrictions: list<Restriction>, invalid: list<InvalidRestriction>}
     */
    public function parse(array $attributes, string $declaringClass, string $method): array
    {
        $restrictions = [];
        $invalid = [];
        foreach ($attributes as $attribute) {
            if (!self::isRestrictedTo($attribute)) {
                continue;
            }

            $callers = [];
            $valid = true;
            foreach ($attribute->arguments as $argument) {
                $caller = $argument->valueType?->getLiteralClassString();
                if ($argument->name !== null || !is_string($caller) || $caller === '') {
                    $invalid[] = new InvalidRestriction(
                        'RestrictedTo arguments must be positional static class strings, normally written as `ClassName::class`.',
                        $argument->valueLocation ?? $argument->location,
                    );
                    $valid = false;
                    continue;
                }

                $callers[] = $caller;
            }

            if (!$valid) {
                continue;
            }

            $restrictions[] = new Restriction(array_values($callers), "{$declaringClass}::{$method}()", $attribute->location);
        }

        return [
            'restrictions' => $restrictions,
            'invalid' => $invalid,
        ];
    }

    private static function isRestrictedTo(AttributeMetadata $attribute): bool
    {
        return strcasecmp(ltrim($attribute->name, '\\'), RestrictedTo::class) === 0;
    }
}
