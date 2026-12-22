# Readability evaluation evidence

This document records the experiment that shaped the readability diagnostics.
It is design evidence, not consumer setup documentation. Read
[Exploratory readability review](readability.md) for activation and use.

## Method

The assessment and implementation were tested against Mago 1.66.3. Native rule
inventory was checked with:

```sh
php vendor/bin/mago lint --list-rules --json
php vendor/bin/mago lint --pedantic --list-rules --json
php vendor/bin/mago lint --explain <rule>
php vendor/bin/mago config
```

The final complex-condition and hidden-mutation heuristics were run against
the `src` trees of `kaly`, `kaly-db`, `kaly-tests`, `kaly-di`, `kaly-mago`,
`kaly-demo-app` and `kaly-tasks`, and in
a second pass also against the test trees of `kaly`, `kaly-db`, `kaly-tests`
and `kaly-mago`. After the final simplifications, the source-tree run was
repeated with the same result.

## Final findings

| Diagnostic | Findings | Assessment |
|---|---:|---|
| `kaly/complex-condition` | 4 | Worth keeping as an exploratory diagnostic |
| `kaly/hidden-mutation` | 0 | No observed false positives, but unproven recall; keep opt-in and re-evaluate in consumers |

Representative complex-condition findings:

- `kaly-db/src/Internal/CrudSql.php` mixes `&&` and `||` in one limit/offset
  validation expression and relies on operator precedence.
- `kaly-db/src/Row.php` mixes negation, conjunction and disjunction in a date
  validation decision.
- `kaly/src/Util/Assert.php` repeats `is_float(...) && is_nan(...)` across a
  disjunction; parentheses or named decisions would make precedence clearer.
- `kaly-tests/src/Execution/Parallel/WorkerRunner.php` combines eleven logical
  operators while validating a worker manifest. This is a review signal, not a
  conclusion that the guard clause is wrong.

## Mago 1.68 native NPath evidence

Mago 1.68.0 was evaluated on this repository's `src` tree with
`excessive-npath-complexity` explicitly enabled at its default threshold of 200.
It reported 38 advisory findings, with measured values from 204 to
3,484,800,000 execution paths. Eleven findings shared a method location with an
existing `halstead` or `excessive-method-length` finding; 27 did not.

That volume is expected in analyzer and lexical-navigation code containing many
independent branches. It supports using NPath as an additional review prompt,
not as a score to minimize: the useful comparison is whether combined execution
paths reveal a different readability risk than method length or Halstead volume.
The overlap also confirms that it must remain outside the ordinary quality
gate.

## Precision and narrowing evidence

- The initial homogeneous five-operator threshold also flagged straightforward
  validation chains in `ServerRequestFromGlobals`, `Translator` and `Assets`.
  That precision was poor, so operator count alone is disabled by default.
- The initial `create` verb flagged PSR-7 factory selection in
  `ServerRequestFromGlobals` (`createStreamFromFile`/`createStream`). It is now
  consumer-configurable rather than a default mutation verb.
- An initial increment/decrement implementation flagged parser cursor advances
  such as `$tokens[++$index]` in `kaly-tests`; scalar variables are now treated
  as local control flow while object/array writes remain reviewable.
- Receiver semantics remain unavailable to this lint rule: it cannot prove that
  a verb-named method mutates, nor recognize a mutating method with a neutral
  name. That limitation is reflected in the advisory wording rather than hidden
  behind a false precision claim.
- No final hidden-mutation finding was found in the local corpus. The rule is
  therefore supported by behavioral fixtures and by a real coverage gap relative
  to `no-assign-in-condition`, not yet by a representative real-world positive.
  If consumer evaluation also produces no useful findings, remove or redesign it
  rather than compensating with broader matching.

## Temporal experiment

### Native overlap

Mago 1.66.3 was re-inventoried with `--pedantic --no-extensions`: 194 native
lint rules. The closest temporal-looking rules were
`prefer-datetimeimmutable-create-from-timestamp` (a factory-call modernization),
`psl-datetime` (a library preference) and `psl-sleep-functions` (async sleep
style). None checks civil-day duration arithmetic, artificial end-of-day
precision or midnight reinterpretation. Existing Kaly clock-read rules address
ambient current-time access and were not broadened.

### Behavioral evidence

The motivating civil-day behavior was reproduced in PHP with
`Europe/Brussels`:

| Civil range | Elapsed hours |
|---|---:|
| 2026-03-01 to 2026-04-15 | 1079 |
| 2026-09-20 to 2026-11-04 | 1081 |
| 2026-11-01 to 2026-12-16 | 1080 |

Each range spans exactly 45 civil days. Starting on 2026-03-01, `+45 days`
spans 1079 hours while `+46 days` spans 1103 hours. This demonstrates why a
fixed `45 * 86400` elapsed-second limit is not a civil-day boundary.

