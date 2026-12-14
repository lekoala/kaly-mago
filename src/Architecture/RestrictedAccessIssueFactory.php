<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\Reporting\Issue;
use Mago\Sdk\SourceLocation;

/**
 * Builds restricted-access diagnostics without changing their architectural meaning.
 *
 * @internal
 */
final class RestrictedAccessIssueFactory
{
    /**
     * @param array{class: string, method: string, restrictions: list<Restriction>} $target
     * @param array{type: 'method'|'function'|'file'|'symbol', label: string, class: string|null, location: SourceLocation|null} $origin
     */
    public static function create(array $target, array $origin, SourceLocation $configurationLocation): Issue
    {
        $restrictions = $target['restrictions'];
        $allowed = Restriction::effectiveAllowedCallers($restrictions);
        $issue = Issue::at(
            "{$target['class']}::{$target['method']}() cannot be referenced from {$origin['label']}.",
            $origin['location'] ?? $configurationLocation,
        );

        if ($allowed === []) {
            $issue = $issue->withNote('The effective contract authorizes no PHP caller.');
        } else {
            $displayNames = self::effectiveDisplayCallers($restrictions, $allowed);
            $issue = $issue->withNote(
                (count($displayNames) === 1 ? 'Authorized caller: ' : 'Authorized callers: ') . implode(', ', $displayNames),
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

        return $issue;
    }

    /**
     * @param list<Restriction> $restrictions
     * @param list<string> $allowed
     * @return list<string>
     */
    public static function effectiveDisplayCallers(array $restrictions, array $allowed): array
    {
        $displayNames = [];
        foreach ($restrictions as $restriction) {
            foreach ($restriction->allowedCallers as $allowedCaller) {
                $normalized = strtolower($allowedCaller);
                if (in_array($normalized, $allowed, true)) {
                    $displayNames[$normalized] = $allowedCaller;
                }
            }
        }

        return array_values($displayNames);
    }
}
