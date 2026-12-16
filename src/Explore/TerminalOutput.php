<?php

declare(strict_types=1);

namespace Kaly\Mago\Explore;

/**
 * @internal
 * @experimental
 */
final class TerminalOutput
{
    public static function safe(string $output): string
    {
        $asciiSafe = preg_replace_callback(
            '/[\x00-\x08\x0B-\x1F\x7F]/',
            static fn(array $matches): string => sprintf('\\x%02X', ord($matches[0])),
            $output,
        );
        $safe = preg_replace_callback(
            '/\xC2[\x80-\x9F]/',
            static fn(array $matches): string => sprintf('\\u%04X', ord($matches[0][1])),
            $asciiSafe ?? $output,
        );

        return $safe ?? $output;
    }
}
