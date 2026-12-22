---
name: kaly-mago
description: Use Mago and Kaly Mago to analyze PHP, enforce architecture, choose native PHPDoc and language contracts, configure Guard and lint rules, review exploratory readability diagnostics, or develop Mago extensions. Discover business concepts, locate implementation entry points and relevant tests, navigate PHP source progressively, retrieve archived historical context, and share reproducible discovery paths between agents. Apply when working with mago.toml, .mago/worker.php, Kaly Mago attributes, static-analysis diagnostics, deterministic PHP, dependency boundaries, readability reviews, proposals for new architectural contracts, or unfamiliar PHP code whose owning concept or behavior is unclear.
---

# Mago and Kaly Mago

Use this skill for two distinct activities: progressive discovery of unfamiliar code and static verification of technical guarantees. Discovery orients reading; it does not replace source inspection, tests or static analysis.

Use the smallest mechanism that expresses the intended guarantee. **Kaly Mago must extend Mago's guarantees, not duplicate its knowledge of PHP.** Prefer native PHP, then native Mago, then project configuration, then Kaly Mago. Add custom analysis only for a demonstrated gap. Use behavioral tests for behavior that static contracts cannot prove.

This skill uses Mago 1.68.0 as its operational baseline and the Kaly architecture surface containing `RestrictedTo`, `TestOnly`, and `Sealed`. The complete native audit remains pinned to Mago 1.67.0 as historical evidence, while the smoke corpus validates its base assertions plus targeted 1.68 capabilities. Verify the installed versions and supported API before editing an older or newer consumer. Do not infer the project's PHP target from the local CLI version.

## Start here

1. Inspect `composer.json`, `composer.lock`, `mago.toml` (including `extends`), `.mago/worker.php`, project instructions and Makefile/task definitions. Identify the PHP target, actual Mago version, enabled rules, extension hosts and analysis source boundaries.
2. Use the existing project commands. Typical Composer-installed binary: `php vendor/bin/mago`. The examples below use `mago` as shorthand; use the actual executable in the project.
3. Classify the requested guarantee with the decision table below. Read the relevant reference before changing configuration or adding attributes.
4. Check whether the mechanism covers the required targets, origin, inheritance, access kind, and configuration. Separate parser recognition, metadata, inference, diagnostics and CI failure.
5. Make the smallest change. Prove an allowed and a forbidden access with actual diagnostics on the consumer's real symbols (the forbidden one as a `@mago-expect` probe), never on a redeclared copy. Do not silence a native issue or invent an annotation to obtain a green check.

## Choose the mechanism

| Need | Prefer |
|---|---|
| Encapsulation, immutable property slots, no subclass | PHP visibility, `readonly`, asymmetric set visibility (PHP 8.4+), `final` |
| Type relationships, assertions, generics, return/throw contracts | Native analyzer and PHPDoc |
| Result must be consumed | `@must-use`; PHP 8.5 `#[NoDiscard]` |
| Stable inherited parameter names | Native `incompatible-parameter-name`; not a custom attribute |
| Forbid named arguments | Native `@no-named-arguments` |
| Exhaustive enum decisions | Native `match-not-exhaustive`; omit `default` when every case should be explicit |
| Library API designation | `@api`, `@internal`, `@experimental`; native analyzer options; Guard for actual namespace boundaries |
| Layering, namespace or symbol dependency boundaries | Mago Guard perimeter |
| Required class modifiers, naming, attributes, public method surface | Mago Guard structural |
| Project-owned ban on selected property declaration names | Kaly `DisallowedPropertyNamesRule` after probing native `property-name`/Guard; registering a non-empty policy activates it |
| Unconditional ban on function calls or direct instantiation | Native `disallowed-functions` / `disallowed-type-instantiation` |
| Restrict a particular method to exact lexical owner classes | Kaly `#[RestrictedTo]` or external `RestrictedCall` |
| Restrict explicit methods to compilation/warmup source boundaries | Kaly `BuildTimeOnlyRule` architectural policy |
| Restrict a symbol to explicit test source categories | Kaly `#[TestOnly]` |
| Native permitted inheritance and type inference | `@inheritors` / `@sealed` |
| Strict allowlist of direct descendants, including abstract/interface declarations | Kaly `#[Sealed]` |
| Argument-sensitive ambient clock/environment/state policy | Existing Kaly lint rules |
| Framework-derived type, entry point or initialization fact | Native configuration or public SDK provider |
| Identify potentially difficult decisions, hidden mutations or temporal boundary assumptions | Opt-in readability diagnostics and human-oriented review |
| Required side effects, transactions, authorization, audit correctness | Design plus behavioral/integration tests; static contracts only complement these |

