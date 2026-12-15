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
 * Advisory readability signal for writes and for calls whose names usually
 * describe a state change when they are embedded in a short-circuit decision
 * or a value selection. A call name is evidence for review, not proof of
 * mutation.
 *
 * @mago-expect lint:cyclomatic-complexity — the rule classifies call names and expression contexts explicitly.
 * @mago-expect lint:kan-defect — the score follows syntax-node classification, not a business workflow.
 */
final class HiddenMutationRule implements Rule
{
    public const string CODE = 'kaly/hidden-mutation';

    private const array LOGICAL_OPERATORS = ['&&', '||', 'and', 'or'];

    /** @var list<string> */
    private readonly array $mutatingVerbs;

    /**
     * @param list<string> $mutatingVerbs Verb prefixes matched at a meaningful name boundary
     */
    public function __construct(array $mutatingVerbs = [
        'save',
        'insert',
        'update',
        'delete',
        'remove',
        'consume',
        'claim',
        'persist',
        'flush',
    ])
    {
        $verbs = [];
        foreach ($mutatingVerbs as $verb) {
            $verb = strtolower(trim($verb));
            if ($verb !== '') {
                $verbs[] = $verb;
            }
        }
        $this->mutatingVerbs = array_values(array_unique($verbs));
    }

    public function getDefinition(): RuleDefinition
    {
        return new RuleDefinition(
            code: self::CODE,
            name: 'Hidden mutation',
            description: 'Advisory diagnostic for writes and potentially mutating calls embedded in decisions or value selections.',
            defaultLevel: Level::Help,
            defaultEnabled: false,
            targets: [
                NodeKind::FunctionCall,
                NodeKind::MethodCall,
                NodeKind::NullSafeMethodCall,
                NodeKind::StaticMethodCall,
                // Binary and Conditional roots expose the ancestors needed for embedding classification.
                NodeKind::Binary,
                NodeKind::Conditional,
                NodeKind::Assignment,
                NodeKind::UnaryPrefix,
                NodeKind::UnaryPostfix,
            ],
        );
    }

    public function lint(LintContext $context): void
    {
        $file = $context->file;
        if ($this->isSyntacticMutation($file, $context->node)) {
            $embedding = $this->embeddingContext($file, $context->node);
            $isLogicalAssignment = $context->node->kind === NodeKind::Assignment && $embedding === 'logical';
            if ($embedding === null || $isLogicalAssignment) {
                // Logical assignments are omitted: decision cases belong to no-assign-in-condition,
                // while rarer logical value selections are not worth a second condition classifier.
                return;
            }

            $context->report(Issue::new(
                'Write operation inside a conditional or value-selection expression.',
                $context->node->span,
            )->withHelp(
                'Consider whether the write should be made explicit before the expression while preserving the original conditions and evaluation order.',
            ));

            return;
        }
        if (!in_array(
            $context->node->kind,
            [NodeKind::FunctionCall, NodeKind::MethodCall, NodeKind::NullSafeMethodCall, NodeKind::StaticMethodCall],
            true,
        )) {
            return;
        }

        $call = CallExpression::fromNode($file, $context->node);
        $name = $call->getName($file);
        if ($name === null || !$this->hasMutatingVerb($name) || $this->embeddingContext($file, $context->node) === null) {
            return;
        }

        $context->report(Issue::new(
            "Potential state-changing call `{$name}()` inside a conditional or value-selection expression.",
            $context->node->span,
        )->withHelp(
            'Consider whether the mutation should be made explicit while preserving the original conditions and evaluation order; the call name alone does not prove that state changes.',
        ));
    }

    private function isSyntacticMutation(SourceFile $file, Node $node): bool
    {
        if ($node->kind === NodeKind::Assignment) {
            return true;
        }
        if ($node->kind !== NodeKind::UnaryPrefix && $node->kind !== NodeKind::UnaryPostfix) {
            return false;
        }

        $children = $file->getChildren($node);
        $operatorNode = $node->kind === NodeKind::UnaryPrefix ? $children[0] ?? null : $children[count($children) - 1] ?? null;
        $operand = $node->kind === NodeKind::UnaryPrefix ? $children[1] ?? null : $children[0] ?? null;
        if ($operatorNode === null || $operand === null) {
            return false;
        }

        // A scalar cursor such as ++$index is local control flow, not a hidden state change.
        if ($this->isPlainVariable($file, $operand)) {
            return false;
        }

        return in_array(trim($file->getText($operatorNode)), ['++', '--'], true);
    }

    private function isPlainVariable(SourceFile $file, Node $node): bool
    {
        while (in_array($node->kind, [NodeKind::Expression, NodeKind::Parenthesized], true)) {
            $children = $file->getChildren($node);
            if (count($children) !== 1) {
                return false;
            }
            $node = $children[0];
        }

        return in_array($node->kind, [NodeKind::Variable, NodeKind::DirectVariable], true);
    }

    private function hasMutatingVerb(string $name): bool
    {
        $shortName = $name;
        $separator = strrpos($shortName, '\\');
        if ($separator !== false) {
            $shortName = substr($shortName, $separator + 1);
        }

        foreach ($this->mutatingVerbs as $verb) {
            if (!str_starts_with(strtolower($shortName), $verb)) {
                continue;
            }
            $length = strlen($verb);
            if (strlen($shortName) === $length) {
                return true;
            }
            $next = $shortName[$length];
            $nextCode = ord($next);
            $isUppercase = $nextCode >= ord('A') && $nextCode <= ord('Z');
            if ($next === '_' || $next === '-' || $isUppercase) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return null|'coalesce'|'logical'|'ternary'
     */
    private function embeddingContext(SourceFile $file, Node $node): ?string
    {
        $child = $node;
        while (($parent = $file->getParent($child)) !== null) {
            if ($parent->kind === NodeKind::Binary) {
                $operator = $this->binaryOperator($file, $parent);
                if ($operator === '??') {
                    return 'coalesce';
                }
                if (in_array($operator, self::LOGICAL_OPERATORS, true)) {
                    return 'logical';
                }
            }
            if ($parent->kind === NodeKind::Conditional && $this->isConditionalOutcome($file, $parent, $child)) {
                return 'ternary';
            }
            if ($this->isIndependentExpressionScope($parent)) {
                return null;
            }

            $child = $parent;
        }

        return null;
    }

    private function binaryOperator(SourceFile $file, Node $node): string
    {
        $children = $file->getChildren($node);
        $operator = $children[1] ?? null;

        return $operator === null ? '' : strtolower(trim($file->getText($operator)));
    }

    private function isConditionalOutcome(SourceFile $file, Node $conditional, Node $child): bool
    {
        $condition = $file->getChildren($conditional)[0] ?? null;

        return $condition === null || $condition->id !== $child->id;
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
