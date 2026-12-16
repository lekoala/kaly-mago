<?php

declare(strict_types=1);

namespace Kaly\Mago\Explore;

/**
 * @internal
 * @experimental
 *
 * @mago-expect lint:cyclomatic-complexity — one branch per explicit CLI option keeps experimental argument parsing visible.
 */
final class ExploreApplication
{
    public const SUCCESS = 0;
    public const NOT_FOUND = 1;
    public const USAGE = 2;

    /**
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        array_shift($argv);
        $command = array_shift($argv);
        if ($command !== 'explore') {
            fwrite(STDERR, self::terminalSafe(self::usage()));

            return self::USAGE;
        }

        $currentDirectory = getcwd();
        $path = $currentDirectory === false ? '.' : $currentDirectory;
        $query = null;
        $kind = null;
        $all = false;
        $source = false;
        $referencePrefixes = null;
        $limit = 8;
        foreach ($argv as $argument) {
            if ($argument === '--help' || $argument === '-h') {
                fwrite(STDOUT, self::terminalSafe(self::usage()));

                return self::SUCCESS;
            }
            if ($argument === '--all') {
                $all = true;
                continue;
            }
            if ($argument === '--source') {
                $source = true;
                continue;
            }
            if (str_starts_with($argument, '--links=')) {
                $value = substr($argument, 8);
                if (!preg_match('/^[A-Z][A-Z0-9]*(?:,[A-Z][A-Z0-9]*)*$/D', $value)) {
                    fwrite(STDERR, self::terminalSafe("Expected --links=MY,ADR with uppercase alphanumeric prefixes.\n"));

                    return self::USAGE;
                }
                $referencePrefixes = explode(',', $value);
                continue;
            }
            if (str_starts_with($argument, '--path=')) {
                $path = substr($argument, 7);
                continue;
            }
            if (str_starts_with($argument, '--kind=')) {
                $kind = substr($argument, 7);
                continue;
            }
            if (str_starts_with($argument, '--limit=')) {
                $limit = max(1, (int) substr($argument, 8));
                continue;
            }
            if (str_starts_with($argument, '--')) {
                fwrite(STDERR, self::terminalSafe("Unknown option `{$argument}`.\n\n" . self::usage()));

                return self::USAGE;
            }
            if ($query !== null) {
                fwrite(STDERR, self::terminalSafe("Only one exploration query may be supplied.\n\n" . self::usage()));

                return self::USAGE;
            }
            $query = $argument;
        }

        try {
            $explorer = new ProjectExplorer($path, $referencePrefixes);
            $result = $explorer->explore($query, ['kind' => $kind, 'all' => $all, 'limit' => $limit, 'source' => $source]);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            fwrite(STDERR, self::terminalSafe('Error: ' . $exception->getMessage() . "\n"));

            return self::USAGE;
        }

        fwrite(STDOUT, self::terminalSafe($result['output']));

        return $result['status'];
    }

    private static function terminalSafe(string $output): string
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

    private static function usage(): string
    {
        return <<<'TEXT'
            Kaly Mago experimental explorer

            Usage:
              kaly-mago explore [query] [--path=PROJECT] [--kind=KIND] [--limit=N] [--all] [--source] [--links=MY,ADR]

            Queries:
              (none)                         Project overview
              booking                        Domain, module or concept inventory
              booking:confirm                Scoped capability exploration
              BookingService                 Class, interface, trait, enum or function summary
              BookingService::confirm        Exact method source
              src/Booking/Service.php:42     Enclosing declaration at a file line

            Exit codes:
              0  Results were found
              1  No matching result was found
              2  Invalid, ambiguous or unusable input

            The command is read-only and does not execute project code.
            TEXT;
    }
}
