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
     * @param array{type: string, label: string, class: string|null, location: SourceLocation|null} $origin
     * @param array<string, list<string>> $sourceCategories
     */
    public static function originCategory(array $origin, array $sourceCategories): string
    {
        $file = $origin['location']?->file;

        return is_string($file) ? SourceCategoryResolver::categoryForPath($file, $sourceCategories) ?? 'unclassified' : 'unclassified';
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
}
