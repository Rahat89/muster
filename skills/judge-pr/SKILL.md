---
name: judge-pr
description: Judge a pull request someone else opened, in any of the project's repos, and give the developer a verdict with evidence. Use when the developer gives a pull request link or number and asks "judge this PR", "is this valid", "can this work for us", "should we merge this". The verdict goes to the developer only; nothing is posted and nothing is merged.
---

# Judge a pull request

This is not the review step of your own task (`review-task`, against a brief). Here the change comes from
outside the loop, usually a teammate's, and there is no brief. The question is: is the problem real, does
the change do what it says, what can go wrong for us, should it merge.

## Rules

- **To the developer only.** The verdict is a file in the workspace and a short summary in chat. Nothing
  is posted on the pull request: no comment, review, approval or label, and never a merge. The developer
  forwards what they agree with.
- **Read only.** Never switch, edit or commit in a repo's main checkout. Read the change with
  `gh pr view`, `gh pr diff`, and `git fetch origin pull/<n>/head` then `git show FETCH_HEAD:<path>`.
- **Reading code is not proof of behaviour.** A claim that needs a run is marked "needs a run", with the
  run named.
- **Proof, not guesses.** Every finding has a file and line at the head commit, a command and its output,
  or a quote from the pull request.
- **The one who judges is not a collector.** A verdict needs a model fit to judge: the `review` role, or
  the session the developer talks to.

## The run and its test plan

A judged pull request is a run of its own, with no brief: nothing is built.

- `muster run judge-<n> --type judge --pr <repo>#<n>` makes it, with `runs/<run>/test-plan.md`.
- **Fill the test plan before anything is run.** Say what kind of change it is (a fix, a new behaviour, a
  refactor, docs only) and which parts it touches; that decides the rows. Each row is a `must`, a `should`
  or `not needed` with its reason. The rows the project always asks about are already there, to be decided
  for this change. A docs-only change needs the tests that read the changed file, not the whole suite; a
  change to a screen needs a browser check; a change to something another repo uses needs that repo run.
- Start the long checks as soon as the plan says they are a must, at the same time as the reading, not
  after it.
- **No verdict while a must is open.** `muster judge ready judge-<n>` names every must with no result or
  no evidence file, every row not decided, and every reader the project always sends that has filed
  nothing. A must that could not be run is written `not run: <what stopped it>` and stays open: it is
  never reported as passing.
- The verdict is recorded with `muster judge verdict judge-<n> <merge-as-is|merge-after-fixes|not-yet|
  not-for-us> --head <the commit judged>`, which is refused while the run is not ready.

**Several pull requests in one sitting** share a group: `muster run <group> --type judge-group`, then each
with `--group <group>`. Read them all first and write every test plan before the first suite starts, so
the suites can be ordered once. Give each verdict as soon as its own must-checks are in; do not hold it for
another pull request's suite. `muster judge group <group>` writes one overview page with a line per pull
request, and that page's address goes to the developer with the verdicts.

## Steps

1. **Look first**, with a few commands: title, base, head commit, size, files, the description, the state
   of the hosted checks. Say in one line what the pull request claims and which repo card applies. If its
   base is not the repo's working branch (`project/muster.json`, `"base"`), say that before anything else.
   Then read what others already did on it: every review and comment (`gh pr view <n> --comments`, and
   the reviews), and the author of each commit (`gh pr view <n> --json commits`). A teammate may have
   tested it, pushed a commit to the branch or asked a question. Use their results with the source named,
   credit each commit to the person who made it, and answer what was asked of the reviewer.
2. **Size it** like any task. A change in a risky area (sign-in, permissions, payments, licensing, data
   changes, privileged actions), or one that changes what a user is charged, is judged with full care.
3. **Judge**, by the `review` role when the project has one, with the link, the head commit, the file
   list, the card path and these questions:
   1. Is the problem real? Show where the working branch has it today.
   2. Does the change do what it says? Walk the new path, and the old one when it sits behind a flag.
   3. What can go wrong for us: money, time and queues, failure paths, data and logs, and the other repos
      that use this code (`muster consumers`).
   4. Does it meet the repo's own rules and the project's definition of done? Which tests exist, and
      where do their expected results come from?
   5. Does it keep what its clients rely on?
   6. Is it the right size and shape to merge alone?