## Native tools first

- `mago lint` checks source patterns and conventions; `mago analyze` checks semantic facts; `mago guard` checks configured architecture. A green run of one does not prove the others ran.
- `mago extension list` shows configured extension hosts, registered linter rules and analyzer plugins; use it before writing installation-specific diagnostics or duplicating an inventory tool.
- `mago analyze --list-codes` lists native diagnostic IDs; `mago lint --list-rules --json` lists enabled lint rules; `mago lint --explain <code>` explains a rule; `mago list-files --command analyzer` checks the source perimeter.
- Confirm which diagnostics are enabled and whether their severity fails CI. `incompatible-parameter-name` is a warning in the audited version; default minimum fail level is `error`.
- `[source].paths` are analyzed; `includes` provide dependency metadata without ordinary body analysis; `patches` refine supported types/PHPDoc. Do not assume all vendor references are represented.
- Use targeted per-rule excludes and path-scoped ignores only for justified exceptions; preserve the rest of the checks. Never exclude the relevant code just to pass CI.

Read [Native Mago usage](references/native-mago.md) for native examples, options and caveats. Use [the versioned audit](references/native-mago-audit.md) for full catalogues and evidence links. The audit is a historical source review, not a fully executed native conformance suite.

## Discover before reading

When the package is installed as a development dependency, prefer `vendor/bin/kaly-mago explore` for business concept discovery, class API inspection and targeted method reading. Use ordinary text search for exact occurrence searches, consumers and structural patterns. Start with the business vocabulary when ownership is unclear.

```sh
vendor/bin/kaly-mago explore booking --limit=4
vendor/bin/kaly-mago explore booking:confirm
vendor/bin/kaly-mago explore booking:confirm --source
vendor/bin/kaly-mago explore booking:confirm --links=MY,ADR
vendor/bin/kaly-mago why GH-127 --archive=origin/archive/tracker:issues
vendor/bin/kaly-mago explore BookingService
vendor/bin/kaly-mago explore BookingService::confirm
```

Retrieve progressively:

- Discover the concept and its likely owner.
- Narrow to the relevant capability.
- Use `--source` when the displayed operation inventory identifies the right methods and complete excerpts would avoid repeated exact lookups.
- Use displayed test method names and lines to choose the nearest behavioral test.
- When project-configured historical references appear, treat them as pointers to context worth retrieving, not as decisions that still apply.
- When original historical context is needed, retrieve the exact archived Markdown record with `why`; never treat that record as proof of current behavior without checking code and tests.
- Inspect the declaration or exact method.
- Read additional implementation and tests when needed to establish behavior.

If the issue already identifies the relevant source, inspect it directly.

Missing exploration results do not establish absence. If terminology differs between the issue and the implementation, consult local documentation or ordinary text search rather than repeatedly guessing queries.

Explore provides orientation, not correctness guarantees. Use source inspection, tests and static analysis for verification. Do not treat its rows or concept-directory locations as runtime participation, type correctness or architectural compliance. Physical proximity is candidate-selection evidence, not functional relevance. Retrieve only what informs the next decision.

