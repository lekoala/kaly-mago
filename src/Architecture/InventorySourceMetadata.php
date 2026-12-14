<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use Mago\Sdk\Analyzer\ProjectAnalysis;
use Mago\Sdk\SourceLocation;

/**
 * Projects source locations and configured categories for contract reports.
 *
 * @internal
 */
final class InventorySourceMetadata
{
    /**
     * @param array{type: 'method'|'function'|'file'|'symbol', label: string, class: string|null, location: SourceLocation|null} $origin
     * @param array<string, list<string>> $sourceCategories
     */
    public static function originCategory(array $origin, array $sourceCategories): string
    {
        $file = $origin['location']?->file;

        return is_string($file) ? self::sourceCategory($file, $sourceCategories) : 'unclassified';
    }

    /** @return array{file: string, offset: int, line?: int}|null */
    public static function sourceLocation(ProjectAnalysis $analysis, ?SourceLocation $location): ?array
    {
        if ($location === null) {
            return null;
        }
        $fileName = $location->file ?? '<unknown>';
        $result = [
            'file' => $fileName,
            'offset' => $location->span->start,
        ];
        $file = $location->file === null ? null : $analysis->getFile($location->file);
        if ($file === null) {
            return $result;
        }

        $contents = $file->getSourceFile()->contents;
        $result['line'] = substr_count(substr($contents, 0, $location->span->start), "\n") + 1;

        return $result;
    }

    /** @param array<string, list<string>> $sourceCategories */
    private static function sourceCategory(string $path, array $sourceCategories): string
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
                if ($path === rtrim($pattern, '/') || str_starts_with($path, $pattern)) {
                    return $category;
                }
            }
        }

        return 'unclassified';
    }
}
