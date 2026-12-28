# Exploratory readability review

## Purpose

Kaly Mago treats readability diagnostics as review signals, not correctness
proofs or decomposition targets. They are useful when they help a human notice
a decision or mutation that deserves a second look. They must never pressure a
reader-hostile rewrite merely to satisfy a metric.

| Category | Purpose | Activation |
|---|---|---|
| Correctness | Detect errors, deterministic-code violations and unsafe behavior | According to the rule contract |
| Architecture | Enforce explicit boundaries and invariants | According to the project policy |
| Readability | Identify code that may cost unnecessary human reading effort | Exploratory and opt-in |

The exploratory readability rules are ordinary lint rules whose default
activation is `false`. They have no automatic fixes.

## Quick start

Choose exactly one registration mode:

| Approach | Advantage | Cost |
|---|---|---|
| Existing worker | Minimal configuration | Rule registration is present in ordinary lint worker startup |
| Dedicated readability worker | Complete isolation from ordinary lint and analysis | One additional worker and configuration file |

Do not combine both modes in the same configuration: Mago rejects a rule code
registered by two worker pools. The dedicated worker uses a distinct extension
identifier, so it can coexist with the ordinary `lekoala/kaly-mago` worker when
the ordinary worker does not also register these readability rules.

### A. Register in an existing worker

Add the rules to the existing `rules:` list:

```php
new Kaly\Mago\Rule\ComplexConditionRule(),
new Kaly\Mago\Rule\HiddenMutationRule(),
new Kaly\Mago\Rule\CivilDayDurationComparisonRule(),
new Kaly\Mago\Rule\ArtificialDayEndRule(),
new Kaly\Mago\Rule\AmbiguousMidnightBoundaryRule(),
```

They remain inactive unless selected explicitly:

```sh
php vendor/bin/mago lint \
  --only kaly/complex-condition,kaly/hidden-mutation,kaly/civil-day-duration-comparison,kaly/artificial-day-end,kaly/ambiguous-midnight-boundary \
  --minimum-fail-level error \
  --minimum-report-level help \
  --reporting-format short \
  src
```

This is the smallest installation. It is appropriate when the small worker
registration cost is acceptable and no separate native-rule severity profile is
needed.

### B. Use a dedicated worker

Use the dedicated extension factory in `.mago/readability-worker.php`:

```php
<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::createReadability()))->run();
```

Create `mago-readability.toml`:

```toml
extends = "mago.toml"

[extension-hosts.kaly-readability]
command = ["php", ".mago/readability-worker.php"]

[linter.rules]
no-assign-in-condition = { level = "help" }
no-nested-ternary = { level = "help" }
no-multi-assignments = { level = "help" }
excessive-nesting = { level = "help", function-like-threshold = 4 }
prefer-early-return = { level = "help" }
cyclomatic-complexity = { level = "help" }
excessive-parameter-list = { level = "help" }
halstead = { level = "help" }
excessive-method-length = { level = "help", count-only-code-lines = true }
excessive-npath-complexity = { enabled = true, level = "help", threshold = 200 }
```

Run the review explicitly:

```sh
php vendor/bin/mago --config mago-readability.toml lint \
  --only no-assign-in-condition,no-nested-ternary,no-multi-assignments,excessive-nesting,prefer-early-return,cyclomatic-complexity,excessive-parameter-list,halstead,excessive-method-length,excessive-npath-complexity,kaly/complex-condition,kaly/hidden-mutation,kaly/civil-day-duration-comparison,kaly/artificial-day-end,kaly/ambiguous-midnight-boundary \
  --minimum-fail-level error \
  --minimum-report-level help \
  --reporting-format short \
  src
```

Custom rule options can be supplied through the factory:

