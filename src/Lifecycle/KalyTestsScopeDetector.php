<?php

declare(strict_types=1);

namespace Kaly\Mago\Lifecycle;

use Mago\Sdk\Syntax\CallExpression;
use Mago\Sdk\Syntax\Node;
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
        $text = preg_replace('/\\s+/', '', $source->getText($value));
        if (!is_string($text) || !str_ends_with($text, '::' . $case)) {
            return false;
        }

        foreach ($source->getResolvedNames($value) as $resolved) {
            if (strtolower(ltrim($resolved->name, '\\')) === 'kaly\\tests\\resource\\scope') {
                return true;
            }
        }

        $normalized = strtolower(ltrim($text, '\\'));
        return $normalized === 'kaly\\tests\\resource\\scope::' . strtolower($case);
    }
}
