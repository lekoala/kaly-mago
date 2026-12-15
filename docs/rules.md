# Lint rules

Rules are independent objects. Pass the ones you want to register to the
extension. Most rules activate when registered. `NoNestedArrayPipelineRule` is
readability-oriented but keeps that activation behavior for compatibility. The
five exploratory readability rules at the end of this page are deliberately
disabled by default: registering them makes them selectable without turning the
ordinary lint run into a readability gate.

```php
use Kaly\Mago\KalyExtension;
use Kaly\Mago\Rule\DisallowedPropertyNamesRule;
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
        new DisallowedPropertyNamesRule(
            sourceRoots: ['src/Domain'],
            properties: ['updatedAt' => 'Use an explicit domain timestamp or revision.'],
        ),
        new NoSourceScanTestRule(),
        new PreferListHelperRule(),
        new NoNestedArrayPipelineRule(),
        new TplEscapedOutputRule(),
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

## `kaly/no-exit`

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

## `kaly/no-direct-environment-access`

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

## `kaly/no-ambient-state-mutation`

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

## `kaly/no-implicit-clock-read`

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

SQL clock reads belong to the separate `NoImplicitSqlClockReadRule` analyzer
policy documented in [sql-clock.md](sql-clock.md). `DEFAULT CURRENT_TIMESTAMP`
can be a legitimate persistence decision, but the analyzer reports it by default
unless the SQL clock policy explicitly allows column defaults.

## `kaly/disallowed-property-name`

Some property names are project conventions rather than universal PHP errors.
A project can decide that a name is not part of its design vocabulary and
enforce that decision at declarations:

```php
new DisallowedPropertyNamesRule(
    sourceRoots: ['src/Domain'],
    properties: [
        'updatedAt' => 'Use an explicit domain timestamp or revision.',
    ],
    allowedProperties: [
        'App\\Domain\\Document::$updatedAt',
    ],
);
```

Registering the object activates the configured policy. The default empty
`properties` map still reports nothing, so installation alone cannot invent a
project convention:

| Configuration | Behavior |
| --- | --- |
| Rule not registered | Inactive |
| Registered without properties | No diagnostic |
| Registered with a property policy | Active |
| Disabled in Mago configuration | Inactive |

A consumer can still disable the rule explicitly:

```toml
[linter.rules]
"kaly/disallowed-property-name" = { enabled = false }
```

With a registered policy:

```php
final class Schedule
{
    private DateTimeImmutable $updatedAt;   // reported
}

final class Record
{
    public function __construct(
        public DateTimeImmutable $updatedAt, // reported
    ) {}
}

