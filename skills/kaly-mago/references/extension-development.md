# Developing and reviewing Mago extensions

Use this guide for changes to Kaly Mago itself or for new application-specific rules. For consumption, start with [native usage](native-mago.md) and [Kaly contracts](kaly-contracts.md).

## Native capability gate

Before adding a rule or attribute, write down the intended invariant in one sentence. Identify its unit (syntax, declaration, semantic reference, actual occurrence, flow, runtime behavior). Check native PHP, analyzer options/codes, PHPDoc scanner and type semantics, Guard and lint configuration. Check actual native positive/negative fixtures with Kaly disabled. Distinguish a missing feature from a disabled check or incorrect configuration.

Record the exact version, evidence, remaining gap and chosen smallest implementation. A custom feature is justified only by a real distinct guarantee. Native overlap can justify removing existing extension code as well as avoiding new code. Do not preserve redundant behavior just because a previous PR implemented it.

## Select the native extension point

| Problem | Mechanism |
|---|---|
| Local source shape/style | `Linter\Rule`, native source snapshots and resolved names |
| Project-wide restrictions on semantic references | `AfterAnalysisHook`, final `ProjectAnalysis` and `SymbolReferences` |
| Declaration/hierarchy contracts | Native `Codebase` metadata and direct/all ancestor/descendant queries |
| Local semantic checks | `MethodCallAnalysisHook`, `ClassLikeAnalysisHook`, `NodeAnalysisHook` with minimal requirements; verify actual context |
| Framework return types/call signatures | Native function/method return type or callable signature providers |
| Framework assertions | Assertion providers |
| Framework exception types | Function/method/expression throw providers |
| Dynamic property typing | `PropertyTypeProvider` |
| Guaranteed framework initialization | `class-initializers` config, declarative initializer registration, or initialization providers |
| Framework dispatch | `registerEntryPoint`, `registerAttributedEntryPoint`, or explicit `ReferenceRegistry` edges |
| Unavoidable false positive | Narrow `IssueFilterHook` only after semantic alternatives fail |

Do not use providers to fake types or facts solely to silence diagnostics. Do not globally suppress a native code because a framework sometimes triggers a false positive.

## Graph-first design

Use the final merged graph after analysis, not a per-file reconstruction. Native `ReferenceKind`: `Body`, `Signature`, `OverriddenMember`, `FunctionLikeReturn`, `PropertyRead`, `PropertyWrite`. An edge is not a call occurrence or a control-flow fact. Framework-added edges are part of the final graph. Query the exact kinds required by the contract, in batches:

```php
$context->analysis->references->getMultipleReferencesTo($members);
```

Use canonical declarations via `getDeclaringMethod`, `getDeclaringProperty`, and their plural forms. Use native `getMultipleDirectClassDescendants` for direct inheritance. Use the `TypeComparator` for type comparisons rather than writing another type system. Do not rebuild PHP method lookup, lexical scope, traits, alias resolution, dynamic dispatch, or inheritance. Native targeted hooks may filter by a target without exposing every resolved fact needed for enforcement; establish this with probes rather than assumptions.

In Mago 1.68.0 `findMethods(withAnyAttribute: ...)` supports filtered method metadata. Class/function queries do not yet have analogous filtered APIs. Use batched native metadata enumeration where necessary; share actual repeated discovery only when useful. Never skip attribute discovery based on an absent graph reference unless that precondition is proved for all relevant declarations and incremental states (including vendor metadata). A conservative adapter is acceptable; a second analyzer is not.

Handle ambiguous identities explicitly. Narrow or reject unsupported contracts rather than guessing. Canonical declaration restrictions cannot generally distinguish receiver-specific uses of an inherited shared member. Diagnostics can point to the origin declaration; do not reconstruct occurrences just for prettier locations.

## Verification

