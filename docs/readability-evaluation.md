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

The final heuristics were run against the `src` trees of `kaly`, `kaly-db`,
`kaly-tests`, `kaly-di`, `kaly-mago`, `kaly-demo-app` and `kaly-tasks`, and in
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

Naming quality, conceptual vocabulary, architectural simplicity and indirect
side effects remain review topics rather than reliable unconditional lint
contracts.
