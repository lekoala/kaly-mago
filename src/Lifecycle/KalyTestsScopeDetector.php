<?php

declare(strict_types=1);

namespace Kaly\Mago\Lifecycle;

use Mago\Sdk\Syntax\CallExpression;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/** @internal */
final class KalyTestsScopeDetector
{
    public function hasTestScope(SourceFile $source, CallExpression $call): bool
    {
        $scope = $call->getArgument(3, 'scope');
        if ($scope === null) {
            return true;
        }
        if ($this->isScopeConstant($source, $scope->value, 'Worker')) {
            return false;
        }

        return $this->isScopeConstant($source, $scope->value, 'Test');
    }

    private function isScopeConstant(SourceFile $source, Node $value, string $case): bool
    {
        $node = $this->unwrap($source, $value);
        if ($node->kind !== NodeKind::ClassConstantAccess) {
            return false;
        }

        $children = $source->getChildren($node);
        $classNode = ($children[0] ?? null) === null ? null : $this->unwrap($source, $children[0]);
        $selector = $children[1] ?? null;
        if ($classNode === null || $selector === null || trim($source->getText($selector)) !== $case) {
            return false;
        }

        foreach ($source->getResolvedNames($value) as $resolved) {
            if (strtolower(ltrim($resolved->name, '\\')) === 'kaly\\tests\\resource\\scope') {
                return true;
            }
        }

        $classText = preg_replace('/\\s+/', '', $source->getText($classNode));
        return is_string($classText) && strtolower(ltrim($classText, '\\')) === 'kaly\\tests\\resource\\scope';
    }

    private function unwrap(SourceFile $source, Node $node): Node
    {
        while (in_array($node->kind, [NodeKind::Expression, NodeKind::Parenthesized, NodeKind::Access], true)) {
            $next = $source->getChildren($node)[0] ?? null;
            if ($next === null) {
                break;
            }
            $node = $next;
        }

        return $node;
    }
}
