<?php

declare(strict_types=1);

/**
 * Behaviour corpus for the linter rules.
 *
 * Each case runs Mago in a throwaway workspace through the same extension host
 * a consumer uses. The expected value is `line: message`; Mago's JSON report
 * carries the source line, and the rule's message is the stable part of the
 * diagnostic.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

$package = dirname(__DIR__);
$mago = $package . '/vendor/bin/mago';
$failures = 0;

/**
 * @param array<string, string> $files path => source
 * @return list<string>
 */
function lint(string $rule, string $code, array $files): array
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
        file_put_contents(
            $workspace . '/.mago/worker.php',
            "<?php\nrequire "
            . var_export($package . '/vendor/autoload.php', true)
            . ";\n"
            . "(new Mago\\Sdk\\Worker(Kaly\\Mago\\KalyExtension::create([{$rule}], analyzerPlugins: [])))->run();\n",
        );
        file_put_contents(
            $workspace . '/mago.toml',
            "[source]\npaths = [\".\"]\nexcludes = [\".mago\", \"vendor\"]\n"
            . "[extension-hosts.kaly]\ncommand = [\"php\", \".mago/worker.php\"]\n",
        );

        $command = [
            PHP_BINARY,
            $mago,
            '--workspace',
            $workspace,
            'lint',
            '--only',
            $code,
            '--reporting-format',
            'json',
        ];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new RuntimeException('Unable to start Mago');
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        $report = json_decode((string) $stdout, true);
        if (!is_array($report)) {
            throw new RuntimeException("Mago did not return JSON (exit {$status}):\n{$stdout}\n{$stderr}");
        }

        $issues = [];
        foreach ($report['issues'] ?? [] as $issue) {
            if (($issue['code'] ?? null) !== $code) {
                continue;
            }
            $line = $issue['annotations'][0]['span']['start']['line'] ?? 0;
            $issues[] = $line . ': ' . ($issue['message'] ?? '');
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

$noExit = 'new Kaly\\Mago\\Rule\\NoExitRule()';

check(
    'no-exit: exit and die are reported',
    [
        '7: exit/die ends the surrounding process with its own status.',
        '8: exit/die ends the surrounding process with its own status.',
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
    'no-exit: a path prefix matches a segment, not a string prefix',
    [
        '2: exit/die ends the surrounding process with its own status.',
    ],
    lint($noExit, 'kaly/no-exit', [
        'src/bindings.php' => "<?php\nexit(0);\n",
    ]),
);

$clock = "new Kaly\\Mago\\Rule\\NoImplicitClockReadRule(allowedPaths: ['src/Clock'])";

check(
    'no-implicit-clock-read: bare, relative and time() calls are reported',
    [
        '5: A bare `new DateTime*()` reads the wall clock.',
        '6: A bare `new DateTime*()` reads the wall clock.',
        '7: Relative date literal \'now\' reads an unstated clock.',
        '8: Relative date literal \'+1 day\' reads an unstated clock.',
        '9: Relative date literal \'today\' reads an unstated clock.',
        '10: Relative date literal \'next monday\' reads an unstated clock.',
        '11: Relative date literal \'1 day\' reads an unstated clock.',
        '12: Relative date literal \'first day of next month\' reads an unstated clock.',
        '13: `time()` reads the wall clock.',
    ],
    lint($clock, 'kaly/no-implicit-clock-read', [
        'src/Now.php' => <<<'PHP'
            <?php

            function now(): array
            {
                new DateTimeImmutable();
                new DateTime();
                new DateTimeImmutable('now');
                new DateTimeImmutable('+1 day');
                new \DateTimeImmutable('today');
                new DateTimeImmutable('next monday');
                new DateTimeImmutable('1 day');
                new DateTimeImmutable('first day of next month');
                time();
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

check('no-implicit-clock-read: a configured clock implementation is allowed', [], lint($clock, 'kaly/no-implicit-clock-read', [
    'src/Clock/SystemClock.php' => "<?php\nfunction now(): DateTimeImmutable { return new DateTimeImmutable(); }\n",
]));

check(
    'no-implicit-clock-read: modules are a source root by default',
    [
        '2: A bare `new DateTime*()` reads the wall clock.',
    ],
    lint($clock, 'kaly/no-implicit-clock-read', [
        'modules/Foo/Now.php' => "<?php\nfunction now(): DateTimeImmutable { return new DateTimeImmutable(); }\n",
    ]),
);

check('no-implicit-clock-read: tests are not a source root', [], lint($clock, 'kaly/no-implicit-clock-read', [
    'tests/NowTest.php' => "<?php\nfunction now(): DateTimeImmutable { return new DateTimeImmutable(); }\n",
]));

$clockDb = "new Kaly\\Mago\\Rule\\NoImplicitClockReadRule(sourceRoots: ['tests/Db'])";

check(
    'no-implicit-clock-read: configured test roots are checked',
    [
        '2: A bare `new DateTime*()` reads the wall clock.',
    ],
    lint($clockDb, 'kaly/no-implicit-clock-read', [
        'tests/Db/Fixture.php' => "<?php\nfunction now(): DateTimeImmutable { return new DateTimeImmutable(); }\n",
    ]),
);

check(
    'no-implicit-clock-read: the first literal is read even with a timezone argument',
    [
        '2: Relative date literal \'now\' reads an unstated clock.',
    ],
    lint($clock, 'kaly/no-implicit-clock-read', [
        'src/Now.php' => "<?php\nnew DateTimeImmutable('now', new DateTimeZone('UTC'));\n",
    ]),
);

exit($failures === 0 ? 0 : 1);
