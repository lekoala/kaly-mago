<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Kaly\Mago\Attribute\RestrictedTo;
use Mago\Sdk\Analyzer\AfterAnalysisContext;
use Mago\Sdk\Analyzer\AfterAnalysisHook;
use Mago\Sdk\Analyzer\BeforeAnalysisContext;
use Mago\Sdk\Analyzer\BeforeAnalysisHook;
use Mago\Sdk\Analyzer\FileAnalysisRequirement;
use Mago\Sdk\Analyzer\InitializationContext;
use Mago\Sdk\Analyzer\InitializationHook;
use Mago\Sdk\Analyzer\Metadata\MethodFields;
use Mago\Sdk\Analyzer\NodeAnalysisContext;
use Mago\Sdk\Analyzer\NodeAnalysisHook;
use Mago\Sdk\Analyzer\Plugin;
use Mago\Sdk\Analyzer\PluginDefinition;
use Mago\Sdk\Analyzer\PluginRegistry;
use Mago\Sdk\Analyzer\ProjectAnalysis;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\SourceLocation;
use Mago\Sdk\Span;
use Mago\Sdk\Syntax\Node;
use Mago\Sdk\Syntax\NodeKind;
use Mago\Sdk\Syntax\SourceFile;

/**
 * Enforces Kaly architectural contracts using Mago's analyzed syntax and metadata.
 *
 * @mago-expect lint:too-many-methods — one small hook method per analyzed call form.
 * @mago-expect lint:cyclomatic-complexity — one branch per call form, contract source, and inventory source kind.
 * @mago-expect lint:kan-defect — the score follows those grammar forms, not a business workflow.
 * @mago-expect lint:excessive-parameter-list — enforcement needs the call site, target, and access form together.
 */
final class ArchitecturePlugin implements Plugin, InitializationHook, BeforeAnalysisHook, NodeAnalysisHook, AfterAnalysisHook
{
    private readonly RestrictionResolver $restrictionResolver;

    private readonly CallTargetResolver $callTargetResolver;

    private readonly InventoryReporter $inventoryReporter;

    public function __construct(
        private readonly ArchitecturePolicy $policy = new ArchitecturePolicy(),
    ) {
        $this->restrictionResolver = new RestrictionResolver($policy->restrictedCalls);
        $this->callTargetResolver = new CallTargetResolver();
        $this->inventoryReporter = new InventoryReporter($policy, $this->callTargetResolver);
    }

    public function getDefinition(): PluginDefinition
    {
        return new PluginDefinition('kaly', 'Kaly Architecture', 'Enforces explicit architectural contracts');
    }

