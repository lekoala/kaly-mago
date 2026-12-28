# Kaly Mago

Architectural contracts, deterministic-code rules and native capability guidance for Mago-based PHP projects.

Kaly Mago extends Mago rather than reimplementing it. It combines:

- architectural contracts enforced through Mago's analyzer;
- independent lint rules for deterministic and maintainable PHP;
- exploratory, opt-in readability diagnostics;
- an experimental read-only project exploration CLI;
- optional kaly-di and kaly-tpl integrations;
- versioned documentation and an agent skill describing what PHP, Mago,
  Guard and the native linter already guarantee.

Adopt each part independently. No Kaly framework dependency is required, and
architectural attributes add no runtime machinery.

## Quick start

Require the package as a development dependency (PHP `^8.3`, Mago `^1.73`):

```sh
composer require --dev lekoala/kaly-mago:^0.10
```

Add a worker at `.mago/worker.php`:

```php
<?php

require dirname(__DIR__) . '/vendor/autoload.php';

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create()))->run();
```

Register it in `mago.toml`:

```toml
[extension-hosts.kaly]
command = ["php", ".mago/worker.php"]
```

`KalyExtension::create()` enables the kaly-di integration only. Rules,
architectural analysis and analyzer plugins are configured independently:

```php
(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create(
    rules: [
        new Kaly\Mago\Rule\NoImplicitClockReadRule(
            sourceRoots: ['src'],
            allowedFiles: ['src/Clock/SystemClock.php'],
        ),
    ],
    analyzerPlugins: [], // omit the kaly-di integration
    architecture: new Kaly\Mago\Architecture\ArchitecturePolicy(
        sourceCategories: ['test' => ['tests/']],
        testSourceCategories: ['test'],
    ),
)))->run();
```

Run `vendor/bin/mago analyze` and `vendor/bin/mago lint` with your normal Mago
configuration.

## Architectural contracts

Architectural analysis is opt-in. When disabled, the plugin is not registered
and has no architectural overhead. When enabled, every declared contract is
enforced; inventory export remains separately opt-in. A practical cadence is to
keep fast checks in the tightest loop and run architectural analysis pre-push,
in a pull request or in CI.

| Contract | Use it for |
|---|---|
| `#[RestrictedTo]` | Exact class-like callers allowed to reference a method, constructor or static method |
| `#[TestOnly]` | Methods, functions and class-likes restricted to authorized test source categories |
| `#[Sealed]` | A strict allowlist of direct implementers or subclasses, narrower than native `@sealed` semantics |
| `BuildTimeOnlyRule` | Explicit method calls restricted to compilation, warmup or other build-time source boundaries |

Examples:

```php
use Kaly\Mago\Attribute\RestrictedTo;

final class Account
{
    #[RestrictedTo(ChangeAccountEmail::class)]
    public function replaceEmail(EmailAddress $email): void
    {
        // mutation primitive
    }
}
```

```php
use Kaly\Mago\Attribute\TestOnly;

final class Container
{
    #[TestOnly]
    public function replace(string $id, object $service): void
    {
        // test support escape hatch
    }
}
```

```php
use Kaly\Mago\Attribute\Sealed;

#[Sealed(Success::class, Failure::class)]
interface Result
{
}
```

`RestrictedTo` can also be supplied through consumer-owned policy when the
target cannot carry the attribute. `TestOnly` uses explicit source categories:
categories are never inferred from file or class names, and test code receives
no exemption from other contracts. `Sealed` does not replace native
`@sealed`/`@inheritors` type semantics; prefer the native form when it already
expresses the needed contract. `BuildTimeOnlyRule` is consumer-owned policy for
operations such as Symfony's `RouterInterface::getRouteCollection()`: the
framework-specific example stays in configuration, while the enforced invariant
remains framework-independent.

