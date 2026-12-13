<?php

declare(strict_types=1);

/**
 * Behaviour corpus for the opt-in architectural inventory report.
 */

$package = dirname(__DIR__);
$workspace = sys_get_temp_dir() . '/kaly-mago-inventory-' . bin2hex(random_bytes(6));
mkdir($workspace, 0700, true);

function removeInventoryWorkspace(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($entries as $entry) {
        $pathname = $entry->getPathname();
        $entry->isDir() && !$entry->isLink() ? rmdir($pathname) : unlink($pathname);
    }
    rmdir($path);
}

/** @return array{status: int, stdout: string, stderr: string} */
function runInventoryAnalysis(string $workspace): array
{
    global $package;

    $process = proc_open(
        [PHP_BINARY, $package . '/vendor/bin/mago', '--workspace', $workspace, 'analyze', '--reporting-format', 'json'],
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

    return [
        'status' => $status,
        'stdout' => (string) $stdout,
        'stderr' => (string) $stderr,
    ];
}

try {
    mkdir($workspace . '/src', 0700, true);
    mkdir($workspace . '/tests/Fixtures', 0700, true);
    mkdir($workspace . '/.mago');
    file_put_contents($workspace . '/src/Account.php', <<<'PHP'
        <?php

        namespace InventoryFixture;

        interface MutableAccount
        {
            public function replaceEmail(): void;
        }

        final class Account implements MutableAccount
        {
            public function replaceEmail(): void
            {
            }

            public function internally(): void
            {
                $this->replaceEmail();
            }

            public static function replenish(): void
            {
            }

            public static function internalStatic(): void
            {
                self::replenish();
            }
        }

        final class AccountEditor
        {
            public function apply(Account $account): void
            {
                $account->replaceEmail();
            }

            public function applyContract(MutableAccount $account): void
            {
                $account->replaceEmail();
            }

            public function acquire(Account $account): callable
            {
                return $account->replaceEmail(...);
            }

            public function closure(Account $account): callable
            {
                return function () use ($account): void {
                    $account->replaceEmail();
                };
            }

            public function anonymous(Account $account): object
            {
                return new class {
                    public function apply(Account $account): void
                    {
                        $account->replaceEmail();
                    }
                };
            }
        }
        PHP);
    file_put_contents($workspace . '/tests/Fixtures/AccountFixture.php', <<<'PHP'
        <?php

        namespace InventoryFixture\Fixtures;

        use InventoryFixture\Account;

        final class AccountFixture
        {
            public function create(Account $account): void
            {
                $account->replaceEmail();
            }
        }
        PHP);
    file_put_contents(
        $workspace . '/.mago/worker.php',
        "<?php\nrequire "
        . var_export($package . '/vendor/autoload.php', true)
        . ";\n"
        . '$policy = new Kaly\\Mago\\Architecture\\ArchitecturePolicy('
        . "\n"
        . '    inventoryTargets: ['
        . "\n"
        . '        new Kaly\\Mago\\Architecture\\InventoryTarget([InventoryFixture\\Account::class, \'replaceEmail\']),'
        . "\n"
        . '        new Kaly\\Mago\\Architecture\\InventoryTarget([InventoryFixture\\MutableAccount::class, \'replaceEmail\']),'
        . "\n"
        . '        new Kaly\\Mago\\Architecture\\InventoryTarget([InventoryFixture\\Account::class, \'replenish\']),'
        . "\n"
        . '    ],'
        . "\n"
        . '    inventoryReportPath: \'build/inventory.json\','
        . "\n"
        . '    sourceCategories: ['
        . "\n"
        . '        \'fixture\' => [\'tests/Fixtures/\'],'
        . "\n"
        . '        \'test\' => [\'tests/\'],'
        . "\n"
        . '        \'production\' => [\'src/\'],'
        . "\n"
        . '    ],'
        . "\n"
        . ");\n"
        . "(new Mago\\Sdk\\Worker(Kaly\\Mago\\KalyExtension::create(analyzerPlugins: [], architecture: \$policy)))->run();\n",
    );
    file_put_contents(
        $workspace . '/mago.toml',
        "[source]\npaths = [\"src\", \"tests\"]\n[extension-hosts.kaly]\ncommand = [\"php\", \".mago/worker.php\"]\n",
    );

    $first = runInventoryAnalysis($workspace);
    if ($first['status'] !== 0) {
        throw new RuntimeException("Inventory analysis failed:\n{$first['stdout']}\n{$first['stderr']}");
    }
    $reportPath = $workspace . '/build/inventory.json';
    if (!is_file($reportPath)) {
        throw new RuntimeException('The inventory report was not written');
    }
    $firstJson = file_get_contents($reportPath);
    $second = runInventoryAnalysis($workspace);
    $secondJson = file_get_contents($reportPath);
    if ($firstJson !== $secondJson) {
        throw new RuntimeException('The inventory report is not deterministic across equivalent runs');
    }

    $report = json_decode((string) $firstJson, true, 512, JSON_THROW_ON_ERROR);
    $symbols = [];
    foreach ($report['symbols'] ?? [] as $symbol) {
        $symbols[$symbol['symbol']] = $symbol;
    }
    $account = $symbols['InventoryFixture\\Account::replaceEmail'] ?? null;
    $contract = $symbols['InventoryFixture\\MutableAccount::replaceEmail'] ?? null;
    if (!is_array($account) || !is_array($contract)) {
        throw new RuntimeException('The inventory report does not contain both selected symbols');
    }

    $projection = [];
    foreach ($account['callSites'] as $callSite) {
        $function = $callSite['caller']['function'];
        $projection[] = implode('|', [
            $callSite['kind'],
            $callSite['access'],
            $callSite['resolution'],
            $callSite['caller']['class'] ?? '<no class>',
            (string) ($function['name'] ?? '<none>'),
            $function['insideClosure'] ? 'closure' : 'direct',
            $callSite['location']['file'] . ':' . $callSite['location']['line'],
            $callSite['category'],
        ]);
    }

    $expected = [
        'method-call|invocation|resolved|InventoryFixture\Account|internally|direct|src/Account.php:18|production',
        'method-call|invocation|resolved|<no class>|apply|direct|src/Account.php:60|production',
        'method-call|invocation|resolved|InventoryFixture\AccountEditor|apply|direct|src/Account.php:35|production',
        'method-call|invocation|resolved|InventoryFixture\AccountEditor|closure|closure|src/Account.php:51|production',
        'first-class-method-reference|callable-acquisition|resolved|InventoryFixture\AccountEditor|acquire|direct|src/Account.php:45|production',
        'method-call|invocation|resolved|InventoryFixture\Fixtures\AccountFixture|create|direct|tests/Fixtures/AccountFixture.php:11|fixture',
    ];
    sort($expected, SORT_NATURAL);
    sort($projection, SORT_NATURAL);
    if ($projection !== $expected) {
        throw new RuntimeException(
            "Unexpected inventory call sites.\nExpected:\n  " . implode("\n  ", $expected) . "\nActual:\n  " . implode("\n  ", $projection),
        );
    }

    $expectedSummary = [
        'distinctCallerClasses' => 3,
        'resolvedCallSites' => 6,
        'potentialPolymorphicTargets' => 0,
        'callableAcquisitions' => 1,
        'symbolReferenceEdges' => 6,
        'distinctSymbolReferenceSources' => 6,
    ];
    if ($account['summary'] !== $expectedSummary) {
        throw new RuntimeException('Unexpected inventory summary: ' . json_encode($account['summary'], JSON_THROW_ON_ERROR));
    }
    if (($contract['summary']['potentialPolymorphicTargets'] ?? null) !== 6) {
        throw new RuntimeException(
            'Interface-target inventory does not mark implementation call sites as potential polymorphic targets: '
                . json_encode($contract['summary'], JSON_THROW_ON_ERROR),
        );
    }
    $staticTarget = $symbols['InventoryFixture\\Account::replenish'] ?? null;
    if (!is_array($staticTarget)) {
        throw new RuntimeException('The inventory report does not contain the static method target');
    }
    $staticCallers = [];
    foreach ($staticTarget['callSites'] as $callSite) {
        $staticCallers[] = ($callSite['caller']['class'] ?? '') . '::' . ($callSite['caller']['function']['name'] ?? '');
    }
    if ($staticCallers !== ['InventoryFixture\\Account::internalStatic']) {
        throw new RuntimeException('Static self inventory resolution failed: ' . json_encode($staticCallers, JSON_THROW_ON_ERROR));
    }

    if (($report['coverage']['dynamicCalls'] ?? null) !== 'not-analyzed') {
        throw new RuntimeException('Inventory coverage does not keep dynamic-call coverage explicit');
    }
    if (($report['coverage']['arrayStringCallables'] ?? null) !== 'not-analyzed') {
        throw new RuntimeException('Inventory coverage does not keep array-callable coverage explicit');
    }
    if (($report['coverage']['symbolReferences'] ?? null) !== 'dependency-graph-edges-not-source-occurrences') {
        throw new RuntimeException('Inventory coverage does not distinguish dependency references from occurrences');
    }

    $fixture = file_get_contents($workspace . '/tests/Fixtures/AccountFixture.php');
    $fixture = str_replace(
        "    public function create(Account \$account): void\n    {\n        \$account->replaceEmail();\n    }",
        "    public function create(Account \$account): void\n    {\n        \$account->replaceEmail();\n    }\n\n    public function createAgain(Account \$account): void\n    {\n        \$account->replaceEmail();\n    }",
        (string) $fixture,
    );
    file_put_contents($workspace . '/tests/Fixtures/AccountFixture.php', $fixture);
    $third = runInventoryAnalysis($workspace);
    if ($third['status'] !== 0) {
        throw new RuntimeException("Incremental inventory analysis failed:\n{$third['stdout']}\n{$third['stderr']}");
    }
    $incremental = json_decode((string) file_get_contents($reportPath), true, 512, JSON_THROW_ON_ERROR);
    $incrementalAccount = null;
    foreach ($incremental['symbols'] as $symbol) {
        if ($symbol['symbol'] === 'InventoryFixture\\Account::replaceEmail') {
            $incrementalAccount = $symbol;
            break;
        }
    }
    $incrementalFunctions = [];
    foreach ($incrementalAccount['callSites'] ?? [] as $callSite) {
        $incrementalFunctions[] = ($callSite['caller']['class'] ?? '') . '::' . ($callSite['caller']['function']['name'] ?? '');
    }
    foreach ([
        'InventoryFixture\\Account::internally',
        'InventoryFixture\\AccountEditor::apply',
        'InventoryFixture\\Fixtures\\AccountFixture::create',
        'InventoryFixture\\Fixtures\\AccountFixture::createAgain',
    ] as $requiredCaller) {
        if (!in_array($requiredCaller, $incrementalFunctions, true)) {
            throw new RuntimeException(
                "Inventory lost or missed {$requiredCaller} after a partial source change: "
                    . json_encode($incrementalFunctions, JSON_THROW_ON_ERROR),
            );
        }
    }

    echo "Inventory corpus passed\n";
} finally {
    removeInventoryWorkspace($workspace);
}
