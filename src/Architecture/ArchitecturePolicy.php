<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use InvalidArgumentException;

/**
 * Configuration for Kaly's architectural analyzer.
 */
final class ArchitecturePolicy
{
    /** @var list<RestrictedCall> */
    public readonly array $restrictedCalls;

    /** @var list<InventoryTarget> */
    public readonly array $inventoryTargets;

    public readonly ?string $inventoryReportPath;

    /** @var array<string, list<string>> */
    public readonly array $sourceCategories;

    /** @var list<string> */
    public readonly array $testSourceCategories;

    public readonly ?BuildTimeOnlyRule $buildTimeOnly;

    /**
     * @param list<RestrictedCall> $restrictedCalls External method restrictions owned by the consuming application
     * @param list<InventoryTarget> $inventoryTargets Explicitly selected methods included in the reference inventory
     * @param non-empty-string|null $inventoryReportPath JSON inventory destination, relative to the analyzed workspace when not absolute
     * @param array<string, list<string>> $sourceCategories Ordered source category names mapped to relative path prefixes or glob patterns; the first match wins
     * @param list<string> $testSourceCategories Source category names explicitly authorized to use TestOnly symbols
     * @param BuildTimeOnlyRule|null $buildTimeOnly Explicit method calls reserved for build-time phases
     * @mago-expect lint:excessive-parameter-list — this object is the architecture configuration boundary.
     * @mago-expect analysis:impossible-condition — array-shape validation guards runtime consumers.
     * @mago-expect analysis:docblock-type-contradiction — array-shape validation guards runtime consumers.
     * @mago-expect analysis:redundant-condition-given-docblock-type — array-shape validation guards runtime consumers.
     */
    public function __construct(
        array $restrictedCalls = [],
        array $inventoryTargets = [],
        ?string $inventoryReportPath = null,
        array $sourceCategories = [],
        array $testSourceCategories = [],
        ?BuildTimeOnlyRule $buildTimeOnly = null,
    ) {
        foreach ($restrictedCalls as $restrictedCall) {
            if (!$restrictedCall instanceof RestrictedCall) {
                throw new InvalidArgumentException('Architecture restricted calls must be RestrictedCall instances.');
            }
        }
        foreach ($inventoryTargets as $inventoryTarget) {
            if (!$inventoryTarget instanceof InventoryTarget) {
                throw new InvalidArgumentException('Architecture inventory targets must be InventoryTarget instances.');
            }
        }
        if ($inventoryReportPath === '') {
            throw new InvalidArgumentException('The inventory report path cannot be empty.');
        }
        SourceCategoryValidator::validate($sourceCategories, $testSourceCategories);

        $this->restrictedCalls = array_values($restrictedCalls);
        $this->inventoryTargets = array_values($inventoryTargets);
        $this->inventoryReportPath = $inventoryReportPath;
        $this->sourceCategories = $sourceCategories;
        $this->testSourceCategories = array_values(array_unique($testSourceCategories));
        $this->buildTimeOnly = $buildTimeOnly;
    }
}
