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

`ComplexConditionRule` and `HiddenMutationRule` are ordinary lint rules whose
default activation is `false`. They have no automatic fixes.

## Quick start

Choose exactly one registration mode:

| Approach | Advantage | Cost |
|---|---|---|
| Existing worker | Minimal configuration | Rule registration is present in ordinary lint worker startup |
| Dedicated readability worker | Complete isolation from ordinary lint and analysis | One additional worker and configuration file |

Do not combine both modes in the same configuration: Mago rejects a rule code
registered by two worker pools. The dedicated worker uses a distinct extension
identifier, so it can coexist with the ordinary `lekoala/kaly-mago` worker when
the ordinary worker does not also register these two rules.

### A. Register in an existing worker

Add the rules to the existing `rules:` list:

```php
new Kaly\Mago\Rule\ComplexConditionRule(),
new Kaly\Mago\Rule\HiddenMutationRule(),
```

They remain inactive unless selected explicitly:

```sh
php vendor/bin/mago lint \
  --only kaly/complex-condition,kaly/hidden-mutation \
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
```

Run the review explicitly:

```sh
php vendor/bin/mago --config mago-readability.toml lint \
  --only no-assign-in-condition,no-nested-ternary,no-multi-assignments,excessive-nesting,prefer-early-return,cyclomatic-complexity,excessive-parameter-list,halstead,kaly/complex-condition,kaly/hidden-mutation \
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
]);
```

`make readability` is a repository-local convenience target in Kaly Mago
itself. It is not automatically available in consumer projects.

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

In Mago 1.66.3, `--pedantic` enables additional native rules but does not
activate these default-disabled extension rules. Use `--only` or explicit rule
configuration.

## Recommended native Mago configuration

The local source of truth for this assessment is Mago 1.66.3:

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
| Useful exploratory signals | `excessive-nesting`, `prefer-early-return`, `prefer-early-continue`, `cyclomatic-complexity`, `excessive-parameter-list`, `halstead`, `kan-defect`, `no-assign-in-condition` | Metrics are review triggers, not target scores. `kan-defect` is lower priority because it is less directly interpretable. `no-assign-in-condition` already covers ordinary assignments embedded in conditions. |
| Context-dependent | `no-isset`, `no-shorthand-ternary`, `literal-named-argument`, `no-boolean-flag-parameter`, `prefer-null-coalescing-assignment`, `instanceof-stringable` | Useful when the codebase accepts their trade-off, but none is a universal readability law. |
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