The complete semantics, composition rules, inventory format, supported
reference kinds and limitations live in
[docs/architectural-contracts.md](docs/architectural-contracts.md). Native
inheritance capabilities are compared in
[docs/native-mago-contracts.md](docs/native-mago-contracts.md).

## Lint rules

Rules are independent objects passed through `rules:`. Most rules activate
when registered; the exploratory readability rules below remain disabled unless
explicitly selected. No rule runs merely because the package is installed. The
detailed reference is [docs/rules.md](docs/rules.md); the documentation index is
[docs/README.md](docs/README.md).

| Rule | Purpose |
|---|---|
| `kaly/no-exit` | Restrict `exit`/`die` to explicit process boundaries |
| `kaly/no-direct-environment-access` | Keep environment reads out of production code |
| `kaly/no-ambient-state-mutation` | Restrict process-wide mutations to bootstrap boundaries |
| `kaly/no-implicit-clock-read` | Require injected time instead of implicit wall-clock reads |
| `kaly/disallowed-property-name` | Enforce a project-owned property declaration naming policy |
| `kaly/no-source-scan-test` | Keep architecture tests from reparsing PHP source |
| `kaly/prefer-list-helper` | Prefer the configured list helper for recognized reindexed filters |
| `kaly/no-nested-array-pipeline` | Make deeply nested array/list transformations easier to follow |
| `kaly/tpl-escaped-output` | Require explicitly escaped or trusted output in PHP templates |

`kaly/disallowed-property-name` ships with an empty policy: registering it without configured property names reports nothing, while registering a non-empty policy activates it like the other rules. Consumers can still disable it in `[linter.rules]`.

These rules complement native configuration. Use native PHP features, Mago
analysis, Guard and configurable lint rules first when they already express the
guarantee; Kaly rules remain useful where argument-sensitive or ecosystem
semantics are needed.

## Exploratory readability review

Readability diagnostics are advisory rather than correctness claims. They are
disabled by default, have no automatic fixes and are selected explicitly for a
review rather than added to the ordinary quality gate.

| Rule | Purpose |
|---|---|
| `kaly/complex-condition` | Identify decisions that heavily mix logical conjunction and disjunction |
| `kaly/hidden-mutation` | Identify embedded writes and potentially state-changing calls hidden in short-circuit decisions or value selections |
| `kaly/civil-day-duration-comparison` | Identify timestamp differences compared with day-sized elapsed-second limits |
| `kaly/artificial-day-end` | Identify precision-dependent artificial end-of-day timestamps |
| `kaly/ambiguous-midnight-boundary` | Identify direct rewrites of minute-precision midnight as an end-of-day marker |

The repository readability profile also enables Mago 1.68's native
`excessive-npath-complexity` as an advisory signal. It is not part of the
ordinary quality gate.

[docs/readability.md](docs/readability.md) starts with the consumer quick start,
explains existing-worker and dedicated-worker integration, and describes how to
review findings without treating them as mandatory fixes. Experimental findings
and performance evidence live in
[docs/readability-evaluation.md](docs/readability-evaluation.md). This repository
can run the same opt-in review with its local `make readability` target; the
target is not part of `make check` or `make test` and is not automatically
available in consumer projects.

## Experimental code exploration

The package also ships `kaly-mago explore`, an experimental read-only lexical
navigation command for discovering project vocabulary, functional scopes, exact
method source, enum cases, templates, tests and related documentation before
reading implementations:

| Command | Behavior |
|---|---|
| `vendor/bin/kaly-mago explore` | Project overview using an exhaustive scan |
| `vendor/bin/kaly-mago explore booking` | Selective concept/domain discovery |
| `vendor/bin/kaly-mago explore booking:confirm` | Targeted functional discovery |
| `vendor/bin/kaly-mago explore booking:confirm --source` | Targeted discovery plus complete method excerpts within a shared budget |
| `vendor/bin/kaly-mago explore booking:confirm --links=MY,ADR` | Targeted discovery plus configured historical reference evidence |
| `vendor/bin/kaly-mago explore BookingService` | Symbol summary |
| `vendor/bin/kaly-mago explore BookingService::confirm` | Exact method retrieval |
| `vendor/bin/kaly-mago explore booking --all` | All matching rows instead of the bounded inventory |

