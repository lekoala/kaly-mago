<?php

declare(strict_types=1);

/**
 * Behaviour corpus for the offline historical lookup command.
 */

$package = dirname(__DIR__);
$fixture = $package . '/tests/fixtures/why/project';
$failures = 0;

/** @return array{status: int, output: string, error: string} */
function why(array $arguments, string $workspace): array
{
    global $package;

    $command = array_merge([PHP_BINARY, $package . '/bin/kaly-mago', 'why'], $arguments, ['--path=' . $workspace]);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if ($process === false) {
        throw new RuntimeException('Unable to start the why command');
    }
    $output = (string) stream_get_contents($pipes[1]);
    $error = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);

    return ['status' => $status, 'output' => $output, 'error' => $error];
}

function checkWhy(string $name, bool $condition, string $detail = ''): void
{
    global $failures;

    if ($condition) {
        echo "PASSED  {$name}\n";

        return;
    }
    ++$failures;
    echo "FAILED  {$name}\n{$detail}\n";
}

/** @param list<string> $command */
function runCommand(array $command): void
{
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if ($process === false) {
        throw new RuntimeException('Unable to start ' . implode(' ', $command));
    }
    $output = (string) stream_get_contents($pipes[1]);
    $error = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (proc_close($process) !== 0) {
        throw new RuntimeException(implode(' ', $command) . " failed\n" . $output . $error);
    }
}

function removeTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    $entries = scandir($path);
    if ($entries === false) {
        return;
    }
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $child = $path . '/' . $entry;
        if (is_dir($child) && !is_link($child)) {
            removeTree($child);
        } else {
            unlink($child);
        }
    }
    rmdir($path);
}

/** @return array{root: string, record: string} */
function createGitArchiveFixture(): array
{
    $root = sys_get_temp_dir() . '/kaly-why-' . bin2hex(random_bytes(6));
    mkdir($root . '/issues', 0777, true);
    $record = "# GH-127\n\nGit archive **body**.\n";
    file_put_contents($root . '/issues/GH-127.md', $record);
    runCommand(['git', '-C', $root, 'init', '-q']);
    runCommand(['git', '-C', $root, 'add', 'issues/GH-127.md']);
    runCommand([
        'git',
        '-C',
        $root,
        '-c',
        'user.name=Kaly Tests',
        '-c',
        'user.email=kaly-tests@example.com',
        'commit',
        '-qm',
        'Archive issues',
    ]);
    runCommand(['git', '-C', $root, 'update-ref', 'refs/remotes/origin/archive/tracker', 'HEAD']);
    unlink($root . '/issues/GH-127.md');
    mkdir($root . '/issues/GH-127.md');
    file_put_contents($root . '/issues/GH-127.md/.keep', '');
    runCommand(['git', '-C', $root, 'add', '-A', 'issues']);
    runCommand([
        'git',
        '-C',
        $root,
        '-c',
        'user.name=Kaly Tests',
        '-c',
        'user.email=kaly-tests@example.com',
        'commit',
        '-qm',
        'Malformed record',
    ]);
    runCommand(['git', '-C', $root, 'update-ref', 'refs/remotes/origin/archive/malformed', 'HEAD']);
    removeTree($root . '/issues');
    file_put_contents($root . '/issues', "not a directory\n");
    runCommand(['git', '-C', $root, 'add', '-A', 'issues']);
    runCommand([
        'git',
        '-C',
        $root,
        '-c',
        'user.name=Kaly Tests',
        '-c',
        'user.email=kaly-tests@example.com',
        'commit',
        '-qm',
        'Malformed archive directory',
    ]);
    runCommand(['git', '-C', $root, 'update-ref', 'refs/remotes/origin/archive/file-directory', 'HEAD']);
    mkdir($root . '/app');

    return ['root' => $root, 'record' => $record];
}

$record = (string) file_get_contents($fixture . '/archive/issues/GH-127.md');

$explicit = why(['GH-127', '--archive=archive/issues'], $fixture);
checkWhy(
    'local directory archives return the original Markdown record',
    $explicit['status'] === 0 && $explicit['output'] === $record && $explicit['error'] === '',
    $explicit['output'] . $explicit['error'],
);

$configured = why(['GH-127'], $fixture);
checkWhy(
    'configured project archives can be used without repeating --archive',
    $configured['status'] === 0 && $configured['output'] === $record && $configured['error'] === '',
    $configured['output'] . $configured['error'],
);

$missing = why(['GH-128', '--archive=archive/issues'], $fixture);
checkWhy(
    'missing local records are distinguished from archive failures',
    $missing['status'] === 1 && $missing['output'] === '' && str_contains($missing['error'], 'No archived record for GH-128'),
    $missing['output'] . $missing['error'],
);

$invalid = why(['gh-127', '--archive=archive/issues'], $fixture);
checkWhy(
    'identifiers are validated before archive access',
    $invalid['status'] === 2 && $invalid['output'] === '' && str_contains($invalid['error'], 'Invalid historical reference'),
    $invalid['output'] . $invalid['error'],
);

$malformed = why(['GH-127', '--archive=bad:'], $fixture);
checkWhy(
    'malformed archive references are rejected',
    $malformed['status'] === 2 && str_contains($malformed['error'], 'Invalid archive'),
    $malformed['output'] . $malformed['error'],
);

