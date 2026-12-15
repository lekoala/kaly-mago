<?php

declare(strict_types=1);

/**
 * Behaviour corpus for the lifecycle fixture-scope analyzer.
 * PHPUnit and kaly-tests are local API fixtures; neither framework is installed.
 */

$package = dirname(__DIR__);
$mago = $package . '/vendor/bin/mago';
$workspace = sys_get_temp_dir() . '/kaly-mago-fixture-scope-' . bin2hex(random_bytes(6));
mkdir($workspace, 0700, true);

$files = [
    'fixture.php' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Fixture;

        final class WorldProfile {}

        final class WorldSeeder
        {
            public function seed(WorldProfile $profile): void {}
        }

        final class MagicWorldSeeder
        {
            public function __call(string $name, array $arguments): void {}
        }
        PHP,
    'phpunit-stub.php' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace PHPUnit\Framework;

        abstract class TestCase {}
        PHP,
    'kaly-tests-stub.php' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Kaly\Tests\Resource;

        enum Scope: string
        {
            case Test = 'test';
            case Worker = 'worker';
        }

        final class ResourceDefinitions
        {
            public static function create(): self
            {
                return new self();
            }

            public function factory(string $id, \Closure $factory, ?\Closure $release = null, Scope $scope = Scope::Test): self
            {
                return $this;
            }
        }
        PHP,
    'phpunit-cases.php' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace FixtureTests;

        use Fixture\MagicWorldSeeder;
        use Fixture\WorldProfile;
        use Fixture\WorldSeeder;
        use PHPUnit\Framework\TestCase;

        abstract class ProjectTestCase extends TestCase {}

        final class ExampleTest extends ProjectTestCase
        {
            private WorldSeeder $seeder;

            protected function setUp(): void
            {
                $this->seeder->seed(new WorldProfile());
                /** @mago-expect analysis:kaly/fixture-scope — intentional per-test recovery probe. */
                $this->seeder->seed(new WorldProfile());
            }

            public static function setUpBeforeClass(): void
            {
                (new WorldSeeder())->seed(new WorldProfile());
            }

            public function testSeederItself(): void
            {
                // Test bodies are outside the narrow lifecycle guarantee.
                $this->seeder->seed(new WorldProfile());
            }
        }

        final class OrdinarySetup
        {
            private WorldSeeder $seeder;

            protected function setUp(): void
            {
                $this->seeder->seed(new WorldProfile());
                $this->seeder->seed(new WorldProfile());
            }
        }

        final class MagicSetupTest extends TestCase
        {
            private MagicWorldSeeder $seeder;

            protected function setUp(): void
            {
                $this->seeder->seed();
            }
        }
        PHP,
    'kaly-cases.php' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace FixtureTests;

        use Fixture\WorldProfile;
        use Fixture\WorldSeeder;
        use Kaly\Tests\Resource\ResourceDefinitions;
        use Kaly\Tests\Resource\Scope;
        use Kaly\Tests\Resource\Scope as ResourceScope;

        ResourceDefinitions::create()
            ->factory(
                'default-test',
                static function (WorldSeeder $seeder): WorldSeeder {
                    $seeder->seed(new WorldProfile());
                    return $seeder;
                },
            )
            ->factory(
                'worker-scope',
                static function (WorldSeeder $seeder): WorldSeeder {
                    $seeder->seed(new WorldProfile());
                    return $seeder;
                },
                null,
                Scope::Worker,
            )
            ->factory(
                'explicit-test',
                static function (WorldSeeder $seeder): WorldSeeder {
                    $seeder->seed(new WorldProfile());
                    return $seeder;
                },
                null,
                Scope::Test,
            )
            ->factory(
                'release-callback',
                static fn (WorldSeeder $seeder): WorldSeeder => $seeder,
                static function (WorldSeeder $seeder): void {
                    $seeder->seed(new WorldProfile());
                },
            )
            ->factory(
                'aliased-test',
                static function (WorldSeeder $seeder): WorldSeeder {
                    $seeder->seed(new WorldProfile());
                    return $seeder;
                },
                null,
                ResourceScope::Test,
            )
            ->factory(
                'aliased-worker',
                static function (WorldSeeder $seeder): WorldSeeder {
                    $seeder->seed(new WorldProfile());
                    return $seeder;
                },
                null,
                ResourceScope::Worker,
            )
            ->factory(
                'parenthesized-test',
                static function (WorldSeeder $seeder): WorldSeeder {
                    $seeder->seed(new WorldProfile());
                    return $seeder;
                },
                null,
                (Scope::Test),
            );

        ResourceDefinitions::create()->factory(
            id: 'named-test',
            scope: Scope::Test,
            factory: static function (WorldSeeder $seeder): WorldSeeder {
                $seeder->seed(new WorldProfile());
                return $seeder;
            },
            release: static function (WorldSeeder $seeder): void {
                $seeder->seed(new WorldProfile());
            },
        );

        $shared = (bool) getenv('SHARED_FIXTURE');
        ResourceDefinitions::create()->factory(
            'conditional-scope',
            static function (WorldSeeder $seeder): WorldSeeder {
                $seeder->seed(new WorldProfile());
                return $seeder;
            },
            null,
            $shared ? Scope::Worker : Scope::Test,
        );

        $unpackedWorkerArguments = [
            'unpacked-worker',
            static function (WorldSeeder $seeder): WorldSeeder {
                $seeder->seed(new WorldProfile());
                return $seeder;
            },
            null,
            Scope::Worker,
        ];
        ResourceDefinitions::create()->factory(...$unpackedWorkerArguments);

        $dynamicScope = Scope::Test;
        ResourceDefinitions::create()->factory(
            'dynamic-scope',
            static function (WorldSeeder $seeder): WorldSeeder {
                $seeder->seed(new WorldProfile());
                return $seeder;
            },
            null,
            $dynamicScope,
        );
        PHP,
];

