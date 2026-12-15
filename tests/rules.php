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
 * @param list<string> $extensions
 * @return list<string>
 */
function lint(
    string $rule,
    string $code,
    array $files,
    bool $brokenWorker = false,
    array $extensions = ['php'],
    bool $useOnly = true,
    string $extraConfig = '',
    string $phpVersion = '',
): array {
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
        $extensionList = implode(', ', array_map(static fn(string $extension): string => '"' . $extension . '"', $extensions));
        $versionConfig = $phpVersion === '' ? '' : "php-version = \"{$phpVersion}\"\n";
        file_put_contents(
            $workspace . '/mago.toml',
            $versionConfig
            . "[source]\npaths = [\".\"]\nextensions = [{$extensionList}]\nexcludes = [\".mago\", \"vendor\"]\n"
            . $extraConfig
            . "[extension-hosts.kaly]\ncommand = [\"php\", \".mago/worker.php\"]\n",
        );

        $command = [
            PHP_BINARY,
            $mago,
            '--workspace',
            $workspace,
            'lint',
        ];
        if ($useOnly) {
            $command[] = '--only';
            $command[] = $code;
        }
        $command[] = '--reporting-format';
        $command[] = 'json';

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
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

$environment = 'new Kaly\\Mago\\Rule\\NoDirectEnvironmentAccessRule()';

check(
    'no-direct-environment-access: getenv and $_ENV are reported',
    [
        'src/Environment.php:2 kaly/no-direct-environment-access: `getenv()` accesses process environment state directly.',
        'src/Environment.php:3 kaly/no-direct-environment-access: `getenv()` accesses process environment state directly.',
        'src/Environment.php:4 kaly/no-direct-environment-access: `$_ENV` accesses process environment state directly.',
    ],
    lint($environment, 'kaly/no-direct-environment-access', [
        'src/Environment.php' => <<<'PHP'
            <?php
            getenv();
            getenv('DATABASE_URL');
            $secret = $_ENV['APP_SECRET'];
            $env = $_SERVER['APP_ENV'];
            putenv('APP_ENV=test');
            PHP,
    ]),
);

check(
    'no-direct-environment-access: configured server keys are exact',
    [
        "src/Server.php:2 kaly/no-direct-environment-access: `\$_SERVER['APP_ENV']` accesses configured environment state through the server bag.",
    ],
    lint("new Kaly\\Mago\\Rule\\NoDirectEnvironmentAccessRule(serverKeys: ['APP_ENV'])", 'kaly/no-direct-environment-access', [
        'src/Server.php' => <<<'PHP'
            <?php
            $env = $_SERVER['APP_ENV'];
            $host = $_SERVER['HTTP_HOST'];
            $unknown = $_SERVER[$key];
            $case = $_SERVER['app_env'];
            PHP,
    ]),
);

check(
    'no-direct-environment-access: source roots and exemptions are anchored',
    [
        'modules/Foo/Env.php:2 kaly/no-direct-environment-access: `getenv()` accesses process environment state directly.',
        'src/Module/Configuration/Env.php:2 kaly/no-direct-environment-access: `getenv()` accesses process environment state directly.',
    ],
    lint(
        "new Kaly\\Mago\\Rule\\NoDirectEnvironmentAccessRule(allowedFiles: ['src/Config.php'], allowedDirectories: ['src/Configuration'])",
        'kaly/no-direct-environment-access',
        [
            'src/Config.php' => "<?php\ngetenv();\n",
            'src/Configuration/Env.php' => "<?php\ngetenv();\n",
            'tests/Env.php' => "<?php\ngetenv();\n",
            'modules/Foo/Env.php' => "<?php\ngetenv();\n",
            'src/Module/Configuration/Env.php' => "<?php\ngetenv();\n",
        ],
    ),
);

check('no-direct-environment-access: imported homonyms are not environment access', [], lint(
    $environment,
    'kaly/no-direct-environment-access',
    [
        'src/ImportedEnv.php' => <<<'PHP'
            <?php

            use function App\Env\getenv;

            getenv();
            PHP,
        'src/LocalEnv.php' => <<<'PHP'
            <?php

            namespace App\Env;

            function getenv(): string
            {
                return 'local';
            }

            getenv();
            PHP,
    ],
));

$ambient = 'new Kaly\\Mago\\Rule\\NoAmbientStateMutationRule()';

check(
    'no-ambient-state-mutation: process-wide mutators are reported',
    [
        'src/Mutation.php:2 kaly/no-ambient-state-mutation: `putenv()` mutates process-wide runtime state.',
        'src/Mutation.php:3 kaly/no-ambient-state-mutation: `date_default_timezone_set()` mutates process-wide runtime state.',
        'src/Mutation.php:4 kaly/no-ambient-state-mutation: `setlocale()` mutates process-wide runtime state.',
        'src/Mutation.php:5 kaly/no-ambient-state-mutation: `chdir()` mutates process-wide runtime state.',
        'src/Mutation.php:6 kaly/no-ambient-state-mutation: `ini_set()` mutates process-wide runtime state.',
        'src/Mutation.php:7 kaly/no-ambient-state-mutation: `ini_alter()` mutates process-wide runtime state.',
        'src/Mutation.php:8 kaly/no-ambient-state-mutation: `ini_restore()` mutates process-wide runtime state.',
    ],
    lint($ambient, 'kaly/no-ambient-state-mutation', [
        'src/Mutation.php' => <<<'PHP'
            <?php
            putenv('FEATURE_ENABLED=1');
            date_default_timezone_set('UTC');
            setlocale(LC_ALL, 'C');
            chdir('/tmp');
            ini_set('memory_limit', '-1');
            ini_alter('memory_limit', '-1');
            ini_restore('memory_limit');
            PHP,
    ]),
);

check(
    'no-ambient-state-mutation: accessors are reported only with mutating arguments',
    [
        'src/Accessors.php:5 kaly/no-ambient-state-mutation: `error_reporting()` mutates process-wide runtime state.',
        'src/Accessors.php:6 kaly/no-ambient-state-mutation: `umask()` mutates process-wide runtime state.',
        'src/Accessors.php:7 kaly/no-ambient-state-mutation: `mb_internal_encoding()` mutates process-wide runtime state.',
    ],
    lint($ambient, 'kaly/no-ambient-state-mutation', [
        'src/Accessors.php' => <<<'PHP'
            <?php
            error_reporting();
            umask();
            mb_internal_encoding();
            error_reporting(E_ALL);
            umask(0);
            mb_internal_encoding('UTF-8');
            error_reporting(...$levels);
            error_reporting(null);
            umask(null);
            mb_internal_encoding(null);
            PHP,
    ]),
);

check(
    'no-ambient-state-mutation: bootstrap exemptions and source roots are anchored',
    [
        'modules/Foo/Bootstrap.php:2 kaly/no-ambient-state-mutation: `putenv()` mutates process-wide runtime state.',
        'src/Module/Bootstrap/init.php:2 kaly/no-ambient-state-mutation: `putenv()` mutates process-wide runtime state.',
    ],
    lint(
        "new Kaly\\Mago\\Rule\\NoAmbientStateMutationRule(allowedFiles: ['src/bootstrap.php'], allowedDirectories: ['src/Bootstrap'])",
        'kaly/no-ambient-state-mutation',
        [
            'src/bootstrap.php' => "<?php\nputenv('X=1');\n",
            'src/Bootstrap/init.php' => "<?php\nputenv('X=1');\n",
            'tests/bootstrap.php' => "<?php\nputenv('X=1');\n",
            'modules/Foo/Bootstrap.php' => "<?php\nputenv('X=1');\n",
            'src/Module/Bootstrap/init.php' => "<?php\nputenv('X=1');\n",
        ],
    ),
);

check('no-ambient-state-mutation: imported homonyms are not ambient mutation', [], lint($ambient, 'kaly/no-ambient-state-mutation', [
    'src/ImportedMutation.php' => <<<'PHP'
        <?php

        use function App\Runtime\putenv;

        putenv('X=1');
        PHP,
    'src/LocalMutation.php' => <<<'PHP'
        <?php

        namespace App\Runtime;

        function putenv(string $value): bool
        {
            return true;
        }

        putenv('X=1');
        PHP,
]));

check(
    'no-ambient-state-mutation: the mutation lists are configurable',
    [
        'src/CustomMutation.php:2 kaly/no-ambient-state-mutation: `opcache_reset()` mutates process-wide runtime state.',
    ],
    lint(
        "new Kaly\\Mago\\Rule\\NoAmbientStateMutationRule(mutatingFunctions: ['opcache_reset'], accessorFunctions: [])",
        'kaly/no-ambient-state-mutation',
        [
            'src/CustomMutation.php' => <<<'PHP'
                <?php
                opcache_reset();
                putenv('X=1');
                error_reporting(E_ALL);
                PHP,
        ],
    ),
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
    'no-implicit-clock-read: formatting and relative parser calls without explicit timestamps are reported',
    [
        'src/ClockFunctions.php:2 kaly/no-implicit-clock-read: `date()` formats the current time when no explicit timestamp is provided.',
        'src/ClockFunctions.php:3 kaly/no-implicit-clock-read: `gmdate()` formats the current time when no explicit timestamp is provided.',
        'src/ClockFunctions.php:4 kaly/no-implicit-clock-read: `strtotime()` resolves a relative datetime against the current time when no explicit base timestamp is provided.',
        'src/ClockFunctions.php:5 kaly/no-implicit-clock-read: `strtotime()` resolves a relative datetime against the current time when no explicit base timestamp is provided.',
        'src/ClockFunctions.php:6 kaly/no-implicit-clock-read: Relative date literal \'2 days ago\' reads an unstated clock.',
        'src/ClockFunctions.php:7 kaly/no-implicit-clock-read: Relative date literal \'next monday 09:00\' reads an unstated clock.',
        'src/ClockFunctions.php:8 kaly/no-implicit-clock-read: Relative date literal \'tomorrow noon\' reads an unstated clock.',
    ],
    lint($clock, 'kaly/no-implicit-clock-read', [
        'src/ClockFunctions.php' => <<<'PHP'
            <?php
            date('Y-m-d');
            gmdate('c');
            strtotime('+1 day');
            strtotime('2 days ago');
            new DateTimeImmutable('2 days ago');
            new DateTimeImmutable('next monday 09:00');
            new DateTimeImmutable('tomorrow noon');
            PHP,
    ]),
);

check('no-implicit-clock-read: explicit timestamps and uncertain parser input are not clock reads', [], lint(
    $clock,
    'kaly/no-implicit-clock-read',
    [
        'src/ExplicitClock.php' => <<<'PHP'
            <?php
            date('Y-m-d', $timestamp);
            gmdate('c', 1767225600);
            strtotime('+1 day', $timestamp);
            strtotime('2026-01-01');
            strtotime($value);
            microtime(true);
            PHP,
    ],
));

check(
    'no-implicit-clock-read: named timestamp arguments follow the native contracts',
    [
        'src/NamedClock.php:2 kaly/no-implicit-clock-read: `date()` formats the current time when no explicit timestamp is provided.',
        'src/NamedClock.php:4 kaly/no-implicit-clock-read: `strtotime()` resolves a relative datetime against the current time when no explicit base timestamp is provided.',
        'src/NamedClock.php:6 kaly/no-implicit-clock-read: `date()` formats the current time when no explicit timestamp is provided.',
        'src/NamedClock.php:7 kaly/no-implicit-clock-read: `strtotime()` resolves a relative datetime against the current time when no explicit base timestamp is provided.',
    ],
    lint($clock, 'kaly/no-implicit-clock-read', [
        'src/NamedClock.php' => <<<'PHP'
            <?php
            date(format: 'c');
            date(format: 'c', timestamp: $timestamp);
            strtotime(datetime: '+1 day');
            strtotime(datetime: '+1 day', baseTimestamp: $timestamp);
            date('c', timestamp: null);
            strtotime('+1 day', baseTimestamp: null);
            PHP,
    ]),
);

check(
    'no-implicit-clock-read: configured measurement functions are reported with arguments',
    [
        'src/Measure.php:2 kaly/no-implicit-clock-read: `microtime()` reads the wall clock.',
        'src/Measure.php:3 kaly/no-implicit-clock-read: `microtime()` reads the wall clock.',
    ],
    lint('new Kaly\\Mago\\Rule\\NoImplicitClockReadRule(forbiddenFunctions: [\'microtime\'])', 'kaly/no-implicit-clock-read', [
        'src/Measure.php' => "<?php\nmicrotime();\nmicrotime(true);\n",
    ]),
);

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

$sourceScan = 'new Kaly\\Mago\\Rule\\NoSourceScanTestRule()';

check(
    'no-source-scan-test: tokenizers and recursive iterators are reported',
    [
        'tests/Architecture/ScanTest.php:9 kaly/no-source-scan-test: An architecture test may not scan PHP source through token_get_all.',
        'tests/Architecture/ScanTest.php:10 kaly/no-source-scan-test: An architecture test may not scan PHP source through PhpToken::tokenize.',
        'tests/Architecture/ScanTest.php:11 kaly/no-source-scan-test: An architecture test may not scan PHP source through RecursiveDirectoryIterator.',
        'tests/Architecture/ScanTest.php:12 kaly/no-source-scan-test: An architecture test may not scan PHP source through RecursiveDirectoryIterator.',
        'tests/Architecture/ScanTest.php:12 kaly/no-source-scan-test: An architecture test may not scan PHP source through RecursiveIteratorIterator.',
    ],
    lint($sourceScan, 'kaly/no-source-scan-test', [
        'tests/Architecture/ScanTest.php' => <<<'PHP'
            <?php
            use RecursiveDirectoryIterator;
            use RecursiveIteratorIterator;

            final class ScanTest
            {
                public function scan(): void
                {
                    token_get_all('<?php');
                    PhpToken::tokenize('<?php');
                    new RecursiveDirectoryIterator('src');
                    new RecursiveIteratorIterator(new RecursiveDirectoryIterator('src'));
                }
            }
            PHP,
    ]),
);

check(
    'no-source-scan-test: only a .php path argument is a source scan',
    [
        'tests/Architecture/ReadTest.php:7 kaly/no-source-scan-test: An architecture test may not scan PHP source through glob.',
        'tests/Architecture/ReadTest.php:10 kaly/no-source-scan-test: An architecture test may not scan PHP source through file_get_contents.',
        'tests/Architecture/ReadTest.php:11 kaly/no-source-scan-test: An architecture test may not scan PHP source through file_get_contents.',
        'tests/Architecture/ReadTest.php:15 kaly/no-source-scan-test: An architecture test may not scan PHP source through file_get_contents.',
    ],
    lint($sourceScan, 'kaly/no-source-scan-test', [
        'tests/Architecture/ReadTest.php' => <<<'PHP'
            <?php

            final class ReadTest
            {
                public function scan(): void
                {
                    foreach (glob('tests/Db/Web/*Test.php') as $path) {
                        file_get_contents($path);
                    }
                    file_get_contents('src/Kernel.php');
                    file_get_contents(__DIR__ . '/../src/Kernel.php');
                    file('compose.yaml');
                    glob('templates/*.phtml');
                    scandir('src');
                    file_get_contents(context: $context, filename: 'src/Named.php');
                    file_get_contents(sprintf('%s/Kernel.php', dirname(__DIR__)));
                    file_get_contents(wrap('src/Kernel.php'));
                }
            }
            PHP,
    ]),
);

check(
    'no-source-scan-test: scope is anchored at the workspace root',
    [
        'tests/Architecture/Foo.php:2 kaly/no-source-scan-test: An architecture test may not scan PHP source through token_get_all.',
    ],
    lint($sourceScan, 'kaly/no-source-scan-test', [
        'tests/Architecture/Foo.php' => "<?php\ntoken_get_all('<?php');\n",
        'tests/ArchitectureSupport/Foo.php' => "<?php\ntoken_get_all('<?php');\n",
        'src/tests/Architecture/Foo.php' => "<?php\ntoken_get_all('<?php');\n",
        'tests/Tooling/Foo.php' => "<?php\ntoken_get_all('<?php');\n",
    ]),
);

check(
    'no-source-scan-test: test files and test directories are configured separately',
    [
        'modules/Architecture/Foo.php:2 kaly/no-source-scan-test: An architecture test may not scan PHP source through token_get_all.',
        'tests/ArchitectureTest.php:2 kaly/no-source-scan-test: An architecture test may not scan PHP source through token_get_all.',
    ],
    lint(
        "new Kaly\\Mago\\Rule\\NoSourceScanTestRule(testFiles: ['tests/ArchitectureTest.php'], testDirectories: ['modules/Architecture'])",
        'kaly/no-source-scan-test',
        [
            'tests/ArchitectureTest.php' => "<?php\ntoken_get_all('<?php');\n",
            'modules/Architecture/Foo.php' => "<?php\ntoken_get_all('<?php');\n",
            'tests/Architecture/Foo.php' => "<?php\ntoken_get_all('<?php');\n",
        ],
    ),
);

check(
    'no-source-scan-test: aliases and fully qualified names resolve',
    [
        'tests/Architecture/Aliased.php:9 kaly/no-source-scan-test: An architecture test may not scan PHP source through token_get_all.',
        'tests/Architecture/Aliased.php:10 kaly/no-source-scan-test: An architecture test may not scan PHP source through PhpToken::tokenize.',
        'tests/Architecture/Aliased.php:11 kaly/no-source-scan-test: An architecture test may not scan PHP source through RecursiveDirectoryIterator.',
        'tests/Architecture/Aliased.php:12 kaly/no-source-scan-test: An architecture test may not scan PHP source through RecursiveDirectoryIterator.',
    ],
    lint($sourceScan, 'kaly/no-source-scan-test', [
        'tests/Architecture/Aliased.php' => <<<'PHP'
            <?php

            namespace App;

            use RecursiveDirectoryIterator as RDI;
            use PhpToken as Token;
            use function token_get_all as tokens;

            tokens('<?php');
            Token::tokenize('<?php');
            new RDI('src');
            new \RecursiveDirectoryIterator('src');
            PHP,
    ]),
);

check('no-source-scan-test: local homonyms are not the native scan', [], lint($sourceScan, 'kaly/no-source-scan-test', [
    'tests/Architecture/Homonyms.php' => <<<'PHP'
        <?php

        namespace App;

        function token_get_all(string $code): array
        {
            return [];
        }

        final class PhpToken
        {
            public static function tokenize(string $code): void {}
        }

        final class RecursiveDirectoryIterator
        {
            public function __construct(string $path) {}
        }

        token_get_all('<?php');
        PhpToken::tokenize('<?php');
        new RecursiveDirectoryIterator('src');
        PHP,
]));

check('no-source-scan-test: a local expectation exempts a hybrid test', [], lint($sourceScan, 'kaly/no-source-scan-test', [
    'tests/Architecture/HybridTest.php' => <<<'PHP'
        <?php
        use RecursiveDirectoryIterator;

        final class HybridTest
        {
            /** @mago-expect lint:kaly/no-source-scan-test — the container half needs the controller attribute types. */
            public function scan(): void
            {
                new RecursiveDirectoryIterator('src');
            }
        }
        PHP,
]));

$listHelper = 'new Kaly\\Mago\\Rule\\PreferListHelperRule()';

check(
    'prefer-list-helper: the re-indexed filter is reported once',
    [
        'src/list.php:2 kaly/prefer-list-helper: Consider Kaly\\Util\\Lists::filter() for this re-indexed filter.',
        'src/list.php:3 kaly/prefer-list-helper: Consider Kaly\\Util\\Lists::filter() for this re-indexed filter.',
    ],
    lint($listHelper, 'kaly/prefer-list-helper', [
        'src/list.php' => <<<'PHP'
            <?php
            $names = array_values(array_filter($rows, static fn(array $row): bool => $row['enabled']));
            $fullyQualified = \array_values(\array_filter($rows, static fn(array $row): bool => $row['enabled']));
            PHP,
    ]),
);

check(
    'prefer-list-helper: the recommended helper is configurable',
    [
        'src/list.php:2 kaly/prefer-list-helper: Consider App\\Lists::filter() for this re-indexed filter.',
    ],
    lint("new Kaly\\Mago\\Rule\\PreferListHelperRule(helper: 'App\\Lists')", 'kaly/prefer-list-helper', [
        'src/list.php' => <<<'PHP'
            <?php
            $names = array_values(array_filter($rows, $predicate));
            PHP,
    ]),
);

check('prefer-list-helper: truthy, null, keyed, unpacked, unique and indirect calls are not this pattern', [], lint(
    $listHelper,
    'kaly/prefer-list-helper',
    [
        'src/ok.php' => <<<'PHP'
            <?php
            $truthy = array_values(array_filter($rows));
            $nullCallback = array_values(array_filter($rows, null));
            $keyed = array_values(array_filter($rows, static fn(string $row): bool => $row !== '', ARRAY_FILTER_USE_KEY));
            $unpacked = array_values(array_filter(...$arguments));
            $unpackedPredicate = array_values(array_filter($rows, ...$callbacks));
            $unique = array_values(array_unique($ids));
            $indirect = array_values($filtered);
            $plain = array_filter($rows, $predicate);
            PHP,
    ],
));

check('prefer-list-helper: local homonyms are not the native functions', [], lint($listHelper, 'kaly/prefer-list-helper', [
    'src/homonyms.php' => <<<'PHP'
        <?php

        namespace App;

        function array_values(array $values): array
        {
            return $values;
        }

        function array_filter(array $values, callable $predicate): array
        {
            return $values;
        }

        $names = array_values(array_filter($rows, $predicate));
        PHP,
]));

check(
    'prefer-list-helper: imported native functions resolve',
    [
        'src/aliases.php:5 kaly/prefer-list-helper: Consider Kaly\\Util\\Lists::filter() for this re-indexed filter.',
    ],
    lint($listHelper, 'kaly/prefer-list-helper', [
        'src/aliases.php' => <<<'PHP'
            <?php
            use function array_filter as filter;
            use function array_values as values;

            $names = values(filter($rows, $predicate));
            PHP,
    ]),
);

$pipeline = 'new Kaly\\Mago\\Rule\\NoNestedArrayPipelineRule()';

check(
    'no-nested-array-pipeline: three nested steps are reported once',
    [
        'src/pipeline.php:2 kaly/no-nested-array-pipeline: An array pipeline of 3 nested steps reads inside-out.',
    ],
    lint($pipeline, 'kaly/no-nested-array-pipeline', [
        'src/pipeline.php' => <<<'PHP'
            <?php
            $names = array_values(array_map(
                strtoupper(...),
                array_filter(
                    array_map(static fn(string $value): string => trim($value), $rows),
                    is_string(...),
                ),
            ));
            PHP,
    ]),
);

check('no-nested-array-pipeline: two steps and transparent wrappers read at a glance', [], lint(
    $pipeline,
    'kaly/no-nested-array-pipeline',
    [
        'src/ok.php' => <<<'PHP'
            <?php
            $values = array_values(array_map(
                static fn(object $kind): string => $kind->value,
                array_filter($cases, static fn(object $kind): bool => $kind->enabled),
            ));
            $kept = array_values(array_unique(array_filter($rows)));
            $parallel = array_map(
                static fn(array $row): array => $row,
                array_map(trim(...), $left),
                array_map(trim(...), $right),
            );
            $callback = array_map(
                static fn(array $row): array => array_filter(array_map(trim(...), $row)),
                $rows,
            );
            PHP,
    ],
));

check('no-nested-array-pipeline: parallel branches do not accumulate', [], lint($pipeline, 'kaly/no-nested-array-pipeline', [
    'src/parallel.php' => <<<'PHP'
        <?php
        $parallel = array_map(
            static fn(array $row): array => $row,
            array_map(trim(...), $left),
            array_map(trim(...), $right),
        );
        PHP,
]));

check(
    'no-nested-array-pipeline: a deep pipeline inside a callback is its own chain',
    [
        'src/callback.php:3 kaly/no-nested-array-pipeline: An array pipeline of 3 nested steps reads inside-out.',
    ],
    lint($pipeline, 'kaly/no-nested-array-pipeline', [
        'src/callback.php' => <<<'PHP'
            <?php
            $deep = array_map(
                static fn(array $row): array => array_map(trim(...), array_map(trim(...), array_map(trim(...), $row))),
                $rows,
            );
            PHP,
    ]),
);

check(
    'no-nested-array-pipeline: configured list helpers are steps and unique is transparent',
    [
        'src/helpers.php:5 kaly/no-nested-array-pipeline: An array pipeline of 3 nested steps reads inside-out.',
        'src/helpers.php:6 kaly/no-nested-array-pipeline: An array pipeline of 3 nested steps reads inside-out.',
        'src/helpers.php:7 kaly/no-nested-array-pipeline: An array pipeline of 3 nested steps reads inside-out.',
        'src/helpers.php:9 kaly/no-nested-array-pipeline: An array pipeline of 3 nested steps reads inside-out.',
    ],
    lint($pipeline, 'kaly/no-nested-array-pipeline', [
        'src/helpers.php' => <<<'PHP'
            <?php
            use Kaly\Util\Lists;
            use Kaly\Util\Lists as L;

            $x = array_map(strtoupper(...), Lists::filter(array_map(trim(...), $rows), is_string(...)));
            $y = array_map(strtoupper(...), L::filter(array_map(trim(...), $rows), is_string(...)));
            $z = array_map(strtoupper(...), \Kaly\Util\Lists::filter(array_map(trim(...), $rows), is_string(...)));
            $w = array_map(strtoupper(...), App\Lists::filter(array_map(trim(...), $rows), is_string(...)));
            $unique = array_map(strtoupper(...), Lists::unique(array_map(trim(...), array_filter($rows, is_string(...)))));
            PHP,
    ]),
);

check(
    'no-nested-array-pipeline: the list helpers are configurable',
    [
        'src/custom.php:4 kaly/no-nested-array-pipeline: An array pipeline of 3 nested steps reads inside-out.',
    ],
    lint("new Kaly\\Mago\\Rule\\NoNestedArrayPipelineRule(listHelpers: ['App\\Lists'])", 'kaly/no-nested-array-pipeline', [
        'src/custom.php' => <<<'PHP'
            <?php
            use App\Lists;

            $x = array_map(strtoupper(...), Lists::filter(array_map(trim(...), $rows), is_string(...)));
            PHP,
    ]),
);

check(
    'no-nested-array-pipeline: four steps are reported as four, once',
    [
        'src/four.php:2 kaly/no-nested-array-pipeline: An array pipeline of 4 nested steps reads inside-out.',
    ],
    lint($pipeline, 'kaly/no-nested-array-pipeline', [
        'src/four.php' => <<<'PHP'
            <?php
            $x = array_map(trim(...), array_map(trim(...), array_map(trim(...), array_map(trim(...), $rows))));
            PHP,
    ]),
);

check(
    'no-source-scan-test: an unqualified native call in a namespace falls back to global',
    [
        'tests/Architecture/Namespaced.php:5 kaly/no-source-scan-test: An architecture test may not scan PHP source through token_get_all.',
    ],
    lint($sourceScan, 'kaly/no-source-scan-test', [
        'tests/Architecture/Namespaced.php' => <<<'PHP'
            <?php

            namespace App;

            token_get_all('<?php');
            PHP,
    ]),
);

check(
    'prefer-list-helper: an unqualified native call in a namespace falls back to global',
    [
        'src/Namespaced.php:5 kaly/prefer-list-helper: Consider Kaly\\Util\\Lists::filter() for this re-indexed filter.',
    ],
    lint($listHelper, 'kaly/prefer-list-helper', [
        'src/Namespaced.php' => <<<'PHP'
            <?php

            namespace App;

            $names = array_values(array_filter($rows, $predicate));
            PHP,
    ]),
);

check(
    'no-nested-array-pipeline: an unqualified native call in a namespace falls back to global',
    [
        'src/NamespacedPipeline.php:5 kaly/no-nested-array-pipeline: An array pipeline of 3 nested steps reads inside-out.',
    ],
    lint($pipeline, 'kaly/no-nested-array-pipeline', [
        'src/NamespacedPipeline.php' => <<<'PHP'
            <?php

            namespace App;

            $names = array_map(trim(...), array_map(trim(...), array_map(trim(...), $rows)));
            PHP,
    ]),
);

check(
    'prefer-list-helper: named, reordered and mixed arguments are recognized',
    [
        'src/named.php:2 kaly/prefer-list-helper: Consider Kaly\\Util\\Lists::filter() for this re-indexed filter.',
        'src/named.php:3 kaly/prefer-list-helper: Consider Kaly\\Util\\Lists::filter() for this re-indexed filter.',
        'src/named.php:4 kaly/prefer-list-helper: Consider Kaly\\Util\\Lists::filter() for this re-indexed filter.',
        'src/named.php:5 kaly/prefer-list-helper: Consider Kaly\\Util\\Lists::filter() for this re-indexed filter.',
    ],
    lint($listHelper, 'kaly/prefer-list-helper', [
        'src/named.php' => <<<'PHP'
            <?php
            $a = array_values(array_filter(array: $rows, callback: $predicate));
            $b = array_values(array_filter(callback: $predicate, array: $rows));
            $c = array_values(array_filter($rows, callback: $predicate));
            $d = array_values(array_filter(array: $rows, callback: $predicate, mode: 0));
            PHP,
    ]),
);

check('prefer-list-helper: a mode without a callback and unknown forms are not this pattern', [], lint(
    $listHelper,
    'kaly/prefer-list-helper',
    [
        'src/modes.php' => <<<'PHP'
            <?php
            $a = array_values(array_filter($rows, mode: ARRAY_FILTER_USE_KEY));
            $b = array_values(array_filter(array: $rows, mode: ARRAY_FILTER_USE_BOTH));
            $c = array_values(array_filter($rows, null, 0));
            $d = array_values(array_filter($rows, $predicate, ARRAY_FILTER_USE_KEY));
            $e = array_values(array_filter($rows, $predicate, mode: $mode));
            $f = array_values(array_filter($rows, cb: $predicate));
            PHP,
    ],
));

check(
    'prefer-list-helper: a homonym in another namespace does not suppress the native call',
    [
        'src/two-namespaces.php:10 kaly/prefer-list-helper: Consider Kaly\\Util\\Lists::filter() for this re-indexed filter.',
    ],
    lint($listHelper, 'kaly/prefer-list-helper', [
        'src/two-namespaces.php' => <<<'PHP'
            <?php

            namespace App\One;

            function array_values(array $values): array { return $values; }
            function array_filter(array $values, callable $predicate): array { return $values; }

            namespace App\Two;

            $names = array_values(array_filter($rows, $predicate));
            PHP,
    ]),
);

check(
    'prefer-list-helper: a declaration in another file is outside the per-file resolver',
    [
        'src/call.php:4 kaly/prefer-list-helper: Consider Kaly\\Util\\Lists::filter() for this re-indexed filter.',
    ],
    lint($listHelper, 'kaly/prefer-list-helper', [
        'src/library.php' => "<?php\nnamespace App;\nfunction array_filter(array \$values, callable \$predicate): array { return \$values; }\nfunction array_values(array \$values): array { return \$values; }\n",
        'src/call.php' => "<?php\nnamespace App;\n\n\$names = array_values(array_filter(\$rows, \$predicate));\n",
    ]),
);

check(
    'no-source-scan-test: tokenize is case-insensitive',
    [
        'tests/Architecture/CaseTest.php:4 kaly/no-source-scan-test: An architecture test may not scan PHP source through PhpToken::tokenize.',
        'tests/Architecture/CaseTest.php:5 kaly/no-source-scan-test: An architecture test may not scan PHP source through PhpToken::tokenize.',
    ],
    lint($sourceScan, 'kaly/no-source-scan-test', [
        'tests/Architecture/CaseTest.php' => <<<'PHP'
            <?php
            use PhpToken as Token;

            PhpToken::TOKENIZE('<?php');
            Token::Tokenize('<?php');
            PHP,
    ]),
);

check(
    'no-source-scan-test: a homonym in another namespace does not suppress the native scan',
    [
        'tests/Architecture/TwoNamespaces.php:9 kaly/no-source-scan-test: An architecture test may not scan PHP source through token_get_all.',
    ],
    lint($sourceScan, 'kaly/no-source-scan-test', [
        'tests/Architecture/TwoNamespaces.php' => <<<'PHP'
            <?php

            namespace App\One;

            function token_get_all(string $code): array { return []; }

            namespace App\Two;

            token_get_all('<?php');
            PHP,
    ]),
);

check(
    'no-source-scan-test: a declaration in another file is outside the per-file resolver',
    [
        'tests/Architecture/CallTest.php:4 kaly/no-source-scan-test: An architecture test may not scan PHP source through token_get_all.',
    ],
    lint($sourceScan, 'kaly/no-source-scan-test', [
        'tests/Architecture/Library.php' => "<?php\nnamespace App;\nfunction token_get_all(string \$code): array { return []; }\n",
        'tests/Architecture/CallTest.php' => "<?php\nnamespace App;\n\ntoken_get_all('<?php');\n",
    ]),
);

check(
    'no-implicit-clock-read: an unqualified time() in a namespace falls back to global',
    [
        'src/NamespacedTime.php:5 kaly/no-implicit-clock-read: `time()` reads the wall clock.',
    ],
    lint($clock, 'kaly/no-implicit-clock-read', [
        'src/NamespacedTime.php' => <<<'PHP'
            <?php

            namespace App;

            time();
            PHP,
    ]),
);

check(
    'no-implicit-clock-read: a time() homonym in another namespace does not suppress the global call',
    [
        'src/TwoNamespaces.php:9 kaly/no-implicit-clock-read: `time()` reads the wall clock.',
    ],
    lint($clock, 'kaly/no-implicit-clock-read', [
        'src/TwoNamespaces.php' => <<<'PHP'
            <?php

            namespace App\One;

            function time(): int { return 1; }

            namespace App\Two;

            time();
            PHP,
    ]),
);

check(
    'no-implicit-clock-read: a declaration in another file is outside the per-file resolver',
    [
        'src/CallTime.php:4 kaly/no-implicit-clock-read: `time()` reads the wall clock.',
    ],
    lint($clock, 'kaly/no-implicit-clock-read', [
        'src/Library.php' => "<?php\nnamespace App;\nfunction time(): int { return 1; }\n",
        'src/CallTime.php' => "<?php\nnamespace App;\n\ntime();\n",
    ]),
);

check(
    'no-nested-array-pipeline: a homonym in another namespace does not break the chain',
    [
        'src/TwoNamespaces.php:9 kaly/no-nested-array-pipeline: An array pipeline of 3 nested steps reads inside-out.',
    ],
    lint($pipeline, 'kaly/no-nested-array-pipeline', [
        'src/TwoNamespaces.php' => <<<'PHP'
            <?php

            namespace App\One;

            function array_map(callable $callback, array $array): array { return $array; }

            namespace App\Two;

            $names = array_map(trim(...), array_map(trim(...), array_map(trim(...), $rows)));
            PHP,
    ]),
);

check('no-nested-array-pipeline: callback arguments do not extend the data chain', [], lint($pipeline, 'kaly/no-nested-array-pipeline', [
    'src/callback-args.php' => <<<'PHP'
        <?php
        $x = array_map(
            callback: array_map(trim(...), array_map(trim(...), $callbacks)),
            arrays: array_map(trim(...), $rows),
        );
        PHP,
]));

$tpl = 'new Kaly\\Mago\\Rule\\TplEscapedOutputRule()';
$tplCode = 'kaly/tpl-escaped-output';
$tplMsg = 'Unescaped template output.';
$tplExtensions = ['php', 'phtml'];

check(
    'tpl-escaped-output: minimal blog case reports raw post title and accepts each() layout',
    ["modules/App/templates/post.phtml:7 {$tplCode}: {$tplMsg}"],
    lint(
        $tpl,
        $tplCode,
        [
            'modules/App/templates/post.phtml' => <<<'PHTML'
                <?php
                /**
                 * @var \Kaly\Tpl\HtmlView $v
                 * @var array $item
                 */
                ?>
                <?= $item['title'] ?>
                PHTML,
            'modules/App/templates/layout.phtml' => <<<'PHTML'
                <?php
                /**
                 * @var \Kaly\Tpl\HtmlView $v
                 * @var array $posts
                 */
                ?>
                <h2>Posts</h2>
                <?= $v->each($posts, "post") ?>
                PHTML,
        ],
        extensions: $tplExtensions,
    ),
);

check(
    'tpl-escaped-output: echo, print, property access and function calls are reported; escapers pass',
    [
        "templates/a.phtml:2 {$tplCode}: {$tplMsg}",
        "templates/a.phtml:3 {$tplCode}: {$tplMsg}",
        "templates/a.phtml:4 {$tplCode}: {$tplMsg}",
        "templates/a.phtml:5 {$tplCode}: {$tplMsg}",
    ],
    lint(
        $tpl,
        $tplCode,
        [
            'templates/a.phtml' => <<<'PHTML'
                <?php /** @var \Kaly\Tpl\HtmlView $v */ ?>
                <?= $post->title ?>
                <?php echo strtoupper($post->title); ?>
                <?php print $post->title; ?>
                <?= $other->e($post->title) ?>
                <?= $v->e($post->title) ?>
                <?= $v->attr($post->title) ?>
                <?= $v->url($post->slug) ?>
                <?= $v->classes('btn', $state) ?>
                PHTML,
        ],
        extensions: $tplExtensions,
    ),
);

check(
    'tpl-escaped-output: literals, numeric casts, comparisons and safe branches pass',
    [],
    lint(
        $tpl,
        $tplCode,
        [
            'templates/ok.phtml' => <<<'PHTML'
                <?php /** @var \Kaly\Tpl\HtmlView $v */ ?>
                <?= 'literal' ?>
                <?= 42 ?>
                <?= true ?>
                <?= null ?>
                <?= (int) $count ?>
                <?= $count + 1 ?>
                <?= $a ? $v->e($b) : 'none' ?>
                <?= $flag ?: 'none' ?>
                <?= $v->e($x) ?? '' ?>
                <?= 'a' . $v->e($x) ?>
                <?= (string) $v->e($x) ?>
                <?= htmlspecialchars($x) ?>
                <?= "Hi {$v->e($name)}!" ?>
                <?php $m = match (true) { $flag => $v->e($x), default => 'n/a' }; ?>
                <?= $m ?>
                PHTML,
        ],
        extensions: $tplExtensions,
    ),
);

check(
    'tpl-escaped-output: unsafe branches, casts, coalesce, concat and interpolation are reported',
    [
        "templates/bad.phtml:2 {$tplCode}: {$tplMsg}",
        "templates/bad.phtml:3 {$tplCode}: {$tplMsg}",
        "templates/bad.phtml:4 {$tplCode}: {$tplMsg}",
        "templates/bad.phtml:5 {$tplCode}: {$tplMsg}",
        "templates/bad.phtml:6 {$tplCode}: {$tplMsg}",
        "templates/bad.phtml:7 {$tplCode}: {$tplMsg}",
    ],
    lint(
        $tpl,
        $tplCode,
        [
            'templates/bad.phtml' => <<<'PHTML'
                <?php /** @var \Kaly\Tpl\HtmlView $v */ ?>
                <?= $a ? $b : 'none' ?>
                <?= $x ?? '' ?>
                <?= 'a' . $x ?>
                <?= (string) $x ?>
                <?= "Hi {$x}!" ?>
                <?= "Hi $x!" ?>
                PHTML,
        ],
        extensions: $tplExtensions,
    ),
);

check(
    'tpl-escaped-output: trusted Html via docblock, instantiation and trusted() passes; string and title() do not',
    [
        "templates/t.phtml:13 {$tplCode}: {$tplMsg}",
        "templates/t.phtml:14 {$tplCode}: {$tplMsg}",
    ],
    lint(
        $tpl,
        $tplCode,
        [
            'templates/t.phtml' => <<<'PHTML'
                <?php
                /**
                 * @var \Kaly\Tpl\HtmlView $v
                 * @var \Kaly\Tpl\Html $content
                 * @var string $label
                 * @var int $count
                 */
                ?>
                <?= $content ?>
                <?= $count ?>
                <?= new \Kaly\Tpl\Html('<b>x</b>') ?>
                <?= \Kaly\Tpl\Html::trusted($content) ?>
                <?= $label ?>
                <?= $v->title() ?>
                PHTML,
        ],
        extensions: $tplExtensions,
    ),
);

check(
    'tpl-escaped-output: local assignments are followed in source order',
    [
        "templates/l.phtml:5 {$tplCode}: {$tplMsg}",
        "templates/l.phtml:7 {$tplCode}: {$tplMsg}",
    ],
    lint(
        $tpl,
        $tplCode,
        [
            'templates/l.phtml' => <<<'PHTML'
                <?php /** @var \Kaly\Tpl\HtmlView $v */ ?>
                <?php $safe = $v->e($x); ?>
                <?= $safe ?>
                <?php $raw = $x; ?>
                <?= $raw ?>
                <?php $flip = $v->e($x); $flip = $x; ?>
                <?= $flip ?>
                <?php $joined = $v->e($x); $joined .= '!'; ?>
                <?= $joined ?>
                PHTML,
        ],
        extensions: $tplExtensions,
    ),
);

check(
    'tpl-escaped-output: view documented under another name passes; foreach targets do not',
    [
        "templates/f.phtml:6 {$tplCode}: {$tplMsg}",
    ],
    lint(
        $tpl,
        $tplCode,
        [
            'templates/f.phtml' => <<<'PHTML'
                <?php
                /** @var \Kaly\Tpl\HtmlView $view */
                ?>
                <?= $view->e($x) ?>
                <?php foreach ($rows as $row): ?>
                <?= $row['title'] ?>
                <?php endforeach; ?>
                PHTML,
        ],
        extensions: $tplExtensions,
    ),
);

check(
    'tpl-escaped-output: non-template extensions are left alone by default',
    [],
    lint(
        $tpl,
        $tplCode,
        [
            'src/page.php' => "<?php\n/** @var string \$x */\n?>\n<?= \$x ?>\n",
        ],
        extensions: $tplExtensions,
    ),
);

check(
    'tpl-escaped-output: configured extensions include .php templates',
    ["src/page.php:4 {$tplCode}: {$tplMsg}"],
    lint(
        'new Kaly\\Mago\\Rule\\TplEscapedOutputRule(extensions: [\'php\', \'phtml\'])',
        $tplCode,
        [
            'src/page.php' => "<?php\n/** @var string \$x */\n?>\n<?= \$x ?>\n",
        ],
        extensions: $tplExtensions,
    ),
);

$disallowedCode = 'kaly/disallowed-property-name';
$disallowedProperties = "new Kaly\\Mago\\Rule\\DisallowedPropertyNamesRule(
    sourceRoots: ['src/Domain'],
    properties: [
        'updatedAt' => 'Use an explicit domain timestamp or revision.',
        'revision' => 'Use a domain revision name.',
    ],
)";

