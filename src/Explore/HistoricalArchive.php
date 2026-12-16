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

        if (!$this->isAbsoluteLocalPath($archive) && str_contains($archive, ':')) {
            if (!preg_match('~^([A-Za-z0-9_.][A-Za-z0-9_./-]*):([A-Za-z0-9_.][A-Za-z0-9_./-]*)$~D', $archive, $match)) {
                return $this->errorResult(2, 'Invalid archive `' . $archive . '`. Expected DIRECTORY or REF:DIRECTORY.');
            }
            if (!$this->validGitPath($match[1]) || !$this->validGitPath($match[2])) {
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
        $directory = $this->isAbsoluteLocalPath($archive) ? $archive : $this->root . '/' . $archive;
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

        $archiveDirectory = $this->gitTreeEntry($ref, $directory, 'tree');
        if ($archiveDirectory['failure'] !== null) {
            return $this->errorResult(2, $archiveDirectory['failure']);
        }
        $directoryEntry = $archiveDirectory['entry'];
        if ($directoryEntry === null) {
            return $this->errorResult(2, 'Archive directory `' . $directory . '` was not found at ' . $ref . '.');
        }
        $recordPath = $directory . '/' . $identifier . '.md';
        $tree = $this->gitTreeEntry($ref, $recordPath, 'blob');
        if ($tree['failure'] !== null) {
            return $this->errorResult(2, $tree['failure']);
        }
        $entry = $tree['entry'];
        if ($entry === null) {
            return $this->errorResult(1, 'No archived record for ' . $identifier . ' at ' . $ref . ':' . $recordPath . '.');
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

    /**
     * @return array{failure: string|null, entry: list<string>|null}
     */
    private function gitTreeEntry(string $ref, string $path, string $type): array
    {
        $result = $this->git(['ls-tree', '--full-tree', '-z', $ref, '--', $path]);
        if ($result['status'] !== 0) {
            return ['failure' => 'Archive lookup failed: ' . $this->gitError($result), 'entry' => null];
        }
        if ($result['output'] === '') {
            return ['failure' => null, 'entry' => null];
        }
        if (!preg_match('/^([0-7]{6}) ([a-z]+) ([0-9a-f]{40,64})\t/', $result['output'], $entry)) {
            return ['failure' => 'Archive lookup failed: unexpected git ls-tree output.', 'entry' => null];
        }
        if ($type === 'tree' && $entry[2] !== 'tree') {
            return ['failure' => 'Archive directory `' . $path . '` at ' . $ref . ' is not a directory.', 'entry' => null];
        }
        if ($type === 'blob' && ($entry[2] !== 'blob' || !in_array($entry[1], ['100644', '100755'], true))) {
            return ['failure' => 'Archived record at ' . $ref . ':' . $path . ' is not a file.', 'entry' => null];
        }

        return ['failure' => null, 'entry' => $entry];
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

    private function isAbsoluteLocalPath(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\\\') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }

    private function validGitPath(string $path): bool
    {
        if (str_contains($path, '..') || str_starts_with($path, '/') || str_ends_with($path, '/') || str_contains($path, '//')) {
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
