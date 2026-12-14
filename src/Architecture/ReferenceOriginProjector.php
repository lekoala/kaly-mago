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
     *     type: string,
     *     label: string,
     *     class: string|null,
     *     location: \Mago\Sdk\SourceLocation|null
     * }
     */
    public static function project(Codebase $codebase, SymbolReference $reference): array
    {
        $symbol = $reference->source->symbol;
        if ($symbol instanceof MemberIdentifier) {
            return ReferenceMemberProjector::project($codebase, $symbol);
        }
        if (is_string($symbol)) {
            if (self::isAmbiguousSymbol($codebase, $symbol)) {
                return [
                    'type' => 'ambiguous',
                    'label' => $codebase->getClassLike($symbol)?->originalName ?? $codebase->getFunction($symbol)?->originalName ?? $symbol,
                    'class' => null,
                    'location' => null,
                ];
            }

            $classLike = $codebase->getClassLike($symbol);
            if ($classLike !== null) {
                $anonymous = str_starts_with($classLike->originalName, '{anonymous-class:');

                return [
                    'type' => 'class',
                    'label' => $anonymous ? '<no class>' : $classLike->originalName,
                    'class' => $anonymous ? null : $classLike->originalName,
                    'location' => $classLike->nameLocation ?? $classLike->location,
                ];
            }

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

    public static function isAmbiguousSymbol(Codebase $codebase, string $symbol): bool
    {
        $matches =
            ($codebase->classLikeExists($symbol) ? 1 : 0)
            + ($codebase->functionExists($symbol) ? 1 : 0)
            + ($codebase->constantExists($symbol) ? 1 : 0);

        return $matches > 1;
    }
}
