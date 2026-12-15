<?php

declare(strict_types=1);

/**
 * A consumer installs kaly-mago for its rules only, without any other Kaly
 * package. This is the portability contract: the rules inspect code, they do
 * not require the framework.
 */

$package = dirname(__DIR__);
$workspace = sys_get_temp_dir() . '/kaly-mago-consumer-' . bin2hex(random_bytes(6));
$composer = getenv('COMPOSER_BIN') ?: 'composer';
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
        [$composer, 'install', '--no-interaction', '--no-progress', '--prefer-dist'],
        [1 => STDOUT, 2 => STDERR],
        $pipes,
        $workspace,
    );
    if ($install === false || proc_close($install) !== 0) {
        throw new RuntimeException('Composer could not install kaly-mago in the rules-only consumer');
    }

    foreach (['kaly', 'kaly-di', 'kaly-tpl', 'kaly-tests'] as $package) {
        if (is_dir($workspace . '/vendor/lekoala/' . $package)) {
            throw new RuntimeException('The rules-only consumer unexpectedly installed lekoala/' . $package);
        }
    }
    if (is_dir($workspace . '/vendor/phpunit/phpunit')) {
        throw new RuntimeException('The rules-only consumer unexpectedly installed phpunit/phpunit');
    }

    mkdir($workspace . '/src');
    mkdir($workspace . '/tests/Architecture', 0700, true);
    file_put_contents($workspace . '/src/stop.php', "<?php\nexit(0);\n");
    file_put_contents($workspace . '/src/list.php', "<?php\n\$names = array_values(array_filter(\$rows, \$predicate));\n");
    file_put_contents($workspace . '/src/env.php', "<?php\ngetenv('DATABASE_URL');\n");
    file_put_contents($workspace . '/src/mutation.php', "<?php\nputenv('FEATURE_ENABLED=1');\n");
    file_put_contents(
        $workspace . '/src/property.php',
        "<?php\ndeclare(strict_types=1);\n\nfinal class ConsumerSchedule\n{\n    private \\DateTimeImmutable \$updatedAt;\n}\n",
    );
    file_put_contents(
        $workspace . '/src/pipeline.php',
        "<?php\n\$names = array_map(trim(...), array_map(trim(...), array_map(trim(...), \$rows)));\n",
    );
    file_put_contents(
        $workspace . '/src/readability.php',
        "<?php\nif (\$a && \$b && (\$c || \$d) && \$e) {\n}\n\$value = \$existing ?? \$repository->save(\$input);\nif (\$end->getTimestamp() - \$start->getTimestamp() > 45 * 86400) {\n}\n\$date->setTime(23, 59, 59);\n\$endTime = \$end->format('H:i') === '00:00' ? '24:00' : \$end->format('H:i');\n",
    );
    file_put_contents($workspace . '/tests/Architecture/ScanTest.php', "<?php\ntoken_get_all('<?php');\n");
    file_put_contents(
        $workspace . '/src/assertion-consumer.php',
        "<?php\nfunction assertionConsumer(string \$value): string {\n    return \$value;\n}\n",
    );

    mkdir($workspace . '/.mago');
    file_put_contents(
        $workspace . '/.mago/worker.php',
        "<?php\nrequire "
        . var_export($workspace . '/vendor/autoload.php', true)
        . ";\n"
        . "(new Mago\\Sdk\\Worker(Kaly\\Mago\\KalyExtension::create(\n"
        . "    [\n"
        . "        new Kaly\\Mago\\Rule\\NoExitRule(),\n"
        . "        new Kaly\\Mago\\Rule\\NoDirectEnvironmentAccessRule(),\n"
        . "        new Kaly\\Mago\\Rule\\NoAmbientStateMutationRule(),\n"
        . "        new Kaly\\Mago\\Rule\\NoSourceScanTestRule(),\n"
        . "        new Kaly\\Mago\\Rule\\PreferListHelperRule(),\n"
        . "        new Kaly\\Mago\\Rule\\NoNestedArrayPipelineRule(),\n"
        . "        new Kaly\\Mago\\Rule\\DisallowedPropertyNamesRule(\n"
        . "            sourceRoots: ['src'],\n"
        . "            properties: ['updatedAt' => 'Use an explicit domain timestamp or revision.'],\n"
        . "        ),\n"
        . "    ],\n"
        . "    analyzerPlugins: [\n"
        . "        new Kaly\\Mago\\Assertion\\PhpUnitRedundantAssertionPlugin(),\n"
        . "        new Kaly\\Mago\\Assertion\\KalyTestsRedundantAssertionPlugin(),\n"
        . "    ],\n"
        . ")))->run();\n",
    );
    file_put_contents(
        $workspace . '/.mago/readability-worker.php',
        "<?php\nrequire "
        . var_export($workspace . '/vendor/autoload.php', true)
        . ";\n"
        . "(new Mago\\Sdk\\Worker(Kaly\\Mago\\KalyExtension::createReadability()))->run();\n",
    );
    file_put_contents(
        $workspace . '/mago.toml',
        "[source]\npaths = [\"src\", \"tests\"]\n" . "[extension-hosts.kaly]\ncommand = [\"php\", \".mago/worker.php\"]\n",
    );
    file_put_contents(
        $workspace . '/mago-readability.toml',
        "extends = \"mago.toml\"\n\n[extension-hosts.kaly-readability]\ncommand = [\"php\", \".mago/readability-worker.php\"]\n",
    );

    $process = proc_open(
        [
            PHP_BINARY,
            $workspace . '/vendor/bin/mago',
            '--workspace',
            $workspace,
            '--config',
            $workspace . '/mago-readability.toml',
            'lint',
            '--only',
            'kaly/no-exit',
            '--only',
            'kaly/no-direct-environment-access',
            '--only',
            'kaly/no-ambient-state-mutation',
            '--only',
            'kaly/no-source-scan-test',
            '--only',
            'kaly/prefer-list-helper',
            '--only',
            'kaly/no-nested-array-pipeline',
            '--only',
            'kaly/disallowed-property-name',
            '--only',
            'kaly/complex-condition',
            '--only',
            'kaly/hidden-mutation',
            '--only',
            'kaly/civil-day-duration-comparison',
            '--only',
            'kaly/artificial-day-end',
            '--only',
            'kaly/ambiguous-midnight-boundary',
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

    $stderr = (string) file_get_contents($workspace . '/mago.log');
    foreach (['ERROR', 'Fatal error', 'worker failed', 'disconnected', 'Parse error'] as $marker) {
        if (str_contains($stderr, $marker)) {
            throw new RuntimeException("The rules-only consumer hit an engine or extension error:\n{$stderr}");
        }
    }
    if ($status !== 0 && $status !== 1) {
        throw new RuntimeException("The rules-only consumer exited with status {$status}:\n{$output}\n{$stderr}");
    }

    $report = json_decode((string) $output, true);
    if (!is_array($report) || !is_array($report['issues'] ?? null)) {
        throw new RuntimeException("The rules-only consumer did not return a report:\n{$output}\n{$stderr}");
    }

    $codes = [
        'kaly/no-exit',
        'kaly/no-direct-environment-access',
        'kaly/no-ambient-state-mutation',
        'kaly/no-source-scan-test',
        'kaly/prefer-list-helper',
        'kaly/no-nested-array-pipeline',
        'kaly/disallowed-property-name',
        'kaly/complex-condition',
        'kaly/hidden-mutation',
        'kaly/civil-day-duration-comparison',
        'kaly/artificial-day-end',
        'kaly/ambiguous-midnight-boundary',
    ];
    $diagnostics = [];
    foreach ($report['issues'] as $issue) {
        $code = $issue['code'] ?? null;
        if (!in_array($code, $codes, true)) {
            continue;
        }
        $annotation = $issue['annotations'][0] ?? [];
        $span = $annotation['span'] ?? [];
        $file = $span['file_id']['name'] ?? '';
        $line = $span['start']['line'] ?? 0;
        $diagnostics[] = $file . ':' . $line . ' ' . $code . ': ' . ($issue['message'] ?? '');
    }
    sort($diagnostics, SORT_NATURAL);

    $expected = [
        'src/env.php:2 kaly/no-direct-environment-access: `getenv()` accesses process environment state directly.',
        'src/list.php:2 kaly/prefer-list-helper: Consider Kaly\\Util\\Lists::filter() for this re-indexed filter.',
        'src/mutation.php:2 kaly/no-ambient-state-mutation: `putenv()` mutates process-wide runtime state.',
        'src/pipeline.php:2 kaly/no-nested-array-pipeline: An array pipeline of 3 nested steps reads inside-out.',
        'src/property.php:6 kaly/disallowed-property-name: Property ConsumerSchedule::$updatedAt is disallowed by project policy. Use an explicit domain timestamp or revision.',
        'src/readability.php:2 kaly/complex-condition: This decision combines 4 logical operators and mixes conjunction with disjunction.',
        'src/readability.php:4 kaly/hidden-mutation: Potential state-changing call `save()` inside a conditional or value-selection expression.',
        'src/readability.php:5 kaly/civil-day-duration-comparison: This comparison measures elapsed seconds against a day-based limit. Check whether the contract counts civil days or elapsed time.',
        'src/readability.php:7 kaly/artificial-day-end: This expression constructs an artificial end-of-day timestamp. Check whether an exclusive boundary at the following local midnight would better express the intended range.',
        'src/readability.php:8 kaly/ambiguous-midnight-boundary: A minute-precision midnight value is being reinterpreted as an end-of-day boundary. Verify the actual date and midnight instant before discarding temporal precision.',
        'src/stop.php:2 kaly/no-exit: exit/die ends the surrounding process with its own status.',
        'tests/Architecture/ScanTest.php:2 kaly/no-source-scan-test: An architecture test may not scan PHP source through token_get_all.',
    ];
    if ($diagnostics !== $expected) {
        fwrite(STDERR, $stderr . "\n" . $output);
        throw new RuntimeException('The rules-only consumer did not report the expected diagnostic');
    }

    $analyze = proc_open(
        [
            PHP_BINARY,
            $workspace . '/vendor/bin/mago',
            '--workspace',
            $workspace,
            'analyze',
            '--reporting-format',
            'json',
            'src/assertion-consumer.php',
        ],
        [1 => ['pipe', 'w'], 2 => ['file', $workspace . '/mago-analyze.log', 'w']],
        $analyzePipes,
    );
    if ($analyze === false) {
        throw new RuntimeException('Unable to start the assertion-plugin consumer analysis');
    }
    $analyzeOutput = (string) stream_get_contents($analyzePipes[1]);
    fclose($analyzePipes[1]);
    $analyzeStatus = proc_close($analyze);
    $analyzeStderr = (string) file_get_contents($workspace . '/mago-analyze.log');
    if ($analyzeStatus !== 0 || str_contains($analyzeStderr, 'worker failed') || str_contains($analyzeStderr, 'Fatal error')) {
        fwrite(STDERR, $analyzeStderr . "\n" . $analyzeOutput);
        throw new RuntimeException('The assertion plugins require PHPUnit or kaly-tests in a consumer');
    }

    echo "Rules-only consumer reports the expected diagnostics through coexisting ordinary and readability workers\n";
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
