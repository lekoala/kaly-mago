<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\Analyzer\Codebase;
use Mago\Sdk\Analyzer\Metadata\ClassConstantMetadata;
use Mago\Sdk\Analyzer\Metadata\EnumCaseMetadata;
use Mago\Sdk\Analyzer\Metadata\FunctionLikeMetadata;
use Mago\Sdk\Analyzer\Metadata\MemberIdentifier;
use Mago\Sdk\Analyzer\Metadata\PropertyMetadata;

/**
 * Resolves which native member kinds share one reference identifier.
 *
 * @internal
 */
final class NativeMemberIdentity
{
    /**
     * @return array{
     *     method: FunctionLikeMetadata|null,
     *     property: PropertyMetadata|null,
     *     constant: ClassConstantMetadata|null,
     *     enumCase: EnumCaseMetadata|null,
     *     matches: int
     * }
     */
    public static function candidates(Codebase $codebase, MemberIdentifier $symbol): array
    {
        $method = $codebase->getDeclaringMethod($symbol->class, $symbol->member);
        $property = $codebase->getDeclaringProperty($symbol->class, $symbol->member);
        $classLike = $codebase->getClassLike($symbol->class);

        $constantNames = self::memberNamesByLowercase($classLike?->constants ?? []);
        $constantName = $constantNames[strtolower($symbol->member)] ?? null;
        $constant = $constantName === null ? null : $codebase->getClassConstant($symbol->class, $constantName);

        $enumCaseNames = self::memberNamesByLowercase($classLike?->enumCases ?? []);
        $enumCaseName = $enumCaseNames[strtolower($symbol->member)] ?? null;
        $enumCase = $enumCaseName === null ? null : $codebase->getEnumCase($symbol->class, $enumCaseName);

        return [
            'method' => $method,
            'property' => $property,
            'constant' => $constant,
            'enumCase' => $enumCase,
            'matches' => count(array_filter([$method, $property, $constant, $enumCase])),
        ];
    }

    public static function isAmbiguous(Codebase $codebase, MemberIdentifier $symbol): bool
    {
        return self::candidates($codebase, $symbol)['matches'] > 1;
    }

    /**
     * @param list<string> $names
     * @return array<string, string>
     */
    private static function memberNamesByLowercase(array $names): array
    {
        return array_combine(array_map('strtolower', $names), $names);
    }
}
