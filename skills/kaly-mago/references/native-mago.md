# Native Mago usage

Operational baseline: Mago 1.68.0. The detailed [native audit](native-mago-audit.md) remains pinned to Mago 1.67.0 as historical evidence; the smoke corpus validates its base assertions plus targeted 1.68 capabilities against the installed candidate. Native behavior may evolve; check the installed version and effective config.

## Configuration and commands

Use the project's existing commands first. For a Composer installation, `php vendor/bin/mago` can replace `mago` below. Use the actual target PHP version (not necessarily the interpreter running the binary).

```sh
mago --version
mago lint
mago analyze
mago guard
mago analyze --list-codes
mago lint --list-rules --json
mago lint --explain literal-named-argument
mago extension list
mago list-files --command analyzer
```

A minimal example (adapt, do not overwrite project configuration):

```toml
php-version = "8.4"
[source]
paths = ["src", "tests"]
includes = ["vendor"]
```

`paths` = checked code; `includes` = parsed dependency declarations/types, not ordinarily linted/analyzed bodies; `patches` = supported semantic PHPDoc/type refinements for dependencies/built-ins; `excludes` removes files. `extensions` configures analyzed file extensions (e.g. `php`, `phtml`). Verify files with `list-files`. Do not assume included vendor metadata implies all reference edges. Use the appropriate tool-specific exclusion rather than excluding code globally. `ignore` hides diagnostics, not analysis itself. Baselines track pre-existing issues, not proof that those issues are harmless.

### Native strictness options

These are opt-in candidates; do not activate all of them automatically. For a library that wants explicit API design:

```toml
[analyzer]
require-api-or-internal = true
check-missing-override = true
check-name-casing = true
enforce-class-finality = true
check-experimental = true
```

`require-api-or-internal` applies to abstract classes, interfaces and traits. `enforce-class-finality` checks concrete classes without children unless already final or marked `@api` (see native configuration). `@internal` metadata and API classification are not by themselves a proved cross-package access prohibition; a simple same-project cross-namespace use probe emitted no diagnostic. Use Guard for namespace restrictions.

Other opt-in options: `check-missing-type-hints` (closure/arrow variants are separate), `find-unused-parameters`, `find-overly-wide-return-types`, `strict-list-index-checks`, `strict-array-index-existence`, `strict-arithmetic`, `check-property-initialization`, `check-use-statements`, `check-throws`, `check-dead-catch`, `check-throw-type-covariance`, `find-overly-wide-throw-types`, `analyze-dead-code`. `find-unused-expressions` and `find-unused-definitions` are on by default. `allow-side-effects-in-conditions = false` is a separate policy, not general purity.

Set `minimum-fail-level = "warning"` only if all warnings should block the job. Default is `error`. Check actual configured ignores/baselines and failure status before declaring a guarantee enforced. Do not blanket-enable strictness in a legacy repo without a migration plan.

## Declaration and type contracts

Use native PHP `private`, `protected`, `final`, `readonly`, `private(set)` / `protected(set)` (PHP 8.4+), `#[Override]` (8.3+ methods; property support depends on the configured PHP target) and `#[Deprecated]` (8.4+), as applicable. Readonly restricts property slot writes; it is not deep immutability.

Native PHPDoc supports rich types: `list<T>`, `non-empty-list<T>`, array/object shapes, literal unions, integer ranges, `class-string<T>`, `literal-string`, callable signatures, generics/variance, type aliases and imports, conditional types, and assertions. Use these instead of new annotations when sufficient. Vendor spellings are not uniformly equivalent: consult scanner/test evidence. Do not treat all parsed tags as enforcement.

```php
/** @template T */
interface Repository
{
    /** @return T */
    public function get(string $id): object;
}
```

`@assert`, `@assert-if-true`, `@assert-if-false`, `@param-out` and related annotations provide narrowing/flow information. Check exact syntax and trust requirements. Don't use assertions as unchecked casts to silence mixed/invalid types.

Mago 1.68.0 makes `PDOStatement` generic for iteration: the row type is preserved by `foreach` when the statement is explicitly typed, for example `PDOStatement<array<string, mixed>>`. The 1.68.0 stubs still do not propagate that row type through `fetch()` or `fetchAll()`, so do not treat those methods as automatically returning business DTOs or precise row shapes.

### Results and named arguments

