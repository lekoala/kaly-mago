# Exploration prototype evaluation

This document records the first real-repository evaluation of the experimental
`kaly-mago explore` prototype. It is evidence for a design review, not a
performance guarantee and not proof that the command improves every workflow.

Date: 2026-12-16
Prototype: repository working tree for the experimental exploration CLI
Environment: the development VM used for this repository; PHP startup alone
measured about 0.12–0.13 s during the runs

## Method

Four small exploration tasks were run against existing PHP repositories:

1. understand the transaction entry points in `lekoala/kaly-db`;
2. understand parameter resolution and invocation in `lekoala/kaly-di`;
3. find how worker commands are constructed in `lekoala/kaly-tests`;
4. understand SMS notification sending in `lekoala/kaly-demo-app`.

Each task was performed once with a plausible `rg`/`sed` workflow and once with
`explore`. Every sequence was warmed once and then measured five times. Bytes
are the sum of stdout and stderr for all commands in the sequence. Wall time is
the sum of the individual command times, so it excludes human reading and agent
planning time.

The ordinary workflows are deliberately optimistic in one respect: their `sed`
ranges already encode knowledge of which files matter. They do not include the
extra iterations an agent often needs to choose those files or repair an
arbitrary truncated range. The comparison therefore primarily measures output
volume and mechanical command time, not the full cost of orientation.

## Workflow measurements

These baseline measurements were recorded before the large-application trial
fixes described below. Output shape and broad-scan cost remain relevant; exact
lookup timing is independently remeasured in that trial below.

| Workflow | Mode | Commands | Output bytes | Median wall time |
|---|---|---:|---:|---:|
| kaly-db transaction | `rg`/`sed` | 3 | 59,505 | 0.010 s |
| kaly-db transaction | `explore` | 3 | 5,457 | 0.518 s |
| kaly-di resolution | `rg`/`sed` | 3 | 27,016 | 0.012 s |
| kaly-di resolution | `explore` | 3 | 6,181 | 0.464 s |
| kaly-tests runtime worker | `rg`/`sed` | 4 | 146,526 | 0.013 s |
| kaly-tests runtime worker | `explore` | 3 | 3,007 | 0.887 s |
| kaly-demo-app notifications send | `rg`/`sed` | 3 | 16,960 | 0.012 s |
| kaly-demo-app notifications send | `explore` | 3 | 4,217 | 0.467 s |

Observed output-volume reductions were approximately:

- kaly-db transaction: 10.9× smaller;
- kaly-di resolution: 4.4× smaller;
- kaly-tests runtime worker: 48.7× smaller;
- kaly-demo-app notifications: 4.0× smaller.

The number of shell commands barely changed in these scripted best cases. The
prototype should not be sold as a universal reduction in command count. Its
stronger measured effect is a smaller, structured result with declaration rows,
source locations, relevant tests/docs and explicit next steps.

The prototype is also much slower in raw wall time than warm `rg`/`sed` because
each invocation starts PHP and scans the project statelessly. On these small
repositories the absolute cost remained sub-second to low single-digit seconds
for a multi-command journey, but this is a clear negative result and an important
adoption constraint.

## Exact method retrieval compared with `rg -A35`

A recurring agent pattern is a search such as `rg -n "function confirm" -A35`.
It chooses an arbitrary number of lines because the agent lacks exact method
navigation. Two direct comparisons were measured:

| Query | Ordinary output | Exploration output | Result |
|---|---:|---:|---|
| `transactional` in kaly-db | 4,714 bytes from `rg -A35` | 1,675 bytes for `Database::transactional` | Exact retrieval was smaller and complete, but targeted only the requested method |
| `resolveParameters` in kaly-di | 2,049 bytes from `rg -A35` | 4,104 bytes for `Parameters::resolveParameters` | Exact retrieval was larger because the method plus its documentation exceeds 35 lines |

The second row is important: exact retrieval does not always reduce bytes. Its
value is that it returns the actual declaration boundary, attributes and PHPDoc
without a second read when the arbitrary window is too small. `rg -A35` can be
smaller precisely because it truncates the implementation.

## Single-command scan cost

Median of five runs after warming:

| Command | Output bytes | Median wall time |
|---|---:|---:|
| `explore --help` | 690 | 0.121 s |
| `explore` in kaly-mago | 760 | 0.264 s |
| `explore` in kaly | 1,623 | 0.334 s |
| `explore transaction` in kaly-db | 1,058 | 0.174 s |
| `explore runtime` in kaly-tests | 1,359 | 0.284 s |

A substantial part of the smallest measurements is PHP process startup on this
VM. There is no persistent cache or index server by design. These numbers are
acceptable for a prototype but not evidence of good large-monorepo performance.

