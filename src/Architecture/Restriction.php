<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\SourceLocation;

/**
 * One normalized caller restriction before composition.
 *
 * @internal
 */
final class Restriction
{
    /**
     * @param list<string> $allowedCallers Exact caller class-like names, in source casing
     */
    public function __construct(
        public readonly array $allowedCallers,
        public readonly string $source,
        public readonly ?SourceLocation $location = null,
        public readonly ?string $reason = null,
    ) {}

    /**
     * Effective authorization is the intersection of every applicable restriction.
     * An empty result is meaningful: it authorizes no PHP caller.
     *
     * @param list<self> $restrictions
     * @return list<string> Normalized exact caller names
     */
    public static function effectiveAllowedCallers(array $restrictions): array
    {
        $effective = null;
        foreach ($restrictions as $restriction) {
            $allowed = [];
            foreach ($restriction->allowedCallers as $caller) {
                $allowed[strtolower($caller)] = true;
            }

            $effective = $effective === null ? $allowed : array_intersect_key($effective, $allowed);
        }

        return $effective === null ? [] : array_keys($effective);
    }

    /**
     * @param list<string> $effectiveAllowedCallers Normalized names returned by effectiveAllowedCallers()
     */
    public static function isAllowedCaller(array $effectiveAllowedCallers, ?string $callerClass): bool
    {
        return $callerClass !== null && in_array(strtolower($callerClass), $effectiveAllowedCallers, true);
    }
}
