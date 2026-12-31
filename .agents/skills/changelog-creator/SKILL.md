---
name: changelog-creator
description: Generate a new version entry for CHANGELOG.md based on the diff between the latest git tag and main in the M2EnergeticCollector repository. Use this skill when the user asks to prepare, draft, or generate a new changelog entry for an upcoming release.
---
# changelog-creator

## Description

Generate a new version entry for `CHANGELOG.md` based on the diff between the
latest git tag and `main` in the M2EnergeticCollector repository, in english.

## When to use

Use this skill when the user asks to prepare, draft, or generate a new
changelog entry for an upcoming release. The changelog task may update only
`CHANGELOG.md`; never modify the skill library as part of preparing a release
entry. Follow the repository delivery workflow: validate, commit, and push the
changelog unless the user explicitly asks for a draft only.

## Prompt template

When the user invokes this skill (e.g. "prepare changelog", "generate
changelog", "new CHANGELOG entry"), use the following workflow:

### Step 1 — Determine the latest tag

```shell
cd /home/[path to project repo]/M2EnergeticCollector
git tag -l --sort=-v:refname | head -1
```

This yields the latest released tag (e.g. `1.0.0`). Tags in this repository use
plain numeric versions without a `v` prefix. The existing `CHANGELOG.md` may
already contain a newer heading than the latest tag (e.g. `1.0.1` before its tag
is created) — use the newest version heading present in `CHANGELOG.md` as the
previous release when it is ahead of the latest tag.

### Step 2 — Resolve the release version and source baseline

Use the version explicitly requested by the user. Strip a leading `v` for the
heading, for example `1.1.0` becomes `## [1.1.0]`. Do not silently assign a
feature to the next version inferred from the latest tag: a patch release may
contain source commits that landed after an earlier changelog-only release
commit.

Identify both the previous release heading and the source baseline. Inspect
release/changelog commits and the actual source commits, then use the range
that contains the changes intended for the requested version. Exclude prior
changelog-only commits from the feature summary, but do not exclude a source
feature merely because it was committed before the previous changelog entry.

### Step 3 — Gather commit information

```shell
git log <latest_tag>..main --no-merges --format='%H%n%s%n%b%n---COMMIT_SEP---'
git diff <latest_tag>..main --stat
```

For each non-merge commit, read the subject and body to understand what
changed. Use `git diff <source_baseline>..main -- <file>` for detailed diffs
of specific files when needed. Reconcile the commit range with the requested
release: inspect the actual diff for user-mentioned features and place them in
the requested version rather than trusting an earlier release-note summary.

Include uncommitted changes from the working tree only when the user asks for
them; otherwise document the committed range.

### Step 4 — Classify changes

Categorize changes into Keep a Changelog sections:

- **Added** — new features, new files, new tests, new configuration options
- **Changed** — modifications to existing functionality, refactors
- **Deprecated** — features slated for removal
- **Removed** — features or files that were deleted
- **Fixed** — bug fixes
- **Security** — security-relevant changes

Only include sections that have at least one entry. Omit empty sections.

### Step 5 — Write the changelog entry

Format the entry following the existing `CHANGELOG.md` style:

```markdown
## [<new_version>]

### Added

- <bold lead> — <description>

### Changed

- <bold lead> — <description>

### Fixed

- <bold lead> — <description>

### Full Changelog

<https://github.com/EnergeticSQL/m2-energetic-collector/compare/<latest_tag>...<new_version>>
```

The existing `CHANGELOG.md` starts with `<!-- markdownlint-disable MD024 -->`
(duplicate headings across releases) followed by `# Changelog`, and uses a
`### Full Changelog` heading with a bare autolink `<https://...>` — keep that
style. Create the file with those two header lines when it does not exist yet.

### Formatting rules

1. Each bullet starts with a concise **bold lead** (the feature/fix name)
   followed by an em-dash `—` and a description.
2. Use backticks for code identifiers: function names, env vars, file paths,
   command names.
3. Mention the number of new tests and their class names when test files
   were added/modified.
4. Skip pure test/CI commits that add and then immediately remove temporary
   files (e.g. push verification markers).
5. Include the `### Full Changelog` autolink at the end comparing the previous
   tag to the new version.
6. Insert the entry at the top of `CHANGELOG.md` while preserving existing
   historical entries.
7. Do not modify `.agents/skills/` or any other skill-library file while doing
   changelog work.
8. Unless the user explicitly requests draft-only output, commit and push only
   `CHANGELOG.md` after validation.

### Step 6 — Output

Print the complete changelog entry as a Markdown block in the chat response.
After writing, validating, committing, and pushing `CHANGELOG.md`, report the
commit, remote synchronization, and clean working tree.

## Example invocation

User says:

<!-- markdownlint-disable-next-line MD034 -->
> based on https://github.com/EnergeticSQL/m2-energetic-collector/compare/1.0.0...main
> prepare a new entry for M2EnergeticCollector CHANGELOG.md
> version 1.1.0
> print it here only, do not modify any files, do not push

Agent:

1. Confirms `1.0.0` is the latest tag via `git tag`.
2. Computes next minor: `1.1.0`.
3. Runs `git log 1.0.0..main` and `git diff 1.0.0..main --stat`.
4. Reads commit subjects/bodies and detailed diffs as needed.
5. Classifies changes into Added/Changed/Fixed/etc.
6. Outputs the formatted entry as text and writes it to CHANGELOG.md file — no commits.
