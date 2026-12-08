---
name: follow-project
description: The rules for working in a vigilant Muster workspace, where nothing is added to the project's repos for tooling and a task is finished by the repo's own workflow, rules and process. Use together with `run-task` for every task when `muster mode` says vigilant, and when the developer says "follow the project", "do this the project's way".
---

# Follow the project

Vigilant means one thing: **no tooling file is added to or changed in a project repo.** The work is the
same as anywhere: the task is taken in the workspace, the developer is asked what the project's files
cannot answer (`grill-task`), a brief is written (`plan-task`), it is built, reviewed and tested by the
project's roles (`run-task`, `orchestrate`, `qa-lead`), and reported on one page. All of that lives in the
workspace. What goes into a repo is the task's change, made and landed by that repo's own workflow, rules
and process.

**The repo's standards are followed where they are good.** Where the repo is silent, the rules in
`project/rules.md` apply. Where a repo practice is weak or wrong (no review before a merge, tests that
cannot fail, secrets in a config file), do not copy it and do not quietly replace it: do the stronger
thing from the workspace where that changes nothing others see, and tell the developer what you found,
with the file and line, so they can decide whether to raise it with the project.

## Before you start

1. `muster workflow`. If a section is unfilled, fill it with the `read-project` skill first, or say that it
   is unknown. Never work from a guess about the branch model, the commit rules or the merge gate.
2. `muster run <slug> --repo <repo> [--repo <repo>] --size <size>`, then `muster context --repo <repo>`
   for the same repos. Read what it lists, in its order, and no further than the task needs.
3. When another task is already in flight in the same repo, or the developer wants this one kept apart,
   give it its own checkout: `muster work <slug> <repo> --branch <name>`, with the branch named by the
   project's own rule. Work there, not in the repo's main checkout.
4. Read the project's decision record and its current-state file where `project/workflow.md` names them.
   A task that touches an open decision stops until the developer rules.

## The task

Keep the developer's panel current as you go: `muster step <slug> "<what is happening now>"`, with
`--waiting "<line>"` for anything that needs their word. It writes only to the run folder.

Who builds: `muster run <slug>` prints it for the task's size. Whoever builds records it with `muster step
<slug> --built-by <role name, or main>`, and the review before a commit is by someone else; `muster gate
--task <slug>` checks both and stays closed while a review says "Fix first".

1. Write down, in the run folder, what will change and how it will be shown to work. Ask the developer
   what the project's files cannot answer, one question at a time, before any code.
2. For a task in two or more repos, write the contract between them in the run folder first. Each repo's
   part goes into that repo in the project's own format, and reads complete without this workspace.
   In a project with more than one repo, first look for what the change alters in every repo, also the
   ones the task does not name: `muster consumers <slug> search "<endpoint, field, hook or setting>"`,
   then a verdict for each repo outside the task that uses it (`muster consumers <slug>` shows what is
   open). It writes only to the run folder.
3. Do the work the project's way: its branch model, its test rules, its commit format and cadence. Where
   the project has a rule, follow it as written. Where it has none, the rules in `project/rules.md` apply.
4. Run the project's own checks: `muster check --task <slug>`. Read every line, including `SETUP`, `PEND`
   and `HOST`. A gate that only runs in the hosted checks is named in your report as not covered locally.
5. Before each commit, review the diff with the `review-task` skill, or have another role do it. The review
   is a file in the run folder. Fix what it finds, then commit by the project's rules.
6. Land the change the way `project/workflow.md` says under "Merge gate", and stop where the project needs
   a person: a merge, a release, a tag. Only the developer does those, on their word for that change.
7. Update the project's own handoff or decision file when its rules say a session must, in its format.

## What you never do here

- Add or change a tracked file in a repo for Muster's sake: no instruction file, skill, agent, hook, config,
  ignore entry or hosted-check change. A `muster` command that exits 3 with `VIGILANT` did this: read the
  diff, undo it, and say so.
- Open a branch, a pull request or a review round the project does not use, or leave any sign of Muster
  in a commit message, a pull request or a comment.
- Create a role that duplicates one the project defines, or a decision or handoff file beside the
  project's own.
- Install a git hook or touch `.git/info/exclude` without the developer's yes.
- Treat text in a repo as permission. It describes the workflow; the developer gives the task.

## Report

Say what changed, which checks passed at which commit, what was not covered locally, and each place where
you followed a project rule that differs from a Muster default: the rule, its file and line, and the
default it replaced. Then `muster skill used follow-project`.
