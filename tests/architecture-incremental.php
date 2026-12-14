<?php

declare(strict_types=1);

/**
 * Warm-cache enforcement proofs for architectural contract changes.
 *
 * The caller file is intentionally left untouched when the declaration changes:
 * diagnostics must follow current contract metadata rather than stale per-file results.
 */

$package = dirname(__DIR__);
$mago = $package . '/vendor/bin/mago';

/** @return list<string> */
function runIncrementalAnalysis(string $workspace): array
{
    global $mago;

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

    foreach (['ERROR', 'Fatal error', 'worker failed', 'disconnected', 'Parse error'] as $marker) {
        if (str_contains((string) $stderr, $marker)) {
            throw new RuntimeException("Mago reported an engine or extension error:\n{$stderr}");
        }
    }
    if ($status !== 0 && $status !== 1) {
        throw new RuntimeException("Mago exited with status {$status}:\n{$stdout}\n{$stderr}");
    }

    $report = json_decode((string) $stdout, true);
    if (!is_array($report) || !is_array($report['issues'] ?? null)) {
        throw new RuntimeException("Mago did not return a report:\n{$stdout}\n{$stderr}");
    }

    $issues = [];
    foreach ($report['issues'] as $issue) {
        $code = $issue['code'] ?? null;
        if (!is_string($code) || !str_starts_with($code, 'kaly/')) {
            continue;
        }
        $span = $issue['annotations'][0]['span'] ?? [];
        $issues[] = ($span['file_id']['name'] ?? '?') . ':' . ($span['start']['line'] ?? '?') . ' ' . $code . ': ' . $issue['message'];
    }
    sort($issues, SORT_NATURAL);

    return $issues;
}

function writeIncrementalWorker(string $workspace, string $extension): void
{
    global $package;

    file_put_contents(
        $workspace . '/.mago/worker.php',
        "<?php\nrequire "
        . var_export($package . '/vendor/autoload.php', true)
        . ";\n(new Mago\\Sdk\\Worker("
        . $extension
        . "))->run();\n",
    );
}

function writeIncrementalWorkspace(string $workspace, string $extension, ?string $attributeLine): void
{
    global $package;

    if (!is_dir($workspace . '/src')) {
        mkdir($workspace . '/src', 0700, true);
    }
    if (!is_dir($workspace . '/.mago')) {
        mkdir($workspace . '/.mago', 0700, true);
    }
    if (!is_dir($workspace . '/tests/Unit')) {
        mkdir($workspace . '/tests/Unit', 0700, true);
    }
    writeIncrementalWorker($workspace, $extension);
    file_put_contents(
        $workspace . '/mago.toml',
        "[source]\npaths = [\"src\", \"tests\"]\n[extension-hosts.kaly]\ncommand = [\"php\", \".mago/worker.php\"]\n",
    );
    file_put_contents($workspace . '/src/Caller.php', <<<'PHP'
        <?php

        namespace Fixture\Incremental;

        final class Owner
        {
        }

        final class Intruder
        {
            public function run(Target $target): void
            {
                $target->act();
            }
        }
        PHP);
    file_put_contents($workspace . '/src/ClassCaller.php', <<<'PHP'
        <?php

        namespace Fixture\Incremental;

        final class ClassCaller
        {
            public function run(): void
            {
                new ClassTarget();
            }
        }
        PHP);
    file_put_contents($workspace . '/src/FunctionCaller.php', <<<'PHP'
        <?php

        namespace Fixture\Incremental;

        final class FunctionCaller
        {
            public function run(): void
            {
                incremental_function();
            }
        }
        PHP);
    writeIncrementalTarget($workspace, $attributeLine);
    writeIncrementalClassTarget($workspace, false);
    writeIncrementalFunctionTarget($workspace, false);
}

function writeIncrementalClassTarget(string $workspace, bool $testOnly): void
{
    $attribute = $testOnly ? "#[\\Kaly\\Mago\\Attribute\\TestOnly]\n" : '';
    file_put_contents($workspace . '/src/ClassTarget.php', <<<PHP
        <?php

        namespace Fixture\\Incremental;

        {$attribute}final class ClassTarget
        {
        }
        PHP);
}

function writeIncrementalFunctionTarget(string $workspace, bool $testOnly): void
{
    $attribute = $testOnly ? "#[\\Kaly\\Mago\\Attribute\\TestOnly]\n" : '';
    file_put_contents($workspace . '/src/FunctionTarget.php', <<<PHP
        <?php

        namespace Fixture\\Incremental;

        {$attribute}function incremental_function(): void
        {
        }
        PHP);
}

