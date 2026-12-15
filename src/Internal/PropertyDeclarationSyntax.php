<?php

declare(strict_types=1);

namespace Kaly\Mago\Internal;

use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/**
 * Locates variables that declare properties in Mago's concrete syntax tree.
 *
 * @internal
 */
final class PropertyDeclarationSyntax
{
    private function __construct() {}

    public static function variable(SourceFile $file, Node $node): ?Node
    {
        if ($node->kind === NodeKind::PropertyItem) {
            return $file->getFirstDescendant($node, NodeKind::DirectVariable);
        }

        if ($node->kind === NodeKind::FunctionLikeParameter && self::isPromotedConstructorParameter($file, $node)) {
            return $file->getFirstDescendant($node, NodeKind::DirectVariable);
        }

        return null;
    }

    private static function isPromotedConstructorParameter(SourceFile $file, Node $parameter): bool
    {
        return self::isConstructorParameter($file, $parameter) && self::hasVisibilityModifier($file, $parameter);
    }

    private static function isConstructorParameter(SourceFile $file, Node $parameter): bool
    {
        $parameterList = $file->getParent($parameter);
        $method = $parameterList === null ? null : $file->getParent($parameterList);
        if ($method === null || $method->kind !== NodeKind::Method) {
            return false;
        }

        foreach ($file->getChildren($method) as $child) {
            if ($child->kind === NodeKind::LocalIdentifier) {
                return strcasecmp($file->getText($child), '__construct') === 0;
            }
        }

        return false;
    }

    private static function hasVisibilityModifier(SourceFile $file, Node $parameter): bool
    {
        foreach ($file->getChildren($parameter) as $child) {
            if ($child->kind !== NodeKind::Modifier) {
                continue;
            }

            $modifier = strtolower(trim($file->getText($child)));
            if (str_starts_with($modifier, 'public') || str_starts_with($modifier, 'protected') || str_starts_with($modifier, 'private')) {
                return true;
            }
        }

        return false;
    }
}