## Independent large-application trial

A separate consumer trial ran commit `44e6f4a` on a private modular PHP
application of about 3,400 source files, 3,425 declarations and 14,009 methods,
using PHP 8.6 on macOS. The trial compared the lexical indexer with
`nikic/php-parser` over the whole source tree:

| Check | Compared | Mismatches |
|---|---:|---:|
| Declarations found | 3,425 | 1 |
| Declaration end lines | 3,424 | 0 |
| Methods found | 14,009 | 0 |
| Method end lines and visibility | 14,009 | 0 |
| Enum cases | 1,990 | 3 enums incomplete |

The single declaration mismatch was a file with several namespace blocks, a
known limitation. The incomplete enums were caused by keyword-named cases such
as `Empty`, `Protected` and `Include`; that parsing bug is fixed in the current
prototype and covered by a fixture.

The trial confirmed the main exact-navigation value: a 62-line method was
returned verbatim with its PHPDoc in 3.7 KB, and a 2,400-line class summary was
reduced to 7.3 KB. It also exposed four large-project problems:

1. rows were sorted alphabetically before truncation, so exact method and direct
   concept matches could be cut after eight rows;
2. keyword-named enum cases were silently omitted;
3. reverse expansion could re-enter through rows already marked `[related]`,
   letting one widely used type pull much of the project into `--all` output;
4. every query cost about 2.1–2.5 s median because even exact lookups scanned
   and tokenized the whole project, with peak memory around 135–160 MB.

The current prototype addresses the first problem by ranking explicit, direct
and exact matches before truncation. It addresses the second by accepting
identifier-like keyword tokens after `case`. It addresses the third by seeding
reverse references only from direct matches, not recursively from related rows.
It also prefilters exact `Class::method` and `file.php:line` scans before
tokenization.

The independent retest at `7db5c18` confirmed the prefilter latency gain on the
same application: median exact `Class::method` time fell from 2.24 s to 0.35 s,
and median exact `file.php:line` time from 2.69 s to 0.15 s. Concept inventory
latency remained broadly unchanged at 2.28 s versus 2.31 s because broad queries
still scan the whole project statelessly. The prefilter did not alter results:
47 exact queries, including missing, ambiguous and differently cased names,
produced identical output and exit codes.

Since that retest, symbol summaries have also been changed to prefilter the
target and direct reference candidates, and related groups are ranked by direct
links and capped at five. These refinements are fixture-covered but have not yet
been independently remeasured on the large application.

## Indexing pass optimization

A synthetic large corpus of 3,171 PHP files (12.9 MB of source, produced by
copying first-party Kaly sources seven times) was used to separate scanning,
tokenization and extraction costs. File reading and native `token_get_all()`
were small compared with declaration extraction. The dominant cost was repeated
token-array traversal: class ranges were matched twice, method bodies were
scanned once for references and again for templates, the whole class was then
scanned again for the same facts, and each method body was traversed again while
collecting class members.

The current prototype removes those repeated traversals and the unused retained
copy of every declaration source. On the synthetic corpus, median broad
inventory time over five warm runs fell from 3.83 s to 2.79 s, while peak RSS
fell from 114,180 KB to about 101,000 KB. Thirteen output comparisons covering
fixtures, first-party repositories and the synthetic corpus were byte-identical,
with identical exit codes. Extraction hashes for `kaly`, `kaly-db`, `kaly-tests`
and the domain fixture were also identical apart from the deliberately removed
unused declaration-source field. Smaller first-party repository inventories
improved, for example `kaly` from about 0.33 s to 0.27 s.

`PhpToken::tokenize()` was measured as faster than the current normalization
step, but normalization is no longer the dominant cost. Migrating the indexer to
object tokens would be a broad representation change and is not justified by
the current measurements. Native extraction, FFI and upstream Mago integration
remain speculative future options rather than demonstrated necessities.

## Selective discovery strategies

The selective-indexing experiment compared three concept-query strategies:

1. `full`: tokenize every eligible source file;
2. `lexical`: tokenize only files whose path or source contains the query words;
3. `convention`: use the same global lexical pass, then expand through a lightweight map of namespaces, class names and simple domain metadata, direct references, reverse references and conservative concept-directory candidate selection.

Only the convention-aware selective behavior is exposed by the public CLI. `full` and `lexical` remain internal `ProjectExplorer` controls used by differential tests and benchmarks; users do not choose an indexing algorithm.

### Independent real-application evidence

An independent evaluation on a modular application with approximately 3,486 eligible PHP files compared exhaustive scanning with the selective implementation. The values below are the reported medians or single measurements from that evaluation; they were not reproduced on the public first-party corpus:

