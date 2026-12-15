<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Kaly\Mago\Internal\MethodTargetValidator;
use Mago\Sdk\Analyzer\AfterAnalysisContext;
use Mago\Sdk\Analyzer\AfterAnalysisHook;
use Mago\Sdk\Analyzer\InitializationContext;
use Mago\Sdk\Analyzer\InitializationHook;
use Mago\Sdk\Analyzer\Metadata\MemberIdentifier;
use Mago\Sdk\Analyzer\MethodCallAnalysisHook;
use Mago\Sdk\Analyzer\Plugin;
use Mago\Sdk\Analyzer\PluginDefinition;
use Mago\Sdk\Analyzer\PluginRegistry;
use Mago\Sdk\Analyzer\ProjectAnalysis;
use Mago\Sdk\Analyzer\ReferenceKind;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\SourceLocation;
use Mago\Sdk\Span;

/**
 * Enforces Kaly architectural contracts over Mago's native reference graph.
 */
final class ArchitecturePlugin implements Plugin, InitializationHook, AfterAnalysisHook
{
    private readonly RestrictionResolver $restrictionResolver;

    private readonly ?BuildTimeOnlyEnforcer $buildTimeOnlyEnforcer;

    private readonly InventoryReporter $inventoryReporter;

    private readonly TestOnlyResolver $testOnlyResolver;

    private readonly TestOnlyEnforcer $testOnlyEnforcer;

    private readonly SealedInspector $sealedInspector;

    /** @var list<MethodTargetValidator> */
    private readonly array $targetValidators;

    /** @param list<MethodCallAnalysisHook> $methodCallAnalysisHooks Additional hooks owned by this plugin */
    public function __construct(
        ArchitecturePolicy $policy = new ArchitecturePolicy(),
        private readonly array $methodCallAnalysisHooks = [],
    ) {
        $this->buildTimeOnlyEnforcer = $policy->buildTimeOnly === null ? null : new BuildTimeOnlyEnforcer($policy->buildTimeOnly);
        $this->restrictionResolver = new RestrictionResolver($policy->restrictedCalls);
        $this->inventoryReporter = new InventoryReporter($policy, $this->restrictionResolver);
        $this->testOnlyResolver = new TestOnlyResolver($this->restrictionResolver);
        $this->testOnlyEnforcer = new TestOnlyEnforcer($policy);

        $this->sealedInspector = new SealedInspector();

        $this->targetValidators = array_merge(
            $this->buildTimeOnlyEnforcer === null ? [] : [$this->buildTimeOnlyEnforcer],
            array_filter($methodCallAnalysisHooks, static fn(MethodCallAnalysisHook $hook): bool => $hook instanceof MethodTargetValidator),
        );
    }

    public function getDefinition(): PluginDefinition
    {
        return new PluginDefinition('kaly', 'Kaly Architecture', 'Enforces explicit architectural contracts');
    }

    public function register(PluginRegistry $registry): void
    {
        $registry->registerInitializationHook($this);
        if ($this->buildTimeOnlyEnforcer !== null) {
            $registry->registerMethodCallAnalysisHook($this->buildTimeOnlyEnforcer);
        }
        array_map($registry->registerMethodCallAnalysisHook(...), $this->methodCallAnalysisHooks);
        $registry->registerAfterAnalysisHook($this);
    }

    public function initialize(InitializationContext $context): void
    {
        $context->addStub('kaly-mago-architectural-attributes.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Kaly\Mago\Attribute;

            #[\Attribute(\Attribute::TARGET_METHOD)]
            final class RestrictedTo
            {
                public function __construct(string ...$classes) {}
            }

            #[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::TARGET_FUNCTION)]
            final class TestOnly
            {
            }

            #[\Attribute(\Attribute::TARGET_CLASS)]
            final class Sealed
            {
                public function __construct(string ...$classes) {}
            }
            PHP);
    }

    public function afterAnalysis(AfterAnalysisContext $context): void
    {
        $configurationLocation = $this->configurationLocation($context->analysis);
        $resolved = $this->restrictionResolver->resolve($context->codebase, $configurationLocation);
        foreach ($resolved['invalid'] as $invalid) {
            $this->reportInvalidContract($context, $invalid->message, $invalid->location);
        }
        array_map(static fn(MethodTargetValidator $validator) => $validator->validateTargets(
            $context,
            $configurationLocation,
        ), $this->targetValidators);

        $this->enforceRestrictions($context, $resolved['targets'], $configurationLocation);
        $this->testOnlyEnforcer->enforce($context, $this->testOnlyResolver->resolve($context->codebase), $configurationLocation);

        $this->sealedInspector->enforce($context);
        $this->inventoryReporter->write($context, $resolved['targets'], $configurationLocation);
    }

    /**
     * @param array<string, array{class: string, method: string, restrictions: list<Restriction>}> $targets
     */
    private function enforceRestrictions(AfterAnalysisContext $context, array $targets, SourceLocation $configurationLocation): void
    {
        if ($targets === []) {
            return;
        }

        $targetKeys = array_keys($targets);
        $members = [];
        foreach ($targetKeys as $key) {
            $members[] = new MemberIdentifier($targets[$key]['class'], $targets[$key]['method']);
        }

        foreach ($context->analysis->references->getMultipleReferencesTo($members) as $index => $references) {
            $target = $targets[$targetKeys[$index]];
            $restrictions = $target['restrictions'];
            if ($restrictions === []) {
                continue;
            }
            $allowed = Restriction::effectiveAllowedCallers($restrictions);
            foreach ($references as $reference) {
                if ($reference->kind !== ReferenceKind::Body) {
                    continue;
                }

                $origin = ReferenceOriginProjector::project($context->codebase, $reference);
                if (Restriction::isAllowedCaller($allowed, $origin['class'])) {
                    continue;
                }

                $this->reportRestrictedReference($context, $target, $origin, $configurationLocation);
            }
        }
    }

    private function reportInvalidContract(AfterAnalysisContext $context, string $message, SourceLocation $location): void
    {
        $context->report(Level::Error, 'invalid-contract', Issue::at($message, $location));
    }

    /**
     * @param array{class: string, method: string, restrictions: list<Restriction>} $target
     * @param array{type: string, label: string, class: string|null, location: SourceLocation|null} $origin
     */
    private function reportRestrictedReference(
        AfterAnalysisContext $context,
        array $target,
        array $origin,
        SourceLocation $configurationLocation,
    ): void {
        $context->report(Level::Error, 'restricted-access', RestrictedAccessIssueFactory::create($target, $origin, $configurationLocation));
    }

    private function configurationLocation(ProjectAnalysis $analysis): SourceLocation
    {
        $file = $analysis->files[0]->file ?? '.mago/worker.php';

        return new SourceLocation($file, new Span(0, 0));
    }
}
