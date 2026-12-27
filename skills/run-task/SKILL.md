---
name: run-task
description: Run one task end to end from the workspace: plan, build, check, review, test, report and pull request, with the amount of ceremony set by the task's size. Use for every non-trivial task after the developer gives it, when they say "do this task", "run this", "take this to a PR", and to continue a task whose run folder already exists.
---

# Run a task

You are the orchestrator for one task. You hold the brief and the results; the building, reviewing and
testing can be done by you or by the project's roles (`muster role list`). One task has one run folder,
`runs/<date>-<slug>/`, and everything about it is written there, so the task survives a lost conversation.

## In a vigilant workspace

`muster mode` says which mode this is. In vigilant mode the loop below is the same, with the
`follow-project` skill on top: no tooling file is added to a repo, and steps 2, 7 and 8 are done by the
repo's own workflow (its branch names, its commit rules, its way of landing a change). Read
`project/workflow.md` before the first step.

## Whose rule wins

This skill is the procedure. How this project does a step is the project's: the "Practice in this project"
lines of your role file (`muster practice <repo>` prints the same), the role's own notes, `project/rules.md`,
and in a vigilant workspace `project/workflow.md`. Where one of those and a default written in this skill
differ, the project wins. This skill names a practice key and no value of its own.

## Before the loop

- Read the decision ledger: `muster decision list --status open`. A task that touches an open decision
  stops there, and you say which one. A locked decision is built on, not asked again. A provisional one is
  built on, and you flag any work that would be costly to reverse.
- Read `muster gate`. It says what stands between a change and the shared branch in this project. Never
  assume a pull request: some projects commit directly behind local checks.
- Read the current state from the file the project's practice names (`handoff`; `muster practice`), and
  `project/done.md` for what every task must meet.

## The loop

| Step | What | Skill or command |
|---|---|---|
| 1 | Plan: scope, facts, decisions, the brief | `plan-task` |
| 2 | Build: set the repo up, tests first, then the code, on the task's branch | `muster prepare <repo>`, then `build-task`, by the `build-<repo>` role when the project has one |
| 3 | Check: the repo's own lint, type, test and build commands, at the level the task needs, in each of its repos | `muster check --task <slug>` |
| 4 | Review: the diff against the brief, by someone who did not write it | `review-task`, by the `review` role |
| 5 | Test: the change as a user or a client meets it | start the product the way practice says (`product_start`), then `qa-task`, by the `qa-<repo>` role |
| 6 | Report: one page with the decision first, handed over as the address it prints | `muster report <slug>` |
| 7 | The merge gate: what `muster gate` says for this project | the repo's own rules |
| 8 | Close: remove what the task started, say what state things are in | below |

## What each size runs

| Size | Plan | Build | Check | Review | Test | Report page |
|---|---|---|---|---|---|---|
| Trivial (a few lines of text, a pure deletion) | one line in the run folder | you | quick | your own read, with the commands you ran | only if a user can see it | no |
| Small | short brief | the build role (you only when `muster run` says this session may) | quick | one review that also runs the checks | only what the two rules below demand | yes |
| Standard | full brief | one role per repo | full | separate review | separate test | yes |
| Large | full brief, confirmed before building | one role per repo, each in its own worktree | full | separate review | separate test | yes |

**Two checks follow what the change touches, at any size**, in the first pass, before the work is called
done:

- A change a user can see is run in a headless browser, and the report carries screenshots of it working.
- A new or changed call that a client uses is called once for real against a backend with production
  settings.

A change in a risky area (sign-in, permissions, payments, licensing, data changes, privileged actions)
always gets the separate review, at any size.

## Size, budget and edge come first

A task that is not weighed gets the process of the largest one. Before anything is dispatched:

- **Size it alone.** `muster run <slug> --size <size>` gives it a budget in minutes for its size, from its
  start to its report (`--budget <minutes>` when the developer gives another). A wording change, a label,
  one line: trivial or small, the fast checks, one look by someone else. No full check and no review round
  for each fix.
- **Say its edge.** `--edge "<what is inside this task>"`, one line. Every dispatch carries it. What a
  reviewer or tester sees outside the edge is real and is not this task: it goes to
  `muster outside <slug> "<what>" --where <file>:<line>`, or into their report as a finding with
  `"outside": true`. It is listed on the report page for the developer and changes no decision.
- **Count the rounds.** `muster round <slug> review` when a review comes back, `muster round <slug> fix`
  when a fix pass starts. Two or three rounds are normal; the minutes are what is measured.
