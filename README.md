# Kaly Mago

Opinionated static analysis and lint rules for PHP applications.

Built for the Kaly ecosystem, usable with any PHP framework — or none.

Kaly Mago extends Mago with independently configurable rules for deterministic
code and testability, alongside a dedicated kaly-di integration.

Adopt the rules individually. No Kaly framework dependency is required.

## Installation

```sh
composer require --dev lekoala/kaly-mago:^0.2
```

Add a worker at `.mago/worker.php`:

```php
<?php

require dirname(__DIR__) . '/vendor/autoload.php';

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create()))->run();
```

Register that worker in your Mago configuration and run `vendor/bin/mago analyze`.

```toml
[extension-hosts.kaly]
command = ["php", ".mago/worker.php"]
```

`KalyExtension::create()` keeps the original behavior: it enables the kaly-di
integration only. Rules are opt-in.

## kaly-di integration

`kaly/di` checks explicit `Definitions::bind()` declarations with statically
resolved class constants. It reports a known incompatible implementation,
unknown constructor parameter names in a literal array, and incompatible values
when Mago can rule out any overlap between the inferred and declared scalar
types. The type check covers `bool`, `int`, `float`, `string`, `null` and their
unions. The constructor's native declaration supplies the expected type.

Each inline declaration is checked on its own. For example, a later
`parameters()` call can overwrite a value at runtime, while the original
`bind()` still reports the invalid inline value. Mixed and overlapping types,
closures, dynamically assembled arrays and incomplete class hierarchies are
left to normal analysis and runtime validation.

The integration does not require `lekoala/kaly-di` to be installed. The rule
targets the class name; the analyzed consumer normally has the package.

## Rules

Rules are independent objects. Pass the ones you want to the extension:

```php
use Kaly\Mago\KalyExtension;
use Kaly\Mago\Rule\NoExitRule;
use Kaly\Mago\Rule\NoImplicitClockReadRule;
use Kaly\Mago\Rule\NoNestedArrayPipelineRule;
use Kaly\Mago\Rule\NoSourceScanTestRule;
use Kaly\Mago\Rule\PreferListHelperRule;

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create(
    rules: [
        new NoExitRule(),
        new NoImplicitClockReadRule(
            sourceRoots: ['src', 'modules'],
            allowedFiles: ['src/Clock/SystemClock.php'],
        ),
        new NoSourceScanTestRule(),
        new PreferListHelperRule(),
        new NoNestedArrayPipelineRule(),
    ],
)))->run();
```

To use rules without the kaly-di integration:

```php
KalyExtension::create(
    rules: [new NoExitRule()],
    analyzerPlugins: [],
);
```

Function names follow PHP's resolution: aliases, imports and fully qualified
calls win, and an unqualified native call in a namespace falls back to the
global function. A lint rule sees one file at a time, so a same-namespace
function declared in another file cannot be distinguished from that fallback;
use an explicit `use function` when a homonym matters. This resolver is
internal to the package and is not part of its API.

### `kaly/no-exit`

`exit` and `die` end the surrounding process with their own status. In a test
process, that can report green after a failure; in a web or worker process, it
bypasses the runtime's shutdown path.

Only explicit process boundaries may exit. Configure them when the defaults do
not fit:

```php
new NoExitRule(
    allowedFiles: ['tests/bootstrap.php'],
    allowedDirectories: ['bin'],
    allowShebang: true,
);
```

Files and directories are configured separately, so a directory named
`Clock.php` is never mistaken for a file. Paths are anchored at the workspace
root: `bin` matches `bin/console`, never `src/Module/bin/console` or
`bindings.php`. A script with a shebang also owns its process; set
`allowShebang: false` to require an explicit file or directory entry instead.

### `kaly/no-implicit-clock-read`

Production code receives time as an input; it does not read the wall clock
implicitly. The rule reports:

```php
new DateTimeImmutable();
new DateTime();
new DateTimeImmutable('now');
new DateTimeImmutable('+1 day');
time();
```

It does not report parsing (`createFromFormat`, an absolute date string) or a
value passed from outside, because those do not prove a clock read:

```php
new DateTimeImmutable($value);
new DateTimeImmutable('2026-01-01');
DateTimeImmutable::createFromFormat('Y-m-d', '2026-01-01');
```

A clock implementation is allowed to read the system clock through
`allowedFiles` or `allowedDirectories`:

```php
new NoImplicitClockReadRule(
    sourceRoots: ['src', 'modules'],
    allowedFiles: ['src/Clock/SystemClock.php'],
    forbiddenFunctions: ['time'],
);
```

SQL clock reads are a separate policy. `DEFAULT CURRENT_TIMESTAMP` can be a
legitimate persistence decision, so it is not part of this rule.

### `kaly/no-source-scan-test`

Architecture tests should not parse, list, read or recursively walk PHP source.
Mago already parses the tree once; a source invariant belongs in a lint rule,
or in the Guard perimeter, where the editor and the lint gate see it.

