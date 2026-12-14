<?php

declare(strict_types=1);

/**
 * Architectural consumer proof: analysis works in a real Composer consumer,
 * while production code keeps executing when the development-only package is absent.
 */

$package = dirname(__DIR__);
$workspace = sys_get_temp_dir() . '/kaly-mago-arch-consumer-' . bin2hex(random_bytes(6));
$composer = getenv('COMPOSER_BIN') ?: 'composer';
mkdir($workspace, 0700, true);

function runConsumerCommand(array $command, string $cwd, string $failure): string
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if ($process === false) {
        throw new RuntimeException('Unable to start ' . implode(' ', $command));
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    if ($status !== 0) {
        throw new RuntimeException("{$failure}:\n{$stdout}\n{$stderr}");
    }

    return (string) $stdout;
}

try {
    file_put_contents($workspace . '/composer.json', json_encode(
        [
            'name' => 'kaly-mago/architectural-consumer',
            'require-dev' => [
                'lekoala/kaly-mago' => 'dev-fixture',
                'acme/external-lib' => 'dev-fixture',
            ],
            'repositories' => [
                [
                    'type' => 'path',
                    'url' => $package,
                    'options' => [
                        'symlink' => true,
                        'versions' => ['lekoala/kaly-mago' => 'dev-fixture'],
                    ],
                ],
                [
                    'type' => 'path',
                    'url' => $workspace . '/packages/external-lib',
                    'options' => [
                        'symlink' => true,
                        'versions' => ['acme/external-lib' => 'dev-fixture'],
                    ],
                ],
            ],
        ],
        JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
    ));
    mkdir($workspace . '/src', 0700, true);
    mkdir($workspace . '/public', 0700, true);
    mkdir($workspace . '/packages/external-lib/src', 0700, true);
    file_put_contents($workspace . '/packages/external-lib/composer.json', json_encode([
        'name' => 'acme/external-lib',
        'autoload' => ['psr-4' => ['Acme\\ExternalLib\\' => 'src/']],
    ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
    file_put_contents($workspace . '/packages/external-lib/src/Gateway.php', <<<'PHP'
        <?php

        namespace Acme\ExternalLib;

        use Kaly\Mago\Attribute\Sealed;

        #[Sealed(AcceptedGatewayResult::class)]
        interface GatewayResult
        {
        }

        final class AcceptedGatewayResult implements GatewayResult
        {
        }

        final class Gateway
        {
            public function send(): void
            {
            }
        }
        PHP);
    file_put_contents($workspace . '/src/Account.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace ArchitecturalConsumer;

        use Kaly\Mago\Attribute\RestrictedTo;
        use Kaly\Mago\Attribute\TestOnly;
        use Kaly\Mago\Attribute\Sealed;

        #[Sealed]
        interface ClosedAccountResult
        {
        }

        final class Account
        {
            #[RestrictedTo(ChangeAccountEmail::class)]
            #[TestOnly]
            public function replaceEmail(): void
            {
            }
        }

        final class ChangeAccountEmail
        {
        }

        final class Owner
        {
        }
        PHP);
    file_put_contents($workspace . '/src/Reporter.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace ArchitecturalConsumer;

        use Acme\ExternalLib\Gateway;
        use Acme\ExternalLib\GatewayResult;

        final class Reporter
        {
            public function run(Gateway $gateway): void
            {
                $gateway->send();
            }
        }

        final class ConsumerGatewayResult implements GatewayResult
        {
        }
        PHP);
    file_put_contents($workspace . '/public/run.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        use ArchitecturalConsumer\Account;
        use ArchitecturalConsumer\ClosedAccountResult;

        require dirname(__DIR__) . '/src/Account.php';

        $reflection = new ReflectionMethod(Account::class, 'replaceEmail');
        if (count($reflection->getAttributes()) !== 2) {
            throw new RuntimeException('The architectural method attribute metadata is unavailable.');
        }
        $sealedReflection = new ReflectionClass(ClosedAccountResult::class);
        if (count($sealedReflection->getAttributes()) !== 1) {
            throw new RuntimeException('The sealed attribute metadata is unavailable.');
        }

        echo "runtime-ok\n";
        PHP);

    runConsumerCommand(
        [$composer, 'install', '--no-interaction', '--no-progress', '--prefer-dist'],
        $workspace,
        'Composer could not install the architectural consumer',
    );

    mkdir($workspace . '/.mago');
    file_put_contents(
        $workspace . '/.mago/worker.php',
        "<?php\nrequire "
        . var_export($workspace . '/vendor/autoload.php', true)
        . ";\n"
        . "(new Mago\\Sdk\\Worker(Kaly\\Mago\\KalyExtension::create(analyzerPlugins: [], architecture: true)))->run();\n",
    );
    file_put_contents(
        $workspace . '/mago.toml',
        "[source]\npaths = [\"src\"]\nincludes = [\"vendor/acme/external-lib/src\"]\n[extension-hosts.kaly]\ncommand = [\"php\", \".mago/worker.php\"]\n",
    );

    $analysis = proc_open(
        [PHP_BINARY, $workspace . '/vendor/bin/mago', '--workspace', $workspace, 'analyze', '--reporting-format', 'json'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    if ($analysis === false) {
        throw new RuntimeException('Unable to start Mago in the architectural consumer');
    }
    $analysisOutput = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $analysisStatus = proc_close($analysis);
    $initialReport = json_decode((string) $analysisOutput, true);
    $initialIssues = array_map(
        static fn(mixed $issue): mixed => is_array($issue) ? ($issue['code'] ?? '') . ':' . ($issue['message'] ?? '') : null,
        is_array($initialReport) ? $initialReport['issues'] ?? [] : [],
    );
    if (
        $analysisStatus !== 1
        || !in_array(
            'kaly/sealed-violation:`ArchitecturalConsumer\\ConsumerGatewayResult` may not directly implement sealed interface `Acme\\ExternalLib\\GatewayResult`.',
            $initialIssues,
            true,
        )
    ) {
        throw new RuntimeException("Architectural consumer analysis failed:\n{$analysisOutput}");
    }

    file_put_contents(
        $workspace . '/.mago/worker.php',
        "<?php\nrequire "
        . var_export($workspace . '/vendor/autoload.php', true)
        . ";\n"
        . "(new Mago\\Sdk\\Worker(Kaly\\Mago\\KalyExtension::create(analyzerPlugins: [], architecture: new Kaly\\Mago\\Architecture\\ArchitecturePolicy(restrictedCalls: [new Kaly\\Mago\\Architecture\\RestrictedCall([Acme\\ExternalLib\\Gateway::class, 'send'], [ArchitecturalConsumer\\Owner::class])], buildTimeOnly: new Kaly\\Mago\\Architecture\\BuildTimeOnlyRule(methods: [Acme\\ExternalLib\\Gateway::class . '::send'])))))->run();\n",
    );
    $vendorAnalysis = proc_open(
        [PHP_BINARY, $workspace . '/vendor/bin/mago', '--workspace', $workspace, 'analyze', '--reporting-format', 'json'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    if ($vendorAnalysis === false) {
        throw new RuntimeException('Unable to start Mago for the vendor restriction proof');
    }
    $vendorOutput = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $vendorStatus = proc_close($vendorAnalysis);
    $vendorReport = json_decode($vendorOutput, true);
    $vendorMessages = array_map(
        static fn(mixed $issue): mixed => is_array($issue) ? $issue['message'] ?? null : null,
        is_array($vendorReport) ? $vendorReport['issues'] ?? [] : [],
    );
    if (
        $vendorStatus !== 1
        || !in_array(
            'Acme\\ExternalLib\\Gateway::send() cannot be referenced from ArchitecturalConsumer\\Reporter::run().',
            $vendorMessages,
            true,
        )
        || !in_array(
            'This method is restricted to build-time contexts. Move the operation to a compilation or warmup phase and consume its generated result at runtime.',
            $vendorMessages,
            true,
        )
    ) {
        throw new RuntimeException("Vendor restriction analysis failed:\n{$vendorOutput}");
    }

    if (runConsumerCommand([PHP_BINARY, 'public/run.php'], $workspace, 'Development runtime failed') !== "runtime-ok\n") {
        throw new RuntimeException('The development runtime did not execute the attributed production class');
    }

    runConsumerCommand(
        [$composer, 'install', '--no-dev', '--optimize-autoloader', '--no-interaction', '--no-progress'],
        $workspace,
        'Composer could not install the consumer without development dependencies',
    );
    if (is_dir($workspace . '/vendor/lekoala/kaly-mago')) {
        throw new RuntimeException('kaly-mago is still installed after composer install --no-dev');
    }
    if (runConsumerCommand([PHP_BINARY, 'public/run.php'], $workspace, 'Production runtime failed') !== "runtime-ok\n") {
        throw new RuntimeException('The production runtime did not execute without kaly-mago');
    }

    echo "Architectural attributes analyze in development and run without the dev package\n";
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
