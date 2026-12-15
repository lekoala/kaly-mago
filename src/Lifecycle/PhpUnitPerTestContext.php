<?php

declare(strict_types=1);

namespace Kaly\Mago\Lifecycle;

use Mago\Sdk\Analyzer\NodeAnalysisContext;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/** @internal */
final class PhpUnitPerTestContext
{
    /** @param list<Node> $classAncestors */
    public function matches(NodeAnalysisContext $context, SourceFile $source, Node $method, array $classAncestors): bool
    {
        if (strtolower(LifecycleSyntax::memberName($source, $method) ?? '') !== 'setup') {
            return false;
        }

        foreach ($classAncestors as $ancestor) {
            if ($ancestor->kind !== NodeKind::Class_) {
                continue;
            }
            $class = LifecycleSyntax::className($source, $ancestor);
            return $class !== null && $this->isTestCase($context, $class);
        }

        return false;
    }

    private function isTestCase(NodeAnalysisContext $context, string $class): bool
    {
        if ($this->normalize($class) === 'phpunit\\framework\\testcase') {
            return true;
        }
        foreach ($context->codebase->getClassAncestors($class) as $ancestor) {
            if ($this->normalize($ancestor) === 'phpunit\\framework\\testcase') {
                return true;
            }
        }

        return false;
    }

    private function normalize(string $class): string
    {
        return strtolower(ltrim($class, '\\'));
    }
}
