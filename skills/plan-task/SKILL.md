---
name: plan-task
description: Scope a task and settle every open question with the developer before anything is built, ending in a brief that meets the definition of ready. Use at the start of every feature, change or non-trivial fix, and when the developer says "plan this", "scope this", "write the brief".
---

# Plan a task

All questions are asked here, of the developer, before any code is written. A role that builds or reviews
cannot ask, so a question that reaches it is a planning miss. The result is one file: the brief.

## 1. Open the run

Pick a short slug for the task and run `muster run <slug>`. It creates `runs/<date>-<slug>/` with
`brief.md` to fill in. Everything about this task goes in that folder from now on.

Once the scope and the size are known, record them: `muster run <slug> --repo <repo> [--repo <repo>]
--size trivial|small|standard|large`, with `--risky` when the task touches payments, sign-in, licensing,
a migration or a privileged action. The checks and the merge gate read these: a trivial or small task
needs a `fast` pass in each repo, anything else and anything risky needs a `full` one.

## 2. Scope

- If the developer named the scope (repos, folders, files), use it as a hard boundary. Do not read or
  change anything outside it; if the task turns out to need more, stop and say what and why.
- If they did not, route from `project/cards/_project.md` and the repo cards. State the repos and areas
  you think it touches, with the card lines that say so. For a task in three or more repos, wait for the
  developer to confirm the routing before reading code.
- Do not open a repo "to have a look". A question the cards can answer is answered from the cards.

## 3. Find the facts yourself

**First, check that the task is not already done.** An issue can stay open long after its code shipped.
Before any other reading, look for the work itself:

- the issue or task number and its key words in `git log --all --oneline` and in the changelog;
- the thing it asks for in the code at the base branch (the screen, the route, the setting);
- open and merged pull requests that name it.

If it is already there, stop and say so with the commit, the file and line, and the release it shipped in.
Compare what shipped with each acceptance criterion, and list what is still missing, if anything, as its
own possible task. Do not start a build to find this out.

Then, before asking anything, read what can be read: the task or issue text, the cards, the repo's own
instruction files, the code the task touches, an existing contract between the repos. Every fact the plan
rests on goes into the brief with its source: a path and line, a link, a command and its output.

**A fact the brief rests on is tried, not only read.** What a screen shows, what a call answers, what a
setting does: try it on a running site or service (`muster env up <slug>`) before it goes into the brief.
A fact that could not be tried is written "read, not run", with what would try it. A build must not be the
first time anyone finds out that the brief was wrong about the product.

Get facts from the place that decides them: a column's limit from the schema in effect, not from one
migration line; "shows everywhere" by following the code paths that write it. A wrong fact costs a second
round in every repo.

## 4. Size it

Name the type (fix, change, feature, refactor) and the size (trivial, small, standard, large). Size is the
work itself, never the number of repos: how much logic changes, how many open design choices there are,
how risky the area is. A change in a risky area (sign-in, permissions, payments, licensing, data changes,
privileged actions, anything that deletes) is never sized below standard.

Size lowers ceremony. It never removes the checks that follow what a change touches (the `run-task` skill
lists them).

## 5. Settle the decisions

Start from the ledger, `project/decisions.md`. Do not ask what it already rules (locked), and do not build
past a line that is open: say which one blocks the task and ask the developer to rule. Each new ruling
from this session goes into the ledger before the brief is written:

```
muster decision add "<ruling>" --status locked --by <who>
muster decision add "<question>" --status open --blocks "<what it blocks>"
```

A ruling that changes an earlier one names it with `--amends D3`. The old line is never edited.

Ask the developer one question at a time. Each question:

- stands on its own: it names the repo, file or task it is about;
- offers two to four concrete options, the recommended one first, with the evidence for it;
- leaves room for the developer to type their own answer.

Do not ask what can be looked up, and do not ask twice. If the developer says "just do it", take the
recommended defaults, list them under **Assumptions** in the brief, and get one confirmation of the list.

When the product already has a screen, a message or a pattern for the same job, reuse it and say so. Do
not ask what a button should look like when one exists.

## 6. Write the brief

Fill in every section of `brief.md`. "Not applicable" is an answer; a blank is not.

- **Acceptance criteria** are checkable statements. For a fix: the steps to reproduce and the expected
  result.
- **Test cases are written first**: each criterion as a named case (given, when, then) with the repo and
  the kind of test, through the real entry point, with nothing inside the code assumed. For a new or
  changed call that a client uses, add one case against production settings. Expected values come from
  the task or a contract, never from what the code does today. Text, labels and plain settings need no
  test: say "no test" for that criterion.
- **Contract between repos**: for anything that crosses repos, the exact endpoints, fields, types and
  error shapes, so each repo can be built without asking the other.
- **Connected repos**: in a project with more than one repo, a task that names two repos can still break
  a third that uses the same call. List by name everything the change alters that leaves its repo (an
  endpoint or query, a field, a type, an error shape, a hook, an option, a shared setting) and run
  `muster consumers <slug> search "<name>"` for each: it looks in every repo of the project and records
  what it found. For each repo outside the task that uses it, read the lines it printed and rule:
  `muster consumers <slug> verdict <repo> "<name>" not-affected|affected|unknown --evidence "<file and
  line, and why>"`. Affected: add the repo to the task (`muster run <slug> --repo ...`), with its own
  tasks and tests. Unknown: it is an open question for the developer, and the brief is not ready. Prefer
  a change that only adds; for a rename, a removal or a changed type, plan how the old shape keeps
  working until every user has moved. When the change alters nothing another repo can use:
  `muster consumers <slug> none --reason "<why>"`. The search finds direct use by name only, so also read
  the cards' "Works with" sections. The gate stays closed for a task above trivial until this is done.
- **Tasks per repo**: ordered, each small enough for one commit, each leaving the repo working, with the
  base branch and the task branch.
- **Built files**: whether the repo commits built or generated files that this change affects (the card's
  "Build output" section and the scan's `locks` say). If it does, say which files the task commits. If the
  repo ignores its lock files, a build on another machine can pull different library versions into a
  bundle: say whether the pull request carries built files at all, and get the developer's word on it
  before the build, not after.
- **Setup and test environment**: the repo's setup commands (`muster prepare <repo>`), and whether a
  running site is available for a browser check (`muster env up <slug>`). If none is configured, the brief
  says the browser check will be reported as not tested, so nobody is surprised at the end.
- **Roles, models and time**: which role does what, and how long each should take.
- **Open questions**: none. If one remains, the brief is not ready.

Write the part each repo implements in that repo's own planning format too, if the repo has one (its card
says where). A repo must be able to stand alone.

## 7. Confirm

Make the brief a page, `muster page runs/<run>/brief.md`, and give the developer its address with a few
lines in chat (goal, scope, size). The question that asks for approval names the page. Wait for their
word. After that the `run-task` skill takes over.

If a role later reports a gap, fix the brief first, then send the work again, and note the gap in the run
folder so planning gets better.