check(
    'disallowed-property-name: ordinary, static, readonly, trait, hooked, asymmetric and promoted declarations are reported',
    [
        'src/Domain/Declarations.php:8 kaly/disallowed-property-name: Property App\\Domain\\Timestamped::$updatedAt is disallowed by project policy. Use an explicit domain timestamp or revision.',
        'src/Domain/Declarations.php:9 kaly/disallowed-property-name: Property App\\Domain\\Timestamped::$revision is disallowed by project policy. Use a domain revision name.',
        'src/Domain/Declarations.php:14 kaly/disallowed-property-name: Property App\\Domain\\HookedTimestamp::$updatedAt is disallowed by project policy. Use an explicit domain timestamp or revision.',
        'src/Domain/Declarations.php:26 kaly/disallowed-property-name: Property App\\Domain\\Record::$updatedAt is disallowed by project policy. Use an explicit domain timestamp or revision.',
        'src/Domain/Declarations.php:27 kaly/disallowed-property-name: Property App\\Domain\\Record::$revision is disallowed by project policy. Use a domain revision name.',
        'src/Domain/Declarations.php:35 kaly/disallowed-property-name: Property App\\Domain\\PromotedRecord::$updatedAt is disallowed by project policy. Use an explicit domain timestamp or revision.',
        'src/Domain/Declarations.php:36 kaly/disallowed-property-name: Property App\\Domain\\PromotedRecord::$revision is disallowed by project policy. Use a domain revision name.',
        'src/Domain/Declarations.php:43 kaly/disallowed-property-name: Property App\\Domain\\AsymmetricRecord::$updatedAt is disallowed by project policy. Use an explicit domain timestamp or revision.',
    ],
    lint($disallowedProperties, $disallowedCode, [
        'src/Domain/Declarations.php' => <<<'PHP'
            <?php
            declare(strict_types=1);

            namespace App\Domain;

            trait Timestamped
            {
                private static ?\DateTimeImmutable $updatedAt = null;
                private readonly int $revision;
            }

            trait HookedTimestamp
            {
                public string $updatedAt {
                    get => 'hooked';
                }
            }

            final class Schedule
            {
                use Timestamped;
            }

            final class Record
            {
                public int $updatedAt,
                    $revision = 0;

                private(set) ?\DateTimeImmutable $asymmetricUpdatedAt;
            }

            final class PromotedRecord
            {
                public function __construct(
                    public readonly \DateTimeImmutable $updatedAt,
                    private int $revision,
                    string $notAProperty,
                ) {}
            }

            final class AsymmetricRecord
            {
                private(set) ?\DateTimeImmutable $updatedAt;
            }
            PHP,
    ]),
);

