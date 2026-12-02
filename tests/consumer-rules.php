<?php

declare(strict_types=1);

/**
 * A consumer installs kaly-mago for its rules only, without any other Kaly
 * package. This is the portability contract: the rules inspect code, they do
 * not require the framework.
 */

$package = dirname(__DIR__);
$workspace = sys_get_temp_dir() . '/kaly-mago-consumer-' . bin2hex(random_bytes(6));
mkdir($workspace, 0700, true);

try {
    file_put_contents($workspace . '/composer.json', json_encode(
        [
            'name' => 'kaly-mago/fixture-consumer',
            'require-dev' => ['lekoala/kaly-mago' => 'dev-fixture'],
            'repositories' => [[
                'type' => 'path',
                'url' => $package,
                'options' => [
                    'symlink' => true,
                    'versions' => ['lekoala/kaly-mago' => 'dev-fixture'],
                ],
            ]],
        ],
        JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
    ));

    $install = proc_open(
        ['composer', 'install', '--no-interaction', '--no-progress', '--prefer-dist'],
        [1 => STDOUT, 2 => STDERR],
        $pipes,
        $workspace,
    );
    if ($install === false || proc_close($install) !== 0) {
        throw new RuntimeException('Composer could not install kaly-mago in the rules-only consumer');
    }

    if (is_dir($workspace . '/vendor/lekoala/kaly-di')) {
        throw new RuntimeException('The rules-only consumer unexpectedly installed lekoala/kaly-di');
    }

    mkdir($workspace . '/src');
    file_put_contents($workspace . '/src/stop.php', "<?php\nexit(0);\n");

    mkdir($workspace . '/.mago');
    file_put_contents(
        $workspace . '/.mago/worker.php',
        "<?php\nrequire "
        . var_export($workspace . '/vendor/autoload.php', true)
        . ";\n"
        . "(new Mago\\Sdk\\Worker(Kaly\\Mago\\KalyExtension::create(\n"
        . "    [new Kaly\\Mago\\Rule\\NoExitRule()],\n"
        . "    analyzerPlugins: [],\n"
        . ")))->run();\n",
    );
    file_put_contents(
        $workspace . '/mago.toml',
        "[source]\npaths = [\"src\"]\n" . "[extension-hosts.kaly]\ncommand = [\"php\", \".mago/worker.php\"]\n",
    );

    $process = proc_open(
        [
            PHP_BINARY,
            $workspace . '/vendor/bin/mago',
            '--workspace',
            $workspace,
            'lint',
            '--only',
            'kaly/no-exit',
            '--reporting-format',
            'json',
        ],
        [1 => ['pipe', 'w'], 2 => ['file', $workspace . '/mago.log', 'w']],
        $pipes,
    );
    if ($process === false) {
        throw new RuntimeException('Unable to start Mago in the rules-only consumer');
    }

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $status = proc_close($process);

    $report = json_decode((string) $output, true);
    $codes = [];
    foreach ($report['issues'] ?? [] as $issue) {
        $codes[] = $issue['code'] ?? '';
    }

    if ($codes !== ['kaly/no-exit']) {
        fwrite(STDERR, file_get_contents($workspace . '/mago.log') . "\n" . $output);
        throw new RuntimeException('The rules-only consumer did not report exactly one kaly/no-exit issue');
    }

    echo "Rules-only consumer reports kaly/no-exit without any Kaly package\n";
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
