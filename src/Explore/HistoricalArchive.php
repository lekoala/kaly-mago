<?php

declare(strict_types=1);

namespace Kaly\Mago\Explore;

/**
 * @internal
 * @experimental
 *
 * @mago-expect lint:cyclomatic-complexity — explicit validation and missing-record/archive-failure classification stay visible in one small lookup implementation.
 * @mago-expect lint:kan-defect — the score follows those validation branches, not a runtime business workflow.
 */
final class HistoricalArchive
{
    public function __construct(
        private readonly string $root,
    ) {}

    /**
     * @return array{status: int, output: string, error: string}
     */
    public function read(string $identifier, string $archive): array
    {
        if (preg_match('/^[A-Z][A-Z0-9]*-[0-9]+$/D', $identifier) !== 1) {
            return $this->errorResult(2, 'Invalid historical reference `' . $identifier . '`. Expected PREFIX-123.');
        }

        if (str_contains($archive, ':')) {
            if (!preg_match('~^([A-Za-z0-9_.][A-Za-z0-9_./-]*):([A-Za-z0-9_.][A-Za-z0-9_./-]*)$~D', $archive, $match)) {
                return $this->errorResult(2, 'Invalid archive `' . $archive . '`. Expected DIRECTORY or REF:DIRECTORY.');
            }
            if (!$this->validGitName($match[1]) || !$this->validGitPath($match[2])) {
                return $this->errorResult(2, 'Invalid archive `' . $archive . '`. Expected DIRECTORY or REF:DIRECTORY.');
            }

            return $this->readGitRecord($identifier, $match[1], $match[2]);
        }

        return $this->readLocalRecord($identifier, $archive);
    }

    /**
     * @return array{status: int, output: string, error: string}
     */
    private function readLocalRecord(string $identifier, string $archive): array
    {
        $directory = str_starts_with($archive, '/') ? $archive : $this->root . '/' . $archive;
        $realDirectory = realpath($directory);
        if ($realDirectory === false || !is_dir($realDirectory)) {
            return $this->errorResult(2, 'Archive directory was not found: ' . $archive);
        }

        $file = $realDirectory . '/' . $identifier . '.md';
        if (!file_exists($file)) {
            return $this->errorResult(1, 'No archived record for ' . $identifier . ' in ' . $archive . '.');
        }
        if (!is_file($file)) {
            return $this->errorResult(2, 'Archived record for ' . $identifier . ' in ' . $archive . ' is not a file.');
        }
        $record = file_get_contents($file);
        if ($record === false) {
            return $this->errorResult(2, 'Unable to read archived record for ' . $identifier . ' in ' . $archive . '.');
        }

        return ['status' => 0, 'output' => $record, 'error' => ''];
    }

    /**
     * @return array{status: int, output: string, error: string}
     */
    private function readGitRecord(string $identifier, string $ref, string $directory): array
    {
        $refCheck = $this->git(['cat-file', '-e', $ref . '^{commit}']);
        if ($refCheck['status'] !== 0) {
            return $this->errorResult(2, 'Archive ref `' . $ref . '` is unavailable: ' . $this->gitError($refCheck));
        }

        $recordPath = $directory . '/' . $identifier . '.md';
        $tree = $this->git(['ls-tree', '-z', $ref, '--', $recordPath]);
        if ($tree['status'] !== 0) {
            return $this->errorResult(2, 'Archive lookup failed: ' . $this->gitError($tree));
        }
        if ($tree['output'] === '') {
            return $this->errorResult(1, 'No archived record for ' . $identifier . ' at ' . $ref . ':' . $recordPath . '.');
        }
        if (!preg_match('/^([0-7]{6}) ([a-z]+) ([0-9a-f]{40,64})\t/', $tree['output'], $entry)) {
            return $this->errorResult(2, 'Archive lookup failed: unexpected git ls-tree output.');
        }
        if ($entry[2] !== 'blob' || !in_array($entry[1], ['100644', '100755'], true)) {
            return $this->errorResult(2, 'Archived record for ' . $identifier . ' at ' . $ref . ':' . $recordPath . ' is not a file.');
        }

        $record = $this->git(['cat-file', 'blob', $entry[3]]);
        if ($record['status'] !== 0) {
            return $this->errorResult(2, 'Archive lookup failed: ' . $this->gitError($record));
        }

        return ['status' => 0, 'output' => $record['output'], 'error' => ''];
    }

    /**
     * @param list<string> $arguments
     * @return array{status: int, output: string, error: string}
     */
    private function git(array $arguments): array
    {
        $process = proc_open(
            array_merge(['git', '--no-lazy-fetch'], $arguments),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        if (!is_resource($process)) {
            return ['status' => 127, 'output' => '', 'error' => 'unable to start git'];
        }
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        return [
            'status' => $status,
            'output' => $output === false ? '' : $output,
            'error' => $error === false ? '' : $error,
        ];
    }

    /** @param array{status: int, output: string, error: string} $result */
    private function gitError(array $result): string
    {
        $error = trim($result['error']);
        if ($error === '') {
            return 'git exited with status ' . $result['status'];
        }
        $line = strtok($error, "\n");

        return $line === false ? $error : $line;
    }

    private function validGitName(string $name): bool
    {
        return !str_contains($name, '..') && !str_starts_with($name, '/') && !str_ends_with($name, '/') && !str_contains($name, '//');
    }

    private function validGitPath(string $path): bool
    {
        if (!$this->validGitName($path)) {
            return false;
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{status: int, output: string, error: string}
     */
    private function errorResult(int $status, string $error): array
    {
        return ['status' => $status, 'output' => '', 'error' => $error . "\n"];
    }
}
