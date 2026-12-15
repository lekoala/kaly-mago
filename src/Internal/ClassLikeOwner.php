<?php

declare(strict_types=1);

namespace Kaly\Mago\Internal;

use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/**
 * Resolves the nearest declaring class-like node for a lint declaration.
 *
 * @internal
 */
final class ClassLikeOwner
{
    private function __construct() {}

    /**
     * @return array{name: string, label: string}|null
     */
    public static function at(SourceFile $file, Node $node): ?array
    {
        foreach ([$node, ...$file->getAncestors($node)] as $ancestor) {
            if (!in_array($ancestor->kind, [NodeKind::Class_, NodeKind::Trait, NodeKind::Interface, NodeKind::AnonymousClass], true)) {
                continue;
            }

            if ($ancestor->kind === NodeKind::AnonymousClass) {
                return ['name' => '', 'label' => 'anonymous class'];
            }

            return self::named($file, $ancestor);
        }

        return null;
    }

    /**
     * @return array{name: string, label: string}|null
     */
    private static function named(SourceFile $file, Node $classLike): ?array
    {
        foreach ($file->getChildren($classLike) as $child) {
            if ($child->kind !== NodeKind::LocalIdentifier) {
                continue;
            }

            $name = ltrim($file->getResolvedName($child)?->name ?? $file->getText($child), '\\');

            return ['name' => $name, 'label' => $name];
        }

        return null;
    }
}
