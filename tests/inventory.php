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

        interface SeparateContract
        {
            public function operate(): void;
        }

        final class SeparateAccount implements SeparateContract
        {
            public function operate(): void
            {
            }
        }

        final class ContractCaller
        {
            public function run(SeparateContract $contract): void
            {
                $contract->operate();
            }
        }

        final class ConcreteCaller
        {
            public function run(SeparateAccount $account): void
            {
                $account->operate();
            }
        }

        class PrivateInventoryParent
        {
            private function hidden(): void
            {
            }

            public function passThrough(PrivateInventoryChild $service): void
            {
                $service->hidden();
            }
        }

        final class PrivateInventoryChild extends PrivateInventoryParent
        {
            public function hidden(): void
            {
            }
        }

        trait InventoryOperations
        {
            public function shared(): void
            {
            }
        }

        final class InventoryConsumer
        {
            use InventoryOperations;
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
        . '    restrictedCalls: ['
        . "\n"
        . '        new Kaly\\Mago\\Architecture\\RestrictedCall([InventoryFixture\\Account::class, \'replaceEmail\'], [InventoryFixture\\AccountEditor::class]),'
        . "\n"
        . '        new Kaly\\Mago\\Architecture\\RestrictedCall([InventoryFixture\\SeparateContract::class, \'operate\'], [InventoryFixture\\ContractCaller::class]),'
        . "\n"
        . '        new Kaly\\Mago\\Architecture\\RestrictedCall([InventoryFixture\\SeparateAccount::class, \'operate\'], [InventoryFixture\\ConcreteCaller::class]),'
        . "\n"
        . '    ],'
        . "\n"
        . '    inventoryTargets: ['
        . "\n"
        . '        new Kaly\\Mago\\Architecture\\InventoryTarget([InventoryFixture\\Account::class, \'replaceEmail\']),'
        . "\n"
        . '        new Kaly\\Mago\\Architecture\\InventoryTarget([InventoryFixture\\MutableAccount::class, \'replaceEmail\']),'
        . "\n"
        . '        new Kaly\\Mago\\Architecture\\InventoryTarget([InventoryFixture\\Account::class, \'replenish\']),'
        . "\n"
        . '        new Kaly\\Mago\\Architecture\\InventoryTarget([InventoryFixture\\PrivateInventoryParent::class, \'hidden\']),'
        . "\n"
        . '        new Kaly\\Mago\\Architecture\\InventoryTarget([InventoryFixture\\SeparateContract::class, \'operate\']),'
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
    if ($first['status'] !== 0 && $first['status'] !== 1) {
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
    foreach ($account['references'] as $reference) {
        $projection[] = implode('|', [
            $reference['origin']['label'],
            $reference['authorized'] === true ? 'authorized' : ($reference['authorized'] === false ? 'unauthorized' : 'unrestricted'),
            $reference['category'],
        ]);
    }

    $expected = [
        '<no class>|unauthorized|production',
        'InventoryFixture\Account::internally()|unauthorized|production',
        'InventoryFixture\AccountEditor::acquire()|authorized|production',
        'InventoryFixture\AccountEditor::apply()|authorized|production',
        'InventoryFixture\AccountEditor::closure()|authorized|production',
        'InventoryFixture\Fixtures\AccountFixture::create()|unauthorized|fixture',
    ];
    sort($expected, SORT_NATURAL);
    sort($projection, SORT_NATURAL);
    if ($projection !== $expected) {
        throw new RuntimeException(
            "Unexpected inventory references.\nExpected:\n  " . implode("\n  ", $expected) . "\nActual:\n  " . implode("\n  ", $projection),
        );
    }

    $expectedSummary = [
        'referenceEdges' => 6,
        'authorizedReferences' => 3,
        'unauthorizedReferences' => 3,
        'unrestrictedReferences' => 0,
        'distinctOrigins' => 6,
    ];
    if ($account['summary'] !== $expectedSummary) {
        throw new RuntimeException('Unexpected inventory summary: ' . json_encode($account['summary'], JSON_THROW_ON_ERROR));
    }
    if (($contract['summary']['referenceEdges'] ?? null) !== 7) {
        throw new RuntimeException(
            'Interface-target inventory does not include implementation and interface reference edges: '
                . json_encode($contract['summary'], JSON_THROW_ON_ERROR),
        );
    }
    $accountPolicies = [];
    foreach ($account['targetPolicies'] ?? [] as $policy) {
        $accountPolicies[$policy['target']] = $policy['effectiveAllowedCallers'];
    }
    if (($accountPolicies['InventoryFixture\\Account::replaceEmail'] ?? null) !== ['InventoryFixture\\AccountEditor']) {
        throw new RuntimeException(
            'Inventory does not expose per-target effective authorized callers: '
                . json_encode($account['targetPolicies'] ?? null, JSON_THROW_ON_ERROR),
        );
    }
    $separate = $symbols['InventoryFixture\\SeparateContract::operate'] ?? null;
    if (!is_array($separate)) {
        throw new RuntimeException('The inventory report does not contain the heterogeneous interface target');
    }
    $separatePolicies = [];
    foreach ($separate['targetPolicies'] ?? [] as $policy) {
        $separatePolicies[$policy['target']] = $policy['effectiveAllowedCallers'];
    }
    $expectedSeparatePolicies = [
        'InventoryFixture\\SeparateContract::operate' => ['InventoryFixture\\ContractCaller'],
        'InventoryFixture\\SeparateAccount::operate' => [],
    ];
    if ($separatePolicies !== $expectedSeparatePolicies) {
        throw new RuntimeException(
            'Inventory does not keep heterogeneous target policies separate: ' . json_encode($separatePolicies, JSON_THROW_ON_ERROR),
        );
    }
    $separateAuthorizations = [];
    foreach ($separate['references'] ?? [] as $reference) {
        $separateAuthorizations[$reference['target'] . '|' . $reference['origin']['label']] = $reference['authorized'];
    }
    if (
        ($separateAuthorizations['InventoryFixture\\SeparateContract::operate|InventoryFixture\\ContractCaller::run()'] ?? null) !== true
        || ($separateAuthorizations['InventoryFixture\\SeparateAccount::operate|InventoryFixture\\ConcreteCaller::run()'] ?? null) !== false
    ) {
        throw new RuntimeException(
            'Inventory reference authorization does not follow the policy of each canonical target: '
                . json_encode($separateAuthorizations, JSON_THROW_ON_ERROR),
        );
    }

    $staticTarget = $symbols['InventoryFixture\\Account::replenish'] ?? null;
    if (!is_array($staticTarget)) {
        throw new RuntimeException('The inventory report does not contain the static method target');
    }
    $staticCallers = [];
    foreach ($staticTarget['references'] as $reference) {
        $staticCallers[] = $reference['origin']['label'];
    }
    if ($staticCallers !== ['InventoryFixture\\Account::internalStatic()']) {
        throw new RuntimeException('Static self inventory resolution failed: ' . json_encode($staticCallers, JSON_THROW_ON_ERROR));
    }

    $privateTarget = $symbols['InventoryFixture\\PrivateInventoryParent::hidden'] ?? null;
    if (!is_array($privateTarget)) {
        throw new RuntimeException('The inventory report does not contain the private parent method target');
    }
    $privateOrigins = [];
    foreach ($privateTarget['references'] as $reference) {
        $privateOrigins[] = $reference['origin']['label'] . '|' . ($reference['authorized'] === null ? 'unrestricted' : 'restricted');
    }
    if ($privateOrigins !== ['InventoryFixture\\PrivateInventoryParent::passThrough()|unrestricted']) {
        throw new RuntimeException(
            'Private parent inventory resolution dropped direct references: ' . json_encode($privateOrigins, JSON_THROW_ON_ERROR),
        );
    }

    if (($report['coverage']['occurrences'] ?? null) !== 'not-available') {
        throw new RuntimeException('Inventory coverage does not keep occurrence coverage explicit');
    }
    if (($report['coverage']['accessForms'] ?? null) !== 'invocations-and-callable-acquisitions-not-distinguished') {
        throw new RuntimeException('Inventory coverage does not keep access-form coverage explicit');
    }
    if (($report['coverage']['receiverIdentity'] ?? null) !== 'canonical-declarations-not-static-receivers') {
        throw new RuntimeException('Inventory coverage does not keep receiver identity explicit');
    }

    $fixture = file_get_contents($workspace . '/tests/Fixtures/AccountFixture.php');
    $fixture = str_replace(
        "    public function create(Account \$account): void\n    {\n        \$account->replaceEmail();\n    }",
        "    public function create(Account \$account): void\n    {\n        \$account->replaceEmail();\n    }\n\n    public function createAgain(Account \$account): void\n    {\n        \$account->replaceEmail();\n    }",
        (string) $fixture,
    );
    file_put_contents($workspace . '/tests/Fixtures/AccountFixture.php', $fixture);
    $third = runInventoryAnalysis($workspace);
    if ($third['status'] !== 0 && $third['status'] !== 1) {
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
    foreach ($incrementalAccount['references'] ?? [] as $reference) {
        $incrementalFunctions[] = $reference['origin']['label'];
    }
    foreach ([
        'InventoryFixture\\Account::internally()',
        'InventoryFixture\\AccountEditor::apply()',
        'InventoryFixture\\Fixtures\\AccountFixture::create()',
        'InventoryFixture\\Fixtures\\AccountFixture::createAgain()',
    ] as $requiredCaller) {
        if (!in_array($requiredCaller, $incrementalFunctions, true)) {
            throw new RuntimeException(
                "Inventory lost or missed {$requiredCaller} after a partial source change: "
                    . json_encode($incrementalFunctions, JSON_THROW_ON_ERROR),
            );
        }
    }

    file_put_contents(
        $workspace . '/.mago/worker.php',
        "<?php\nrequire "
        . var_export($package . '/vendor/autoload.php', true)
        . ";\n"
        . '$policy = new Kaly\\Mago\\Architecture\\ArchitecturePolicy('
        . "\n"
        . "    inventoryTargets: [new Kaly\\Mago\\Architecture\\InventoryTarget([InventoryFixture\\InventoryConsumer::class, 'shared'])],"
        . "\n"
        . "    inventoryReportPath: 'build/receiver-specific.json',"
        . "\n"
        . ");\n"
        . "(new Mago\\Sdk\\Worker(Kaly\\Mago\\KalyExtension::create(analyzerPlugins: [], architecture: \$policy)))->run();\n",
    );
    $receiverSpecific = runInventoryAnalysis($workspace);
    $receiverReport = json_decode($receiverSpecific['stdout'], true);
    $receiverMessages = array_map(
        static fn(mixed $issue): mixed => is_array($issue) ? $issue['message'] ?? null : null,
        is_array($receiverReport) ? $receiverReport['issues'] ?? [] : [],
    );
    $expectedReceiverError = 'Inventory target `InventoryFixture\\InventoryConsumer::shared()` is receiver-specific and resolves to `InventoryFixture\\InventoryOperations::shared()`; configure that declaration instead.';
    if ($receiverSpecific['status'] !== 1 || !in_array($expectedReceiverError, $receiverMessages, true)) {
        throw new RuntimeException(
            "Receiver-specific inventory target was not rejected explicitly:\n{$receiverSpecific['stdout']}\n{$receiverSpecific['stderr']}",
        );
    }

    echo "Inventory corpus passed\n";
} finally {
    removeInventoryWorkspace($workspace);
}
