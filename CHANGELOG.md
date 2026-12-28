# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.10.0] - 2026-12-28

### Changed

- Require Mago `^1.73` and use Mago 1.73.0 as the operational baseline while
  retaining the pinned Mago 1.67.0 native audit as historical evidence. The
  smoke corpus covers the improved native array inference plus targeted 1.68
  probes for `excessive-npath-complexity`, Guard `not-dependency` and generic
  `PDOStatement` iteration; the opt-in readability review includes native
  `excessive-method-length` and `excessive-npath-complexity`.

- The kaly-tests redundant-assertion analyzer consumes native `@this-out`
  expectation narrowing when available while preserving unreachable-chain
  analysis from the original `expect()` input. Variable-held and positive type
  chains narrowed by kaly-tests versions publishing that metadata can therefore
  expose redundant follow-up assertions without false reports in impossible
  chains.

### Fixed

- Private-parent methods with homonymous child declarations remain outside the
  guaranteed access-enforcement perimeter: `RestrictedTo` and method-level
  `TestOnly` target resolution now explicitly withhold those ambiguous
  parent-private targets instead of enforcing newer Mago reference edges that
  can conflate parent-scope access with explicit child static access. Inventory
  reports keep the canonical references without treating them as enforceable
  restrictions.

## [0.9.0] - 2026-12-16

### Added

- Scoped exploration can include complete method excerpts with `--source`,
  using a shared 6000-byte budget and explicit omissions. Scoped locations now
  count confirmed matching operations before display truncation.
- Ranked scoped test and documentation evidence, cross-module test discovery
  through declaration names, navigable conventional and PHPUnit attribute-based
  test methods, and exact file-line retrieval in discovered PHP test files.
- Optional configured historical reference display in exploration output through
  `referencePrefixes` or `--links`, with declaration/method scoping, compact
  omission counts and no tracker or archive resolution.
- Experimental `kaly-mago why` offline lookup for explicit historical Markdown
  records in project-owned local directories or Git archive refs, with lazy
  fetching disabled, root-relative Git archive paths, absolute Windows local
  paths and missing records distinguished from archive or directory failures.

### Changed

- The kaly-mago agent skill now covers progressive code discovery and
  reproducible discovery handoffs in addition to static-analysis guidance.
- The native Mago audit introduction is simplified around the current baseline,
  scope and evidence status.

## [0.8.0] - 2026-12-16

### Added

- Experimental read-only `kaly-mago explore` CLI for compact project overviews,
  concept/domain discovery, scoped capability discovery, symbol summaries, exact
  method source retrieval and file-line navigation. The command does not execute
  project code, boot the application or use reflection.
- Enum vocabulary, public operations including invokable controllers/handlers,
  bounded direct relationships, template/test/documentation discovery and
  explicit omission counts in exploration output.
- Automatic selective search-first indexing for concept and scoped queries, with
  normalized exact matching for compound concept names and compact
  concept-directory locations. Architectural locality selects inspection
  candidates without treating physical proximity as functional relevance;
  unfiltered project overviews remain exhaustive.
- Terminal-safe complete source retrieval for exact lookups, preserving ordinary
  formatting while visibly escaping unsafe control characters.
- Optional project-owned discovery metadata conventions and a small experimental
  `kaly-mago-explore.json` configuration, documented as unstable.
- Composer bin packaging for `vendor/bin/kaly-mago`, representative fixtures,
  behavior/consumer-install coverage, usage documentation and real-repository
  evaluation evidence including output-volume and scan-cost measurements plus
  known negative results.

## [0.7.0] - 2026-12-15

### Added

- Experimental opt-in readability diagnostics for complex conditions, hidden
  mutations, civil-day duration comparisons, artificial end-of-day timestamps
  and direct midnight-boundary rewrites. All are disabled by default, advisory,
  free of automatic fixes and selectable independently of the ordinary lint gate.
- `KalyExtension::createReadability()` for a dedicated worker whose distinct
  extension identifier can coexist with the ordinary Kaly worker.
- `docs/readability.md` covering consumer quick start, result handling, native
  Mago configuration and diagnostic contracts, with experimental evidence in
  `docs/readability-evaluation.md`.
- Repository-local `make readability` review using `.mago/readability-worker.php`
  without changing the normal `make check` or `make test` gates.

### Changed

- `NoNestedArrayPipelineRule` remediation guidance now prefers intermediate
  variables or a straightforward loop rather than automatic method extraction.

## [0.6.0] - 2026-12-15

### Added

- Opt-in `NoImplicitSqlClockReadRule` analyzer plugin reporting
  `kaly/no-implicit-sql-clock-read` when statically visible SQL passed to
  configured execution methods reads the database clock.
- SQL clock scanning for PostgreSQL/ANSI, MySQL, SQLite and Doctrine DQL
  dialect presets, including quoted-cast special inputs, PostgreSQL catalog
  qualification and nested comments, backtick identifiers, SQLite argument-less
  clock functions and configurable column-default exemptions.