```php
Kaly\Mago\KalyExtension::createReadability([
    new Kaly\Mago\Rule\ComplexConditionRule(operatorThreshold: 5),
    new Kaly\Mago\Rule\HiddenMutationRule(mutatingVerbs: ['save', 'persist', 'create']),
    new Kaly\Mago\Rule\CivilDayDurationComparisonRule(),
    new Kaly\Mago\Rule\ArtificialDayEndRule(),
    new Kaly\Mago\Rule\AmbiguousMidnightBoundaryRule(),
]);
```

`make readability` is a repository-local convenience target in Kaly Mago
itself. It is not automatically available in consumer projects.

`excessive-npath-complexity` measures the multiplication of independent
execution paths. It complements cyclomatic complexity and method length, but a
legitimate orchestration function can still exceed the threshold. Keep it
advisory: the default threshold of 200 is a review trigger, not a decomposition
target. The native rule is disabled by default in Mago 1.73.0, so explicit
configuration needs `enabled = true`; changing only its level does not activate
it.

## Reviewing readability findings

Readability diagnostics identify candidates for review, not defects that must
be fixed.

For each finding:

- Understand the current behavior, including evaluation order and side effects.
- Determine whether the code is genuinely difficult to read or predict.
- Consider the smallest improvement that makes the intent clearer.
- Preserve behavior, short-circuit semantics and transaction boundaries.
- Leave the code unchanged when the existing implementation is already clear.

A valid outcome of a readability review is no code change. A report containing
25 diagnostics can be perfectly acceptable permanently.

Do not add suppression annotations, baseline entries or unnecessary
abstractions merely to eliminate advisory findings. The objective is to reduce
human reading cost, not to obtain an empty readability report.

## Quality gates and output

`--minimum-fail-level error` keeps help and warning findings from turning the
review into a quality gate. The dedicated configuration explicitly downgrades
every selected native diagnostic to `help`, so severity inherited through
`extends` does not make those exploratory findings fail the run. Syntax and
semantic errors, invalid configuration and extension/worker failures still
fail. Do not append `|| true`.

The command does not modify source files because `--fix` is not used. It may
scan `src`, `tests` or both by changing the final path arguments. Use
`--reporting-format code-count` for per-rule counts, `json` for machine-readable
output, or `short` for compact locations.

If the base configuration uses a Mago baseline, normal baseline behavior still
applies through `extends`: already baselined findings can remain hidden. Use a
smaller base configuration without a baseline when the review needs a complete
inventory rather than a delta review.

In Mago 1.73.0, `--pedantic` enables additional native rules but does not
activate the default-disabled Kaly extension rules. Use `--only` or explicit
rule configuration.

## Recommended native Mago configuration

The local source of truth for this assessment is Mago 1.73.0:

```sh
php vendor/bin/mago lint --list-rules --json
php vendor/bin/mago lint --pedantic --list-rules --json
php vendor/bin/mago lint --explain <rule>
php vendor/bin/mago config
```

`--list-rules` lists rules enabled for the current configuration; add
`--pedantic` when inventorying rules that exist but are disabled by default.

| Assessment | Rules | Notes |
|---|---|---|
| Generally beneficial | `no-empty`, `explicit-octal`, `no-multi-assignments`, `no-nested-ternary`, `no-variable-variable`, `readable-literal`, `str-contains`, `str-starts-with`, `no-goto`, `no-short-bool-cast` | These mostly replace ambiguous or indirect syntax with explicit PHP. Several are already enabled as warnings; `no-short-bool-cast` exists but is disabled by default. |
| Useful exploratory signals | `excessive-nesting`, `prefer-early-return`, `prefer-early-continue`, `cyclomatic-complexity`, `excessive-npath-complexity`, `excessive-parameter-list`, `excessive-method-length`, `halstead`, `kan-defect`, `no-assign-in-condition` | Metrics are review triggers, not target scores. `excessive-npath-complexity` is disabled by default and measures combined execution paths rather than decision count. `kan-defect` is lower priority because it is less directly interpretable. `no-assign-in-condition` already covers ordinary assignments embedded in conditions. |
| Context-dependent | `no-isset`, `no-shorthand-ternary`, `no-ternary`, `prefer-pipe`, `literal-named-argument`, `no-boolean-flag-parameter`, `prefer-null-coalescing-assignment`, `instanceof-stringable` | Useful when the codebase accepts their trade-off, but none is a universal readability law. |
| Potentially counterproductive if imposed mechanically | `inline-variable-return`, `no-else-clause`, `no-negated-ternary`, `prefer-arrow-function`, `missing-docs` | A meaningful intermediate variable, converging `else` or positive happy-path condition can be clearer than the preferred rewrite. |
| Mostly unrelated | `tagged-fixme`, `tagged-todo`, `valid-docblock`, `no-hash-emoji`, `use-dedicated-expectation`, `use-simpler-expectation`, `use-specific-expectations` | Documentation workflow and test assertion style are separate concerns. |

