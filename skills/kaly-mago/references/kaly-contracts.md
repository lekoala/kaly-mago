# Kaly Mago contracts and rules

This reference describes the architecture surface integrated in Kaly Mago: `RestrictedTo`, `TestOnly`, `Sealed` and configurable build-time-only method boundaries. Check the installed package release before using an API in a consumer; this file is versioned with the implementation.

## Installation and activation

Install `lekoala/kaly-mago:^0.8` as a development dependency, choosing a release compatible with the project's Mago/PHP versions. Reviewed baseline: PHP ^8.3, Mago ^1.66.3. Do not silently update a consumer's dependencies.

```php
<?php
// .mago/worker.php
require dirname(__DIR__) . '/vendor/autoload.php';

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create(
    architecture: true,
)))->run();
```

```toml
[extension-hosts.kaly]
command = ["php", ".mago/worker.php"]
```

`KalyExtension::create(rules: [], analyzerPlugins: null, architecture: false)` defaults to the DI integration only. `architecture: true` enables the default architecture policy; an `ArchitecturePolicy` supplies explicit restrictions, categories and inventory settings. `analyzerPlugins: []` omits default DI analysis; custom lint rules are passed individually. All enabled architectural contracts are checked together. Inventory is optional. Configure the worker consistently with the project's existing commands.

No runtime dependency is necessary for attribute declarations merely present in source. Reflection that instantiates missing attribute classes (`newInstance()`) is not safe with `composer install --no-dev`. Verify framework scanning/warmup if relevant. Do not introduce runtime decorators or proxies for static contracts. Mago gets in-memory attribute stubs when architecture is enabled.

## RestrictedTo

```php
use Kaly\Mago\Attribute\RestrictedTo;

final class Account
{
    #[RestrictedTo(ChangeAccountEmail::class)]
    public function replaceEmail(string $email): void
    {
        // The narrow mutation primitive.
    }
}
```

The exact lexical caller class must be authorized. Declaring class, subclasses, same namespace, and tests are not implicitly authorized. Write `self::class` explicitly if needed. A closure belongs to its enclosing named method/function; a trait is its own lexical caller; anonymous classes cannot satisfy a named-class allowlist. Constructors and static methods can be annotated. Resolved first-class callable acquisition is checked like other body references. An empty `#[RestrictedTo]` denies all resolved callers (including direct test calls); it is not proof of framework-only invocation.

Use a consumer-owned policy when annotating the target would invert package dependencies or when restricting third-party methods:

```php
use Kaly\Mago\Architecture\ArchitecturePolicy;
use Kaly\Mago\Architecture\RestrictedCall;

$policy = new ArchitecturePolicy(
    restrictedCalls: [
        new RestrictedCall(
            target: [App\Network\Gateway::class, 'send'],
            allowedCallers: [App\Webhooks\WebhookDelivery::class],
            reason: 'Delivery owns this network operation.',
        ),
    ],
);
```

Pass `$policy` to `architecture:` in the worker. Multiple applicable local/inherited/external allowlists intersect, even to empty. Overrides cannot widen the inherited contract. Put the contract on the shared interface/parent declaration if polymorphic callers must be covered. A concrete-only restriction does not automatically cover an interface-typed edge.

External targets must be canonical declarations: if `OrderRepository` inherits `save()` from `Repository`, use `Repository::save()`, not the inherited receiver-specific name. This affects all receivers sharing that declaration. Likewise target the declaring trait, not a particular consuming class.

Diagnostics: `kaly/restricted-access`, `kaly/invalid-contract`. Enforcement uses Mago's resolved `Body` reference edges. Origins are declaration-level, repeated occurrences collapse, invocation and acquisition are not distinguished. Known limits: private-parent/child homonym resolution, interface contracts implemented through ambiguous shared inherited/trait declarations, unresolved dynamic accesses and reflection, untracked callable invocation, incomplete vendor analysis, alternative mutation paths. No claim of complete ownership or security. Behavioral tests should prove the authorized owner actually performs required effects and is atomic where necessary.

## BuildTimeOnlyRule

