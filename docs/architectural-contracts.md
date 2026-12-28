# Architectural contracts

Architectural analysis is opt-in and runs in Mago's analyzer. It adds no runtime
machinery: attributes are static metadata, enforcement happens during
`mago analyze`, and production code does not load an interceptor or proxy.

Enable it in the worker:

```php
(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create(
    analyzerPlugins: [], // optional; keeps the kaly-di integration out when empty
    architecture: true,
)))->run();
```

When the application needs external restrictions or an inventory, pass a policy
instead of `true`:

```php
use Kaly\Mago\Architecture\ArchitecturePolicy;
use Kaly\Mago\Architecture\RestrictedCall;

$policy = new ArchitecturePolicy(
    restrictedCalls: [
        new RestrictedCall(
            target: [App\Network\Gateway::class, 'send'],
            allowedCallers: [App\Webhooks\WebhookDelivery::class],
            reason: 'Network access is owned by webhook delivery.',
        ),
    ],
);

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create(
    analyzerPlugins: [],
    architecture: $policy,
)))->run();
```

## Activation cadence

Architectural analysis is independent of the other rules. When it is disabled,
the plugin is not registered and there is no architectural overhead. When it is
enabled, every declared local and external contract is enforced; there is no
partial mode. Inventory export is independent and happens only when
`inventoryReportPath` is configured.

A practical setup is therefore to keep the fast, non-architectural analysis in
the tightest feedback loop and run architectural analysis in a pre-push,
pull-request, or CI job. Prefer reliability over speculative performance
shortcuts. If incremental guarantees are ever in doubt for a critical gate, run
a clean complete analysis there.

The useful comparison is not only wall-clock overhead versus Mago alone. Also
consider the time needed to detect a violation, review time avoided,
regressions prevented, architectural instructions that become mechanically
checkable, and hand-written architectural tests that become unnecessary. A few
seconds of analysis can be inexpensive when it prevents a long investigation.

## Build-time-only methods

`BuildTimeOnlyRule` declares method calls reserved for compilation, warmup or
other build-time phases. The invariant is framework-independent: consume the
compiled artifact at runtime instead of repeating an expensive discovery or
introspection operation.

```php
use Kaly\Mago\Architecture\ArchitecturePolicy;
use Kaly\Mago\Architecture\BuildTimeOnlyRule;
use Symfony\Component\Routing\RouterInterface;

$policy = new ArchitecturePolicy(
    buildTimeOnly: new BuildTimeOnlyRule(
        methods: [
            [RouterInterface::class, 'getRouteCollection'],
        ],
        allowedDirectories: [
            'src/Infrastructure/CacheWarmer',
            'tests',
        ],
        allowedFiles: ['bin/compile-routes.php'],
    ),
);
```

Pass that policy through `architecture:` as shown above. Method targets use the
same `[SomeClass::class, 'method']` tuple representation as `RestrictedCall`.
The object is configuration for the semantic architectural analyzer, not a
syntax-only linter rule passed through `rules:`. The rule is explicit and
opt-in; Kaly Mago has no dependency on Symfony or another framework and does
not activate this perimeter implicitly.

A resolved runtime call is reported as `kaly/build-time-only`:

> This method is restricted to build-time contexts. Move the operation to a
> compilation or warmup phase and consume its generated result at runtime.

Typical candidates are framework operations whose result can be generated once
and then consumed cheaply:

| Operation | Runtime alternative |
|---|---|
| `RouterInterface::getRouteCollection()` | Compiled route metadata |
| Service discovery by reflection | Generated service definitions |
| Scanning controller attributes | Compiled routing table |
| Template discovery on disk | Generated template registry |
| SQL schema introspection used to generate code | Generated schema metadata |

These operations can be legitimate at runtime in some applications. That is why
the methods and their exemptions are configuration rather than framework
conventions hard-coded in Kaly Mago. Use `RestrictedCall` when ownership is a
set of exact caller classes; use `BuildTimeOnlyRule` when the boundary is a
build-time source area such as a warmer, compiler or test suite.

