<?php

declare(strict_types=1);

namespace Kaly\Mago\Explore;

/**
 * @internal
 * @experimental
 *
 * @mago-expect lint:cyclomatic-complexity — one branch per explicit CLI option keeps experimental argument parsing visible.
 */
final class WhyApplication
{
    private const SUCCESS = 0;
    private const USAGE = 2;

    /**
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        array_shift($argv);
        array_shift($argv);

        $currentDirectory = getcwd();
        $path = $currentDirectory === false ? '.' : $currentDirectory;
        $archive = null;
        $identifier = null;
        foreach ($argv as $argument) {
            if ($argument === '--help' || $argument === '-h') {
                fwrite(STDOUT, TerminalOutput::safe(self::usage()));

                return self::SUCCESS;
            }
            if (str_starts_with($argument, '--path=')) {
                $path = substr($argument, 7);
                continue;
            }
            if (str_starts_with($argument, '--archive=')) {
                $archive = substr($argument, 10);
                continue;
            }
            if (str_starts_with($argument, '--')) {
                fwrite(STDERR, TerminalOutput::safe("Unknown option `{$argument}`.\n\n" . self::usage()));

                return self::USAGE;
            }
            if ($identifier !== null) {
                fwrite(STDERR, TerminalOutput::safe("Only one historical reference may be supplied.\n\n" . self::usage()));

                return self::USAGE;
            }
            $identifier = $argument;
        }

        $root = realpath($path);
        if ($root === false || !is_dir($root)) {
            fwrite(STDERR, TerminalOutput::safe("Project path does not exist or is not a directory: {$path}\n"));

            return self::USAGE;
        }
        $archive ??= $this->configuredArchive($root);
        if ($identifier === null || $archive === null || $archive === '') {
            fwrite(STDERR, TerminalOutput::safe(self::usage()));

            return self::USAGE;
        }

        $result = (new HistoricalArchive($root))->read($identifier, $archive);
        if ($result['output'] !== '') {
            fwrite(STDOUT, TerminalOutput::safe($result['output']));
        }
        if ($result['error'] !== '') {
            fwrite(STDERR, TerminalOutput::safe($result['error']));
        }

        return $result['status'];
    }

    private function configuredArchive(string $root): ?string
    {
        $configFile = $root . '/kaly-mago-explore.json';
        if (!is_file($configFile)) {
            return null;
        }
        $decoded = json_decode((string) file_get_contents($configFile), true);
        if (!is_array($decoded) || !array_key_exists('historicalArchive', $decoded) || !is_string($decoded['historicalArchive'])) {
            return null;
        }

        return $decoded['historicalArchive'];
    }

    private static function usage(): string
    {
        return <<<'TEXT'
            Usage:
              kaly-mago why ID [--path=PROJECT] [--archive=DIRECTORY|REF:DIRECTORY]

            Examples:
              kaly-mago why GH-127 --archive=archive/issues
              kaly-mago why GH-127 --archive=origin/archive/tracker:issues

            Exit codes:
              0  Record was found
              1  Record is missing from a readable archive
              2  Invalid input or unavailable/unreadable archive
            TEXT;
    }
}