check(
    'disallowed-property-name: interface properties and implicit promoted properties are reported',
    [
        'src/Domain/ModernDeclarations.php:8 kaly/disallowed-property-name: Property App\\Domain\\PublicationContract::$updatedAt is disallowed by project policy. Use an explicit domain timestamp or revision.',
        'src/Domain/ModernDeclarations.php:14 kaly/disallowed-property-name: Property App\\Domain\\ImplicitlyPromoted::$updatedAt is disallowed by project policy. Use an explicit domain timestamp or revision.',
        'src/Domain/ModernDeclarations.php:15 kaly/disallowed-property-name: Property App\\Domain\\ImplicitlyPromoted::$revision is disallowed by project policy. Use a domain revision name.',
    ],
    lint($disallowedProperties, $disallowedCode, [
        'src/Domain/ModernDeclarations.php' => <<<'PHP'
            <?php
            declare(strict_types=1);

            namespace App\Domain;

            interface PublicationContract
            {
                public \DateTimeImmutable $updatedAt { get; }
            }

            final class ImplicitlyPromoted
            {
                public function __construct(
                    readonly \DateTimeImmutable $updatedAt,
                    string $revision { get => 'hooked'; },
                ) {}
            }
            PHP,
    ]),
);

check(
    'disallowed-property-name: promoted parameter variables win over nested closure parameters',
    [
        'src/Domain/ClosureAttributes.php:12 kaly/disallowed-property-name: Property App\\Domain\\ClosureAttributedPromotion::$updatedAt is disallowed by project policy. Use an explicit domain timestamp or revision.',
    ],
    lint(
        $disallowedProperties,
        $disallowedCode,
        [
            'src/Domain/ClosureAttributes.php' => <<<'PHP'
                <?php
                declare(strict_types=1);

                namespace App\Domain;

                final class ClosureAttributedPromotion
                {
                    public function __construct(
                        #[ParameterAttribute(static function (string $updatedAt): string { return $updatedAt; })]
                        public string $meaningfulName,
                        #[ParameterAttribute(static function (string $safe): string { return $safe; })]
                        public string $updatedAt,
                    ) {}
                }
                PHP,
        ],
        phpVersion: '8.5.0',
    ),
);