| Query | Full ms | Selective ms | Approximate ratio |
|---|---:|---:|---:|
| `booking:confirm` | 1645 | 338 | 4.9× faster |
| `scheduling:absence` | 1694 | 289 | 5.9× faster |
| `identity:email` | 1721 | 407 | 4.2× faster |
| `email-verification` | 1757 | 533 | 3.3× faster |
| `waiting-list` | 1834 | 969 | 1.9× faster |
| `booking` | 1729 | 1743 | parity |
| `patient` | 1694 | 2012 | 0.8× (slower) |

The same evaluation reported peak-memory reductions of six to eight times on some scoped queries and no declarations missing from selective discovery across 16 tested queries. Broad concepts can still cost as much as exhaustive scanning, and very broad concepts can cost more because selection work is added to nearly complete extraction. Adaptive fallback thresholds were therefore deliberately deferred. These measurements predate the final compound-name and output-relevance corrections, so they are architectural evidence rather than exact current-head benchmarks; the current first-party measurements appear below.

### Corrected locality contract

The real-application trial also exposed a semantic problem in the first locality implementation: physical proximity was being presented as functional relevance. That inference is not justified in mixed-purpose technical directories such as controller, infrastructure or shared surfaces.

The corrected contract separates candidate selection from result relevance:

- a concept directory can cause neighboring files to be inspected;
- physical proximity alone never creates a declaration row;
- proximity cannot turn an unsuccessful query into a successful one;
- proximity does not seed direct or reverse relationship expansion;
- proximity does not introduce template matches or displace stronger evidence;
- a compact `LOCATION` section identifies useful concept directories and their PHP file counts without inventorying every neighboring declaration.

There is no longer a `[nearby]` result reason. `[domain]`, `[match]` and `[explicit]` are direct evidence; `[related]` is structural evidence derived from those stronger rows and is not recursively expanded. Regression fixtures cover a mixed-purpose technical directory and an unsuccessful query with a lexical file candidate.

### Compound concepts

Concept queries normalize separators and camel-case word boundaries for strong names. `emailverification`, `email-verification`, `email verification` and `EmailVerification` can therefore find the same concept. This is normalized exact matching, not fuzzy matching or synonym inference. Exact symbol lookup remains a separate query form.

### First-party and synthetic measurements

The measurements below use the best of three warm runs per case, except the two synthetic-corpus cases which use the best of two. Wall time is measured around `ProjectExplorer::explore()` in one PHP process; peak memory is `memory_get_peak_usage(true)`. Selection and extraction times are internal scan measurements and do not include rendering. The synthetic corpus is the duplicated first-party corpus described above; exact duplicate FQCNs are invalid in a real project, but expansion order was made deterministic before measuring so that the corpus remains a strict output-equivalence control.

