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
 * Array pipelines written inside-out. Two steps still read at a glance; from
 * the third step the reader unwinds the calls to find the intent. Give the
 * chain a name (a domain helper, a private method) or write a foreach.
 *
 * The rule measures the deepest path of a chain, not the number of calls in
 * its syntax tree. Parallel branches of an `array_map` do not accumulate:
 * `array_map($f, array_map($g, $a), array_map($h, $b))` has depth two, not
 * three. A pipeline inside a callback is its own chain.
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
            'Name the chain (a domain helper, a private method) or write a foreach.',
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

    /** @return list<CallExpression> pipeline calls passed directly as arguments */
    private function chained(SourceFile $file, CallExpression $call): array
    {
        $chained = [];
        foreach ($call->arguments as $argument) {
            if ($argument->unpacked) {
                continue;
            }
            $inner = CallExpression::fromExpression($file, $argument->value);
            if ($inner !== null && $this->kind($file, $inner) !== null) {
                $chained[] = $inner;
            }
        }

        return $chained;
    }

    /**
     * Whether the call is a pipeline step, a transparent wrapper, or neither.
     *
     * @return null|'step'|'wrapper'
     */
    private function kind(SourceFile $file, CallExpression $call): ?string
    {
        if ($call->isFunction()) {
            return match ($this->functionName($file, $call)) {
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

    private function isListHelper(SourceFile $file, Node $receiver): bool
    {
        $name = $file->getResolvedName($receiver)?->name;
        if ($name === null) {
            $name = $file->getText($receiver);
        }
        $name = strtolower(ltrim(trim($name), '\\'));

        foreach ($this->listHelpers as $helper) {
            if ($name === strtolower(ltrim($helper, '\\'))) {
                return true;
            }
        }

        return false;
    }
}