- Static SQL extraction for literals, heredoc/nowdoc, statically visible
  interpolation and concatenation prefixes, statically evaluable
  `sprintf`/`implode` calls and class constants or local variables exposed as
  literals by Mago's native type inference, with documented false negatives.
- Semantic `kaly/invalid-sql-clock-sink` validation for explicitly configured
  sink classes, methods and argument indexes, both standalone and composed with
  architectural analysis.
- SQL clock activation, dialect, coverage and adoption documentation in
  `docs/sql-clock.md`.
- Opt-in `DisallowedPropertyNamesRule` for consumer-owned property declaration
  naming policies, with exact case-sensitive property matching, per-name
  explanations, source boundaries and declaring class-like exceptions. Registering
  a non-empty policy activates the rule like the package's other lint rules;
  the empty default policy reports nothing and consumers can still disable it
  in Mago configuration. Native probe evidence documents why `property-name`
  and Guard structural rules do not express that policy.

## [0.5.0] - 2026-12-15

### Added

- Configurable `BuildTimeOnlyRule` architectural analysis for explicit methods
  reserved to compilation or warmup phases, with path exemptions, inheritance-aware
  native method resolution and framework-independent diagnostics.
- Opt-in `FixtureScopeRule` analyzer plugin reporting configured expensive
  shared-fixture operations inside PHPUnit `setUp()` or kaly-tests `Scope::Test`
  resource lifecycle closures, semantic `kaly/invalid-fixture-scope-target`
  validation of configured methods and documented conservative coverage limits.
- Independently activatable redundant assertion analyzer plugins for PHPUnit
  and kaly-tests, with framework-specific diagnostics and regression corpora.
  PHPUnit coverage includes literal boolean assertions, and both integrations
  offer an opt-in trusted-values mode for documented runtime boundaries.

## [0.4.0] - 2026-12-14

### Added

- Architectural contract analysis, enabled independently through `KalyExtension::create(architecture: ...)`.
- `#[RestrictedTo]` method ownership contracts and consumer-owned `RestrictedCall` policies.
- Canonical inheritance composition, exact lexical caller authorization,
  external declaration-level restrictions and incremental architecture coverage.
- `#[TestOnly]` method, function and class-like contracts with explicit source-category authorization.
- `#[Sealed]` strict direct inheritance contracts, documented against native `@sealed`/`@inheritors` semantics.
- Optional targeted architectural inventory reports using Mago's native reference graph.
- `kaly/tpl-escaped-output` for explicit escaping in plain PHP templates.
- `kaly/no-direct-environment-access` and expanded clock-signature handling.
- `kaly/no-ambient-state-mutation` for process-wide state mutations outside bootstrap boundaries.
- Native Mago capability audit, agent skill and executable native probe corpus under `skills/kaly-mago/`.
- Documentation for native Mago contracts and for deciding between native PHP,
  analyzer, Guard, lint and Kaly guarantees.

### Changed

- Requires Mago `^1.66.3`; Mago 1.66.3 is the native-audit reference version,
  while probe validation can run in candidate mode against newer compatible releases.
- Consumer validation now covers the realistic combined worker: default kaly-di
  analysis, architectural contracts and lint rules together.
- Development tasks are owned by Make; Composer is used for dependency installation rather than task orchestration.
- The package is positioned as a Mago extension for architectural contracts,
  deterministic-code rules, Kaly integrations and native-capability guidance
  rather than only a small lint-rule collection.
- README documentation is restructured as an entry point, with detailed
  semantics moved to versioned documentation.
- kaly-di and kaly-tpl integration documentation is aligned with their 0.7 APIs,
  and CI validates the binding fixture against kaly-di 0.7.0.
- Architectural enforcement uses Mago's merged native reference graph instead
  of reconstructing lexical call sites or receiver resolution.
- Formatting validation now covers the native probe corpus.

### Fixed

- Architectural resolution edge cases for private methods, inherited static
  methods, traits and aliases, anonymous-class parent calls, intersection
  receivers, homonymous members and incremental analysis.
- Source-category matching across overlapping directories, Windows separators and glob patterns.

## [0.3.0] - 2026-12-02

### Added

- `kaly/no-source-scan-test` for architecture tests that scan PHP source.
- `kaly/prefer-list-helper` for recognized reindexed filter patterns.
- `kaly/no-nested-array-pipeline` for deeply nested array/list pipelines.
- Consumer proofs for using rules without installing Kaly packages.

### Fixed

- Rule resolution and argument-handling edge cases.
- Documented resolution limits.

## [0.2.0] - 2026-12-02

### Added

- Opt-in `kaly/no-exit` and `kaly/no-implicit-clock-read` rules.
- Initial rule catalogue documentation.
- PHP 8.6 test coverage.

### Changed

- Updated Mago support through 1.62.

### Fixed

- Relative clock literal handling.
- PHP 8.3 syntax in generated rule workers.
- Rule resolution and anchored path exemptions.

## [0.1.0] - 2026-11-19

### Added

- Initial kaly-di static analysis integration for Mago.
