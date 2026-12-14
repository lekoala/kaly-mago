<?php

declare(strict_types=1);

/**
 * Executable documentation for Mago's native inheritance contracts.
 *
 * These fixtures intentionally run Mago without loading the Kaly extension.
 * They lock the native behavior that docs/native-mago-contracts.md compares
 * with the stricter declaration-level #[Sealed] contract.
 */

$package = dirname(__DIR__);
$mago = $package . '/vendor/bin/mago';
$failures = 0;

/**
 * @param array<string, string> $files
 * @return list<string>
 */
function analyzeNativeContracts(array $files): array
{
    global $package, $mago;

    $workspace = sys_get_temp_dir() . '/kaly-mago-native-contracts-' . bin2hex(random_bytes(6));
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

        file_put_contents($workspace . '/mago.toml', "[source]\npaths = [\"src\"]\n");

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

        if ($status !== 0 && $status !== 1) {
            throw new RuntimeException("Mago exited with status {$status}:\n{$stdout}\n{$stderr}");
        }

        $report = json_decode((string) $stdout, true);
        if (!is_array($report) || !is_array($report['issues'] ?? null)) {
            throw new RuntimeException("Mago did not return a report (exit {$status}):\n{$stdout}\n{$stderr}");
        }

        $issues = [];
        foreach ($report['issues'] as $issue) {
            $code = $issue['code'] ?? null;
            $annotation = $issue['annotations'][0] ?? null;
            if (!is_string($code) || !is_array($annotation)) {
                continue;
            }
            $span = $annotation['span'] ?? [];
            $file = $span['file_id']['name'] ?? null;
            $line = $span['start']['line'] ?? null;
            $message = $issue['message'] ?? null;
            if (is_string($file) && is_int($line) && is_string($message)) {
                $issues[] = $file . ':' . $line . ' ' . $code . ': ' . $message;
            }
        }
        sort($issues, SORT_NATURAL);

        return $issues;
    } finally {
        removeNativeContractsWorkspace($workspace);
    }
}

function removeNativeContractsWorkspace(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $entry) {
        $entryPath = $entry->getPathname();
        if ($entry->isDir() && !$entry->isLink()) {
            rmdir($entryPath);
        } else {
            unlink($entryPath);
        }
    }
    rmdir($path);
}

/** @param list<string> $expected */
function checkNativeContracts(string $label, array $expected, array $actual): void
{
    global $failures;

    sort($expected, SORT_NATURAL);
    sort($actual, SORT_NATURAL);
    if ($actual === $expected) {
        echo "PASSED  {$label}\n";
        return;
    }

    $failures++;
    echo "FAILED  {$label}\nExpected:\n  " . implode("\n  ", $expected) . "\nActual:\n  " . implode("\n  ", $actual) . "\n";
}

checkNativeContracts(
    'native: inheritors and sealed are equivalent inheritance annotations',
    [
        'src/InterfaceRestrictions.php:18 invalid-implement: Class `Fixture\NativeContracts\InterfaceRestrictions\Pending` is not permitted to implement `Fixture\NativeContracts\InterfaceRestrictions\Result`',
        'src/InterfaceRestrictions.php:31 invalid-implement: Class `Fixture\NativeContracts\InterfaceRestrictions\SealedPending` is not permitted to implement `Fixture\NativeContracts\InterfaceRestrictions\SealedResult`',
    ],
    analyzeNativeContracts([
        'src/InterfaceRestrictions.php' => <<<'PHP'
            <?php

            namespace Fixture\NativeContracts\InterfaceRestrictions;

            /** @inheritors Success|Failure */
            interface Result
            {
            }

            final class Success implements Result
            {
            }

            final class Failure implements Result
            {
            }

            final class Pending implements Result
            {
            }

            /** @sealed SealedSuccess */
            interface SealedResult
            {
            }

            final class SealedSuccess implements SealedResult
            {
            }

            final class SealedPending implements SealedResult
            {
            }
            PHP,
    ]),
);

checkNativeContracts(
    'native: abstract exemptions delay validation while permitted ancestors leave branches open',
    [
        'src/OpenNativeBranches.php:39 invalid-implement: Class `Fixture\NativeContracts\OpenNativeBranches\ConcreteAlternative` is not permitted to implement `Fixture\NativeContracts\OpenNativeBranches\OnlyResult`',
        'src/OpenNativeBranches.php:43 invalid-extend: Class `Fixture\NativeContracts\OpenNativeBranches\IndirectAlternative` is not permitted to extend `Fixture\NativeContracts\OpenNativeBranches\AbstractAlternative`',
    ],
    analyzeNativeContracts([
        'src/OpenNativeBranches.php' => <<<'PHP'
            <?php

            namespace Fixture\NativeContracts\OpenNativeBranches;

            /** @inheritors Success|Failure */
            interface Result
            {
            }

            final class Success implements Result
            {
            }

            abstract class Failure implements Result
            {
            }

            final class IndirectFailure extends Failure
            {
            }

            final class RepeatedFailure extends Failure implements Result
            {
            }

            /** @inheritors OnlySuccess */
            interface OnlyResult
            {
            }

            final class OnlySuccess implements OnlyResult
            {
            }

            abstract class AbstractAlternative implements OnlyResult
            {
            }

            final class ConcreteAlternative implements OnlyResult
            {
            }

            final class IndirectAlternative extends AbstractAlternative
            {
            }
            PHP,
    ]),
);

checkNativeContracts(
    'native: class inheritance and trait consumers are restricted',
    [
        'src/ClassAndTraitRestrictions.php:14 invalid-extend: Class `Fixture\NativeContracts\ClassAndTraitRestrictions\OtherService` is not permitted to extend `Fixture\NativeContracts\ClassAndTraitRestrictions\Service`',
        'src/ClassAndTraitRestrictions.php:30 invalid-trait-use: Class `Fixture\NativeContracts\ClassAndTraitRestrictions\Controller` is not permitted to use trait `Fixture\NativeContracts\ClassAndTraitRestrictions\PersistenceHelpers`',
    ],
    analyzeNativeContracts([
        'src/ClassAndTraitRestrictions.php' => <<<'PHP'
            <?php

            namespace Fixture\NativeContracts\ClassAndTraitRestrictions;

            /** @inheritors SpecializedService */
            class Service
            {
            }

            class SpecializedService extends Service
            {
            }

            class OtherService extends Service
            {
            }

            /** @inheritors Entity */
            trait PersistenceHelpers
            {
            }

            class Entity
            {
                use PersistenceHelpers;
            }

            class Controller
            {
                use PersistenceHelpers;
            }
            PHP,
    ]),
);

checkNativeContracts(
    'native: interface-to-interface inheritance is not restricted',
    [
        'src/InterfaceInheritance.php:18 invalid-implement: Class `Fixture\NativeContracts\InterfaceInheritance\Implementation` is not permitted to implement `Fixture\NativeContracts\InterfaceInheritance\UnauthorizedChild`',
    ],
    analyzeNativeContracts([
        'src/InterfaceInheritance.php' => <<<'PHP'
            <?php

            namespace Fixture\NativeContracts\InterfaceInheritance;

            /** @inheritors AllowedChild */
            interface Root
            {
            }

            interface AllowedChild extends Root
            {
            }

            interface UnauthorizedChild extends Root
            {
            }

            final class Implementation implements UnauthorizedChild
            {
            }
            PHP,
    ]),
);

if ($failures > 0) {
    throw new RuntimeException("{$failures} native contract fixture(s) failed");
}

echo "Native contracts corpus passed\n";
