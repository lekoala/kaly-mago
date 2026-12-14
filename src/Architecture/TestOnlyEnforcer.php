<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\Analyzer\AfterAnalysisContext;
use Mago\Sdk\Analyzer\Metadata\MemberIdentifier;
use Mago\Sdk\Analyzer\ReferenceKind;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\SourceLocation;

/**
 * Enforces TestOnly targets over native reference edges.
 *
 * @internal
 */
final class TestOnlyEnforcer
{
    public function __construct(
        private readonly ArchitecturePolicy $policy,
    ) {}

    /** @param list<TestOnlyTarget> $targets */
    public function enforce(AfterAnalysisContext $context, array $targets, SourceLocation $configurationLocation): void
    {
        if ($targets === []) {
            return;
        }

        foreach (array_filter($targets, static fn(TestOnlyTarget $target): bool => $target->ambiguousSymbol) as $target) {
            $context->report(
                Level::Error,
                'test-only-ambiguous-symbol',
                TestOnlyIssueFactory::createAmbiguous($target, $configurationLocation),
            );
        }

        $enforcedTargets = array_values(array_filter($targets, static fn(TestOnlyTarget $target): bool => !$target->ambiguousSymbol));
        $symbols = array_map(static fn(TestOnlyTarget $target): string|MemberIdentifier => $target->symbol, $enforcedTargets);
        foreach ($context->analysis->references->getMultipleReferencesTo($symbols) as $index => $references) {
            $this->enforceTarget($context, $enforcedTargets[$index], $references, $configurationLocation);
        }
    }

    /**
     * @param list<\Mago\Sdk\Analyzer\SymbolReference> $references
     */
    private function enforceTarget(
        AfterAnalysisContext $context,
        TestOnlyTarget $target,
        array $references,
        SourceLocation $configurationLocation,
    ): void {
        $referenceGroups = [];
        foreach ($references as $reference) {
            if (!$target->isEnforcedReferenceKind($reference->kind)) {
                continue;
            }

            $origin = ReferenceOriginProjector::project($context->codebase, $reference);
            $groupKey = strtolower($origin['class'] ?? $origin['label']);
            $referenceGroups[$groupKey][] = [
                'reference' => $reference,
                'origin' => $origin,
            ];
        }

        foreach ($referenceGroups as $referenceGroup) {
            $this->enforceReferenceGroup($context, $target, $referenceGroup, $configurationLocation);
        }
    }

    /** @param list<array{reference: \Mago\Sdk\Analyzer\SymbolReference, origin: array{type: string, label: string, class: string|null, location: SourceLocation|null}}> $referenceGroup */
    private function enforceReferenceGroup(
        AfterAnalysisContext $context,
        TestOnlyTarget $target,
        array $referenceGroup,
        SourceLocation $configurationLocation,
    ): void {
        $hasMemberLevelReference = array_filter($referenceGroup, static fn(array $row): bool => $row['origin']['type'] !== 'class') !== [];

        foreach ($referenceGroup as $row) {
            $origin = $row['origin'];
            if ($hasMemberLevelReference && $origin['type'] === 'class' && $row['reference']->kind === ReferenceKind::Body) {
                continue;
            }
            if (SourceCategoryResolver::isTestOrigin(
                $origin['location'],
                $this->policy->sourceCategories,
                $this->policy->testSourceCategories,
            )) {
                continue;
            }

            $context->report(
                Level::Error,
                'test-only-access',
                TestOnlyIssueFactory::create($target, $origin, $this->policy->testSourceCategories, $configurationLocation),
            );
        }
    }
}