```php
use Kaly\Mago\Architecture\ArchitecturePolicy;
use Kaly\Mago\Architecture\BuildTimeOnlyRule;
use Symfony\Component\Routing\RouterInterface;

$policy = new ArchitecturePolicy(
    buildTimeOnly: new BuildTimeOnlyRule(
        methods: [[RouterInterface::class, 'getRouteCollection']],
        allowedDirectories: ['src/Infrastructure/CacheWarmer', 'tests'],
        allowedFiles: ['bin/compile-routes.php'],
    ),
);
```

The rule is consumer-owned configuration for methods reserved to compilation, warmup or generated-artifact production. Targets use the same `[SomeClass::class, 'method']` tuple representation as `RestrictedCall`. It has no framework dependency or framework-specific behavior; Symfony routing is only a documented use case. Diagnostics: `kaly/build-time-only` for a resolved runtime call and `kaly/invalid-build-time-only-target` for an unknown target.

Mago's native method targeting covers direct instance, null-safe, static and `parent::` calls. Interface and parent targets match implementations/subclasses, including indirect interface inheritance; receiver-specific inherited targets remain narrow. A union receiver is restricted when one resolved possibility is restricted, and overlapping targets collapse to one diagnostic. Unrelated homonyms are not matched. File and directory exemptions are separate, workspace-root anchored and normalize Windows separators; all methods in one rule share them. Dynamic method names, reflection, untracked callable invocation and transitive call-graph reasoning are outside the perimeter. Declare intermediate compiler methods explicitly when an application needs to protect successive boundaries. Vendor targets must be visible in Mago metadata, normally through `[source] includes`.

## TestOnly

```php
use Kaly\Mago\Attribute\TestOnly;

final class Container
{
    #[TestOnly]
    public function replace(string $id, object $service): void
    {
        // Test support escape hatch.
    }
}

#[TestOnly]
final class FakeClock implements ClockInterface {}
```

Configure categories explicitly, narrow categories before broader ones:

```php
use Kaly\Mago\Architecture\ArchitecturePolicy;

$policy = new ArchitecturePolicy(
    sourceCategories: [
        'fixture' => ['tests/Fixtures/'],
        'test-support' => ['tests/Support/'],
        'test' => ['tests/'],
        'production' => ['src/'],
    ],
    testSourceCategories: ['fixture', 'test-support', 'test'],
);
```

The first matching category wins. Plain directory prefixes respect segment boundaries, Windows separators are normalized, globs follow PHP `fnmatch`. Categories are not inferred from names. Only categories named in `testSourceCategories` authorize; undefined categories are configuration errors. `unclassified` is the report fallback, not implicit authorization. With no authorized categories, all analyzed references are unauthorized. Every symbol in an authorized file shares the file-based perimeter; separate production code from test helpers.

Targets: method, function, class, interface, trait, enum. Methods/functions use `Body` edges; class-likes use `Body` and `Signature` (parameter/property/return types, structural relationships when Mago records them). A production class depending on FakeClock in its signature is therefore not allowed, even without `new FakeClock()`. Method and class-like restrictions propagate to supported descendants. Do not annotate properties/constants/enum cases directly. Marking a caller TestOnly does not itself authorize that caller. RestrictedTo and TestOnly must both hold; tests are not otherwise exempt.

Diagnostics: `kaly/test-only-access`, `kaly/test-only-ambiguous-symbol`. Native symbol/member IDs may collide across class-like/function/constant or member kinds; ambiguous targets are rejected and ambiguous file origins fail closed rather than guessed. Rename homonyms if necessary. Unresolved references, unanalysed files and the documented ambiguous inheritance cases remain outside the guaranteed perimeter. Metadata discovery is native, not AST scanning.

## Sealed

```php
use Kaly\Mago\Attribute\Sealed;

#[Sealed(Success::class, Failure::class)]
interface Result {}

final class Success implements Result {}
abstract class Failure implements Result {}

final class NetworkFailure extends Failure {} // allowed through open branch
```