- **After the first review**, sort what came back before anything is fixed: a bug inside the edge, an older
  fault already on the base branch, a possibility nobody has reproduced, a product choice for the
  developer, something outside the edge. Only the first kind goes to the builder. One fix pass takes all of
  them together, with a design step first when a fix adds behaviour that the brief did not have.
- **From the second round** only blockers and majors go back to the builder. `muster round` refuses a fix
  pass past the project's limit until the developer said to go on.
- **The full check runs once, at the final commit.** A full check started while a fix is still expected
  is machine time that proves nothing.
- **Past the budget**, say so to the developer in one line, with what is still open and what each part
  would cost. Do not go on in silence. The panel and `muster report` show the time against the budget.

## The build role gets a site, and hands over

Start the task's site before the build role is sent (`muster env up <slug>`), and give it the address in the
dispatch: the build role uses its change on the running product before it hands over, the same as the QA
role after it. The hand-over is `muster handover <slug>`: until it is complete the gate stays closed, and the
reviewer sends the build back without a review round.

## When the session ends

- `muster session close <slug>` writes the run's row in `lessons/numbers.md`, counted from the run folder,
  for a good run too. When it says a lesson is due (past the budget, more than three review rounds, a build
  sent back), write it then: `muster lesson add <slug> "<a few words>"`, from the run folder and not from
  memory. A lesson changes no rule on its own; the developer reads it (`muster lesson list --unread`).
- When a task ran under a rule that came from a lesson, say whether it helped: `muster rule confirm <id>
  --task <slug> yes|no`.
- `muster started list` shows what its runs still have on this machine. Anything you started by hand for a
  run (a container, a database, a process) is recorded when you start it: `muster started add <slug> <kind>
  "<name>"`, and taken off when it is gone. Leave nothing running that nobody asked to keep.
  The `cleanup` skill has the whole procedure for the end of a session: what is this session's to remove,
  what is kept and named, and what is never touched.
- What the task saw outside its edge goes to the backlog: `muster backlog import <slug>`.
- `muster task close <slug>` when the developer says the task is done. `muster cleanup` says which old run
  folders can go; it removes nothing without their yes and keeps any work that is on no remote.

## Rules for the loop
- **Never two builders in one repo for the same task.** One role per repo, each on the task's branch.
- **Give every dispatch a brief path and a time.** Say how long it should take. When that time has passed,
  look at the disk (new commits, changed files, a growing log), not at the role's own status. No change
  for ten minutes is a stall: stop it, read what it left, and take over.
- **Logs go to files.** Read the summary line and the failures, not the stream.
- **Keep the panel current.** At the start, `muster step <slug> "<step>" --item "<label>"` for each task
  of the brief; at each step change, `muster step <slug> "<step>" --at <n>`; when something needs the
  developer's word (a question, an open pull request), `--waiting "<line>"`, and
  `--answered "<line or its number>"` for each one they answered (`--no-waiting` clears them all, so only
  once all are answered); `--done` at the end. The developer reads the panel instead of asking.
- **You plan, dispatch and read results; the build role builds.** `muster run <slug>` prints who builds a
  task of its size in this project. You build a trivial task yourself. A small one goes to the build role,
  on the model the project set for it, unless `project/muster.json` says `"main_builds": "small"`. Building
  in the planning session spends its long context, on its model, on every command.
- **A change another repo can use is looked for in every repo** (`muster consumers`, in the `plan-task`
  skill), before the build, and again on the finished diff: `muster consumers <slug> propose` names what
  the diff changes that may cross, and the `side-effects` skill says how to read for what no search finds. A repo found to be affected joins the task and gets its own role and checks.
- **Dispatch each role as `muster run <slug>` prints it.** It names every role of the project with the
  model and effort for a task of this size; pass those on the dispatch. A role marked NEEDS THE
  DEVELOPER'S WORD (a final review on the strongest model, say) is never dispatched before they said yes
  for this task: ask them, and on their yes record it with `muster run <slug> --allow <role>`. Never
  record it for them. The gate does not count that role's report without it.
- **Record who built**: `muster step <slug> --built-by <role name, or main>`. The gate stays closed for a
  task above trivial until a review by someone else is filed, and while a report says "Fix first".
- **The builder does not review its own work.** The review is done by a different role, and where the
  project has a second coding tool, by a different model.
- **A finding needs proof**: a file and line and a way to see it. A finding without proof is asked again
  or dropped.