Instance, null-safe, static and `parent::` calls are covered when Mago
resolves them. Configured interfaces and parent classes also match their
implementations and subclasses, including indirect interface inheritance, through
Mago's native method-target resolution. A union receiver is restricted when one
of its resolved possibilities is restricted. A receiver-specific inherited target
such as `ChildScanner::scan()` remains narrow: it covers that child receiver
without widening the restriction to the parent. Overlapping restrictions for the
same resolved call collapse to one diagnostic. Method and class names follow
PHP's case-insensitive resolution; unrelated homonymous methods are not matched.

File and directory exemptions are separate and anchored at the workspace root.
`tests` matches `tests/Runtime/CompileTest.php` but not `src/Module/tests/`;
`src/Infrastructure/CacheWarmer` matches nested files below that directory but
not `src/Nested/Infrastructure/CacheWarmer`. Windows separators are normalized.
Use the narrowest boundary that actually owns compilation or warmup.

Unknown class-like or method targets are `kaly/invalid-build-time-only-target`.
Targets in vendor packages must be visible in Mago's metadata, normally through
an appropriate `[source] includes` entry.

The perimeter is deliberately narrow in this first version:

- only direct method and static-method calls resolvable by Mago are checked;
- dynamically constructed method names, reflection and invocation after an
  untracked callable boundary are outside the guarantee;
- there is no transitive call-graph analysis and no attempt to prove that every
  compilation-like operation is absent from runtime;
- every method in one rule shares the same file and directory exemptions;
  separate per-method compilation scopes are not part of this version;
- an explicit `#[BuildTimeOnly]` attribute is not part of this version.

The rule therefore protects declared build-time boundaries at identifiable call
sites; it does not prove a global runtime-purity property. Applications can
protect successive boundaries explicitly without call-graph analysis. For
example, if a warmer exposes `RouteCompiler::compile()`, declaring that method
as build-time-only prevents runtime controllers from calling the compilation
boundary indirectly:

```php
methods: [
    [RouterInterface::class, 'getRouteCollection'],
    [RouteCompiler::class, 'compile'],
],
```

## `#[RestrictedTo]`

`RestrictedTo` declares the exact class-like callers authorized to use a method,
constructor, or static method:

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

`ImportAccounts` cannot bypass the operation:

```php
$account->replaceEmail($email); // kaly/restricted-access
```

Formally, a restricted method may only be referenced from explicitly authorized
lexical callers within Mago's resolved reference graph.

Authorization is deliberately exact. The analyzer does **not** implicitly
authorize the declaring class, subclasses of an authorized caller, classes in
the same namespace, tests, or unrelated collaborators. Write `self::class` when
the declaring class is intentionally authorized. Test code follows the same
contract as production code.

An empty `#[RestrictedTo]` authorizes no PHP caller. This can be useful when an
inheritance hierarchy intentionally closes a member or when an external policy
is expected to intersect to empty; it is not silently rewritten as a
configuration error.

Constructor restrictions apply to `new` expressions:

```php
final class Document
{
    #[RestrictedTo(DocumentFactory::class)]
    public function __construct()
    {
    }
}
```

First-class callable acquisition is an access even when the callable is invoked
elsewhere:

```php
$callback = $document->seal(...); // checked as a resolved reference
```

### Composition and inheritance

Restrictions compose by intersection. An override cannot remove or widen a
contract declared on an interface or parent implementation. An external
`RestrictedCall` likewise cannot widen a local attribute: if the local
attribute allows `ChangeAccountEmail` and the external declaration allows only
`Importer`, the effective set is empty and every caller is reported.

Multiple applicable declarations are therefore meaningful. There is no
last-declaration-wins behavior.

### Diagnostics and invalid declarations

