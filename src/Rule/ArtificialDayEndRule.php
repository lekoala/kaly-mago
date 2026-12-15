<?php

declare(strict_types=1);

namespace Kaly\Mago\Rule;

use Kaly\Mago\Internal\LiteralValue;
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
 * Advisory readability signal for precision-dependent end-of-day timestamps.
 * The recognized syntax is deliberately narrow: `setTime(23, 59, 59)` and
 * DateTime constructor strings ending at that artificial clock time.
 *
 * @mago-expect lint:cyclomatic-complexity — call signatures, named arguments and constructor strings have distinct grammar branches.
 * @mago-expect lint:kan-defect — the score follows syntax-node classification, not a business workflow.
 */
final class ArtificialDayEndRule implements Rule
{
    public const string CODE = 'kaly/artificial-day-end';

    private const string ARTIFICIAL_DAY_END = '/(?:^|[\sTt])23:59:59(?:\.(?:0{1,6}|9{1,6}))?$/';
    private const string ARTIFICIAL_DAY_END_SUFFIX = '/[\sTt]23:59:59(?:\.(?:0{1,6}|9{1,6}))?$/';

    public function getDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            code: self::CODE,
            name: 'Artificial day end',
            description: 'Advisory diagnostic for precision-dependent end-of-day timestamps.',
            defaultLevel: Level::Help,
            defaultEnabled: false,
            targets: [NodeKind::MethodCall, NodeKind::NullSafeMethodCall, NodeKind::Instantiation],
        );
    }

    public function lint(LintContext $context): void
    {
        $isArtificial = in_array($context->node->kind, [NodeKind::MethodCall, NodeKind::NullSafeMethodCall], true)
            ? $this->isArtificialSetTime($context->file, $context->node)
            : $this->isArtificialInstantiation($context->file, $context->node);
        if (!$isArtificial) {
            return;
        }

        $context->report(Issue::new(
            'This expression constructs an artificial end-of-day timestamp. Check whether an exclusive boundary at the following local midnight would better express the intended range.',
            $context->node->span,
        )->withHelp(
            'For a date range, change the boundary and comparison together; do not keep an inclusive comparison with the following midnight.',
        ));
    }

    private function isArtificialSetTime(SourceFile $file, Node $node): bool
    {
        $call = CallExpression::fromNode($file, $node);
        $name = $call->getName($file);
        if ($name === null || strtolower($name) !== 'settime') {
            return false;
        }

        foreach ($call->arguments as $argument) {
            if ($argument->unpacked) {
                return false;
            }
        }

        $microsecond = $call->getArgument(3, 'microsecond');
        if ($microsecond !== null) {
            $value = LiteralValue::decimalInteger($file, $microsecond->value);
            if ($value !== 0 && $value !== 999_999) {
                return false;
            }
        }

        return (
            $this->argumentInteger($file, $call, 0, 'hour') === 23
            && $this->argumentInteger($file, $call, 1, 'minute') === 59
            && $this->argumentInteger($file, $call, 2, 'second') === 59
        );
    }

    private function argumentInteger(SourceFile $file, CallExpression $call, int $position, string $name): ?int
    {
        $argument = $call->getArgument($position, $name);

        return $argument === null ? null : LiteralValue::decimalInteger($file, $argument->value);
    }

    private function isArtificialInstantiation(SourceFile $file, Node $node): bool
    {
        $class = $this->directChild($file, $node, NodeKind::Expression);
        if ($class === null) {
            return false;
        }

        $className = NameResolver::className($file, $class);
        if ($className !== 'datetime' && $className !== 'datetimeimmutable') {
            return false;
        }

        $datetime = $this->datetimeArgument($file, $node);
        if ($datetime === null) {
            return false;
        }

        $literal = LiteralValue::string($file, $datetime);
        if ($literal !== null) {
            return preg_match(self::ARTIFICIAL_DAY_END, $literal) === 1;
        }

        $suffix = $this->concatenatedStringSuffix($file, $datetime);
        if ($suffix === null) {
            return false;
        }

        return preg_match(self::ARTIFICIAL_DAY_END_SUFFIX, $suffix) === 1;
    }

    private function concatenatedStringSuffix(SourceFile $file, Node $node): ?string
    {
        $literal = LiteralValue::string($file, $node);
        if ($literal !== null) {
            return $literal;
        }

        $node = LiteralValue::unwrap($file, $node);
        if ($node->kind !== NodeKind::Binary) {
            return null;
        }

        $children = $file->getChildren($node);
        $left = $children[0] ?? null;
        $operator = $children[1] ?? null;
        $right = $children[2] ?? null;
        if ($left === null || $operator === null || $right === null || trim($file->getText($operator)) !== '.') {
            return null;
        }

        $rightSuffix = $this->concatenatedStringSuffix($file, $right);
        if ($rightSuffix === null) {
            return null;
        }

        return ($this->concatenatedStringSuffix($file, $left) ?? '') . $rightSuffix;
    }

    private function datetimeArgument(SourceFile $file, Node $instantiation): ?Node
    {
        $argumentList = $this->directChild($file, $instantiation, NodeKind::ArgumentList);
        if ($argumentList === null) {
            return null;
        }

        foreach ($file->getChildren($argumentList) as $argument) {
            $variant = $file->getChildren($argument)[0] ?? null;
            if ($variant === null) {
                continue;
            }

            $parts = $file->getChildren($variant);
            if ($variant->kind === NodeKind::PositionalArgument) {
                return $parts[0] ?? null;
            }
            if ($variant->kind !== NodeKind::NamedArgument) {
                return null;
            }

            $name = $parts[0] ?? null;
            if ($name !== null && strtolower(trim($file->getText($name))) === 'datetime') {
                return $parts[1] ?? null;
            }
            continue;
        }

        return null;
    }

    private function directChild(SourceFile $file, Node $node, NodeKind $kind): ?Node
    {
        foreach ($file->getChildren($node) as $child) {
            if ($child->kind === $kind) {
                return $child;
            }
        }

        return null;
    }
}