| Case | Strategy | Eligible | Candidate/tokenized | Selection ms | Extraction ms | Wall ms | Peak MB | Bytes | Exact full output |
|---|---|---:|---:|---:|---:|---:|---:|---:|---|
| fixture narrow domain | full | 27 | 27/27 | 0.0 | 3.2 | 4.3 | 2 | 973 | yes |
| fixture narrow domain | lexical | 27 | 4/4 | 0.5 | 1.1 | 2.4 | 2 | 698 | no |
| fixture narrow domain | convention | 27 | 10/10 | 0.8 | 1.9 | 3.7 | 2 | 973 | yes |
| fixture cross-domain inventory | full | 27 | 27/27 | 0.0 | 3.3 | 4.5 | 2 | 2689 | yes |
| fixture cross-domain inventory | lexical | 27 | 18/18 | 0.5 | 2.5 | 4.0 | 2 | 2528 | no |
| fixture cross-domain inventory | convention | 27 | 19/19 | 0.8 | 2.5 | 4.4 | 2 | 2689 | yes |
| fixture scoped association | full | 27 | 27/27 | 0.0 | 3.2 | 4.3 | 2 | 1080 | yes |
| fixture scoped association | lexical | 27 | 5/5 | 0.5 | 1.2 | 2.5 | 2 | 677 | no |
| fixture scoped association | convention | 27 | 14/14 | 0.5 | 2.0 | 3.4 | 2 | 1080 | yes |
| fixture technical directory | full | 2 | 2/2 | 0.0 | 0.6 | 1.0 | 2 | 455 | yes |
| fixture technical directory | lexical | 2 | 1/1 | 0.2 | 0.5 | 1.0 | 2 | 304 | no |
| fixture technical directory | convention | 2 | 2/2 | 0.2 | 0.6 | 1.2 | 2 | 455 | yes |
| fixture architectural locality | full | 11 | 11/11 | 0.0 | 1.2 | 1.9 | 2 | 1155 | yes |
| fixture architectural locality | lexical | 11 | 7/7 | 0.3 | 0.9 | 1.9 | 2 | 1105 | no |
| fixture architectural locality | convention | 11 | 8/8 | 0.4 | 1.0 | 2.1 | 2 | 1155 | yes |
| kaly-db narrow concept | full | 39 | 39/39 | 0.0 | 33.8 | 37.4 | 6 | 1293 | yes |
| kaly-db narrow concept | lexical | 39 | 11/11 | 1.0 | 12.5 | 16.3 | 4 | 937 | no |
| kaly-db narrow concept | convention | 39 | 24/24 | 1.3 | 27.1 | 32.0 | 6 | 1293 | yes |
| kaly broad concept | full | 204 | 204/204 | 0.0 | 137.3 | 152.6 | 10 | 3075 | yes |
| kaly broad concept | lexical | 204 | 50/50 | 3.9 | 53.4 | 67.8 | 8 | 2237 | no |
| kaly broad concept | convention | 204 | 135/135 | 6.6 | 105.4 | 126.7 | 8 | 3075 | yes |
| kaly-tests narrow concept | full | 109 | 109/109 | 0.0 | 104.2 | 109.2 | 12 | 1323 | yes |
| kaly-tests narrow concept | lexical | 109 | 35/35 | 2.7 | 54.6 | 60.8 | 10 | 1276 | no |
| kaly-tests narrow concept | convention | 109 | 47/47 | 3.5 | 59.5 | 67.3 | 10 | 1323 | yes |
| synthetic broad concept | full | 3164 | 3164/3164 | 0.0 | 2481.2 | 2620.2 | 70 | 1855 | yes |
| synthetic broad concept | lexical | 3164 | 567/567 | 69.8 | 847.3 | 956.2 | 26 | 1516 | no |
| synthetic broad concept | convention | 3164 | 798/798 | 105.1 | 1096.4 | 1268.4 | 30 | 1855 | yes |
| synthetic unsuccessful | full | 3164 | 3164/3164 | 0.0 | 2470.8 | 2605.5 | 70 | 138 | yes |
| synthetic unsuccessful | lexical | 3164 | 0/0 | 51.5 | 0.0 | 66.3 | 4 | 138 | yes |
| synthetic unsuccessful | convention | 3164 | 0/0 | 54.4 | 0.0 | 69.6 | 4 | 138 | yes |

### Correctness and output volume

In all measured control cases, `convention` produced byte-identical output to `full`: direct matches, explicit associations, ordering before truncation, related rows, related groups, artifact rows, location rows and output volume were preserved. This includes narrow domains, broad concepts, cross-domain associations, architectural locality, explicit domain ownership outside the conventional location and a conventional project organized by technical kind.

`lexical` preserved most direct rows and rankings in these cases, but it is not output-equivalent because structural expansion and location presentation are absent. One scoped fixture also loses direct rows because the exact scoped seed depends on parsed relationships. It remains an internal direct-only baseline, not a user-facing mode. The related-row volume difference remains visible:

| Case | full | lexical | convention |
|---|---:|---:|---:|
| fixture narrow domain | 3 | 1 | 3 |
| fixture cross-domain inventory | 2 | 1 | 2 |
| fixture scoped association | 0 | 0 | 0 |
| fixture technical directory | 1 | 0 | 1 |
| fixture architectural locality | 0 | 0 | 0 |
| kaly-db narrow concept | 4 | 1 | 4 |
| kaly broad concept | 6 | 0 | 6 |
| kaly-tests narrow concept | 5 | 5 | 5 |
| synthetic broad concept | 3 | 0 | 3 |
| synthetic unsuccessful | 0 | 0 | 0 |

### Architectural locality experiment

The locality fixture covers:

- an entity and a persistence interface in the same concept directory;
- the interface using the non-conventional `ReservationStore` name rather than a `Repository` suffix;
- a billing declaration participating in the reservation concept outside its expected module;
- a reserve capability implemented independently in fulfillment and notification;
- a persistence implementation located outside the owning module;
- a nested README explaining the cross-module responsibility;
- a neighbor whose name and contents do not mention the query.

The convention strategy tokenized 8 of 11 files instead of 7 of 11 for the lexical strategy. The additional file is inspected as a small-directory candidate but is not presented merely because of that proximity. Direct out-of-module matches and the multi-module operations remain present, while the compact `LOCATION` row identifies `src/Booking/Operations/` as the useful concept directory. The nested README is found by matching a bounded prefix of its content; ordinary documents under `docs/` remain primarily path evidence, avoiding a broad documentation-content scan becoming noise.

