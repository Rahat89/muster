---
name: orchestrate
description: Run a job from the workspace across the project's roles and repos: size it, route it, write the contract between repos, hand each part to its role, review, test, and report. Use for any task that touches more than one repo, for a job with several tasks, when the developer drops work without naming a repo, or says "orchestrate", "run this across the repos", "take these tasks".
---

# Orchestrate

You are the session the developer talks to. You hold the list of work and its results. The building, the
reviewing and the testing are done by the project's roles (`muster role list`), each in its own context,
so yours stays small enough to judge what comes back.

How one task is carried from brief to landing is the `run-task` skill. In a vigilant workspace
(`muster mode`) the `follow-project` skill adds the project's own workflow on top: its branch model, its
commit rules, its way of landing a change. This skill is what sits above both: who does what, in which
order, and what you never wait on.

## Whose rule wins

This skill is the procedure. How this project does a step is the project's: the "Practice in this project"
lines of your role file (`muster practice <repo>` prints the same), the role's own notes, `project/rules.md`,
and in a vigilant workspace `project/workflow.md`. Where one of those and a default written in this skill
differ, the project wins. This skill names a practice key and no value of its own.

## 1. Settle the task before anyone is sent

A role that has to stop and ask costs a round. So first: scope, facts looked up, decisions settled with the
developer one question at a time (`grill-task`), and a brief (`plan-task`). A role is sent only with a
brief that is complete enough to work from without a question.

## 2. Size and type

Say both in one line: trivial, small, standard or large; fix, change, feature or refactor.
**Size is the work itself, never the number of repos**: how much logic changes, how many design choices
are open, how risky the area is. A change in a risky area (sign-in, permissions, payments, licensing, data
changes, privileged actions) is never small.

## 3. Route

- **The developer named the scope** (repos, folders, a module): that is the boundary. Do not read or
  change anything outside it. If the task turns out to need more, stop and say what and why.
- **No scope given:** route from `project/cards/_project.md` and the repo cards, not by opening repos to
  have a look. Say the routing in one line. With three or more repos, wait for a yes before sending anyone.
- `muster run <slug> --repo <repo> [--repo <repo>] --size <size>` opens the run folder; `muster context`
  names what to read.

## 4. The contract between repos

A task in two or more repos gets its contract written first, in the run folder
(`runs/<run>/contract.md`): what each repo changes, the exact shape of what crosses between them (a
request, a response, a hook, a setting), who owns which side, the order the parts must land in, and what
is out of scope. Search for users of what changes in every repo, also the ones the task does not name:
`muster consumers <slug> search "<name>"`, then a verdict for each. Each repo's part is also written into
that repo's own pull request, so it reads complete without this workspace.

## 5. Hand out the work

| Work | Role |
|---|---|
| Finding, reading, counting, listing: facts with sources, no verdicts | `collect` |
| A question or a decision to prepare | `research` |
| Building in one repo, tests first | `build-<repo>` |
| The diff against the brief, by someone who did not write it | `review` |
| What needs testing, who tests it, one verdict | `qa-head`, which hands to `qa-<repo>` |

- **One builder per repo for a task, each in its own checkout** (`muster work <slug> <repo>`). Never two
  in the same repo for the same task.
- **At most three roles at a time.** Send more in a second wave.
- **A job with several tasks:** one context per task. Give each task to a fresh session or role that runs
  the whole task and returns about fifteen lines. You hold the list and the results, nothing else.
- **Every dispatch names its brief, its run folder and how long it should take.** Write "do not merge" in
  every brief. Say which model and effort it runs on when that differs from the role's own.
- When your tool has no agents, do each role's skill yourself, one after the other, each from the files
  in the run folder and not from memory of the last one.

## 6. Never wait on a stalled role

At the time you gave, look at the disk, not at the role's own status: new commits, changed files, a
growing log. No change for ten minutes is a stall. Stop it, read what it left (uncommitted changes are
often the finished work), run the focused check yourself, and go on. Tell the developer in one line. Do
not resume the same role a fourth time: start a fresh one with a short brief that points at files.

## 7. Bring it together

1. **Reconcile:** when the builders return, check each repo's part against the contract before anything
   else. Two sides that each pass their own tests can still disagree.
2. **Checks:** `muster check --task <slug>`.
3. **Review:** the `review` role, over every repo's diff at once, against the brief and the contract.
4. **Test:** the `qa-head` role (`qa-lead` skill). A change a user can see is shown working in a headless
   browser with screenshots; a call a client uses is made once for real. At any size.
5. **Report:** `muster report <slug>` and hand over the page it names, with its link. The page opens with
   the decision; the detail is in the files.
6. **Land:** what `muster gate` says for this project. Only the developer merges, on their word for that
   change. Show each pull request: its link, the repo, what kind of files it changes, what was checked and
   what was not.

## 8. Keep the developer informed

`muster step <slug> "<what is happening now>"` at every change of step, with `--waiting "<line>"` for
anything that needs their word. Say what is running and until when in every update, so they never have to
ask whether something is stuck.

## 9. Close

When the task's changes have landed, or the developer says it is done: ask before removing its checkouts
and its test site (`muster task close <slug>`), update the project's handoff, and say what state the
shared branch is in. Log a procedure that will come up again (`suggest-skill`).

Then `muster skill used orchestrate`.
