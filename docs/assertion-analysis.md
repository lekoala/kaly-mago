# Redundant assertion analysis

Kaly Mago provides two independently activatable analyzer plugins for test
assertions that cannot fail according to semantic information already available
to Mago:

| Plugin | Diagnostic | Framework |
|---|---|---|
| `Kaly\Mago\Assertion\PhpUnitRedundantAssertionPlugin` | `kaly/phpunit/redundant-assertion` | PHPUnit |
| `Kaly\Mago\Assertion\KalyTestsRedundantAssertionPlugin` | `kaly/kaly-tests/redundant-assertion` | kaly-tests |

Both diagnostics are warnings. Neither plugin is enabled implicitly, neither
plugin loads its testing framework, and the package has no PHPUnit or
kaly-tests dependency. Framework names are configuration strings used for
Mago's native target resolution.

## Activation

Pass analyzer plugins explicitly in `.mago/worker.php`:

```php
<?php

require dirname(__DIR__) . '/vendor/autoload.php';

use Kaly\Mago\Assertion\PhpUnitRedundantAssertionPlugin;
use Kaly\Mago\KalyExtension;

(new Mago\Sdk\Worker(KalyExtension::create(
    analyzerPlugins: [new PhpUnitRedundantAssertionPlugin()],
)))->run();
```

Passing `analyzerPlugins:` replaces the default plugin list. Keep the DI
plugin explicitly when both integrations are wanted:

```php
use Kaly\Mago\Assertion\KalyTestsRedundantAssertionPlugin;
use Kaly\Mago\Assertion\PhpUnitRedundantAssertionPlugin;
use Kaly\Mago\DiPlugin;

KalyExtension::create(
    analyzerPlugins: [
        new DiPlugin(),
        new PhpUnitRedundantAssertionPlugin(),
        new KalyTestsRedundantAssertionPlugin(),
    ],
    architecture: true,
);
```

The two assertion plugins can be enabled, released, suppressed and configured
independently. There is no framework-neutral assertion registry or shared
assertion DSL.

## Native capability assessment

Mago 1.67.0 already understands PHPUnit-style assertion annotations such as
`@phpstan-assert string $actual` when the PHPUnit metadata is present. It uses
those facts for downstream narrowing and can diagnose a redundant later type
comparison through native codes such as `redundant-type-comparison`.

That is a different guarantee: native Mago does not diagnose the assertion
invocation itself when its input is already known to satisfy the assertion.
Native PHPUnit lint rules cover test style and usage patterns, not this
semantic redundancy relation. kaly-tests can also publish
`@this-out` postconditions understood natively by Mago, so the expectation
object and continuing chain can narrow without extension code. Native Mago
still does not diagnose the redundant expectation invocation itself, and those
postconditions do not narrow the original variable passed to `expect()`. The
two plugins therefore cover a demonstrated gap rather than duplicating an
existing diagnostic.

## PHPUnit perimeter

`PhpUnitRedundantAssertionPlugin` targets the semantic assertion methods
declared by `PHPUnit\Framework\Assert`, including inherited calls through
`TestCase` subclasses, static calls, instance calls and aliases resolved by
Mago:

- `assertIsString`, `assertIsInt`, `assertIsFloat`, `assertIsBool`,
  `assertIsArray`, `assertIsObject`, `assertIsIterable`, `assertIsResource` and
  `assertNull` are redundant when Mago's argument type is contained in the
  asserted type.
- `assertIsCallable` is redundant only when the argument type is contained in
  `Closure`.
- `assertNotNull` is redundant when the argument type cannot be null.
- `assertTrue` and `assertFalse` are redundant when the condition is the
  corresponding literal boolean. Mago 1.67.0 widens literal boolean expression
  types to `bool` in SDK results, so exact `true` and `false` argument nodes
  are also recognized syntactically; composite boolean expressions are not
  evaluated locally.
- `assertInstanceOf` is redundant when the argument type is contained in the
  literal class-string target.
- `assertNotInstanceOf` is redundant when the argument type cannot overlap the
  literal class-string target.

Value-comparison assertions are outside the supported perimeter. Unresolved,
`mixed`, union and partially overlapping types are meaningful and are not
reported. A general `callable` or `callable-string` type is not sufficient for
`assertIsCallable`: array and static-method callbacks can be visibility-sensitive
across scopes, while PHPUnit evaluates `is_callable()` from its own scope.
Invokable object shapes are not yet proved. Dynamic class names are not guessed.

## kaly-tests perimeter

`KalyTestsRedundantAssertionPlugin` targets these public expectation methods:

- `toBeString`, `toBeInt`, `toBeFloat`, `toBeArray`, `toBeBool` and `toBeNull`;
- `notToBeNull` as a separate negative contract;
- `toBeInstanceOf` for literal class-string targets.

The preferred source of truth is the generic receiver contract
`Expectation<TActual>`. Versions publishing chain-narrowing metadata make that
template covariant, declare that every assertion method returns the same
instance and publish `@this-out` postconditions for successful
type assertions. Mago uses those native facts when the
expectation is assigned to a variable:

```php
$expectation = expect($name);
$expectation->toBeString();
```

Older kaly-tests releases do not publish that metadata. For those releases
the plugin supports the explicit public chain form:

```php
expect($name)->toContain('x')->toBeString();
```