Unauthorized access is `kaly/restricted-access` and includes the effective
authorized callers plus any configured reason. Unknown targets, unknown
authorized class-likes, malformed attribute arguments and unknown inventory
targets are `kaly/invalid-contract`. Malformed declarations are not guessed or
partially applied.

### Analysis perimeter and limitations

The implementation intentionally uses Mago's final native reference graph as its
source of truth. It does not parse PHP a second time, reconstruct lexical call
sites, or implement another receiver-resolution engine. `RestrictedTo` only
treats reference edges that Mago classifies as body references as enforcement
candidates; unrelated structural edges such as inheritance or override metadata
are not access. `TestOnly` uses the narrower reference-kind contract documented
in its own section.

This gives symbol-level architectural enforcement with less precision than an
occurrence analyzer:

- diagnostics are attached to the originating method or function declaration,
  not to each individual call-site line;
- repeated accesses from the same origin to the same target collapse to one
  native reference edge;
- invocations and first-class callable acquisitions are both references and
  are not distinguished;
- targets are canonical resolved declarations, not the class syntactically
  named by the receiver expression.

Authorization remains exact and lexical. Closure bodies belong architecturally
to the enclosing named function or method. A trait method's lexical caller is
the trait and must be authorized explicitly if it performs the access. An
anonymous class has no stable lexical caller name and therefore cannot satisfy
class-based authorization.

External restrictions are declaration-level contracts. Configure the canonical
declaration itself. For example, when `OrderRepository` inherits `save()` from
`Repository`, targeting `OrderRepository::save()` is rejected as
receiver-specific; target `Repository::save()` instead. That declaration-level
contract then applies consistently across sibling repositories sharing the
same declaration. The same rule applies to trait methods used by classes:
target the trait declaration, not one consuming class.

Instance methods, static methods, constructors, null-safe access and resolved
first-class callables are covered when Mago records them as resolved body
references. The following remain outside the guaranteed perimeter:

- interface contracts inherited through a base method or trait declaration
  that is not itself limited to implementers: canonical references cannot
  distinguish implementing receivers from unrelated users of the same shared
  declaration, so the contract is enforced on the interface declaration and on
  unambiguous overriding implementations, not claimed for that ambiguous
  shared declaration;
- private parent methods when the child declares a homonymous method: PHP
  scope rules can select the parent private method inside the parent scope,
  while an explicit child static call selects the child declaration. Mago's
  canonical reference graph does not carry the occurrence receiver metadata
  needed to distinguish those cases and current versions may expose both
  declarations. Enforcing the parent target could therefore prohibit
  unrelated child-method access, so this case is explicitly not guaranteed;
- dynamically constructed method names, class names or callables;
- unresolved array/string callables and runtime reflection;
- invocation of a callable after it crosses an untracked boundary;
- mutation through other properties or methods of the same object.

A restriction declared only on a concrete implementation is not applied to a
reference that Mago resolves to an interface or parent declaration. Declare
shared contracts on the interface or parent declaration when polymorphic
callers must be constrained. Conversely, once declared there, inheritance
composition prevents implementations from weakening them.

References into vendor declarations are available only when the relevant
vendor sources are part of Mago's analysis source, for example through a
targeted `[source] includes` entry. Merely having vendor metadata available
for type analysis is not enough for the reference graph to expose every edge.

`RestrictedTo` is an architectural access contract, not a complete
mutation-ownership, encapsulation, or security mechanism. It does not protect
against reflection or dynamically constructed access.

## `#[TestOnly]`

`TestOnly` marks a method, function, class, interface, trait or enum as available
only from explicitly configured test source categories:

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

#[TestOnly]
final class FakeClock implements ClockInterface
{
}
```

A production caller is reported even when it never instantiates the test-only
class itself:

```php
final class OrderService
{
    public function __construct(
        private FakeClock $clock, // kaly/test-only-access
    ) {}
}
```

The test perimeter is file-based and explicit. It reuses `sourceCategories`,
while `testSourceCategories` selects which of those categories are authorized to
reference test-only symbols:

```php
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

