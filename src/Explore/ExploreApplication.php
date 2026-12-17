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
            fwrite(STDERR, TerminalOutput::safe(self::usage()));

            return self::USAGE;
        }

        $currentDirectory = getcwd();
        $path = $currentDirectory === false ? '.' : $currentDirectory;
        $query = null;
        $kind = null;
        $all = false;
        $source = false;
        $calls = false;
        $referencePrefixes = null;
        $limit = 8;
        foreach ($argv as $argument) {
            if ($argument === '--help' || $argument === '-h') {
                fwrite(STDOUT, TerminalOutput::safe(self::usage()));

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
            if ($argument === '--calls') {
                $calls = true;
                continue;
            }
            if (str_starts_with($argument, '--links=')) {
                $value = substr($argument, 8);
                if (!preg_match('/^[A-Z][A-Z0-9]*(?:,[A-Z][A-Z0-9]*)*$/D', $value)) {
                    fwrite(STDERR, TerminalOutput::safe("Expected --links=MY,ADR with uppercase alphanumeric prefixes.\n"));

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
                fwrite(STDERR, TerminalOutput::safe("Unknown option `{$argument}`.\n\n" . self::usage()));

                return self::USAGE;
            }
            if ($query !== null) {
                fwrite(STDERR, TerminalOutput::safe("Only one exploration query may be supplied.\n\n" . self::usage()));

                return self::USAGE;
            }
            $query = $argument;
        }

        try {
            $explorer = new ProjectExplorer($path, $referencePrefixes);
            $result = $explorer->explore($query, [
                'kind' => $kind,
                'all' => $all,
                'limit' => $limit,
                'source' => $source,
                'calls' => $calls,
            ]);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            fwrite(STDERR, TerminalOutput::safe('Error: ' . $exception->getMessage() . "\n"));

            return self::USAGE;
        }

        fwrite(STDOUT, TerminalOutput::safe($result['output']));

        return $result['status'];
    }

    private static function usage(): string
    {
        return <<<'TEXT'
            Kaly Mago experimental explorer

            Usage:
              kaly-mago explore [query] [--path=PROJECT] [--kind=KIND] [--limit=N] [--all] [--source] [--calls] [--links=MY,ADR]
              kaly-mago why ID [--path=PROJECT] [--archive=DIRECTORY|REF:DIRECTORY]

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
