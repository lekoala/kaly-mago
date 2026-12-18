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
use Mago\Sdk\Analyzer\Type\MixedType;
use Mago\Sdk\Analyzer\Type\NamedObjectType;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\Syntax\CallArgument;
use Mago\Sdk\Syntax\CallExpression;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\SourceFile;

/**
 * Reports kaly-tests expectation methods that cannot fail according to Mago's semantic types.
 *
 * The preferred fact is the `TActual` parameter of `Expectation<TActual>`. Current
 * kaly-tests metadata can narrow that receiver natively through `@this-out`; the plugin uses
 * the original explicit chain input only to preserve unreachable-chain semantics before consuming
 * that receiver fact. For consumers of older versions, it follows the explicit public `expect()`
 * chain and evaluates earlier links with kaly-tests semantics: positive type expectations narrow
 * the continuing chain, while an impossible link makes later links unreachable. Native metadata is
 * authoritative for narrowing; this local chain model only preserves redundancy, reachability and
 * old-release compatibility facts that Mago does not expose. `trustedValuesOnly`
 * applies the same conservative documented-runtime-boundary perimeter as the PHPUnit integration
 * when the original `expect()` argument is visible in the analyzed chain.
 *
 * @mago-expect lint:cyclomatic-complexity — the chain and assertion forms each require explicit semantic branches.
 * @mago-expect lint:kan-defect — the score follows those assertion forms, not a business workflow.
 * @mago-expect lint:too-many-methods — chain extraction, generic extraction and target construction stay separate.
 */
final class KalyTestsRedundantAssertionPlugin implements Plugin, MethodCallAnalysisHook
{
    private const EXPECTATION_CLASS = 'Kaly\\Tests\\Assertion\\Expectation';
    private const EXPECT_FUNCTION = 'Kaly\\Tests\\expect';

    private const TYPE_ASSERTIONS = [
        'toBeString',
        'toBeInt',
        'toBeFloat',
        'toBeArray',
        'toBeBool',
        'toBeNull',
    ];

    private readonly TrustedValueFilter $trustedValueFilter;

    /** Methods that return the same expectation in the public kaly-tests API. */
    private const CHAIN_METHODS = [
        'toBe',
        'notToBe',
        'toEqual',
        'notToEqual',
        'toBeTrue',
        'toBeFalse',
        'toBeNull',
        'notToBeNull',
        'toBeInstanceOf',
        'toBeEmpty',
        'notToBeEmpty',
        'toHaveCount',
        'toContain',
        'notToContain',
        'toHaveKey',
        'notToHaveKey',
        'toMatch',
        'toStartWith',
        'toEndWith',
        'toBeGreaterThan',
        'toBeGreaterThanOrEqual',
        'toBeLessThan',
        'toBeLessThanOrEqual',
        'toBeString',
        'toBeInt',
        'toBeFloat',
        'toBeArray',
        'toBeBool',
        'toBeFile',
        'toBeDirectory',
        'toThrow',
    ];

    public function __construct(
        private readonly bool $trustedValuesOnly = false,
    ) {
        $this->trustedValueFilter = new TrustedValueFilter();
    }