check('disallowed-property-name: exact names, meaningful names, non-promoted parameters, variables and array keys pass', [], lint(
    $disallowedProperties,
    $disallowedCode,
    [
        'src/Domain/Accepted.php' => <<<'PHP'
            <?php
            declare(strict_types=1);

            namespace App\Domain;

            final class Publication
            {
                private \DateTimeImmutable $updatedat;
                private \DateTimeImmutable $publishedAt;

                public function rename(array $updatedAt): array
                {
                    $updatedAt = array_merge($updatedAt, ['updatedAt' => 'payload']);

                    return $updatedAt;
                }
            }
            PHP,
    ],
));

check(
    'disallowed-property-name: exceptions use the declaring class-like identity',
    [
        'src/Documents.php:14 kaly/disallowed-property-name: Property Other\\Domain\\Document::$updatedAt is disallowed by project policy. Use an explicit domain timestamp or revision.',
        'src/Traits.php:8 kaly/disallowed-property-name: Property App\\Domain\\Timestamped::$updatedAt is disallowed by project policy. Use an explicit domain timestamp or revision.',
    ],
    lint("new Kaly\\Mago\\Rule\\DisallowedPropertyNamesRule(
            sourceRoots: ['src'],
            properties: ['updatedAt' => 'Use an explicit domain timestamp or revision.'],
            allowedProperties: [
                '\\app\\domain\\Document::\$updatedAt',
                'App\\Domain\\Consumer::\$updatedAt',
            ],
        )", $disallowedCode, [
        'src/Documents.php' => <<<'PHP'
            <?php
            declare(strict_types=1);

            namespace App\Domain {
                final class Document
                {
                    private \DateTimeImmutable $updatedAt;
                }
            }

            namespace Other\Domain {
                final class Document
                {
                    private \DateTimeImmutable $updatedAt;
                }
            }
            PHP,
        'src/Traits.php' => <<<'PHP'
            <?php
            declare(strict_types=1);

            namespace App\Domain;

            trait Timestamped
            {
                private \DateTimeImmutable $updatedAt;
            }

            final class Consumer
            {
                use Timestamped;
            }
            PHP,
    ]),
);

