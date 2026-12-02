<?php

declare(strict_types=1);

namespace Kaly\Mago\Internal;

use Mago\Sdk\Syntax\CallExpression;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;
use WeakMap;

/**
 * Shared name resolution for the lint rules.
 *
 * PHP falls back to the global function for an unqualified call in a
 * namespace. Mago resolves that call to the namespaced name, so the rules
 * need to read the declaration set before deciding that `array_filter()` is
 * native. Classes do not have this fallback: an unqualified class name stays
 * in the current namespace.
 *
 * Lint rules see one source file at a time. A same-namespace function declared
 * in another file is therefore indistinguishable from PHP's global fallback;
 * an unqualified native name can be treated as native even when that other
 * file declares a homonym. An explicit `use function` removes the ambiguity.
 *
 * The declaration set is built once per file and only when a fallback needs it,
 * so a rule that never meets a namespaced native call pays nothing.
 *
 * @internal
 *
 * @mago-expect lint:cyclomatic-complexity — one branch per namespace and import form.
 * @mago-expect lint:kan-defect — the score follows those resolution forms, not a business workflow.
 */
final class NameResolver
{
    /** @var null|WeakMap<SourceFile, array<string, true>> */
    private static ?WeakMap $declarations = null;

    private function __construct() {}

    /**
     * The resolved function name, with PHP's global fallback applied.
     *
     * A fully qualified call and an imported function keep their resolved
     * name. An unqualified call in a namespace returns the short native name
     * unless the same file declares the same namespaced symbol.
     */
    public static function functionName(SourceFile $file, CallExpression $call): ?string
    {
        $raw = $call->getName($file);
        if ($raw === null) {
            return null;
        }
        $raw = strtolower(ltrim($raw, '\\'));

        $resolved = $file->getResolvedName($call->callee);
        if ($resolved === null) {
            return $raw;
        }

        $name = strtolower(ltrim($resolved->name, '\\'));
        if ($name === $raw || $resolved->imported) {
            return $name;
        }

        return self::declaresFunction($file, $name) ? $name : $raw;
    }

    /**
     * Whether this file declares the given fully qualified function name.
     */
    public static function declaresFunction(SourceFile $file, string $resolvedName): bool
    {
        return array_key_exists(strtolower(ltrim($resolvedName, '\\')), self::declarations($file));
    }

    /**
     * The resolved class name, lower-cased and without a leading backslash.
     *
     * An `Expression` wrapper around an `Identifier` is unwrapped because a
     * static call receiver and an instantiation class are both wrapped.
     */
    public static function className(SourceFile $file, Node $node): ?string
    {
        $resolved = $file->getResolvedName($node)?->name;
        if ($resolved === null && $node->kind === NodeKind::Expression) {
            foreach ([
                NodeKind::Identifier,
                NodeKind::LocalIdentifier,
                NodeKind::QualifiedIdentifier,
                NodeKind::FullyQualifiedIdentifier,
            ] as $kind) {
                $identifier = self::directChild($file, $node, $kind);
                if ($identifier !== null) {
                    $resolved = $file->getResolvedName($identifier)?->name ?? $file->getText($identifier);
                    break;
                }
            }
        }

        $name = trim($resolved ?? $file->getText($node));

        return $name === '' ? null : strtolower(ltrim($name, '\\'));
    }

    /** @return array<string, true> */
    private static function declarations(SourceFile $file): array
    {
        self::$declarations ??= new WeakMap();
        if (self::$declarations->offsetExists($file)) {
            return self::$declarations[$file];
        }

        $names = [];
        foreach ($file->getNodes(NodeKind::Function) as $function) {
            foreach ($file->getChildren($function) as $child) {
                if ($child->kind !== NodeKind::Identifier && $child->kind !== NodeKind::LocalIdentifier) {
                    continue;
                }
                $resolved = $file->getResolvedName($child)?->name;
                if ($resolved !== null) {
                    $names[strtolower(ltrim($resolved, '\\'))] = true;
                }
                break;
            }
        }

        return self::$declarations[$file] = $names;
    }

    private static function directChild(SourceFile $file, Node $node, NodeKind $kind): ?Node
    {
        foreach ($file->getChildren($node) as $child) {
            if ($child->kind === $kind) {
                return $child;
            }
        }

        return null;
    }
}