A microsecond probe also confirmed the artificial-day-end concern:
`2026-12-15 23:59:59.500000` is greater than an artificial inclusive end at
`23:59:59.000000` but lower than the following midnight. The same probe showed
the difference between same-day `00:00`, following-day midnight and
`00:00:30`, all of which collapse toward ambiguous minute representations if
precision is discarded too early.

A half-open interval probe over `[10:00, 11:00)` produced the intended exact
boundary result: immediately before the start is outside, the exact start is
inside, immediately before the end is inside, the exact end is outside, and
immediately after the end is outside. Two adjacent intervals share `11:00`
without overlap because it is outside the first and inside the second. These
behavioral examples explain the diagnostics; no temporal runtime library was
introduced to execute them.

A separate probe confirmed that local midnight does not always exist. In
`America/Sao_Paulo`, constructing `2018-11-04` locally produces
`2018-11-04 01:00:00 -02`; adding one calendar day produces
`2018-11-05 01:00:00 -02`, while independently constructing `2018-11-05`
locally produces `2018-11-05 00:00:00 -02`. Civil-day boundaries therefore need
independently constructed civil dates rather than arithmetic from a possibly
normalized start instant. This is documentation guidance, not an additional
lint rule.

### Real-code evaluation

The final temporal rules were run independently against the `src` trees of
`kaly`, `kaly-db`, `kaly-tasks`, `kaly-tests` and `kaly-mago`, then against a
wider tree containing their tracked PHP files (including tests, examples and
tools, with invalid scaffold templates excluded):

| Diagnostic | Final findings | Assessment |
|---|---:|---|
| `kaly/civil-day-duration-comparison` | 0 | No observed false positives; recall is unproven in libraries |
| `kaly/artificial-day-end` | 0 | One real test-fixture false positive was found and narrowed away |
| `kaly/ambiguous-midnight-boundary` | 0 | High-precision but very narrow direct-expression coverage |

The wider pass initially reported `kaly/tests/DatesTest.php`: a constructor
contains `23:59:59.654321` as an arbitrary same-day time used to verify date
comparison. That is not an artificial end-of-day maximum. Constructor and
`setTime` detection were narrowed so arbitrary fractional seconds are ignored;
only no fraction, zero padding or nines padding remains in scope. Constructor
matching was later narrowed again to direct literals and simple concatenation
suffixes: strings in arrays, nested calls or other unrelated argument structure
are insufficient evidence, and a later fractional concatenation segment
overrides an earlier `23:59:59` fragment. The final wide pass produced no
findings.

Zero findings do not make the diagnostics useless: these libraries mostly
provide infrastructure rather than application deadline and scheduling policy.
They do mean the rules are supported primarily by the reproduced behavioral
motivation and high-precision fixtures, not by confirmed defects in these
repositories. Consumer evaluation should classify any finding as confirmed
defect, useful review signal, intentional behavior, false positive or
unconfirmed before changing code.

### Anonymized consumer evaluation

The merged temporal diagnostics were evaluated against a real application
containing 4,524 PHP files with Mago 1.66.3. All eight findings were in
production source code; application names, paths and implementation details are
intentionally omitted:

| Diagnostic | Findings |
|---|---:|
| `kaly/civil-day-duration-comparison` | 6 |
| `kaly/artificial-day-end` | 1 |
| `kaly/ambiguous-midnight-boundary` | 1 |
| Total | 8 |

The findings need distinct review classifications rather than one success/failure
verdict:

- **Confirmed functional defects:** two civil-duration findings identified the
  same defect in separate endpoints. A maximum range of 45 civil days was
  implemented as 1080 elapsed hours, so a range crossing the spring clock
  transition was accepted while an equivalent range crossing the autumn
  transition was rejected. The appropriate correction uses calendar-relative
  arithmetic on civil dates.
- **Contract questions:** three other civil-duration findings concern API
  contracts whose inputs are instants rather than civil dates. The findings are
  useful because the contract should state whether the limit is elapsed time or
  calendar-relative.
- **Intentional behavior:** one civil-duration finding appears to be an
  intentional elapsed-duration contract. Leaving it unchanged is a valid
  outcome.
- **Precision-dependent behavior:** the artificial-day-end finding was a real
  civil-date database filter using `setTime(23, 59, 59, 999_999)` and an
  inclusive upper bound. No functional defect was demonstrated because storage
  precision matches the artificial boundary, but using the start of the
  following local day as an exclusive boundary would remove that precision
  assumption.
- **Local reproduction outside the declared domain precision:** the midnight
  finding matched the motivating direct ternary exactly. An isolated overlap
  calculation showed that `00:00:30` could be interpreted as extending to the
  end of the day, but the application reservation model uses minute-level
  precision, so this defect is not expected through valid reservation inputs.
  It is a useful review signal, not a confirmed production bug.

This consumer evidence supports retaining all three diagnostics without
broadening their heuristics. They remain advisory, disabled by default and
fixer-free.

### Coverage limits and recommendation