check('disallowed-property-name: a trait exception suppresses the original declaration', [], lint("new Kaly\\Mago\\Rule\\DisallowedPropertyNamesRule(
            sourceRoots: ['src'],
            properties: ['updatedAt' => 'Use an explicit domain timestamp or revision.'],
            allowedProperties: ['App\\Domain\\Timestamped::\$updatedAt'],
        )", $disallowedCode, [
    'src/Traits.php' => <<<'PHP'
        <?php
        declare(strict_types=1);

        namespace App\Domain;

        trait Timestamped
        {
            private \DateTimeImmutable $updatedAt;
        }

        final class Consumer
        {
            use Timestamped;
        }
        PHP,
]));

check(
    'disallowed-property-name: source roots are anchored and inherited declarations are not duplicated',
    [
        'src/Domain/ParentRecord.php:8 kaly/disallowed-property-name: Property App\\Domain\\ParentRecord::$updatedAt is disallowed by project policy. Use an explicit domain timestamp or revision.',
    ],
    lint($disallowedProperties, $disallowedCode, [
        'src/Domain/ParentRecord.php' => <<<'PHP'
            <?php
            declare(strict_types=1);

            namespace App\Domain;

            class ParentRecord
            {
                private \DateTimeImmutable $updatedAt;
            }

            final class ChildRecord extends ParentRecord
            {
            }
            PHP,
        'src/Other/Outside.php' => <<<'PHP'
            <?php
            declare(strict_types=1);

            namespace App\Other;

            final class Outside
            {
                private \DateTimeImmutable $updatedAt;
            }
            PHP,
        'tests/Domain/TestDouble.php' => <<<'PHP'
            <?php
            declare(strict_types=1);

            namespace App\Test;

            final class TestDouble
            {
                private \DateTimeImmutable $updatedAt;
            }
            PHP,
    ]),
);

