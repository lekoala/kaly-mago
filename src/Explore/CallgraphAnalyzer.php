<?php

declare(strict_types=1);

namespace Kaly\Mago\Explore;

/**
 * Optional Callgraph process bridge for the experimental explorer.
 *
 * @internal
 * @experimental
 *
 * @mago-expect lint:cyclomatic-complexity — subprocess lifecycle, timeout and output-budget branches stay explicit in the experimental bridge.
 * @mago-expect lint:kan-defect — those process-control branches dominate the small optional integration surface.
 */
final class CallgraphAnalyzer
{
    private const TIMEOUT_SECONDS = 10.0;
    private const OUTPUT_LIMIT_BYTES = 8 * 1024 * 1024;

    private readonly string $root;
    private readonly ?string $executable;

    public function __construct(string $root, ?string $executable = null)
    {
        $this->root = $root;
        $this->executable = $executable ?? self::detectExecutable();
    }

    public static function detectExecutable(): ?string
    {
        $configured = getenv('KALY_MAGO_CALLGRAPH');
        if (is_string($configured) && $configured !== '') {
            $configuredPath = realpath($configured);

            return is_string($configuredPath) && is_file($configuredPath) && is_executable($configuredPath) ? $configuredPath : null;
        }

        $path = getenv('PATH');
        if (!is_string($path) || $path === '') {
            return null;
        }
        $extensions = PHP_OS_FAMILY === 'Windows' ? ['.exe', '.bat', '.cmd', ''] : [''];
        foreach (explode(PATH_SEPARATOR, $path) as $directory) {
            if ($directory === '') {
                continue;
            }
            foreach ($extensions as $extension) {
                $candidate = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'callgraph' . $extension;
                if (is_file($candidate) && is_executable($candidate)) {
                    $candidatePath = realpath($candidate);

                    return is_string($candidatePath) ? $candidatePath : $candidate;
                }
            }
        }

        return null;
    }

    /**
     * Runs one project-wide Callgraph analysis and indexes its structured JSONL rows.
     *
     * @return array{
     *     available: bool,
     *     error: string|null,
     *     elapsed: float,
     *     files: int,
     *     truncated: bool,
     *     rows: list<array<string, mixed>>
     * }
     */
    public function analyzeProject(): array
    {
        if ($this->executable === null) {
            return $this->unavailable('Callgraph executable was not found in PATH; install it separately or set KALY_MAGO_CALLGRAPH.');
        }

        $environment = [
            'PATH' => self::environmentValue('PATH'),
            'HOME' => self::environmentValue('HOME'),
            'CALLGRAPH_UPDATE_CHECK' => '0',
            'CALLGRAPH_STATS' => '0',
            'CI' => '1',
        ];
        $process = proc_open(
            [$this->executable, '--json', '--lang', 'php', '--no-cache', '.'],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
            $this->root,
            $environment,
        );
        if ($process === false) {
            return $this->unavailable('Unable to start the Callgraph executable.');
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $started = microtime(true);
        $stdout = '';
        $stderr = '';
        $truncated = false;
        $timedOut = false;
        $exitCode = null;

        while (true) {
            $stdout .= (string) stream_get_contents($pipes[1], 262_144);
            $stderr .= (string) stream_get_contents($pipes[2], 65_536);
            if (strlen($stdout) > self::OUTPUT_LIMIT_BYTES) {
                $truncated = true;
                proc_terminate($process, 9);
                break;
            }
            $status = proc_get_status($process);
            if (!$status['running']) {
                $exitCode = is_int($status['exitcode']) ? $status['exitcode'] : null;
                break;
            }
            if ((microtime(true) - $started) > self::TIMEOUT_SECONDS) {
                $timedOut = true;
                proc_terminate($process, 9);
                break;
            }
            usleep(1_000);
        }

        usleep(20_000);
        $drainDeadline = microtime(true) + 0.5;
        do {
            $stdoutChunk = (string) stream_get_contents($pipes[1], 262_144);
            $stderrChunk = (string) stream_get_contents($pipes[2], 65_536);
            $stdout .= $stdoutChunk;
            $stderr .= $stderrChunk;
            if ($stdoutChunk === '' && $stderrChunk === '') {
                usleep(1_000);
            }
        } while ((!feof($pipes[1]) || !feof($pipes[2])) && microtime(true) < $drainDeadline);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (strlen($stdout) > self::OUTPUT_LIMIT_BYTES) {
            $truncated = true;
        }
        $closeCode = proc_close($process);
        $elapsed = microtime(true) - $started;
        if ($exitCode === null) {
            $exitCode = $closeCode;
        }

        if ($timedOut) {
            return $this->unavailable('Callgraph exceeded the ' . (int) self::TIMEOUT_SECONDS . '-second budget.', $elapsed, $truncated);
        }
        if ($truncated) {
            return $this->unavailable('Callgraph exceeded the 8 MiB structured-output budget.', $elapsed, true);
        }
        if ($exitCode !== 0) {
            $detail = trim($stderr) !== '' ? trim($stderr) : 'exit code ' . $exitCode;

            return $this->unavailable('Callgraph failed: ' . $detail, $elapsed, $truncated);
        }

        $rows = [];
        $outputLines = preg_split('/\r?\n/', trim($stdout));
        foreach ($outputLines === false ? [] : $outputLines as $line) {
            if ($line === '') {
                continue;
            }
            $decoded = json_decode($line, true);
            if (!is_array($decoded)) {
                return $this->unavailable('Callgraph returned non-JSONL output.', $elapsed, $truncated);
            }
            $methods = [];
            foreach ($decoded['methods'] ?? [] as $method) {
                if (!is_array($method)) {
                    continue;
                }
                $methods[] = [
                    'container' => $method['container'] ?? null,
                    'name' => $method['name'] ?? null,
                ];
            }
            $calls = [];
            foreach ($decoded['calls'] ?? [] as $call) {
                if (!is_array($call)) {
                    continue;
                }
                $calls[] = [
                    'container' => $call['container'] ?? null,
                    'caller' => $call['caller'] ?? null,
                    'line' => $call['line'] ?? null,
                    'type' => $call['type'] ?? null,
                    'target' => $call['target'] ?? null,
                    'resolved' => $call['resolved'] ?? null,
                    'on' => $call['on'] ?? null,
                ];
            }
            $rows[] = [
                'file' => $decoded['file'] ?? null,
                'namespace' => $decoded['namespace'] ?? null,
                'methods' => $methods,
                'calls' => $calls,
            ];
        }

        return [
            'available' => true,
            'error' => null,
            'elapsed' => $elapsed,
            'files' => count($rows),
            'truncated' => $truncated,
            'rows' => $rows,
        ];
    }

    private static function environmentValue(string $name): string
    {
        $value = getenv($name);

        return is_string($value) ? $value : '';
    }

    /**
     * @return array{
     *     available: bool,
     *     error: string|null,
     *     elapsed: float,
     *     files: int,
     *     truncated: bool,
     *     rows: list<array<string, mixed>>
     * }
     */
    private function unavailable(string $error, float $elapsed = 0.0, bool $truncated = false): array
    {
        return [
            'available' => false,
            'error' => $error,
            'elapsed' => $elapsed,
            'files' => 0,
            'truncated' => $truncated,
            'rows' => [],
        ];
    }
}
