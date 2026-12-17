# Experimental code exploration

`kaly-mago explore` is an experimental, read-only source navigation command.
It makes the vocabulary, capabilities and functional structure of a PHP project
cheaply discoverable before reading implementations.

It is deliberately different from adjacent tools:

| Tool | Purpose |
|---|---|
| `rg` | Find textual occurrences of a known concept |
| `kaly-mago explore` | Discover relevant declarations, capabilities and artifacts |
| Source inspection | Understand exact implementations |
| Mago lint/analysis | Verify technical correctness |
| Tests | Verify behavior |

The guiding separation is: explore to reduce uncertainty, verify to establish
guarantees. Exploration output is lexical evidence, not a proof of runtime
behavior.

## Invocation

In a Composer development installation, use the vendor binary:

```sh
vendor/bin/kaly-mago explore
vendor/bin/kaly-mago explore booking
vendor/bin/kaly-mago explore booking:confirm
vendor/bin/kaly-mago explore booking:confirm --source
vendor/bin/kaly-mago explore booking:confirm --links=MY,ADR
vendor/bin/kaly-mago explore BookingService
vendor/bin/kaly-mago explore 'App\Booking\BookingService'
vendor/bin/kaly-mago explore BookingService::confirm
vendor/bin/kaly-mago explore src/Booking/BookingService.php:42
```

In this repository the same entry point is `php bin/kaly-mago`. Use
`--path=PROJECT` to inspect another directory. Output is plain text and never
requires ANSI color.

The query syntax distinguishes:

- no query: compact project overview;
- `booking`: domain, module or concept inventory;
- `booking:confirm`: functional scope plus capability or concept;
- `BookingService`: symbol summary;
- `App\Booking\BookingService`: fully qualified symbol summary;
- `BookingService::confirm`: exact method retrieval;
- `file.php:42`: retrieval of the enclosing meaningful declaration; absolute paths
  within the inspected project are accepted too.

A single colon expresses a functional scope. A double colon expresses a PHP
symbol/member relationship. If a short class name is ambiguous, the command
returns the candidates and exit code `2` instead of choosing one silently.

Useful inventory options are:

```sh
vendor/bin/kaly-mago explore booking --kind=enum
vendor/bin/kaly-mago explore booking --kind=entity
vendor/bin/kaly-mago explore booking --limit=3
vendor/bin/kaly-mago explore booking --all
```

Inventories are deliberately bounded. Omitted rows are reported explicitly, for
example `8 shown / 14 found`; they are never silently discarded. Related groups
are ranked by their number of direct declaration links and capped at five, with
additional groups reported as omitted.

`--source` is meaningful for scoped capability queries. It reuses the same exact
method renderer as `Class::method` and appends complete method source for the
operations displayed in that scoped response. `--limit` therefore chooses how
many operations can contribute source; `--all` expands the operation list but
does not disable the excerpt budget. Excerpts share a fixed 6000-byte budget:
a method is included completely or explicitly named as omitted, and later
smaller methods can still be included. Exact `Class::method` and `file.php:line`
retrieval remain independent of this budget and are never truncated by it.

Scoped `LOCATION` rows are derived from all confirmed matching operations
before display truncation. They count matching operations per declaration
directory, not merely nearby files, and remain bounded with an explicit omission
count for very broad results.

## Optional Callgraph enrichment

`--calls` is an experimental proof of concept for exact method and scoped
capability queries:

```sh
vendor/bin/kaly-mago explore BookingService::confirm --calls
vendor/bin/kaly-mago explore booking:confirm --calls --limit=4
```

When the native `callgraph` executable is available in `PATH`, one subprocess
runs `callgraph --json --lang php --no-cache .` and its structured JSONL rows
enrich displayed operations with compact `CALLERS` and `CALLS` sections.
Set `KALY_MAGO_CALLGRAPH` to an executable path when the binary is installed
outside `PATH`. Callgraph is never installed automatically, its MCP server is
not used, project code is not executed, and update checks plus usage statistics
are disabled in the child process. `--no-cache` preserves Explore's read-only
project contract by preventing `.callgraph/` creation.

Rows without a resolved receiver remain visible but end with `?`; other rows are
statically resolved. At most six callers and six callees are shown per operation,
and at most twelve displayed operations are enriched, with explicit omission
counts. The bridge has a ten-second subprocess budget and an 8 MiB
structured-output budget. If Callgraph is unavailable, exceeds a budget
or returns invalid output, ordinary exploration output is still returned with an
explicit `Unavailable` note.

