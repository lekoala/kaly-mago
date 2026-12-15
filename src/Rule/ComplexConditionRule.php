<?php

declare(strict_types=1);

namespace Kaly\Mago\Rule;

use InvalidArgumentException;
use Mago\Sdk\Linter\LintContext;
use Mago\Sdk\Linter\Rule;
use Mago\Sdk\Linter\RuleDefinition;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/**
 * Advisory readability signal for decisions that combine several logical
 * operators in one expression. The rule measures one decision, not the
 * cyclomatic complexity of the surrounding function.
 *
 * @mago-expect lint:cyclomatic-complexity — decision extraction and measurement branch on the PHP control-flow grammar.
 * @mago-expect lint:kan-defect — the score follows syntax-node classification, not a business workflow.
 * @mago-expect lint:too-many-methods — small syntax predicates keep the control-flow cases explicit.
 */
final class ComplexConditionRule implements Rule
{
    public const string CODE = 'kaly/complex-condition';

    private const array CONJUNCTIONS = ['&&', 'and'];
    private const array DISJUNCTIONS = ['||', 'or'];
    private const array LOGICAL_OPERATORS = ['&&', 'and', '||', 'or', 'xor'];

    public function __construct(
        private readonly ?int $operatorThreshold = null,
        private readonly int $mixedOperatorThreshold = 4,
    ) {
        if ($this->operatorThreshold !== null && $this->operatorThreshold < 2 || $this->mixedOperatorThreshold < 2) {
            throw new InvalidArgumentException('Complex-condition thresholds must be at least 2.');
        }
    }