    public function register(PluginRegistry $registry): void
    {
        $registry->registerInitializationHook($this);
        $registry->registerBeforeAnalysisHook($this);
        $registry->registerNodeAnalysisHook($this);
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
            PHP);
    }

    public function beforeAnalysis(BeforeAnalysisContext $context): void
    {
        $this->restrictionResolver->clear();
        $this->callTargetResolver->clear();
    }

    public function getRequirements(): array
    {
        return [
            FileAnalysisRequirement::TargetSubtree,
            FileAnalysisRequirement::SourceText,
        ];
    }

    /** @return non-empty-list<NodeKind> */
    public function getTargets(): array
    {
        return [
            NodeKind::MethodCall,
            NodeKind::NullSafeMethodCall,
            NodeKind::StaticMethodCall,
            NodeKind::Instantiation,
            NodeKind::MethodPartialApplication,
            NodeKind::StaticMethodPartialApplication,
        ];
    }

    public function analyze(NodeAnalysisContext $context): void
    {
        $source = $context->source;
        $node = $context->node;
        match ($node->kind) {
            NodeKind::MethodCall, NodeKind::NullSafeMethodCall, NodeKind::StaticMethodCall => $this->analyzeMethodCall(
                $context,
                $source,
                $node,
            ),
            NodeKind::Instantiation => $this->analyzeInstantiation($context, $source, $node),
            NodeKind::MethodPartialApplication, NodeKind::StaticMethodPartialApplication => $this->analyzePartialApplication(
                $context,
                $source,
                $node,
            ),
            default => null,
        };
    }

    public function afterAnalysis(AfterAnalysisContext $context): void
    {
        $this->validateLocalDeclarations($context);
        $this->validateExternalDeclarations($context);
        $this->inventoryReporter->write($context);
    }

    private function analyzeMethodCall(NodeAnalysisContext $context, SourceFile $source, Node $node): void
    {
        foreach ($this->callTargetResolver->methodCallTargets($context, $source, $context->analysis, $node) as $target) {
            $this->enforceRestrictions($context, $source, $node, $target['class'], $target['method'], false);
        }
    }

    private function analyzeInstantiation(NodeAnalysisContext $context, SourceFile $source, Node $node): void
    {
        foreach ($this->callTargetResolver->instantiationTargets($context->analysis, $node) as $target) {
            $this->enforceRestrictions($context, $source, $node, $target['class'], $target['method'], false);
        }
    }

    private function analyzePartialApplication(NodeAnalysisContext $context, SourceFile $source, Node $node): void
    {
        foreach ($this->callTargetResolver->partialApplicationTargets($context, $source, $context->analysis, $node) as $target) {
            $this->enforceRestrictions($context, $source, $node, $target['class'], $target['method'], true);
        }
    }

    private function enforceRestrictions(
        NodeAnalysisContext $context,
        SourceFile $source,
        Node $node,
        string $class,
        string $method,
        bool $referenceOnly,
    ): void {
        $scan = $this->restrictionResolver->forMethod($context->codebase, $class, $method);
        $restrictions = $scan['restrictions'];
        if ($restrictions === []) {
            return;
        }

        $caller = $this->callTargetResolver->callerClass($context, $node);
        $allowed = Restriction::effectiveAllowedCallers($restrictions);
        if ($caller !== null && in_array(strtolower($caller), $allowed, true)) {
            return;
        }

        $callerLabel = $caller ?? '<no class>';
        $action = $referenceOnly ? 'referenced' : 'used';
        $issue = Issue::new("{$class}::{$method}() cannot be {$action} from {$callerLabel}.", $node->span);

        if ($allowed === []) {
            $issue = $issue->withNote('The effective contract authorizes no PHP caller.');
        } else {
            $displayNames = [];
            foreach ($restrictions as $restriction) {
                foreach ($restriction->allowedCallers as $allowedCaller) {
                    $normalized = strtolower($allowedCaller);
                    if (in_array($normalized, $allowed, true)) {
                        $displayNames[$normalized] = $allowedCaller;
                    }
                }
            }
            $issue = $issue->withNote(
                (count($displayNames) === 1 ? 'Authorized caller: ' : 'Authorized callers: ') . implode(', ', array_values($displayNames)),
            );
        }

        $reasons = [];
        foreach ($restrictions as $restriction) {
            if ($restriction->reason !== null && $restriction->reason !== '') {
                $reasons[$restriction->reason] = true;
            }
        }
        foreach (array_keys($reasons) as $reason) {
            $issue = $issue->withNote('Reason: ' . $reason);
        }

        $context->report(Level::Error, 'restricted-access', $issue);
    }

    private function validateLocalDeclarations(AfterAnalysisContext $context): void
    {
        $methods = $context->codebase->findMethods(
            withAnyAttribute: [RestrictedTo::class],
            fields: MethodFields::NAMES | MethodFields::LOCATIONS | MethodFields::ATTRIBUTES,
        );

        $seen = [];
        foreach ($methods as $method) {
            $identifier = $method->identifier;
            if ($identifier->class === null) {
                continue;
            }
            $key = strtolower($identifier->class) . "\0" . strtolower($identifier->name);
            if (array_key_exists($key, $seen)) {
                continue;
            }
            $seen[$key] = true;

            $metadata = $context->codebase->getMethod($identifier->class, $identifier->name);
            if ($metadata === null) {
                continue;
            }
            $scan = $this->restrictionResolver->scanAttributes($metadata);
            foreach ($scan['invalid'] as $invalid) {
                $this->reportInvalidContract($context, $invalid->message, $invalid->location);
            }
            foreach ($scan['restrictions'] as $restriction) {
                foreach ($restriction->allowedCallers as $caller) {
                    if ($context->codebase->classLikeExists($caller)) {
                        continue;
                    }

                    $this->reportInvalidContract(
                        $context,
                        "RestrictedTo authorizes unknown class-like `{$caller}`.",
                        $restriction->location ?? $metadata->location,
                    );
                }
            }
        }
    }

    private function validateExternalDeclarations(AfterAnalysisContext $context): void
    {
        foreach ($this->policy->restrictedCalls as $restrictedCall) {
            $class = $context->codebase->getClassLike($restrictedCall->class);
            if ($class === null) {
                $this->reportInvalidContract(
                    $context,
                    "External restriction targets unknown class-like `{$restrictedCall->class}`.",
                    $this->configurationLocation($context->analysis),
                );
                continue;
            }
            if (!$context->codebase->methodExists($restrictedCall->class, $restrictedCall->method)) {
                $this->reportInvalidContract(
                    $context,
                    "External restriction targets unknown method `{$restrictedCall->class}::{$restrictedCall->method}()`.",
                    $class->location,
                );
            }
            foreach ($restrictedCall->allowedCallers as $caller) {
                if (!$context->codebase->classLikeExists($caller)) {
                    $this->reportInvalidContract(
                        $context,
                        "External restriction authorizes unknown class-like `{$caller}`.",
                        $class->location,
                    );
                }
            }
        }
    }

    private function reportInvalidContract(AfterAnalysisContext $context, string $message, SourceLocation $location): void
    {
        $context->report(Level::Error, 'invalid-contract', Issue::at($message, $location));
    }

    private function configurationLocation(ProjectAnalysis $analysis): SourceLocation
    {
        $file = $analysis->files[0]->file ?? '.mago/worker.php';

        return new SourceLocation($file, new Span(0, 0));
    }
}