```php
/** @must-use */
function normalize(string $value): string
{
    return trim($value);
}
```

Use native `#[NoDiscard]` on PHP 8.5 where appropriate. Native unused-call diagnostics are `unused-function-call` or `unused-method-call`. These are result-use checks, not proof the result was handled correctly. Verify unused-expression settings and explicit `(void)` behavior on the target version.

Native `incompatible-parameter-name` checks interface implementations/overrides (warning). No custom stability checker is needed. `@no-named-arguments` forbids named calls and allows some renamed overrides; class-level form is supported, but inheritance behavior is declaration-dependent. It is the inverse of requiring named calls.

`literal-named-argument` is a lint convention for literal arguments, with `check-first-argument` and `check-method-calls` options off by default. It is not a semantic mandatory-named contract on arbitrary annotated targets.

### Enum decisions

```php
enum Status { case Draft; case Published; }
function label(Status $status): string
{
    return match ($status) {
        Status::Draft => 'draft',
        Status::Published => 'published',
    };
}
```

Native `match-not-exhaustive` catches missing reachable cases; analyzer also reports unreachable match arms. Omitting `default` makes newly added enum cases visible. A `default`, even one that throws, can hide missing explicit cases. There is no Kaly `Exhaustive` attribute in this skill's supported surface.

### Inheritance annotations

```php
/** @inheritors Success|Failure */
interface Result {}
final class Success implements Result {}
final class Failure implements Result {}
```

The 1.68.0 probe corpus still reports the same invalid-implementation diagnostic for `@sealed` and `@inheritors`. Native metadata is propagated and may match the declaration or its ancestors/used traits. Abstract classes and traits receive an immediate exemption; interface-to-interface inheritance is not diagnosed by the native check in the reviewed version. Native permitted-inheritor metadata is also used for type reconciliation. Do not claim a strict direct-descendant allowlist. For that guarantee, see Kaly `Sealed`.

Native `@inheritors` also restricts trait users (`invalid-trait-use`); Kaly `Sealed` does not. `@require-extends` and `@require-implements` constrain required ancestry. Prefer `final` for a class with no subclasses.

### Effects and exceptions

`@pure`, `@mutation-free`, `@external-mutation-free`, `@impure`, `@suspends-fiber` and callable-effect annotations are recognized. In the audited post-invocation logic, pure/mutation-free preserve stable method results and property narrowing, external-mutation-free preserves property narrowing but not stable method results on its own, fiber suspension invalidates these preservation rules. A simple `echo` inside a `@pure` function is diagnosed as `impure-construct`, while a simple property increment inside a `@mutation-free` method emitted no diagnostic in the probe corpus. Treat enforcement as partial and tag-specific; do not assume transitive effects. Do not introduce a custom `Pure` attribute just to rename PHPDoc.

```toml
[analyzer]
check-throws = true
check-throw-type-covariance = true
# Optional, once documentation is sufficiently complete:
# check-dead-catch = true
# find-overly-wide-throw-types = true
```

Use `@throws` for declared exceptions; `@throws void` can express no throws under the native covariance contract. `unchecked-exceptions` is hierarchy-aware, `unchecked-exception-classes` matches exact classes. Avoid suppressing all `Throwable`. Exception analysis does not prove rollback or error-path business behavior.

## Guard

Use `mago guard` for perimeter and structural constraints. The syntax below is version-pinned; adapt namespace roots to the project. Single-quoted TOML strings preserve PHP backslashes.

```toml
[guard.perimeter]
layering = ['App\Domain', 'App\Application', 'App\Infrastructure']
layering-reason = 'Inner layers cannot depend on outer layers.'

[[guard.perimeter.restrictions]]
dependency = 'App\Infrastructure\Internal\**'
not-dependency = ['App\Infrastructure\Internal\PublicPort']
allow-from = ['App\Infrastructure\**']
kinds = ['class-like']
reason = 'Implementation details stay inside Infrastructure.'

[[guard.structural.rules]]
on = 'App\Application\Command\**'
target = 'class'
must-be-final = true
must-be-readonly = true
only-public-methods = ['__construct', '__invoke']
```

