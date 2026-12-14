<?php

declare(strict_types=1);

namespace Kaly\Mago\Architecture;

use InvalidArgumentException;
use Kaly\Mago\Internal\SourcePath;

/**
 * Declares method calls reserved for compilation, warmup or other build-time phases.
 *
 * Paths are anchored at the workspace root. File and directory exceptions are
 * separate so a suffix or extension never changes the meaning of an entry.
 */
final class BuildTimeOnlyRule
{
    /** @var array<string, array{class: string, method: string, label: string}> */
    private readonly array $methods;

    /** @var list<string> */
    private readonly array $allowedFiles;

    /** @var list<string> */
    private readonly array $allowedDirectories;

    /**
     * @param list<string> $methods Method targets formatted as `ClassName::method`
     * @param list<string> $allowedDirectories Directories allowed to perform build-time operations
     * @param list<string> $allowedFiles Individual files allowed to perform build-time operations
     * @mago-expect analysis:impossible-condition — array-shape validation guards runtime consumers.
     * @mago-expect analysis:redundant-type-comparison — array-shape validation guards runtime consumers.
     */
    public function __construct(array $methods, array $allowedDirectories = [], array $allowedFiles = [])
    {
        if ($methods === []) {
            throw new InvalidArgumentException('A build-time-only rule requires at least one method target.');
        }

        $normalized = [];
        foreach ($methods as $target) {
            if (!is_string($target)) {
                throw new InvalidArgumentException('Build-time-only method targets must be strings.');
            }
            if (!preg_match('/\A([^:*]+)::([^:*]+)\z/', $target, $matches)) {
                throw new InvalidArgumentException('Build-time-only method targets must use the explicit `ClassName::method` format.');
            }

            [, $class, $method] = $matches;
            $class = ltrim($class, '\\');
            $normalized[strtolower($class) . "\0" . strtolower($method)] = [
                'class' => $class,
                'method' => $method,
                'label' => $target,
            ];
        }

        self::validatePaths($allowedFiles, 'file');
        self::validatePaths($allowedDirectories, 'directory');

        $this->methods = $normalized;
        $this->allowedFiles = array_values(array_unique($allowedFiles));
        $this->allowedDirectories = array_values(array_unique($allowedDirectories));
    }

    /**
     * @return non-empty-list<array{class: string, method: string, label: string}>
     */
    public function methods(): array
    {
        $methods = array_values($this->methods);
        if ($methods === []) {
            throw new \LogicException('A build-time-only rule requires at least one method target.');
        }

        return $methods;
    }

    public function allowsPath(string $path): bool
    {
        $path = SourcePath::normalize($path);
        foreach ($this->allowedFiles as $file) {
            if (SourcePath::isFile($path, $file)) {
                return true;
            }
        }
        foreach ($this->allowedDirectories as $directory) {
            if (SourcePath::isInDirectory($path, $directory)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $paths
     * @mago-expect analysis:redundant-type-comparison — array-shape validation guards runtime consumers.
     * @mago-expect analysis:redundant-logical-operation — array-shape validation guards runtime consumers.
     */
    private static function validatePaths(array $paths, string $kind): void
    {
        foreach ($paths as $path) {
            if (!is_string($path) || $path === '') {
                throw new InvalidArgumentException("Build-time-only allowed {$kind} paths must be non-empty strings.");
            }
        }
    }
}