Use existing project gates (`make test` in the reviewed Kaly Mago repo). For every contract add positive and negative fixtures with the exact code, origin and failure severity. Include cross-file and Composer consumer cases when relevant. Test aliases, inheritance, traits, anonymous classes, homonyms, unresolved/dynamic cases and source boundaries only as relevant to the specific contract. Distinguish a known limitation fixture from a success proof.

For incremental tests, edit only the contract/config while leaving callers or descendants unchanged. Add/remove the attribute, widen/narrow permissions, change policy, and compare warm results with a fresh workspace. Check process exit status, valid JSON report and worker health; a missing/failed worker is not a pass. Include real dev-only installation, optimized autoload and no-dev runtime where the feature adds an attribute. Verify Windows/Unix paths for file-based authorization. Document coverage in the README and test the actual supported perimeter.

Use native-only probes to establish what Mago does without the Kaly worker. The supplied `scripts/native-probes.php` is a smoke corpus whose base assertions are validated against Mago 1.67.0; candidate mode also runs targeted newer-native probes when the installed binary supports them. It is included in this repository's `make test` gate in candidate mode. Run with an absolute executable path, e.g. `php scripts/native-probes.php --candidate php /path/to/project/vendor/bin/mago`, or use `make test-native-probes` in this repository. Omit `--candidate` with a Mago 1.67.0 binary (or run `make test-native-probes-reference`) to reproduce the exact historical baseline. It is a pinned smoke corpus, not a complete conformance suite. Do not generalize a smoke assertion beyond its exact fixture.

## Future research: not available contracts

- `RestrictedWrite`: native PropertyRead/PropertyWrite edges exist; test actual coverage of assignment, increment, compound assignment, unset, destructuring, array offsets, references, hooks, inherited/static properties, and distinction between slot write and object mutation. Prefer PHP asymmetric set visibility first.
- `@internal` boundaries: reuse existing PHPDoc if a real cross-package access gap is demonstrated; determine ownership from Composer/project sources, not namespace guesses. Guard already handles namespace policy. API classification is not access enforcement.
- `Exhaustive`: only the narrower policy preventing `default` from hiding enum case additions remains of interest; native match analysis already checks non-exhaustive reachable cases.
- `NamedArguments`: inherited names are already checked by Mago. Mandatory named call-site policy needs native resolved call/argument facts. Do not publish a name whose guarantee is not implemented.
- Effects/context: distinguish possible from required effects, conditional success/no-op, normal/exceptional exit and delegation. A graph edge is not proof of execution or committed transaction. No generic effect/context analyzer until native primitives and a useful contract are demonstrated.

## Upstream and maintenance

When blocked, isolate a minimal reproduction. Separate incorrect native resolution (a bug) from missing occurrence metadata (a feature). Ask for public SDK capabilities, not implementation details: attribute-filtered class/function metadata before worker transfer; optional resolved occurrence context with canonical target, lexical origin, source location, access kind and receiver when known. Do not require these APIs merely to ship an already useful narrower contract.

Batch IPC requests, request minimal fields and avoid expensive enumeration when a native filtered query is available. Benchmark with and without enabled architecture, on representative consumer code; do not sacrifice correctness for an optimistic prefilter. Prefer small feature-specific code until real common responsibilities appear. Use public `Mago\Sdk` only; no dependency on transport internals.

On upgrades, regenerate native inventories, compare source-derived annotations and SDK, run focused fixtures, reassess existing custom rules and remove obsolete workarounds. The full audit is versioned evidence, not a static promise about future Mago versions.

Sources: [SDK index](https://github.com/carthage-software/mago/blob/1.68.0/docs/content/en/extensions/reference/sdk-index.md), [references](https://github.com/carthage-software/mago/blob/1.68.0/docs/content/en/extensions/analyzer/analysis-results-and-references.md), [metadata](https://github.com/carthage-software/mago/blob/1.68.0/docs/content/en/extensions/analyzer/codebase-metadata.md), [entry points](https://github.com/carthage-software/mago/blob/1.68.0/docs/content/en/extensions/analyzer/entry-points-and-issue-filtering.md), [audit](native-mago-audit.md).