Perimeter rules use source namespaces and allowed dependencies (`permit`), layer aliases, `@native`, `@self`, `@all`, exact names and patterns. Target restrictions use `allow-from`/`deny-from`; deny wins, ordinary perimeter/layer rules must still permit access. Mago 1.68.0 adds `not-dependency`, which subtracts exact symbols, namespaces or glob patterns from one restriction before its allow/deny decision; another restriction can still target the exception. Kinds: `class-like`, `function`, `constant`, `attribute`, not method calls. Check glob semantics: `*` vs `**`, namespace ending in `\`, and scope of exact namespace rules. Do not substitute Guard symbol restrictions for a per-method contract on a publicly usable class.

Structural selectors `on`, `not-on`, `target` support class/interface/trait/enum/function/constant. Constraints: `must-be`, `must-be-named`, `must-be-final`, `must-be-abstract`, `must-be-readonly`, `must-implement`, `must-extend`, `must-use-trait`, `must-use-attribute`, `only-public-methods`. Inheritance constraint shapes support single, AND, OR-of-AND and `@nothing`; see versioned docs. `only-public-methods` limits directly declared public methods; it neither requires listed methods to exist nor checks inherited/trait-provided methods. `must-use-attribute` is useful to require selected declaration attributes, not arbitrary member-level contract strength. There is no property target: a `target = 'property'` structural probe is rejected as an unknown variant, so Guard cannot express a per-property declaration naming policy.

## Lint

Use native configurable rules rather than writing another generic blacklist:

```toml
[linter.rules]
disallowed-functions = { level = 'error', functions = [{ name = 'getenv', help = 'Inject configuration.' }, { name = 'time', help = 'Inject a clock.' }], exclude = ['src/Bootstrap/'] }
disallowed-type-instantiation = { enabled = true, level = 'error', types = [{ name = 'PDO', help = 'Use the connection factory.' }], exclude = ['src/Infrastructure/'] }
```

`disallowed-functions` checks function-call nodes, not every dynamic invocation or `exit`/`die` language form; the probe corpus observes no such diagnostic for `exit`/`die` under PHP 8.3 or 8.4 targets. `disallowed-type-instantiation` is direct instantiation, not all references. Excludes are per-rule, not global. Argument-sensitive clock and ambient-state policy may justify Kaly rules instead. Native `property-name` is a casing convention (`camel`, `either`) rather than a configurable list of forbidden declaration names; the probe corpus shows an explicitly configured camel-case `$updatedAt` passing unchanged, so it cannot express selected-name property policy or per-declaration exceptions.

Other useful native rules: `no-global`, `no-ini-set`, `no-side-effects-with-declarations`, `no-boolean-flag-parameter`, `no-unused-return-value` (private methods whose results are always discarded), `cyclomatic-complexity`, `excessive-npath-complexity`, `excessive-nesting`, `too-many-methods`, `kan-defect`, `no-service-state-mutation` (Symfony integration, disabled by default). `excessive-npath-complexity` is disabled by default in 1.68.0; activation requires `enabled = true` and belongs in exploratory readability review rather than an unconditional quality gate. Enable framework integrations only where appropriate. Native `tainted-data-to-sink` detects direct user-input expressions reaching sinks; it is not proof of comprehensive taint analysis or contextual escaping.

## Sources

- [Global configuration](https://github.com/carthage-software/mago/blob/1.67.0/docs/content/en/guide/configuration.md)
- [Analyzer configuration](https://github.com/carthage-software/mago/blob/1.67.0/docs/content/en/tools/analyzer/configuration-reference.md) and [codes](https://github.com/carthage-software/mago/blob/1.67.0/crates/analyzer/src/code.rs)
- [Guard configuration](https://github.com/carthage-software/mago/blob/1.68.0/docs/content/en/tools/guard/configuration-reference.md)
- [Linter rules](https://github.com/carthage-software/mago/blob/1.68.0/docs/content/en/tools/linter/rules.md) and [configuration](https://github.com/carthage-software/mago/blob/1.68.0/docs/content/en/tools/linter/configuration-reference.md)
- [PHPDoc parser](https://github.com/carthage-software/mago/blob/1.67.0/crates/phpdoc-syntax/src/parser/internal/tag/mod.rs), [inheritance permissions](https://github.com/carthage-software/mago/blob/1.67.0/crates/codex/src/metadata/class_like.rs)
- [Native regression cases](https://github.com/carthage-software/mago/tree/1.67.0/crates/analyzer/tests/cases)
