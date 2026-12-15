<?php

declare(strict_types=1);

/**
 * Behaviour corpus for the SQL clock analyzer.
 * Doctrine DBAL is a local API fixture; the package is not installed.
 */

require dirname(__DIR__) . '/vendor/autoload.php';

use Kaly\Mago\KalyExtension;
use Kaly\Mago\Lifecycle\FixtureScopeRule;
use Kaly\Mago\Rule\NoImplicitSqlClockReadRule;
use Kaly\Mago\Rule\SqlClockDialect;

$assertTokens = static function (SqlClockDialect $dialect, string $sql, array $expected, string $label): void {
    $actual = array_column($dialect->scan($sql), 'token');
    if ($actual !== $expected) {
        fwrite(STDERR, "Expected {$label} tokens " . json_encode($expected) . ', got ' . json_encode($actual) . "\n");
        exit(1);
    }
};

$assertTokens(
    SqlClockDialect::postgres(),
    'select now(), clock_timestamp(), current_date',
    ['now()', 'clock_timestamp()', 'current_date'],
    'PostgreSQL',
);
$assertTokens(
    SqlClockDialect::postgres(),
    "select 'now()', now_column, current_timestamp_col, e.now, :now, ?, \$1",
    [],
    'PostgreSQL accepted text',
);
$assertTokens(SqlClockDialect::postgres(), 'select pg_catalog.now(), other.now()', ['now()'], 'PostgreSQL catalog qualification');
$assertTokens(SqlClockDialect::postgres(), '/* outer /* hidden */ now() */ select now()', ['now()'], 'PostgreSQL nested comments');
$assertTokens(SqlClockDialect::postgres(), "select '\\' as escaped, now()", ['now()'], 'PostgreSQL standard string backslash');
$assertTokens(SqlClockDialect::mysql(), "select '\\' as escaped, now()", [], 'MySQL backslash string escape');
$assertTokens(
    SqlClockDialect::mysql(),
    'select NOW(), SYSDATE(), CURDATE(), UTC_TIMESTAMP(), UNIX_TIMESTAMP(), UNIX_TIMESTAMP(1)',
    ['now()', 'sysdate()', 'curdate()', 'utc_timestamp()', 'unix_timestamp()'],
    'MySQL',
);
$assertTokens(SqlClockDialect::mysql(), 'select `current_date`, current_date', ['current_date'], 'MySQL backtick identifier');
$assertTokens(
    SqlClockDialect::sqlite(),
    "select date('now'), strftime('%s', 'now'), current_timestamp",
    ["date('now')", "strftime('now')", 'current_timestamp'],
    'SQLite',
);
$assertTokens(
    SqlClockDialect::sqlite(),
    'select date(), time(), datetime(), julianday(), unixepoch(), strftime()',
    ['date()', 'time()', 'datetime()', 'julianday()', 'unixepoch()'],
    'SQLite empty time arguments',
);
$assertTokens(
    SqlClockDialect::doctrineDql(),
    'select CURRENT_DATE(), CURRENT_TIME(), CURRENT_TIMESTAMP()',
    ['current_date()', 'current_time()', 'current_timestamp()'],
    'DQL',
);

$combined = KalyExtension::create(analyzerPlugins: [
    new FixtureScopeRule(['Fixture\\Shared::build']),
    new NoImplicitSqlClockReadRule(),
]);
if (count($combined->analyzerPlugins) !== 1 || $combined->analyzerPlugins[0]->getDefinition()->identifier !== 'kaly') {
    fwrite(STDERR, "Fixture scope and SQL clock plugins did not compose into one kaly analyzer plugin\n");
    exit(1);
}

$package = dirname(__DIR__);
$mago = $package . '/vendor/bin/mago';
$workspace = sys_get_temp_dir() . '/kaly-mago-sql-clock-' . bin2hex(random_bytes(6));
mkdir($workspace . '/src/allowed-nested', 0700, true);
mkdir($workspace . '/.mago');