This is deliberately a façade over Callgraph, not a lint dependency and not a
reimplementation of its graph. The current proof of concept has two important
limits. First, Callgraph 1.7.0 does not expose a structured batch caller query:
`callers` and `--grep` remain textual per-operation queries, so the bridge uses
the documented raw JSONL graph instead. That raw graph does not reproduce every
higher-level caller expansion performed by `callers`/`trace` through interfaces,
parents or traits; the bridge only additionally interprets explicitly declared
same-class `$this` calls from structured fields. That projection is lexical and
does not model inheritance, traits or dynamic dispatch. Second, the raw JSONL
graph is verbose because it contains implementation bodies and unrelated file
data. The fixed output budget makes the current bridge suitable for small and
medium PHP projects, while large monorepos need a compact structured batch API
upstream or a different integration contract. See
[explore-evaluation.md](explore-evaluation.md#callgraph-enrichment-proof-of-concept)
for the measured proof-of-concept results.

## Historical references

Projects may opt into compact display of explicit historical references such as
`MY-922` or `ADR-12`. Configure uppercase alphanumeric prefixes in the existing
`kaly-mago-explore.json` file:

```json
{
  "referencePrefixes": ["MY", "ADR"]
}
```

`--links=MY,ADR` explicitly selects the prefixes for one invocation and
overrides the configured list. Without configured or explicit prefixes, output
is unchanged and no reference extraction is performed.

References are collected only from PHP comments and PHPDoc while the existing
token traversal already inspects a declaration. String literals are ignored.
Declaration-level references are kept separate from method-level references;
comments inside one method are not attributed to a sibling method. A comment
preceding a method is treated as method-level evidence, while a standalone
class-body comment is declaration-level evidence. Trailing comments outside a
declaration body are not attributed. References explicitly written as
`pr PREFIX-123` or `pull request PREFIX-123` are ignored because issue and
pull request numbers can collide.

References are deduplicated in first-seen order, capped at five displayed items
per scope and explicitly report further omissions, for example `(+3 omitted)`.
They appear as compact navigation evidence in concept inventories, scoped
operations and class inspection. Selected test classes and methods can display
references when `--source` already tokenizes those tests; reference extraction
does not expand test tokenization.

Historical references are navigation evidence only. They do not establish that
the referenced decision still applies, do not resolve archives or trackers and
do not affect relevance ranking. When original context is needed, retrieve it
explicitly with the independent offline [`why`](why.md) command, then verify it
against current code and tests.

## Selective discovery

Concept and scoped queries automatically use selective discovery. The public CLI
does not expose an indexing-strategy option: users express what they want to
discover, not which algorithm should be used. The unfiltered project overview
remains exhaustive.

Internally, the exhaustive scan remains available to tests and benchmarks as a
differential reference. A narrower lexical mode also remains internal. They are
implementation controls, not user-facing exploration modes.

Selective discovery starts with one inexpensive path/content scan and records a
lightweight map of namespaces, class names and simple domain metadata without
tokenizing every file. It tokenizes direct candidates, then parses only files
needed for direct structural references or direct reverse references.
Recognizable concept directories may add neighboring files as inspection
candidates. This expansion is intentionally conservative:
repeated strong declaration-name evidence or a matching directory is required,
and directories larger than 24 source files are not expanded merely for locality.

Location is candidate-selection evidence, not relevance evidence. A neighboring
declaration is not shown merely because it is physically close, cannot make an
unsuccessful query successful, and does not seed relationship or template
expansion. Instead, a compact `LOCATION` section can identify a recognizable
concept directory and its PHP file count, so the reader knows where to continue
inspection. File placement is never treated as an absolute guarantee.

The row reasons distinguish evidence strength:

| Reason | Meaning |
|---|---|
| `[domain]` | Declaration belongs to the selected module/domain |
| `[match]` | Direct lexical evidence in the declaration, file or documentation vocabulary |
| `[explicit]` | Project-owned `Domain`/`Discover` metadata explicitly associates the declaration |
| `[related]` | Direct structural relationship to a stronger match; it does not recursively seed further expansion |

Concept queries normalize separators and camel-case word boundaries for strong
concept names. For example, `emailverification`, `email-verification`,
`email verification` and `EmailVerification` can denote the same concept. This
is normalized exact matching only: no fuzzy matching, Levenshtein distance or
synonym engine. Capitalized or fully qualified symbol lookups keep their exact
symbol semantics.

Nested `README.md` files outside `docs/` receive additional visibility. For
those local README files only, the first 16 KiB of content are matched as well
as the path, so a README explaining a cross-module responsibility can appear
even when its filename is generic. Other Markdown documentation remains
primarily path evidence in broad inventories; scoped artifact ranking may
inspect the same bounded prefix for domain-plus-capability evidence, but large
document content is not indexed semantically.

The implementation remains stateless: no persistent cache, mandatory dependency,
native component, synonym engine, domain registry or project-specific adapter.

## What the command discovers

The scanner indexes PHP classes, interfaces, traits, enums and named functions.
Depending on the query, output can include:

- declaration kind and source location;
- enum cases;
- public operation names in broad inventories;
- full normalized signatures and source ranges in symbol summaries;
- constructor/property type dependencies;
- implements/extends relationships;
- direct parameter, return, property, instantiation and class-reference types;
- existing PHPDoc summaries;
- templates, tests and related Markdown documentation;
- compact concept-directory locations when they are useful navigation evidence;
- configured historical references in PHP comments and PHPDoc;
- the reason a row appears: `[domain]`, `[match]`, `[explicit]` or `[related]`.

`Class::method` and `file.php:line` retrieval preserve the original source text
of the declaration, including attributes and PHPDoc. They do not execute the
method, boot the application, instantiate services or use reflection.

This is complete source retrieval, not byte-identical extraction. Output is
terminal-safe everywhere, including source text, paths, metadata and diagnostics:
newline and tab are preserved, while other C0/C1 control characters and DEL are
rendered visibly as `\xHH` or `\u00HH`. Ordinary whitespace, indentation,
documentation, attributes and complete declaration bodies are unchanged. The
behavior is deterministic regardless of whether stdout is a terminal. A byte-exact
`--raw` mode can be considered later if a real consumer needs one; it is
intentionally absent from this experimental command.

Scoped exploration such as `booking:confirm` combines lexical evidence. Method
names and documentation are primary evidence. A class name can make its public
methods candidate entry points, but does not make every private implementation
helper relevant; private operations need stronger name or documentation evidence.
Public `__invoke` is treated as an operation because it is often the business
entry point of an invokable controller, message handler or single-action class;
other magic methods remain hidden from inventories and are hidden from scoped
queries unless explicitly associated with the capability. It is not an execution
trace and does not imply that every displayed operation is part of the actual
runtime path.

Scoped tests and documentation are ranked before truncation. Exact mentions of
operation-owning class names are the strongest artifact evidence and can
surface a relevant test outside the expected module. Domain-plus-capability
path or text evidence is weaker, and domain-plus-capability path evidence ranks
before capability-only path evidence. Domain-only matches are not enough for
scoped artifacts, generic method-name occurrences are not treated as strong
evidence, and isolated documentation keywords are reserved for `--all`. Artifact rows
display the reason in brackets. These are lexical associations, not verified
behavioral coverage.

With `--source`, Explore tokenizes only the displayed test candidates and
lists up to three recognized test methods with line numbers. Conventional
`test*` methods and PHPUnit `#[Test]` attributes are recognized; the command
does not execute a test runner or reconstruct its semantics. Exact
`file.php:line` retrieval also works inside discovered PHP test files.

## Domain inference and ownership

The implementation combines three distinct signals:

1. physical organization such as `src/Booking/` and `templates/booking/`;
2. PHP namespace/module organization, using Composer PSR-4 prefixes when available;
3. optional project-owned metadata attributes.

A namespace or directory is presented as a neutral group, not as proof of a
business domain. Technical libraries therefore remain explorable even when they
have no domain-oriented architecture. Declarations without reliable ownership
stay unassigned or in their neutral module group.

Domain ownership and functional participation are different concepts. A
notification service may participate in booking confirmation without belonging
to the booking group.

## Optional metadata

Metadata is entirely optional and has no runtime effect. Applications can use
their own attributes; no production dependency on kaly-mago is required and the
tool never instantiates them:

```php
#[Domain('booking')]
final class Appointment
{
}
```

```php
#[Domain('notification')]
final class ReminderPlanner
{
    #[Discover('booking:confirm')]
    public function planFor(Appointment $appointment): void
    {
    }
}
```

`Domain`-style metadata means ownership. `Discover`-style metadata means an
additional functional association. Do not duplicate information already obvious
from names, namespaces or paths; metadata is for genuine discoverability gaps,
shared concepts and cross-domain participation.

The default recognized short attribute names are `Domain` and `Discover`. A
small experimental JSON file named `kaly-mago-explore.json` may configure them,
plus artifact directories:

```json
{
  "templateDirectories": ["templates"],
  "testDirectories": ["tests"],
  "domainAttributes": ["App\\Metadata\\Domain"],
  "discoverAttributes": ["App\\Metadata\\Discover"],
  "referencePrefixes": ["MY", "ADR"]
}
```

This is intentionally not an extensive configuration DSL. Useful results must
be possible without it. The command also reads the simple `[source] paths` and
`excludes` string arrays in `mago.toml` when present.

## Declaration classification

Objective PHP kinds (`class`, `interface`, `trait`, `enum`, `function`) are
kept distinct from architectural interpretations. `entity` and `value-object`
require explicit attribute evidence in the current implementation. `service` and
`entry-point` are conservative naming conventions, not verified architectural
facts. `readonly` alone is not evidence of a value object. When evidence is
insufficient, the generic declaration kind is used.

No base class, framework interface, ORM package or mandatory annotation is
required.

## Related artifacts

Templates are first-class exploration artifacts. PHP, `.phtml` and Twig files
under template directories are discovered by path. Literal template references
in PHP source, such as `render('booking/confirmation.html.twig')`, are marked
as stronger evidence than simple path matches. Dynamic template names are not
resolved.

Tests and Markdown documentation use bounded lexical candidate selection before
any syntax extraction. With `--source`, only selected test files are tokenized.
Frontend parsing, framework-specific test execution and a generalized artifact
plugin system are deliberately out of scope for this experimental command.

## Exit codes

| Code | Meaning |
|---|---|
| `0` | Results were found |
| `1` | No matching result was found |
| `2` | Invalid, ambiguous or unusable input |

## Agent-oriented workflow

```text
1. Explore the domain.
2. Narrow to the relevant capability.
3. Identify existing declarations and public operations.
4. Inspect the necessary implementation.
5. Use ordinary source searches whenever appropriate.
6. Verify changes with existing checks and tests.
```

The command is an available exploration capability, not a mandatory step for
every task. A typical replacement for an imprecise `rg -A35` search is exact
method retrieval with `explore Class::method`; a broad concept query then helps
decide which implementations are worth reading.

## Technical approach and current limitations

Mago 1.66.3 exposes syntax snapshots to analyzer/linter extensions and a
single-file `mago cst --json` debugging command, but no stable batch declaration
navigation API. In a local probe, one 3.3 KB file produced about 616 KB of CST
JSON and took about 0.22 s, making one process per source file unsuitable for
interactive project-wide scanning. The command therefore uses PHP's native
token stream for a narrow lexical index. It does not type-check, infer runtime
semantics or build a parallel Mago analyzer.

Current limitations to evaluate before stabilization:

- name resolution is lexical and covers ordinary imports, not every PHP edge case;
- attribute matching currently uses short names, so same-named attribute classes can collide;
- grouped use imports and multiple namespace blocks are only partially supported;
- relationships are direct and bounded, never a transitive dependency or call graph;
  one-hop reverse references are included when a method signature or body references a directly selected declaration, and outbound related rows do not reseed that reverse expansion;
- matching is lexical word matching with a limited prefix concession, not synonym-aware semantic search;
- dynamic template names, dynamic class names and string-only references are not resolved;
- architectural classifications based on names are hints rather than verified facts;
- tests are artifact rows, not indexed symbols, to keep production inventories focused;
- lowercase functions may need their fully qualified name to distinguish them from concepts;
- documentation links are path/name evidence, not semantic use-case associations;
- historical references are lexical comment evidence, not resolved tracker or archive facts;
- trailing class-body comments and ambiguous comment ownership are treated conservatively;
- no persistent index or cache exists yet.

## Performance and evaluation

The command is stateless and performs discovery on each invocation. Exact
`Class::method` and `file.php:line` lookups prefilter candidate source files
before tokenization. Symbol summaries first try a conventional filename match,
then tokenize only files whose text mentions the target or its direct reference
names so dependency and relationship rows remain available. Concept and scoped
queries use selective discovery automatically; the unfiltered project overview
remains exhaustive.

Measured results and real-repository comparisons are recorded in
[explore-evaluation.md](explore-evaluation.md). Those measurements are evidence
for the experiment, not performance guarantees.

The API, attribute names, grouping rules, output shape and configuration file
are experimental. Feedback from real application consumers is needed before
stabilizing them.
