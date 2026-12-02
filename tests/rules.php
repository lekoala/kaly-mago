<?php

declare(strict_types=1);

/**
 * Behaviour corpus for the linter rules.
 *
 * Each case runs Mago in a throwaway workspace through the same extension host
 * a consumer uses. The result is `path:line code: message`; the harness treats
 * an invalid report, an engine error or an extension crash as a failure, never
 * as an empty green run.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

$package = dirname(__DIR__);
$mago = $package . '/vendor/bin/mago';
$failures = 0;

/**
 * @param array<string, string> $files path => source
 * @return list<string>
 */
function lint(string $rule, string $code, array $files, bool $brokenWorker = false): array
{
    global $package, $mago;

    $workspace = sys_get_temp_dir() . '/kaly-mago-rule-' . bin2hex(random_bytes(6));
    mkdir($workspace, 0700, true);

    try {
        foreach ($files as $path => $source) {
            $target = $workspace . '/' . $path;
            $directory = dirname($target);
            if (!is_dir($directory)) {
                mkdir($directory, 0700, true);
            }
            file_put_contents($target, $source);
        }

        mkdir($workspace . '/.mago');
        $worker = $brokenWorker
            ? "<?php\nthis is not valid php\n"
            : "<?php\nrequire "
            . var_export($package . '/vendor/autoload.php', true)
            . ";\n"
            . "(new Mago\\Sdk\\Worker(Kaly\\Mago\\KalyExtension::create([{$rule}], analyzerPlugins: [])))->run();\n";
        file_put_contents($workspace . '/.mago/worker.php', $worker);
        file_put_contents(
            $workspace . '/mago.toml',
            "[source]\npaths = [\".\"]\nexcludes = [\".mago\", \"vendor\"]\n"
            . "[extension-hosts.kaly]\ncommand = [\"php\", \".mago/worker.php\"]\n",
        );

        $process = proc_open(
            [
                PHP_BINARY,
                $mago,
                '--workspace',
                $workspace,
                'lint',
                '--only',
                $code,
                '--reporting-format',
                'json',
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if ($process === false) {
            throw new RuntimeException('Unable to start Mago');
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        foreach (['ERROR', 'Fatal error', 'worker failed', 'disconnected', 'Parse error'] as $marker) {
            if (str_contains($stderr, $marker)) {
                throw new RuntimeException("Mago reported an engine or extension error:\n{$stderr}");
            }
        }
        if ($status !== 0 && $status !== 1) {
            throw new RuntimeException("Mago exited with status {$status}:\n{$stdout}\n{$stderr}");
        }

        $report = json_decode((string) $stdout, true);
        if (!is_array($report) || !is_array($report['issues'] ?? null)) {
            throw new RuntimeException("Mago did not return a report (exit {$status}):\n{$stdout}\n{$stderr}");
        }

        $issues = [];
        foreach ($report['issues'] as $issue) {
            if (($issue['code'] ?? null) !== $code) {
                continue;
            }
            $annotation = $issue['annotations'][0] ?? null;
            if (!is_array($annotation)) {
                throw new RuntimeException("A {$code} issue has no location");
            }
            $span = $annotation['span'] ?? [];
            $file = $span['file_id']['name'] ?? null;
            $line = $span['start']['line'] ?? null;
            $message = $issue['message'] ?? null;
            if (!is_string($file) || !is_int($line) || !is_string($message)) {
                throw new RuntimeException("A {$code} issue has an incomplete location");
            }
            $issues[] = $file . ':' . $line . ' ' . $code . ': ' . $message;
        }
        sort($issues, SORT_NATURAL);

        return $issues;
    } finally {
        remove($workspace);
    }
}

function remove(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $entry) {
        $pathname = $entry->getPathname();
        $entry->isDir() && !$entry->isLink() ? rmdir($pathname) : unlink($pathname);
    }
    rmdir($path);
}

/**
 * @param list<string> $expected
 * @param list<string> $actual
 */
function check(string $name, array $expected, array $actual): void
{
    global $failures;

    if ($expected === $actual) {
        echo "PASSED  {$name}\n";

        return;
    }

    $failures++;
    echo "FAILED  {$name}\n";
    echo "Expected:\n  " . implode("\n  ", $expected) . "\n";
    echo "Actual:\n  " . implode("\n  ", $actual) . "\n";
}

function expectFailure(string $name, callable $callback): void
{
    global $failures;

    try {
        $callback();
    } catch (RuntimeException) {
        echo "PASSED  {$name}\n";

        return;
    }

    $failures++;
    echo "FAILED  {$name}: the broken worker produced a green result\n";
}

$noExit = 'new Kaly\\Mago\\Rule\\NoExitRule()';

check(
    'no-exit: exit and die are reported',
    [
        'src/stop.php:7 kaly/no-exit: exit/die ends the surrounding process with its own status.',
        'src/stop.php:8 kaly/no-exit: exit/die ends the surrounding process with its own status.',
    ],
    lint($noExit, 'kaly/no-exit', [
        'src/stop.php' => <<<'PHP'
            <?php

            final class Stop
            {
                public function run(): void
                {
                    exit(0);
                    die(1);
                }
            }
            PHP,
    ]),
);

check('no-exit: process boundaries and a method named exit pass', [], lint($noExit, 'kaly/no-exit', [
    'tests/bootstrap.php' => "<?php\nexit(0);\n",
    'bin/check-example.php' => "<?php\nexit(1);\n",
    'src/close.php' => <<<'PHP'
        <?php

        final class Closes
        {
            public function exit(): void {}

            public function close(): void
            {
                $this->exit();
            }
        }
        PHP,
]));

check(
    'no-exit: directory and file exemptions are anchored at the workspace root',
    [
        'src/Module/bin/tool.php:2 kaly/no-exit: exit/die ends the surrounding process with its own status.',
        'src/tests/bootstrap.php:2 kaly/no-exit: exit/die ends the surrounding process with its own status.',
    ],
    lint($noExit, 'kaly/no-exit', [
        'src/Module/bin/tool.php' => "<?php\nexit(0);\n",
        'src/tests/bootstrap.php' => "<?php\nexit(0);\n",
    ]),
);

check('no-exit: a shebang script is a process boundary by default', [], lint($noExit, 'kaly/no-exit', [
    'src/script.php' => "#!/usr/bin/env php\n<?php\nexit(2);\n",
]));

check(
    'no-exit: the shebang exemption is configurable',
    [
        'src/script.php:3 kaly/no-exit: exit/die ends the surrounding process with its own status.',
    ],
    lint('new Kaly\\Mago\\Rule\\NoExitRule(allowShebang: false)', 'kaly/no-exit', [
        'src/script.php' => "#!/usr/bin/env php\n<?php\nexit(2);\n",
    ]),
);

$clock = 'new Kaly\\Mago\\Rule\\NoImplicitClockReadRule()';

check(
    'no-implicit-clock-read: bare, relative and time() calls are reported',
    [
        'src/Now.php:6 kaly/no-implicit-clock-read: A `new DateTime*()` without a datetime argument reads the wall clock.',
        'src/Now.php:7 kaly/no-implicit-clock-read: Relative date literal \'now\' reads an unstated clock.',
        'src/Now.php:8 kaly/no-implicit-clock-read: Relative date literal \'+1 day\' reads an unstated clock.',
        'src/Now.php:9 kaly/no-implicit-clock-read: Relative date literal \'next monday\' reads an unstated clock.',
        'src/Now.php:10 kaly/no-implicit-clock-read: Relative date literal \'1 day\' reads an unstated clock.',
        'src/Now.php:11 kaly/no-implicit-clock-read: Relative date literal \'first day of next month\' reads an unstated clock.',
        'src/Now.php:12 kaly/no-implicit-clock-read: `time()` reads the wall clock.',
    ],
    lint($clock, 'kaly/no-implicit-clock-read', [
        'src/Now.php' => <<<'PHP'
            <?php

            function now(): array
            {
                return [
                    new DateTimeImmutable(),
                    new DateTimeImmutable('now'),
                    new DateTimeImmutable('+1 day'),
                    new DateTimeImmutable('next monday'),
                    new DateTimeImmutable('1 day'),
                    new DateTimeImmutable('first day of next month'),
                    time(),
                ];
            }
            PHP,
    ]),
);

check('no-implicit-clock-read: parsing and injected values are not clock reads', [], lint($clock, 'kaly/no-implicit-clock-read', [
    'src/Parsing.php' => <<<'PHP'
        <?php

        function parse(string $value): array
        {
            return [
                new DateTimeImmutable('2026-01-01'),
                new DateTimeImmutable($value),
                DateTimeImmutable::createFromFormat('Y-m-d', '2026-01-01'),
                date('Y-m-d', 1767225600),
            ];
        }
        PHP,
]));

check(
    'no-implicit-clock-read: empty literals and no-parentheses instantiations are reported',
    [
        'src/Empty.php:2 kaly/no-implicit-clock-read: An empty datetime string reads the wall clock.',
        'src/Empty.php:3 kaly/no-implicit-clock-read: A `new DateTime*()` without a datetime argument reads the wall clock.',
    ],
    lint($clock, 'kaly/no-implicit-clock-read', [
        'src/Empty.php' => "<?php\nnew DateTimeImmutable('');\nnew DateTimeImmutable;\n",
    ]),
);

check(
    'no-implicit-clock-read: named arguments follow the constructor contract',
    [
        'src/Named.php:3 kaly/no-implicit-clock-read: Relative date literal \'now\' reads an unstated clock.',
        'src/Named.php:4 kaly/no-implicit-clock-read: A `new DateTime*()` without a datetime argument reads the wall clock.',
    ],
    lint($clock, 'kaly/no-implicit-clock-read', [
        'src/Named.php' => <<<'PHP'
            <?php

            new DateTimeImmutable(datetime: 'now');
            new DateTimeImmutable(timezone: new DateTimeZone('UTC'));
            new DateTimeImmutable(datetime: $value);
            new DateTimeImmutable(datetime: '2026-01-01');
            PHP,
    ]),
);

check(
    'no-implicit-clock-read: aliases and fully qualified names resolve to DateTime',
    [
        'src/Alias.php:5 kaly/no-implicit-clock-read: A `new DateTime*()` without a datetime argument reads the wall clock.',
        'src/Fqn.php:2 kaly/no-implicit-clock-read: Relative date literal \'now\' reads an unstated clock.',
    ],
    lint($clock, 'kaly/no-implicit-clock-read', [
        'src/Alias.php' => <<<'PHP'
            <?php

            use DateTimeImmutable as DT;

            new DT();
            PHP,
        'src/Fqn.php' => "<?php\nnew \\DateTimeImmutable('now');\n",
    ]),
);

check('no-implicit-clock-read: local and imported homonyms are not DateTime', [], lint($clock, 'kaly/no-implicit-clock-read', [
    'src/Homonym.php' => <<<'PHP'
        <?php

        namespace App\Clock;

        final class DateTimeImmutable {}

        new DateTimeImmutable();
        PHP,
    'src/Imported.php' => <<<'PHP'
        <?php

        use App\Fake\DateTimeImmutable;

        new DateTimeImmutable();
        PHP,
]));

check('no-implicit-clock-read: dynamic class names are left alone', [], lint($clock, 'kaly/no-implicit-clock-read', [
    'src/Dynamic.php' => "<?php\nnew \$class();\n",
]));

check(
    'no-implicit-clock-read: time() is resolved, not matched textually',
    [
        'src/Time.php:2 kaly/no-implicit-clock-read: `time()` reads the wall clock.',
        'src/Time.php:3 kaly/no-implicit-clock-read: `time()` reads the wall clock.',
    ],
    lint($clock, 'kaly/no-implicit-clock-read', [
        'src/Time.php' => "<?php\ntime();\n\\\\time();\n",
        'src/LocalTime.php' => <<<'PHP'
            <?php

            namespace App\Clock;

            function time(): int
            {
                return 1;
            }

            time();
            PHP,
        'src/ImportedTime.php' => <<<'PHP'
            <?php

            use function App\Clock\time;

            time();
            PHP,
    ]),
);

$clockDir = "new Kaly\\Mago\\Rule\\NoImplicitClockReadRule(allowedDirectories: ['src/Clock'])";

check('no-implicit-clock-read: a configured clock directory is allowed', [], lint($clockDir, 'kaly/no-implicit-clock-read', [
    'src/Clock/SystemClock.php' => "<?php\nfunction now(): DateTimeImmutable { return new DateTimeImmutable(); }\n",
]));

check(
    'no-implicit-clock-read: a configured clock file is exact',
    [
        'src/Module/Clock.php:2 kaly/no-implicit-clock-read: A `new DateTime*()` without a datetime argument reads the wall clock.',
    ],
    lint("new Kaly\\Mago\\Rule\\NoImplicitClockReadRule(allowedFiles: ['src/Clock.php'])", 'kaly/no-implicit-clock-read', [
        'src/Module/Clock.php' => "<?php\nnew DateTimeImmutable();\n",
    ]),
);

check(
    'no-implicit-clock-read: modules are a source root by default',
    [
        'modules/Foo/Now.php:2 kaly/no-implicit-clock-read: A `new DateTime*()` without a datetime argument reads the wall clock.',
    ],
    lint($clock, 'kaly/no-implicit-clock-read', [
        'modules/Foo/Now.php' => "<?php\nfunction now(): DateTimeImmutable { return new DateTimeImmutable(); }\n",
    ]),
);

check('no-implicit-clock-read: tests are not a source root unless configured', [], lint($clock, 'kaly/no-implicit-clock-read', [
    'tests/NowTest.php' => "<?php\nfunction now(): DateTimeImmutable { return new DateTimeImmutable(); }\n",
]));

check(
    'no-implicit-clock-read: configured test roots are checked',
    [
        'tests/Db/Fixture.php:2 kaly/no-implicit-clock-read: A `new DateTime*()` without a datetime argument reads the wall clock.',
    ],
    lint("new Kaly\\Mago\\Rule\\NoImplicitClockReadRule(sourceRoots: ['tests/Db'])", 'kaly/no-implicit-clock-read', [
        'tests/Db/Fixture.php' => "<?php\nfunction now(): DateTimeImmutable { return new DateTimeImmutable(); }\n",
    ]),
);

expectFailure('rule harness: a broken extension is an error, not an empty pass', static function (): void {
    lint(
        'new Kaly\\Mago\\Rule\\NoExitRule()',
        'kaly/no-exit',
        [
            'src/stop.php' => "<?php\nexit(0);\n",
        ],
        brokenWorker: true,
    );
});

exit($failures === 0 ? 0 : 1);
