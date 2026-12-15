# SQL clock analysis

`Kaly\Mago\Rule\NoImplicitSqlClockReadRule` is an opt-in analyzer plugin for
applications that inject their clock. It reports diagnostic
`kaly/no-implicit-sql-clock-read` when statically visible SQL passed to a
configured database execution method asks the database for its own clock.

The PHP-side policy remains `kaly/no-implicit-clock-read`. This analyzer is the
separate SQL policy: binding an instant explicitly keeps one clock owner across
the whole use case, while a database function such as `now()` cannot be controlled
by a `Psr\Clock\ClockInterface` implementation or a mock clock.

```php
// Reported: PostgreSQL's clock, unreachable from the injected application clock
$db->fetchAllAssociative('SELECT * FROM appointment WHERE starts_at > now()');

// Accepted: the caller's instant, shareable across the whole use case
$db->fetchAllAssociative(
    'SELECT * FROM appointment WHERE starts_at > :now',
    ['now' => $clock->now()],
);
```

## Activation

The default sink preset targets common `Doctrine\DBAL\Connection` execution
methods. Doctrine is not a package dependency; the preset consists only of
method targets resolved by Mago when that API exists in the analyzed project.

```php
<?php

require dirname(__DIR__) . '/vendor/autoload.php';

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create(
    analyzerPlugins: [
        new Kaly\Mago\Rule\NoImplicitSqlClockReadRule(
            sourceRoots: ['src', 'modules'],
        ),
    ],
)))->run();
```

When architectural analysis is also enabled, use the same
`KalyExtension::create()` call rather than composing extension objects by hand:
the factory registers this method-call hook through the single `kaly` plugin
identifier while preserving the public diagnostic code.

Sinks are ordinary `Class::method` strings and default to argument `0`. Use
`Class::method#argument` for another zero-based argument position, or
`Class::method#*` when every argument is a SQL fragment (the form used for
Doctrine ORM `QueryBuilder` predicate and projection methods):

```php
new Kaly\Mago\Rule\NoImplicitSqlClockReadRule(
    sqlSinks: [
        'App\\Database\\Connection::executeQuery',
        'App\\Database\\Connection::executeWithTag#1',
        'App\\Database\\QueryBuilder::where#*',
    ],
    sourceRoots: ['src'],
    allowedFiles: ['src/Schema/MigrationRunner.php'],
    allowedDirectories: ['src/Schema/Generated'],
);
```

`NoImplicitSqlClockReadRule::KALY_DB_SINKS` is the preset for kaly-db's
`Kaly\Db\Database` SQL methods. `DOCTRINE_DQL_SINKS` is an opt-in preset for
`EntityManagerInterface::createQuery()` and Doctrine ORM `QueryBuilder` string
fragments. Predicate and projection methods scan every argument, while `set()`
scans the assigned value rather than the field name; combine the preset with
`SqlClockDialect::doctrineDql()` when those strings are DQL rather than native
SQL.

Named arguments are resolved through the method signature when Mago exposes it.
For first-argument sinks, the conventional names `sql`, `query` and `statement`
are also recognized as a fallback for incomplete third-party metadata.

## Dialects

`SqlClockDialect::postgres()` is the default. The scanner is deliberately
lexical rather than a SQL parser. It skips single-quoted text, quoted
identifiers, placeholders, line/block comments and PostgreSQL dollar-quoted
strings before matching identifiers case-insensitively. Qualified names such as
`t.now()` and suffixes such as `now_column` are not clock reads. PostgreSQL's
explicit `pg_catalog.now()` qualification is still recognized as the same
catalog function.

| PostgreSQL / ANSI token | Meaning |
|---|---|
| `now()` | transaction start |
| `transaction_timestamp()` | same clock as `now()` |
| `statement_timestamp()` | statement start |
| `clock_timestamp()` | real time when the function executes |
| `timeofday()` | real time as text |
| `current_timestamp`, `current_timestamp(p)` | transaction start |
| `current_date`, `current_time`, `current_time(p)` | transaction-start date/time |
| `localtime`, `localtimestamp` | transaction-start time without timezone |
| `'now'`, `'today'`, `'tomorrow'`, `'yesterday'` cast to date/time | PostgreSQL special input read when parsed |