It follows only methods documented as returning the same expectation and asks
Mago for the type of the original `expect()` argument. That original input is
still used to decide whether an earlier link modeled by the compatibility
analysis makes the current link unreachable; the receiver type narrowed
natively through `@this-out` is then used as a fact when available. This
avoids false redundancy reports in those impossible chains without losing
facts published by methods the plugin does not model itself. The plugin does
not infer the original argument type itself. A custom local `expect()`
function or another class with a `toBeString()` method is outside the target
perimeter.

### Native narrowing and plugin compatibility analysis

The PHPDoc postconditions published by kaly-tests are authoritative for
narrowing. The plugin must not reconstruct a narrower type when native Mago
already exposes one. In particular, `@return $this` preserves the current
refinement through assertion methods that do not publish a new postcondition.

The local chain model keeps two responsibilities: redundancy of the targeted
assertion and reachability of links executed after an impossible assertion.
Those relations depend on kaly-tests failure ordering and are not reported by
native Mago. For non-generic releases it also approximates positive links as a
compatibility fallback. That fallback remains intentional, but it should be
re-evaluated and simplified once versions publishing the metadata are
widespread; it must not grow into a second type checker.

Chains are not treated like PHPUnit assertion sequences. kaly-tests methods
operate on the same immutable expectation value and execute in order. A
positive scalar or null expectation narrows the continuing chain, so the second
`toBeString()` here is redundant:

```php
expect($value)->toBeString()->toBeString();
```

`notToBeNull()` is tracked as a negative fact, so a repeated `notToBeNull()`
in the same continuing chain is redundant. When an earlier type expectation is
impossible, later chain links are unreachable and are not reported as
redundant. Nullable-union subtraction and object intersections are not
reconstructed locally. A partially overlapping `toBeInstanceOf()` therefore
contributes only reachability, non-null and object-required chain facts, so
some valid narrowing combinations remain intentionally unreported.

Value, emptiness, containment, count, key, string-content, filesystem,
comparison and exception expectations are outside the plugin's own diagnostic
target perimeter: the plugin does not report those methods as redundant. When
those methods publish `@this-out` metadata, their successful type preconditions
can still narrow the receiver consumed by a later targeted assertion through
native facts. Without that metadata, those preconditions are not reconstructed
locally.

## Runtime contracts and type provenance

Mago's SDK exposes semantic types and native type comparisons, but Mago 1.67.0
does not expose provenance on an inferred expression type: the resulting type
does not say whether it came from a native declaration, a PHPDoc contract or
flow-sensitive inference. The plugins therefore cannot automatically
distinguish a compiler-enforced local type from documentation about an
untrusted external boundary.

A diagnostic means “cannot fail according to Mago's semantic contract”, not
“this runtime validation is never useful”. Keep or intentionally suppress an
assertion when it validates a runtime boundary whose implementation may not
honor its documented type:

```php
/** @mago-expect analysis:kaly/phpunit/redundant-assertion — validates the remote SDK runtime contract. */
self::assertIsString($client->payload());
```

```php
/** @mago-expect analysis:kaly/kaly-tests/redundant-assertion — validates the remote SDK runtime contract. */
expect($client->payload())->toBeString();
```

Use the framework-specific identifier exactly as shown; suppressing one
framework does not suppress the other.

### Trusted-values mode

Consumers that intentionally validate documented external values can opt each
plugin independently into the same conservative perimeter:

```php
new PhpUnitRedundantAssertionPlugin(trustedValuesOnly: true);
new KalyTestsRedundantAssertionPlugin(trustedValuesOnly: true);
```

In this mode the plugins report only literals, direct call results and local
variables. A local variable is ignored when it has a matching `@var`,
`@phpstan-var` or `@psalm-var` docblock in the file, including the unnamed
assignment form, when Mago marks its type as by-reference, or when the file
contains reference syntax for that variable. Property reads, array-element
reads and other expression shapes are ignored because assertions on them often
validate runtime contracts rather than restate compiler-enforced facts.

For kaly-tests, the filter applies to the original `expect()` argument when
the explicit chain is visible. Generic expectation variables assigned earlier
are skipped in this mode because their original `expect()` argument is not
available to the targeted chain analysis. This is shared internal filtering
only; the plugins, diagnostics and activation remain framework-specific.

This mode is deliberately conservative and lexical where Mago does not expose
reference or provenance facts. It can miss genuinely redundant assertions, and
direct call results can still carry a type that originated in PHPDoc. Keep
using explicit suppression for those remaining boundary validations. For suites
dominated by boundary contract validation, prefer not enabling the
corresponding plugin.

## Verification

`make test-assertions` runs the framework-specific regression corpora. The
corpora cover positive and negative redundancy, mixed and unknown types,
nullable and union types, intersection types, aliases, static and instance
PHPUnit calls, inherited PHPUnit assertions, named arguments, unrelated
homonyms, user-defined methods, assertion casing, visibility-sensitive callbacks,
literal `assertTrue`/`assertFalse` conditions, trusted-values filtering of
named and unnamed `@var`/`@phpstan-var`/`@psalm-var` variables, references,
properties and array elements in both framework integrations, direct and
variable-held kaly-tests expectations in trusted-values mode, chain narrowing,
negation, impossible chain links, impossible instance intersections, generic
kaly-tests receivers, native `@this-out` narrowing of variable-held and
positive type chains, non-generic current API compatibility, warm-cache
invalidation after a cross-file type change, independent activation and
explicit suppression.

`make test-consumer-rules` also activates both plugins in a Composer consumer
that installs neither PHPUnit nor kaly-tests and verifies that analysis runs
without either framework package.
