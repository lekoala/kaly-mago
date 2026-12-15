<?php

declare(strict_types=1);

namespace Kaly\Mago\Internal;

use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/**
 * Small decoded-literal helpers shared by syntax-only lint rules.
 *
 * @internal
 */
final class LiteralValue
{
    private function __construct() {}

    public static function unwrap(SourceFile $file, Node $node): Node
    {
        while (in_array($node->kind, [NodeKind::Expression, NodeKind::Parenthesized], true)) {
            $next = $file->getChildren($node)[0] ?? null;
            if ($next === null) {
                return $node;
            }
            $node = $next;
        }

        return $node;
    }

    public static function string(SourceFile $file, Node $node): ?string
    {
        $node = self::unwrap($file, $node);
        while ($node->kind === NodeKind::Literal) {
            $next = $file->getChildren($node)[0] ?? null;
            if ($next === null) {
                return null;
            }
            $node = $next;
        }

        if ($node->kind !== NodeKind::LiteralString) {
            return null;
        }

        return $file->getLiteralString($node) ?? trim($file->getText($node), "'\"");
    }

    public static function decimalInteger(SourceFile $file, Node $node): ?int
    {
        $node = self::unwrap($file, $node);
        while ($node->kind === NodeKind::Literal) {
            $next = $file->getChildren($node)[0] ?? null;
            if ($next === null) {
                return null;
            }
            $node = $next;
        }

        if ($node->kind !== NodeKind::LiteralInteger) {
            return null;
        }

        $text = str_replace('_', '', trim($file->getText($node)));
        if (!preg_match('/^\d+$/', $text)) {
            return null;
        }
        if (strlen($text) > 1 && $text[0] === '0') {
            return null;
        }

        return (int) $text;
    }
}
