# Kaly Mago

Opinionated static analysis and lint rules for PHP applications.

Built for the Kaly ecosystem, usable with any PHP framework — or none.

Kaly Mago extends Mago with independently configurable rules for deterministic
code and testability, alongside a dedicated kaly-di integration.

Adopt the rules individually. No Kaly framework dependency is required.

## Installation

```sh
composer require --dev lekoala/kaly-mago:^0.4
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

## Architectural contracts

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

### Activation cadence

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

### `#[RestrictedTo]`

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

#### Composition and inheritance

Restrictions compose by intersection. An override cannot remove or widen a
contract declared on an interface or parent implementation. An external
`RestrictedCall` likewise cannot widen a local attribute: if the local
attribute allows `ChangeAccountEmail` and the external declaration allows only
`Importer`, the effective set is empty and every caller is reported.

Multiple applicable declarations are therefore meaningful. There is no
last-declaration-wins behavior.

#### Diagnostics and invalid declarations

Unauthorized access is `kaly/restricted-access` and includes the effective
authorized callers plus any configured reason. Unknown targets, unknown
authorized class-likes, malformed attribute arguments and unknown inventory
targets are `kaly/invalid-contract`. Malformed declarations are not guessed or
partially applied.

#### Analysis perimeter and limitations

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
  but Mago's current reference graph may resolve the edge to the child
  declaration. Without occurrence receiver metadata, enforcing it would also
  prohibit unrelated child-method access, so this case is explicitly not
  guaranteed;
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

### `#[TestOnly]`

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

#### Covered references and inheritance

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

### `#[Sealed]`

See [Native Mago contracts](docs/native-mago-contracts.md) for the native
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

#### Native capability assessment

Mago 1.66.3 already has partial native support in this area. Its analyzer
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

#### Sealed analysis perimeter and limitations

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

### Development-only installation and runtime attributes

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

### Targeted architectural inventory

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

### Representative use cases

Use `RestrictedTo` when an operation object or application service is the only
intended write path for a mutation primitive. Use external restrictions for an
application-owned boundary around a class that should not carry the attribute,
while remembering that intersections can intentionally close all access. Use
the inventory before tightening a boundary: identify actual reference origins,
fixtures and competing write paths, then encode the chosen perimeter explicitly.

## Rules

Rules are independent objects. Pass the ones you want to the extension:

