# Exploratory readability review

Kaly Mago treats readability diagnostics as review signals, not correctness
proofs or decomposition targets. They are useful when they help a human notice
a decision or mutation that deserves a second look. They must never pressure a
reader-hostile rewrite merely to satisfy a metric.

The package therefore keeps three responsibilities distinct in documentation:

| Category | Purpose | Activation |
|---|---|---|
| Correctness | Detect errors, deterministic-code violations and unsafe behavior | According to the rule contract |
| Architecture | Enforce explicit boundaries and invariants | According to the project policy |
| Readability | Identify code that may cost unnecessary human reading effort | Exploratory and opt-in |

No new class hierarchy or namespace is needed for that distinction. The two
readability rules below are ordinary lint rules whose default activation is
`false`.

## Native Mago assessment

The local source of truth for this assessment is Mago 1.66.3, verified with:

```sh
php vendor/bin/mago lint --list-rules --json
php vendor/bin/mago lint --pedantic --list-rules --json
php vendor/bin/mago lint --explain <rule>
php vendor/bin/mago config
```

`--list-rules` lists the rules enabled for the current configuration. Use
`--pedantic --list-rules` when inventorying rules that exist but are disabled
by default.

| Assessment | Rules | Notes |
|---|---|---|
| Generally beneficial | `no-empty`, `explicit-octal`, `no-multi-assignments`, `no-nested-ternary`, `no-variable-variable`, `readable-literal`, `str-contains`, `str-starts-with`, `no-goto`, `no-short-bool-cast` | These mostly replace ambiguous or indirect syntax with explicit PHP. Several are already enabled as warnings in 1.66.3; `no-short-bool-cast` exists but is disabled by default. |
| Useful exploratory signals | `excessive-nesting`, `prefer-early-return`, `prefer-early-continue`, `cyclomatic-complexity`, `excessive-parameter-list`, `halstead`, `kan-defect`, `no-assign-in-condition` | `excessive-nesting` defaults to threshold 7 and supports `function-like-threshold`; `prefer-early-return` exists but is disabled by default. The metrics are review triggers, not target scores; `kan-defect` is lower priority because it is less directly interpretable than the others. `no-assign-in-condition` already covers ordinary assignments embedded in conditions. |
| Context-dependent | `no-isset`, `no-shorthand-ternary`, `literal-named-argument`, `no-boolean-flag-parameter`, `prefer-null-coalescing-assignment`, `instanceof-stringable` | These can be useful in a codebase that accepts their trade-off, but none should be treated as a universal readability law. `literal-named-argument` defaults to `threshold = 1`, `check-first-argument = false` and `check-method-calls = false`. |
| Potentially counterproductive if imposed mechanically | `inline-variable-return`, `no-else-clause`, `no-negated-ternary`, `prefer-arrow-function`, `missing-docs` | A meaningful intermediate variable, a converging `else`, or a positive happy-path condition can be clearer than the transformation preferred by the rule. Arrow functions are excellent for simple transformations but can also concentrate too much behavior in one expression. |
| Mostly unrelated to this readability goal | `tagged-fixme`, `tagged-todo`, `valid-docblock`, `no-hash-emoji`, `use-dedicated-expectation`, `use-simpler-expectation`, `use-specific-expectations` | Documentation workflow and test assertion style are separate concerns. |

In Mago 1.66.3, `missing-docs`, `no-negated-ternary`, `no-short-bool-cast` and
`prefer-early-return` exist but are disabled by default. `inline-variable-return`,
`no-else-clause` and `prefer-arrow-function` are enabled at warning/help level.
They do not fail a normal run with the default minimum fail level of `error`,
but they can still create review noise.

The pre-existing Kaly rules do not overlap with these candidates: they address
deterministic behavior, process state, source scanning, array pipelines,
template escaping and consumer property policy rather than decision expressions
or hidden writes. In particular there is no Kaly named-argument diagnostic to
reconcile; the native `literal-named-argument` rule is the relevant mechanism,
and this repository currently disables it in `mago.toml`.

A consumer that agrees with the assessment above can start from configuration
like this. It is illustrative, not a Kaly-wide mandate:

```toml
[linter.rules]
# Avoid diagnostics whose preferred rewrite can reduce semantic clarity.
inline-variable-return = { enabled = false }
no-else-clause = { enabled = false }
no-isset = { enabled = false }
no-negated-ternary = { enabled = false }
prefer-arrow-function = { enabled = false }

# Keep metrics available as exploratory review signals.
excessive-nesting = { function-like-threshold = 4 }
prefer-early-return = { enabled = true }

# Keep literal named arguments narrow; these are also the installed defaults.
literal-named-argument = { threshold = 1, check-first-argument = false, check-method-calls = false }
```

Do not weaken an existing correctness or architectural gate merely because a
readability review finds it noisy. Path-scoped, justified exclusions remain
preferable to broad deactivation when a rule otherwise catches real problems.

## `kaly/complex-condition`

`ComplexConditionRule` reports one advisory diagnostic for a decision expression
that mixes conjunction and disjunction heavily. It examines conditions in `if`,
`elseif`, `while`, `do...while`, `for` and ternary expressions.

The initial heuristic is deliberately simple:

- count `&&`, `||`, `and`, `or` and `xor` in one decision;
- report by default when at least four logical operators mix conjunction and
  disjunction;
- mention negated logical groups when present;
- stop at closure, arrow-function, function, method and anonymous-class
  boundaries;
- report the outer decision once rather than every nested portion.