4. **Run something only when the verdict depends on it** and the developer agrees. Build the checkout
   from the head commit itself, never by branch name (a fork's branch is not on `origin`, and you would
   quietly test the working branch): `git fetch origin pull/<n>/head:judge-pr-<n>`,
   `muster run judge-pr-<n> --repo <repo>`, `muster work judge-pr-<n> <repo> --branch judge-pr-<n>`, check
   that its `HEAD` equals the head commit, then `muster check --task judge-pr-<n>`. Read the `RESULT`
   line: it names the commit and the checkout that were checked, and both must be the pull request's.
   A new checkout has no test environment of its own. Packages the lock file does not let Muster clone
   are installed with `muster prepare <repo> --dir-repo <the checkout>`; a gate that needs a running site
   or database gets one with `muster env up judge-pr-<n>`. A gate that says `SETUP`, or fails in a second
   or two, did not test the change: start what it needs and run it again before using its result.
   Remove the checkout and the local branch afterwards.
5. **Prove what the verdict rests on.**
   - **A blocker read from code is reproduced before it is called a blocker**, at the head and on the base.
     Failing at the head and passing on the base is the change's fault; failing on both is an older
     fault and goes under its own heading. One that could not be run is written "read, not run", with the
     run that would settle it.
   - **Say which call a test makes before its pass is used as proof.** A test that calls the changed unit
     directly proves the unit. It proves nothing about the chain that reaches the unit in the product: how
     it is hooked, who calls it, with which arguments. When the change alters how something is reached,
     only a run through the real chain, on a real site, counts.
   - **A suite in a mode the hosted checks do not run** (another database, a network, an extra flag) is
     run on the base first. Only what fails at the head and passes on the base belongs to the change.
   - **A suite run by hand takes the gates' lock**, so it never shares a test database with a
     `muster check` that is running: `muster check hold <lock> -- <command>`, with the `"lock"` name of
     the gates in `project/muster.json`.
   - **A cost read from a loop is "read, not measured"** until it has a number. State it as a question
     for the author, or measure it; never as a risk.
   - **A class of bug is looked for everywhere.** When the change fixes one, or you find one, follow the
     `side-effects` skill's "class of bug" step over every repo of the project before saying a repo is
     not affected.
6. **Report:** the verdict first, one of *merge as is*, *merge after these fixes*, *do not merge yet*,
   *not for us*; then the must-fix items in one line each, the top risks, what was not verified, and the
   path of the review.

## Known before "bug"

Before a candidate becomes a finding, check that it is not already known: `muster known check "<the candidate,
one line>"` reads what the project recorded as decided, settled in an issue or not a bug, and the decision
ledger; then search the tracker. A candidate that an entry covers is reported as known, with the entry, never
as a new bug.

## Before the verdict is given

A pull request moves while it is judged. Just before you give the verdict, and again before anything is
posted where a project's own rules have a person or a role post it:

- Read the head commit again (`gh pr view <n> --json headRefOid,commits,reviews,comments`). If it is not
  the commit you judged, read the new commits and say which commit the verdict is for.
- Read the reviews and comments again: a question may have been answered, a finding fixed.
- After a comment is posted, open each reference in it (a file and line, a commit, another pull request)
  and check that it points where the text says.

## The report is written for a person

Two files in `runs/notes/`:

- **`pr-judge-<repo>-<n>.md`, the review.** What the developer reads and may forward. A reader who knows
  the product but has not opened the pull request must be able to follow it. In this order: a header
  (repo, number, title, base, the commit reviewed, the date, "read only: nothing was changed, posted or
  merged"); the verdict in one bold line and a short paragraph why; a table of questions with
  one-sentence answers; what the change does, for someone who has not read it; what to fix before merge,
  numbered, each with where and why it matters to a user or the team; what must be settled later; what
  changes for the other repos; questions for the author; what was not verified.
- **`pr-judge-<repo>-<n>-evidence.md`, the evidence.** The full working notes: every claim with its file
  and line, the walk through each path. No length limit. The review names it at its end.

Plain sentences first, identifiers second. Every fact that changes the verdict keeps its file and line.
Say each thing once. No person's name, no key, no customer data.

A bug the judging finds in code that already shipped, and that the pull request did not cause, goes in the
review under its own heading and stops there.

Then `muster skill used judge-pr`.