The quoted special inputs are the deliberate exception to skipping quoted text:
`'now'::timestamptz`, `timestamp 'today'` and `CAST('tomorrow' AS date)` are
clock reads even though the token is a string literal.

The message intentionally distinguishes `now()` and `clock_timestamp()`: both
are database clocks outside the application's injected clock, but they are not
interchangeable with each other either.

Additional presets are available and the token lists are configurable:

- `SqlClockDialect::mysql()` — `NOW()`, `SYSDATE()`, `CURDATE()`,
  `CURTIME()`, `UTC_TIMESTAMP()`, `UTC_DATE()`, argument-less
  `UNIX_TIMESTAMP()` and `CURRENT_*` keywords;
- `SqlClockDialect::sqlite()` — `CURRENT_*` keywords, argument-less
  `date`/`time`/`datetime`/`julianday`/`unixepoch` calls, the same functions
  with a literal `'now'` input, and `strftime()` with a literal `'now'` input;
- `SqlClockDialect::doctrineDql()` — `CURRENT_DATE()`,
  `CURRENT_TIME()` and `CURRENT_TIMESTAMP()`.

## Static SQL resolution

The analyzer only inspects SQL it can see at the execution sink. Supported
shapes are:

- string literals, heredoc and nowdoc;
- interpolated strings and concatenation operands only from the statically
  visible start of the expression; contiguous pieces are scanned as one SQL
  string so quoting context is preserved, while fragments after a dynamic
  boundary are not interpreted. A keyword or quoted special input ending
  exactly at that boundary is not reported unless it is statically terminated,
  because the unknown suffix could continue it (`current_date` could become
  `current_date_column`);
- `sprintf()`, `implode()` and `join()` only when the format or separator and
  every substituted piece are statically known strings; the result is scanned
  as one SQL string so SQL quoting context is preserved;
- class constants and local variables whose literal value is exposed by
  Mago's native type inference at the execution call.

SQL construction is not followed transitively. Parameters, properties, method
returns, helper calls, unpacking, unknown receiver types, variables without
a native literal type at the call, assignments split across branches,
partially dynamic `sprintf()` or `implode()` calls, interpolation or
concatenation fragments after a dynamic boundary, `static::` constant
references and constants without a native literal type are documented false
negatives. Dynamic method calls such as `$db->{$method}(...)` are also outside
the guarantee. This keeps the extension aligned with Mago's native receiver
resolution instead of reconstructing PHP semantics.

## Column defaults

With `allowColumnDefaults: false` (the default), a clock token directly
preceded by `DEFAULT` is reported like any other database clock read:

```sql
created_at TIMESTAMPTZ DEFAULT CURRENT_TIMESTAMP
```

A column default can be a deliberate persistence decision, but it still
delegates part of the application's time model to the database. Set
`allowColumnDefaults: true` only when the project explicitly accepts that hidden
clock authority, or exempt migration directories when they are intentionally
outside the runtime SQL policy. Migration methods are not included in the
built-in sink presets; add them explicitly only when the project wants migration
SQL analyzed by the same policy.

## Configuration validation and exceptions

Explicit `sqlSinks` are validated semantically after analysis. An unknown
class-like, unknown method or impossible argument index reports error
`kaly/invalid-sql-clock-sink` instead of silently disabling the policy. A class
with `__call` remains dynamically actionable and cannot be validated by name.
The built-in presets are optional integrations: their classes are not required
in projects that do not use those libraries, so strict validation applies to
consumer-supplied sink configuration.

An intentional exception should use Mago's explicit expectation or suppression
convention with a reason:

```php
/** @mago-expect analysis:kaly/no-implicit-sql-clock-read — retention uses the database statement time by design. */
$db->executeQuery('SELECT statement_timestamp()');
```

The diagnostic is a warning and has no autofix: the instant to bind, and the
scope in which it should be captured, are application design decisions.

## Regression corpus

`tests/sql-clock.php` executes local API fixtures and covers the dialect token
presets, every supported SQL string shape, subclassed receivers, named
arguments, configured argument positions, source-root exemptions, quoted text,
comments, placeholders, column defaults, documented false negatives and invalid
sink validation both standalone and composed with architectural analysis.