check('disallowed-property-name: native suppression keeps its normal behavior', [], lint($disallowedProperties, $disallowedCode, [
    'src/Domain/Suppressed.php' => <<<'PHP'
        <?php
        declare(strict_types=1);

        namespace App\Domain;

        final class Suppressed
        {
            /** @mago-expect lint:kaly/disallowed-property-name — legacy serialization contract. */
            private \DateTimeImmutable $updatedAt;
        }
        PHP,
]));

check(
    'disallowed-property-name: registration alone activates the configured policy',
    [
        'src/Domain/Activation.php:8 kaly/disallowed-property-name: Property App\\Domain\\Activation::$updatedAt is disallowed by project policy. Use an explicit domain timestamp or revision.',
    ],
    lint(
        $disallowedProperties,
        $disallowedCode,
        [
            'src/Domain/Activation.php' => <<<'PHP'
                <?php
                declare(strict_types=1);

                namespace App\Domain;

                final class Activation
                {
                    private \DateTimeImmutable $updatedAt;
                }
                PHP,
        ],
        useOnly: false,
    ),
);

check(
    'disallowed-property-name: explicit linter deactivation disables the registered policy',
    [],
    lint(
        $disallowedProperties,
        $disallowedCode,
        [
            'src/Domain/Activation.php' => <<<'PHP'
                <?php
                declare(strict_types=1);

                namespace App\Domain;

                final class Activation
                {
                    private \DateTimeImmutable $updatedAt;
                }
                PHP,
        ],
        useOnly: false,
        extraConfig: "[linter.rules]\n\"kaly/disallowed-property-name\" = { enabled = false, level = \"warning\" }\n",
    ),
);

check('disallowed-property-name: empty configuration reports nothing', [], lint(
    'new Kaly\\Mago\\Rule\\DisallowedPropertyNamesRule()',
    $disallowedCode,
    [
        'src/EmptyConfiguration.php' => <<<'PHP'
            <?php
            declare(strict_types=1);

            final class EmptyConfiguration
            {
                private \DateTimeImmutable $updatedAt;
            }
            PHP,
    ],
));

$complexCondition = 'new Kaly\\Mago\\Rule\\ComplexConditionRule()';
$complexConditionCode = 'kaly/complex-condition';

check(
    'complex-condition: mixed logical groups are reported once at the decision',
    [
        'src/Eligibility.php:3 kaly/complex-condition: This decision combines 4 logical operators and mixes conjunction with disjunction.',
        'src/LowPrecedence.php:2 kaly/complex-condition: This decision combines 4 logical operators and mixes conjunction with disjunction.',
        'src/Xor.php:2 kaly/complex-condition: This decision combines 4 logical operators and mixes conjunction with disjunction.',
    ],
    lint($complexCondition, $complexConditionCode, [
        'src/Eligibility.php' => <<<'PHP'
            <?php
            if (
                $user->isActive()
                && ($user->isAdmin() || $organization->hasMember($user))
                && (!$resource->isLocked() || $user->canOverride())
            ) {
                grant($user);
            }
            PHP,
        'src/LowPrecedence.php' => <<<'PHP'
            <?php
            if ($a and $b and ($c or $d) and $e) {
            }
            PHP,
        'src/Xor.php' => <<<'PHP'
            <?php
            if ($a && $b xor $c && $d xor $e) {
            }
            PHP,
    ]),
);

check(
    'complex-condition: negated logical groups are part of the concrete reason',
    [
        'src/Negated.php:2 kaly/complex-condition: This decision combines 5 logical operators and mixes conjunction with disjunction, including a negated logical group.',
    ],
    lint($complexCondition, $complexConditionCode, [
        'src/Negated.php' => <<<'PHP'
            <?php
            if ($a && !($b || $c) && ($d || $e) && $f) {
            }
            PHP,
    ]),
);

check(
    'complex-condition: elseif decisions are reported once',
    [
        'src/ElseIf.php:3 kaly/complex-condition: This decision combines 4 logical operators and mixes conjunction with disjunction.',
    ],
    lint($complexCondition, $complexConditionCode, [
        'src/ElseIf.php' => <<<'PHP'
            <?php
            if ($simple) {
            } elseif ($a && $b && ($c || $d) && $e) {
            }
            PHP,
    ]),
);

check(
    'complex-condition: a homogeneous operator threshold remains an explicit experiment',
    [
        'src/Sequence.php:2 kaly/complex-condition: This decision combines 5 logical operators.',
    ],
    lint('new Kaly\\Mago\\Rule\\ComplexConditionRule(operatorThreshold: 5)', $complexConditionCode, [
        'src/Sequence.php' => <<<'PHP'
            <?php
            if ($a && $b && $c && $d && $e && $f) {
                proceed();
            }
            PHP,
    ]),
);

check('complex-condition: simple conditions, range checks and unsupported for loops pass', [], lint(
    $complexCondition,
    $complexConditionCode,
    [
        'src/Simple.php' => <<<'PHP'
            <?php
            if ($age >= 18 && $age <= 120) {
                accept();
            }
            if (!$user) {
                return;
            }
            if (!$user->isActive()) {
                return;
            }
            if ($a && ($b || $c)) {
                combine();
            }
            if ($a && $b && $c && $d && $e && $f) {
                proceed();
            }
            for (; $a && $b && ($c || $d) && $e;) {
                work();
            }
            PHP,
    ],
));

