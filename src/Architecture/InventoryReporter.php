<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\Analyzer\AfterAnalysisContext;
use Mago\Sdk\Analyzer\Metadata\MemberIdentifier;
use Mago\Sdk\Analyzer\ReferenceKind;
use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\Reporting\Level;
use Mago\Sdk\SourceLocation;

/**
 * Writes a deterministic architectural contract report from native reference edges.
 *
 * @internal
 * @mago-expect lint:cyclomatic-complexity — report projection branches on native origin and restriction forms.
 * @mago-expect lint:kan-defect — the score follows those metadata forms, not a business workflow.
 */
final class InventoryReporter
{
    public function __construct(
        private readonly ArchitecturePolicy $policy,
        private readonly RestrictionResolver $restrictionResolver,
    ) {}

    /**
     * @param array<string, array{class: string, method: string, restrictions: list<Restriction>}> $restrictionTargets
     */
    public function write(AfterAnalysisContext $context, array $restrictionTargets, SourceLocation $configurationLocation): void
    {
        $reportPath = $this->policy->inventoryReportPath;
        if ($reportPath === null) {
            return;
        }

        $symbols = [];
        foreach ($this->policy->inventoryTargets as $inventoryTarget) {
            $symbols[] = $this->inventorySymbol($context, $inventoryTarget, $restrictionTargets, $configurationLocation);
        }

        $report = [
            'schema' => 'kaly-mago/architectural-contract-report@1',
            'coverage' => [
                'references' => 'native-resolved-body-reference-edges',
                'occurrences' => 'not-available',
                'accessForms' => 'invocations-and-callable-acquisitions-not-distinguished',
                'receiverIdentity' => 'canonical-declarations-not-static-receivers',
                'dynamicReferences' => 'unknown',
                'sourcePackage' => 'unavailable',
            ],
            'symbols' => $symbols,
        ];

        $path = $reportPath;
        if (!str_starts_with($path, '/') && !preg_match('~^[A-Za-z]:[\\\\/]~', $path)) {
            $path = rtrim((string) getcwd(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $path;
        }
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0o777, true);
        }
        file_put_contents($path, json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /**
     * @param array<string, array{class: string, method: string, restrictions: list<Restriction>}> $restrictionTargets
     * @return array<string, mixed>
     */
    private function inventorySymbol(
        AfterAnalysisContext $context,
        InventoryTarget $inventoryTarget,
        array $restrictionTargets,
        SourceLocation $configurationLocation,
    ): array {
        $selected = $inventoryTarget->class . '::' . $inventoryTarget->method;
        $resolution = $this->restrictionResolver->resolveConfiguredTarget(
            $context->codebase,
            $inventoryTarget->class,
            $inventoryTarget->method,
            'Inventory',
        );
        if ($resolution['error'] !== null) {
            $context->report(Level::Error, 'invalid-contract', Issue::at($resolution['error'], $configurationLocation));

            return [
                'symbol' => $selected,
                'error' => $resolution['error'],
                'targetPolicies' => [],
                'references' => [],
                'summary' => [
                    'referenceEdges' => 0,
                    'authorizedReferences' => 0,
                    'unauthorizedReferences' => 0,
                    'unrestrictedReferences' => 0,
                    'distinctOrigins' => 0,
                ],
            ];
        }

        $references = $this->collectReferences($context, $resolution['targets'], $restrictionTargets);

        return [
            'symbol' => $selected,
            'targetPolicies' => $this->collectTargetPolicies($resolution['targets'], $restrictionTargets),
            'references' => $references,
            'summary' => $this->summarizeReferences($references),
        ];
    }

    /**
     * @param list<array{class: string, method: string}> $targets
     * @param array<string, array{class: string, method: string, restrictions: list<Restriction>}> $restrictionTargets
     * @return list<array{
     *     target: string,
     *     kind: string,
     *     origin: array{type: string, label: string, class: string|null, location: array{file: string, offset: int, line?: int}|null},
     *     authorized: bool|null,
     *     category: string
     * }>
     */
    private function collectReferences(AfterAnalysisContext $context, array $targets, array $restrictionTargets): array
    {
        $references = [];
        foreach ($targets as $target) {
            $targetKey = self::key($target['class'], $target['method']);
            $targetRestrictions = $restrictionTargets[$targetKey]['restrictions'] ?? [];
            $allowed = $targetRestrictions === [] ? [] : Restriction::effectiveAllowedCallers($targetRestrictions);
            foreach ($context
                ->analysis
                ->references
                ->getReferencesTo(new MemberIdentifier($target['class'], $target['method'])) as $reference) {
                if ($reference->kind !== ReferenceKind::Body) {
                    continue;
                }

                $origin = ReferenceOriginProjector::project($context->codebase, $reference);
                $authorized = null;
                if ($targetRestrictions !== []) {
                    $authorized = $origin['class'] !== null && in_array(strtolower($origin['class']), $allowed, true);
                }

                $record = [
                    'target' => $target['class'] . '::' . $target['method'],
                    'kind' => strtolower($reference->kind->name),
                    'origin' => [
                        'type' => $origin['type'],
                        'label' => $origin['label'],
                        'class' => $origin['class'],
                        'location' => InventorySourceMetadata::sourceLocation($context->analysis, $origin['location']),
                    ],
                    'authorized' => $authorized,
                    'category' => InventorySourceMetadata::originCategory($origin, $this->policy->sourceCategories),
                ];
                $references[json_encode($record, JSON_THROW_ON_ERROR)] = $record;
            }
        }

        $references = array_values($references);
        usort($references, static fn(array $left, array $right): int => strcmp(
            json_encode($left, JSON_THROW_ON_ERROR),
            json_encode($right, JSON_THROW_ON_ERROR),
        ));

        return $references;
    }

    /**
     * @param list<array{class: string, method: string}> $targets
     * @param array<string, array{class: string, method: string, restrictions: list<Restriction>}> $restrictionTargets
     * @return list<array{
     *     target: string,
     *     effectiveAllowedCallers: list<string>|null,
     *     restrictions: list<array{source: string, allowedCallers: list<string>, reason: string|null}>
     * }>
     */
    private function collectTargetPolicies(array $targets, array $restrictionTargets): array
    {
        $policies = [];
        foreach ($targets as $target) {
            $targetRestrictions = $restrictionTargets[self::key($target['class'], $target['method'])]['restrictions'] ?? [];
            $policies[] = [
                'target' => $target['class'] . '::' . $target['method'],
                'effectiveAllowedCallers' => $targetRestrictions === []
                    ? null
                    : RestrictedAccessIssueFactory::effectiveDisplayCallers(
                        $targetRestrictions,
                        Restriction::effectiveAllowedCallers($targetRestrictions),
                    ),
                'restrictions' => array_map(static fn(Restriction $restriction): array => [
                    'source' => $restriction->source,
                    'allowedCallers' => $restriction->allowedCallers,
                    'reason' => $restriction->reason,
                ], $targetRestrictions),
            ];
        }

        return $policies;
    }

    /**
     * @param list<array{
     *     target: string,
     *     kind: string,
     *     origin: array{type: string, label: string, class: string|null, location: array{file: string, offset: int, line?: int}|null},
     *     authorized: bool|null,
     *     category: string
     * }> $references
     * @return array{referenceEdges: int, authorizedReferences: int, unauthorizedReferences: int, unrestrictedReferences: int, distinctOrigins: int}
     */
    private function summarizeReferences(array $references): array
    {
        $authorizedCount = 0;
        $unauthorizedCount = 0;
        $unrestrictedCount = 0;
        $origins = [];
        foreach ($references as $reference) {
            $origins[$reference['origin']['label']] = true;
            if ($reference['authorized'] === true) {
                $authorizedCount++;
            } elseif ($reference['authorized'] === false) {
                $unauthorizedCount++;
            } else {
                $unrestrictedCount++;
            }
        }

        return [
            'referenceEdges' => count($references),
            'authorizedReferences' => $authorizedCount,
            'unauthorizedReferences' => $unauthorizedCount,
            'unrestrictedReferences' => $unrestrictedCount,
            'distinctOrigins' => count($origins),
        ];
    }

    private static function key(string $class, string $method): string
    {
        return strtolower($class) . "\0" . strtolower($method);
    }
}