`vendor/bin/kaly-mago why GH-127 --archive=origin/archive/tracker:issues`
retrieves one original Markdown record from a project-owned local directory or
Git archive ref. It performs no network access or tracker synchronization; see
[docs/why.md](docs/why.md).

Concept and scoped queries use selective search-first indexing automatically;
the unfiltered overview remains exhaustive. Concept `LOCATION` rows identify
recognizable directories as navigation evidence, while scoped locations count
confirmed matching operations by declaration directory. Neither is proof of
runtime participation or functional relevance.

The command does not execute project code, boot the application or replace Mago
analysis. Its grouping rules, optional metadata experiment, output shape,
measurements and known negative results are documented in
[docs/explore.md](docs/explore.md) and
[docs/explore-evaluation.md](docs/explore-evaluation.md). Explore is included
for day-to-day evaluation, but its query interpretation, output shape, optional
metadata and configuration remain experimental until real-world usage justifies
stabilization.

## Integrations

### kaly-di

The default analyzer plugin checks explicit `Definitions::bind()` declarations
with statically resolved class constants. It reports a known incompatible
implementation, unknown constructor parameter names in a literal inline array,
and scalar values that cannot overlap the constructor's declared type.

It deliberately does not prove the whole runtime container graph:
parameter APIs, factories, aliases, conventions, callbacks, rebinding, merging
and runtime resolution remain kaly-di runtime/composition-test concerns. See
[docs/kaly-di.md](docs/kaly-di.md).

### kaly-tpl