check(
    'complex-condition: loops and ternary conditions are decisions',
    [
        'src/Decisions.php:2 kaly/complex-condition: This decision combines 4 logical operators and mixes conjunction with disjunction.',
        'src/Decisions.php:7 kaly/complex-condition: This decision combines 4 logical operators and mixes conjunction with disjunction.',
        'src/Decisions.php:8 kaly/complex-condition: This decision combines 4 logical operators and mixes conjunction with disjunction.',
    ],
    lint($complexCondition, $complexConditionCode, [
        'src/Decisions.php' => <<<'PHP'
            <?php
            while ($a && $b && ($c || $d) && $e) {
                work();
            }
            do {
                work();
            } while ($a && $b && ($c || $d) && $e);
            $result = $a && $b && ($c || $d) && $e ? 'yes' : 'no';
            PHP,
    ]),
);

check(
    'complex-condition: nested ternary selectors and outcomes are measured without duplication',
    [
        'src/NestedTernary.php:2 kaly/complex-condition: This decision combines 4 logical operators and mixes conjunction with disjunction.',
        'src/TernaryOutcome.php:2 kaly/complex-condition: This decision combines 4 logical operators and mixes conjunction with disjunction.',
    ],
    lint($complexCondition, $complexConditionCode, [
        'src/NestedTernary.php' => <<<'PHP'
            <?php
            if (($a && $b && ($c || $d) && $e) ? $selected : $fallback) {
                work();
            }
            PHP,
        'src/TernaryOutcome.php' => <<<'PHP'
            <?php
            if ($flag ? ($a && $b && ($c || $d) && $e) : $fallback) {
                work();
            }
            PHP,
    ]),
);

check('complex-condition: closure expressions are independent scopes', [], lint($complexCondition, $complexConditionCode, [
    'src/Scope.php' => <<<'PHP'
        <?php
        if ($a && $b && array_filter($items, fn($item) => $item->enabled && ($item->admin || $item->owner))) {
            useItems($items);
        }
        PHP,
]));

check(
    'complex-condition: registration alone does not activate the advisory rule',
    [],
    lint(
        $complexCondition,
        $complexConditionCode,
        [
            'src/Inactive.php' => <<<'PHP'
                <?php
                if ($a && $b && ($c || $d) && $e) {
                    work();
                }
                PHP,
        ],
        useOnly: false,
    ),
);

check(
    'complex-condition: linter configuration can activate the advisory rule',
    [
        'src/Configured.php:2 kaly/complex-condition: This decision combines 4 logical operators and mixes conjunction with disjunction.',
    ],
    lint(
        $complexCondition,
        $complexConditionCode,
        [
            'src/Configured.php' => <<<'PHP'
                <?php
                if ($a && $b && ($c || $d) && $e) {
                    work();
                }
                PHP,
        ],
        useOnly: false,
        extraConfig: "[linter.rules]\n\"kaly/complex-condition\" = { enabled = true }\n",
    ),
);

$hiddenMutation = 'new Kaly\\Mago\\Rule\\HiddenMutationRule()';
$hiddenMutationCode = 'kaly/hidden-mutation';

check(
    'hidden-mutation: mutating verbs inside short-circuit decisions and selections are reported',
    [
        'src/Hidden.php:2 kaly/hidden-mutation: Potential state-changing call `save()` inside a conditional or value-selection expression.',
        'src/Hidden.php:4 kaly/hidden-mutation: Potential state-changing call `claimReservation()` inside a conditional or value-selection expression.',
        'src/Hidden.php:5 kaly/hidden-mutation: Potential state-changing call `insert()` inside a conditional or value-selection expression.',
        'src/Hidden.php:6 kaly/hidden-mutation: Potential state-changing call `save()` inside a conditional or value-selection expression.',
        'src/Hidden.php:7 kaly/hidden-mutation: Potential state-changing call `delete()` inside a conditional or value-selection expression.',
        'src/Hidden.php:11 kaly/hidden-mutation: Potential state-changing call `save()` inside a conditional or value-selection expression.',
    ],
    lint($hiddenMutation, $hiddenMutationCode, [
        'src/Hidden.php' => <<<'PHP'
            <?php
            if ($allowed && $repository->save($entity)) {
            }
            $conflict = $refusal ?? $this->claimReservation($reservation);
            $result = $existing ?? $repository->insert($input);
            $selected = $useExisting ? $repository->save($entity) : null;
            if ($allowed and $repository->delete($entity)) {
            }
            function selectRepositoryResult(bool $useExisting, $repository, $entity)
            {
                return $useExisting ? $repository->save($entity) : null;
            }
            PHP,
    ]),
);

check(
    'hidden-mutation: syntactic writes inside selections are definite findings',
    [
        'src/Writes.php:2 kaly/hidden-mutation: Write operation inside a conditional or value-selection expression.',
        'src/Writes.php:3 kaly/hidden-mutation: Write operation inside a conditional or value-selection expression.',
        'src/Writes.php:4 kaly/hidden-mutation: Write operation inside a conditional or value-selection expression.',
    ],
    lint($hiddenMutation, $hiddenMutationCode, [
        'src/Writes.php' => <<<'PHP'
            <?php
            $result = $existing ?? ($cache[$key] = computeValue());
            $selected = $useExisting ? $state['count']++ : $fallback;
            if ($enabled && $state['counter']--) {
            }
            PHP,
    ]),
);

check('hidden-mutation: ordinary assignments and logical-condition assignment overlap stay outside this rule', [], lint(
    $hiddenMutation,
    $hiddenMutationCode,
    [
        'src/OrdinaryWrites.php' => <<<'PHP'
            <?php
            $line = fgets($stream);
            if (($line = fgets($stream)) !== false) {
            }
            if (($loaded = loadValue()) && $loaded->isValid()) {
            }
            $path = $tokens[++$index] ?? '';
            $next = $tokens[(++$index)] ?? '';
            $enabled = $flag && ($cache[$key] = computeValue());
            return $this->cachedValue ??= $this->computeValue();
            PHP,
    ],
));

check('hidden-mutation: explicit commands, ordinary fallbacks and familiar idioms pass', [], lint($hiddenMutation, $hiddenMutationCode, [
    'src/Explicit.php' => <<<'PHP'
        <?php
        $repository->save($entity);
        if (!$repository->save($entity)) {
            return Failure::writeFailed();
        }
        $value = $input ?? $default;
        return $this->cachedValue ??= $this->computeValue();
        PHP,
    'src/Stream.php' => <<<'PHP'
        <?php
        while (($line = fgets($stream)) !== false) {
            consumeLine($line);
        }
        PHP,
]));

check(
    'hidden-mutation: factory-like verbs are an explicit consumer vocabulary choice',
    [
        'src/Create.php:2 kaly/hidden-mutation: Potential state-changing call `create()` inside a conditional or value-selection expression.',
    ],
    lint('new Kaly\\Mago\\Rule\\HiddenMutationRule(mutatingVerbs: [\'create\'])', $hiddenMutationCode, [
        'src/Create.php' => <<<'PHP'
            <?php
            $result = $existing ?? $repository->create($input);
            PHP,
    ]),
);

check('hidden-mutation: direct ternary conditions and closure bodies are not embedded mutations', [], lint(
    $hiddenMutation,
    $hiddenMutationCode,
    [
        'src/Boundaries.php' => <<<'PHP'
            <?php
            $result = $repository->save($entity) ? 'saved' : 'failed';
            $callback = $allowed && fn() => $repository->save($entity);
            $savable = $allowed && $repository->savable($entity);
            PHP,
    ],
));

check(
    'hidden-mutation: verb prefixes require a meaningful name boundary',
    [
        'src/Names.php:2 kaly/hidden-mutation: Potential state-changing call `saveEntity()` inside a conditional or value-selection expression.',
        'src/Names.php:4 kaly/hidden-mutation: Potential state-changing call `delete_record()` inside a conditional or value-selection expression.',
    ],
    lint($hiddenMutation, $hiddenMutationCode, [
        'src/Names.php' => <<<'PHP'
            <?php
            if ($allowed && $repository->saveEntity($entity)) {
            }
            if ($allowed && delete_record($id)) {
            }
            if ($allowed && $repository->savable($entity)) {
            }
            PHP,
    ]),
);

check(
    'hidden-mutation: registration alone does not activate the advisory rule',
    [],
    lint(
        $hiddenMutation,
        $hiddenMutationCode,
        [
            'src/Inactive.php' => <<<'PHP'
                <?php
                if ($allowed && $repository->save($entity)) {
                }
                PHP,
        ],
        useOnly: false,
    ),
);

check(
    'hidden-mutation: linter configuration can activate the advisory rule',
    [
        'src/Configured.php:2 kaly/hidden-mutation: Potential state-changing call `save()` inside a conditional or value-selection expression.',
    ],
    lint(
        $hiddenMutation,
        $hiddenMutationCode,
        [
            'src/Configured.php' => <<<'PHP'
                <?php
                if ($allowed && $repository->save($entity)) {
                }
                PHP,
        ],
        useOnly: false,
        extraConfig: "[linter.rules]\n\"kaly/hidden-mutation\" = { enabled = true }\n",
    ),
);

$civilDay = 'new Kaly\\Mago\\Rule\\CivilDayDurationComparisonRule()';
$civilDayCode = 'kaly/civil-day-duration-comparison';
$civilDayMessage = 'This comparison measures elapsed seconds against a day-based limit. Check whether the contract counts civil days or elapsed time.';

