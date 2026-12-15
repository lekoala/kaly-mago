<?php

declare(strict_types=1);

namespace Kaly\Mago\Rule;

use Kaly\Mago\Internal\LiteralValue;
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
 * Advisory readability signal for minute-precision midnight values rewritten
 * as end-of-day markers. Only direct ternary and match expressions are in
 * scope; proving an intermediate-variable rewrite would require data flow.
 *
 * @mago-expect lint:cyclomatic-complexity — the ternary, match and comparison grammar branches stay explicit.
 * @mago-expect lint:kan-defect — the score follows those syntax-node classification branches, not a business workflow.
 */
final class AmbiguousMidnightBoundaryRule implements Rule
{
    public const string CODE = 'kaly/ambiguous-midnight-boundary';

    public function getDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            code: self::CODE,
            name: 'Ambiguous midnight boundary',
            description: 'Advisory diagnostic for minute-precision midnight reinterpreted as an end-of-day boundary.',
            defaultLevel: Level::Help,
            defaultEnabled: false,
            targets: [NodeKind::Conditional, NodeKind::Match],
        );
    }

    public function lint(LintContext $context): void
    {
        $matches = $context->node->kind === NodeKind::Conditional
            ? $this->isMidnightTernary($context->file, $context->node)
            : $this->isMidnightMatch($context->file, $context->node);
        if (!$matches) {
            return;
        }

        $context->report(Issue::new(
            'A minute-precision midnight value is being reinterpreted as an end-of-day boundary. Verify the actual date and midnight instant before discarding temporal precision.',
            $context->node->span,
        )->withHelp(
            'Keep the date and time precision until the boundary contract is explicit; display-only conversion of an established boundary can be legitimate.',
        ));
    }

    private function isMidnightTernary(SourceFile $file, Node $node): bool
    {
        $children = $file->getChildren($node);
        $condition = $children[0] ?? null;
        $firstOutcome = $children[1] ?? null;
        $secondOutcome = $children[2] ?? null;
        if ($condition === null || $firstOutcome === null || $secondOutcome === null) {
            return false;
        }
        $equality = $this->midnightComparisonPolarity($file, $condition);
        if ($equality === null) {
            return false;
        }

        if ($equality) {
            return $this->isLiteral($file, $firstOutcome, '24:00') && $this->isMinuteFormat($file, $secondOutcome);
        }

        return $this->isMinuteFormat($file, $firstOutcome) && $this->isLiteral($file, $secondOutcome, '24:00');
    }

    private function isMidnightMatch(SourceFile $file, Node $node): bool
    {
        $children = $file->getChildren($node);
        $subject = $children[1] ?? null;
        if ($subject === null || !$this->isMinuteFormat($file, $subject)) {
            return false;
        }

        foreach ($children as $child) {
            if ($child->kind !== NodeKind::MatchArm) {
                continue;
            }
            $arm = $file->getChildren($child)[0] ?? null;
            if ($arm === null || $arm->kind !== NodeKind::MatchExpressionArm) {
                continue;
            }

            $parts = $file->getChildren($arm);
            $result = end($parts);
            if (!$result instanceof Node || !$this->isLiteral($file, $result, '24:00')) {
                continue;
            }

            array_pop($parts);
            foreach ($parts as $pattern) {
                if ($this->isLiteral($file, $pattern, '00:00')) {
                    return true;
                }
            }
        }

        return false;
    }

    private function midnightComparisonPolarity(SourceFile $file, Node $node): ?bool
    {
        $node = LiteralValue::unwrap($file, $node);
        if ($node->kind !== NodeKind::Binary) {
            return null;
        }

        $children = $file->getChildren($node);
        $left = $children[0] ?? null;
        $operator = $children[1] ?? null;
        $right = $children[2] ?? null;
        if ($left === null || $operator === null || $right === null) {
            return null;
        }

        $operator = strtolower(trim($file->getText($operator)));
        if (!in_array($operator, ['==', '===', '!=', '!==', '<>'], true)) {
            return null;
        }

        $comparesMidnight =
            $this->isMinuteFormat($file, $left) && $this->isLiteral($file, $right, '00:00')
            || $this->isLiteral($file, $left, '00:00') && $this->isMinuteFormat($file, $right);
        if (!$comparesMidnight) {
            return null;
        }

        return in_array($operator, ['==', '==='], true);
    }

    private function isMinuteFormat(SourceFile $file, Node $node): bool
    {
        $call = CallExpression::fromExpression($file, LiteralValue::unwrap($file, $node));
        if ($call === null || !$call->isMethod()) {
            return false;
        }

        $name = $call->getName($file);
        if ($name === null || strtolower($name) !== 'format') {
            return false;
        }

        $format = $call->getArgument(0, 'format');

        return $format !== null && LiteralValue::string($file, $format->value) === 'H:i';
    }

    private function isLiteral(SourceFile $file, Node $node, string $expected): bool
    {
        return LiteralValue::string($file, $node) === $expected;
    }
}