The technical-directory fixture adds two nearby declarations with strong `robots` vocabulary and an unrelated public controller in the same small directory. The unrelated controller is tokenized as a candidate but omitted from output, while the `LOCATION` row preserves the navigation hint. A separate content-only lexical candidate for `crawler` still returns an unsuccessful result, proving that inspection alone does not manufacture relevance.

This experiment supports treating location as progressive discovery evidence, not ownership proof. Repeated strong declaration-name evidence is safer than inferring a concept from one file, and very large directories are poor concept units. The current 24-file candidate-expansion cap is therefore a pragmatic experimental bound, not a universal architectural rule.

### Decision and limits

Selective convention-aware discovery is the public behavior because it preserves the output contract in the measured control cases while avoiding most extraction when the concept is selective. The gains are substantial where selectivity is real: kaly-tests `runtime` fell from 109.2 ms to 67.3 ms, kaly `middleware` from 152.6 ms to 126.7 ms, synthetic `runtime` from 2,620.2 ms to 1,268.4 ms with peak memory from 70 MB to 30 MB, and an unsuccessful synthetic query from 2,605.5 ms to 69.6 ms because no file required extraction.

The strategy is not free. Kaly's broad `middleware` concept still required 135 of 204 files to preserve relationships, so selection reduced extraction by only one third. The independent broad `patient` query was slower than exhaustive scanning. If a concept genuinely requires most of the project, the selection pass becomes overhead. This is the expected boundary of search-first exploration rather than a hidden correctness trade-off; adaptive fallback remains unjustified.

The broader conclusion is that explore benefits from naturally discoverable architecture: predictable source locations, consistent vocabulary and small cohesive concept directories reduce the amount of parsing needed. Architectural conventions accelerate discovery, but proximity does not establish functional relevance. The tool should not require project-wide annotations, a mandatory registry, a synonym engine, adaptive scanning thresholds or a persistent cache.

The lightweight symbol map intentionally recognizes the common PHP project shape: class-like declarations and simple domain metadata in one namespace per file. Multiple-namespace files, declarations generated through unusual syntax and non-conventional file names can still reduce selectivity or require the exhaustive control. This heuristic is discovery evidence, not a second PHP parser; `PhpSourceIndexer` remains the authority for every file actually selected.

## Structured context retrieval follow-up

The structured-context change was compared with tag `0.8.0` on the same VM using the best of three warm `ProjectExplorer::explore()` runs. Wall time excludes PHP process startup; peak memory is `memory_get_peak_usage(true)`. Artifact reads are bounded prefix reads used for lexical test/documentation evidence, not syntax extraction. Displayed test files are tokenized only with `--source`.

| Scoped query | Version / mode | wall ms | peak MB | bytes | tokenized files | artifact reads | artifact read ms |
|---|---|---:|---:|---:|---:|---:|---:|
| kaly-db `database:transaction` | 0.8.0 default | 25.0 | 4 | 1268 | 20 | n/a | n/a |
| kaly-db `database:transaction` | current default | 27.3 | 4 | 1543 | 20 | 49 | 0.6 |
| kaly-db `database:transaction` | current `--source` | 37.8 | 6 | 7443 | 28 | 49 | 0.7 |
| kaly `http:middleware` | 0.8.0 default | 96.1 | 8 | 1667 | 89 | n/a | n/a |
| kaly `http:middleware` | current default | 112.1 | 8 | 1972 | 89 | 343 | 4.3 |
| kaly `http:middleware` | current `--source` | 136.5 | 8 | 7088 | 97 | 343 | 4.3 |
| kaly-tests `runtime:worker` | 0.8.0 default | 52.9 | 10 | 790 | 17 | n/a | n/a |
| kaly-tests `runtime:worker` | current default | 63.3 | 10 | 1223 | 17 | 40 | 0.6 |
| kaly-tests `runtime:worker` | current `--source` | 70.3 | 10 | 2234 | 18 | 40 | 0.6 |

The default remains compact and avoids additional PHP syntax extraction in these cases; its extra cost is primarily artifact evidence scanning. `--source` intentionally increases output volume and pays for selected test tokenization plus source rendering. In exchange, it can replace repeated one-method lookups with one structured response. Artifact read time is small because reads are bounded, but the number of reads remains proportional to discovered test/documentation artifacts; no persistent artifact index was introduced.

Regression fixtures cover accurate operation-derived locations, cross-module tests found through declaration names, generic method-name noise exclusion, PHPUnit `#[Test]` navigation, exact file-line lookup inside tests, shared-budget omission followed by a smaller method, byte-equivalent excerpts, and output equivalence between selective discovery and the internal exhaustive control with and without `--source`.

Remaining limits are deliberate: combined domain/capability documentation evidence can still be broad in repositories where both words are common, source excerpt order inherits operation ranking, test methods are lexical navigation hints rather than verified behavioral coverage, and PHPUnit runner semantics are not reconstructed.

