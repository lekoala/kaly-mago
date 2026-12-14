<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\Analyzer\Codebase;

/**
 * Discovers TestOnly declarations through native declaration metadata.
 *
 * @internal
 */
final class TestOnlyResolver
{
    private readonly TestOnlyMethodResolver $methods;

    private readonly TestOnlyFunctionResolver $functions;

    private readonly TestOnlyClassLikeResolver $classLikes;

    public function __construct(RestrictionResolver $restrictionResolver)
    {
        $this->methods = new TestOnlyMethodResolver($restrictionResolver);
        $this->functions = new TestOnlyFunctionResolver();
        $this->classLikes = new TestOnlyClassLikeResolver();
    }

    /** @return list<TestOnlyTarget> */
    public function resolve(Codebase $codebase): array
    {
        return [
            ...$this->methods->resolve($codebase),
            ...$this->functions->resolve($codebase),
            ...$this->classLikes->resolve($codebase),
        ];
    }
}
