<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\Analyzer\Codebase;
use Mago\Sdk\Analyzer\Metadata\MemberIdentifier;
use Mago\Sdk\Analyzer\SymbolReference;
use Mago\Sdk\SourceLocation;
use Mago\Sdk\Span;

/**
 * Projects native reference origins to stable architectural caller details.
 *
 * @internal
 */
final class ReferenceOriginProjector
{
    /**
     * @return array{
     *     type: 'method'|'function'|'file'|'symbol',
     *     label: string,
     *     class: string|null,
     *     location: \Mago\Sdk\SourceLocation|null
     * }
     */
    public static function project(Codebase $codebase, SymbolReference $reference): array
    {
        $symbol = $reference->source->symbol;
        if ($symbol instanceof MemberIdentifier) {
            return self::projectMember($codebase, $symbol);
        }
        if (is_string($symbol)) {
            $function = $codebase->getFunction($symbol);
            if ($function !== null) {
                return [
                    'type' => 'function',
                    'label' => $function->originalName . '()',
                    'class' => null,
                    'location' => $function->nameLocation ?? $function->location,
                ];
            }

            return [
                'type' => 'symbol',
                'label' => $symbol,
                'class' => null,
                'location' => null,
            ];
        }
        if ($reference->source->file !== null) {
            return [
                'type' => 'file',
                'label' => $reference->source->file,
                'class' => null,
                'location' => new SourceLocation($reference->source->file, new Span(0, 0)),
            ];
        }

        return [
            'type' => 'symbol',
            'label' => '<unknown>',
            'class' => null,
            'location' => null,
        ];
    }

    /**
     * @return array{
     *     type: 'method',
     *     label: string,
     *     class: string|null,
     *     location: \Mago\Sdk\SourceLocation|null
     * }
     */
    private static function projectMember(Codebase $codebase, MemberIdentifier $symbol): array
    {
        $method = $codebase->getDeclaringMethod($symbol->class, $symbol->member);
        if ($method === null || $method->identifier->class === null) {
            return [
                'type' => 'method',
                'label' => $symbol->class . '::' . $symbol->member . '()',
                'class' => null,
                'location' => null,
            ];
        }

        $declaringClass = $method->identifier->class;
        $class = $codebase->getClassLike($declaringClass)?->originalName ?? $declaringClass;
        if (str_starts_with($class, '{anonymous-class:')) {
            return [
                'type' => 'method',
                'label' => '<no class>',
                'class' => null,
                'location' => $method->nameLocation ?? $method->location,
            ];
        }

        return [
            'type' => 'method',
            'label' => $class . '::' . $method->originalName . '()',
            'class' => $class,
            'location' => $method->nameLocation ?? $method->location,
        ];
    }
}