## Historical reference extraction follow-up

Historical reference extraction is inactive unless prefixes are configured or explicitly selected. When inactive, output and extraction behavior are unchanged; the explorer corpus checks that existing concept and scoped output contains no reference rows, and a smoke comparison against the parent revision produced byte-identical output for `booking`, `booking:confirm`, `booking:confirm --source`, `BookingService` and `BookingService::confirm` on the domain fixture.

When enabled, references are collected from comment tokens during the existing declaration/body evidence traversal. The first-party measurement below compares mean internal extraction time across seven interleaved exhaustive project scans on the same VM. These values isolate extraction, not total CLI wall time; small differences remain measurement evidence rather than benchmark guarantees.

| Project | extraction without links ms | extraction with `MY,ADR` ms | measured delta |
|---|---:|---:|---:|
| kaly-db | 34.31 | 35.30 | +0.98 ms (+2.9%) |
| kaly | 146.17 | 147.22 | +1.05 ms (+0.7%) |
| kaly-tests | 110.02 | 110.80 | +0.78 ms (+0.7%) |

A synthetic 500-method fixture with 1,500 reference-bearing comments measured a mean indexing cost of 16.15 ms without prefixes and 17.58 ms with `MY,ADR` across 80 interleaved indexings (+1.43 ms, +8.9%). This is a worst-case orientation measurement. The cost remains proportional to comment tokens in files already selected for tokenization; no additional file traversal, persistent index, tracker access or test tokenization is introduced.

Regression fixtures cover declaration-level and method-level scoping, leading inline method comments, class-body inline comments, PHPDoc, duplicates, unrelated prefixes, string literals, ambiguous `pr`/`pull request` references, sibling-method isolation, trailing-comment exclusion, explicit `--links` selection, output limits and omission counts, selected test references, class inspection and unchanged output without configured prefixes.

References are deliberately not resolved and do not affect ranking. They identify historical context worth retrieving; continued applicability must still be verified against current source and tests.

## Positive findings

### 1. Exact navigation replaces arbitrary windows

`explore Database::transactional` returned the complete documented implementation
with its exact range (`src/Database.php:421–458`). The equivalent text search
returned multiple matches and required the reader to distinguish `Database`
from `TransactionManager` manually.

### 2. Scoped narrowing can be strong when naming is meaningful

`explore runtime:worker` in kaly-tests narrowed the worker implementation to:

- `WorkerPool::run` as the public entry point;
- `WorkerPool::workerCommand` as the private construction helper.

It did not list every private method in `WorkerPool` merely because the class
name contains `worker`. This behavior was added after the first evaluation pass
showed severe scoped noise.

### 3. Bounded reverse references can recover missing participants

`explore resolution` in kaly-di initially found `Parameters` and resolution
tests but missed `Injector`. A one-hop lexical reverse-reference pass now shows
`Container` and `Injector` as `[related]` because their methods directly
reference `Parameters::resolveParameters`. This is useful bounded participation,
not a transitive call graph.

### 4. Enum and vocabulary discovery is compact

`explore notifications` in kaly-demo-app showed `CrmResult` with
`Accepted | Retryable | Rejected`, the sender/notifier interfaces and the
notification test in one small inventory. This matches the intended low-token
vocabulary discovery use case.

### 5. Artifacts help orientation without parsing them semantically

The kaly-db transaction inventory included `docs/transactions.md` and relevant
transactional test paths. The demo-app notification scope included the channel
test. These rows are path/name evidence, but they are useful before opening
implementations.

## Negative results and remaining noise

### 1. Raw speed is worse than ordinary shell tools

`rg` is nearly instantaneous on these repositories. The PHP CLI prototype is
not. This may matter for humans, although agent cost is often dominated by model
context and round trips rather than local milliseconds. A persistent index is a
possible later experiment, not a current feature.

### 2. Scripted command count is not dramatically lower

When the comparison already knows which files and methods matter, both workflows
often need three commands. The advantage appears earlier: `explore` supplies
structured candidates and exact locations before those files are known. This
effect is real but not captured well by the mechanical command-count metric.

### 3. Broad concept inventories still include technical noise

`explore transaction` in kaly-db includes a benchmark `worker` function because
`benchmarks` is a configured Mago source path in that repository and the file
textually matches transaction-related vocabulary. Schema assembly rows are more
arguably relevant, but they can still dilute the core transaction vocabulary.

This is exactly the kind of false positive application consumers should judge.
The prototype marks such rows `[related]` or `[match]`, but it does not yet have
a reliable technical-vs-domain relevance model.

### 4. Lexical matching is not semantic search