Category matching remains ordered and the first match wins. Plain directory
prefixes respect path segment boundaries: `tests` matches `tests/Factory.php`
but not `testsupport/Factory.php`. Windows directory separators are normalized
before matching. Glob patterns use PHP's native `fnmatch` semantics. Categories
are never inferred from class or file names. `fixture`, `test-support` and
`production` above are only examples; choose names and paths that match the
application. A category not listed in `testSourceCategories` is descriptive only
and is not authorized. `unclassified` is only the report fallback for unmatched
files, not an implicit test perimeter. When no test source category is
configured, every reference from analyzed source is unauthorized. Referencing an
undefined category is a configuration error.

A class annotated `TestOnly` is not automatically an authorized caller. Test
code also receives no exemption from other contracts: `TestOnly` and
`RestrictedTo` compose independently, and both must be satisfied.

### Covered references and inheritance

The initial implementation deliberately uses only native reference kinds:

- methods and functions: `body` references, including invocations and resolved
  first-class callable acquisition;
- class-like symbols: `body` references plus `signature` references, covering
  parameter, property and return type declarations and structural dependencies
  such as `extends` or `implements` when Mago records them in the graph.

Method-level contracts propagate through the same canonical inheritance
expansion as `RestrictedTo`, including unambiguous interface implementations.
Class-like contracts also apply to descendants known to Mago's codebase: a
production implementation or subclass cannot widen a test-only interface or
parent contract.

Mago can emit both an enclosing-class dependency edge and a more precise member
edge for the same class reference. The plugin reports the member-level origin
in that case instead of duplicating the same architectural violation.

The following remain outside the guaranteed perimeter:

- properties, constants and enum cases as direct annotated targets (the
  attribute does not target them), although their type references to an
  annotated class are covered as class references;
- inherited interface methods whose implementation is an ambiguous inherited
  or trait-shared declaration, under the same canonical-reference limitation
  documented for `RestrictedTo`;
- private parent methods when the child declares a homonymous method, under
  the same parent-scope/child-static-access limitation documented for
  `RestrictedTo`;
- dynamically constructed symbols, runtime reflection and references Mago cannot
  resolve;
- references in files outside Mago's analysis source.

Mago's public reference graph uses strings for class-like, function and constant
symbols without a symbol-kind discriminator. If several of those symbol kinds
share the same fully qualified name, exact attribution is impossible without
reconstructing PHP semantics. Kaly therefore refuses to enforce a `TestOnly`
target whose name is ambiguous (`kaly/test-only-ambiguous-symbol`) and treats an
ambiguous reference origin as unauthorized rather than guessing. The same
conservative rule applies to homonymous methods, class constants and enum cases
represented by the same member identifier. Rename one of the colliding symbols
to make the contract enforceable.

Because authorization is file-based, every symbol in an authorized test file is
inside the test perimeter. Keep test helpers and production code in separate
files and directories. Class and function attribute discovery currently uses
native declaration metadata scans because Mago does not yet expose an
attribute-filtered class/function query; no local AST scan is performed.

## `#[Sealed]`

See [Native Mago contracts](native-mago-contracts.md) for the native
`@inheritors`/`@sealed` capabilities and the decision criteria between those
annotations and this attribute.

`Sealed` declares which class-like declarations may directly extend a class or
implement/extend an interface:

```php
use Kaly\Mago\Attribute\Sealed;

#[Sealed(Success::class, Failure::class)]
interface Result
{
}

final class Success implements Result
{
}

abstract class Failure implements Result
{
}
```