    public function getDefinition(): PluginDefinition
    {
        return new PluginDefinition(
            'kaly/kaly-tests',
            'kaly-tests redundant assertions',
            'Reports kaly-tests type expectations that cannot fail according to Mago semantic types',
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
        foreach ([...self::TYPE_ASSERTIONS, 'notToBeNull', 'toBeInstanceOf'] as $method) {
            $targets[] = MethodTarget::exact(self::EXPECTATION_CLASS, $method);
        }

        return $targets;
    }

    /** @return list<FileAnalysisRequirement> */
    public function getRequirements(): array
    {
        return [
            FileAnalysisRequirement::ArgumentTypes,
            FileAnalysisRequirement::ReceiverType,
            FileAnalysisRequirement::TargetSubtree,
            FileAnalysisRequirement::SourceText,
        ];
    }

    public function analyze(NodeAnalysisContext $context): void
    {
        $call = CallExpression::fromNode($context->source, $context->node);
        $method = $call->getName($context->source);
        if ($method === null || $call->receiver === null) {
            return;
        }
        $method = $this->canonicalMethod($method);

        $chain = $this->chainFacts($context, $call->receiver);
        $receiverActualType = $this->genericActualType($context->receiverType);
        $chainActualType = $chain['actualType'];
        $actualType = $chainActualType ?? $receiverActualType;
        if ($actualType === null) {
            return;
        }

        if ($this->trustedValuesOnly) {
            $actualNode = $chain['actualNode'];
            if ($actualNode === null || !$this->trustedValueFilter->canReportValue($context->source, $actualNode, $actualType)) {
                return;
            }
        }

        $nullExcluded = false;
        $objectRequired = false;
        if ($chainActualType !== null) {
            // Evaluate reachability from the original expect() input, then use
            // the receiver already narrowed by newer @this-out metadata when
            // available. This keeps chains impossible under the modeled links
            // silent without losing facts the plugin does not model itself.
            [$chainNarrowedType, $nullExcluded, $objectRequired, $reachable] = $this->applyEarlierChainLinks(
                $context,
                $chainActualType,
                $chain['links'],
            );
            if (!$reachable) {
                return;
            }

            $actualType = $receiverActualType !== null && !$this->isMixed($receiverActualType) ? $receiverActualType : $chainNarrowedType;
        }

        if ($method === 'notToBeNull') {
            if ($nullExcluded || !$context->types->canBeIdentical($actualType, Type::null())) {
                $this->report($context, $call, $method, 'the expected value cannot be null');
            }
            return;
        }

        if ($method === 'toBeInstanceOf') {
            $this->analyzeInstanceExpectation($context, $call, $actualType);
            return;
        }

        if (!in_array($method, self::TYPE_ASSERTIONS, true)) {
            return;
        }

        if ($objectRequired || $method === 'toBeNull' && $nullExcluded) {
            return;
        }

        $target = $this->targetType($method);
        if ($context->types->isContainedBy($actualType, $target)) {
            $this->report($context, $call, $method, 'the expected value is already ' . $this->targetDescription($method));
        }
    }

    private function analyzeInstanceExpectation(NodeAnalysisContext $context, CallExpression $call, Type $actualType): void
    {
        $expected = $this->argument($call, 0, 'class');
        if ($expected === null) {
            return;
        }

        $expectedType = $context->argumentTypes[$expected->index] ?? null;
        $class = $expectedType?->getLiteralClassString();
        if ($class === null) {
            return;
        }

        if ($context->types->isContainedBy($actualType, Type::namedObject($class))) {
            $this->report($context, $call, 'toBeInstanceOf', 'the expected value is already an instance of `' . $class . '`');
        }
    }

    /**
     * @param list<array{method: string, target: Type|null}> $links
     *
     * @return array{Type, bool, bool, bool}
     */
    private function applyEarlierChainLinks(NodeAnalysisContext $context, Type $actualType, array $links): array
    {
        $nullExcluded = false;
        $objectRequired = false;
        $instanceTargets = [];
        $reachable = true;
        foreach ($links as $link) {
            if (!$reachable) {
                break;
            }

            $method = $link['method'];
            $target = $link['target'];
            if ($method === 'notToBeNull') {
                if ($nullExcluded || !$context->types->canBeIdentical($actualType, Type::null())) {
                    continue;
                }
                if ($context->types->isContainedBy($actualType, Type::null())) {
                    $reachable = false;
                    continue;
                }

                $nullExcluded = true;
                continue;
            }

            if ($target === null) {
                continue;
            }
            if ($method === 'toBeNull' && $nullExcluded) {
                $reachable = false;
                continue;
            }
            if ($context->types->isContainedBy($actualType, $target)) {
                continue;
            }
            if (!$context->types->canBeIdentical($actualType, $target)) {
                $reachable = false;
                continue;
            }
            if ($method === 'toBeInstanceOf') {
                foreach ($instanceTargets as $instanceTarget) {
                    if (!$context->types->canBeIdentical($instanceTarget, $target)) {
                        $reachable = false;
                        continue 2;
                    }
                }
                $instanceTargets[] = $target;
                $nullExcluded = true;
                $objectRequired = true;
                continue;
            }
            if ($objectRequired) {
                $reachable = false;
                continue;
            }

            $actualType = $target;
            $nullExcluded = !$context->types->canBeIdentical($actualType, Type::null());
        }

        return [$actualType, $nullExcluded, $objectRequired, $reachable];
    }

    /**
     * Follows only the explicit public expectation chain. The returned links are in execution order.
     *
     * @return array{actualType: Type|null, actualNode: Node|null, links: list<array{method: string, target: Type|null}>}
     */
    private function chainFacts(NodeAnalysisContext $context, ?Node $receiver): array
    {
        $actualType = null;
        $actualNode = null;
        $links = [];
        $current = $receiver;
        for ($depth = 0; $current !== null && $depth < 32; $depth++) {
            $call = CallExpression::fromExpression($context->source, $current);
            if ($call === null) {
                break;
            }

            if ($call->isFunction()) {
                if ($this->isExpectFunction($context->source, $call)) {
                    $actual = $this->argument($call, 0, 'actual');
                    $actualNode = $actual?->value;
                    $actualType = $actual === null ? null : $context->analysis->getExpressionType($actual->value);
                }
                break;
            }

            if (!$call->isMethod() || $call->receiver === null) {
                break;
            }

            $method = $call->getName($context->source);
            if ($method === null) {
                break;
            }
            $method = $this->canonicalMethod($method);
            if (!in_array($method, self::CHAIN_METHODS, true)) {
                break;
            }

            $innerReceiverType = $context->analysis->getExpressionType($call->receiver);
            if (!$this->isExpectationType($innerReceiverType)) {
                break;
            }

            $links[] = [
                'method' => $method,
                'target' => $this->chainLinkTarget($context, $call, $method),
            ];
            $current = $call->receiver;
        }

        return [
            'actualType' => $actualType,
            'actualNode' => $actualNode,
            'links' => array_reverse($links),
        ];
    }

    private function chainLinkTarget(NodeAnalysisContext $context, CallExpression $call, string $method): ?Type
    {
        if (in_array($method, self::TYPE_ASSERTIONS, true)) {
            return $this->targetType($method);
        }
        if ($method !== 'toBeInstanceOf') {
            return null;
        }

        $expected = $this->argument($call, 0, 'class');
        if ($expected === null) {
            return null;
        }

        $class = $context->analysis->getExpressionType($expected->value)?->getLiteralClassString();

        return $class === null ? null : Type::namedObject($class);
    }

    private function genericActualType(?Type $receiverType): ?Type
    {
        if ($receiverType === null || count($receiverType->atomicTypes) !== 1) {
            return null;
        }

        $atomic = $receiverType->atomicTypes[0];
        if (!$atomic instanceof NamedObjectType || $atomic->name !== self::EXPECTATION_CLASS) {
            return null;
        }

        $parameters = $atomic->parameters;

        return count($parameters ?? []) === 1 ? $parameters[0] : null;
    }

    private function isExpectFunction(SourceFile $source, CallExpression $call): bool
    {
        $resolved = $source->getResolvedName($call->callee);
        if ($resolved !== null) {
            return strcasecmp(ltrim($resolved->name, '\\'), self::EXPECT_FUNCTION) === 0;
        }

        $name = $call->getName($source);

        return $name !== null && strcasecmp(ltrim($name, '\\'), self::EXPECT_FUNCTION) === 0;
    }

    private function isExpectationType(?Type $type): bool
    {
        if ($type === null || count($type->atomicTypes) !== 1) {
            return false;
        }

        $atomic = $type->atomicTypes[0];

        return $atomic instanceof NamedObjectType && $atomic->name === self::EXPECTATION_CLASS;
    }

    private function canonicalMethod(string $method): string
    {
        foreach (self::CHAIN_METHODS as $supportedMethod) {
            if (strcasecmp($method, $supportedMethod) === 0) {
                return $supportedMethod;
            }
        }

        return $method;
    }

    private function isMixed(Type $type): bool
    {
        return count($type->atomicTypes) === 1 && $type->atomicTypes[0] instanceof MixedType;
    }

    private function argument(CallExpression $call, int $index, string $name): ?CallArgument
    {
        $argument = $call->getArgument($index, $name);

        return $argument === null || $argument->unpacked ? null : $argument;
    }

    private function targetType(string $method): Type
    {
        return match ($method) {
            'toBeString' => Type::string(),
            'toBeInt' => Type::int(),
            'toBeFloat' => Type::float(),
            'toBeArray' => Type::array(Type::union(Type::int(), Type::string()), Type::mixed()),
            'toBeBool' => Type::bool(),
            'toBeNull' => Type::null(),
            default => Type::mixed(),
        };
    }

    private function targetDescription(string $method): string
    {
        return match ($method) {
            'toBeString' => 'a string',
            'toBeInt' => 'an int',
            'toBeFloat' => 'a float',
            'toBeArray' => 'an array',
            'toBeBool' => 'a bool',
            'toBeNull' => 'null',
            default => 'the asserted type',
        };
    }

    private function report(NodeAnalysisContext $context, CallExpression $call, string $method, string $reason): void
    {
        $context->report(
            Level::Warning,
            'redundant-assertion',
            Issue::new("kaly-tests `{$method}()` is redundant because {$reason}.", $call->member?->span ?? $call->node->span)->withHelp(
                'Remove the expectation when it only restates an already trusted static contract; '
                . 'suppress this diagnostic explicitly when it validates an untrusted runtime boundary.',
            ),
        );
    }
}