A consumer that agrees with this assessment can start from configuration like
this; it is illustrative, not a Kaly-wide mandate:

```toml
[linter.rules]
inline-variable-return = { enabled = false }
no-else-clause = { enabled = false }
no-isset = { enabled = false }
no-negated-ternary = { enabled = false }
prefer-arrow-function = { enabled = false }

excessive-nesting = { function-like-threshold = 4 }
prefer-early-return = { enabled = true }
literal-named-argument = { threshold = 1, check-first-argument = false, check-method-calls = false }
```

Do not weaken an existing correctness or architectural gate merely because a
readability review finds it noisy.

## Temporal boundaries

Temporal code needs explicit units because four concepts are not interchangeable:

| Concept | Meaning | Typical representation |
|---|---|---|
| Instant | A point on the timeline | `DateTimeImmutable` |
| Elapsed duration | An amount of elapsed time | Explicit seconds, minutes or hours |
| Civil calendar period | Calendar-relative days or months | Calendar arithmetic in the intended timezone |
| Civil time range | A window within a local day | Civil minutes or explicit local boundaries |

A fixed number of seconds is not a civil day. In Europe/Brussels, 45 civil
days can span 1079, 1080 or 1081 elapsed hours depending on clock transitions.
Calendar arithmetic is appropriate only when the business contract is genuinely
calendar-relative and uses the intended timezone and granularity; do not
mechanically replace elapsed-duration arithmetic with calendar arithmetic.

Prefer named deadlines and boundaries over arithmetic embedded directly in a
comparison. For composable ranges, prefer half-open intervals:

```php
$instant >= $start && $instant < $end;
```

Adjacent half-open intervals can share a boundary without overlapping. A
standalone business deadline may intentionally be inclusive; the temporal
diagnostics do not claim that every upper bound must be strict.

`00:00` is the start of a civil day. The exclusive end of that day is the
start of the following local day, normally local midnight and sometimes written
`24:00` in civil-minute contracts.
For a non-empty window inside one civil day, `0 <= start < 1440`,
`0 < end <= 1440` and `start < end`; `1440` is an endpoint, not an ordinary
clock time. Civil minutes are not elapsed minutes since midnight on days
affected by timezone transitions.

Local midnight does not always exist. In `America/Sao_Paulo` on 2018-11-04,
constructing the local start of that date produces `01:00`; adding one calendar
day to that normalized instant produces 2018-11-05 at `01:00`, while
constructing the start of 2018-11-05 independently produces `00:00`. Therefore,
do not derive a civil-day end by adding one day to a possibly normalized local
midnight instant:

```php
// Potentially wrong when local midnight does not exist.
$start = new DateTimeImmutable($day, $timezone);
$end = $start->modify('+1 day');
```

Derive the two civil dates independently, then convert each one to its own
local boundary:

```php
$nextDay = (new DateTimeImmutable($day, new DateTimeZone('UTC')))
    ->modify('+1 day')
    ->format('Y-m-d');

$start = new DateTimeImmutable($day, $timezone);
$end = new DateTimeImmutable($nextDay, $timezone);
```