Only direct relationships are checked. `Failure` may remain deliberately open:
a `NetworkFailure` extending it is an indirect descendant of `Result` and is
not prohibited by `Result`'s contract. When a branch needs its own boundary,
declare `Sealed` on that branch too; nested contracts compose through their
direct relationships. A permitted declaration may itself be final, sealed, or
open. If an indirect descendant explicitly repeats `implements Result`, Mago's
native metadata records that declaration as a direct implementation of the
root contract, so it must be authorized there.

Authorization uses exact class-like identities after normalizing each
permission to the declaration it resolves to; a `class_alias()` therefore
names the same canonical declaration rather than a second contract identity. A
homonymous class in another namespace is different, and an indirect descendant
is never mistaken for the permitted direct declaration. Interface-to-interface
inheritance and classes implementing several sealed interfaces are checked
independently. Enums may be permitted implementations, but cannot themselves
be sealed because they cannot have descendants. Anonymous classes have no
stable class-like identity that can be listed usefully, so an anonymous
implementation of a sealed interface is a violation.

An empty `#[Sealed]` permits no direct extension or implementation. For a
class, `final` is normally the clearer primitive and applying `Sealed` to a
final class is reported as redundant. For an interface, PHP has no equivalent
`final` declaration, so an empty contract can deliberately close the interface
inside the analyzed codebase.

The contract is static metadata only. It does not make a hierarchy exhaustive,
does not infer algebraic data types, does not affect `match`, and performs no
runtime enforcement.

Unauthorized direct inheritance is `kaly/sealed-violation` and points both at
the descendant declaration and at the sealed contract. Unknown permitted
class-likes, malformed arguments, permitted declarations that are not direct
descendants, use on a trait or enum, and redundant use on a final class are
`kaly/invalid-contract`. Using the attribute on a function, method, property
or other non-class-like target is rejected natively because the attribute is
declared with `Attribute::TARGET_CLASS`.

### Native capability assessment

Mago 1.67.0 already has partial native support in this area. Its analyzer
recognizes both PHPDoc spellings `@sealed` and `@inheritors` as the same
native inheritance annotation and reports `invalid-extend` or
`invalid-implement`; Guard structural rules can also require positive
constraints such as `must-extend` or `must-implement`. The capability is
therefore not absent natively. The difference is semantic: those capabilities
do not provide this declaration-level contract:

- native permissions are matched against the descendant or one of its parent
  classes, parent interfaces, or used traits rather than strictly against
  direct parentage;
- abstract classes and traits pass the immediate native permission check, so
  unauthorized intermediate branches are not rejected at their own declaration
  in the way this contract requires;
- interface-to-interface inheritance is not diagnosed natively, while
  `#[Sealed]` treats it as a direct inheritance relationship;
- permissions are not validated as direct declarations, because that is
  outside the native annotation's semantics;
- the annotation has no useful empty form for explicitly permitting no direct
  descendants;
- Guard's positive inheritance constraints cannot express the negative closed
  set "only these declarations may directly inherit".

`Sealed` therefore fills a narrower gap instead of delegating to Guard or
reconstructing PHP semantics. `ClassLikeMetadata` exposes the direct parent
class and direct parent interfaces, while
`Codebase::getMultipleDirectClassDescendants()` exposes the inverse direct
relationships used for enforcement. Annotated declarations are discovered by
scanning that same native metadata; no PHP source is parsed again.

### Sealed analysis perimeter and limitations

Once a contract is discovered, enforcement is codebase-wide: direct descendants
in other files and packages, including vendored sources exposed through Mago,
are checked. As with other architectural contracts, merely installing a vendor
package is not enough when its sources are outside Mago's merged metadata;
expose them through the appropriate source configuration. The regression corpus
covers cross-file, cross-package, warm-incremental and fresh-complete
analysis, including changing only the permitted-descendant list while
descendant files remain untouched.