The explorer deliberately uses a narrow PHP token-stream index because Mago 1.67.0 exposes no stable batch declaration-navigation API. That exception is scoped to the experimental CLI and is not a precedent for analyzer or architectural rules: those must still prefer native Mago semantics and must not reconstruct PHP semantics. See `docs/explore.md` and `docs/explore-evaluation.md` for output contracts, measurements and negative results.

## Reproducible discovery and handoff

When preparing follow-up work, share useful discovery paths rather than lengthy reconstructed source summaries.

A compact discovery reference can include:

- canonical business terminology;
- a successful Explore query;
- a relevant declaration or method;
- the nearest behavioral test;
- relevant historical references;
- alternate terminology when the code and issue use different names.

Reuse evidence already obtained during the task. Do not perform additional investigation merely to populate a handoff.

Another agent should be able to repeat the discovery against the current source tree using the same tooling.

Preserve information that cannot be rediscovered mechanically: decisions, rejected alternatives, experimental observations, unresolved questions and their supporting evidence.

Treat shared discovery paths as navigation aids, not permanent guarantees. Verify them against the current revision when resuming work.

**Start fresh, not from scratch.**

## Kaly Mago contracts

The package is a dev dependency. Attributes express static metadata; they are not runtime interceptors. `KalyExtension::create()` enables the DI plugin by default, not architectural contracts, assertion analysis or custom lint rules. Pass `architecture: true` or an `ArchitecturePolicy` to enable architectural analysis; configure custom lint rules separately. `ArchitecturePolicy` also owns consumer-configured `BuildTimeOnlyRule` method boundaries. `analyzerPlugins: []` disables the default DI integration if unwanted. `PhpUnitRedundantAssertionPlugin` and `KalyTestsRedundantAssertionPlugin` are separate optional analyzer plugins with framework-specific diagnostic identifiers; do not treat them as one framework-neutral assertion engine.

- `RestrictedTo`: exact allowed lexical classes, no implicit self/subclass/test permission; use explicit `self::class` when intended. Local and external contracts intersect. Restrict canonical declarations, not receiver-specific inherited methods. Empty list allows no resolved caller.
- `TestOnly`: explicit file-based categories, authorized separately using `testSourceCategories`; no inferred permission from names, attributes or report fallback. Class-like signatures and body edges are checked when present; methods/functions use body edges. Other contracts still apply.
- `Sealed`: allow only listed direct descendants; reject unlisted abstract or interface branches; allowed branches may remain open or define their own contracts. Do not claim exhaustiveness or native type inference. Prefer native `@inheritors` when its semantics suffice.
- `BuildTimeOnlyRule`: explicit configured methods restricted to file/directory build-time boundaries; uses native resolved direct instance/static method targets without transitive call-graph analysis.
- Inventory is optional and target-specific; it reports aggregated resolved edges, not exact call sites or all dynamic uses. Never treat an empty inventory as proof of absence beyond its coverage.

Read [Kaly contracts and rules](references/kaly-contracts.md) for configuration and usage details, including known limitations, the fourteen independent lint rules and the SQL clock analyzer. Treat `ComplexConditionRule`, `HiddenMutationRule`, `CivilDayDurationComparisonRule`, `ArtificialDayEndRule` and `AmbiguousMidnightBoundaryRule` as exploratory readability signals: they are disabled by default, advisory and unsuitable for unconditional quality gates. Do not use future proposals (`RestrictedWrite`, mandatory `NamedArguments`, effect/context attributes) as installed features.

## Readability reviews

Readability is distinct from correctness and architectural compliance. Prefer simple code, an obvious happy path, predictable names, visible mutations and local reasoning.

Use exploratory readability diagnostics to identify candidates for review. Read `docs/readability.md` before configuring or running them. An independent worker should use `KalyExtension::createReadability()` rather than reusing the ordinary extension identity.

Do not treat readability findings as mandatory fixes. Do not extract methods, introduce abstractions or suppress diagnostics merely to obtain a clean report. When refactoring, preserve behavior, evaluation order and transaction boundaries; optimize for human understanding rather than metric improvement. A valid outcome is no code change.

