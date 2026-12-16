# Offline historical context lookup

`kaly-mago why` is a small experimental companion to Explore. It retrieves one
explicitly identified Markdown record from a project-owned local archive. It is
intended for historical context that source comments can reference, such as an
exported issue, decision record or phase note.

The command does not contact a tracker, synchronize an archive, search
semantically or reconstruct history. It resolves one identifier to one local
Markdown document and returns that original document without a generated
summary.

## Invocation

```sh
vendor/bin/kaly-mago why GH-127 --archive=archive/issues
vendor/bin/kaly-mago why GH-127 --archive=archive/tracker:issues
vendor/bin/kaly-mago why GH-127 --archive=origin/archive/tracker:issues
```

Identifiers use the same explicit shape as historical references in source
comments: uppercase alphanumeric prefix, hyphen and number, for example
`GH-127`, `MY-922`, `ADR-12` or `PHASE-3`.

An archive can be:

- a local directory, relative to `--path` unless absolute, containing files such
  as `GH-127.md`;
- a Git archive ref and directory written as `REF:DIRECTORY`, containing
  `DIRECTORY/GH-127.md` at that ref. Absolute Windows directory paths such as
  `C:\archives\issues` or `C:/archives/issues` are recognized as local paths
  before this syntax; other local directories containing a colon are not
  supported. Git refs and archive directories are limited to portable ASCII
  letters, digits, dots, underscores, slashes and hyphens. Git archive
  directories are repository-root-relative, even when `--path` selects a project
  subdirectory inside the repository.

A project can configure its usual archive in the existing
`kaly-mago-explore.json` file:

```json
{
  "referencePrefixes": ["GH", "ADR"],
  "historicalArchive": "origin/archive/tracker:issues"
}
```

`historicalArchive` is only a default location for `why`; `--archive` overrides
it for one invocation. `referencePrefixes` remains optional and belongs to
Explore. No separate configuration file is introduced.

## Failure behavior

| Exit code | Meaning |
|---|---|
| `0` | The record was found and written to stdout |
| `1` | The archive was readable, but the exact `ID.md` record is absent |
| `2` | The identifier or archive reference is invalid, the archive is unavailable, or Git/file access failed |

Missing records are therefore distinct from archive failures. An unknown Git
ref, a directory that does not exist locally, a malformed archived object or a
Git object missing from the local object database is an archive failure, not a
missing record.

Git lookup is strictly local. The command passes `--no-lazy-fetch` to Git and
never runs `git fetch`, so partial-clone lazy retrieval and network access are
disabled. If the object is not already local, lookup fails explicitly. Only Git
archive lookup requires a Git version supporting `--no-lazy-fetch` (Git 2.45 or
newer); older versions fail explicitly rather than risking network access.
Explore and local directory archives do not require that Git version. Archive
creation, synchronization and retention remain entirely project-owned.

Output is the archived Markdown document, not a rewrite or summary. As with
Explore, control characters are rendered visibly for terminal safety; ordinary
Markdown text, whitespace and ordering are otherwise unchanged.

## GitHub export recipe

A practical project-owned archive can be created with the GitHub CLI, `jq` and
a dedicated Git branch. The export step naturally uses the GitHub API; `why`
itself never does. Adjust the repository name, prefixes and retention policy to
the project.

```sh
repository=OWNER/REPO
export_root=$(mktemp -d)
mkdir -p "$export_root/issues"

for number in $(gh issue list --repo "$repository" --state all --limit 1000 --json number --jq '.[].number'); do
  gh issue view "$number" --repo "$repository" \
    --json number,title,state,author,createdAt,closedAt,labels,body,comments \
    --jq '
      "# GH-\(.number): \(.title)\n\n" +
      "- State: \(.state)\n" +
      "- Author: \(.author.login // "unknown")\n" +
      "- Created: \(.createdAt)\n" +
      (if .closedAt then "- Closed: \(.closedAt)\n" else "" end) +
      (if (.labels | length) > 0 then "- Labels: \(.labels | map(.name) | join(", "))\n" else "" end) +
      "\n## Original issue\n\n\(.body // "")\n" +
      (.comments | map("\n## Comment by \(.author.login // "unknown") at \(.createdAt)\n\n\(.body // "")\n") | join(""))
    ' > "$export_root/issues/GH-$number.md"
done

project_root=$(git rev-parse --show-toplevel)
git -C "$project_root" worktree add --detach "$export_root/worktree" HEAD
cd "$export_root/worktree"
git switch --orphan archive/tracker
mkdir issues
cp "$export_root"/issues/*.md issues/
git add issues
git commit -m "Archive GitHub issues"
git push origin archive/tracker
cd "$project_root"
git worktree remove "$export_root/worktree"
```

After the branch is pushed and fetched by the project, a consumer can use:

```sh
vendor/bin/kaly-mago why GH-127 --archive=origin/archive/tracker:issues
```

A purely local clone can use the branch ref directly instead:

```sh
vendor/bin/kaly-mago why GH-127 --archive=archive/tracker:issues
```

The recipe above is intentionally an export script run by the project, not a
service inside kaly-mago. Its orphan-branch form bootstraps the archive. For
subsequent updates, check out the existing archive branch in a worktree, replace
the exported files, commit and push normally rather than creating another
orphan. For very long GitHub threads, extend the export to paginate all comments
before writing the record; the archived Markdown convention stays the same.
Updates can be committed at whatever cadence the project chooses. Keeping the
archive on a branch separate from the product history makes its synchronization
and retention policy explicit.

## Other trackers and manual records

Any tracker or manually maintained knowledge base can follow the same local
convention: choose an uppercase prefix, export or write one Markdown file per
record and name it exactly `PREFIX-NUMBER.md`. Examples:

```text
issues/GH-127.md
decisions/ADR-12.md
phases/PHASE-3.md
```

The directory and ref are selected by `--archive` or `historicalArchive`. The
file content remains project-owned; kaly-mago does not prescribe a front-matter
format, template or schema.

## Progressive historical discovery

The intended workflow is deliberately progressive:

1. Explore identifies configured references in comments or PHPDoc.
2. Why retrieves the original archived record by explicit identifier.
3. The reader verifies whether the historical decision still applies against
   current code, tests and operational constraints.

A reference is therefore a navigation clue, not continuing authority. Explore
must not automatically retrieve records, and Why must not rank, interpret or
summarize them.

## Non-goals

- tracker integration or authentication;
- archive synchronization services or automatic fetching;
- semantic search, embeddings or history reconstruction;
- generated summaries, classification or relevance scoring;
- automatic issue retrieval during Explore;
- a mandated archive layout beyond the `ID.md` filename convention.
