<?php

declare(strict_types=1);

namespace Kaly\Mago\Explore;

/**
 * @internal
 * @experimental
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
            fwrite(STDERR, self::usage());

            return self::USAGE;
        }

        $currentDirectory = getcwd();
        $path = $currentDirectory === false ? '.' : $currentDirectory;
        $query = null;
        $kind = null;
        $all = false;
        $limit = 8;
        foreach ($argv as $argument) {
            if ($argument === '--help' || $argument === '-h') {
                fwrite(STDOUT, self::usage());

                return self::SUCCESS;
            }
            if ($argument === '--all') {
                $all = true;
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
                fwrite(STDERR, "Unknown option `{$argument}`.\n\n" . self::usage());

                return self::USAGE;
            }
            if ($query !== null) {
                fwrite(STDERR, "Only one exploration query may be supplied.\n\n" . self::usage());

                return self::USAGE;
            }
            $query = $argument;
        }

        try {
            $explorer = new ProjectExplorer($path);
            $result = $explorer->explore($query, ['kind' => $kind, 'all' => $all, 'limit' => $limit]);
        } catch (\InvalidArgumentException|\RuntimeException $exception) {
            fwrite(STDERR, 'Error: ' . $exception->getMessage() . "\n");

            return self::USAGE;
        }

        fwrite(STDOUT, $result['output']);

        return $result['status'];
    }

    private static function usage(): string
    {
        return <<<'TEXT'
            Kaly Mago experimental explorer

            Usage:
              kaly-mago explore [query] [--path=PROJECT] [--kind=KIND] [--limit=N] [--all]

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
