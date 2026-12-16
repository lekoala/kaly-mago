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
- related groups ranked by direct links and explicitly capped;
- reverse references bounded to direct matches without recursive related-row expansion;
- terminal-safe escaping in exact source, paths and diagnostics;
- deterministic deduplicated output and explicit omission counts;
- documented exit codes for empty, invalid and ambiguous input;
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
   especially now that exact lookups prefilter files but broad inventories do not?
6. Should templates/docs/tests be ranked differently or only path-matched?
7. Is optional `Domain`/`Discover` metadata worth adopting for genuine gaps?
8. Should reverse references remain enabled by default despite infrastructure noise?
9. Is a small persistent index justified after real usage, or does statelessness
   remain the right experimental constraint?
10. Which framework-neutral form/input classification evidence exists without
    adding framework-specific coupling?

## Verdict

The prototype already demonstrates the main efficiency hypothesis: it can often
provide the same orientation information in substantially less context, with
exact source locations and fewer improvised inspection scripts. It does not
demonstrate universal command-count or wall-time superiority. Its current value
is therefore agent-oriented context selection rather than raw local speed.

The next step should be hands-on use by application developers and coding agents
in real tasks. Negative feedback about noisy rows, missing participants and scan
cost should decide whether the experiment is narrowed, redesigned around a
future Mago navigation API, or stabilized incrementally.
