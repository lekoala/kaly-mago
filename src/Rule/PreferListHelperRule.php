<?php

declare(strict_types=1);

namespace Kaly\Mago\Rule;

use Kaly\Mago\Internal\NameResolver;
use Mago\Sdk\Linter\LintContext;
use Mago\Sdk\Linter\Rule;
use Mago\Sdk\Linter\RuleDefinition;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\Syntax\CallExpression;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/**
 * `array_values(array_filter($values, $predicate))` repeats the re-indexing
 * plumbing; a list helper takes the predicate and owns the mechanism.
 *
 * The rule validates the effective `array` and `callback` arguments, not just
 * their count. Named, reordered and mixed calls are accepted; a `mode`
 * argument is accepted only when it is the literal default `0`. A `null`
 * callback, a mode without a callback, an unpacked argument and an unknown
 * named argument are not this pattern.
 *
 * The rule is deliberately filter-only. `array_values(array_unique(...))` is
 * not equivalent to a strict list helper: native uniqueness compares loosely
 * and accepts flags, while `Kaly\Util\Lists::unique()` accepts only int,
 * string and enum values and rejects everything else. The rule does not
 * suggest that replacement.
 *
 * The rule reports a preference, not an equivalence proof. It cannot know the
 * predicate type, so it offers no automatic fix and the help asks the caller
 * to check the bool-returning callable before switching.
 *
 * @mago-expect lint:cyclomatic-complexity — one branch per unclassifiable argument form.
 * @mago-expect lint:kan-defect — the score follows those argument forms, not a business workflow.
 */
final class PreferListHelperRule implements Rule
{
    public const string CODE = 'kaly/prefer-list-helper';

    /**
     * @param class-string $helper The list helper to recommend
     */
    public function __construct(
        private readonly string $helper = 'Kaly\\Util\\Lists',
    ) {}

    public function getDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            code: self::CODE,
            name: 'Prefer the list helper',
            description: 'Flags re-indexed array_filter plumbing in favor of the configured list helper.',
            defaultLevel: Level::Warning,
            defaultEnabled: true,
            targets: [NodeKind::FunctionCall, NodeKind::Function],
        );
    }

    public function lint(LintContext $context): void
    {
        if ($context->node->kind !== NodeKind::FunctionCall) {
            return;
        }

        $file = $context->file;
        $outer = CallExpression::fromNode($file, $context->node);
        if (!$outer->isFunction() || NameResolver::functionName($file, $outer) !== 'array_values') {
            return;
        }
        if (count($outer->arguments) !== 1 || $outer->arguments[0]->unpacked) {
            return;
        }

        $inner = CallExpression::fromExpression($file, $outer->arguments[0]->value);
        if ($inner === null || !$inner->isFunction() || NameResolver::functionName($file, $inner) !== 'array_filter') {
            return;
        }

        $arguments = $this->filterArguments($file, $inner);
        if ($arguments === null || self::isNull($file, $arguments[1])) {
            return;
        }

        $helper = ltrim($this->helper, '\\');
        $context->report(Issue::new("Consider {$helper}::filter() for this re-indexed filter.", $context->node->span)->withHelp(
            "{$helper}::filter() expects a bool-returning predicate and returns a re-indexed list."
            . ' This rule cannot prove the predicate type and offers no automatic fix.',
        ));
    }

    /**
     * The effective array and callback arguments, or null when the call is not
     * a plain two-argument filter with the default mode.
     *
     * @return null|array{0: Node, 1: Node}
     */
    private function filterArguments(SourceFile $file, CallExpression $call): ?array
    {
        $array = null;
        $callback = null;
        $mode = null;
        $positional = 0;

        foreach ($call->arguments as $argument) {
            if ($argument->unpacked) {
                return null;
            }

            if ($argument->name !== null) {
                $name = strtolower($argument->name);
                if ($name === 'array' && $array === null) {
                    $array = $argument->value;
                    continue;
                }
                if ($name === 'callback' && $callback === null) {
                    $callback = $argument->value;
                    continue;
                }
                if ($name === 'mode' && $mode === null) {
                    $mode = $argument->value;
                    continue;
                }

                return null;
            }

            $target = match ($positional) {
                0 => 'array',
                1 => 'callback',
                2 => 'mode',
                default => null,
            };
            if ($target === null) {
                return null;
            }
            if ($target === 'array') {
                if ($array !== null) {
                    return null;
                }
                $array = $argument->value;
            } elseif ($target === 'callback') {
                if ($callback !== null) {
                    return null;
                }
                $callback = $argument->value;
            } else {
                if ($mode !== null) {
                    return null;
                }
                $mode = $argument->value;
            }
            $positional++;
        }

        if ($array === null || $callback === null) {
            return null;
        }
        if ($mode !== null && !self::isZero($file, $mode)) {
            return null;
        }

        return [$array, $callback];
    }

    private static function isZero(SourceFile $file, Node $node): bool
    {
        while ($node->kind === NodeKind::Expression || $node->kind === NodeKind::Literal) {
            $next = $file->getChildren($node)[0] ?? null;
            if ($next === null) {
                return false;
            }
            $node = $next;
        }

        return $node->kind === NodeKind::LiteralInteger && (int) $file->getText($node) === 0;
    }

    private static function isNull(SourceFile $file, Node $node): bool
    {
        while ($node->kind === NodeKind::Expression || $node->kind === NodeKind::Literal) {
            $next = $file->getChildren($node)[0] ?? null;
            if ($next === null) {
                return false;
            }
            $node = $next;
        }

        return $node->kind === NodeKind::Keyword && strtolower(trim($file->getText($node))) === 'null';
    }
}
