---
name: side-effects
description: Find what a change in one repo breaks in the project's other repos. Use before a build that changes something another repo can use, on a finished diff, on a pull request or a range of commits someone else merged, before and after a release, and when the developer says "check side effects", "what does this break", "check today's pull requests", "hunt". Never fixes what it finds; a breakage in merged code is a report for the developer.
---

# Side effects across repos

In a project whose repos ship separately, no single repo's checks see a change in one repo breaking a
feature in another. This skill looks for exactly that. It reads and runs; it changes no product code.

## Whose rule wins

This skill is the procedure. What crosses between this project's repos is the project's: the table in
`project/seams.md`, each card's "Works with" section, and the project's own rules. Where one of those and
a default written here differ, the project wins.

## What you work from

- `project/seams.md`: one row per kind of thing that crosses between the repos, with where it changes, who
  depends on it, and the exact search that finds its users. `muster seams` says whether it is filled in and
  whether the paths it names still exist. If it is empty, fill it first (below); do not hunt without it.
- `"depends_on"` in `project/muster.json`: which repo's full check set also runs when another repo
  changes. `muster check --task` and the gate already ask for it.

## On a task, a diff, a pull request or a range

1. **First cuts.** `muster consumers <slug> propose` reads the diff of each repo of the task (or
   `--range <a>..<b>` for commits that are already merged) and lists what may cross: changed hooks, changed
   public signatures, changed storage calls, changed routes. Add what no pattern finds, from the seams
   table. A name the diff changes and nobody searched is a gap.
2. **Search every other repo** for each name: `muster consumers <slug> search "<name>"`. A search finds
   direct use only: read the rows of the table for what reaches the thing through a helper.
3. **Read every reader, not the first.** One changed value is often handled in two places of the
   receiving repo. List them all before judging any.
4. **Look for a changed meaning with an unchanged shape.** No search finds this. For every value the
   change can now send that it could not before (a lower or higher grade, a new kind of event, a new enum
   value, a field that is now sometimes empty, a moved default), read what each reader on the other side
   does with it. The same for how a value is stored, not only its name: a reader can still find the name
   and read it the old way. And for a fixed list one repo keeps of another's things (fields to hide, codes
   it knows): it goes stale when the owner of those things adds one.
   **How a callback is hooked crosses too**: its accepted arguments, its priority, the name it is
   registered under. Another repo may run that hook's callbacks by hand and choose them by one of those,
   so a change that only alters the registration can switch a callback off somewhere else while every
   test that calls the callback directly stays green.
5. **Run the other side, do not only read.** Run the dependent repo's full check set against the changed
   commit (`muster check --task <slug>` does it for every repo named under `"depends_on"`), whether or
   not a user was found. Then remember what that proves: **the other repo's tests are not a detector
   where they use a stand-in** for the changed part. Say which tests ran against the real other side.
6. **A verdict per other repo**: `muster consumers <slug> verdict <repo> "<name>" not-affected|affected|
   unknown --evidence "<file and line, and why>"`. Unknown is never rounded to not affected.
7. **A cross-repo finding is confirmed only with the real other side loaded.** A test that fakes the other
   repo's answer through a filter or a mock proves what the fake does. Without the real other side the
   finding is written as "read on both sides, not run end to end", and its status stays open for a
   verifier.

## Known before "bug"

Before a candidate becomes a finding, check that it is not already known: `muster known check "<the candidate,
one line>"` reads what the project recorded as decided, settled in an issue or not a bug, and the decision
ledger; then search the tracker. A candidate that an entry covers is reported as known, with the entry, never
as a new bug.

## A class of bug is run over every repo

A fix for one repo names a class: "a listener of this lifecycle hook that assumes X". "Does this change
break repo B" and "does repo B have the same bug" are two questions, and a review that answers the first
has not answered the second.

1. Name the class in one sentence, by what the code assumes, not by where it was found.
2. One search for its members, run over every repo of the project, not only the one that was fixed.
3. One table across the repos: each member (file and line), what it does in the case that was fixed, and
   what it does in the opposite case (the event not fired, the value empty, the order reversed).
4. A member that fails either case is a finding in its own repo, with its own verdict. "Not affected" is
   written per member, with the line that shows it.

## A hunt: several merged changes, or a release

`muster hunt <slug> --since <date or ref>` makes the run folder, lists the merges of each repo in the
range for triage (`hunt.md`), and saves each repo's open issues to files when the tracker can be read.
Four passes, all needed; each found bugs the others missed:

1. **The seams as they stand**: one reviewer per row group of the table, both sides read at the head of
   the shared branches.
2. **A history walk**: every merge of the range triaged in one written line in `hunt.md`, then for each
   that crosses something: what did the other repos need because of this, and did they get it?
3. **Reported symptoms as leads**: read the open bug reports of every repo first (from the saved files:
   three reviewers searching a hosted tracker use up its search limit). For each symptom that touches a
   seam, trace it into the other repo before calling it already reported.
4. **Each repo on its own**: sibling tables. The same condition down the side, each sibling route or path
   across the top, the answer in each cell. A cell that differs from its row is a lead.

Rules for a hunt:

- One reviewer per seam plus one for the merged diffs; split the largest repo between two. At most three
  at a time. Reviewers whose areas overlap catch each other: when two reports describe the same file and
  line differently, `muster report` marks it, and a verifier rules before anything is called confirmed.
- A mechanical inventory first: every symbol, guard and hook one repo uses of another, checked on a site
  with both loaded where that can be done.
- Zero findings is an acceptable result. Say so plainly, with what was read and run.
- Before a release: the range from the last tag to the head that ships, the other repos read at what is
  live (older clients against the new service, and the reverse), the full check sets, the four passes, and
  one page with a verdict that names the head commit. After it: every commit between the hunted head and
  the tag gets the history walk, and the issues of the next two days are read as leads.
- **Test the hunt.** When someone reports a bug the hunt should have found, rerun that pass with a reviewer
  who cannot see the report, change the method until it finds it, and add a line to `project/seams.md`
  under "Misses" with why it was missed.

## Filling the table

For each pair of repos, from the cards' "Works with" sections and a reading of the code, one row per kind
of seam: classes or functions one repo calls in another directly; hooks one fires and another listens to;
tables, options and other stored values read across repos; source files one bundle imports from another;
routes and the clients that call them; payloads sent to a service and what reads them; shared names and
fixed lists. Every row has the search that finds its users, and that search is run once before the row is
kept: a row whose search finds nothing is wrong or dead. Every row carries its source as a file and line.

## Your report

- A finding needs: the change (repo, commit, file and line), the reader (repo, file and line), what the
  reader does with the new value, and how it was observed (the real other side, or read only).
- Write `runs/<run>/reports/<your role name>.json` in the format the review role uses, then
  `muster report <run> --plain "<what was found, in two or three sentences>"`.
- A breakage in code that is already merged is a bug report for the developer, with file and line. It is
  not fixed as part of this, and nothing is posted to a tracker unless they say so.