$missingArchive = why(['GH-127', '--archive=missing'], $fixture);
checkWhy(
    'missing local archive directories are archive failures',
    $missingArchive['status'] === 2 && str_contains($missingArchive['error'], 'Archive directory was not found'),
    $missingArchive['output'] . $missingArchive['error'],
);

$windowsArchive = why(['GH-127', '--archive=C:/definitely-missing-archive'], $fixture);
checkWhy(
    'absolute Windows directories are recognized before Git archive syntax',
    $windowsArchive['status'] === 2
    && str_contains($windowsArchive['error'], 'Archive directory was not found')
    && !str_contains($windowsArchive['error'], 'Invalid archive'),
    $windowsArchive['output'] . $windowsArchive['error'],
);

$windowsBackslashArchive = why(['GH-127', '--archive=C:\definitely-missing-archive'], $fixture);
checkWhy(
    'backslash Windows directories are recognized before Git archive syntax',
    $windowsBackslashArchive['status'] === 2
    && str_contains($windowsBackslashArchive['error'], 'Archive directory was not found')
    && !str_contains($windowsBackslashArchive['error'], 'Invalid archive'),
    $windowsBackslashArchive['output'] . $windowsBackslashArchive['error'],
);

mkdir($fixture . '/archive/issues/GH-129.md');
try {
    $malformedLocal = why(['GH-129', '--archive=archive/issues'], $fixture);
    checkWhy(
        'non-file local records are archive failures rather than missing records',
        $malformedLocal['status'] === 2 && str_contains($malformedLocal['error'], 'is not a file'),
        $malformedLocal['output'] . $malformedLocal['error'],
    );
} finally {
    rmdir($fixture . '/archive/issues/GH-129.md');
}

$git = createGitArchiveFixture();
try {
    $gitRecord = why(['GH-127', '--archive=origin/archive/tracker:issues'], $git['root']);
    checkWhy(
        'dedicated Git archive refs return the original Markdown record',
        $gitRecord['status'] === 0 && $gitRecord['output'] === $git['record'] && $gitRecord['error'] === '',
        $gitRecord['output'] . $gitRecord['error'],
    );

    $gitRecordFromSubdirectory = why(['GH-127', '--archive=origin/archive/tracker:issues'], $git['root'] . '/app');
    checkWhy(
        'Git archive paths are repository-root-relative from project subdirectories',
        $gitRecordFromSubdirectory['status'] === 0
        && $gitRecordFromSubdirectory['output'] === $git['record']
        && $gitRecordFromSubdirectory['error'] === '',
        $gitRecordFromSubdirectory['output'] . $gitRecordFromSubdirectory['error'],
    );

    $missingGitDirectory = why(['GH-127', '--archive=origin/archive/tracker:missing'], $git['root']);
    checkWhy(
        'missing Git archive directories are archive failures rather than missing records',
        $missingGitDirectory['status'] === 2 && str_contains($missingGitDirectory['error'], 'Archive directory `missing` was not found'),
        $missingGitDirectory['output'] . $missingGitDirectory['error'],
    );

    $malformedGitDirectory = why(['GH-127', '--archive=origin/archive/file-directory:issues'], $git['root']);
    checkWhy(
        'malformed Git archive directories are archive failures rather than missing records',
        $malformedGitDirectory['status'] === 2 && str_contains($malformedGitDirectory['error'], 'is not a directory'),
        $malformedGitDirectory['output'] . $malformedGitDirectory['error'],
    );

    $gitMissing = why(['GH-128', '--archive=origin/archive/tracker:issues'], $git['root']);
    checkWhy(
        'missing Git records are distinguished from archive failures',
        $gitMissing['status'] === 1 && $gitMissing['output'] === '' && str_contains($gitMissing['error'], 'No archived record for GH-128'),
        $gitMissing['output'] . $gitMissing['error'],
    );

    $malformedRecord = why(['GH-127', '--archive=origin/archive/malformed:issues'], $git['root']);
    checkWhy(
        'non-file Git records are archive failures rather than missing records',
        $malformedRecord['status'] === 2 && str_contains($malformedRecord['error'], 'is not a file'),
        $malformedRecord['output'] . $malformedRecord['error'],
    );

    $unknownRef = why(['GH-127', '--archive=origin/archive/missing:issues'], $git['root']);
    checkWhy(
        'unavailable Git archive refs are not reported as missing records',
        $unknownRef['status'] === 2 && str_contains($unknownRef['error'], 'Archive ref `origin/archive/missing` is unavailable'),
        $unknownRef['output'] . $unknownRef['error'],
    );
} finally {
    removeTree($git['root']);
}

$nonGit = why(['GH-127', '--archive=origin/archive/tracker:issues'], $fixture);
checkWhy(
    'Git usage outside a repository is an archive failure rather than a missing record',
    $nonGit['status'] === 2 && str_contains($nonGit['error'], 'Archive ref `origin/archive/tracker` is unavailable'),
    $nonGit['output'] . $nonGit['error'],
);

$usage = why([], $fixture);
checkWhy(
    'why requires an explicit identifier and archive',
    $usage['status'] === 2 && str_contains($usage['error'], 'kaly-mago why ID'),
    $usage['output'] . $usage['error'],
);

if ($failures > 0) {
    throw new RuntimeException($failures . ' why corpus assertion(s) failed');
}

echo "Why corpus passed\n";
