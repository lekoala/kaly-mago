<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\SourceLocation;

/**
 * Applies configured source path categories consistently to reports and policies.
 *
 * @internal
 */
final class SourceCategoryResolver
{
    /** @param array<string, list<string>> $sourceCategories */
    public static function categoryForPath(string $path, array $sourceCategories): ?string
    {
        $path = str_replace('\\', '/', $path);
        foreach ($sourceCategories as $category => $patterns) {
            foreach ($patterns as $pattern) {
                $pattern = str_replace('\\', '/', $pattern);
                if (strpbrk($pattern, '*?[') !== false) {
                    if (fnmatch($pattern, $path)) {
                        return $category;
                    }
                    continue;
                }
                $directory = rtrim($pattern, '/');
                if ($path === $directory || str_starts_with($path, $directory . '/')) {
                    return $category;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, list<string>> $sourceCategories
     * @param list<string> $testSourceCategories
     */
    public static function isTestOrigin(?SourceLocation $location, array $sourceCategories, array $testSourceCategories): bool
    {
        $file = $location?->file;
        if (!is_string($file)) {
            return false;
        }

        $category = self::categoryForPath($file, $sourceCategories);

        return $category !== null && in_array($category, $testSourceCategories, true);
    }
}
