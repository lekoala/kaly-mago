<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use InvalidArgumentException;

/**
 * Validates source category configuration before analysis starts.
 *
 * @internal
 */
final class SourceCategoryValidator
{
    /**
     * @param array<string, list<string>> $sourceCategories
     * @param list<string> $testSourceCategories
     * @mago-expect analysis:redundant-type-comparison — array-shape validation guards runtime consumers.
     * @mago-expect analysis:redundant-logical-operation — array-shape validation guards runtime consumers.
     */
    public static function validate(array $sourceCategories, array $testSourceCategories): void
    {
        foreach ($testSourceCategories as $category) {
            if (!is_string($category) || $category === '') {
                throw new InvalidArgumentException('Test source categories must have non-empty names.');
            }
            if (!array_key_exists($category, $sourceCategories)) {
                throw new InvalidArgumentException("Test source category `{$category}` is not defined in sourceCategories.");
            }
        }
        foreach ($sourceCategories as $category => $patterns) {
            self::validateCategory($category, $patterns);
        }
    }

    /**
     * @param mixed $patterns
     * @mago-expect analysis:mixed-assignment — runtime configuration is validated before use.
     */
    private static function validateCategory(mixed $category, mixed $patterns): void
    {
        if (!is_string($category) || $category === '') {
            throw new InvalidArgumentException('Source categories must have non-empty names.');
        }
        if (!is_array($patterns) || $patterns === []) {
            throw new InvalidArgumentException("Source category `{$category}` must have at least one path pattern.");
        }
        foreach ($patterns as $pattern) {
            if (!is_string($pattern) || $pattern === '') {
                throw new InvalidArgumentException("Source category `{$category}` contains an invalid path pattern.");
            }
        }
    }
}