final class Publication
{
    private DateTimeImmutable $publishedAt; // accepted
}
```

A diagnostic names the declaring class-like and carries the configured
explanation, for example:

> Property App\Domain\Schedule::$updatedAt is disallowed by project policy.
> Use an explicit domain timestamp or revision.

The rule covers ordinary instance properties, static properties, readonly
properties, constructor-promoted properties (including readonly-only and
hook-only promotion syntax), trait properties, interface property hooks,
class property hooks and asymmetric visibility when those syntaxes are
supported by the configured PHP version. Every item in a multi-property
declaration is checked separately.

Matching is exact and case-sensitive for property names. Class-like identities
are normalized without a leading slash and compared case-insensitively,
consistent with PHP class-like identity.

`allowedProperties` refers to the original declaring class-like. A trait
exception therefore names the trait; allowing one consuming class does not
authorize the trait declaration for every consumer. Anonymous classes are
checked but cannot be stable exceptions; extract a named class when a policy
exception is needed. Inherited uses are not reported again: only the original
declaration is diagnosed. Native suppression mechanisms keep their normal
behavior, but prefer consumer-owned exceptions for intentional policy decisions.

The policy is opt-in and ships without a predefined blacklist. An empty
`properties` map reports nothing. There is no automatic rename fix: choosing a
replacement requires the intended semantics.

This is a syntactic declaration policy, not a semantic architectural proof. It
does not inspect SQL, database schemas, array keys, serialized payloads, local
variables, dynamic properties or assignment patterns, and it does not infer
whether a property is persisted, correctly maintained, a legitimate business
timestamp or part of optimistic locking. Native Mago does not currently express
the same policy: `property-name` checks camel/snake-case style, and Guard
structural targets do not include properties. The native probe corpus contains
executable evidence for both boundaries.

## `kaly/no-source-scan-test`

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

## `kaly/prefer-list-helper`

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

## `kaly/no-nested-array-pipeline`

This is a readability-oriented diagnostic with its original activation behavior:
once registered, it is active in ordinary lint. Two array steps still read at a
glance. From the third step the reader unwinds the calls to find the intent.
Prefer intermediate variables or a straightforward loop when they make the
transformation easier to follow; extract a named helper only when the chain
represents a meaningful domain operation, not merely to satisfy the diagnostic.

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

## `kaly/tpl-escaped-output`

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

The rule's method lists are the shared kaly-tpl output policy and match the
`HtmlView` helper surface in kaly-tpl 0.7: string escapers, trusted-Html
helpers, include/loop helpers and content/block helpers. A future debug-time
runtime check in kaly-tpl should reuse the same vocabulary. For analyzer setup
and managed PHPDoc generation, see [Analyze kaly-tpl views](kaly-tpl.md).

## `kaly/complex-condition`

Experimental readability diagnostic, disabled by default. It reports a decision
in `if`, `elseif`, `while`, `do...while` or a ternary when at least four
logical operators mix conjunction and disjunction. It counts `&&`, `||`, `and`,
`or` and `xor`, stops at independent closure/function scopes, measures a nested
ternary selector separately and keeps Boolean logic in ternary outcomes part of
the enclosing decision. `for` conditions are intentionally unsupported because
the lint snapshot does not expose their slots reliably enough.

```php
new Kaly\Mago\Rule\ComplexConditionRule();
```

A homogeneous operator count is not a default trigger because real evaluation
mostly flagged ordinary validation chains. It can still be explored explicitly:

```php
new Kaly\Mago\Rule\ComplexConditionRule(operatorThreshold: 5);
```

The diagnostic is advisory and has no fixer. It does not prescribe extracting a
method or changing short-circuit evaluation.

## `kaly/hidden-mutation`

Experimental readability diagnostic, disabled by default. It reports definite
write operations embedded in `??` or a ternary outcome, object/array increments
or decrements embedded in a logical decision, and calls with familiar mutating
verb prefixes when they are embedded in `&&`, `||`, `and`, `or`, `??` or a
ternary outcome:

```php
if ($allowed && $repository->save($entity)) {
    // reported: the save is hidden inside the decision
}
```

The default prefixes are `save`, `insert`, `update`, `delete`, `remove`,
`consume`, `claim`, `persist` and `flush`, matched only at meaningful name
boundaries. `create` is not a default because factory names made it noisy in
real code; consumers with a consistent repository vocabulary can configure it.
The rule is a heuristic review signal, not a purity or effect analysis. Plain
scalar cursor increments such as `++$index` are treated as local control flow.
Native `no-assign-in-condition` remains the mechanism for ordinary assignments
embedded in `&&`/`||` conditions, avoiding duplicate reports.

## `kaly/civil-day-duration-comparison`

Experimental temporal readability diagnostic, disabled by default. It reports a
comparison when one side subtracts two zero-argument `getTimestamp()` calls and
the other side is `86400`/`86_400` or a multiplication containing that factor:

```php
$end->getTimestamp() - $start->getTimestamp() > 45 * 86400;
$maximumDays * 86400 < $end->getTimestamp() - $start->getTimestamp();
```

Reversed operands, parentheses, numeric separators and relational,
equality/inequality operators are covered. The rule deliberately does not
decide whether the contract counts civil days or elapsed time; an intentional
elapsed-duration comparison can remain unchanged. It does not evaluate constants, variables or
`24 * 3600`, does not resolve receiver types and does not flag `86400` outside
this comparison shape.

```php
new Kaly\Mago\Rule\CivilDayDurationComparisonRule();
```

## `kaly/artificial-day-end`

Experimental temporal readability diagnostic, disabled by default. It reports
precision-dependent end-of-day construction in recognized temporal APIs:

```php
$date->setTime(23, 59, 59);
$date?->setTime(23, 59, 59, 999999);
new DateTimeImmutable($day . ' 23:59:59');
new DateTimeImmutable('2026-12-15 23:59:59.999999');
```

`setTime` requires literal hour/minute/second values and supports positional or
named arguments. The microsecond argument is in scope only when absent, zero or
`999999`. DateTime constructor detection uses resolved `DateTime` or
`DateTimeImmutable` names and direct literal or simple concatenation suffixes
with no fraction, zero padding or nines padding. Arbitrary fractions such as
`.654321`, ordinary `23:59` and display-only strings are not the target.
Strings hidden in arrays, nested calls or other unrelated argument structure
are insufficient evidence. Variables, constants and temporal uses of
`86400 - 1` remain unsupported because the lint snapshot cannot establish
the boundary context reliably.

```php
new Kaly\Mago\Rule\ArtificialDayEndRule();
```

## `kaly/ambiguous-midnight-boundary`

Experimental temporal readability diagnostic, disabled by default. It reports
direct ternary and `match` expressions that reduce a temporal value to
`format('H:i')` and rewrite minute-precision `00:00` as `24:00`:

```php
$endTime = $end->format('H:i') === '00:00'
    ? '24:00'
    : $end->format('H:i');
```

Ternary polarity must select `24:00` for midnight, and grouped `match`
patterns are supported when `00:00` maps to `24:00`. The intermediate-variable
form is a deliberate false negative because reliable detection would require
data-flow analysis. Display-only conversion of an already established next-day
midnight can be legitimate; the diagnostic asks
for review rather than claiming a defect.

```php
new Kaly\Mago\Rule\AmbiguousMidnightBoundaryRule();
```

See [Exploratory readability review](readability.md) for activation, result
handling, temporal boundary guidance, the native Mago assessment and the
independent `mago-readability.toml` invocation. Experimental evidence and
performance notes live in [readability evaluation](readability-evaluation.md).