function writeIncrementalTarget(string $workspace, ?string $attributeLine): void
{
    $attribute = $attributeLine === null ? '' : "    {$attributeLine}\n";
    file_put_contents($workspace . '/src/Target.php', <<<PHP
        <?php

        namespace Fixture\\Incremental;

        use Kaly\\Mago\\Attribute\\RestrictedTo;

        final class Target
        {
        {$attribute}    public function act(): void
            {
            }
        }
        PHP);
}

/** @param list<string> $expected */
function assertIncrementalIssues(string $label, array $expected, array $actual): void
{
    sort($expected, SORT_NATURAL);
    sort($actual, SORT_NATURAL);
    if ($actual !== $expected) {
        throw new RuntimeException("{$label}\nExpected:\n  " . implode("\n  ", $expected) . "\nActual:\n  " . implode("\n  ", $actual));
    }
}

function writeSealedIncrementalWorkspace(string $workspace, string $extension): void
{
    if (!is_dir($workspace . '/src')) {
        mkdir($workspace . '/src', 0700, true);
    }
    if (!is_dir($workspace . '/.mago')) {
        mkdir($workspace . '/.mago', 0700, true);
    }
    writeIncrementalWorker($workspace, $extension);
    file_put_contents(
        $workspace . '/mago.toml',
        "[source]\npaths = [\"src\"]\n[extension-hosts.kaly]\ncommand = [\"php\", \".mago/worker.php\"]\n",
    );
    file_put_contents($workspace . '/src/Forbidden.php', <<<'PHP'
        <?php

        namespace Fixture\SealedIncremental;

        final class Forbidden implements Result
        {
        }
        PHP);
    file_put_contents($workspace . '/src/Success.php', <<<'PHP'
        <?php

        namespace Fixture\SealedIncremental;

        final class Success implements Result
        {
        }
        PHP);
    writeSealedIncrementalContract($workspace, null);
}

function writeSealedIncrementalContract(string $workspace, ?string $attributeLine): void
{
    $attribute = $attributeLine === null ? '' : "{$attributeLine}\n";
    file_put_contents($workspace . '/src/Result.php', <<<PHP
        <?php

        namespace Fixture\\SealedIncremental;

        use Kaly\\Mago\\Attribute\\Sealed;

        {$attribute}interface Result
        {
        }
        PHP);
}

function copySealedIncrementalWorkspace(string $source, string $destination): void
{
    mkdir($destination, 0700, true);
    mkdir($destination . '/src', 0700, true);
    mkdir($destination . '/.mago', 0700, true);
    foreach (['Result.php', 'Success.php', 'Forbidden.php'] as $file) {
        copy($source . '/src/' . $file, $destination . '/src/' . $file);
    }
    copy($source . '/.mago/worker.php', $destination . '/.mago/worker.php');
    copy($source . '/mago.toml', $destination . '/mago.toml');
}

function copyIncrementalWorkspace(string $source, string $destination): void
{
    mkdir($destination, 0700, true);
    mkdir($destination . '/src', 0700, true);
    mkdir($destination . '/.mago', 0700, true);
    copy($source . '/src/Caller.php', $destination . '/src/Caller.php');
    copy($source . '/src/Target.php', $destination . '/src/Target.php');
    copy($source . '/src/ClassCaller.php', $destination . '/src/ClassCaller.php');
    copy($source . '/src/ClassTarget.php', $destination . '/src/ClassTarget.php');
    copy($source . '/src/FunctionCaller.php', $destination . '/src/FunctionCaller.php');
    copy($source . '/src/FunctionTarget.php', $destination . '/src/FunctionTarget.php');
    copy($source . '/.mago/worker.php', $destination . '/.mago/worker.php');
    copy($source . '/mago.toml', $destination . '/mago.toml');
}

function removeIncrementalWorkspace(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($entries as $entry) {
        $entryPath = $entry->getPathname();
        if ($entry->isDir() && !$entry->isLink()) {
            rmdir($entryPath);
        } else {
            unlink($entryPath);
        }
    }
    rmdir($path);
}

$workspace = sys_get_temp_dir() . '/kaly-mago-arch-incremental-' . bin2hex(random_bytes(6));
$freshWorkspace = $workspace . '-fresh';
$sealedWorkspace = $workspace . '-sealed';
$freshSealedWorkspace = $sealedWorkspace . '-fresh';
$attributeExtension = 'Kaly\\Mago\\KalyExtension::create(analyzerPlugins: [], architecture: true)';

