<?php

declare(strict_types=1);

$package = dirname(__DIR__);
$consumer = in_array('--consumer', $argv, true);
$di = realpath(getenv('KALY_DI_PATH') ?: dirname($package) . '/kaly-di/src');

if ($di === false || !is_file($di . '/Definitions.php')) {
    throw new RuntimeException('Set KALY_DI_PATH to a kaly-di src directory that supports bind parameters');
}
if (!$consumer && !is_file($package . '/vendor/bin/mago')) {
    throw new RuntimeException('Run make install before running the binding corpus');
}

$fixture = __DIR__ . '/fixtures/Bindings.php';
$workspace = sys_get_temp_dir() . '/kaly-mago-' . bin2hex(random_bytes(8));
mkdir($workspace, 0700);
$config = $workspace . '/mago.toml';
$mago = $workspace . '/vendor/bin/mago';
$composer = getenv('COMPOSER_BIN') ?: 'composer';

try {
    if ($consumer) {
        $repositories = [];
        foreach (['lekoala/kaly-mago' => $package, 'lekoala/kaly-di' => dirname($di)] as $name => $path) {
            $repositories[] = [
                'type' => 'path',
                'url' => $path,
                'options' => ['symlink' => true, 'versions' => [$name => 'dev-fixture']],
            ];
        }

        file_put_contents($workspace . '/composer.json', json_encode([
            'name' => 'kaly-mago-fixture/consumer',
            'require' => ['lekoala/kaly-di' => 'dev-fixture'],
            'require-dev' => ['lekoala/kaly-mago' => 'dev-fixture'],
            'repositories' => $repositories,
        ], JSON_THROW_ON_ERROR));

        $install = proc_open(
            [$composer, 'install', '--no-interaction', '--no-progress', '--prefer-dist'],
            [1 => STDOUT, 2 => STDERR],
            $pipes,
            $workspace,
        );
        if ($install === false || proc_close($install) !== 0) {
            throw new RuntimeException('Composer could not install kaly-mago in the consumer project');
        }
        $explore = proc_open(
            [
                PHP_BINARY,
                $workspace . '/vendor/bin/kaly-mago',
                'explore',
                'booking',
                '--path=' . $package . '/tests/fixtures/explore/domain-app',
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $explorePipes,
        );
        if ($explore === false) {
            throw new RuntimeException('Unable to start the consumer explore executable');
        }
        $exploreOutput = (string) stream_get_contents($explorePipes[1]);
        $exploreError = (string) stream_get_contents($explorePipes[2]);
        fclose($explorePipes[1]);
        fclose($explorePipes[2]);
        if (proc_close($explore) !== 0 || !str_contains($exploreOutput, 'BookingService')) {
            throw new RuntimeException("The consumer explore executable failed:\n{$exploreOutput}\n{$exploreError}");
        }
        $di = $workspace . '/vendor/lekoala/kaly-di/src';
    } else {
        symlink($package . '/vendor', $workspace . '/vendor');
    }

    copy($fixture, $workspace . '/Bindings.php');
    mkdir($workspace . '/src', 0700, true);
    file_put_contents($workspace . '/src/ClockUse.php', "<?php\ntime();\n");
    file_put_contents($workspace . '/src/show.phtml', "<?= \$title ?>\n");
    mkdir($workspace . '/.mago');
    copy(__DIR__ . '/fixtures/worker.php', $workspace . '/.mago/worker.php');
    file_put_contents(
        $config,
        "[source]\npaths = [\"Bindings.php\"]\nextensions = [\"php\", \"phtml\"]\n"
        . 'includes = '
        . json_encode([$di], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
        . "\n"
        . "[extension-hosts.kaly]\n"
        . 'command = '
        . json_encode([PHP_BINARY, '.mago/worker.php'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
        . "\n",
    );

    $process = proc_open(
        [PHP_BINARY, $mago, '--workspace', $workspace, 'analyze', '--reporting-format', 'json'],
        [1 => ['pipe', 'w'], 2 => ['file', $workspace . '/mago.log', 'w']],
        $pipes,
    );
    if ($process === false) {
        throw new RuntimeException('Unable to start Mago');
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);

    $report = json_decode((string) $output, true);
    $source = file_get_contents($fixture);
    $actual = [];
    $codes = [];
    foreach ($report['issues'] ?? [] as $issue) {
        $codes[] = $issue['code'] ?? '';
        if (!str_starts_with($issue['code'], 'kaly/di/')) {
            continue;
        }
        $span = $issue['annotations'][0]['span'];
        $start = $span['start']['offset'];
        $anchor = substr($source, $start, $span['end']['offset'] - $start);
        $actual[] = [$issue['code'], $anchor, $issue['level']];
    }

    $expected = [
        ['kaly/di/incompatible-binding',   'Incompatible::class', 'Error'],
        ['kaly/di/unknown-parameter',      '"\x75lr"',            'Error'],
        ['kaly/di/incompatible-parameter', '321',                 'Error'],
        ['kaly/di/unknown-parameter',      "'extra'",             'Error'],
        ['kaly/di/incompatible-parameter', '654',                 'Error'],
    ];
    sort($expected);
    sort($actual);
    if ($status !== 1 || $actual !== $expected) {
        fwrite(STDERR, file_get_contents($workspace . '/mago.log') . "\n" . $output);
        throw new RuntimeException('The binding diagnostics or their locations differ from the expected result');
    }
    if (!in_array('kaly/restricted-access', $codes, true)) {
        fwrite(STDERR, $output);
        throw new RuntimeException('The combined worker did not report the architectural fixture');
    }

    $lint = proc_open(
        [
            PHP_BINARY,
            $mago,
            '--workspace',
            $workspace,
            'lint',
            '--only',
            'kaly/no-implicit-clock-read,kaly/tpl-escaped-output',
            '--reporting-format',
            'json',
            'src',
        ],
        [1 => ['pipe', 'w'], 2 => ['file', $workspace . '/mago-lint.log', 'w']],
        $lintPipes,
    );
    if ($lint === false) {
        throw new RuntimeException('Unable to start the combined lint proof');
    }
    $lintOutput = (string) stream_get_contents($lintPipes[1]);
    fclose($lintPipes[1]);
    $lintStatus = proc_close($lint);
    $lintReport = json_decode($lintOutput, true);
    $lintCodes = array_values(array_unique(array_map(
        static fn(mixed $issue): mixed => is_array($issue) ? $issue['code'] ?? null : null,
        is_array($lintReport) ? $lintReport['issues'] ?? [] : [],
    )));
    sort($lintCodes);
    if (!in_array($lintStatus, [0, 1], true) || $lintCodes !== ['kaly/no-implicit-clock-read', 'kaly/tpl-escaped-output']) {
        fwrite(STDERR, file_get_contents($workspace . '/mago-lint.log') . "\n" . $lintOutput);
        throw new RuntimeException('The combined worker did not execute the configured lint rules');
    }

    echo
        $consumer
            ? "Consumer installation reports the expected binding, architectural and lint diagnostics\n"
            : "Binding, architectural and lint diagnostics match the fixture\n";
} finally {
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($entries as $entry) {
        $path = $entry->getPathname();
        if ($entry->isDir() && !$entry->isLink()) {
            rmdir($path);
        } else {
            unlink($path);
        }
    }
    rmdir($workspace);
}