    public function getDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            code: self::CODE,
            name: 'Complex condition',
            description: 'Advisory diagnostic for decisions combining several logical operators.',
            defaultLevel: Level::Help,
            defaultEnabled: false,
            targets: [NodeKind::If, NodeKind::While, NodeKind::DoWhile, NodeKind::For, NodeKind::Conditional],
        );
    }

    public function lint(LintContext $context): void
    {
        foreach ($this->decisionExpressions($context->file, $context->node) as $expression) {
            $statistics = $this->logicalStatistics($context->file, $expression);
            $operators = $statistics['operators'];
            $mixed = $statistics['mixed'];
            $longChain = $this->operatorThreshold !== null && $operators >= $this->operatorThreshold;
            $mixedGroups = $mixed && $operators >= $this->mixedOperatorThreshold;
            if (!$longChain && !$mixedGroups) {
                continue;
            }

            $reason = "This decision combines {$operators} logical operators";
            if ($mixed) {
                $reason .= ' and mixes conjunction with disjunction';
            }
            if ($statistics['compoundNegation']) {
                $reason .= ', including a negated logical group';
            }

            $context->report(Issue::new($reason . '.', $expression->span)->withHelp(
                'Consider whether making the individual decisions explicit would lower the reading cost.',
            ));
        }
    }

    /**
     * @return list<Node>
     */
    private function decisionExpressions(SourceFile $file, Node $node): array
    {
        return match ($node->kind) {
            NodeKind::If => $this->ifDecisionExpressions($file, $node),
            NodeKind::While => $this->childExpression($file, $node, 1),
            NodeKind::DoWhile => $this->doWhileDecisionExpressions($file, $node),
            NodeKind::For => $this->forDecisionExpressions($file, $node),
            NodeKind::Conditional => $this->childExpression($file, $node, 0),
            default => [],
        };
    }

    /**
     * @return list<Node>
     */
    private function ifDecisionExpressions(SourceFile $file, Node $node): array
    {
        $expressions = $this->childExpression($file, $node, 1);
        foreach ([NodeKind::IfStatementBodyElseIfClause, NodeKind::IfColonDelimitedBodyElseIfClause] as $kind) {
            foreach ($file->getDescendants($node, $kind) as $clause) {
                if (!$this->belongsToIf($file, $node, $clause)) {
                    continue;
                }
                foreach ($file->getChildren($clause) as $child) {
                    if ($child->kind === NodeKind::Expression) {
                        $expressions[] = $child;
                        break;
                    }
                }
            }
        }

        return $expressions;
    }

    private function belongsToIf(SourceFile $file, Node $if, Node $clause): bool
    {
        foreach ($file->getAncestors($clause) as $ancestor) {
            if ($ancestor->kind !== NodeKind::If) {
                continue;
            }

            return $ancestor->id === $if->id;
        }

        return false;
    }

    /**
     * @return list<Node>
     */
    private function childExpression(SourceFile $file, Node $node, int $index): array
    {
        $child = $file->getChildren($node)[$index] ?? null;

        return $child !== null && $child->kind === NodeKind::Expression ? [$child] : [];
    }

    /**
     * @return list<Node>
     */
    private function doWhileDecisionExpressions(SourceFile $file, Node $node): array
    {
        $expressions = [];
        foreach ($file->getChildren($node) as $child) {
            if ($child->kind === NodeKind::Expression) {
                $expressions[] = $child;
            }
        }

        return $expressions === [] ? [] : [$expressions[count($expressions) - 1]];
    }

    /**
     * `for` omits empty initializer, condition and increment slots from the
     * concrete tree. Logical operators almost never belong to a useful
     * initializer or increment, so use that shape instead of reconstructing
     * the exact semicolon positions.
     *
     * @return list<Node>
     */
    private function forDecisionExpressions(SourceFile $file, Node $node): array
    {
        $expressions = [];
        foreach ($file->getChildren($node) as $child) {
            if ($child->kind !== NodeKind::Expression || !$this->containsLogicalOperator($file, $child)) {
                continue;
            }
            $inner = $this->unwrap($file, $child);
            if (in_array($inner->kind, [NodeKind::Assignment, NodeKind::UnaryPrefix, NodeKind::UnaryPostfix], true)) {
                continue;
            }
            $expressions[] = $child;
        }

        return $expressions;
    }

    /**
     * @return array{operators: int, mixed: bool, compoundNegation: bool}
     */
    private function logicalStatistics(SourceFile $file, Node $root): array
    {
        $operators = 0;
        $conjunctions = 0;
        $disjunctions = 0;
        $compoundNegation = false;
        $stack = [$root];
        while (($node = array_pop($stack)) !== null) {
            if ($node !== $root && $this->isIndependentExpressionScope($node)) {
                continue;
            }

            if ($node->kind === NodeKind::BinaryOperator) {
                $operator = strtolower(trim($file->getText($node)));
                if (in_array($operator, self::LOGICAL_OPERATORS, true)) {
                    $operators++;
                    if (in_array($operator, self::CONJUNCTIONS, true)) {
                        $conjunctions++;
                    }
                    if (in_array($operator, self::DISJUNCTIONS, true)) {
                        $disjunctions++;
                    }
                }
            }
            if ($node->kind === NodeKind::UnaryPrefix && $this->isNegatedLogicalGroup($file, $node)) {
                $compoundNegation = true;
            }

            $children = $file->getChildren($node);
            for ($index = count($children) - 1; $index >= 0; --$index) {
                $stack[] = $children[$index];
            }
        }

        return [
            'operators' => $operators,
            'mixed' => $conjunctions > 0 && $disjunctions > 0,
            'compoundNegation' => $compoundNegation,
        ];
    }

    private function containsLogicalOperator(SourceFile $file, Node $root): bool
    {
        return $this->logicalStatistics($file, $root)['operators'] > 0;
    }

    private function isNegatedLogicalGroup(SourceFile $file, Node $node): bool
    {
        $children = $file->getChildren($node);
        if (count($children) !== 2 || trim($file->getText($children[0])) !== '!') {
            return false;
        }

        $operand = $this->unwrap($file, $children[1]);
        if ($operand->kind !== NodeKind::Binary) {
            return false;
        }
        $binary = $file->getChildren($operand);
        $operatorNode = $binary[1] ?? null;
        $operator = $operatorNode === null ? '' : strtolower(trim($file->getText($operatorNode)));

        return in_array($operator, self::LOGICAL_OPERATORS, true);
    }

    private function unwrap(SourceFile $file, Node $node): Node
    {
        while (in_array($node->kind, [NodeKind::Expression, NodeKind::Parenthesized], true)) {
            $next = $file->getChildren($node)[0] ?? null;
            if ($next === null) {
                break;
            }
            $node = $next;
        }

        return $node;
    }

    private function isIndependentExpressionScope(Node $node): bool
    {
        return in_array(
            $node->kind,
            [NodeKind::Closure, NodeKind::ArrowFunction, NodeKind::Function, NodeKind::Method, NodeKind::AnonymousClass],
            true,
        );
    }
}
