<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\SourceLocation;

/**
 * Builds test-only access diagnostics.
 *
 * @internal
 */
final class TestOnlyIssueFactory
{
    /**
     * @param array{type: string, label: string, class: string|null, location: SourceLocation|null} $origin
     * @param list<string> $testSourceCategories
     */
    public static function create(
        TestOnlyTarget $target,
        array $origin,
        array $testSourceCategories,
        SourceLocation $configurationLocation,
    ): Issue {
        $issue = Issue::at(
            "{$target->label} is restricted to test code and cannot be referenced from {$origin['label']}.",
            $origin['location'] ?? $configurationLocation,
        );

        if ($origin['type'] === 'ambiguous') {
            $issue = $issue->withNote('The reference origin is ambiguous because multiple symbol kinds share the same name.');
        }
        if ($testSourceCategories === []) {
            return $issue->withNote('No source category is configured as test code.');
        }

        return $issue->withNote('Authorized test source categories: ' . implode(', ', $testSourceCategories));
    }

    public static function createAmbiguous(TestOnlyTarget $target, SourceLocation $configurationLocation): Issue
    {
        return Issue::at(
            "{$target->label} cannot be enforced as TestOnly because its name is shared by multiple symbol kinds.",
            $target->location ?? $configurationLocation,
        )->withNote(
            'Mago reference targets do not distinguish same-named class-like symbols, functions and constants; rename one symbol or remove TestOnly.',
        );
    }
}