This example assumes `$day` is a `Y-m-d` civil date. A transition can still
make the exact local boundary nonexistent or ambiguous; the domain contract
should state how such a boundary is interpreted and tests should cover the
transition dates relevant to that contract.

An artificial end such as `23:59:59` depends on precision. With a
microsecond-capable value, `23:59:59.500000` is after that artificial end but
before the following local day boundary. When changing such a range to an
exclusive boundary, change the boundary and comparison together; never keep an
inclusive comparison against the following local day boundary.

Boundary tests should include immediately before, exactly at and immediately
after both ends, adjacent ranges sharing a boundary, same-day and following-day
midnight, `00:00:01` or another small positive time, sub-second precision where
relevant, and spring/autumn timezone transitions for civil-day contracts.

Static syntax cannot prove timezone correctness, business intent, or whether a
date check happened elsewhere. Temporal findings are therefore review signals:
an intentional elapsed-duration contract or display-only conversion can remain
unchanged.

## Available diagnostics

### `kaly/complex-condition`

`ComplexConditionRule` reports one advisory diagnostic for a decision expression
that heavily mixes conjunction and disjunction. It examines conditions in `if`,
`elseif`, `while`, `do...while` and ternary expressions.

The heuristic is deliberately simple:

- count `&&`, `||`, `and`, `or` and `xor` in one decision;
- report by default when at least four logical operators mix conjunction and
  disjunction;
- mention negated logical groups when present;
- stop at closure, arrow-function, function, method and anonymous-class
  boundaries;
- measure a nested ternary selector separately while keeping Boolean logic in
  ternary outcomes part of the enclosing decision.

A homogeneous chain such as `$a && $b && $c && $d && $e && $f` is not reported
by default. That shape mostly identified long but ordinary validation chains
during evaluation. It remains an explicit experiment:

```php
new Kaly\Mago\Rule\ComplexConditionRule(operatorThreshold: 5);
```

`for` conditions are intentionally unsupported: the lint snapshot does not
expose initializer, condition and increment slots reliably enough for a simple
implementation. This is preferred over an approximation of PHP grammar.

The rule does not prescribe extraction. Meaningful intermediate variables,
sequential guards or named predicates can all be appropriate; eagerly evaluating
part of a short-circuit expression can change behavior.

### `kaly/hidden-mutation`

`HiddenMutationRule` reports two kinds of evidence:

- definite syntactic writes embedded in `??` or a ternary outcome, plus
  object/array increments and decrements embedded in a logical decision;
- calls with familiar mutating verb prefixes embedded in `&&`, `||`, `and`,
  `or`, `??` or a ternary outcome.

Examples that are reported include:

```php
if ($allowed && $repository->save($entity)) {
    // ...
}

$conflict = $refusal ?? $this->claimReservation($reservation);
$result = $existing ?? ($cache[$key] = computeValue());
$selected = $useExisting ? $state['count']++ : $fallback;
```

The default verb prefixes are `save`, `insert`, `update`, `delete`, `remove`,
`consume`, `claim`, `persist` and `flush`. Matching requires a meaningful name
boundary: `saveEntity` and `delete_record` match, while `savable` does not.
`create` is configurable but absent from the default because factory methods
made it noisy during evaluation.

The rule does not prove purity or mutation. It does not resolve receiver types,
build a call graph, perform effect analysis or use attributes. Its remediation
guidance explicitly says to preserve the original conditions and evaluation
order. Explicit command-result checks remain unreported:

```php
if (!$repository->save($entity)) {
    return Failure::writeFailed();
}
```

Ordinary assignments inside `&&`/`||` decisions are left to native
`no-assign-in-condition`. Familiar idioms such as
`while (($line = fgets($stream)) !== false)` and explicit cache writes with
`??=` are not reinterpreted as hidden mutations. Plain scalar cursor increments
such as `++$index` are local control flow.

### `kaly/civil-day-duration-comparison`

