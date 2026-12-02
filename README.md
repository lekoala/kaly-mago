# Kaly Mago

Opinionated static analysis and architectural rules for PHP applications.

Built for the Kaly ecosystem, usable with any PHP framework — or none.

Kaly Mago extends Mago with independently configurable rules for deterministic
code, runtime portability, testability and explicit architectural boundaries,
alongside dedicated integrations for Kaly libraries.

Adopt individual rules or curated profiles. No Kaly framework dependency is
required.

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

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create(
    rules: [
        new NoExitRule(),
        new NoImplicitClockReadRule(
            sourceRoots: ['src', 'modules'],
            allowedPaths: ['src/Clock/SystemClock.php'],
        ),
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

### `kaly/no-exit`

`exit` and `die` end the surrounding process with their own status. In a test
process, that can report green after a failure; in a web or worker process, it
bypasses the runtime's shutdown path.

Only explicit process boundaries may exit. Configure them when the defaults do
not fit:

```php
new NoExitRule(
    allowedPaths: ['tests/bootstrap.php', 'bin'],
);
```

An allowed path ending in `.php` is an exact file. Any other value is a
directory matched on a path boundary, so `bin` matches `bin/console` and never
`bindings.php`. A script with a shebang also owns its process.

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
`allowedPaths`:

```php
new NoImplicitClockReadRule(
    sourceRoots: ['src', 'modules'],
    allowedPaths: ['src/Clock/SystemClock.php'],
    forbiddenFunctions: ['time'],
);
```

SQL clock reads are a separate policy. `DEFAULT CURRENT_TIMESTAMP` can be a
legitimate persistence decision, so it is not part of this rule.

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

## Roadmap

The rule catalogue grows only when an application demonstrates the need. The
next candidates are transaction boundaries, runtime portability and an optional
PHPUnit profile. Each rule is added with its own configuration, fixtures and a
path-exclusion test.
