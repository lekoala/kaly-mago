<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Kaly\Mago\Attribute\TestOnly;
use Mago\Sdk\Analyzer\Codebase;
use Mago\Sdk\Analyzer\Metadata\AttributeMetadata;

/**
 * Discovers TestOnly function declarations through native metadata.
 *
 * @internal
 */
final class TestOnlyFunctionResolver
{
    /** @return list<TestOnlyTarget> */
    public function resolve(Codebase $codebase): array
    {
        $targets = [];
        foreach ($codebase->getMultipleFunctions($codebase->getFunctionNames()) as $function) {
            if ($function === null || !self::hasTestOnlyAttribute($function->attributes)) {
                continue;
            }

            $targets[] = new TestOnlyTarget(
                $function->originalName,
                $function->originalName . '()',
                'function',
                $function->nameLocation ?? $function->location,
                ReferenceOriginProjector::isAmbiguousSymbol($codebase, $function->originalName),
            );
        }

        return $targets;
    }

    /** @param list<AttributeMetadata> $attributes */
    private static function hasTestOnlyAttribute(array $attributes): bool
    {
        foreach ($attributes as $attribute) {
            if (strcasecmp(ltrim($attribute->name, '\\'), TestOnly::class) === 0) {
                return true;
            }
        }

        return false;
    }
}