try {
    foreach ($files as $path => $source) {
        file_put_contents($workspace . '/' . $path, $source);
    }
    mkdir($workspace . '/.mago');
    file_put_contents(
        $workspace . '/.mago/worker.php',
        "<?php\nrequire "
        . var_export($package . '/vendor/autoload.php', true)
        . ";\n"
        . "(new Mago\\Sdk\\Worker(Kaly\\Mago\\KalyExtension::create(\n"
        . "    analyzerPlugins: [new Kaly\\Mago\\Lifecycle\\FixtureScopeRule(sharedFixtureMethods: [\n"
        . "        'Fixture\\\\WorldSeeder::seed',\n"
        . "        'Fixture\\\\MagicWorldSeeder::seed',\n"
        . "        'Fixture\\\\MissingSeeder::seed',\n"
        . "        'Fixture\\\\WorldSeeder::missing',\n"
        . "    ])],\n"
        . "    architecture: true,\n"
        . ")))->run();\n",
    );
    file_put_contents(
        $workspace . '/mago.toml',
        "[source]\npaths = [\".\"]\nexcludes = [\".mago\", \"vendor\"]\n"
        . "[extension-hosts.fixture]\ncommand = [\"php\", \".mago/worker.php\"]\n",
    );

    $process = proc_open(
        [PHP_BINARY, $mago, '--workspace', $workspace, 'analyze', '--reporting-format', 'json'],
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
    if (!in_array($status, [0, 1], true)) {
        throw new RuntimeException("Mago exited with status {$status}:\n{$stdout}\n{$stderr}");
    }

    $report = json_decode((string) $stdout, true);
    if (!is_array($report) || !is_array($report['issues'] ?? null)) {
        throw new RuntimeException("Mago did not return a report:\n{$stdout}\n{$stderr}");
    }

    $actual = [];
    $invalidActual = [];
    foreach ($report['issues'] as $issue) {
        $code = $issue['code'] ?? null;
        if ($code !== 'kaly/fixture-scope' && $code !== 'kaly/invalid-fixture-scope-target') {
            continue;
        }
        $span = $issue['annotations'][0]['span'] ?? null;
        if (!is_array($span)) {
            throw new RuntimeException('A fixture-scope diagnostic has no location');
        }
        $line = sprintf(
            '%s:%s %s %s: %s',
            $span['file_id']['name'],
            $span['start']['line'],
            $issue['level'],
            $issue['code'],
            $issue['message'],
        );
        if ($code === 'kaly/fixture-scope') {
            $actual[] = $line;
        } else {
            $invalidActual[] = $line;
        }
    }
    sort($actual, SORT_NATURAL);
    sort($invalidActual, SORT_NATURAL);

    $message = 'Shared fixture construction inside a per-test lifecycle context';
    $expected = [
        'kaly-cases.php:17 Warning kaly/fixture-scope: ' . $message . ' (a kaly-tests Test resource lifecycle).',
        'kaly-cases.php:33 Warning kaly/fixture-scope: ' . $message . ' (a kaly-tests Test resource lifecycle).',
        'kaly-cases.php:43 Warning kaly/fixture-scope: ' . $message . ' (a kaly-tests Test resource lifecycle).',
        'kaly-cases.php:49 Warning kaly/fixture-scope: ' . $message . ' (a kaly-tests Test resource lifecycle).',
        'kaly-cases.php:67 Warning kaly/fixture-scope: ' . $message . ' (a kaly-tests Test resource lifecycle).',
        'kaly-cases.php:78 Warning kaly/fixture-scope: ' . $message . ' (a kaly-tests Test resource lifecycle).',
        'kaly-cases.php:82 Warning kaly/fixture-scope: ' . $message . ' (a kaly-tests Test resource lifecycle).',
        'phpunit-cases.php:20 Warning kaly/fixture-scope: ' . $message . ' (PHPUnit setUp()).',
        'phpunit-cases.php:54 Warning kaly/fixture-scope: ' . $message . ' (PHPUnit setUp()).',
    ];
    sort($expected, SORT_NATURAL);
    $invalidExpected = [
        'phpunit-stub.php:1 Error kaly/invalid-fixture-scope-target: Fixture scope target `Fixture\\MissingSeeder::seed` names an unknown class-like.',
        'phpunit-stub.php:1 Error kaly/invalid-fixture-scope-target: Fixture scope target `Fixture\\WorldSeeder::missing` names an unknown method.',
    ];
    sort($invalidExpected, SORT_NATURAL);

    if ($invalidActual !== $invalidExpected) {
        fwrite(
            STDERR,
            "Expected invalid-target diagnostics:\n  "
            . implode("\n  ", $invalidExpected)
            . "\nActual:\n  "
            . implode("\n  ", $invalidActual)
            . "\n\nRaw report:\n{$stdout}\n{$stderr}\n",
        );
        exit(1);
    }

    if ($actual !== $expected) {
        fwrite(
            STDERR,
            "Expected:\n  "
            . implode("\n  ", $expected)
            . "\nActual:\n  "
            . implode("\n  ", $actual)
            . "\n\nRaw report:\n{$stdout}\n{$stderr}\n",
        );
        exit(1);
    }

    file_put_contents(
        $workspace . '/.mago/worker.php',
        "<?php\nrequire "
        . var_export($package . '/vendor/autoload.php', true)
        . ";\n"
        . "(new Mago\\Sdk\\Worker(Kaly\\Mago\\KalyExtension::create(\n"
        . "    analyzerPlugins: [new Kaly\\Mago\\Lifecycle\\FixtureScopeRule(sharedFixtureMethods: [\n"
        . "        'Fixture\\\\WorldSeeder::seed',\n"
        . "        'Fixture\\\\MagicWorldSeeder::seed',\n"
        . "        'Fixture\\\\MissingSeeder::seed',\n"
        . "        'Fixture\\\\WorldSeeder::missing',\n"
        . "    ])],\n"
        . ")))->run();\n",
    );
    $process = proc_open(
        [PHP_BINARY, $mago, '--workspace', $workspace, 'analyze', '--reporting-format', 'json'],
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
    if (!in_array($status, [0, 1], true)) {
        throw new RuntimeException("Standalone Mago exited with status {$status}:\n{$stdout}\n{$stderr}");
    }
    $report = json_decode((string) $stdout, true);
    if (!is_array($report) || !is_array($report['issues'] ?? null)) {
        throw new RuntimeException("Standalone Mago did not return a report:\n{$stdout}\n{$stderr}");
    }
    $standaloneInvalidActual = [];
    foreach ($report['issues'] as $issue) {
        if (($issue['code'] ?? null) !== 'kaly/invalid-fixture-scope-target') {
            continue;
        }
        $span = $issue['annotations'][0]['span'] ?? null;
        if (!is_array($span)) {
            throw new RuntimeException('A standalone invalid-target diagnostic has no location');
        }
        $standaloneInvalidActual[] = sprintf(
            '%s:%s %s %s: %s',
            $span['file_id']['name'],
            $span['start']['line'],
            $issue['level'],
            $issue['code'],
            $issue['message'],
        );
    }
    sort($standaloneInvalidActual, SORT_NATURAL);
    if ($standaloneInvalidActual !== $invalidExpected) {
        fwrite(
            STDERR,
            "Expected standalone invalid-target diagnostics:\n  "
            . implode("\n  ", $invalidExpected)
            . "\nActual:\n  "
            . implode("\n  ", $standaloneInvalidActual)
            . "\n\nRaw report:\n{$stdout}\n{$stderr}\n",
        );
        exit(1);
    }

    echo "PASSED  fixture-scope lifecycle corpus\n";
} finally {
    if (is_dir($workspace)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $pathname = $entry->getPathname();
            $entry->isDir() && !$entry->isLink() ? rmdir($pathname) : unlink($pathname);
        }
        rmdir($workspace);
    }
}
