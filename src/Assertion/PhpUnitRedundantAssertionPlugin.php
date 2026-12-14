<?php

declare(strict_types=1);

namespace Kaly\Mago\Assertion;

use Mago\Sdk\Analyzer\FileAnalysisRequirement;
use Mago\Sdk\Analyzer\MethodCallAnalysisHook;
use Mago\Sdk\Analyzer\MethodTarget;
use Mago\Sdk\Analyzer\NodeAnalysisContext;
use Mago\Sdk\Analyzer\Plugin;
use Mago\Sdk\Analyzer\PluginDefinition;
use Mago\Sdk\Analyzer\PluginRegistry;
use Mago\Sdk\Analyzer\Type;
use Mago\Sdk\Analyzer\Type\IterableType;
use Mago\Sdk\Analyzer\Type\ResourceType;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\Syntax\CallArgument;
use Mago\Sdk\Syntax\CallExpression;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;
use Mago\Sdk\Syntax\TriviaKind;

/**
 * Reports PHPUnit type assertions that cannot fail according to Mago's semantic types.
 *
 * The plugin deliberately uses invocation argument types and the native type comparator. It does
 * not load PHPUnit, resolve assertion receivers itself, or infer PHP types independently.
 * `trustedValuesOnly` narrows the perimeter to literals, direct call results and local variables
 * without matching `@var` documentation or reference use, for suites that intentionally validate
 * documented runtime boundaries.
 *
 * @mago-expect lint:cyclomatic-complexity — one branch per supported PHPUnit assertion form.
 * @mago-expect lint:kan-defect — the score follows those assertion forms, not a business workflow.
 * @mago-expect lint:too-many-methods — target construction, argument decoding and reporting stay separate.
 */
final class PhpUnitRedundantAssertionPlugin implements Plugin, MethodCallAnalysisHook
{
    private const ASSERT_CLASS = 'PHPUnit\\Framework\\Assert';

    private const TYPE_ASSERTIONS = [
        'assertIsString',
        'assertIsInt',
        'assertIsFloat',
        'assertIsBool',
        'assertIsArray',
        'assertIsObject',
        'assertIsCallable',
        'assertIsIterable',
        'assertIsResource',
        'assertNull',
    ];

    private const BOOLEAN_ASSERTIONS = [
        'assertTrue',
        'assertFalse',
    ];

    private const INSTANCE_ASSERTIONS = [
        'assertInstanceOf',
        'assertNotInstanceOf',
    ];

    public function __construct(
        private readonly bool $trustedValuesOnly = false,
    ) {}

    public function getDefinition(): PluginDefinition
    {
        return new PluginDefinition(
            'kaly/phpunit',
            'PHPUnit redundant assertions',
            'Reports PHPUnit type assertions that cannot fail according to Mago semantic types',
        );
    }

    public function register(PluginRegistry $registry): void
    {
        $registry->registerMethodCallAnalysisHook($this);
    }

    /** @return list<MethodTarget> */
    public function getTargets(): array
    {
        $targets = [];
        foreach ([...self::TYPE_ASSERTIONS, 'assertNotNull', ...self::BOOLEAN_ASSERTIONS, ...self::INSTANCE_ASSERTIONS] as $method) {
            $targets[] = MethodTarget::exact(self::ASSERT_CLASS, $method);
        }

        return $targets;
    }

    /** @return list<FileAnalysisRequirement> */
    public function getRequirements(): array
    {
        return [
            FileAnalysisRequirement::ArgumentTypes,
            FileAnalysisRequirement::TargetSubtree,
            FileAnalysisRequirement::SourceText,
        ];
    }

    public function analyze(NodeAnalysisContext $context): void
    {
        $call = CallExpression::fromNode($context->source, $context->node);
        $method = $call->getName($context->source);
        if ($method === null) {
            return;
        }
        $method = $this->canonicalMethod($method);

        if (in_array($method, self::INSTANCE_ASSERTIONS, true)) {
            $this->analyzeInstanceAssertion($context, $call, $method);
            return;
        }

        if (in_array($method, self::BOOLEAN_ASSERTIONS, true)) {
            $this->analyzeBooleanAssertion($context, $call, $method);
            return;
        }

        $actual = $this->argument($call, 0, 'actual');
        if ($actual === null) {
            return;
        }

        $actualType = $context->argumentTypes[$actual->index] ?? null;
        if ($actualType === null || !$this->canReportValue($context, $actual->value, $actualType)) {
            return;
        }

        if ($method === 'assertNotNull') {
            if (!$context->types->canBeIdentical($actualType, Type::null())) {
                $this->report($context, $actual, $method, 'the value cannot be null');
            }
            return;
        }

        if (!in_array($method, self::TYPE_ASSERTIONS, true)) {
            return;
        }

        $redundant = $method === 'assertIsCallable'
            ? $context->types->isContainedBy($actualType, Type::namedObject('Closure'))
            : $context->types->isContainedBy($actualType, $this->targetType($method));
        if ($redundant) {
            $this->report($context, $actual, $method, 'the value is already ' . $this->targetDescription($method));
        }
    }

    private function analyzeBooleanAssertion(NodeAnalysisContext $context, CallExpression $call, string $method): void
    {
        $actual = $this->argument($call, 0, 'condition');
        if ($actual === null) {
            return;
        }

        $actualType = $context->argumentTypes[$actual->index] ?? null;
        if ($actualType === null || !$this->canReportValue($context, $actual->value, $actualType)) {
            return;
        }

        $expected = $method === 'assertTrue';
        $expectedType = $expected ? Type::true() : Type::false();
        if (
            $actualType->getLiteralBool() === $expected
            || $context->types->isContainedBy($actualType, $expectedType)
            || $this->isBooleanLiteral($context, $actual->value, $expected)
        ) {
            $this->report($context, $actual, $method, 'the value is already ' . ($expected ? 'true' : 'false'));
        }
    }

