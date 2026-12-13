<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/**
 * Resolves the lexically enclosing named class-like declaration in a complete file syntax tree.
 *
 * @internal
 * @mago-expect lint:cyclomatic-complexity — one branch per lexical declaration form.
 * @mago-expect lint:kan-defect — the score follows those syntax forms, not a business workflow.
 */
final class LexicalCaller
{
    public static function className(SourceFile $source, Node $node): ?string
    {
        foreach ($source->getAncestors($node) as $ancestor) {
            if ($ancestor->kind === NodeKind::AnonymousClass) {
                return null;
            }
            if (
                $ancestor->kind !== NodeKind::Class_
                && $ancestor->kind !== NodeKind::Trait
                && $ancestor->kind !== NodeKind::Enum
                && $ancestor->kind !== NodeKind::Interface
            ) {
                continue;
            }

            foreach ($source->getChildren($ancestor) as $child) {
                if ($child->kind !== NodeKind::LocalIdentifier && $child->kind !== NodeKind::Identifier) {
                    continue;
                }

                $resolved = $source->getResolvedName($child);

                return $resolved === null ? $source->getText($child) : $resolved->name;
            }

            return null;
        }

        return null;
    }

    /**
     * Returns the closest named function-like declaration and named class-like declaration.
     *
     * A call inside a closure still belongs architecturally to its enclosing class. The
     * `insideClosure` flag keeps that syntactic distinction visible in inventory output.
     *
     * @return array{class: ?string, function: ?array{type: string, name: ?string, insideClosure: bool}}
     */
    public static function source(SourceFile $source, Node $node): array
    {
        $class = null;
        $function = null;
        $insideClosure = false;
        $insideAnonymousClass = false;

        foreach ($source->getAncestors($node) as $ancestor) {
            if ($ancestor->kind === NodeKind::Closure || $ancestor->kind === NodeKind::ArrowFunction) {
                $insideClosure = true;
                continue;
            }
            if ($function === null && $ancestor->kind === NodeKind::Method) {
                $function = [
                    'type' => 'method',
                    'name' => self::functionLikeName($source, $ancestor),
                ];
                continue;
            }
            if ($function === null && $ancestor->kind === NodeKind::Function) {
                $function = [
                    'type' => 'function',
                    'name' => self::functionLikeName($source, $ancestor),
                ];
                continue;
            }
            if ($ancestor->kind === NodeKind::AnonymousClass) {
                $class = null;
                $insideAnonymousClass = true;
                continue;
            }
            if (
                $class !== null
                || $insideAnonymousClass
                || $ancestor->kind !== NodeKind::Class_
                && $ancestor->kind !== NodeKind::Trait
                && $ancestor->kind !== NodeKind::Enum
                && $ancestor->kind !== NodeKind::Interface
            ) {
                continue;
            }

            foreach ($source->getChildren($ancestor) as $child) {
                if ($child->kind !== NodeKind::LocalIdentifier && $child->kind !== NodeKind::Identifier) {
                    continue;
                }

                $resolved = $source->getResolvedName($child);
                $class = $resolved === null ? $source->getText($child) : $resolved->name;
                break;
            }
        }

        if ($function !== null) {
            $function['insideClosure'] = $insideClosure;
        }

        return [
            'class' => $class,
            'function' => $function,
        ];
    }

    private static function functionLikeName(SourceFile $source, Node $function): ?string
    {
        foreach ($source->getChildren($function) as $child) {
            if ($child->kind === NodeKind::LocalIdentifier || $child->kind === NodeKind::Identifier) {
                return $source->getText($child);
            }
        }

        return null;
    }
}