```php
use Kaly\Mago\KalyExtension;
use Kaly\Mago\Rule\NoAmbientStateMutationRule;
use Kaly\Mago\Rule\NoDirectEnvironmentAccessRule;
use Kaly\Mago\Rule\NoExitRule;
use Kaly\Mago\Rule\NoImplicitClockReadRule;
use Kaly\Mago\Rule\NoNestedArrayPipelineRule;
use Kaly\Mago\Rule\NoSourceScanTestRule;
use Kaly\Mago\Rule\PreferListHelperRule;
use Kaly\Mago\Rule\TplEscapedOutputRule;

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create(
    rules: [
        new NoExitRule(),
        new NoDirectEnvironmentAccessRule(),
        new NoAmbientStateMutationRule(),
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

### `kaly/no-direct-environment-access`

Production code receives configuration as an input; it does not read process
environment state implicitly. The rule reports:

```php
getenv();
getenv('DATABASE_URL');
$secret = $_ENV['APP_SECRET'];
```

`$_SERVER` mixes server-provided environment values with HTTP request data, so
only configured keys are reported:

```php
new NoDirectEnvironmentAccessRule(
    sourceRoots: ['src', 'modules'],
    allowedDirectories: ['src/Configuration'],
    serverKeys: ['APP_ENV', 'DATABASE_URL'],
);
```

With that configuration, `$_SERVER['APP_ENV']` is reported while
`$_SERVER['HTTP_HOST']` is not. A dynamic server key is not guessed. Function
names follow the same resolution rules as the other rules, including aliases
and local homonyms. The access functions are configurable through `functions`
and default to `['getenv']`.

### `kaly/no-ambient-state-mutation`

Process-wide runtime state belongs to an explicit bootstrap boundary. The rule
reports mutations such as:

```php
putenv('FEATURE_ENABLED=1');
date_default_timezone_set('Europe/Brussels');
setlocale(LC_ALL, 'fr_BE');
chdir('/tmp');
ini_set('memory_limit', '-1');
```

Unlike a broad disallowed-function list, the rule understands accessors whose
first argument decides whether they mutate state:

```php
error_reporting();          // read: accepted
error_reporting(null);      // read: accepted
error_reporting(E_ALL);     // mutation: reported
umask();                    // read: accepted
umask(0);                   // mutation: reported
mb_internal_encoding();     // read: accepted
mb_internal_encoding('UTF-8'); // mutation: reported
```

Unpacked arguments are left alone because a lint rule cannot prove their
arity. Configure bootstrap boundaries and adapt the function lists when the
application has a different process-boundary policy:

```php
new NoAmbientStateMutationRule(
    sourceRoots: ['src', 'modules'],
    allowedDirectories: ['src/Bootstrap'],
    mutatingFunctions: ['putenv', 'date_default_timezone_set', 'setlocale', 'chdir', 'ini_set', 'ini_alter', 'ini_restore'],
    accessorFunctions: ['error_reporting', 'umask', 'mb_internal_encoding'],
);
```

### `kaly/no-implicit-clock-read`

Production code receives time as an input; it does not read the wall clock
implicitly. The rule reports:

```php
new DateTimeImmutable();
new DateTime();
new DateTimeImmutable('now');
new DateTimeImmutable('+1 day');
time();
date('Y-m-d');
strtotime('+1 day');
```

It does not report parsing (`createFromFormat`, an absolute date string) or a
value passed from outside, because those do not prove a clock read:

```php
new DateTimeImmutable($value);
new DateTimeImmutable('2026-01-01');
DateTimeImmutable::createFromFormat('Y-m-d', '2026-01-01');
date('Y-m-d', $timestamp);
strtotime('+1 day', $timestamp);
strtotime('2026-01-01');
```

`date()` and `gmdate()` format the current time unless their `timestamp`
argument is present and non-null. `strtotime()` is reported only when a
relative datetime literal has no explicit non-null `baseTimestamp`; a variable
input is not guessed. The function lists are configurable through
`formattingFunctions` and `relativeTimeFunctions`.

A clock implementation is allowed to read the system clock through
`allowedFiles` or `allowedDirectories`:

```php
new NoImplicitClockReadRule(
    sourceRoots: ['src', 'modules'],
    allowedFiles: ['src/Clock/SystemClock.php'],
    forbiddenFunctions: ['time'],
    formattingFunctions: ['date', 'gmdate'],
    relativeTimeFunctions: ['strtotime'],
);
```

`forbiddenFunctions` reports every call to the configured function, with or
without arguments. Add `microtime` there only if measurement helpers are part
of the same application clock policy.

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

### `kaly/tpl-escaped-output`

Plain PHP templates render `<?= $x ?>` raw. This rule reports every dynamic
output expression (`<?= … ?>`, `echo`, `print`) that is not explicitly
escaped or trusted HTML, so accidental unescaped output shows up in the
editor and in CI instead of in production.

```php
<?= $item['title'] ?>            // reported
<?= $v->e($item['title']) ?>     // accepted
<?= $v->each($posts, 'post') ?>  // accepted
```

Safe output is:

- literals, `(int)`/`(float)`/`(bool)` casts, and bool/int/float results
  (comparisons, logic, arithmetic);
- concatenation, `??`, ternaries, matches and interpolated strings whose
  output parts are all safe;
- `htmlspecialchars()` / `htmlentities()` (configurable);
- calls on the known view variable (`$v` by default, or any variable
  documented `@var` as `\Kaly\Tpl\HtmlView` in the same file): the string
  escapers `e()`, `attr()`, `url()`, `classes()` and the Html-returning
  `attrs()`, `json()`, `styleVars()`, `html()`, `raw()`, `date()`, `time()`,
  `datetime()`, `money()`, `number()`, `percent()`, `duration()`, `inc()`,
  `each()`, `block()`, `stack()`, `content()`;
- values documented `@var` as `\Kaly\Tpl\Html` (or int/float/bool),
  `new Html(...)`, `Html::trusted(...)`;
- local variables whose latest preceding assignment in the same file is
  itself safe.

`$v->title()` is deliberately **not** accepted: it returns the stored
title unescaped. The void helpers `layout()`, `start()`, `push()`, `end()`
are not output helpers.

Limits, by design:

- A lint rule sees one file at a time. An `Html` value returned by an
  application helper in another file cannot be traced; document it with a
  local `@var \Kaly\Tpl\Html $x`, or it is reported.
- `foreach` targets and parameters are unsafe unless reassigned safely.
- Escaping is context-dependent. This rule does not claim XSS protection
  and does not distinguish HTML text, attribute, URL, JS or CSS contexts:
  `e()` inside `href="…"` does not validate the scheme — use `url()`.

Only `.phtml` files are checked by default:

```php
new TplEscapedOutputRule(
    extensions: ['phtml'],                 // templates; [] checks every file
    // trustedHtmlClass: 'Kaly\\Tpl\\Html',
    // escapingFunctions: ['htmlspecialchars', 'htmlentities'],
    // viewVariable: 'v',
)
```

The rule's method lists are the shared kaly-tpl output policy; a future
debug-time runtime check in kaly-tpl should reuse the same vocabulary.

## Analyze kaly-tpl views with Mago

Mago can read `.phtml` files using its native PHP analyzer. Include the
directories that hold your templates and add `phtml` to the source
extensions. The full consumer setup — worker, extension host, template
extensions, and the two exclusions templates need — is:

```php
// .mago/worker.php
<?php