`kaly/tpl-escaped-output` understands the kaly-tpl `Html`, `HtmlView` and
helper vocabulary. Mago can analyze `.phtml` files when they are added to the
source extensions, and kaly-tpl's managed PHPDoc generation can document the
observed variables. See [docs/kaly-tpl.md](docs/kaly-tpl.md) and the
[template escaping rule](docs/rules.md#kalytpl-escaped-output).

### Redundant test assertions

Two independent opt-in analyzer plugins report PHPUnit or kaly-tests assertions
that cannot fail according to Mago's semantic types. Their diagnostics are
`kaly/phpunit/redundant-assertion` and
`kaly/kaly-tests/redundant-assertion`; neither plugin requires the corresponding
testing framework as a package dependency. PHPUnit coverage includes type,
null, instance and literal boolean assertions. Both integrations offer an
opt-in trusted-values mode for suites that intentionally validate documented
runtime boundaries. See
[docs/assertion-analysis.md](docs/assertion-analysis.md) for activation,
framework-specific perimeters, chain semantics and runtime-contract caveats.

### Fixture lifecycle scopes

`Kaly\Mago\Lifecycle\FixtureScopeRule` is an opt-in analyzer plugin for
expensive shared-fixture operations. It reports `kaly/fixture-scope` when a
configured operation is directly placed in PHPUnit `setUp()` or in a kaly-tests
resource lifecycle whose effective scope is `Scope::Test`; explicit worker
scopes are not reported. Activation, exact coverage, exceptions and conservative
limits are documented in [docs/fixture-scope.md](docs/fixture-scope.md). Unknown configured classes or methods fail as `kaly/invalid-fixture-scope-target` rather than disabling the rule silently; PHP magic method receivers remain explicitly dynamic. When
architectural analysis is enabled, `KalyExtension::create()` composes the hook
into the single `kaly` plugin identifier required by the analyzer SDK.

### SQL clock reads

`Kaly\Mago\Rule\NoImplicitSqlClockReadRule` is an opt-in analyzer plugin for
applications that inject their clock. It reports `kaly/no-implicit-sql-clock-read`
when SQL passed to a configured database execution method reads the database
clock through tokens such as `now()`, `CURRENT_DATE` or `clock_timestamp()`.
The analyzer understands literals, heredoc/nowdoc, statically visible
interpolation/concatenation prefixes, statically evaluable
`sprintf()`/`implode()` calls, and constants or local SQL variables exposed as
literals by Mago; dynamic query construction and clock tokens ending
ambiguously at a dynamic boundary remain documented false negatives. Column
defaults such as `DEFAULT CURRENT_TIMESTAMP` are reported by
default. Sinks, source roots, exemptions and SQL dialects are configurable,
with presets for Doctrine DBAL-style connections, kaly-db and opt-in Doctrine
DQL. See [docs/sql-clock.md](docs/sql-clock.md).

## Native Mago

Before adding a custom rule or attribute, establish what is already native:

1. PHP syntax, types, visibility and attributes.
2. Mago analyzer contracts, PHPDoc semantics and inference.
3. Mago Guard perimeter and structural policies.
4. Native configurable lint rules.
5. Kaly Mago contracts for demonstrated gaps.

[docs/native-mago-contracts.md](docs/native-mago-contracts.md) documents the
native inheritance contract comparison. The complete pinned Mago 1.67.0 audit,
including PHPDoc, analyzer, Guard, linter and SDK inventories, lives in
[skills/kaly-mago/references/native-mago-audit.md](skills/kaly-mago/references/native-mago-audit.md).

## Agent skill

The repository ships a versioned agent skill at
[skills/kaly-mago/SKILL.md](skills/kaly-mago/SKILL.md). In a consumer it is
available under `vendor/lekoala/kaly-mago/skills/kaly-mago`; point a file-based
agent at that directory or copy/symlink it according to the agent's skill
mechanism. It gives agents the decision ladder above, practical native usage
guidance, Kaly contract caveats, extension-development rules and a native-only
probe corpus. Use it when consuming the package and before changing analyzer or
architectural contracts.

Mago 1.73.0 is the package compatibility baseline. Mago 1.67.0 remains the
historical audit reference version. `make test` runs the probe corpus
in candidate mode against the installed Mago binary, so a newer compatible
release is evaluated rather than rejected only for its version. Capable
candidates also validate targeted 1.68 native capabilities. Use
`make test-native-probes-reference` with a Mago 1.67.0 binary to reproduce the
exact historical baseline when revising the audit.

## Development

Run `make install`, then `make test` for the full validation gate. Composer
installs and updates dependencies but does not own the development task
catalog; `make help` lists the available targets.

`make test-suite` runs the binding, rule, assertion, SQL clock, architecture,
source-category, inventory, exploration, native-contract and native-probe
corpora. The rule,
assertion and architecture corpora create throwaway Mago workspaces for every
case and check exact diagnostics and locations. The inventory corpus also
checks a deterministic reference-edge report and a partial source change.
Focused targets such as `make test-rules`, `make test-assertions`,
`make test-sql-clock`, `make test-architecture`, `make test-source-categories`, `make test-inventory`,
`make test-native-contracts`, `make test-native-probes` and
`make test-native-probes-reference` run one corpus at a time.

The consumer tests install the package into a temporary Composer project and
load the worker through that project's own autoloader. The rules-only consumer
target installs **no Kaly package at all**: it proves that the rules are usable
outside the ecosystem, including the optional assertion analyzers without
PHPUnit or kaly-tests installed. `make test-consumer-architecture` proves the
architectural analyzer in a real consumer and verifies that production code
still runs without the development-only package.

The binding corpus uses a kaly-di checkout that supports the third argument to
`bind()`; CI pins kaly-di 0.7.0. The default source directory is
`../kaly-di/src`. Set `KALY_DI_PATH` to use a different checkout.

See [CHANGELOG.md](CHANGELOG.md) for release history.
