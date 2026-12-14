<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\Analyzer\Codebase;
use Mago\Sdk\Analyzer\Metadata\MemberIdentifier;

/**
 * Projects class-like member reference origins to stable architectural details.
 *
 * @internal
 */
final class ReferenceMemberProjector
{
    /**
     * @return array{
     *     type: 'method'|'property',
     *     label: string,
     *     class: string|null,
     *     location: \Mago\Sdk\SourceLocation|null
     * }
     */
    public static function project(Codebase $codebase, MemberIdentifier $symbol): array
    {
        $class = self::originalClassName($codebase, $symbol->class);
        $method = $codebase->getDeclaringMethod($symbol->class, $symbol->member);
        if (str_starts_with($class, '{anonymous-class:')) {
            return [
                'type' => 'method',
                'label' => '<no class>',
                'class' => null,
                'location' => $method?->nameLocation ?? $method?->location,
            ];
        }

        if ($method !== null && $method->identifier->class !== null) {
            $declaringClass = self::originalClassName($codebase, $method->identifier->class);

            return [
                'type' => 'method',
                'label' => $declaringClass . '::' . $method->originalName . '()',
                'class' => $declaringClass,
                'location' => $method->nameLocation ?? $method->location,
            ];
        }

        $property = $codebase->getDeclaringProperty($symbol->class, $symbol->member);
        if ($property !== null) {
            $propertyName = str_starts_with($property->name, '$') ? $property->name : '$' . $property->name;

            return [
                'type' => 'property',
                'label' => $class . '::' . $propertyName,
                'class' => $class,
                'location' => $property->nameLocation ?? $property->location,
            ];
        }

        return [
            'type' => 'method',
            'label' => $class . '::' . $symbol->member . '()',
            'class' => $class,
            'location' => null,
        ];
    }

    private static function originalClassName(Codebase $codebase, string $class): string
    {
        $metadata = $codebase->getClassLike($class);

        return $metadata === null ? $class : $metadata->originalName;
    }
}
