# Mago native capability audit

> Historical audit snapshot. For integrated usage, start with [Kaly contracts](kaly-contracts.md).

**Baseline:** Mago 1.67.0; PHP targets 8.3–8.5.
**Scope:** native PHP, analyzer, PHPDoc, Guard, linter, public SDK and overlap with Kaly Mago.
**Evidence:** version-pinned source, documentation and upstream fixtures, plus a 25-case smoke corpus passed against Mago 1.67.0. This is a catalogue-level audit, not proof of every boundary case in all analyzer codes and lint rules.

## 1. Executive conclusion

Kaly Mago should be a small collection of additional guarantees and framework semantic adapters, not a second PHP analyzer or a replacement for Guard. The roadmap must start with the native contract, demonstrate a gap, and only then select an extension mechanism.

Most consequential findings:

- Native analyzer already checks parameter-name compatibility across overrides and implementations (`incompatible-parameter-name`). Do not build that part of `NamedArguments` again.
- `@no-named-arguments` already forbids named calls, including a class-level form; it is the inverse of requiring named arguments. It affects parameter-name compatibility and variadic reasoning. `literal-named-argument` is a separate lint convention, not a declaration-level mandatory-named policy.
- Native enum exhaustiveness and unreachable arms are already analyzed. A Kaly feature would need to express the narrower policy “do not mask missing cases with a default”.
- Native `@sealed`/`@inheritors` also inform type analysis. They permit abstract classes/traits and certain descendants of allowed declarations. Kaly's direct-only `Sealed` rejects unauthorized abstract intermediates; keep it only if that architectural distinction matters.
- Native `@must-use` and PHP 8.5 `#[NoDiscard]` already yield unused-call diagnostics. No custom MustUseResult.
- Native `ReferenceKind` includes **PropertyRead and PropertyWrite**. A restricted-write contract is worth a native-graph feasibility spike, not a new receiver analyzer. The presence of these enum values is not proof of comprehensive coverage.
- Native Guard and configurable `disallowed-functions` / `disallowed-type-instantiation` cover many proposed architectural constraints. `must-use-attribute` is also useful to require annotations on selected class-like declarations.
- `@internal` metadata and `require-api-or-internal` do not by themselves establish a package-ownership access guarantee. This is a targeted gap to test, not a reason to create a duplicate `Internal` attribute.
- Effects metadata exists and affects narrowing; no evidence here of a general consumer-defined effect calculus or a proof that a mandatory operation occurs on every normal exit path.

## 2. Evidence and reproducible baseline

All Mago links in this report are pinned to 1.67.0. Main sources:

