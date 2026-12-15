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
 * Advisory readability signal for timestamp arithmetic compared with a
 * day-sized elapsed-second limit. The rule does not decide whether the
 * business contract is calendar-relative; it makes the unit ambiguity visible.
 *
 * @mago-expect lint:cyclomatic-complexity — the comparison, subtraction and multiplication grammar branches stay explicit.
 */
final class CivilDayDurationComparisonRule implements Rule
{
    public const string CODE = 'kaly/civil-day-duration-comparison';

    private const int DAY_SECONDS = 86_400;
    private const array COMPARISON_OPERATORS = ['<', '<=', '>', '>=', '==', '!=', '===', '!==', '<>'];

    public function getDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            code: self::CODE,
            name: 'Civil day duration comparison',
            description: 'Advisory diagnostic for timestamp differences compared with day-sized second limits.',
            defaultLevel: Level::Help,
            defaultEnabled: false,
            targets: [NodeKind::Binary],
        );
    }

    public function lint(LintContext $context): void
    {
        $file = $context->file;
        $comparison = $this->binaryParts($file, $context->node);
        if ($comparison === null || !in_array($comparison['operator'], self::COMPARISON_OPERATORS, true)) {
            return;
        }

        $timestampAgainstDays =
            $this->isTimestampSubtraction($file, $comparison['left']) && $this->isDaySizedLimit($file, $comparison['right']);
        $daysAgainstTimestamp =
            $this->isDaySizedLimit($file, $comparison['left']) && $this->isTimestampSubtraction($file, $comparison['right']);
        if (!$timestampAgainstDays && !$daysAgainstTimestamp) {
            return;
        }

        $context->report(Issue::new(
            'This comparison measures elapsed seconds against a day-based limit. Check whether the contract counts civil days or elapsed time.',
            $context->node->span,
        )->withHelp('If the limit is calendar-relative, consider computing a named calendar boundary before comparing.'));
    }

    /**
     * @return null|array{left: Node, operator: string, right: Node}
     */
    private function binaryParts(SourceFile $file, Node $node): ?array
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

        return [
            'left' => $left,
            'operator' => strtolower(trim($file->getText($operator))),
            'right' => $right,
        ];
    }

    private function isTimestampSubtraction(SourceFile $file, Node $node): bool
    {
        $parts = $this->binaryParts($file, $node);
        if ($parts === null || $parts['operator'] !== '-') {
            return false;
        }

        return $this->isGetTimestampCall($file, $parts['left']) && $this->isGetTimestampCall($file, $parts['right']);
    }

    private function isGetTimestampCall(SourceFile $file, Node $node): bool
    {
        $call = CallExpression::fromExpression($file, LiteralValue::unwrap($file, $node));
        if ($call === null || !$call->isMethod() || $call->arguments !== []) {
            return false;
        }

        $name = $call->getName($file);

        return $name !== null && strtolower($name) === 'gettimestamp';
    }

    private function isDaySizedLimit(SourceFile $file, Node $node): bool
    {
        if (LiteralValue::decimalInteger($file, $node) === self::DAY_SECONDS) {
            return true;
        }

        $parts = $this->binaryParts($file, $node);
        if ($parts === null || $parts['operator'] !== '*') {
            return false;
        }

        return (
            LiteralValue::decimalInteger($file, $parts['left']) === self::DAY_SECONDS
            || LiteralValue::decimalInteger($file, $parts['right']) === self::DAY_SECONDS
        );
    }
}
