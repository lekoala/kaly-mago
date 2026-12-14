<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\Analyzer\Codebase;
use Mago\Sdk\Analyzer\Metadata\ClassConstantMetadata;
use Mago\Sdk\Analyzer\Metadata\EnumCaseMetadata;
use Mago\Sdk\Analyzer\Metadata\FunctionLikeMetadata;
use Mago\Sdk\Analyzer\Metadata\MemberIdentifier;
use Mago\Sdk\Analyzer\Metadata\PropertyMetadata;
use Mago\Sdk\SourceLocation;

/**
 * Projects class-like member reference origins to stable architectural details.
 *
 * @internal
 */
final class ReferenceMemberProjector
{
    /**
     * @return array{
     *     type: string,
     *     label: string,
     *     class: string|null,
     *     location: SourceLocation|null
     * }
     */
    public static function project(Codebase $codebase, MemberIdentifier $symbol): array
    {
        $class = self::originalClassName($codebase, $symbol->class);
        $candidates = NativeMemberIdentity::candidates($codebase, $symbol);

        if ($candidates['matches'] > 1) {
            return [
                'type' => 'ambiguous',
                'label' => $class . '::' . $symbol->member,
                'class' => null,
                'location' => null,
            ];
        }
        if ($candidates['property'] !== null) {
            return self::projectProperty($class, $candidates['property']);
        }
        if ($candidates['constant'] !== null) {
            return self::projectConstant($class, $candidates['constant']);
        }
        if ($candidates['enumCase'] !== null) {
            return self::projectEnumCase($class, $candidates['enumCase']);
        }

        return self::projectMethod($codebase, $class, $symbol, $candidates['method']);
    }

    /**
     * @return array{type: string, label: string, class: string|null, location: SourceLocation|null}
     */
    private static function projectProperty(string $class, PropertyMetadata $property): array
    {
        $propertyName = str_starts_with($property->name, '$') ? $property->name : '$' . $property->name;

        return self::finish($class, 'property', $class . '::' . $propertyName, $property->nameLocation ?? $property->location);
    }

    /**
     * @return array{type: string, label: string, class: string|null, location: SourceLocation|null}
     */
    private static function projectConstant(string $class, ClassConstantMetadata $constant): array
    {
        return self::finish($class, 'constant', $class . '::' . $constant->name, $constant->location);
    }

    /**
     * @return array{type: string, label: string, class: string|null, location: SourceLocation|null}
     */
    private static function projectEnumCase(string $class, EnumCaseMetadata $case): array
    {
        return self::finish($class, 'enum-case', $class . '::' . $case->name, $case->nameLocation);
    }

    /**
     * @return array{type: string, label: string, class: string|null, location: SourceLocation|null}
     */
    private static function projectMethod(Codebase $codebase, string $class, MemberIdentifier $symbol, ?FunctionLikeMetadata $method): array
    {
        if ($method !== null && $method->identifier->class !== null) {
            $declaringClass = self::originalClassName($codebase, $method->identifier->class);

            return self::finish(
                $class,
                'method',
                $declaringClass . '::' . $method->originalName . '()',
                $method->nameLocation ?? $method->location,
                $declaringClass,
            );
        }

        return self::finish($class, 'method', $class . '::' . $symbol->member . '()', null);
    }

    /**
     * @return array{type: string, label: string, class: string|null, location: SourceLocation|null}
     */
    private static function finish(
        string $class,
        string $type,
        string $label,
        ?SourceLocation $location,
        ?string $originClass = null,
    ): array {
        if (str_starts_with($class, '{anonymous-class:')) {
            return [
                'type' => $type,
                'label' => '<no class>',
                'class' => null,
                'location' => $location,
            ];
        }

        return [
            'type' => $type,
            'label' => $label,
            'class' => $originClass ?? $class,
            'location' => $location,
        ];
    }

    private static function originalClassName(Codebase $codebase, string $class): string
    {
        $metadata = $codebase->getClassLike($class);

        return $metadata === null ? $class : $metadata->originalName;
    }
}