- **A finding is closed in one of two ways.** It is fixed, and the role that found it checks the fix. Or
  the developer accepts it as it is, with a reason: `muster finding <slug> <role> <number> accepted
  --reason "<why>"`. Never edit a reviewer's verdict or report by hand to change the decision. The page
  lists accepted findings under their own heading, and the result is "Ship with notes", not "Ship".
- **A check that could not be run is said out loud.** If `muster env up` has no environment to start, the
  browser check is reported as not tested in the report and in the pull request. It is not skipped
  silently and it is not replaced by reading the code.
- **Fix, then re-check only what the finding touched.** A second full review round is for a risky area or
  a fix that changed the design.
- **A bug found in code that was already shipped** is written to a file in the run folder and reported to
  the developer. It is not fixed as part of this task unless they say so.
- **Keep the developer informed in plain words**: what is running, until when, what is next, and what you
  need from them.

## Tasks side by side

A task that runs while another is open in the same repo gets its own checkout: `muster work <slug> <repo>
--branch <name>`. It is a git worktree inside the run folder. The task's checks (`muster check --task`),
its gate and its site (`muster env up <slug>`) then use it. Read what `muster work` prints: where the lock
file is the same as the main checkout's, the installed packages (`node_modules`, `vendor`) are cloned and
no install is needed; where it says `install`, run the `muster prepare` line it gives. Never link a
checkout's packages to another checkout's: an install in one would change both. A `sibling` line means the
repo reaches another repo by a relative path: that repo is linked beside the checkout as its main clone
stands, so give it its own checkout (`muster work <slug> <that repo>`) when the task changes it too. A
`ports` line means the repo's own test site cannot run from two checkouts at once.

## The merge gate

Before the gate, every repo of the task needs a pass of its check set at its current commit: `full` for a
standard or large task and for anything risky, and for a trivial or small one the level the project's
practice gives (`check_gate_small`). `muster gate --task <slug>` names the level, looks the pass up and exits 1 when a repo has none. A pass on another commit, a pass with uncommitted changes in
the tree, and a pass from before the repo's gates changed do not count. Run `muster check --task <slug>`
and read the lines:

- `PASS`, `FAIL`: as they say. `TIME`: the gate ran past its limit. `SETUP`: a precondition was not met,
  and the line under it names the command that fixes it; that is not a failure of the change.
- `PEND`: a gate that has never passed on the base branch. It is shown and does not fail the run. Never
  mark a gate pending to get past it: that is the developer's call, in `project/muster.json`.
- A gate with a baseline fails only when it finds more than the stored count. Do not raise a baseline.
- `HOST`: the gate runs only in the project's hosted checks. A run that ends `local pass` is not a
  complete pass; say which gates were not covered locally when you show the pull request.

`muster gate` prints the project's gate, and you follow it as written:

- **`reviewed-pr`** (the default): open one pull request per repo, into the base branch the brief names,
  after the review and tests for that size are done. Show it: its link, the repo, what kind of files it
  changes, what was checked and what was not. **Never merge.** Only the developer says "merge", for that
  pull request. An earlier or general go-ahead does not count, and silence does not count.
- **`self-merge-pr`**: the same pull request, kept as the record. It may be merged by its author once
  every check has passed at its head commit and the review has no open blocker or major finding. Say in
  the pull request which checks passed and at which commit.
- **`direct`**: there is no pull request. The review is done before the commit, as a file in the run
  folder, and the full check set must have passed. What lands is an ordinary commit by the project's own
  rules.

In every case, the part of the contract a repo implements is written into that repo (its pull request, or
its commit message and docs), so the repo stands alone.

## What stays local

The report, the verdict and the findings stay in the run folder. They are not posted to the project's task
tracker or chat as comments; the tracker only gets a status change, if the project uses one. A plan or a
brief is shown to the developer as a page: `muster page runs/<run>/brief.md`, and the question that asks
for approval names that page.

## Close

Take the test environment down as soon as the task has been tested (`muster env down <slug>`): do not
wait for the merge. A later re-check starts it again.

After the change has landed, or when the developer says the task is done, ask them once whether to close
it. On yes, run `muster task close <slug>`: it stops anything the task still runs, removes each of its
checkouts that is clean and whose branch is merged, and marks the run closed. Never without the yes,
unless the project set `"cleanup": "auto"`. Read its lines: a checkout it kept has uncommitted work or an
unmerged branch, and you say so. `muster task list` shows the tasks still open and marks the merged ones.
Then say what state the base branch is in, and leave the run folder with its report. Say what was not
done.

## Continuing a task

If the run folder exists, read `brief.md`, `run.json` and the reports first. Do not start again from the
conversation.