Consumer evidence supports retaining all three rules as experimental and
opt-in diagnostics, with different expectations:

- `CivilDayDurationComparisonRule` is a confirmed application-level signal:
  its narrow syntax found a real civil-day/elapsed-hour defect and several
  contracts that merit clarification.
- `ArtificialDayEndRule` is worth keeping after fraction narrowing, but
  receiver types, variables, constants and temporal uses of `86400 - 1` remain
  outside scope. Findings may be precision assumptions rather than functional
  defects.
- `AmbiguousMidnightBoundaryRule` detected the real direct-ternary pattern
  that motivated it. Its intermediate-variable form is a deliberate false
  negative; do not broaden it without native data-flow facts or a clearly
  bounded local analysis. Interpret findings against the declared domain
  precision before treating them as defects.

## Integration lessons

- A dedicated readability worker cannot reuse the ordinary extension identifier
  `lekoala/kaly-mago`: Mago fails with `multiple worker pools advertised
  extension`. `KalyExtension::createReadability()` therefore registers the
  distinct `lekoala/kaly-mago-readability` extension.
- Even with distinct extension identifiers, the same rule code cannot be
  registered by both the ordinary worker and the dedicated readability worker.
  Existing-worker and dedicated-worker registration are alternatives, not
  layers to combine.
- The consumer integration test runs the ordinary worker and dedicated
  readability worker in one layered configuration to keep this coexistence
  behavior verified. The behavior corpus separately registers the rules in an
  ordinary worker and verifies explicit `--only` activation plus inactivity by
  default.
- `for` support was removed. The lint snapshot does not expose initializer,
  condition and increment slots reliably enough, and approximating that grammar
  contradicted the package rule against reconstructing PHP semantics. The final
  real-code findings did not depend on `for` conditions.
- `HiddenMutationRule` keeps `Binary` and `Conditional` target nodes even though
  they do not directly produce diagnostics. They make ancestors available in
  lint snapshots for classification; removing them loses standalone logical
  conditions and returned ternary outcomes.
- Severity layering was verified with an inherited `error` level for
  `no-nested-ternary`: the readability configuration's explicit `help` override
  reported the finding without failing `--minimum-fail-level error`.

## Performance

Measurements on this VM used the seven `src` trees above, warm caches and
`no-assign-in-condition` as the native-only comparison rule. Each command was
run three times after a warm-up; the table gives the best measurement.

| Invocation | Best of 3 |
|---|---:|
| Native-only rule run without an extension host | 0.16 s |
| Same native-only run with both rules registered but inactive | 0.32 s |
| Same native rule plus both readability rules active | 0.47 s |

These are small local measurements, not benchmark guarantees. They show two
distinct costs: extension-host startup even when the rules are inactive, and the
additional syntax work when they are selected. Keeping readability registration
in a separate configuration avoids both costs in the ordinary lint gate.

The temporal overhead was measured separately on the wider tracked-PHP corpus
of `kaly`, `kaly-db`, `kaly-tasks`, `kaly-tests` and `kaly-mago` (invalid
scaffold templates excluded). These numbers are not comparable with the table
above because the corpus is larger and slightly different.

| Invocation | Best of 3 |
|---|---:|
| Native-only rule run without an extension host | 0.195 s |
| Same native-only run with five readability rules registered but inactive | 0.301 s |
| Same native rule plus the two original readability rules active | 0.661 s |
| Same native rule plus all five readability rules active | 0.740 s |

The incremental cost of the three temporal rules in that final configuration
was about 0.079 s best-of-three on this VM. As before, host startup dominates
inactive registration cost. These measurements are evidence of magnitude, not
a performance guarantee.

## Abandoned or deferred ideas

Do not implement these prematurely. They remain candidates for small,
evidence-driven experiments:

| Diagnostic | Possible purpose |
|---|---|
| `NestedFunctionCalls` | Deeply nested transformations |
| `OpaqueArguments` | Ambiguous positional literals |
| `ExcessiveTransformations` | Dense transformation expressions |
| `TrivialDelegationChains` | Repeated forwarding without meaningful work |
| `AssignmentInCondition` | Only if useful beyond native `no-assign-in-condition` and `HiddenMutationRule` |
| `TemporalArithmeticComparison` | Unrestricted arithmetic inside temporal comparisons |
| `TemporalMagicNumber` | General temporal conversion constants |
| `LossyTemporalComparison` | Comparisons after formatting or truncating temporal values |
| `AmbiguousIntervalBoundary` | Incorrect inclusion or exclusion of interval bounds |
| SQL `BETWEEN` review | Inclusive SQL boundary semantics |
| Modulo end-of-day markers | Loss of end-of-day meaning through modulo arithmetic |
| Cross-function temporal flow | Temporal precision and units across function boundaries |

Naming quality, conceptual vocabulary, architectural simplicity and indirect
side effects remain review topics rather than reliable unconditional lint
contracts.