require dirname(__DIR__) . '/vendor/autoload.php';

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create(
    rules: [new Kaly\Mago\Rule\TplEscapedOutputRule()],
)))->run();
```

```toml
version = "1.66"
php-version = "8.4"

[source]
paths = ["src", "modules", "templates"]
includes = ["vendor"]
extensions = ["php", "phtml"]
# kaly scaffold stubs under vendor are templates, not PHP: parsing them
# only produces noise.
excludes = ["**/scaffold/**"]

[extension-hosts.kaly]
command = ["php", ".mago/worker.php"]

[linter.rules.strict-types]
exclude = ["**/*.phtml"]
```

That configuration is the price of entry for the lint track: a worker
file, an extension-host entry, `.phtml` in `extensions`, a `strict-types`
exclusion for templates, and a scaffold exclusion under `vendor`. A
runtime check inside kaly-tpl would need none of it, but would only cover
templates that actually render.

In a development environment, enable `ViewEngine::debug()` and
`ViewEngine::autoDocblock()`, then render the views you want to analyze. kaly-tpl
writes PHPDoc for the observed variables, including the view helpers, globals
and shared capabilities. You can also supply the `@var` annotations by hand.
Run `vendor/bin/mago analyze` and `vendor/bin/mago lint`.

Since Mago 1.65 the analyzer accepts a direct echo of a `Kaly\Tpl\Html`
value (`Stringable`), which older versions rejected; the `(string)` cast
workaround is no longer needed. Note that type analysis is not an escaping
check: with `@var array{title: string} $item`, `<?= $item['title'] ?>`
analyzes cleanly while remaining unescaped — that is what
`kaly/tpl-escaped-output` reports.

## Development

Run `make install`, then `make test` for the full validation gate. Composer
installs and updates dependencies but does not own the development task
catalog; `make help` lists the available targets.

`make test-suite` runs the binding, rule, architecture, source-category and inventory corpora.
The rule and architecture corpora create throwaway Mago workspaces for every
case and check exact diagnostics and locations. The inventory corpus also
checks a deterministic reference-edge report and a partial source change.
Focused targets such as `make test-rules`, `make test-architecture`,
`make test-source-categories` and `make test-inventory` run one corpus at a
time.

The consumer tests install the package into a temporary Composer project and
load the worker through that project's own autoloader. The rules-only consumer
target installs **no Kaly package at all**: it proves that the rules are usable
outside the ecosystem. `make test-consumer-architecture` proves the
architectural analyzer in a real consumer and verifies that production code
still runs without the development-only package.

The binding corpus uses a kaly-di checkout that supports the third argument to
`bind()`. The default source directory is `../kaly-di/src`. Set `KALY_DI_PATH`
to use a different checkout.
