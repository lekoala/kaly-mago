<?php

declare(strict_types=1);

namespace Kaly\Mago\Internal;

/**
 * Path normalization shared by the path-scoped rules.
 *
 * Mago reports workspace-relative paths to lint rules. Matching is therefore
 * anchored at the start of the path: `bin` matches `bin/console`, never
 * `src/Module/bin/console` and never `bindings.php`. An absolute configured
 * path only matches an identical absolute path; the rule does not guess a
 * workspace root.
 *
 * File and directory entries are separate arguments. The helper never infers
 * the kind from an extension: a directory named `Clock.php` is still a
 * directory, and `bin` is a directory even without a slash.
 *
 * @internal
 */
final class SourcePath
{
    private function __construct() {}

    public static function normalize(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        while (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }

        return $path;
    }

    /**
     * The path below a source root, null outside it.
     */
    public static function relative(string $path, string $root): ?string
    {
        $path = self::normalize($path);
        $root = rtrim(self::normalize($root), '/');
        if ($root === '') {
            return null;
        }

        if ($path === $root) {
            return '';
        }

        return str_starts_with($path, $root . '/') ? substr($path, strlen($root) + 1) : null;
    }

    public static function isFile(string $path, string $file): bool
    {
        return self::normalize($path) === self::normalize($file);
    }

    public static function isInDirectory(string $path, string $directory): bool
    {
        $path = self::normalize($path);
        $directory = rtrim(self::normalize($directory), '/');

        return $directory !== '' && str_starts_with($path, $directory . '/');
    }
}
