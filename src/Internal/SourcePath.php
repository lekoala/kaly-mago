<?php

declare(strict_types=1);

namespace Kaly\Mago\Internal;

/**
 * Path normalization shared by the path-scoped rules.
 *
 * Mago reports workspace-relative paths, but tests and editor integrations can
 * hand an absolute path to the same rule. Matching therefore works on path
 * segments, never on raw string prefixes: `bin` matches `bin/console` and
 * never `bindings.php`.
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
     * The path below a source root such as `src` or `tests`, null outside it.
     */
    public static function relative(string $path, string $root): ?string
    {
        $path = self::normalize($path);
        $root = trim(self::normalize($root), '/');
        if ($root === '') {
            return $path;
        }

        $needle = '/' . $root . '/';
        $position = strpos($path, $needle);
        if ($position !== false) {
            return substr($path, $position + strlen($needle));
        }

        if (str_starts_with($path, $root . '/')) {
            return substr($path, strlen($root) + 1);
        }

        return null;
    }

    /**
     * Whether a path is the allowed file or lives below the allowed directory.
     *
     * An allowed path ending in `.php` is an exact file. Every other value is a
     * directory matched on a path boundary.
     */
    public static function isWithin(string $path, string $allowed): bool
    {
        $path = '/' . trim(self::normalize($path), '/');
        $allowed = trim(self::normalize($allowed), '/');
        if ($allowed === '') {
            return false;
        }

        if (str_ends_with($allowed, '.php')) {
            return $path === '/' . $allowed || str_ends_with($path, '/' . $allowed);
        }

        return $path === '/' . $allowed || str_starts_with($path, '/' . $allowed . '/') || str_contains($path, '/' . $allowed . '/');
    }
}