For temporal code, distinguish instants, elapsed durations, civil calendar periods and civil time windows. Make temporal units and boundary inclusion explicit. Prefer named deadlines and half-open ranges where appropriate. Preserve the distinction between midnight and the end of a civil day. Local midnight can be nonexistent or ambiguous, so derive each civil date boundary independently rather than adding one day to a possibly normalized start instant. Test exact boundaries and timezone transitions. Do not convert an elapsed-duration contract into calendar arithmetic, or an inclusive business deadline into a strict bound, merely to satisfy a diagnostic.

## Design and verification workflow

When adding a boundary, first identify the operation or declaration that owns it. Prefer one legitimate write path rather than a new wrapper for every caller. Inspect actual callers and competing mutation primitives; avoid inverse dependencies by configuring external restrictions in the consumer when needed. A restricted method proves only the allowed resolved accesses, not that the allowed owner performs the required work, or that all mutations pass through that method.

For enforcement changes, verify the expected diagnostic code and the intended failure level on the **real code**, never on a copy. In a consuming project, never test the library: a test that redeclares a guarded class (or a stand-in) in a temporary project and checks that Kaly Mago or Mago rejects it proves the package, stays green when the project's real attribute or configuration is removed, and only adds duplicated plumbing. Prove the wiring instead with an analyzed, never-executed probe file that calls the real guarded symbol from a disallowed origin and carries `@mago-expect analysis:<code>` with a reason; an unfulfilled expectation fails `mago analyze`. Keep probes in a source category that no exemption covers. Allowed callers need no extra proof: the production code calling the primitive is analyzed. Valid/invalid fixtures belong to Kaly Mago's own test suite (see Developing extensions); a library defect goes upstream with a minimal repro, not into a consumer test. If changing a contract, check inheritance and cross-file behavior, and ensure unchanged callers/descendants are rechecked after contract or configuration changes. Compare a warm analysis with a clean complete analysis if correctness matters. Treat engine/worker failures as failed validation, not clean results. Record checks actually run.

For tight edit loops use the existing fast checks; run full architecture analysis before PR/merge when configured. Optional execution cadence does not make the declared contracts optional once enabled. Run the existing full validation gate before completing a change. Do not turn off architecture to bypass a finding.

## Developing extensions

Read [Extension development](references/extension-development.md) before touching analysis implementation or proposing a new feature.

- Inventory native capabilities before implementing. Use version-pinned docs, SDK types, upstream source/tests and executable minimal probes.
- Use Mago's native semantic facts, batched metadata and final merged reference graph. Do not write a second parser, receiver/type resolver, lexical-caller engine, inheritance engine or dependency graph.
- Prefer public `Mago\Sdk` APIs. Choose providers for real framework semantics, final graph hooks for project-wide relation policy, targeted hooks for local semantic checks, and lint for syntax patterns.
- If a native fact is unavailable or ambiguous, narrow the guarantee, reject unsupported configuration, or propose a minimal upstream improvement. Do not silently guess or add speculative infrastructure.
- Preserve dev-only/no-dev behavior, positive/negative/cross-file/incremental proofs, precise diagnostics and documented coverage. Avoid runtime interception or reflection-dependent attributes.

## Evidence and updates

Use [the audit](references/native-mago-audit.md) as a historical reference, not a mandate to enable every rule. Reassess native overlap on Mago upgrades. Distinguish documented, source-derived, upstream-tested and locally verified behavior. The companion `scripts/native-probes.php` is a native-only smoke corpus whose base assertions are pinned to and validated against Mago 1.67.0; use `--candidate` to evaluate another installed version. Capable candidates also run targeted probes for newer native capabilities such as Mago 1.68 `excessive-npath-complexity`, Guard `not-dependency` and generic `PDOStatement` iteration. It is not a complete conformance suite.