    private function analyzeInstanceAssertion(NodeAnalysisContext $context, CallExpression $call, string $method): void
    {
        $expected = $this->argument($call, 0, 'expected');
        $actual = $this->argument($call, 1, 'actual');
        if ($expected === null || $actual === null) {
            return;
        }

        $expectedType = $context->argumentTypes[$expected->index] ?? null;
        $actualType = $context->argumentTypes[$actual->index] ?? null;
        $class = $expectedType?->getLiteralClassString();
        if ($actualType === null || $class === null || !$this->canReportValue($context, $actual->value, $actualType)) {
            return;
        }

        $target = Type::namedObject($class);
        if ($method === 'assertInstanceOf') {
            if ($context->types->isContainedBy($actualType, $target)) {
                $this->report($context, $actual, $method, 'the value is already an instance of `' . $class . '`');
            }
            return;
        }

        if (!$context->types->canBeIdentical($actualType, $target)) {
            $this->report($context, $actual, $method, 'the value cannot be an instance of `' . $class . '`');
        }
    }

    private function argument(CallExpression $call, int $index, string $name): ?CallArgument
    {
        $argument = $call->getArgument($index, $name);

        return $argument === null || $argument->unpacked ? null : $argument;
    }

    private function targetType(string $method): Type
    {
        return match ($method) {
            'assertIsString' => Type::string(),
            'assertIsInt' => Type::int(),
            'assertIsFloat' => Type::float(),
            'assertIsBool' => Type::bool(),
            'assertIsArray' => Type::array(Type::union(Type::int(), Type::string()), Type::mixed()),
            'assertIsObject' => Type::object(),
            'assertIsIterable' => Type::fromAtomic(new IterableType(Type::mixed(), Type::mixed(), [])),
            'assertIsResource' => Type::fromAtomic(new ResourceType(null)),
            'assertNull' => Type::null(),
            default => Type::mixed(),
        };
    }

    private function targetDescription(string $method): string
    {
        return match ($method) {
            'assertIsString' => 'a string',
            'assertIsInt' => 'an int',
            'assertIsFloat' => 'a float',
            'assertIsBool' => 'a bool',
            'assertIsArray' => 'an array',
            'assertIsObject' => 'an object',
            'assertIsCallable' => 'callable',
            'assertIsIterable' => 'iterable',
            'assertIsResource' => 'a resource',
            'assertNull' => 'null',
            default => 'the asserted type',
        };
    }

    private function canonicalMethod(string $method): string
    {
        foreach ([
            ...self::TYPE_ASSERTIONS,
            'assertNotNull',
            ...self::BOOLEAN_ASSERTIONS,
            ...self::INSTANCE_ASSERTIONS,
        ] as $supportedMethod) {
            if (strcasecmp($method, $supportedMethod) === 0) {
                return $supportedMethod;
            }
        }

        return $method;
    }

    private function canReportValue(NodeAnalysisContext $context, Node $value, Type $actualType): bool
    {
        if (!$this->trustedValuesOnly) {
            return true;
        }

        $value = $this->unparenthesized($context->source, $value);

        return match ($value->kind) {
            NodeKind::Literal, NodeKind::LiteralFloat, NodeKind::LiteralInteger, NodeKind::LiteralString, NodeKind::Call => true,
            NodeKind::Variable => $this->isTrustedVariable($context, $value, $actualType),
            default => false,
        };
    }

    private function isTrustedVariable(NodeAnalysisContext $context, Node $value, Type $actualType): bool
    {
        if ($actualType->flags->byReference) {
            return false;
        }

        $text = trim($context->source->getText($value));
        if (!preg_match('/^\$([A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*)$/', $text, $match)) {
            return false;
        }

        $name = $match[1];

        return !$this->hasVarAnnotation($context->source, $name) && !$this->hasReferenceSyntax($context->source, $name);
    }

    private function hasVarAnnotation(SourceFile $source, string $name): bool
    {
        foreach ($source->getTrivia() as $trivia) {
            if ($trivia->kind !== TriviaKind::DocBlockComment) {
                continue;
            }

            $pattern = '/@var\s+.+?\s+\$' . preg_quote($name, '/') . '\b/s';
            if (preg_match($pattern, $source->getText($trivia->span)) === 1) {
                return true;
            }
        }

        return false;
    }

    private function hasReferenceSyntax(SourceFile $source, string $name): bool
    {
        return preg_match('/&\s*\$' . preg_quote($name, '/') . '\b/', $source->contents) === 1;
    }

    private function unparenthesized(SourceFile $source, Node $node): Node
    {
        while ($node->kind === NodeKind::Parenthesized || $node->kind === NodeKind::Expression) {
            $child = $source->getChildren($node)[0] ?? null;
            if ($child === null) {
                return $node;
            }
            $node = $child;
        }

        return $node;
    }

    private function isBooleanLiteral(NodeAnalysisContext $context, Node $value, bool $expected): bool
    {
        $value = $this->unparenthesized($context->source, $value);
        if ($value->kind !== NodeKind::Literal) {
            return false;
        }

        return strtolower(trim($context->source->getText($value))) === ($expected ? 'true' : 'false');
    }

    private function report(NodeAnalysisContext $context, CallArgument $actual, string $method, string $reason): void
    {
        $context->report(
            Level::Warning,
            'redundant-assertion',
            Issue::new("PHPUnit `{$method}()` is redundant because {$reason}.", $actual->value->span)->withHelp(
                'Remove the assertion when it only restates an already trusted static contract; '
                . 'suppress this diagnostic explicitly when the assertion validates an untrusted runtime boundary.',
            ),
        );
    }
}