$files = [
    'src/dbal.php' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Doctrine\DBAL;

        class Connection
        {
            /** @return list<array<string, mixed>> */
            public function fetchAllAssociative(string $sql, array $params = []): array
            {
                return [];
            }

            /** @return list<array<string, mixed>> */
            public function executeQuery(string $query, array $params = []): array
            {
                return [];
            }

            public function prepare(string $sql): object
            {
                return new \stdClass();
            }

            /** @return list<array<string, mixed>> */
            public function executeWithTag(string $tag, string $sql): array
            {
                return [];
            }

            /** @return list<array<string, mixed>> */
            public function executePair(string $firstSql, string $secondSql): array
            {
                return [];
            }

            /** @return list<array<string, mixed>> */
            public function executeNamed(string $sql, string $query = ''): array
            {
                return [];
            }
        }

        final class TaggedConnection
        {
            /** @return list<array<string, mixed>> */
            public function executeQuery(string $tag, string $sql): array
            {
                return [];
            }
        }

        final class MagicConnection
        {
            /** @param list<mixed> $arguments */
            public function __call(string $name, array $arguments): mixed
            {
                return [];
            }
        }
        PHP,
    'src/dql.php' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Doctrine\ORM;

        interface EntityManagerInterface
        {
            public function createQuery(string $dql): object;
        }

        final class QueryBuilder
        {
            public function where(mixed ...$predicates): self
            {
                return $this;
            }

            public function andWhere(mixed $where): self
            {
                return $this;
            }

            public function orWhere(mixed $where): self
            {
                return $this;
            }

            public function having(mixed $having): self
            {
                return $this;
            }

            public function set(string $key, mixed $value): self
            {
                return $this;
            }

            public function select(mixed ...$select): self
            {
                return $this;
            }

            public function addSelect(mixed ...$select): self
            {
                return $this;
            }

            public function orderBy(string $sort, ?string $order = null): self
            {
                return $this;
            }
        }

        namespace Fixture\Sql;

        use Doctrine\ORM\EntityManagerInterface;
        use Doctrine\ORM\QueryBuilder;

        final class DqlCases
        {
            public function run(EntityManagerInterface $em, QueryBuilder $qb): void
            {
                $em->createQuery('select u from User u where u.createdAt > CURRENT_TIMESTAMP()');
                $qb->where('u.createdAt > CURRENT_TIMESTAMP()', 'u.updatedAt > CURRENT_DATE()');
                $qb->set('u.updatedAt', 'CURRENT_TIMESTAMP()');
                $qb->select('u', 'CURRENT_TIME()');
                $qb->where('u.createdAt > :now');
            }
        }
        PHP,
    'src/cases.php' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Fixture\Sql;

        use Doctrine\DBAL\Connection;
        use Doctrine\DBAL\MagicConnection;
        use Doctrine\DBAL\TaggedConnection;

        final class ProjectConnection extends Connection {}

        final class Statements
        {
            public const string SQL = 'select statement_timestamp()';
        }

        class CaseParent
        {
            public const string PARENT_SQL = 'select now()';
        }

        final class Cases extends CaseParent
        {
            public const string OWN_SQL = 'select localtime';
            public const string PARENT_SQL = 'select 1';

            private string $propertySql = 'select now()';

            public function run(
                Connection $db,
                ProjectConnection $project,
                TaggedConnection $tagged,
                MagicConnection $magic,
                string $parameterSql,
            ): void
            {
                $db->fetchAllAssociative('SELECT * FROM appointment WHERE starts_at > now()');
                $db->executeQuery('SELECT * FROM x WHERE date = CURRENT_DATE');
                $db->executeQuery('SELECT * FROM x WHERE starts_at > CURRENT_TIMESTAMP');
                $db->executeQuery('select current_timestamp(3)');
                $db->executeQuery('update x set updated_at = clock_timestamp()');
                $db->executeQuery('select transaction_timestamp()');
                $db->executeQuery('select statement_timestamp()');
                $db->executeQuery('select timeofday()');
                $db->executeQuery('select localtimestamp');
                $db->executeQuery("select * from x where d > 'now'::timestamptz");
                $db->executeQuery("select timestamp 'today'");
                $db->executeQuery("select CAST('tomorrow' AS date)");
                $db->executeQuery("select CAST('yesterday' AS timestamp)");
                $db->executeQuery(<<<'SQL'
                    select current_date from events
                    SQL);
                $db->executeQuery(<<<SQL
                    select clock_timestamp() from events
                    SQL);
                $x = 'x';
                $db->executeQuery("select {$x} where current_timestamp");
                $db->executeQuery('select ' . 'timeofday()');
                $db->executeQuery('select current_' . 'date');
                $db->executeQuery(sprintf('select %s transaction_timestamp()', 'x'));
                $db->executeQuery(sprintf('select %s', 'now()'));
                $db->executeQuery(implode(' ', ['select', 'now()']));
                $db->executeQuery(implode(['select ', 'now()']));
                $db->executeQuery(implode('', ['prefix' => 'select ', 'clock' => 'now()']));
                $db->executeQuery(Statements::SQL);
                $db->executeQuery(self::OWN_SQL);
                $db->executeQuery(parent::PARENT_SQL);
                $sql = 'select current_time';
                $db->executeQuery($sql);
                $project->executeQuery('select localtimestamp');
                $db->executeQuery(query: 'select current_timestamp(3)');
                $db->fetchAllAssociative(sql: 'select now()');
                $db->executeWithTag('report', 'select current_date');
                $db->executePair('select current_date', 'select clock_timestamp()');
                $db->executeNamed(query: 'select now()', sql: 'select current_date');
                $tagged->executeQuery('select now()', 'select 1');
                $tagged->executeQuery('report', 'select current_time');
                $magic->executeWithTag('report', 'select current_date');
                $db->executeQuery('select now()' . $parameterSql);
                $db->executeQuery("select now(){$parameterSql}");
                $db->executeQuery('select current_date ' . $parameterSql);
                $db->executeQuery("select current_date {$parameterSql}");
                $db->executeQuery("select timestamp 'now' " . $parameterSql);
                $db->executeQuery("select timestamp 'now'" . $parameterSql);
                $db->executeQuery('select current_date' . $parameterSql);
                $db->executeQuery("select current_date{$parameterSql}");
                $db->executeQuery("select current_date{$parameterSql} more");
                $repeatedSql = 'select now()';
                $repeatedSql = 'select current_date';
                $db->executeQuery($repeatedSql);
                $db->executeQuery('created_at timestamptz default current_timestamp');
                $db->executeQuery('created_at timestamptz default pg_catalog.now()');
                $db->executeQuery("created_at timestamptz default 'now'::timestamptz");
                $db->executeQuery("select -- default\npg_catalog.now()");

                $db->executeQuery('select * from x where starts_at > :now');
                $db->executeQuery('select * from x where starts_at > ?');
                $db->executeQuery('select * from x where starts_at > $1');
                $db->executeQuery("select 'now()' as label");
                $db->executeQuery('-- now()
                    /* current_date */
                    select $$now()$$, "now", now_column, current_timestamp_col, e.now from x');
                $db->executeQuery('select * from x where x = ' . "'" . 'now()' . "'");
                $db->executeQuery(sprintf("select '%s'", 'now()'));
                $db->executeQuery(implode('', ["select '", 'now()', "'"]));
                $db->executeQuery(implode('', ['now()' => 'select 1']));
                $db->executeQuery(implode('', ['same' => 'select now()', 'same' => 'select 1']));
                $db->executeQuery(implode('', ['select now()', 0 => 'select 1']));
                $db->executeQuery("select '" . $parameterSql . "now()' ");
                $db->executeQuery("select '{$parameterSql}now()' ");
                $db->executeQuery('select current_' . $parameterSql . 'date');
                $label = 'Il est maintenant: now()';
                $db->executeWithTag('select now()', 'select 1');

                $db->executeQuery($parameterSql);
                $db->executeQuery($this->propertySql);
                $db->executeQuery($this->sqlFromMethod());
                if ($parameterSql === '') {
                    $branchSql = 'select now()';
                } else {
                    $branchSql = 'select current_date';
                }
                $db->executeQuery($branchSql);
                $method = 'executeQuery';
                $db->{$method}('select now()');
                $arguments = ['select now()'];
                $db->executeQuery(...$arguments);
            }

            private function sqlFromMethod(): string
            {
                return 'select now()';
            }
        }
        PHP,
    'src/allowed.php' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Fixture\Sql;

        use Doctrine\DBAL\Connection;

        function allowedFile(Connection $db): void
        {
            $db->executeQuery('select now()');
        }
        PHP,
    'src/allowed-nested/inner.php' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Fixture\Sql;

        use Doctrine\DBAL\Connection;

        function allowedDirectory(Connection $db): void
        {
            $db->executeQuery('select now()');
        }
        PHP,
    'outside.php' => <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Fixture\Sql;

        use Doctrine\DBAL\Connection;

        function outsideSourceRoots(Connection $db): void
        {
            $db->executeQuery('select now()');
        }
        PHP,
];

/**
 * @return list<string>
 */
$collect = static function (string $stdout, string $code, bool $invalid = false): array {
    $report = json_decode($stdout, true);
    if (!is_array($report) || !is_array($report['issues'] ?? null)) {
        throw new RuntimeException("Mago did not return a report:\n{$stdout}");
    }

    $actual = [];
    foreach ($report['issues'] as $issue) {
        if (($issue['code'] ?? null) !== $code) {
            continue;
        }
        $span = $issue['annotations'][0]['span'] ?? null;
        if (!is_array($span)) {
            throw new RuntimeException("A {$code} diagnostic has no location");
        }
        $actual[] = sprintf(
            '%s:%s %s %s: %s',
            $span['file_id']['name'],
            $span['start']['line'],
            $issue['level'],
            $issue['code'],
            $issue['message'],
        );
    }
    sort($actual, SORT_NATURAL);

    return $actual;
};

$runMago = static function () use ($mago, $workspace): array {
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
    if (!in_array($status, [0, 1], true)) {
        throw new RuntimeException("Mago exited with status {$status}:\n{$stdout}\n{$stderr}");
    }

    return [(string) $stdout, (string) $stderr];
};

try {
    foreach ($files as $path => $source) {
        file_put_contents($workspace . '/' . $path, $source);
    }

    $worker = static function (string $rule, bool $architecture = false) use ($package): string {
        return (
            "<?php\nrequire "
            . var_export($package . '/vendor/autoload.php', true)
            . ";\n"
            . "(new Mago\\Sdk\\Worker(Kaly\\Mago\\KalyExtension::create(\n"
            . "    analyzerPlugins: [{$rule}],\n"
            . ($architecture ? "    architecture: true,\n" : '')
            . ")))->run();\n"
        );
    };

    $sqlClockRule =
        "new Kaly\\Mago\\Rule\\NoImplicitSqlClockReadRule(\n"
        . "        sqlSinks: [\n"
        . "            'Doctrine\\\\DBAL\\\\Connection::executeQuery',\n"
        . "            'Doctrine\\\\DBAL\\\\Connection::fetchAllAssociative',\n"
        . "            'Doctrine\\\\DBAL\\\\Connection::prepare',\n"
        . "            'Doctrine\\\\DBAL\\\\Connection::executeWithTag#1',\n"
        . "            'Doctrine\\\\DBAL\\\\Connection::executePair#0',\n"
        . "            'Doctrine\\\\DBAL\\\\Connection::executePair#1',\n"
        . "            'Doctrine\\\\DBAL\\\\Connection::executeNamed',\n"
        . "            'Doctrine\\\\DBAL\\\\TaggedConnection::executeQuery#1',\n"
        . "            'Doctrine\\\\DBAL\\\\MagicConnection::executeWithTag#1',\n"
        . "        ],\n"
        . "        allowedFiles: ['src/allowed.php'],\n"
        . "        allowedDirectories: ['src/allowed-nested'],\n"
        . '    )';
    file_put_contents($workspace . '/.mago/worker.php', $worker($sqlClockRule));
    file_put_contents(
        $workspace . '/mago.toml',
        "[source]\npaths = [\".\"]\nexcludes = [\".mago\", \"vendor\"]\n"
        . "[extension-hosts.kaly]\ncommand = [\"php\", \".mago/worker.php\"]\n",
    );

    [$stdout, $stderr] = $runMago();
    $actual = $collect($stdout, 'kaly/no-implicit-sql-clock-read');

    $line = static function (string $path, string $needle) use ($workspace): int {
        $lines = file($workspace . '/' . $path);
        if ($lines === false) {
            throw new RuntimeException("Unable to read {$path}");
        }
        foreach ($lines as $index => $text) {
            if (str_contains($text, $needle)) {
                return $index + 1;
            }
        }
        throw new RuntimeException("Needle not found in {$path}: {$needle}");
    };
    $expect = static function (int $line, string $token): array {
        return [
            $line,
            "SQL `{$token}` reads the database clock, not the application clock; `now()` and `clock_timestamp()` are distinct database clocks.",
        ];
    };

    $expectedEntries = [
        $expect($line('src/cases.php', 'starts_at > now()'), 'now()'),
        $expect($line('src/cases.php', 'date = CURRENT_DATE'), 'current_date'),
        $expect($line('src/cases.php', 'starts_at > CURRENT_TIMESTAMP'), 'current_timestamp'),
        $expect($line('src/cases.php', "'select current_timestamp(3)'"), 'current_timestamp'),
        $expect($line('src/cases.php', 'clock_timestamp()\''), 'clock_timestamp()'),
        $expect($line('src/cases.php', 'transaction_timestamp()\''), 'transaction_timestamp()'),
        $expect($line('src/cases.php', "executeQuery('select statement_timestamp()')"), 'statement_timestamp()'),
        $expect($line('src/cases.php', "'select timeofday()'"), 'timeofday()'),
        $expect($line('src/cases.php', "'select localtimestamp'"), 'localtimestamp'),
        $expect($line('src/cases.php', "'now'::timestamptz"), "'now'"),
        $expect($line('src/cases.php', "timestamp 'today'"), "'today'"),
        $expect($line('src/cases.php', "CAST('tomorrow' AS date)"), "'tomorrow'"),
        $expect($line('src/cases.php', "CAST('yesterday' AS timestamp)"), "'yesterday'"),
        $expect($line('src/cases.php', "executeQuery(<<<'SQL'"), 'current_date'),
        $expect($line('src/cases.php', 'executeQuery(<<<SQL'), 'clock_timestamp()'),
        $expect($line('src/cases.php', '"select {$x} where current_timestamp"'), 'current_timestamp'),
        $expect($line('src/cases.php', "'select ' . 'timeofday()'"), 'timeofday()'),
        $expect($line('src/cases.php', "'select current_' . 'date'"), 'current_date'),
        $expect($line('src/cases.php', 'sprintf'), 'transaction_timestamp()'),
        $expect($line('src/cases.php', "sprintf('select %s', 'now()'"), 'now()'),
        $expect($line('src/cases.php', 'implode'), 'now()'),
        $expect($line('src/cases.php', 'implode(['), 'now()'),
        $expect($line('src/cases.php', "'prefix' =>"), 'now()'),
        $expect($line('src/cases.php', 'Statements::SQL'), 'statement_timestamp()'),
        $expect($line('src/cases.php', 'self::OWN_SQL'), 'localtime'),
        $expect($line('src/cases.php', 'parent::PARENT_SQL'), 'now()'),
        $expect($line('src/cases.php', '$db->executeQuery($sql)'), 'current_time'),
        $expect($line('src/cases.php', '$project->executeQuery'), 'localtimestamp'),
        $expect($line('src/cases.php', "query: 'select current_timestamp(3)'"), 'current_timestamp'),
        $expect($line('src/cases.php', "sql: 'select now()'"), 'now()'),
        $expect($line('src/cases.php', "executeWithTag('report'"), 'current_date'),
        $expect($line('src/cases.php', 'executePair'), 'current_date'),
        $expect($line('src/cases.php', 'executePair'), 'clock_timestamp()'),
        $expect($line('src/cases.php', 'executeNamed'), 'current_date'),
        $expect($line('src/cases.php', "'report', 'select current_time'"), 'current_time'),
        $expect($line('src/cases.php', '$magic->executeWithTag'), 'current_date'),
        $expect($line('src/cases.php', '. $parameterSql);'), 'now()'),
        $expect($line('src/cases.php', '"select now(){$parameterSql}"'), 'now()'),
        $expect($line('src/cases.php', "'select current_date ' ."), 'current_date'),
        $expect($line('src/cases.php', '"select current_date {$parameterSql}"'), 'current_date'),
        $expect($line('src/cases.php', "\"select timestamp 'now' \" ."), "'now'"),
        $expect($line('src/cases.php', '$db->executeQuery($repeatedSql)'), 'current_date'),
        $expect($line('src/cases.php', 'default current_timestamp'), 'current_timestamp'),
        $expect($line('src/cases.php', 'default pg_catalog.now()'), 'now()'),
        $expect($line('src/cases.php', "default 'now'::timestamptz"), "'now'"),
        $expect($line('src/cases.php', '"select -- default'), 'now()'),
    ];

    $expected = [];
    foreach ($expectedEntries as [$expectedLine, $message]) {
        $expected[] = "src/cases.php:{$expectedLine} Warning kaly/no-implicit-sql-clock-read: {$message}";
    }
    sort($expected, SORT_NATURAL);

    if ($actual !== $expected) {
        fwrite(
            STDERR,
            "Expected:\n  "
            . implode("\n  ", $expected)
            . "\nActual:\n  "
            . implode("\n  ", $actual)
            . "\n\nRaw report:\n{$stdout}\n{$stderr}\n",
        );
        exit(1);
    }

    $allowDefaultsRule = str_replace(
        "        allowedDirectories: ['src/allowed-nested'],\n",
        "        allowedDirectories: ['src/allowed-nested'],\n        allowColumnDefaults: true,\n",
        $sqlClockRule,
    );
    file_put_contents($workspace . '/.mago/worker.php', $worker($allowDefaultsRule));
    [$allowDefaultsStdout, $allowDefaultsStderr] = $runMago();
    $allowDefaultsActual = $collect($allowDefaultsStdout, 'kaly/no-implicit-sql-clock-read');
    $defaultDiagnosticPrefixes = [
        'src/cases.php:' . $line('src/cases.php', 'default current_timestamp') . ' Warning',
        'src/cases.php:' . $line('src/cases.php', 'default pg_catalog.now()') . ' Warning',
        'src/cases.php:' . $line('src/cases.php', "default 'now'::timestamptz") . ' Warning',
    ];
    $allowDefaultsExpected = array_values(array_filter($expected, static function (string $diagnostic) use (
        $defaultDiagnosticPrefixes,
    ): bool {
        foreach ($defaultDiagnosticPrefixes as $prefix) {
            if (str_starts_with($diagnostic, $prefix)) {
                return false;
            }
        }

        return true;
    }));
    if ($allowDefaultsActual !== $allowDefaultsExpected) {
        fwrite(
            STDERR,
            "Expected allowColumnDefaults diagnostics:\n  "
            . implode("\n  ", $allowDefaultsExpected)
            . "\nActual:\n  "
            . implode("\n  ", $allowDefaultsActual)
            . "\n\nRaw report:\n{$allowDefaultsStdout}\n{$allowDefaultsStderr}\n",
        );
        exit(1);
    }

    $invalidWorker =
        "new Kaly\\Mago\\Rule\\NoImplicitSqlClockReadRule(sqlSinks: [\n"
        . "        'Fixture\\\\MissingConnection::executeQuery',\n"
        . "        'Doctrine\\\\DBAL\\\\Connection::missing',\n"
        . "        'Doctrine\\\\DBAL\\\\Connection::executeQuery#9',\n"
        . '    ])';
    $invalidExpected = [
        'src/cases.php:1 Error kaly/invalid-sql-clock-sink: SQL clock sink `Doctrine\DBAL\Connection::executeQuery#9` names argument index 9, but the method has no such parameter.',
        'src/cases.php:1 Error kaly/invalid-sql-clock-sink: SQL clock sink `Doctrine\DBAL\Connection::missing#0` names an unknown method.',
        'src/cases.php:1 Error kaly/invalid-sql-clock-sink: SQL clock sink `Fixture\MissingConnection::executeQuery#0` names an unknown class-like.',
    ];
    sort($invalidExpected, SORT_NATURAL);

    foreach ([false, true] as $architecture) {
        file_put_contents($workspace . '/.mago/worker.php', $worker($invalidWorker, $architecture));
        [$invalidStdout, $invalidStderr] = $runMago();
        $invalidActual = $collect($invalidStdout, 'kaly/invalid-sql-clock-sink', true);
        if ($invalidActual !== $invalidExpected) {
            fwrite(
                STDERR,
                "Expected invalid-sink diagnostics:\n  "
                . implode("\n  ", $invalidExpected)
                . "\nActual:\n  "
                . implode("\n  ", $invalidActual)
                . "\n\nRaw report:\n{$invalidStdout}\n{$invalidStderr}\n",
            );
            exit(1);
        }
    }

    $dqlWorker =
        "new Kaly\\Mago\\Rule\\NoImplicitSqlClockReadRule(\n"
        . "        sqlSinks: Kaly\\Mago\\Rule\\NoImplicitSqlClockReadRule::DOCTRINE_DQL_SINKS,\n"
        . "        dialect: Kaly\\Mago\\Rule\\SqlClockDialect::doctrineDql(),\n"
        . '    )';
    file_put_contents($workspace . '/.mago/worker.php', $worker($dqlWorker));
    [$dqlStdout, $dqlStderr] = $runMago();
    $dqlActual = $collect($dqlStdout, 'kaly/no-implicit-sql-clock-read');
    $dqlExpectedEntries = [
        $expect($line('src/dql.php', '$em->createQuery'), 'current_timestamp()'),
        $expect($line('src/dql.php', '$qb->where'), 'current_timestamp()'),
        $expect($line('src/dql.php', '$qb->where'), 'current_date()'),
        $expect($line('src/dql.php', '$qb->set'), 'current_timestamp()'),
        $expect($line('src/dql.php', '$qb->select'), 'current_time()'),
    ];
    $dqlExpected = [];
    foreach ($dqlExpectedEntries as [$expectedLine, $message]) {
        $dqlExpected[] = "src/dql.php:{$expectedLine} Warning kaly/no-implicit-sql-clock-read: {$message}";
    }
    sort($dqlExpected, SORT_NATURAL);
    if ($dqlActual !== $dqlExpected) {
        fwrite(
            STDERR,
            "Expected DQL diagnostics:\n  "
            . implode("\n  ", $dqlExpected)
            . "\nActual:\n  "
            . implode("\n  ", $dqlActual)
            . "\n\nRaw report:\n{$dqlStdout}\n{$dqlStderr}\n",
        );
        exit(1);
    }

    echo "PASSED  sql-clock analyzer corpus\n";
} finally {
    if (is_dir($workspace)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($workspace, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $pathname = $entry->getPathname();
            $entry->isDir() && !$entry->isLink() ? rmdir($pathname) : unlink($pathname);
        }
        rmdir($workspace);
    }
}
