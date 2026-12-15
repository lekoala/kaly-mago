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
 * Array pipelines written inside-out. Two steps still read at a glance; from
 * the third step the reader unwinds the calls to find the intent. Intermediate
 * variables or a straightforward loop often make the transformation clearer.
 *
 * The rule measures the deepest path of a chain, not the number of calls in
 * its syntax tree. Parallel branches of an `array_map` do not accumulate:
 * `array_map($f, array_map($g, $a), array_map($h, $b))` has depth two, not
 * three. A pipeline inside a callback is its own chain.
 *
 * Only data arguments form a chain. The callback of `array_map`, the callback
 * and mode of `array_filter`, and the predicate of the configured helper are
 * not followed when the argument is a call expression.
 *
 * `array_values`, `array_unique` and the configured helper's `unique()` only
 * re-index or de-duplicate, so they are looked through. `array_map`,
 * `array_filter` and the configured helper's `filter()` are steps.
 *
 * @mago-expect lint:cyclomatic-complexity — depth, root detection and name resolution each branch on the call grammar.
 * @mago-expect lint:kan-defect — the score follows the pipeline grammar, not a business workflow.
 */
final class NoNestedArrayPipelineRule implements Rule
{
    public const string CODE = 'kaly/no-nested-array-pipeline';

    private const int MAX_STEPS = 2;

    private const array STEPS = ['array_map', 'array_filter'];

    private const array WRAPPERS = ['array_values', 'array_unique'];

    /**
     * @param list<class-string> $listHelpers Classes whose filter() is a step and unique() is transparent
     */
    public function __construct(
        private readonly array $listHelpers = ['Kaly\\Util\\Lists'],
    ) {}

    public function getDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            code: self::CODE,
            name: 'No nested array pipeline',
            description: 'Flags array_map/array_filter calls nested more than two steps deep.',
            defaultLevel: Level::Warning,
            defaultEnabled: true,
            targets: [NodeKind::FunctionCall, NodeKind::StaticMethodCall, NodeKind::Function],
        );
    }

    public function lint(LintContext $context): void
    {
        if ($context->node->kind !== NodeKind::FunctionCall && $context->node->kind !== NodeKind::StaticMethodCall) {
            return;
        }

        $file = $context->file;
        $call = CallExpression::fromNode($file, $context->node);
        if ($this->kind($file, $call) === null || !$this->isRoot($file, $context->node)) {
            return;
        }

        $steps = $this->depth($file, $call);
        if ($steps <= self::MAX_STEPS) {
            return;
        }

        $context->report(Issue::new("An array pipeline of {$steps} nested steps reads inside-out.", $context->node->span)->withHelp(
            'Consider intermediate variables or a straightforward loop to make the transformation easier to follow.',
        ));
    }

    /**
     * The deepest path under this call, counting steps only.
     */
    private function depth(SourceFile $file, CallExpression $call): int
    {
        $deepest = 0;
        foreach ($this->chained($file, $call) as $inner) {
            $deepest = max($deepest, $this->depth($file, $inner));
        }

        return $deepest + ($this->kind($file, $call) === 'step' ? 1 : 0);
    }

    /**
     * Report each chain once, at its outermost call: a call passed straight
     * to another pipeline call belongs to that one's chain.
     */
    private function isRoot(SourceFile $file, Node $node): bool
    {
        foreach ($file->getAncestors($node) as $ancestor) {
            if ($ancestor->kind === NodeKind::Closure || $ancestor->kind === NodeKind::ArrowFunction) {
                return true;
            }
            if ($ancestor->kind !== NodeKind::FunctionCall && $ancestor->kind !== NodeKind::StaticMethodCall) {
                continue;
            }

            $parent = CallExpression::fromNode($file, $ancestor);
            if ($this->kind($file, $parent) === null) {
                return true;
            }
            foreach ($this->chained($file, $parent) as $inner) {
                if ($inner->node->id === $node->id) {
                    return false;
                }
            }

            return true;
        }

        return true;
    }

    /** @return list<CallExpression> pipeline calls passed directly as data arguments */
    private function chained(SourceFile $file, CallExpression $call): array
    {
        $chained = [];
        foreach ($this->dataArguments($file, $call) as $value) {
            $inner = CallExpression::fromExpression($file, $value);
            if ($inner !== null && $this->kind($file, $inner) !== null) {
                $chained[] = $inner;
            }
        }

        return $chained;
    }

    /**
     * The arguments that carry the data through the transformation.
     *
     * `array_map` skips its callback and keeps every array; `array_filter`
     * keeps its array and drops the callback and mode; the helpers keep
     * `values` and drop the predicate.
     *
     * @return list<Node>
     */
    private function dataArguments(SourceFile $file, CallExpression $call): array
    {
        $name = $call->isFunction() ? NameResolver::functionName($file, $call) : strtolower((string) $call->getName($file));
        if ($name === null) {
            return [];
        }

        $data = [];
        $positional = 0;
        foreach ($call->arguments as $argument) {
            if ($argument->unpacked) {
                return [];
            }

            if ($argument->name !== null) {
                $argumentName = strtolower($argument->name);
                $isData = match ($name) {
                    'array_map' => $argumentName === 'array' || $argumentName === 'arrays',
                    'array_filter', 'array_values', 'array_unique' => $argumentName === 'array',
                    'filter', 'unique' => $argumentName === 'values',
                    default => false,
                };
            } else {
                $isData = match ($name) {
                    'array_map' => $positional >= 1,
                    'array_filter', 'array_values', 'array_unique', 'filter', 'unique' => $positional === 0,
                    default => false,
                };
                $positional++;
            }

            if ($isData) {
                $data[] = $argument->value;
            }
        }

        return $data;
    }

    /**
     * Whether the call is a pipeline step, a transparent wrapper, or neither.
     *
     * @return null|'step'|'wrapper'
     */
    private function kind(SourceFile $file, CallExpression $call): ?string
    {
        if ($call->isFunction()) {
            return match (NameResolver::functionName($file, $call)) {
                'array_map', 'array_filter' => 'step',
                'array_values', 'array_unique' => 'wrapper',
                default => null,
            };
        }

        if (!$call->isStaticMethod() || $call->receiver === null || !$this->isListHelper($file, $call->receiver)) {
            return null;
        }

        return match (strtolower((string) $call->getName($file))) {
            'filter' => 'step',
            'unique' => 'wrapper',
            default => null,
        };
    }

    private function isListHelper(SourceFile $file, Node $receiver): bool
    {
        $name = NameResolver::className($file, $receiver);
        if ($name === null) {
            return false;
        }

        foreach ($this->listHelpers as $helper) {
            if ($name === strtolower(ltrim($helper, '\\'))) {
                return true;
            }
        }

        return false;
    }
}