The SDK has no attribute-indexed class-like query. The prototype therefore
performs a batched enumeration of Mago's native class-like metadata. That
keeps package-owned contracts working without a secondary PHP analyzer, but its
cost is linear in the merged codebase even when few declarations use `Sealed`.
This cost belongs to the explicitly opt-in architectural analysis; if Mago adds
a native attribute-indexed class-like query, it should replace the enumeration.

Dynamic inheritance cannot exist in PHP's declarations, but unresolved or
incomplete hierarchy metadata remains Mago's responsibility. If Mago reports an
incomplete hierarchy, this contract inherits that limitation rather than
guessing missing relationships.

## Development-only installation and runtime attributes

Install the package with `composer require --dev`. PHP does not autoload an
attribute class merely because executable code carries that attribute. After
`composer install --no-dev`, production code using `#[RestrictedTo]`,
`#[TestOnly]` or `#[Sealed]` continues to run as long as nothing reflects
and instantiates the attribute. Reading attribute metadata with
`Reflection*::getAttributes()` without `newInstance()` does not require the
class; instantiating it does.

During analysis the extension registers an in-memory declaration of those
attributes. This is not runtime machinery and is not autoloaded by production
code; it only prevents consumers that do not index `vendor` from receiving a
spurious unknown-attribute diagnostic. Indexed vendor sources use the same
signature, so consumers can keep either source layout.

## Targeted architectural inventory

The inventory is an optional discovery report for explicitly selected methods.
It never emits a diagnostic merely because a symbol has many callers.

```php
use Kaly\Mago\Architecture\ArchitecturePolicy;
use Kaly\Mago\Architecture\InventoryTarget;

$policy = new ArchitecturePolicy(
    inventoryTargets: [
        new InventoryTarget([App\Account\Account::class, 'replaceEmail']),
    ],
    inventoryReportPath: 'build/architectural-inventory.json',
    sourceCategories: [
        'fixture' => ['tests/Fixtures/'],
        'test' => ['tests/'],
        'production' => ['src/'],
    ],
);
```

Relative report paths are written below the analyzed workspace. Source
categories are explicit ordered path prefixes or glob patterns; the first match
wins. Categories are never inferred from class names. Unmatched files are
`unclassified`. In the inventory they are informational only; only
`testSourceCategories` turns selected categories into an enforcement perimeter
for `TestOnly`.

The JSON report is deterministic and has schema
`kaly-mago/architectural-contract-report@1`. For every selected symbol it
contains:

- `references`: native resolved body-reference edges, with canonical target,
  origin type/label/class, declaration location, authorization state and
  source category;
- `targetPolicies`: each canonical target with its applicable local and
  external declarations plus that target's own effective caller intersection
  (`null` means unrestricted; policies are never merged across targets);
- `summary`: reference-edge, authorized/unauthorized/unrestricted and distinct
  origin counts;
- top-level `coverage`: explicit limitations.

The report is a projection of native reference edges, not an occurrence
inventory. It does not rescan source files and does not reconstruct exact call
sites. `occurrences` is explicitly `not-available`; access forms are not
distinguished; receiver identity is limited to canonical declarations; dynamic
references and source-package classification are unknown or unavailable. If a
configured inventory target is receiver-specific, it is rejected with the same
rule as an external restriction.

Enforcement does not keep cross-run contract state; each analyzer run resolves
the current metadata again. The integration corpus covers adding a restriction,
removing an authorized caller, changing an external restriction, and adding or
removing `TestOnly` without touching the caller file, then compares warm
diagnostics with a fresh analysis.
Report collection reads the final merged project analysis, so references in
unchanged files remain present after a partial source change. The report query
runs only when `inventoryReportPath` is configured.

## Representative use cases

Use `RestrictedTo` when an operation object or application service is the only
intended write path for a mutation primitive. Use external restrictions for an
application-owned boundary around a class that should not carry the attribute,
while remembering that intersections can intentionally close all access. Use
the inventory before tightening a boundary: identify actual reference origins,
fixtures and competing write paths, then encode the chosen perimeter explicitly.
