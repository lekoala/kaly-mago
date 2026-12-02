<?php

declare(strict_types=1);

namespace Kaly\Mago\Rule;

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
 * The rule is deliberately filter-only. `array_values(array_unique(...))` is
 * not equivalent to a strict list helper: native uniqueness compares loosely
 * and accepts flags, while `Kaly\Util\Lists::unique()` accepts only int,
 * string and enum values and rejects everything else. The rule does not
 * suggest that replacement.
 *
 * A one-argument `array_filter` is a truthiness filter, not a predicate; a
 * `null` callback is the same. Unpacked arguments are indeterminate. None of
 * them is this pattern.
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
        if (!$outer->isFunction() || $this->functionName($file, $outer) !== 'array_values') {
            return;
        }
        if (count($outer->arguments) !== 1 || $outer->arguments[0]->unpacked) {
            return;
        }

        $inner = CallExpression::fromExpression($file, $outer->arguments[0]->value);
        if ($inner === null || !$inner->isFunction() || $this->functionName($file, $inner) !== 'array_filter') {
            return;
        }
        if (count($inner->arguments) !== 2) {
            return;
        }
        foreach ($inner->arguments as $argument) {
            if ($argument->unpacked || self::isNull($file, $argument->value)) {
                return;
            }
        }

        $helper = ltrim($this->helper, '\\');
        $context->report(Issue::new("Consider {$helper}::filter() for this re-indexed filter.", $context->node->span)->withHelp(
            "{$helper}::filter() expects a bool-returning predicate and returns a re-indexed list."
            . ' This rule cannot prove the predicate type and offers no automatic fix.',
        ));
    }

    private function functionName(SourceFile $file, CallExpression $call): ?string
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

        // An unqualified call in a namespace falls back to the global function
        // unless the same file declares a function with that short name.
        return self::declaresFunction($file, $raw) ? $name : $raw;
    }

    private static function declaresFunction(SourceFile $file, string $shortName): bool
    {
        foreach ($file->getNodes(NodeKind::Function) as $function) {
            foreach ($file->getChildren($function) as $child) {
                if (
                    ($child->kind === NodeKind::Identifier || $child->kind === NodeKind::LocalIdentifier)
                    && strtolower($file->getText($child)) === $shortName
                ) {
                    return true;
                }
            }
        }

        return false;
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