`CivilDayDurationComparisonRule` reports a comparison when one side is a
subtraction of two zero-argument `getTimestamp()` calls and the other side is
`86400` (`86_400` also matches) or a multiplication containing that factor:

```php
$end->getTimestamp() - $start->getTimestamp() > 45 * 86400;
$maximumDays * 86400 < $end->getTimestamp() - $start->getTimestamp();
```

Reversed operands, parenthesized expressions, `<`, `<=`, `>`, `>=`, `==`,
`!=`, `===`, `!==`, `<>` and numeric separators are covered. The rule does not
infer intent from variable names and does not resolve receiver types; a homonymous
`getTimestamp()` method can therefore produce an advisory false positive. An
intentional elapsed-duration contract that matches the syntax is a valid
finding that may remain unchanged. TTL assignments, timestamp addition and
comparisons without a day-sized factor are not reported. Constant expressions
such as `24 * 3600` and values hidden behind constants or variables remain
known false negatives.

### `kaly/artificial-day-end`

`ArtificialDayEndRule` reports these recognized temporal constructions:

```php
$date->setTime(23, 59, 59);
$date?->setTime(23, 59, 59, 999999);
new DateTimeImmutable($day . ' 23:59:59');
new DateTimeImmutable('2026-12-15 23:59:59.999999');
```

`setTime` detection requires literal `23, 59, 59`; positional and named
arguments are supported. A microsecond argument is in scope only when absent,
zero or `999999`: arbitrary fractions such as `.654321` are ordinary times,
not necessarily artificial end-of-day maxima. Constructor detection is limited
to resolved `DateTime`/`DateTimeImmutable` names whose datetime argument is a
direct literal or simple concatenation suffix ending at `23:59:59` with no
fraction, zero padding or nines padding. Strings hidden in arrays, nested calls
or other unrelated argument structure are insufficient evidence.

A scheduled event at exactly `23:59:59` and a display-only string can be
legitimate. Ordinary `23:59` remains unreported. The rule intentionally does
not match arbitrary strings, variables, constants or `86400 - 1`: proving that
such arithmetic is a temporal boundary requires context that a lint snapshot
does not expose reliably.

### `kaly/ambiguous-midnight-boundary`

`AmbiguousMidnightBoundaryRule` reports direct expressions that reduce a time
to `format('H:i')` and rewrite minute-precision `00:00` as `24:00`:

```php
$endTime = $end->format('H:i') === '00:00'
    ? '24:00'
    : $end->format('H:i');

$endTime = match ($end->format('H:i')) {
    '00:00' => '24:00',
    default => $end->format('H:i'),
};
```

Only direct ternary and `match` relationships are detected. Ternary comparison
polarity must select `24:00` for midnight: equality maps it to the true branch
and inequality to the false branch. Grouped match patterns are supported when
`00:00` is one of the values mapping to `24:00`. The common
intermediate-variable form is a deliberate false negative because reliable
detection would require local data-flow analysis:

```php
$endTime = $end->format('H:i');
if ($endTime === '00:00') {
    $endTime = '24:00';
}
```

Displaying an already established next-day midnight as `24:00` can be
legitimate; static syntax cannot prove whether the necessary date check
happened elsewhere. Ordinary midnight formatting and minute-precision clock
comparisons remain unreported.

### Related existing readability diagnostic

`NoNestedArrayPipelineRule` is also a readability-oriented diagnostic, but it
keeps its existing activation behavior for compatibility: once registered, it
is active in ordinary lint. Its guidance now prefers intermediate variables or
a straightforward loop over automatic method extraction. See
[`kaly/no-nested-array-pipeline`](rules.md#kalyno-nested-array-pipeline).

## Evaluation evidence

The experimental justification, real-code findings, false-positive history,
worker-coexistence lessons, performance measurements and future research
candidates are recorded in [readability evaluation](readability-evaluation.md).
They are evidence for the design, not required reading for ordinary use.
