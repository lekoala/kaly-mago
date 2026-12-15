<?php

declare(strict_types=1);

namespace Kaly\Mago\Lifecycle;

use Mago\Sdk\Syntax\CallExpression;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/** @internal */
final class FactoryArgument
{
    public static function containingArgument(SourceFile $source, Node $closure): ?Node
    {
        $node = $closure;
        while (($parent = $source->getParent($node)) !== null) {
            if ($parent->kind === NodeKind::Argument) {
                return $parent;
            }
            if ($parent->kind === NodeKind::Statement || $parent->kind === NodeKind::Block) {
                return null;
            }
            $node = $parent;
        }

        return null;
    }

    public static function position(CallExpression $call, Node $argumentNode): ?int
    {
        foreach ($call->arguments as $argument) {
            if ($argument->node->id !== $argumentNode->id) {
                continue;
            }
            if ($argument->name === 'factory') {
                return 1;
            }
            if ($argument->name === 'release') {
                return 2;
            }
            if ($argument->name !== null || $argument->unpacked) {
                return null;
            }

            return $argument->index;
        }

        return null;
    }
}