Only listed direct relationships may extend/implement the annotated class or interface. An unlisted abstract implementation or child interface is rejected. Each listed branch may be final, open or independently sealed. Indirect descendants through open branches are allowed; explicitly repeating `implements Result` is a native direct relation and needs authorization at the root. Multiple contracts apply independently. Resolved class aliases normalize to canonical identity. Enums may be listed as implementations, but enum/trait declarations cannot be sealed. Anonymous descendants cannot be listed by stable identity and are rejected.

Empty `#[Sealed]` closes direct inheritance; prefer PHP `final` on classes. The contract validates static positional class strings, existence and direct-descendant relationships; redundant use on a final class is invalid. Diagnostics: `kaly/sealed-violation`, `kaly/invalid-contract` (invalid PHP attribute targets can be diagnosed natively).

**Native-first distinction:** Mago `@sealed`/`@inheritors` share native permitted-inheritor metadata, allow abstract/trait intermediates and ancestor/trait matching, and participate in native type narrowing. Native annotations can restrict trait usage. Kaly Sealed is a strict direct-edge architectural policy with no inference or exhaustiveness claim. Prefer native semantics when they suffice. See [native usage](native-mago.md). Do not apply both automatically.

## Optional targeted inventory

```php
use Kaly\Mago\Architecture\ArchitecturePolicy;
use Kaly\Mago\Architecture\InventoryTarget;

$policy = new ArchitecturePolicy(
    inventoryTargets: [new InventoryTarget([App\Account\Account::class, 'replaceEmail'])],
    inventoryReportPath: 'build/architectural-inventory.json',
    sourceCategories: [
        'test' => ['tests/'],
        'production' => ['src/'],
    ],
);
```

It writes a deterministic report relative to the workspace for explicitly selected canonical methods. Inspect target policies, allowed/forbidden/unrestricted references, distinct origins, and coverage. It is not a full call graph or occurrence index; it does not prove there are no other write paths. Use it before adding restrictions or refactoring owners. Inventory alone is not enforcement.

## Independent lint rules

Register objects under `rules:`. Check the installed constructors before changing options. Prefer native config for unconditional generic bans; keep the Kaly rules for their specific semantics.

| Class under `Kaly\Mago\Rule` | Intended guarantee and important limits |
|---|---|
| `NoExitRule` | Only explicit process boundaries may exit/die; supports allowed files/directories and shebang behavior. Native probes show the function blacklist does not catch direct exit/die constructs on PHP 8.3/8.4 targets. |
| `NoDirectEnvironmentAccessRule` | Restrict direct environment reads (`getenv`, `$_ENV`, configured `$_SERVER` keys); inject configuration; dynamic keys are not guessed. |
| `NoAmbientStateMutationRule` | Restrict process-wide mutations to bootstrap; distinguish accessor read/null from setting a value (`umask`, `error_reporting`, etc.); unpacked arguments may be unknown. |
| `NoImplicitClockReadRule` | Restrict implicit wall-clock reads; explicit absolute dates/timestamps and unknown inputs are not automatically forbidden; inject `Psr\Clock\ClockInterface`. |
| `DisallowedPropertyNamesRule` | Consumer-owned exact property declaration names within source roots, per-name explanations and declaring class-like exceptions; syntax-only, no persistence/ORM inference, no default blacklist. Registering a non-empty policy activates it; the empty default reports nothing and Mago configuration can still disable it. Native `property-name` is casing-only and Guard has no property target. |
| `NoNestedArrayPipelineRule` | Readability-oriented limit on deeply nested array/list pipelines; prefer intermediate variables or a straightforward loop, active when registered for compatibility. |
| `NoSourceScanTestRule` | Architecture tests should not scan PHP source to assert source patterns; use Guard, lint or semantic contracts. Parser-invisible metadata may still require an explicit behavioral test. |
| `PreferListHelperRule` | Prefer the configured Kaly list helper for recognized reindexed filter patterns; no unsafe automatic predicate conversion. |
| `TplEscapedOutputRule` | Template-specific escaping and trusted HTML conventions; syntax-local and not a comprehensive XSS guarantee. |
| `ComplexConditionRule` | Experimental readability diagnostic for decisions heavily mixing logical conjunction/disjunction; disabled by default, advisory, no fixer. |
| `HiddenMutationRule` | Experimental readability diagnostic for embedded writes and verb-named potentially mutating calls in short-circuit decisions or value selections; disabled by default, heuristic for calls, no purity analysis. |
| `CivilDayDurationComparisonRule` | Experimental temporal readability diagnostic for `getTimestamp()` subtraction compared with day-sized second limits; disabled by default, no receiver/type or business-contract inference. |
| `ArtificialDayEndRule` | Experimental temporal readability diagnostic for literal `23:59:59` end-of-day construction in recognized APIs; disabled by default, no variable/constant or `86400 - 1` data-flow inference. |
| `AmbiguousMidnightBoundaryRule` | Experimental temporal readability diagnostic for direct ternary/match rewrites of minute-precision `00:00` to `24:00`; disabled by default, intermediate-variable rewrites are deliberate false negatives. |