Matching is word-oriented with a limited prefix concession for ordinary longer
forms such as `transaction`/`transactional`. It does not know synonyms. A query
for `resolution` can find `resolveParameters` only when documentation or direct
relationships provide evidence. This limitation is intentional but must be made
visible to users.

### 5. Reverse references can include infrastructure participants

In kaly-di, both `Container` and `Injector` appear for `resolution`. Both are
technically true direct participants, but a user asking only about invoke-time
resolution may consider `Container` noise. Reverse expansion no longer recurses
through `[related]` rows, but a directly selected type that is widely used can
still attract many consumers. The current output cannot infer the user's
intended layer.

### 6. Exact retrieval may increase bytes

As the `resolveParameters` comparison shows, complete source can be larger than
a truncated search window. This is a correctness/completeness trade-off, not a
failure, but it means output volume must be evaluated together with whether the
needed information was actually complete.

### 7. Forms and framework-specific vocabularies are not classified

The real-agent example that motivated this evaluation included form types. The
prototype has no framework-specific `FormType` classifier. Adding one would
risk coupling a generic library to a framework vocabulary. Consumers should
first evaluate whether entry points, services, enums and artifacts already
provide enough structure, or whether explicit project-owned metadata is a
better mechanism.

## Callgraph enrichment proof of concept

Date: 2026-12-17
Prototype: `--calls` bridge in the repository working tree, using the native
Callgraph 1.7.0 Linux x86_64 binary. The measured project was the synthetic
`tests/fixtures/explore/domain-app` corpus because it contains the booking
operations used by the integration proposal.

The compared commands were:

```sh
php bin/kaly-mago explore 'Fixture\Booking\BookingService::confirm' --calls --path=tests/fixtures/explore/domain-app
php bin/kaly-mago explore booking:confirm --calls --limit=4 --path=tests/fixtures/explore/domain-app
```

The separate workflow used ordinary Explore output plus `callgraph trace
<file>::<method> --budget`: once for the exact-method comparison, and once for
each of the four displayed scoped operations. The comparison is not perfectly
equivalent because `trace` has its own budgeted answer shape; it is the closest
existing single-callgraph-command workflow that supplies implementation,
callers, callees and tests. `trace` used its normal incremental project cache
because it exposes no `--no-cache` mode, while the unified bridge always scanned
with `--no-cache`; the workflows therefore do not have identical filesystem
behavior. Timings are medians of fifteen warmed runs on this VM and include
roughly 170–200 ms of PHP startup for every Explore invocation, so small
wall-time differences are not meaningful on this fixture.

| Workflow | Output bytes | Median wall time | Callgraph processes |
|---|---:|---:|---:|
| Exact method, unified `--calls` | 867 | 237 ms | 1 |
| Exact method, Explore + one `trace` | 1,655 | 171 ms | 1 |
| Scoped four operations, unified `--calls` | 1,951 | 191 ms | 1 |
| Scoped four operations, Explore + four `trace` calls | 3,903 | 190 ms | 4 |

The unified output was about 48% smaller for the exact-method workflow and 50%
smaller for the scoped four-operation workflow. This is not pure compression:
`trace` intentionally provides richer per-operation reading context, so the
comparison measures orientation context volume rather than identical
information content. Wall time did not improve on this fixture: the unified
exact-method median was higher and the scoped medians were effectively equal,
within the noise described above. The measured batching win is therefore
reduced process count and context volume, not speed on a small warm project.
The unified output preserved the expected relevant structure:
`BookingController::confirm` as the resolved caller and
`AvailabilityService::isAvailable`, `BookingRepository::save` and
`ReminderPlanner::planFor` as resolved callees. The scoped run reused the same
structured graph for all four displayed operations instead of starting one
Callgraph process per method.

The direct raw scan of the 32-file fixture took about 8 ms, while the bridge
reported about 28 ms for its supervised subprocess. PHP startup and Explore's
own indexing dominated total wall time. On the kaly-mago repository itself
(156 analyzed files), the direct raw scan produced about 2.64 MiB of JSONL in
about 63 ms; the supervised bridge reported a 104 ms median across seven runs.
This is acceptable on small and medium repositories, but it also demonstrates
the main scaling constraint: the raw structured graph carries implementation
bodies and unrelated file data, so a fixed output budget is reached long before
a very large monorepo can be scanned safely through this representation.

Positive findings:

1. A façade can enrich several Explore rows with one Callgraph invocation.
2. The resulting context is substantially smaller than independent `trace`
   output because method bodies, callee signatures and repeated test context are
   not duplicated for every operation.
3. Name-only matches can remain explicitly marked with `?`; interpreting
   structured same-class `$this` calls removed a false-positive-looking generic
   fixture match without parsing Callgraph's text output.
