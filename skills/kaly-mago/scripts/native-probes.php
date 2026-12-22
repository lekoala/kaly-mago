<?php

declare(strict_types=1);

/**
 * Native-only Mago 1.67.0 smoke corpus. No Kaly worker is registered.
 * Usage: php native-probes.php [--candidate] /absolute/path/to/mago
 *    or: php native-probes.php [--candidate] php /absolute/path/to/vendor/bin/mago
 * Expected base codes are validated against Mago 1.67.0. The default mode requires
 * that exact reference version; --candidate runs the same assertions against
 * the installed Mago binary when evaluating an upgrade. Cases marked with
 * `since` additionally validate newer native capabilities on capable candidates.
 */
$arguments = array_slice($argv, 1);
$candidate = in_array('--candidate', $arguments, true);
$command = array_values(array_filter($arguments, static fn(string $argument): bool => $argument !== '--candidate')) ?: ['mago'];
$cases = [
    'parameter-name-mismatch' => ['expected' => ['incompatible-parameter-name'], 'source' => <<<'PHP'
        interface Transfer { public function execute(int $source): int; }
        final class TransferImpl implements Transfer {
            public function execute(int $from): int { return $from; }
        }
        PHP],
    'parameter-name-match' => ['expected' => [], 'source' => <<<'PHP'
        interface Transfer { public function execute(int $source): int; }
        final class TransferImpl implements Transfer {
            public function execute(int $source): int { return $source; }
        }
        PHP],
    'no-named-arguments' => ['expected' => ['named-argument-not-allowed'], 'source' => <<<'PHP'
        /** @no-named-arguments */
        final class Service {
            public static function compute(int $value): int { return $value; }
        }
        echo Service::compute(value: 1);
        PHP],
    'no-named-arguments-renamed-override' => ['expected' => [], 'source' => <<<'PHP'
        interface Runner {
            /** @no-named-arguments */
            public function run(int $count): void;
        }
        final class Job implements Runner {
            public function run(int $times): void { echo $times; }
        }
        PHP],
    'non-exhaustive-enum' => ['expected' => ['match-not-exhaustive'], 'source' => <<<'PHP'
        enum Status { case Draft; case Published; case Archived; }
        function label(Status $status): string {
            return match ($status) {
                Status::Draft => 'draft',
                Status::Published => 'published',
            };
        }
        PHP],
    'exhaustive-enum' => ['expected' => [], 'source' => <<<'PHP'
        enum Status { case Draft; case Published; case Archived; }
        function label(Status $status): string {
            return match ($status) {
                Status::Draft => 'draft',
                Status::Published => 'published',
                Status::Archived => 'archived',
            };
        }
        PHP],
    'enum-default-covers-new-case' => ['expected' => [], 'source' => <<<'PHP'
        enum Status { case Draft; case Published; case Archived; }
        function label(Status $status): string {
            return match ($status) {
                Status::Draft => 'draft',
                default => 'other',
            };
        }
        PHP],
    'inheritors-concrete-forbidden' => ['expected' => ['invalid-implement'], 'source' => <<<'PHP'
        /** @inheritors Success */
        interface Result {}
        final class Success implements Result {}
        final class Other implements Result {}
        PHP],
    'sealed-alias' => ['expected' => ['invalid-implement'], 'source' => <<<'PHP'
        /** @sealed Success */
        interface Result {}
        final class Success implements Result {}
        final class Other implements Result {}
        PHP],
    'inheritors-abstract-exemption' => ['expected' => [], 'source' => <<<'PHP'
        /** @inheritors Success */
        interface Result {}
        final class Success implements Result {}
        abstract class UnlistedIntermediate implements Result {}
        PHP],
    'inheritors-trait' => ['expected' => ['invalid-trait-use'], 'source' => <<<'PHP'
        /** @inheritors Entity */
        trait Helpers {}
        final class Entity { use Helpers; }
        final class Other { use Helpers; }
        PHP],
    'must-use' => ['expected' => ['unused-function-call'], 'source' => <<<'PHP'
        /** @must-use */
        function calculatedValue(): int { return 42; }
        calculatedValue();
        PHP],
    'must-use-consumed' => ['expected' => [], 'source' => <<<'PHP'
        /** @must-use */
        function calculatedValue(): int { return 42; }
        echo calculatedValue();
        PHP],
    'api-classification' => [
        'expected' => ['missing-api-or-internal'],
        'options' => "require-api-or-internal = true\n",
        'source' => <<<'PHP'
            interface Unclassified {}
            /** @api */
            interface PublicContract {}
            /** @internal */
            interface InternalContract {}
            PHP,
    ],
    'internal-namespace-use' => ['expected' => [], 'source' => <<<'PHP'
        namespace Library\Internal {
            /** @internal */
            final class Helper { public static function value(): int { return 1; } }
        }
        namespace Consumer {
            echo \Library\Internal\Helper::value();
        }
        PHP],
    'pure-body-effect' => ['expected' => ['impure-construct'], 'source' => <<<'PHP'
        /** @pure */
        function allegedPure(): int { echo 'effect'; return 42; }
        echo allegedPure();
        PHP],
    'mutation-free-body-write' => ['expected' => [], 'source' => <<<'PHP'
        final class Counter {
            public int $value = 0;
            /** @mutation-free */
            public function increment(): void { $this->value++; }
        }
        (new Counter())->increment();
        PHP],
    'native-function-blacklist' => ['tool' => 'lint', 'expected' => ['disallowed-functions'], 'config' => <<<'TOML'
        [linter.rules]
        disallowed-functions = { enabled = true, level = "error", functions = ["getenv"] }
        TOML, 'source' => <<<'PHP'
        echo getenv('APP_ENV');
        PHP],
    'native-exit-blacklist-php83' => ['tool' => 'lint', 'expected' => [], 'php' => '8.3', 'config' => <<<'TOML'
        [linter.rules]
        disallowed-functions = { enabled = true, level = "error", functions = ["exit", "die"] }
        TOML, 'source' => <<<'PHP'
        function stop_a(): never { exit(0); }
        function stop_b(): never { die; }
        PHP],
    'native-exit-blacklist-php84' => ['tool' => 'lint', 'expected' => [], 'php' => '8.4', 'config' => <<<'TOML'
        [linter.rules]
        disallowed-functions = { enabled = true, level = "error", functions = ["exit", "die"] }
        TOML, 'source' => <<<'PHP'
        function stop_a(): never { exit(0); }
        function stop_b(): never { die; }
        PHP],
    'guard-structural' => ['tool' => 'guard', 'expected' => ['must-be-final', 'only-public-methods'], 'config' => <<<'TOML'
        [[guard.structural.rules]]
        on = 'Example\**'
        target = 'class'
        must-be-final = true
        only-public-methods = ['__construct', '__invoke']
        TOML, 'source' => <<<'PHP'
        namespace Example;
        class Handler { public function unrelated(): void {} }
        PHP],
    'native-property-name-casing-control' => ['tool' => 'lint', 'expected' => ['property-name'], 'config' => <<<'TOML'
        [linter.rules]
        property-name = { enabled = true, level = "error", camel = true }
        TOML, 'source' => <<<'PHP'
        namespace Example;
        final class Probe {
            private \DateTimeImmutable $updated_at;
        }
        PHP],
    'native-property-name-selected-camel-name' => ['tool' => 'lint', 'expected' => [], 'config' => <<<'TOML'
        [linter.rules]
        property-name = { enabled = true, level = "error", camel = true }
        TOML, 'source' => <<<'PHP'
        namespace Example;
        final class Probe {
            private \DateTimeImmutable $updatedAt;
            private \DateTimeImmutable $publishedAt;
        }
        PHP],
    'array-function-inference' => ['expected' => [], 'source' => <<<'PHP'
        /**
         * @param array<array-key, int> $values
         * @return array<string, int>
         */
        function filter_string_keys(array $values): array
        {
            return array_filter($values, is_string(...), ARRAY_FILTER_USE_KEY);
        }

        /**
         * @template T of array
         * @param T $array
         * @return list<key-of<T>>
         */
        function keys_of(array $array): array
        {
            return array_keys($array);
        }

        /**
         * @param list<array<string, int>> $maps
         * @return list<list<string>>
         */
        function mapped_keys(array $maps): array
        {
            return array_map(keys_of(...), $maps);
        }

        /**
         * @param list<int> $left
         * @param list<int> $right
         * @return list<int>
         */
        function merged_list(array $left, array $right): array
        {
            return array_merge($left, $right);
        }

        /** @return list{'b', 'c'} */
        function sliced_tail(): array
        {
            return array_slice(['a', 'b', 'c'], 1);
        }
        PHP],
    'native-npath-complexity' => ['tool' => 'lint', 'since' => '1.68.0', 'expected' => ['excessive-npath-complexity'], 'config' => <<<'TOML'
        [linter.rules]
        excessive-npath-complexity = { enabled = true, level = "error", threshold = 2 }
        TOML, 'source' => <<<'PHP'
        function decide(int $left, int $right): int
        {
            $value = 0;
            if ($left > 0) {
                ++$value;
            }
            if ($right > 0) {
                ++$value;
            }
            return $value;
        }
        PHP],
    'guard-not-dependency-exception' => [
        'tool' => 'guard',
        'since' => '1.68.0',
        'expected' => [],
        'config' => <<<'TOML'
            [[guard.perimeter.restrictions]]
            dependency = 'Example\Infrastructure\Internal\**'
            not-dependency = ['Example\Infrastructure\Internal\Allowed']
            deny-from = ['Example\Application\**']
            kinds = ['class-like']
            reason = 'Only the public port is application-visible.'
            TOML,
        'source' => <<<'PHP'
            namespace Example\Infrastructure\Internal {
                final class Allowed {}
            }
            namespace Example\Application {
                use Example\Infrastructure\Internal\Allowed;
                final class UseAllowed {
                    public function run(): void { new Allowed(); }
                }
            }
            PHP,
    ],
    'guard-not-dependency-restriction' => [
        'tool' => 'guard',
        'since' => '1.68.0',
        'expected' => ['disallowed-instantiation', 'disallowed-use'],
        'config' => <<<'TOML'
            [[guard.perimeter.restrictions]]
            dependency = 'Example\Infrastructure\Internal\**'
            not-dependency = ['Example\Infrastructure\Internal\Allowed']
            deny-from = ['Example\Application\**']
            kinds = ['class-like']
            reason = 'Only the public port is application-visible.'
            TOML,
        'source' => <<<'PHP'
            namespace Example\Infrastructure\Internal {
                final class Hidden {}
            }
            namespace Example\Application {
                use Example\Infrastructure\Internal\Hidden;
                final class UseHidden {
                    public function run(): void { new Hidden(); }
                }
            }
            PHP,
    ],
    'pdo-statement-generic-iteration' => [
        'since' => '1.68.0',
        'expected' => [],
        'source' => <<<'PHP'
            use PDOStatement;
            /**
             * @param PDOStatement<array<string, mixed>> $statement
             * @return list<array<string, mixed>>
             */
            function pdoRows(PDOStatement $statement): array
            {
                $rows = [];
                foreach ($statement as $index => $row) {
                    $rows[$index] = $row;
                }
                return array_values($rows);
            }
            PHP,
    ],
    'pdo-statement-fetch-types-not-generic' => [
        'since' => '1.68.0',
        'expected' => ['invalid-return-statement', 'mixed-return-statement'],
        'source' => <<<'PHP'
            use PDO;
            use PDOStatement;
            /**
             * @param PDOStatement<array{id: int}> $statement
             * @return array{id: int}|false
             */
            function typedFetch(PDOStatement $statement): array|false
            {
                return $statement->fetch(PDO::FETCH_ASSOC);
            }
            /**
             * @param PDOStatement<array{id: int}> $statement
             * @return list<array{id: int}>
             */
            function typedFetchAll(PDOStatement $statement): array
            {
                return $statement->fetchAll(PDO::FETCH_ASSOC);
            }
            PHP,
    ],
    'guard-property-target' => [
        'tool' => 'guard',
        'expected' => [],
        'configError' => 'unknown variant `property`',
        'config' => <<<'TOML'
            [[guard.structural.rules]]
            on = 'Example\**'
            target = 'property'
            must-be-named = '!updatedAt'
            TOML,
        'source' => <<<'PHP'
            namespace Example;
            final class Schedule {
                private \DateTimeImmutable $updatedAt;
            }
            PHP,
    ],
];

