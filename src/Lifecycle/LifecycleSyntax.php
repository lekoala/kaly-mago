<?php

declare(strict_types=1);

namespace Kaly\Mago\Lifecycle;

use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/** @internal */
final class LifecycleSyntax
{
    public static function fullSourceNode(SourceFile $source, Node $target): ?Node
    {
        foreach ($source->getNodes($target->kind) as $candidate) {
            if ($candidate->span->start === $target->span->start && $candidate->span->end === $target->span->end) {
                return $candidate;
            }
        }

        return null;
    }

    public static function memberName(SourceFile $source, Node $method): ?string
    {
        foreach ($source->getChildren($method) as $child) {
            if ($child->kind === NodeKind::LocalIdentifier) {
                return $source->getText($child);
            }
        }

        return null;
    }

    public static function className(SourceFile $source, Node $class): ?string
    {
        foreach ($source->getChildren($class) as $child) {
            if ($child->kind !== NodeKind::LocalIdentifier) {
                continue;
            }
            return $source->getResolvedName($child)?->name ?? $source->getText($child);
        }

        return null;
    }
}