A homogeneous chain such as `$a && $b && $c && $d && $e && $f` is not reported
by default. During evaluation that shape mostly identified long but ordinary
validation chains, so a pure operator count was poor precision. It remains an
explicit experiment:

```php
new Kaly\Mago\Rule\ComplexConditionRule(operatorThreshold: 5);
```

The rule does not prescribe an extraction. Meaningful intermediate variables,
sequential guards or named predicates can all be appropriate; eagerly evaluating
part of a short-circuit expression can also change behavior. The diagnostic only
asks whether the individual decisions should be made explicit.

## `kaly/hidden-mutation`

`HiddenMutationRule` reports two distinct kinds of evidence. Syntactic writes
(assignments, increments and decrements) embedded in `??` or a ternary outcome
are definite write operations. Increments and decrements of object or array
state inside `&&`, `||`, `and` or `or` are also reported; a plain scalar cursor
such as `++$index` is local control flow rather than hidden state. Separately,
calls whose names usually describe state changes are reported when they are
embedded in `&&`, `||`, `and`, `or`, `??`, or in a ternary outcome. Examples
that are reported include:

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
`create` is deliberately absent from the default list because factory methods
such as `createStream()` produced false positives during evaluation. Projects
with a consistent repository vocabulary can opt into it:

```php
new Kaly\Mago\Rule\HiddenMutationRule(
    mutatingVerbs: ['save', 'insert', 'update', 'delete', 'remove', 'consume', 'claim', 'persist', 'flush', 'create'],
);
```

The rule does not prove purity or mutation. Method and function names are
syntax-level evidence: this lint rule does not resolve a receiver type, build a
call graph or perform effect analysis, and it does not use attributes. Explicit
command-result checks
such as the following remain unreported because the mutation is the direct
decision rather than a hidden operand:

```php
if (!$repository->save($entity)) {
    return Failure::writeFailed();
}
```

Ordinary assignments inside `&&`/`||` decisions are deliberately left to Mago's
native `no-assign-in-condition`, which already covers that narrower correctness
pattern; this avoids duplicate diagnostics. Assignments inside other logical
value selections are a documented false negative rather than a reason to build
a second condition classifier. Familiar idioms such as
`while (($line = fgets($stream)) !== false)` and explicit cache writes with
`??=` are not reinterpreted as hidden mutations.

## Independent invocation

Use a separate worker and layered configuration when the readability rules
should not affect the ordinary lint gate. A consumer worker can be as small as:

```php
<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

(new Mago\Sdk\Worker(Kaly\Mago\KalyExtension::create(
    rules: [
        new Kaly\Mago\Rule\ComplexConditionRule(),
        new Kaly\Mago\Rule\HiddenMutationRule(),
    ],
    analyzerPlugins: [],
)))->run();
```

Save it as `.mago/readability-worker.php`, then create `mago-readability.toml`:

```toml
extends = "mago.toml"

[extension-hosts.kaly-readability]
command = ["php", ".mago/readability-worker.php"]

[linter.rules]
excessive-nesting = { level = "help", function-like-threshold = 4 }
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

The two Kaly rules are disabled by default, but `--only` selects them
explicitly. Registering them without `--only` or without enabling their rule
configuration does not activate them. In the verified Mago 1.66.3 behavior,
`--pedantic` enables additional native rules but still does not activate these
default-disabled extension rules; explicit selection or configuration remains
required.

`--minimum-fail-level error` keeps help and warning findings from turning the
review into a quality gate. It does not hide tool failures: syntax/semantic
errors, invalid configuration and extension failures still make Mago fail. Do
not append `|| true`. The command does not modify source files because `--fix`
is not used. Use `--reporting-format code-count` for a per-rule count summary,
`json` for machine-readable output, or `short` for compact locations.

This repository carries the same setup in `.mago/readability-worker.php` and
`mago-readability.toml`; `make readability` runs the command above for its own
`src` tree. The target is not part of `make check` or `make test`.

## Evaluation on real code

The final heuristics were run against the `src` trees of `kaly`, `kaly-db`,
`kaly-tests`, `kaly-di`, `kaly-mago`, `kaly-demo-app` and `kaly-tasks`, and in
a second pass also against the test trees of `kaly`, `kaly-db`, `kaly-tests`
and `kaly-mago`.

Final findings:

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

Useful narrowing evidence:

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

Performance on this VM, using the seven `src` trees above, warm caches and
`no-assign-in-condition` as the native-only comparison rule:

| Invocation | Best of 3 |
|---|---:|
| Native-only rule run without an extension host | 0.15 s |
| Same native-only run with both rules registered but inactive | 0.27 s |
| Same native rule plus both readability rules active | 0.44 s |

These are small local measurements, not benchmark guarantees. They show two
distinct costs: extension-host startup even when the rules are inactive, and the
additional syntax work when they are selected. Keeping readability registration
in a separate configuration avoids both costs in the ordinary lint gate.

## Further experiments

Do not implement these prematurely. They remain candidates for small, evidence-
driven experiments:

| Diagnostic | Possible purpose |
|---|---|
| `NestedFunctionCalls` | Deeply nested transformations |
| `OpaqueArguments` | Ambiguous positional literals |
| `ExcessiveTransformations` | Dense transformation expressions |
| `TrivialDelegationChains` | Repeated forwarding without meaningful work |
| `AssignmentInCondition` | Only if useful beyond native `no-assign-in-condition` and `HiddenMutationRule` |

Naming quality, conceptual vocabulary, architectural simplicity and indirect
side effects remain review topics rather than reliable unconditional lint
contracts.