function runCommand(array $command, string $workspace): array
{
    $out = $workspace . '/stdout.txt';
    $err = $workspace . '/stderr.txt';
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to launch Mago');
    }
    fclose($pipes[0]);
    $status = proc_close($process);
    return [$status, (string) file_get_contents($out), (string) file_get_contents($err)];
}

function removeTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $item) {
        if ($item->isDir() && !$item->isLink()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($path);
}

$root = sys_get_temp_dir() . '/mago-native-probes-' . bin2hex(random_bytes(6));
if (!mkdir($root, 0700, true)) {
    throw new RuntimeException('Unable to create workspace');
}
$failures = 0;
try {
    [$status, $version, $stderr] = runCommand([...$command, '--version'], $root);
    $versionOutput = $version . ' ' . $stderr;
    $referenceVersion = preg_match('/\b1\.67\.0\b/', $versionOutput) === 1;
    preg_match('/\b(\d+\.\d+\.\d+)\b/', $versionOutput, $versionMatch);
    $installedVersion = $versionMatch[1] ?? null;
    if ($status !== 0 || !$referenceVersion && !$candidate) {
        throw new RuntimeException("Expected Mago 1.67.0; got status {$status}: {$version}{$stderr}");
    }
    if (!$referenceVersion) {
        fwrite(STDERR, "Candidate mode: 1.67.0 base assertions plus supported newer-native probes.\n");
    }
    echo trim($version) . "\n";
    foreach ($cases as $name => $case) {
        if (isset($case['since']) && ($installedVersion === null || version_compare($installedVersion, $case['since'], '<'))) {
            echo "SKIP {$name} (requires Mago {$case['since']})\n";
            continue;
        }
        $workspace = $root . '/' . $name;
        mkdir($workspace . '/src', 0700, true);
        $php = $case['php'] ?? '8.4';
        $config =
            "php-version = \"{$php}\"\n[source]\npaths = [\"src\"]\n[analyzer]\nminimum-fail-level = \"warning\"\ncheck-throws = false\n"
            . ($case['options'] ?? '')
            . "\n"
            . ($case['config'] ?? '')
            . "\n";
        file_put_contents($workspace . '/mago.toml', $config);
        file_put_contents($workspace . '/src/Probe.php', "<?php\ndeclare(strict_types=1);\n" . $case['source'] . "\n");
        try {
            [$status, $out, $err] = runCommand([
                ...$command,
                '--workspace',
                $workspace,
                '--config',
                $workspace . '/mago.toml',
                $case['tool'] ?? 'analyze',
                '--reporting-format',
                'json',
            ], $workspace);
            if (isset($case['configError'])) {
                if ($status === 2 && str_contains($err, $case['configError'])) {
                    echo "PASS {$name}\n";
                    continue;
                }
                throw new RuntimeException(
                    "Expected a configuration error containing {$case['configError']}, got status {$status}: {$err}\n{$out}",
                );
            }
            if (
                !in_array($status, [0, 1], true) || preg_match('/\b(?:ERROR|Fatal error|Parse error|worker failed|disconnected)\b/', $err)
            ) {
                throw new RuntimeException("Mago failure ({$status}): {$err}\n{$out}");
            }
            $report = json_decode($out, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($report['issues'] ?? null)) {
                throw new RuntimeException('Missing JSON issues');
            }
            $codes = [];
            foreach ($report['issues'] as $issue) {
                $code = $issue['code'] ?? null;
                if (!is_string($code)) {
                    throw new RuntimeException('Issue lacks a code');
                }
                $codes[] = $code;
            }
            $codes = array_values(array_unique($codes));
            sort($codes);
            $expected = $case['expected'];
            sort($expected);
            if ($expected !== $codes || $status !== ($expected === [] ? 0 : 1)) {
                throw new RuntimeException(
                    'Expected ' . json_encode($expected) . ', got ' . json_encode($codes) . " (exit {$status})\n{$out}",
                );
            }
            echo "PASS {$name}\n";
        } catch (Throwable $e) {
            ++$failures;
            fwrite(STDERR, "FAIL {$name}: {$e->getMessage()}\n");
        }
    }
} catch (Throwable $e) {
    ++$failures;
    fwrite(STDERR, $e->getMessage() . "\n");
} finally {
    if ($failures === 0) {
        removeTree($root);
    } else {
        fwrite(STDERR, "Workspaces retained: {$root}\n");
    }
}
exit($failures === 0 ? 0 : 1);