check(
    'civil-day-duration-comparison: timestamp differences compared with day-sized limits are reported',
    [
        "src/Durations.php:2 {$civilDayCode}: {$civilDayMessage}",
        "src/Durations.php:3 {$civilDayCode}: {$civilDayMessage}",
        "src/Durations.php:4 {$civilDayCode}: {$civilDayMessage}",
        "src/Durations.php:5 {$civilDayCode}: {$civilDayMessage}",
        "src/Durations.php:6 {$civilDayCode}: {$civilDayMessage}",
        "src/Durations.php:7 {$civilDayCode}: {$civilDayMessage}",
    ],
    lint($civilDay, $civilDayCode, [
        'src/Durations.php' => <<<'PHP'
            <?php
            if ($end->getTimestamp() - $start->getTimestamp() > 45 * 86_400) {}
            if (($end->getTimestamp() - $start->getTimestamp()) >= $days * 86400) {}
            if ($maximumDays * 86400 < $end->getTimestamp() - $start->getTimestamp()) {}
            if (86400 * $maximumDays <= ($end->getTimestamp() - $start->getTimestamp())) {}
            if (($end?->getTimestamp() - $start?->getTimestamp()) !== 86400) {}
            if ($end->getTimestamp() - $start->getTimestamp() > $weeks * 86400 * 7) {}
            PHP,
    ]),
);

check('civil-day-duration-comparison: ordinary elapsed-time operations and unrelated arithmetic pass', [], lint($civilDay, $civilDayCode, [
    'src/Elapsed.php' => <<<'PHP'
        <?php
        $ttlInSeconds = 86400;
        $expiresAt = $createdAt->getTimestamp() + $ttlInSeconds;
        if ($now > $deadline) {}
        if ($end->getTimestamp() - $start->getTimestamp() > $timeoutInSeconds) {}
        if ($end->getTimestamp() + 86400 > $start->getTimestamp()) {}
        if ($end->getTimestamp() - $start->getTimestamp() > 24 * 3600) {}
        PHP,
]));

check(
    'civil-day-duration-comparison: registration alone does not activate the advisory rule',
    [],
    lint(
        $civilDay,
        $civilDayCode,
        [
            'src/Inactive.php' => "<?php\nif (\$end->getTimestamp() - \$start->getTimestamp() > 86400) {}\n",
        ],
        useOnly: false,
    ),
);

$artificialDayEnd = 'new Kaly\\Mago\\Rule\\ArtificialDayEndRule()';
$artificialDayEndCode = 'kaly/artificial-day-end';
$artificialDayEndMessage = 'This expression constructs an artificial end-of-day timestamp. Check whether an exclusive boundary at the following local midnight would better express the intended range.';

check(
    'artificial-day-end: precision-dependent end-of-day construction is reported',
    [
        "src/DayEnd.php:2 {$artificialDayEndCode}: {$artificialDayEndMessage}",
        "src/DayEnd.php:3 {$artificialDayEndCode}: {$artificialDayEndMessage}",
        "src/DayEnd.php:4 {$artificialDayEndCode}: {$artificialDayEndMessage}",
        "src/DayEnd.php:5 {$artificialDayEndCode}: {$artificialDayEndMessage}",
        "src/DayEnd.php:6 {$artificialDayEndCode}: {$artificialDayEndMessage}",
        "src/DayEnd.php:7 {$artificialDayEndCode}: {$artificialDayEndMessage}",
        "src/DayEnd.php:8 {$artificialDayEndCode}: {$artificialDayEndMessage}",
        "src/DayEnd.php:9 {$artificialDayEndCode}: {$artificialDayEndMessage}",
        "src/DayEnd.php:10 {$artificialDayEndCode}: {$artificialDayEndMessage}",
        "src/DayEnd.php:11 {$artificialDayEndCode}: {$artificialDayEndMessage}",
    ],
    lint($artificialDayEnd, $artificialDayEndCode, [
        'src/DayEnd.php' => <<<'PHP'
            <?php
            $date->setTime(23, 59, 59);
            $date?->setTime(23, 59, 59, 0);
            $date->setTime(hour: 23, minute: 59, second: 59, microsecond: 999_999);
            new DateTimeImmutable($day . ' 23:59:59');
            new DateTimeImmutable('2026-12-15 23:59:59.999999');
            new \DateTime('2026-12-15 23:59:59');
            new DateTimeImmutable(datetime: '2026-12-15 23:59:59.000000');
            new DateTimeImmutable('2026-12-15T23:59:59');
            new DateTimeImmutable(timezone: null, datetime: '2026-12-15 23:59:59');
            new DateTimeImmutable($day . ' 23:59:59' . '.000000');
            PHP,
    ]),
);

check('artificial-day-end: ordinary clock times, display strings and out-of-scope arithmetic pass', [], lint(
    $artificialDayEnd,
    $artificialDayEndCode,
    [
        'src/OrdinaryTimes.php' => <<<'PHP'
            <?php
            $date->setTime(23, 59);
            $date->setTime(23, 59, 0);
            $date->setTime(23, 59, 59, 654321);
            $date->setTime(023, 59, 59);
            $date->setTime(0, 0);
            $label = '23:59:59';
            new DateTimeImmutable('2026-12-15 23:59:58');
            new DateTimeImmutable('2026-12-15 23:59:59.654321');
            new DateTimeImmutable($value);
            new DateTimeImmutable($day . ' 23:59:59' . '.654321');
            new DateTimeImmutable($prefix . '23:59:59');
            new DateTimeImmutable(['end' => '23:59:59']);
            new DateTimeImmutable($formatter->wrap('23:59:59'));
            $endOfDay = 86400 - 1;
            $dayLength - 1;
            PHP,
    ],
));

check(
    'artificial-day-end: registration alone does not activate the advisory rule',
    [],
    lint(
        $artificialDayEnd,
        $artificialDayEndCode,
        [
            'src/Inactive.php' => "<?php\n\$date->setTime(23, 59, 59);\n",
        ],
        useOnly: false,
    ),
);

$ambiguousMidnight = 'new Kaly\\Mago\\Rule\\AmbiguousMidnightBoundaryRule()';
$ambiguousMidnightCode = 'kaly/ambiguous-midnight-boundary';
$ambiguousMidnightMessage = 'A minute-precision midnight value is being reinterpreted as an end-of-day boundary. Verify the actual date and midnight instant before discarding temporal precision.';

check(
    'ambiguous-midnight-boundary: direct ternary and match rewrites are reported',
    [
        "src/GroupedMatch.php:2 {$ambiguousMidnightCode}: {$ambiguousMidnightMessage}",
        "src/InvertedTernary.php:2 {$ambiguousMidnightCode}: {$ambiguousMidnightMessage}",
        "src/Match.php:2 {$ambiguousMidnightCode}: {$ambiguousMidnightMessage}",
        "src/ReversedTernary.php:2 {$ambiguousMidnightCode}: {$ambiguousMidnightMessage}",
        "src/Ternary.php:2 {$ambiguousMidnightCode}: {$ambiguousMidnightMessage}",
    ],
    lint($ambiguousMidnight, $ambiguousMidnightCode, [
        'src/Ternary.php' => <<<'PHP'
            <?php
            $endTime = $end->format('H:i') === '00:00'
                ? '24:00'
                : $end->format('H:i');
            PHP,
        'src/ReversedTernary.php' => <<<'PHP'
            <?php
            $endTime = '00:00' === $end->format('H:i') ? '24:00' : $end->format('H:i');
            PHP,
        'src/InvertedTernary.php' => <<<'PHP'
            <?php
            $endTime = $end->format('H:i') !== '00:00' ? $end->format('H:i') : '24:00';
            PHP,
        'src/GroupedMatch.php' => <<<'PHP'
            <?php
            $endTime = match ($end->format('H:i')) {
                '00:00', '12:00' => '24:00',
                default => $end->format('H:i'),
            };
            PHP,
        'src/Match.php' => <<<'PHP'
            <?php
            $endTime = match ($end->format('H:i')) {
                '00:00' => '24:00',
                default => $end->format('H:i'),
            };
            PHP,
    ]),
);

check('ambiguous-midnight-boundary: ordinary formatting and non-midnight rewrites pass', [], lint(
    $ambiguousMidnight,
    $ambiguousMidnightCode,
    [
        'src/Ordinary.php' => <<<'PHP'
            <?php
            $clock = $end->format('H:i');
            $endTime = $end->format('H:i') === '00:00' ? '00:00' : $end->format('H:i');
            $wrongPolarity = $end->format('H:i') === '00:00' ? $end->format('H:i') : '24:00';
            $wrongInequality = $end->format('H:i') !== '00:00' ? '24:00' : $end->format('H:i');
            $endTime = $end->format('H:i:s') === '00:00:00' ? '24:00' : $end->format('H:i:s');
            $label = $flag ? '24:00' : '00:00';
            $endTime = match ($end->format('H:i')) {
                '00:00' => '00:00',
                '01:00', '12:00' => '24:00',
                default => $end->format('H:i'),
            };
            PHP,
    ],
));

check('ambiguous-midnight-boundary: intermediate-variable rewrites are a documented false negative', [], lint(
    $ambiguousMidnight,
    $ambiguousMidnightCode,
    [
        'src/Intermediate.php' => <<<'PHP'
            <?php
            $endTime = $end->format('H:i');
            if ($endTime === '00:00') {
                $endTime = '24:00';
            }
            PHP,
    ],
));

check(
    'ambiguous-midnight-boundary: registration alone does not activate the advisory rule',
    [],
    lint(
        $ambiguousMidnight,
        $ambiguousMidnightCode,
        [
            'src/Inactive.php' => "<?php\n\$endTime = \$end->format('H:i') === '00:00' ? '24:00' : \$end->format('H:i');\n",
        ],
        useOnly: false,
    ),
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