- [PHPDoc dispatcher](https://github.com/carthage-software/mago/blob/1.67.0/crates/phpdoc-syntax/src/parser/internal/tag/mod.rs) and [metadata flags scanner](https://github.com/carthage-software/mago/blob/1.67.0/crates/codex/src/scanner/docblock.rs).
- [Analyzer issue codes](https://github.com/carthage-software/mago/blob/1.67.0/crates/analyzer/src/code.rs), [configuration](https://github.com/carthage-software/mago/blob/1.67.0/docs/content/en/tools/analyzer/configuration-reference.md), [fixtures](https://github.com/carthage-software/mago/tree/1.67.0/crates/analyzer/tests/cases).
- [Guard configuration](https://github.com/carthage-software/mago/blob/1.67.0/docs/content/en/tools/guard/configuration-reference.md).
- [Linter rules](https://github.com/carthage-software/mago/blob/1.67.0/docs/content/en/tools/linter/rules.md) and [configuration](https://github.com/carthage-software/mago/blob/1.67.0/docs/content/en/tools/linter/configuration-reference.md).
- [SDK index](https://github.com/carthage-software/mago/blob/1.67.0/docs/content/en/extensions/reference/sdk-index.md), [Codebase.php](https://github.com/carthage-software/mago/blob/1.67.0/composer/src/Sdk/Analyzer/Codebase.php).
- [Global configuration](https://github.com/carthage-software/mago/blob/1.67.0/docs/content/en/guide/configuration.md).

Observed catalogue sizes: 339 analyzer issue-code mappings in `code.rs`, 195 lint rules in the executable pedantic inventory across nine categories, and 3,990 files under the analyzer test-case tree (file count, not a count of individual assertions). The entire test suite was not individually reviewed. Prefer machine-generated inventories over handwritten copies:

```sh
mago --version
mago analyze --list-codes
mago lint --pedantic --no-extensions --list-rules --json
mago lint --explain literal-named-argument
mago list-files --command analyzer
```

`lint --list-rules` lists enabled rules, so it is not the complete catalogue under every configuration. The pedantic executable inventory is the rule catalogue for this baseline because the 1.67.0 rules reference omits rules added to the binary. Check effective config, severity and integration before claiming that a diagnostic blocks CI.

Evidence terminology throughout: **native** = supported by a documented option, implementation or upstream fixture; **partial** = demonstrated native capability but not the proposed full guarantee; **probe** = local experiment still needed unless an integration result is explicitly noted. Upstream fixtures are evidence of intended behavior, not locally executed results.

### 2.1 Mago 1.67.0 refresh

The 1.67.0 update leaves the analyzer issue-code count unchanged and still exposes no stable batch declaration-navigation API for the explorer. The PHP SDK adds `TypeAssertionKind::IsStrictSubclassOf` and `IsNotStrictSubclassOf` transport support. The linter adds `excessive-method-length` as a default warning with a configurable `count-only-code-lines` option.

The standard-library array plugins now infer more precise results for key-aware `array_filter()`, generic `array_map()` callbacks, list-preserving `array_merge()`, template-bound `array_replace()`, shape-preserving `array_slice()`, non-empty `array_reduce()`, and `array_first()`/`array_last()`. The smoke corpus includes a positive case covering key filtering, generic mapped keys, list merging and list-shape slicing. These improvements reduce native-array false positives; they do not make Kaly list helpers redundant because those helpers also carry behavioral contracts such as reindexing, strict predicates, duplicate detection and enum-aware uniqueness.

## 3. PHPDoc surface

### 3.1 Complete specialized dispatcher inventory

The dispatcher strips hyphens and normalizes case after recognizing vendor prefixes. The names below are conventional spellings of every explicitly handled normalized branch in the inspected source; generic documentation tags are intentionally excluded. Parser recognition does not establish semantic enforcement. `@yield` is specialized only with a vendor prefix; bare `@type` may be treated as ordinary hash-item documentation. Aliases do not imply identical support across external analyzers.

| Family | Recognized specialized tags |
|---|---|
| Parameters | `@param`, `@param-out`, `@param-closure-this`, `@param-immediately-invoked-callable`, `@param-later-invoked-callable` |
| Callable effects | `@pure-unless-callable-is-impure`, `@pure`, `@impure`, `@mutation-free`, `@external-mutation-free`, `@suspends-fiber` |
| Results and variables | `@return`, `@real-return`, `@var`, `@throws`, vendor-prefixed `@yield`, `@self-out` / `@this-out`, `@must-use` |
| Magic members | `@mixin`, `@property`, `@property-read`, `@property-write`, `@method`, `@seal-properties`, `@no-seal-properties`, `@seal-methods`, `@no-seal-methods` |
| Generics | `@template` / `@template-invariant`, `@template-covariant`, `@template-contravariant`, `@extends` / `@template-extends`, `@implements` / `@template-implements`, `@use` / `@template-use`, `@where`, `@consistent-templates` |
| Inheritance | `@require-extends`, `@require-implements`, `@sealed`, `@inheritors`, `@consistent-constructor`, `@enum-interface`, `@final` |
| Narrowing | `@assert`, `@assert-if-true`, `@assert-if-false`, `@ignore-nullable-return`, `@ignore-falsable-return` |
| Aliases | `@type`, `@import-type` (vendor prefixes commonly used; test syntax before adopting) |
| API | `@deprecated`, `@not-deprecated`, `@inheritdoc` / `@inheritdocs`, `@internal`, `@api`, `@experimental`, `@readonly`, `@no-named-arguments` |
| Debug | `@trace` |

Scanner trust order is unprefixed → Phan → PHPStan → Psalm → Mago for helpers using `VENDORS_BY_ASCENDING_TRUST`. Do not generalize that to every tag without inspecting its scanner. Diagnostic comments (`@mago-expect`, ignores) are a separate facility, not evidence that the PHPDoc type dispatcher recognizes every vendor tag as a semantic contract.

### 3.2 Important semantic families

| Contract | Native capability / evidence | Caveat |
|---|---|---|
| Generic variance and constraints | template declarations, variance, typed inheritance, where constraints; codes include `template-constraint-violation`, `incompatible-template-lower-bound`, `where-constraint-violation` | Per-tag syntax and inheritance combinations need targeted tests; do not generate custom generic contracts. |
| Return/parameter type assertions | typed PHPDoc, `@assert*`, self-out, param-out | Check actual flow behavior, by-reference and conditional branches; no runtime validation. |
| Magic APIs | native method/property metadata; non-documented member diagnostics; SDK providers | Annotation can describe behavior that is not implemented. Test framework correctness separately. |
| Required hierarchy | `@require-extends`, `@require-implements`; `missing-required-parent`, `missing-required-interface` | Trait and abstract inheritance exceptions are native semantics. |
| API lifecycle | common metadata flags for `@api`, `@internal`, `@experimental`, `@deprecated`, `@not-deprecated` | `@internal` is not proven package privacy; explicit check exists for missing API classification. |
| Return usage | `@must-use`, `#[NoDiscard]` | Discarded direct calls are checked; test explicit void casts, callbacks, wrappers and inheritance. |
| Effect assumptions | scanner sets PURE, MUTATION_FREE, EXTERNAL_MUTATION_FREE, SUSPENDS_FIBER | Must establish which flags are enforced on bodies versus trusted annotations. |
| Specialized flags | consistent constructor/templates, enum-interface, no-named-arguments | Prefer probes over invented semantics. |

### 3.3 Inheritance restrictions: `@sealed` and `@inheritors`

```php
/** @inheritors Success|Failure */
interface Result {}
final class Success implements Result {}
final class Failure implements Result {}
final class Pending implements Result {} // invalid-implement
```

`@sealed Success|Failure` is equivalent at scan time. The scanner records `permitted_inheritors`; class/interface merge propagates these sets. Native `is_permitted_to_inherit()` allows abstract classes and traits, and allows a concrete class-like when its own name or an allowed parent class/interface/used trait matches. Thus a strict direct-edge allowlist is not the native contract. An allowed branch may be extended natively. Explicitly unauthorized abstract intermediate declarations can nevertheless pass native checks.

Native annotations also restrict trait consumers (`invalid-trait-use`) and are used by negated `instanceof` reconciliation. Kaly's `#[Sealed]` does not replace that type information. A concrete demonstration is [negated_instanceof_drops_sealed_subtypes.php](https://github.com/carthage-software/mago/blob/1.67.0/crates/analyzer/tests/cases/negated_instanceof_drops_sealed_subtypes.php), in which the return is narrowed to the remaining permitted type.

References: [scanner](https://github.com/carthage-software/mago/blob/1.67.0/crates/codex/src/scanner/class_like.rs), [is_permitted_to_inherit](https://github.com/carthage-software/mago/blob/1.67.0/crates/codex/src/metadata/class_like.rs), [merge](https://github.com/carthage-software/mago/blob/1.67.0/crates/codex/src/populator/merge.rs), [trait checks](https://github.com/carthage-software/mago/blob/1.67.0/crates/analyzer/tests/cases/use_inheritance_error_path.php).

**Recommendation:** use native tags for ordinary type-aware hierarchy constraints and trait consumers; use Kaly `Sealed` only for strict declaration-level direct membership, including abstract intermediates and independently closed branches. Prefer PHP `final` for a completely non-extensible class.

### 3.4 Parameter names and named calls

```php
interface Transfer { public function execute(int $source, int $destination): void; }
final class BankTransfer implements Transfer {
    public function execute(int $from, int $to): void {} // incompatible-parameter-name
}
```

The upstream [method_signature_parameter_names.php](https://github.com/carthage-software/mago/blob/1.67.0/crates/analyzer/tests/cases/method_signature_parameter_names.php) tests interfaces, abstract methods, abstract trait methods, indirect interfaces and diamond inheritance. Diagnostic is a warning in the fixture; a CI threshold of error alone is insufficient to make all warnings blocking.

```php
interface Runner {
    /** @no-named-arguments */
    public function run(int $count): void;
}
```

The native [renamed-parameter fixture](https://github.com/carthage-software/mago/blob/1.67.0/crates/analyzer/tests/cases/no_named_arguments_parent_allows_renamed_parameter.php) permits an implementation renaming `count` to `times`. This is an intentional compatibility exemption. The [class-level fixture](https://github.com/carthage-software/mago/blob/1.67.0/crates/analyzer/tests/cases/class_level_no_named_arguments.php) shows that the tag applies to methods/constructors/attribute constructor usage and inherited non-overridden methods, but an untagged override can allow named arguments again; tagging a subclass does not retroactively change its untagged parent's declaration. Variadic list reasoning also changes.

The lint `literal-named-argument` checks literal call arguments; method calls and first argument are off by default. It cannot determine semantic exceptions for arbitrary method calls. It is not a replacement for a declaration-level mandatory-named contract on arbitrary expressions. Do not ship a Kaly stability-only `NamedArguments`; that first half is already native.

### 3.5 Purity, mutation and must-use

```php
/** @must-use */
function calculatedValue(): int { return 42; }
calculatedValue(); // unused-function-call
```

The analyzer [statement implementation](https://github.com/carthage-software/mago/blob/1.67.0/crates/analyzer/src/statement/mod.rs) checks `MUST_USE` or native `NoDiscard` and reports `unused-function-call`/`unused-method-call`. `#[NoDiscard]` is PHP 8.5; PHPDoc works for older targets. The native `no-unused-return-value` lint addresses a different issue: a private method whose value is never consumed anywhere; it suggests changing the declaration to void.

The [invocation post-processing implementation](https://github.com/carthage-software/mago/blob/1.67.0/crates/analyzer/src/invocation/post_process.rs) preserves stable method-call assumptions for pure/mutation-free calls and property narrowing for pure/mutation-free/external-mutation-free calls. Fiber suspension invalidates these assumptions. The scanner sets both mutation-free and external-mutation-free flags for `@mutation-free`. Native `impure-construct`, `impure-static-variable` and `side-effects-in-condition` diagnostics also exist. These facts do not prove complete interprocedural purity, transitive write exclusion, deterministic behavior, or any consumer-defined effects.

**Integration probe results:** a simple `echo` inside a `@pure` function reports `impure-construct`; a simple property increment inside a `@mutation-free` method reports no diagnostic. This confirms partial, tag-specific enforcement but not comprehensive purity checking. Remaining probes: transitive calls; writes to receiver vs external objects; globals; callbacks; unknown dynamic calls; time/randomness; false metadata; overridden declarations; external mutation freedom. Until then, use native annotations where applicable but do not claim a universal purity guarantee. Do not create a parallel effect engine.

### 3.6 API metadata and experimental use

`require-api-or-internal = true` requires classification for abstract classes, interfaces and traits. [Upstream fixture](https://github.com/carthage-software/mago/blob/1.67.0/crates/analyzer/tests/cases/missing_api_or_internal.php) explicitly exempts concrete classes, final classes and enums. It is not a rule requiring all public methods to have annotations.

`check-experimental = true` reports use of `@experimental` declarations from stable contexts. Experimental contexts are permitted. Native `enforce-class-finality` encourages final classes unless abstract, API-marked or known to have children. Do not equate any of these with a package-aware ban on consuming `@internal` declarations. A simple same-project cross-namespace use probe emitted no diagnostic, which is consistent with the absence of such a guarantee but does not probe every declaration target or package boundary. Guard can protect namespace/symbol boundaries explicitly.

## 4. Native PHP language and attributes

| Construct | Native behavior / relevant diagnostic or rule | Action |
|---|---|---|
| `#[Override]` (8.3 methods; 8.5 property support depends on configured target and native feature) | `invalid-override-attribute`, optional `check-missing-override`; property-related fixtures exist | Use PHP attribute; verify per-version property syntax. |
| `#[NoDiscard]` (8.5) | native discarded-result handling, semantics and version checks | Prefer native or `@must-use` for 8.3–8.4. |
| `#[Deprecated]` (8.4, additional targets in later PHP versions) | deprecated-symbol diagnostics and native availability checks | Prefer native attribute where supported and `@deprecated` otherwise; per-target behavior test. |
| `#[SensitiveParameter]` | native lint `sensitive-parameter`; runtime redaction is PHP's own guarantee | Not equivalent to taint tracking or sensitive data propagation. |
| `final`, `abstract`, `readonly`, visibility | native inheritance/override/initialization and write diagnostics | No duplicate attributes. |
| `private(set)`, `protected(set)` and property hooks | PHP 8.4+ language rules; invalid read/write, override and hook diagnostics | Prefer native visibility; only external collaborator write policy is a possible extension. |
| Enum and match | native enum case typing and exhaustiveness | Only add stricter explicit-case convention if justified. |
| Named arguments, typed class constants, variadics, by-reference | native call and declaration analysis | Prefer native checks. |

A PHP feature being parsed is not proof that all runtime behaviors are modeled. Set `php-version` explicitly; avoid relying on the running interpreter or latest-stable default.

## 5. Analyzer configuration and diagnostics

The native issue catalogue contains 339 identifiers in the inspected revision. Use the catalogue as the complete identifier source and group guarantees, rather than inventing additional diagnostic names. Important families:

| Family | Representative native diagnostics |
|---|---|
| Types and flow | invalid-argument, incompatible-return-type, invalid-return-statement, mixed-argument, nullable-return-statement, impossible-condition, redundant-type-comparison, paradoxical-condition |
| Arrays and generics | invalid-array-access, possibly-undefined-string-array-index, template-constraint-violation, where-constraint-violation, incompatible-template-lower-bound |
| Hierarchy and API | invalid-extend, invalid-implement, invalid-trait-use, incompatible-parameter-name, incompatible-parameter-type, incompatible-visibility, missing-api-or-internal, class-must-be-final |
| Calls and names | named-argument-not-allowed, invalid-named-argument, duplicate-named-argument, too-many-arguments, non-existent-method, incorrect-class-like-casing |
| Attributes | invalid-attribute-target, attribute-not-repeatable, non-existent-attribute-class, class-not-marked-as-attribute |
| Match and flow | match-not-exhaustive, unreachable-match-arm, unreachable-match-default-arm, match-default-arm-always-executed, unevaluated-code |
| Effects and unused | impure-construct, impure-static-variable, side-effects-in-condition, unused-function-call, unused-method-call, unused-method, unused-property |
| Properties | invalid-property-read, invalid-property-write, uninitialized-property, incompatible-property-hook-signature, override-final-property-hook |
| Exceptions | unhandled-thrown-type, dead-catch, incompatible-throw-type, too-wide-throw-type |
| API lifecycle | deprecated-class, deprecated-method, experimental-usage, unavailable-method |

### 5.1 Complete documented feature flag list

Defaults below are from the pinned configuration reference, not a measured local configuration.

| Default | Options |
|---|---|
| true | `find-unused-expressions`, `find-unused-definitions`, `memoize-properties`, `allow-possibly-undefined-array-keys` (deprecated), `register-super-globals`, `trust-existence-checks`, `allow-side-effects-in-conditions` |
| false | `find-overly-wide-return-types`, `find-overly-wide-throw-types`, `analyze-dead-code`, `check-throws`, `check-dead-catch`, `check-throw-type-covariance`, `strict-arithmetic`, `check-missing-override`, `find-unused-parameters`, `strict-list-index-checks`, `strict-array-index-existence`, `allow-array-truthy-operand`, `allow-operator-overloading`, `no-boolean-literal-comparison`, `check-missing-type-hints`, `check-closure-missing-type-hints`, `check-arrow-function-missing-type-hints`, `allow-implicit-pipe-callable-types`, `check-property-initialization`, `check-use-statements`, `check-name-casing`, `enforce-class-finality`, `require-api-or-internal`, `check-experimental` |

`check-dead-catch` depends on `check-throws`. Closure/arrow missing-type checks depend on `check-missing-type-hints`. `strict-array-index-existence` replaces the deprecated array-key switch and changes both diagnostics and inferred type. `strict-arithmetic` models possible integer overflow to float. `trust-existence-checks = false` is a deliberate stronger type policy, not universally desirable in dynamic PHP.

Other documented options: analyzer excludes, ignore (code, optional path patterns and message regex), baseline and variant, minimum-fail-level, class-initializers, unchecked-exceptions (hierarchy), unchecked-exception-classes (exact), plugin list and disable-default-plugins, performance thresholds. The default failure threshold is error. Baselines and ignores can hide a guarantee; review them as policy, not noise.

### 5.2 Practical strict-library profile (candidate, not blanket defaults)

```toml
php-version = "8.4"
[source]
paths = ["src", "tests"]
includes = ["vendor"]

[analyzer]
minimum-fail-level = "warning"
check-missing-type-hints = true
check-missing-override = true
check-name-casing = true
check-use-statements = true
check-property-initialization = true
find-overly-wide-return-types = true
strict-array-index-existence = true
strict-list-index-checks = true
require-api-or-internal = true
check-experimental = true
```

Run against a library before adopting. A warning threshold may make unrelated native warnings blocking; a baseline or explicit policy can be appropriate. Enable `check-throws`, `check-throw-type-covariance`, `find-overly-wide-throw-types` and optionally `check-dead-catch` as a separate strict exception profile after modeling vendor/framework exceptions. `@throws void` expresses no throws in the covariance check; absence of a tag means Throwable there. Do not assume complete runtime exception inference.

### 5.3 Exhaustiveness

```php
enum Status { case Draft; case Published; case Archived; }
function label(Status $status): string {
    return match ($status) {
        Status::Draft => 'draft',
        Status::Published => 'published',
    }; // match-not-exhaustive
}
```

Native tests: [non-exhaustive enum](https://github.com/carthage-software/mago/blob/1.67.0/crates/analyzer/tests/cases/flow_match_non_exhaustive_enum.php), [exhaustive enum](https://github.com/carthage-software/mago/blob/1.67.0/crates/analyzer/tests/cases/flow_match_exhaustive_enum.php). A default arm covers remaining cases, so the proposed Kaly policy must be precisely “enum match must explicitly enumerate cases; no default (even throwing)”. For narrowed enum types and mixed/union subjects, test with native inferred expression types. No general new exhaustiveness engine.

### 5.4 Framework and source configuration

`paths` = analyzed project sources; `includes` = parsed dependency metadata, not ordinarily linted/analyzed/formatted; `patches` refine supported type and semantic PHPDoc information without editing upstream files. Specific paths take precedence; check `mago list-files --command analyzer`. Kaly's external-reference behavior can require targeted include metadata even when the vendor package exists. Validate the reference graph explicitly; do not assume all dependency bodies are analyzed.

Built-in analyzer plugins: stdlib enabled; PSL, Flow PHP and PSR-11 opt-in. `class-initializers` can describe name- or hierarchy-scoped setup methods (e.g. PHPUnit setup). Prefer native config or semantic providers over ignore rules.

## 6. Guard: project-wide boundaries and structural contracts

Guard has two independent modes; default runs both. Configuration accepts excludes, baseline, baseline variant, and minimum fail level. No native member-level restriction selector is documented here; previous probes rejected a `Class::method` target. Namespace/source patterns are not exact lexical class caller identities. Guard is not a replacement for canonical member-level RestrictedTo.

### 6.1 Perimeter

- `layering`, `layering-reason` express ordered dependency direction.
- `[guard.perimeter.layers]` defines reusable namespace/path groups.
- `[[guard.perimeter.rules]]`: `namespace`, `permit`, `reason` form an allowlist for a namespace. Paths can be symbols, namespace patterns, `@global`, `@all`, `@self`/`@this`, `@native`/`@php`, `@layer:name`.
- `[[guard.perimeter.restrictions]]`: `dependency`, `allow-from`, `deny-from`, `kinds`, `reason`. Target restrictions run before ordinary permits/layering. Deny wins. Kinds: `class-like`, `function`, `constant`, `attribute`. Restriction-only config does not implicitly forbid unrelated dependencies.

Example: protect a gateway class boundary, not just one method:

```toml
[[guard.perimeter.restrictions]]
dependency = 'App\Infrastructure\Gateway'
allow-from = ['App\Infrastructure\']
kinds = ['class-like']
reason = 'The gateway belongs to infrastructure.'
```

Example: prohibit native time and environment functions in domain namespaces (scope based on namespaces, not source directories):

```toml
[[guard.perimeter.restrictions]]
dependency = 'time'
deny-from = ['App\Domain\**']
kinds = ['function']

[[guard.perimeter.restrictions]]
dependency = 'getenv'
deny-from = ['App\Domain\**']
kinds = ['function']
```

These examples follow the documented grammar but have not been executed. Check namespace wildcard semantics against the actual project and prove allowed/forbidden use. They do not distinguish `date()` with/without timestamp or `umask()` read/write.

### 6.2 Structural

Selectors: `on` (required name glob), `not-on`, `target` (class, interface, trait, enum, function, constant). Constraints: `must-be`, `must-be-named`, `must-be-final`, `must-be-abstract`, `must-be-readonly`, `must-implement`, `must-extend`, `must-use-trait`, `must-use-attribute`, `only-public-methods`, `reason`.

Inheritance/attribute requirements accept string, list (AND), list of lists (OR of ANDs), or `@nothing` to forbid any value. `only-public-methods` allows named methods without requiring they exist; only directly declared public methods are checked, not inherited/trait-provided methods. Case-insensitive method names.

```toml
[[guard.structural.rules]]
on = 'App\Application\Command\**'
target = 'class'
must-be-final = true
must-be-readonly = true
only-public-methods = ['__construct', '__invoke']
```

The integration probe for the comparable structural fixture reports both `must-be-final` and `only-public-methods`. A structural rule may require an attribute on a matching class-like declaration. This is potentially sufficient for contract-presence checks on selected declarations. It cannot by itself enforce the actual value/strength of a RestrictedTo method allowlist. Prefer a simple architecture policy over a separate RequireAttribute framework.

## 7. Linter: catalogue and overlap

The executable pedantic inventory contains 195 rule entries. The following complete ID inventory was extracted from `mago lint --pedantic --no-extensions --list-rules --json`. The 1.67.0 rules reference still omits at least `excessive-method-length` and `no-legacy-constructor`, so use the executable inventory for this baseline. Use the native rule reference, when present, for each rule's severity, activation, PHP version, integration, options, examples and safety of fixes. Do not copy upstream descriptions into a parallel manual. A rule's existence is not activation: some require a framework or are disabled by default.

### Clarity (22)

`no-empty`, `explicit-octal`, `instanceof-stringable`, `literal-named-argument`, `no-hash-emoji`, `no-isset`, `no-multi-assignments`, `no-nested-ternary`, `no-shorthand-ternary`, `no-variable-variable`, `readable-literal`, `str-contains`, `str-starts-with`, `tagged-fixme`, `tagged-todo`, `use-dedicated-expectation`, `use-simpler-expectation`, `use-specific-expectations`, `valid-docblock`, `missing-docs`, `no-negated-ternary`, `no-short-bool-cast`.

### Best practices (49)

`final-controller`, `no-inline`, `psl-output`, `combine-consecutive-issets`, `loop-does-not-iterate`, `middleware-in-routes`, `no-array-accumulation-in-loop`, `no-direct-db-query`, `no-ini-set`, `no-literal-namespace-string`, `no-parameter-shadowing`, `no-side-effects-with-declarations`, `no-sprintf-concat`, `prefer-anonymous-migration`, `prefer-array-spread`, `prefer-explode-over-preg-split`, `prefer-first-class-callable`, `prefer-test-attribute`, `psl-array-functions`, `psl-data-structures`, `psl-datetime`, `psl-math-functions`, `psl-randomness-functions`, `psl-regex-functions`, `psl-sleep-functions`, `psl-string-functions`, `require-namespace`, `single-class-per-file`, `use-wp-functions`, `no-implicit-model-query`, `prefer-array-validation-rules`, `prefer-casts-method`, `prefer-dedicated-status-assertion`, `prefer-fake-helper`, `prefer-interface`, `prefer-while-loop`, `prefer-arrow-function`, `prefer-datetimeimmutable-create-from-timestamp`, `prefer-early-continue`, `prefer-early-return`, `prefer-null-coalescing-assignment`, `prefer-pre-increment`, `prefer-self`, `prefer-self-return-type`, `prefer-static-closure`, `prefer-view-array`, `sorted-integer-keys`, `use-compound-assignment`, `yoda-conditions`.

### Consistency (27)

`assertion-style`, `file-name`, `no-alternative-syntax`, `no-hash-comment`, `array-style`, `block-statement`, `braced-string-interpolation`, `no-alias-function`, `no-php-tag-terminator`, `no-trailing-space`, `string-style`, `ambiguous-constant-access`, `ambiguous-function-call`, `class-name`, `constant-name`, `enum-name`, `function-name`, `interface-name`, `lowercase-keyword`, `lowercase-type-hint`, `method-name`, `no-fully-qualified-global-class-like`, `no-fully-qualified-global-constant`, `no-fully-qualified-global-function`, `property-name`, `trait-name`, `variable-name`.

### Deprecation (7)

`deprecated-cast`, `deprecated-shell-execute-string`, `deprecated-switch-semicolon`, `explicit-nullable-param`, `no-underscore-class`, `no-void-reference-return`, `optional-param-order`.

### Maintainability (12)

`cyclomatic-complexity`, `excessive-method-length`, `excessive-parameter-list`, `kan-defect`, `too-many-enum-cases`, `too-many-methods`, `too-many-properties`, `excessive-nesting`, `halstead`, `no-goto`, `no-boolean-flag-parameter`, `no-else-clause`.

### Redundancy (32)

`inline-variable-return`, `no-iterator-to-array-in-foreach`, `no-redundant-literal-return`, `no-redundant-use`, `no-self-assignment`, `no-duplicate-match-arm`, `no-empty-comment`, `no-empty-loop`, `no-is-null`, `constant-condition`, `no-closing-tag`, `no-noop`, `no-null-property-init`, `no-protected-in-final`, `no-redundant-binary-string-prefix`, `no-redundant-block`, `no-redundant-continue`, `no-redundant-else`, `no-redundant-file`, `no-redundant-final`, `no-redundant-isset`, `no-redundant-label`, `no-redundant-math`, `no-redundant-method-override`, `no-redundant-nullsafe`, `no-redundant-parentheses`, `no-redundant-readonly`, `no-redundant-string-concat`, `no-redundant-write-visibility`, `no-redundant-yield-from`, `no-unused-return-value`, `redundant-static`.

### Security (15)

`no-db-schema-change`, `no-insecure-comparison`, `no-literal-password`, `no-unescaped-output`, `prepared-sql`, `sensitive-parameter`, `tainted-data-to-sink`, `validated-sanitized-input`, `disallowed-functions`, `disallowed-type-instantiation`, `no-roles-as-capabilities`, `no-short-opening-tag`, `nonce-verification`, `require-preg-quote-delimiter`, `no-debug-symbols`.

### Safety (9)

`no-error-control-operator`, `no-eval`, `no-ffi`, `no-global`, `no-request-variable`, `no-shell-execute-string`, `no-unsafe-finally`, `no-request-all`, `no-service-state-mutation`.

### Correctness (22)

`no-missing-format-argument`, `no-only`, `assert-description`, `no-legacy-constructor`, `identity-comparison`, `ineffective-format-ignore-next`, `ineffective-format-ignore-region`, `no-assign-in-argument`, `no-assign-in-condition`, `no-dead-store`, `no-empty-catch-clause`, `no-redundant-variable`, `no-unused-closure-capture`, `no-unused-global`, `no-unused-static`, `strict-assertions`, `strict-behavior`, `strict-types`, `suspicious-explode-arguments`, `switch-continue-to-break`, `use-specific-assertions`, `invalid-open-tag`.

### 7.1 Especially relevant rules

| Native rule | Documented behavior | Boundary |
|---|---|---|
| `disallowed-functions` | configurable names/extensions, per-entry level and help; enabled by default with empty deny lists | No argument-sensitive decision; special language constructs and callable aliases need probes. |
| `disallowed-type-instantiation` | configurable types and help; disabled by default | Bans direct construction, not general use; private constructors or RestrictedTo for factory exceptions. |
| `property-name` | camel/snake-case declaration style; `camel`/`either` options; disabled by default | Cannot reject selected otherwise-valid names or allow per-declaration exceptions. |
| `literal-named-argument` | literal arguments; first-argument and method checks optional, off by default | Syntax convention, not target-level contract. |
| `no-ini-set` | native direct call check | Only part of ambient-state policy. |
| `no-global` | global keyword and `$GLOBALS` | Not all process-wide state or environment access. |
| `no-side-effects-with-declarations` | declaration-file convention | Not generic purity or all runtime effects. |
| `no-service-state-mutation` | Symfony integration, direct property mutation patterns; configurable namespaces, allowed methods and reset interfaces | Disabled by default; framework/path conventions; not deep or transitive writes. |
| `tainted-data-to-sink` | direct user input in sink expression (echo/print/configured functions) | Source code uses `is_user_input` on the expression; not an audited interprocedural taint system. |
| `no-unescaped-output` | WordPress integration | Not Kaly template trust/context semantics. |
| `psl-datetime`, `psl-randomness-functions`, `psl-array-functions` | PSL integration preferred APIs | Not interchangeable with deterministic injected clocks or Kaly list helpers. |
| `no-boolean-flag-parameter` | flags boolean parameters | Useful when named arguments merely disguise an ambiguous API. |
| `excessive-method-length` | line-count metric with threshold and `count-only-code-lines` option; enabled as a warning by default | Exploratory readability signal, not a mandate to extract methods mechanically. |

Example native configuration, independent of Kaly:

```toml
[linter.rules]
disallowed-functions = { level = 'error', functions = [ { name = 'getenv', help = 'Inject configuration.' }, { name = 'time', help = 'Inject a clock.' } ], exclude = ['src/Bootstrap/'] }
disallowed-type-instantiation = { enabled = true, level = 'error', types = [{name = 'PDO', help = 'Use the connection factory.'}], exclude = ['src/Infrastructure/'] }
```

Per-rule `exclude` is native and keeps other lint checks active. Verify boundary matching and exclusions against production paths. Use a single native rule rather than implementing a custom generic blacklist. Integration probes observed no `disallowed-functions` diagnostic for `exit`/`die` under either PHP 8.3 or 8.4 targets; no native `no-exit` rule appears in the 195-ID catalogue.

For selected property declaration names, the executable probe corpus now shows two native boundaries: `property-name` with `camel = true` reports a snake-case control but accepts both `$updatedAt` and `$publishedAt` because both satisfy the casing convention, and Guard rejects `target = 'property'` as an unknown structural target. Native exclusions can exempt paths, but not individual `ClassLike::$property` declarations. This leaves a demonstrated gap for a small consumer-owned declaration policy; it is not evidence for a default property blacklist.

## 8. Public SDK capability map

Public `Mago\Sdk` API (`@api`) only; do not rely on `Mago\Sdk\Internal` transport. The SDK index is the complete categorized public index. Not all public types are valid at every lifecycle phase.

| Domain | Native API | Implication |
|---|---|---|
| Registration | `Plugin`, `PluginDefinition`, `PluginRegistry`, `Extension`, `Worker` | Use documented registration, not protocol. |
| Lifecycle | Initialization, CodebaseScan, BeforeAnalysis, AfterFileAnalysis, AfterAnalysis | Stub creation, metadata, per-file and final project hooks; final graph enforcement belongs in AfterAnalysis. |
| Metadata | `Codebase`, `ClassLikeMetadata`, `FunctionLikeMetadata`, `ParameterMetadata`, `AttributeMetadata`, `PropertyMetadata`, enum/constant/template/type metadata, flags | Canonical declaration data. No AST reparse. |
| Attribute discovery | `findMethods(withAnyAttribute: ...)` with `MethodFields`; class/function names + plural metadata queries | 1.67.0 Codebase has no `findClassLikes`/`findFunctions`; shared batched enumeration is a temporary adapter. |
| Hierarchy | direct/all descendants, ancestors, batched forms, `getDeclaringMethod`, `getDeclaringProperty` | Use native relationships; verify private/trait/alias gaps. |
| References | `ProjectAnalysis`, `SymbolReferences`, `ReferenceOrigin`, `SymbolReference`, `ReferenceKind`, `ReferenceRegistry` | final aggregated semantic edges; contributed framework edges can affect policy. |
| Reference kinds | Body, Signature, OverriddenMember, FunctionLikeReturn, PropertyRead, PropertyWrite | Query appropriate kinds. Occurrences/access context not equivalent to edge kinds. |
| Targeted hooks | NodeAnalysisHook, MethodCallAnalysisHook, ClassLikeAnalysisHook, targets, requirements | Native filters and inferred types; prior probes show method filter is not proof of canonical target or caller. |
| Semantic types | Type, TypeComparator, unions, scalar/list/shape/object/callable/enum/generic/derived types | Delegate equality/containment/overlap; do not reimplement types. |
| Call semantics | Function/MethodReturnTypeProvider, CallableSignatureProvider, CallableSignatureOverride, EffectiveCallableSignature, Invocation, Argument | Model framework APIs; signature and argument providers are not necessarily suitable general validation hooks. |
| Assertions | Function/MethodAssertionProvider, InvocationAssertions, type/simple/integer/key/count/variable assertions, including strict subclass type assertions | Native downstream type narrowing. |
| Exceptions | Function/Method/ExpressionThrowTypeProvider | Model framework exceptions instead of blanket ignores. |
| Properties | PropertyTypeProvider, PropertyAccess, PropertyAccessKind, PropertyType, PropertyInitializationProvider | Semantic read/write and initialization information; provider can change types, so do not abuse for reporting-only policy. |
| Framework initialization | ClassInitializerProvider, ClassInitializer, AttributedClassInitializer | Native known lifecycle methods or provider; use config first for simple method names. |
| Framework entry points | registerEntryPoint, registerAttributedEntryPoint, MethodTarget, ClassTarget | Model framework dispatch for unused-symbol analysis; graph contains accepted contributed edges. |
| Issue filtering | IssueFilterHook, IssueFilterDecision | Last resort; Keep/Remove only; provide semantic facts first. |
| Syntax/source | SourceFile, Node, NodeKind, ResolvedName, CallExpression, AttributeExpression, CallArgument | Use native source snapshot and types; lint syntax, don't reconstruct PHP resolution. |
| Reporting | Issue, Annotation, Level, TextEdit, Safety, SourceLocation, Span | Diagnostics and explicit safe/unsafe edits. |
| Parallel and performance | WorkerReducer, CancellationTokenInterface, batched queries, lazy FileAnalysis artifacts | Avoid per-symbol IPC and full metadata transfers; benchmark only after correctness. |

### 8.1 RestrictedWrite deserves a new feasibility study

The public [ReferenceKind enum](https://github.com/carthage-software/mago/blob/1.67.0/composer/src/Sdk/Analyzer/ReferenceKind.php) explicitly distinguishes property reads and writes. The [reference API docs](https://github.com/carthage-software/mago/blob/1.67.0/docs/content/en/extensions/analyzer/analysis-results-and-references.md) document reading final edges and adding property writes from framework extensions. The [property provider docs](https://github.com/carthage-software/mago/blob/1.67.0/docs/content/en/extensions/analyzer/properties-and-initialization.md) also expose Read/Write access kind and receiver type.

This overturns the assumption that no read/write primitive exists. It does NOT prove that every property write is represented or that canonical member identities suffice. Probe native graph for assignment, compound assignment, increment, unset, destructuring, array offset, references, static properties, hooks, inherited private homonyms and vendor metadata. Distinguish writing the property slot from mutating the object it references. Test exact lexical origin and warm/fresh equivalence. If a useful direct-write contract is expressible, implement only that; otherwise defer.

### 8.2 Actual SDK gaps to raise upstream

1. Attribute-filtered class-like and function queries (source confirms only `findMethods` exists). Request filtering before PHP-worker transfer; do not prescribe index implementation.
2. Resolved occurrence context: canonical target, lexical origin, source span, access/use kind, static receiver when relevant. Optional collection to avoid default memory overhead; prior graph-first PR has concrete reproductions.
3. Native graph correctness for private-parent/child homonyms: separate bug report from feature request. Correct canonical edge does not require adding occurrences.
4. Exact coverage and identity of property read/write edges, ambiguous symbols and shared trait/interface declarations. Probe before requesting APIs.

## 9. Existing Kaly Mago: decision matrix

Based on the production-rule files at baseline `9851ba0c` and PR #9/#10 reviews. These are engineering decisions proposed by this audit, not modifications to the repository.

| Existing feature | Native alternative | Decision |
|---|---|---|
| RestrictedTo / RestrictedCall | Guard symbol/namespace restrictions, PHP visibility | **Complement.** Method-level exact lexical policy is distinct. Retain graph-first implementation and documented false negatives. |
| TestOnly | Guard namespace boundaries, API/experimental metadata | **Complement.** File-authorized, per-member and per-class annotation is distinct. Ensure class-level signature/body edges and path boundaries. |
| Sealed | @sealed/@inheritors, final | **Complement but narrower audience.** Strict direct-edge semantics and validation; recommend native first. Consider removing if no actual consumer requires stricter semantics. |
| NoAmbientStateMutationRule | no-ini-set, no-global, disallowed-functions, Guard | **Partial.** Native covers unconditional forbidden functions; Kaly distinguishes mutating vs reading accessor (`umask()` / `umask(null)` vs setter). Keep until native parity; reduce generic blacklist only if fixtures demonstrate equivalent behavior. |
| NoDirectEnvironmentAccessRule | disallowed-functions, Guard, no-global | **Partial.** Native functions restrictions do not necessarily capture environment superglobal reads with Kaly file exceptions. Test getenv/putenv and $_ENV/$_SERVER scope; keep gap, consider native config for the simple calls. |
| NoExitRule | disallowed-functions | **Complement.** Simple probes confirm no blacklist diagnostic for direct exit/die constructs on PHP 8.3/8.4 targets; preserve until native parity. Probe exception file scope and aliases before broader claims. |
| NoImplicitClockReadRule | disallowed-functions, disallowed-type-instantiation, Guard | **Complement.** Kaly distinguishes explicit timestamp and relative date strings; a global blacklist also forbids deterministic uses. Native deny list suffices for unconditional `time()` etc. Don't remove argument-aware guarantee. |
| DisallowedPropertyNamesRule | property-name, Guard structural | **Complement.** Native `property-name` enforces casing, not selected names, and Guard has no property target. Kaly is consumer policy with exact names, explanations, source roots and declaring-member exceptions; registering a non-empty policy activates it. |
| NoNestedArrayPipelineRule | array style/preferred native functions and complexity rules | **Complement.** Specific nesting of array_map/filter and wrappers is not in catalogue; Kaly opinion. |
| NoSourceScanTestRule | disallowed-functions/types per-file; Guard | **Complement/partial.** Kaly distinguishes source paths from legitimate fixture/template reads. Native coarse blacklist may overreject. Prefer Guard for actual architecture restrictions. |
| PreferListHelperRule | PSL array functions and other native idioms | **Complement.** Specific re-indexed filter and Kaly helper semantics. Optional style rule. |
| TplEscapedOutputRule | no-unescaped-output (WordPress), tainted-data-to-sink | **Complement.** Kaly Html trust model and contextual escaping differ; native taint lint only direct patterns. Avoid general security guarantees; semantic trusted-HTML improvement may be upstream/SDK provider work. |
| DiPlugin | native PSR-11 plugin; return/signature/type providers | **Complement.** Kaly bindings are domain-specific facts. Review current plugin against native PSR-11 first; do not duplicate generic container return-type logic. |
| Targeted inventory | native reference graph; separate navigation tooling | **Complement, minimal.** Contract report not call-site discovery. |

## 10. Revised architectural roadmap

| Proposed feature | Decision | Next evidence |
|---|---|---|
| MustUseResult / NoDiscard clone | Native / reject | Use @must-use or #[NoDiscard]. |
| Parameter-name stability | Native / reject | Enable warning blocking as appropriate, note no-named-arguments exemption. |
| NamedArguments (mandatory named) | Partial / defer | Test literal lint vs semantic declaration policy. Wait for trustworthy call identity/arguments. |
| Exhaustive | Native for coverage; complement for explicit enum cases | Prototype no-default only if practical and native typed match subjects available. |
| NamespaceVisibility | Guard first | Document actual native namespace configuration. Avoid new attribute absent concrete local contract. |
| Internal API/package ownership | Partial / probe | Verify native @internal access semantics, package vs namespace, signature leaks, vendor tests. Reuse annotation if adding missing guarantee. |
| EntryPoint | Native semantic entry-point registration + existing RestrictedTo when appropriate | Separate framework references from “no direct PHP caller” policy; empty restriction can also reject contributed native edges. |
| RequireAttribute | Guard first | Use must-use-attribute for matching class-likes; only consider additional method/value validation if proven necessary. |
| RestrictedWrite | Research, earlier than previously planned | Native PropertyWrite edges are present. Verify direct canonical property-slot write semantics. |
| Effects / contexts | Research | Establish native purity semantics, do not claim must-execute or transaction context from aggregated edges. |
| Sealed | Complement with native-first guidance | Do not replace native type annotation; compare practical cases. |
| Literal/statically known values | Native type contracts first | literal-string, literal unions, shapes/ranges and SDK types; exact meaning of compile-time value is a separate question. |

**Priority after release:** P0 native docs and reproducible probes; P1 eliminate duplicate proposed parameter-name/must-use work; P1 evaluate property-write graph and package visibility; P2 optional strict enum-default policy; P3 named-call policy if SDK permits; semantic research only for effects/context. No feature should be developed just to make the roadmap complete.

## 11. Practical recipes

1. **Public library:** final implementation classes, explicit @api or @internal on interfaces/abstract classes/traits, `require-api-or-internal`, `enforce-class-finality`, Guard internal namespace restrictions. Kaly only for package rules/precise methods not expressible natively. Native @sealed if type closure is needed; Kaly Sealed if direct intermediate declarations must be controlled.
2. **Layered app:** Guard perimeter layers and restrictions; structural final/readonly/only-public-methods conventions. RestrictedTo for mutation primitives on an otherwise public entity. Behavioral tests still prove auditing and atomicity.
3. **Determinism:** native disallowed-functions for unconditional ambient reads; Kaly argument-aware time/environment rules for allowed deterministic variants. Purity annotations describe separate semantic facts; they are not a clock abstraction.
4. **Safe results:** @must-use on older PHP or #[NoDiscard] on PHP 8.5. Native no-unused-return-value detects redundant result-producing private methods. Domain tests establish the correctness of returned data.
5. **Explicit decisions:** native match-not-exhaustive with enum matches without default. Explicit throwing enum arm is acceptable when intentional. A separate no-default policy may prevent future additions from being hidden.
6. **Frameworks:** use native class-initializers config or registerAttributedClassInitializer; register method entry points and add framework-known references; provide return/throw/assertion facts before filtering diagnostics. Ensure architectural restrictions account for framework-added references explicitly.
7. **Exceptions:** enable check-throws/covariance with a documented exception policy; use targeted patches/provider for vendor semantics; avoid global unchecked Throwable. Tests still verify rollback, error propagation, delivery behavior.

## 12. Verification corpus and upgrade process

The companion `native-probes.php` is an independently runnable smoke baseline, using Mago alone with no Kaly worker. It checks selected positive/negative behaviors and exits nonzero on missing expected or unexpected analyzer codes. The corpus is not a replacement for upstream tests. After integration it was executed with the pinned Mago 1.67.0 binary and all 25 scenarios passed.

Outstanding probes, in priority order:

- Parameter-name stability incl class-level `@no-named-arguments`, override widening, warning threshold, unpacking.
- All native `@internal` declaration targets and direct/cross-package/body/signature leaks; compare with Guard and PHP public API.
- Native property read/write edges through the SDK (not a native-only CLI diagnostic); static/dynamic, compound, by-reference, unset, inheritance, property hooks, aliasing. Compare final merged warm graph to cold graph.
- Deeper `@pure`, mutation-free and external-mutation-free validation versus trusted metadata, `@suspends-fiber`, callable annotations, deep mutation; the simple integrated probes cover only one positive purity diagnostic and one missing mutation-free diagnostic.
- `@must-use`/`#[NoDiscard]` discarded calls, inherited contracts, explicit `(void)` at PHP 8.5, native analyzer toggles.
- Guard namespace pattern boundaries and method selector rejection; structural `@nothing`; aliases and redundant implements.
- NoExit edge cases beyond the simple PHP 8.3/8.4 blacklist probes, environment/ambient accessor parity, source boundaries, nested paths and Windows.
- Native annotations that remain parser-only/metadata-only in this audit: `@consistent-*`, `@enum-interface`, `@seal-*`, `@readonly`, `@final`, `@real-return`, `@yield`, vendor alias and inheritance corner cases. Verify individual enforcement rather than making blanket claims.
- Native source inclusion, dependency metadata vs body references, framework contributions and stale incremental diagnostics.

Upgrade procedure: pin binary/target, regenerate enabled lint and issue-code inventories, compare source-derived tag dispatcher and public SDK, run the focused corpus, classify changes as added/removed/widened/narrowed guarantees, reassess Kaly overlaps. Keep native default behavior separate from project policy and fixture-specific flags. Do not promote an undocumented implementation detail to a stable public contract.

## 13. Audit limitations and decisions

- Review is intentionally pinned to 1.67.0, not an assertion about future versions. The current Kaly Mago composer constraint is `^1.67`.
- Source and upstream tests were inspected remotely. The pinned native probe corpus was executed against Mago 1.67.0 in this repository and passed; deeper probe items remain open. No performance numbers are claimed.
- The complete specialized tag-dispatch and executable lint-ID catalogues are included, and the complete analyzer/SDK native indexes are linked; a per-code, per-tag semantic proof for every entry is not completed. Native assertions above cite the inspected source and documents; probe items remain open.
- The original Kaly implementation review was performed at an older commit and PR state; the decision matrix is architectural guidance, not a guarantee of branch state.
- Recommendations remain proposed next steps unless separately implemented and released.
