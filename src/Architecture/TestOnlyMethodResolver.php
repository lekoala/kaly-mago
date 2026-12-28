<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Kaly\Mago\Attribute\TestOnly;
use Mago\Sdk\Analyzer\Codebase;
use Mago\Sdk\Analyzer\Metadata\MemberIdentifier;
use Mago\Sdk\Analyzer\Metadata\MethodFields;

/**
 * Discovers TestOnly method declarations through native metadata.
 *
 * @internal
 */
final class TestOnlyMethodResolver
{
    public function __construct(
        private readonly RestrictionResolver $restrictionResolver,
    ) {}

    /** @return list<TestOnlyTarget> */
    public function resolve(Codebase $codebase): array
    {
        $targets = [];
        foreach ($codebase->findMethods(
            withAnyAttribute: [TestOnly::class],
            fields: MethodFields::NAMES | MethodFields::LOCATIONS | MethodFields::ATTRIBUTES,
        ) as $method) {
            $declaringClass = $method->identifier->class;
            if ($declaringClass === null) {
                continue;
            }
            $methodName = $method->originalName ?? $method->identifier->name;
            $class = $this->originalClassName($codebase, $declaringClass);
            $location = $method->nameLocation ?? $method->location;

            foreach ($this->restrictionResolver->targetsForDeclaration(
                $codebase,
                $class,
                $methodName,
                excludeAmbiguousPrivateHomonyms: true,
            ) as $declaration) {
                $targetKey = strtolower($declaration['class']) . "\0" . strtolower($declaration['method']);
                if (array_key_exists($targetKey, $targets)) {
                    continue;
                }

                $symbol = new MemberIdentifier($declaration['class'], $declaration['method']);
                $targets[$targetKey] = new TestOnlyTarget(
                    $symbol,
                    $declaration['class'] . '::' . $declaration['method'] . '()',
                    'method',
                    $location,
                    NativeMemberIdentity::isAmbiguous($codebase, $symbol),
                );
            }
        }

        return array_values($targets);
    }

    private function originalClassName(Codebase $codebase, string $class): string
    {
        $metadata = $codebase->getClassLike($class);

        return $metadata === null ? $class : $metadata->originalName;
    }
}