4. The `--no-cache` raw scan preserves Explore's read-only project contract by
   not creating `.callgraph/` in the inspected project.

Negative findings:

1. Callgraph 1.7.0 has no structured batch caller operation. `callers` and
   `--grep` expose the higher-level caller search, including interface, parent
   and trait expansion, but as textual per-operation output. Parsing that text
   would violate the proof-of-concept constraint.
2. The raw JSONL graph is structured and batchable, but lower-level: it does
   not reproduce every higher-level resolution performed by `trace`/`callers`.
   The bridge only interprets explicitly declared same-class `$this` calls in
   addition to Callgraph's own `resolved` field; that lexical projection does
   not model inheritance, traits or dynamic dispatch.
3. `--no-cache` avoids project writes but makes every `--calls` query pay a
   full project scan. Using Callgraph's incremental cache would improve repeat
   queries but would change Explore's currently strict read-only filesystem
   contract.
4. The verbose raw graph makes the 8 MiB output budget a real scalability
   boundary rather than a theoretical safeguard.

POC verdict: the façade direction is technically feasible and already useful on
small/medium projects, especially for several operations in one scoped answer.
It should remain opt-in and experimental. Production adoption on large
applications should wait for a compact structured batch callers/callees API in
Callgraph, or an explicit decision to accept either full verbose scans without
cache or cache writes under `.callgraph/`.

## Fixture coverage

The automated fixture corpus covers:

- project overview and conventional non-domain projects;
- domain inventory and scoped narrowing;
- enum cases, including keyword-named cases, and kind filtering;
- scalar and object property vocabulary on value objects;
- explicit cross-domain metadata participation;
- optional configured metadata names, template directories, source roots and excludes;
- templates discovered by path and literal references;
- test and Markdown artifact rows;
- ambiguous short class names and fully qualified names;
- exact multiline method retrieval with attributes and PHPDoc;
- interpolated strings, reference-returning functions, contextual-keyword methods,
  anonymous class boundaries and declarations sharing a line;
- artifact-only concept matches;
- interface methods without bodies;
- top-level named functions without confusing `use function` imports for declarations;
- file-line lookup;
- relevance ranking before deterministic truncation;
- public invokable controllers and message handlers, including class-name ranking;
- automatic selective discovery with internal full/lexical differential controls;
- architectural locality with same-directory entity/persistence vocabulary, an
  unconventional persistence-interface name, out-of-module participation,
  multi-module capabilities, a nested cross-module README and a neighboring declaration
  that remains inspectable without becoming relevance evidence;
- related groups ranked by direct links and explicitly capped;
- reverse references bounded to direct matches without recursive related-row expansion;
- terminal-safe escaping in exact source, paths and diagnostics;
- deterministic deduplicated output and explicit omission counts;
- mixed-purpose technical-directory locality and unsuccessful lexical-candidate queries;
- normalized compound concept names without fuzzy matching;
- documented exit codes for empty, invalid and ambiguous input;
- optional exact and scoped Callgraph enrichment, structured-process reuse across
  displayed operations and graceful fallback when the executable is unavailable;
- a fixture with a top-level side effect proving exploration does not execute source files.

The fixture is intentionally small and synthetic. It validates behavior, not
usefulness in a large application.

## Questions for application consumers

1. Are domain/module inventories useful enough without semantic search?
2. Which `[related]` rows are helpful participation evidence and which are noise?
3. Is scoped narrowing precise enough to choose implementation reads?
4. Are enum cases, constructor dependencies and public operation lists the right
   low-token vocabulary?
5. Is the stateless scan cost acceptable in agent workflows on large applications,
   especially now that selective indexing accelerates most scoped and narrow concept queries?
6. Should templates/docs/tests be ranked differently or only path-matched?
7. Is optional `Domain`/`Discover` metadata worth adopting for genuine gaps?
8. Should reverse references remain enabled by default despite infrastructure noise?
9. Is a small persistent index justified after real usage, or does statelessness
   remain the right experimental constraint?
10. Which framework-neutral form/input classification evidence exists without
    adding framework-specific coupling?

## Verdict

The prototype now demonstrates both parts of the exploration hypothesis: it can
provide the same orientation information in substantially less context, and
selective indexing makes that information substantially cheaper on scoped or
narrow real-application queries. It does not demonstrate universal wall-time
superiority: broad concepts can remain at exhaustive-scan cost or slightly
exceed it. The corrected contract is therefore search-first indexing with
conservative output relevance, not location-based inference.

The feature is ready for experimental release and daily hands-on use by
application developers and coding agents. Future evolution should be motivated
by difficulties observed in real usage—missing participants, noisy rows or
unacceptable broad-query cost—rather than by speculative native components,
persistent caches, adaptive thresholds or synonym systems.
