<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Kaly\Mago\Attribute\TestOnly;
use Mago\Sdk\Analyzer\Codebase;
use Mago\Sdk\Analyzer\Metadata\AttributeMetadata;

/**
 * Discovers TestOnly class-like declarations through native metadata.
 *
 * @internal
 */
final class TestOnlyClassLikeResolver
{
    /** @return list<TestOnlyTarget> */
    public function resolve(Codebase $codebase): array
    {
        $targets = [];
        foreach ($codebase->getMultipleClassLikes($codebase->getClassLikeNames()) as $classLike) {
            if ($classLike === null || !self::hasTestOnlyAttribute($classLike->attributes)) {
                continue;
            }

            foreach ($this->contractClasses($codebase, $classLike->name, $classLike->originalName) as $class) {
                $targetKey = strtolower($class);
                if (array_key_exists($targetKey, $targets)) {
                    continue;
                }

                $targetClassLike = $codebase->getClassLike($class) ?? $classLike;
                $targets[$targetKey] = new TestOnlyTarget(
                    $class,
                    $class,
                    'class',
                    $targetClassLike->nameLocation ?? $targetClassLike->location,
                    ReferenceOriginProjector::isAmbiguousSymbol($codebase, $class),
                );
            }
        }

        return array_values($targets);
    }

    /** @return list<string> */
    private function contractClasses(Codebase $codebase, string $name, string $originalName): array
    {
        $classes = [$originalName];
        foreach ($codebase->getClassDescendants($name) as $descendant) {
            $classes[] = $this->originalClassName($codebase, $descendant);
        }

        return array_values(array_unique($classes));
    }

    private function originalClassName(Codebase $codebase, string $class): string
    {
        $metadata = $codebase->getClassLike($class);

        return $metadata === null ? $class : $metadata->originalName;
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