Example clock rule:

```php
use Kaly\Mago\KalyExtension;
use Kaly\Mago\Rule\NoImplicitClockReadRule;

$extension = KalyExtension::create(
    rules: [new NoImplicitClockReadRule(
        sourceRoots: ['src', 'modules'],
        allowedFiles: ['src/Clock/SystemClock.php'],
    )],
    architecture: true,
);
```

Use the most specific justified exception. Do not suppress a clock warning by wrapping the same wall-clock read in an arbitrary helper. Prefer injected time and test the behavior deterministically. Do not claim syntax-only rules resolve arbitrary dynamic calls or cross-file homonyms. Readability rules are opt-in review signals: registering them does not activate an ordinary lint run unless they are explicitly selected or configured; see `docs/readability.md` before treating one as a gate. A dedicated readability worker should use `KalyExtension::createReadability()` so it can coexist with the ordinary extension host.

## SQL clock analyzer

`NoImplicitSqlClockReadRule` is an analyzer plugin, not a lint rule. It enforces the SQL half of the injected-clock policy at explicitly configured database execution sinks. Mago resolves the receiver and method target natively, including subclasses; the extension inspects only statically visible SQL at the call. Literals, statically visible document/interpolated-string and concatenation prefixes, fully static `sprintf`/`implode` compositions, and constants or variables whose literal value is exposed by Mago's native type inference are covered. Parameters, properties, method returns, unpacking, dynamic receivers, fragments after dynamic boundaries, clock tokens that end ambiguously at such a boundary, branch-split assignments and transitive helpers are deliberate false negatives.

The default PostgreSQL dialect reports database clock functions and keywords without matching placeholders, quoted identifiers, comments or ordinary quoted strings; PostgreSQL special date/time inputs such as `'now'::timestamptz` are the narrow quoted-string exception. `DEFAULT CURRENT_TIMESTAMP` is reported by default because it delegates later writes to the database clock; `allowColumnDefaults: true` remains the explicit persistence-decision escape. SQL sink configuration is explicit and strictly validated with `kaly/invalid-sql-clock-sink`; built-in third-party presets are optional method-name integrations, not package dependencies. Use `docs/sql-clock.md` for exact activation, dialect and adoption semantics.

## DI plugin

`kaly/di` checks explicit `Definitions::bind()` declarations with statically resolved class constants, incompatible implementation, unknown literal constructor parameter names and incompatible scalar/null/union types when overlap is impossible. Each inline binding is checked independently. Mixed/overlapping values, closures, dynamic arrays, incomplete hierarchy and later runtime overwrites are not fully verified. Keep native/runtime validation; do not make a blanket suppression to accommodate DI.

## References and evidence

- [Kaly Mago README](../../../README.md)
- [Architectural contracts](../../../docs/architectural-contracts.md)
- [Lint rules](../../../docs/rules.md)
- [Exploratory readability review](../../../docs/readability.md)
- [Readability evaluation evidence](../../../docs/readability-evaluation.md)
- [SQL clock analysis](../../../docs/sql-clock.md)
- [Native Mago contracts](../../../docs/native-mago-contracts.md)
- [Native capability audit](native-mago-audit.md)

The combined surface is the documentation baseline for this repository revision; exact package release contents should be verified in the consuming project.