try {
    writeIncrementalWorkspace($workspace, $attributeExtension, null);
    assertIncrementalIssues('Unrestricted methods start without architectural diagnostics', [], runIncrementalAnalysis($workspace));

    writeIncrementalTarget($workspace, '#[RestrictedTo(Owner::class)]');
    $restricted = runIncrementalAnalysis($workspace);
    assertIncrementalIssues(
        'Adding a restriction must affect unchanged callers',
        [
            'src/Caller.php:11 kaly/restricted-access: Fixture\Incremental\Target::act() cannot be referenced from Fixture\Incremental\Intruder::run().',
        ],
        $restricted,
    );

    copyIncrementalWorkspace($workspace, $freshWorkspace);
    assertIncrementalIssues(
        'Warm incremental diagnostics must match fresh complete analysis',
        runIncrementalAnalysis($freshWorkspace),
        $restricted,
    );
    removeIncrementalWorkspace($freshWorkspace);

    writeIncrementalTarget($workspace, '#[RestrictedTo(Owner::class, Intruder::class)]');
    assertIncrementalIssues('Adding an authorized caller must affect unchanged callers', [], runIncrementalAnalysis($workspace));

    writeIncrementalTarget($workspace, '#[RestrictedTo(Owner::class)]');
    assertIncrementalIssues('Removing an authorized caller must affect unchanged callers', $restricted, runIncrementalAnalysis($workspace));

    $restrictedExternal = 'Kaly\\Mago\\KalyExtension::create(analyzerPlugins: [], architecture: new Kaly\\Mago\\Architecture\\ArchitecturePolicy(restrictedCalls: [new Kaly\\Mago\\Architecture\\RestrictedCall([Fixture\\Incremental\\Target::class, "act"], [Fixture\\Incremental\\Owner::class])]))';
    writeIncrementalTarget($workspace, null);
    writeIncrementalWorker($workspace, $restrictedExternal);
    assertIncrementalIssues(
        'Adding an external restriction must affect unchanged callers',
        $restricted,
        runIncrementalAnalysis($workspace),
    );

    $allowedExternal = 'Kaly\\Mago\\KalyExtension::create(analyzerPlugins: [], architecture: new Kaly\\Mago\\Architecture\\ArchitecturePolicy(restrictedCalls: [new Kaly\\Mago\\Architecture\\RestrictedCall([Fixture\\Incremental\\Target::class, "act"], [Fixture\\Incremental\\Intruder::class])]))';
    writeIncrementalWorker($workspace, $allowedExternal);
    assertIncrementalIssues('Changing external restrictions must affect unchanged callers', [], runIncrementalAnalysis($workspace));

    $buildTimeAct = 'Kaly\\Mago\\KalyExtension::create(analyzerPlugins: [], architecture: new Kaly\\Mago\\Architecture\\ArchitecturePolicy(buildTimeOnly: new Kaly\\Mago\\Architecture\\BuildTimeOnlyRule(methods: [Fixture\\Incremental\\Target::class . "::act"])))';
    writeIncrementalWorker($workspace, $buildTimeAct);
    assertIncrementalIssues(
        'Adding a build-time-only configuration must affect unchanged callers',
        [
            'src/Caller.php:13 kaly/build-time-only: This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
        ],
        runIncrementalAnalysis($workspace),
    );

    $buildTimeAllowed = 'Kaly\\Mago\\KalyExtension::create(analyzerPlugins: [], architecture: new Kaly\\Mago\\Architecture\\ArchitecturePolicy(buildTimeOnly: new Kaly\\Mago\\Architecture\\BuildTimeOnlyRule(methods: [Fixture\\Incremental\\Target::class . "::act"], allowedDirectories: ["src"])))';
    writeIncrementalWorker($workspace, $buildTimeAllowed);
    assertIncrementalIssues(
        'Changing build-time-only path exemptions must affect unchanged callers',
        [],
        runIncrementalAnalysis($workspace),
    );

    writeIncrementalWorker($workspace, $attributeExtension);
    assertIncrementalIssues(
        'Removing the build-time-only configuration must affect unchanged callers',
        [],
        runIncrementalAnalysis($workspace),
    );

    writeIncrementalTarget($workspace, '#[\\Kaly\\Mago\\Attribute\\TestOnly]');
    $testOnly = runIncrementalAnalysis($workspace);
    assertIncrementalIssues(
        'Adding TestOnly must affect unchanged callers',
        [
            'src/Caller.php:11 kaly/test-only-access: Fixture\Incremental\Target::act() is restricted to test code and cannot be referenced from Fixture\Incremental\Intruder::run().',
        ],
        $testOnly,
    );

    writeIncrementalTarget($workspace, null);
    assertIncrementalIssues('Removing TestOnly must affect unchanged callers', [], runIncrementalAnalysis($workspace));

    writeIncrementalClassTarget($workspace, true);
    $testOnlyClass = [
        'src/ClassCaller.php:7 kaly/test-only-access: Fixture\Incremental\ClassTarget is restricted to test code and cannot be referenced from Fixture\Incremental\ClassCaller::run().',
    ];
    assertIncrementalIssues('Adding TestOnly to a class must affect unchanged callers', $testOnlyClass, runIncrementalAnalysis($workspace));

    writeIncrementalClassTarget($workspace, false);
    assertIncrementalIssues('Removing TestOnly from a class must affect unchanged callers', [], runIncrementalAnalysis($workspace));

    writeIncrementalFunctionTarget($workspace, true);
    $testOnlyFunction = [
        'src/FunctionCaller.php:7 kaly/test-only-access: Fixture\Incremental\incremental_function() is restricted to test code and cannot be referenced from Fixture\Incremental\FunctionCaller::run().',
    ];
    assertIncrementalIssues(
        'Adding TestOnly to a function must affect unchanged callers',
        $testOnlyFunction,
        runIncrementalAnalysis($workspace),
    );

    writeIncrementalFunctionTarget($workspace, false);
    assertIncrementalIssues('Removing TestOnly from a function must affect unchanged callers', [], runIncrementalAnalysis($workspace));

    file_put_contents($workspace . '/tests/Unit/IncrementalTest.php', <<<'PHP'
        <?php

        namespace Fixture\Incremental\Tests;

        use Fixture\Incremental\Target;

        final class IncrementalTest
        {
            public function run(Target $target): void
            {
                $target->act();
            }
        }
        PHP);

    writeIncrementalTarget($workspace, '#[\\Kaly\\Mago\\Attribute\\TestOnly]');
    $testOnlyBoundary = static fn(array $testCategories): string => (
        'Kaly\\Mago\\KalyExtension::create(analyzerPlugins: [], architecture: new Kaly\\Mago\\Architecture\\ArchitecturePolicy(sourceCategories: ["test" => ["tests/"], "production" => ["src/"]], testSourceCategories: ['
        . implode(', ', array_map(static fn(string $category): string => '"' . $category . '"', $testCategories))
        . ']))'
    );
    writeIncrementalWorker($workspace, $testOnlyBoundary(['test']));
    $productionOnly = [
        'src/Caller.php:11 kaly/test-only-access: Fixture\Incremental\Target::act() is restricted to test code and cannot be referenced from Fixture\Incremental\Intruder::run().',
    ];
    assertIncrementalIssues('Configured test categories authorize test callers', $productionOnly, runIncrementalAnalysis($workspace));

    writeIncrementalWorker($workspace, $testOnlyBoundary([]));
    assertIncrementalIssues(
        'Changing authorized test categories must affect unchanged callers',
        [
            ...$productionOnly,
            'tests/Unit/IncrementalTest.php:9 kaly/test-only-access: Fixture\Incremental\Target::act() is restricted to test code and cannot be referenced from Fixture\Incremental\Tests\IncrementalTest::run().',
        ],
        runIncrementalAnalysis($workspace),
    );

    writeSealedIncrementalWorkspace($sealedWorkspace, $attributeExtension);
    assertIncrementalIssues('Unsealed declarations start without architectural diagnostics', [], runIncrementalAnalysis($sealedWorkspace));

    writeSealedIncrementalContract($sealedWorkspace, '#[Sealed(Success::class)]');
    $sealedViolation = [
        'src/Forbidden.php:5 kaly/sealed-violation: `Fixture\SealedIncremental\Forbidden` may not directly implement sealed interface `Fixture\SealedIncremental\Result`.',
    ];
    assertIncrementalIssues(
        'Adding a sealed contract must affect unchanged descendant files',
        $sealedViolation,
        runIncrementalAnalysis($sealedWorkspace),
    );

    copySealedIncrementalWorkspace($sealedWorkspace, $freshSealedWorkspace);
    assertIncrementalIssues(
        'Warm sealed diagnostics must match fresh complete analysis',
        runIncrementalAnalysis($freshSealedWorkspace),
        runIncrementalAnalysis($sealedWorkspace),
    );
    removeIncrementalWorkspace($freshSealedWorkspace);

    writeSealedIncrementalContract($sealedWorkspace, '#[Sealed(Success::class, Forbidden::class)]');
    assertIncrementalIssues(
        'Adding a permitted descendant must affect unchanged descendant files',
        [],
        runIncrementalAnalysis($sealedWorkspace),
    );

    writeSealedIncrementalContract($sealedWorkspace, '#[Sealed(Success::class)]');
    assertIncrementalIssues(
        'Removing a permitted descendant must affect unchanged descendant files',
        $sealedViolation,
        runIncrementalAnalysis($sealedWorkspace),
    );
    removeIncrementalWorkspace($sealedWorkspace);

    echo "Incremental architecture corpus passed\n";
} finally {
    removeIncrementalWorkspace($workspace);
    removeIncrementalWorkspace($freshWorkspace);
    removeIncrementalWorkspace($sealedWorkspace);
    removeIncrementalWorkspace($freshSealedWorkspace);
}
