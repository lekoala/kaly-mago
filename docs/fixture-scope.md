# Fixture lifecycle scope analysis

`Kaly\Mago\Lifecycle\FixtureScopeRule` is an opt-in analyzer plugin for
expensive shared-fixture operations. It reports diagnostic
`kaly/fixture-scope` when a configured operation is directly owned by a
lifecycle scope that runs once per test.

The rule does not know which application operation is expensive. The consumer
declares that boundary explicitly:

```php
<?php

require dirname(__DIR__) . '/vendor/autoload.php';

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create(
    analyzerPlugins: [
        new Kaly\Mago\Lifecycle\FixtureScopeRule(
            sharedFixtureMethods: [
                App\Fixtures\WorldSeeder::class . '::seed',
            ],
        ),
    ],
)))->run();
```

When architecture analysis is also enabled, use `KalyExtension::create()` rather
than manually constructing one extension with both plugins: the factory registers
the lifecycle hook through the single `kaly` architectural plugin so both plugin
surfaces can coexist while preserving the public `kaly/fixture-scope` diagnostic.

Register the worker as usual in `mago.toml`:

```toml
[extension-hosts.kaly]
command = ["php", ".mago/worker.php"]
```

## Diagnostic

Example:

```php
final class CatalogTest extends PHPUnit\Framework\TestCase
{
    protected function setUp(): void
    {
        $this->seeder->seed($profile); // kaly/fixture-scope
    }
}
```

The lifecycle diagnostic is a warning:

> Shared fixture construction inside a per-test lifecycle context.

Configuration is validated semantically after analysis. A target naming an
unknown class-like or method reports error `kaly/invalid-fixture-scope-target`
instead of silently making the rule ineffective; correct the configured
`Class::method` target or remove it. A class with `__call`
is treated as actionable because PHP can dispatch otherwise undeclared names
there; the analyzer cannot know which dynamic names the implementation accepts.

It means that the configured operation may be repeated for every test. Move it
to the appropriate shared scope or document why per-test construction is
intentional. The rule has no autofix because the correct lifecycle is an
application design decision.

An intentional exception should use Mago's explicit expectation/suppression
convention with a reason:

```php
/** @mago-expect analysis:kaly/fixture-scope — verifies per-test seed failure recovery. */
$seeder->seed($profile);
```

## Covered contexts

### PHPUnit

A direct call inside `setUp()` is reported when the containing class is
semantically resolved as `PHPUnit\Framework\TestCase` or one of its
descendants. Project base test classes and imported names are handled through
Mago's class ancestry and name resolution.

`setUpBeforeClass()` is not a per-test context and is not reported. Test bodies
are also outside the rule: testing or exercising the seeder itself can be a
legitimate reason to call it once.

### kaly-tests resources

A direct call inside the closure passed as the resource factory (argument 1) or
release callback (argument 2) of `Kaly\Tests\Resource\ResourceDefinitions::factory()`
is reported when its effective scope is `Scope::Test`. The scope may be omitted
(`Scope::Test` is the runtime default), explicit as `Scope::Test`, or imported
under an alias.

An explicit `Scope::Worker` argument is not reported. Positional, named,
parenthesized and aliased constants are recognized structurally. Dynamic or
unresolved scope expressions and calls using argument unpacking are not reported
because the analyzer cannot honestly classify their effective scope.

## Limits

The rule is intentionally narrow and static:

- only method calls natively resolved by Mago are candidates;
- indirect calls through helpers, callables, facades or data providers are not
  followed;
- a nested closure inside a lifecycle method is not treated as direct lifecycle
  ownership;
- dynamically computed resource scopes and argument unpacking are conservative
  false negatives;
- unknown receiver types are false negatives;
- the rule does not know wall-clock cost, query counts or whether a fixture is
  already cached. It enforces the lifecycle boundary chosen by the consumer.

These limits are preferable to reconstructing invocation graphs or PHP receiver
semantics inside the extension. Configure only operations whose inputs are
stable for a shared lifecycle and whose repetition would be structurally
expensive.

## Design constraints

The plugin uses Mago's targeted method resolution, complete analyzed syntax
snapshot, semantic expression types, resolved names and class ancestry. It does
not scan source text to identify methods or reimplement inheritance. PHPUnit and
kaly-tests are recognized by their public semantic types; neither framework is a
package dependency of kaly-mago.

The regression corpus is `tests/fixture-scope.php`. It executes local API
fixtures for PHPUnit and kaly-tests, proves positive and negative lifecycle
placement, inherited PHPUnit test classes, aliased `Scope` constants, omitted
scopes, worker scopes, named arguments, release callbacks, conditional and
unpacked-scope conservatism, magic-method dispatch and semantic invalid-target
diagnostics both in the standalone plugin and when composed with architectural
analysis.