The rule reports tokenizers, recursive directory iterators, and `.php` file
listing or reading inside the configured architecture tests:

```php
token_get_all('<?php');
PhpToken::tokenize('<?php');
new RecursiveDirectoryIterator('src');
new RecursiveIteratorIterator(new RecursiveDirectoryIterator('src'));
glob('tests/*Test.php');
file_get_contents('src/Kernel.php');
```

Recursive iterators are refused even when their argument points at a tree
without PHP: in an architecture test, owning a recursive walk is the scan the
rule exists to keep out. Only the path argument of `glob`, `scandir`,
`file_get_contents` and `file` is inspected for a `.php` literal. The path
expression is followed through concatenation and string literals only; a
`sprintf()` or a wrapper function is not explored, a variable path is not
guessed, and a template or fixture path is left alone.

The default scope is `tests/Architecture`. Files and directories are configured
separately, and paths are anchored at the workspace root:

```php
new NoSourceScanTestRule(
    testFiles: ['tests/ArchitectureTest.php'],
    testDirectories: ['tests/Architecture', 'modules/Architecture/Tests'],
);
```

A genuinely hybrid test can carry a local exception with its reason:

```php
/** @mago-expect lint:kaly/no-source-scan-test — the container half needs the attribute types. */
```

### `kaly/prefer-list-helper`

`array_values(array_filter($values, $predicate))` repeats the re-indexing
plumbing. A list helper takes the predicate and owns the mechanism:

```php
array_values(array_filter($rows, $predicate));
```

The recommended helper is configurable and defaults to `Kaly\Util\Lists`:

```php
new PreferListHelperRule(helper: 'App\Lists');
```

Named and reordered arguments are recognized: `array:`, `callback:` and
`mode: 0` all describe the same two-argument filter. A non-zero mode, a mode
without a callback, a `null` callback, an unknown named argument and an
unpacked argument are not this pattern.

The rule is deliberately filter-only. `array_values(array_unique(...))` is not
equivalent to a strict list helper: native uniqueness compares loosely and
accepts flags, while `Kaly\Util\Lists::unique()` accepts only int, string and
enum values. A one-argument `array_filter` and a key or flag variant are left
alone for the same reason.

The rule reports a preference, not an equivalence proof. It cannot know the
predicate type, so it offers no automatic fix; check that the predicate is a
bool-returning callable before switching.

### `kaly/no-nested-array-pipeline`

Two array steps still read at a glance. From the third step the reader unwinds
the calls to find the intent; the chain needs a name (a domain helper, a
private method) or a `foreach`.

```php
// Reported: three steps.
array_values(array_map(
    strtoupper(...),
    array_filter(
        array_map(trim(...), $rows),
        is_string(...),
    ),
));
```

The rule measures the deepest path of a chain, not the number of calls in its
syntax tree. Parallel `array_map` branches do not accumulate, and a pipeline
inside a callback is its own chain. Only data arguments form a chain: the
callback of `array_map`, the callback and mode of `array_filter`, and the
predicate of the helper are not followed when they are call expressions.

`array_values`, `array_unique` and the configured helper's `unique()` are
looked through. `array_map`, `array_filter` and the configured helper's
`filter()` are steps. The list helper classes are configurable:

```php
new NoNestedArrayPipelineRule(
    listHelpers: ['Kaly\Util\Lists', 'App\Lists'],
);
```

## Analyze kaly-tpl views with Mago

Mago can read `.phtml` files using its native PHP analyzer. Include the
directories that hold your templates and add `phtml` to the source extensions.

```toml
[source]
paths = ["src", "modules", "templates"]
extensions = ["php", "phtml"]
```

In a development environment, enable `ViewEngine::debug()` and
`ViewEngine::autoDocblock()`, then render the views you want to analyze. kaly-tpl
writes PHPDoc for the observed variables, including the view helpers, globals
and shared capabilities. You can also supply the `@var` annotations by hand.
Run `vendor/bin/mago analyze`.

Mago can flag a direct echo of a `Kaly\Tpl\Html` object, even though
PHP renders it via `__toString()`. An explicit cast keeps the original HTML
and gives the analyzer a string.

```php
<?= (string) $v->inc('partials/summary', ['order' => $order]) ?>
```

## Development

Run `composer install`, `composer test`, `composer test:consumer` and
`composer test:consumer-rules`.

`composer test` runs the binding corpus and the rule corpus. The rule corpus
creates a throwaway Mago workspace for every case and checks the exact
diagnostics and their locations.

The consumer tests install the package into a temporary Composer project and
load the worker through that project's own autoloader. `test:consumer-rules`
installs **no Kaly package at all**: it proves that the rules are usable
outside the ecosystem.

The binding corpus uses a kaly-di checkout that supports the third argument to
`bind()`. The default source directory is `../kaly-di/src`. Set `KALY_DI_PATH`
to use a different checkout.
