---
name: setup-project
description: Set a project up in its Muster workspace, with the developer: the working branch of each repo, reading the repos, what the project needs to run, the mode, the checks, the fleet of roles with what each knows about this project, and the project's own skills. Use when the developer says "set up this project", when `muster init` opened you, when `muster setup status` says pending, or to add a repo or a coding tool later.
---

# Set up a project

`muster init` did the mechanical part: it cloned the repos and wrote the skills. Everything that needs
judgement is yours, done with the developer. A script that matches file names gets these decisions wrong
and nobody notices; you read the repos, try things, and ask.

Muster's commands are your tools. They collect facts and record decisions. They decide nothing.

## How you work here

- **One question at a time.** Use your tool's question dialog when it has one: two to four concrete
  options, the one you recommend first with the evidence for it (a file and line, a command's output).
  The developer can always type their own answer. Never ask what you can look up, and never ask twice.
- **Nothing is saved unjudged.** A check is run before it is saved. A fact has its source. A value you
  cannot find is asked for, or left empty and listed; never filled with a likely one.
- **Say what you are doing** in a line before each step.
- **Change no file in any repo** unless the developer asks for that file. Setup writes in `project/`, in
  the workspace's `.env`, and through `muster` commands.
- **Secrets.** A key, token or password is never printed, never written into `project/`, a card or any
  file that is committed. What a check needs from this machine goes into the workspace's `.env`, which is
  not committed; Muster hands its variables to every check.

Start with `muster setup status`: it says what is still missing. Do the steps below in order, skipping
one that is already done.

## 1. The working branch of each repo

`muster init` checked out each repo's default branch. Work often happens on another one.

For each repo: `muster setup branches <repo> --json`. It lists the branches with the default first, the
usual long-lived ones (main, dev, staging) next, then the rest by last commit. Look in the repo for what
it says itself (an instruction file, a contributing guide, the CI triggers) and ask the developer with
the default, the usual ones and the two or three newest as options. Then:

```
muster setup branch <repo> <branch>
```

It checks the branch out and records it as the repo's base, which "ahead", "behind" and "merged" are
counted against.

## 2. The mode, then read the project

**The mode first**, because the reading depends on it. `muster mode` prints what the repos have of their
own and recommends one from their file names:

- `setup`: the project has little or no workflow of its own. Muster brings one.
- `vigilant`: the project has its own workflow, or the repos are not the developer's to shape. No tooling
  file is added to a repo and nothing tracked changes there for Muster's sake. The work is the same in
  both modes; in vigilant it is finished by the repo's own workflow.

Recommend one with what `muster mode` printed, ask, then `muster mode setup` or `muster mode vigilant`.
Do this before reading, so the skills and `AGENTS.md` are not rewritten halfway through.

Then run the `read-project` skill for every repo. If your tool has agents, read the repos side by side, one
agent each; otherwise one after another. It writes a card per repo and the overview into
`project/cards/`, the feature map, and the project's own workflow (`project/workflow.md`), whichever
the mode: the facts are the same, and they are needed if the mode changes later.

When the repos contradict each other or do not say something a later step rests on, ask the developer
then, one question at a time, and write the answer into the card with "(developer, <date>)" as its
source. What they cannot answer now goes into the card's "Not found" list and `project/to-confirm.md`.

Show the developer the overview and ask them to correct the cards. They know the project: a card they
corrected is worth more than one you wrote.

## 3. Confirm the mode

Now that the repos are read, say in two lines whether the cards support the mode chosen in step 2, with
the evidence (the workflow the repos document, who owns them). Change it only if the developer says so:
`muster mode <mode>`. Nothing has to be read again after a change: the workflow profile is already written.

## 4. What the project needs to run

Before any check can pass, the machine must have what the code needs. `muster setup needs --json` reads
each repo's own files: the runtimes it names, its package manager, the services its CI or compose files
start, tools its scripts call, an env file it expects. Add what you learned from reading that it could not
see (a readme's "requirements", a setup script).

Go through what is not met, one at a time:

| Need | What you do |
|---|---|
| A runtime that is missing or too old (Node, PHP, Go) | Show the exact command that would install or switch it, and ask first. It changes the machine for every project, not only this one. |
| Packages | Write the install steps as the repo's setup lines (step 5), then `muster prepare <repo>`. If an install fails, read why. A failure inside the repo itself (a dependency that cannot be resolved) is reported to the developer as a finding, with the output; do not patch the repo. |
| A service the tests expect (a database, a cache) | Offer to start it in Docker, with the same image and version the repo's own CI uses and throwaway local credentials. Name the container `<project>-<service>`. **Never publish it on the service's default port** (3306, 5432, 6379, 80, 8080, 3000 and the like): that port belongs to the developer's other projects, even when the repo's hosted checks use it. Pick a high port of the workspace's own, check that it is free first, and bind it to `127.0.0.1`. Put its address in the workspace's `.env` under the variable the tests read. Where a repo's own script hardcodes the default port, a wrapper on the workspace side rewrites the fixture config that script generates, not the repo. `muster setup needs` warns when a container of this project sits on a default port. Give each check that needs it a `"needs"` command that proves it is up and a `"fix"` command that starts it. A suite that writes to a database gets one of its own per run: `{run_db}` in the gate, a `"before"` line that creates it and an `"after"` line that drops it, so two checks side by side never share one. |
| A tool a script calls (wp-env, a browser) | Say what it is for and what starting it costs, and ask. A check that needs it gets `"needs"` and `"fix"` too. |
| An env file | List the variable names from the repo's example file, never a value. Ask where each real value comes from. Values for checks go into the workspace's `.env`. Never copy a value into a card or a reply. |

Anything you could not provide is written down with what would provide it. A check that depends on it is
not saved as if it could pass.

## 5. The checks

A check is a command that says whether a change is sound: lint, types, tests, build. They come from the
repo's own scripts, never from you.

1. `muster propose <repo>` reads the repo's lock files, scripts and Makefile and prints setup lines and
   candidate checks. Compare them with the card's "Commands" table and the repo's CI.
2. **Run each candidate once before it is saved**, in the repo, after step 4. Then:
   - It passes: keep it. Note how long it took.
   - It fails because something from step 4 is missing: provide it, run it again.
   - It cannot run on this machine at all (it needs a hosted grid, or a container you cannot start
     here): leave it out of the local checks and say so, or mark it `"where": "hosted"` when the
     project's hosted checks run it.
   - It is red on the base branch for a reason that is the repo's own: show the developer. With their
     word, record the count with `muster check baseline`, or mark it `"pending": true`. Never quietly.
   - Two candidates run the same tests: keep the one the repo's own documents name.
3. Show the developer the list you would save, with each check's level and why. Levels: `fast` (lint,
   types, unit tests: before a small task lands) and `full` (builds, slow suites: before a larger one).
4. `muster propose <repo> --write`, then correct `project/muster.json` to match what you decided: remove
   what was dropped, and add to each check its `"needs"` and `"fix"` where it has a need. Then
   Checks that share something and must not run at the same time (one test database, one port) get the
   same `"lock": "<name>"`: the second waits for the first, across repos and tasks. Then
   `muster check time <repo>` runs each check once, alone, and writes its `"timeout"`: three times the
   measured run, never under a minute, never a guess.
5. `muster check verify`, then `muster check <repo> --level full`. The setup of a repo's checks is done
   when the full run passes, or when every line that is not a pass is one the developer has seen and
   accepted, with the reason written in the card.

## 6. The fleet: roles, what each knows, and the project's own skills

A project is worked on by a fleet, not by one session: the session the developer talks to plans and reads
results; a build role per repo writes the code; a reviewer reads every change; a QA head decides what to
test and a QA role per repo tests it; a collector finds facts on a cheaper model; a researcher prepares
decisions. This is the same in both modes. Setup is not finished until every proposed role is either
added or turned down by the developer with a reason, so nothing is left out by silence.

1. `muster setup fleet` shows the proposal for this project, with why each role is there.
2. **Design it for this project** from what you read in step 2, and say what you would change and why,
   each with its source in a card or a repo file:
   - a repo with nothing a user or a client can meet (a config repo, a shared library with only unit
     tests) may not need its own QA role: propose turning it down, with that reason;
   - a project with a risky area (sign-in, payments, licensing, personal data, a public API) gets the
     reviewer on a strong model and a line in its notes naming those areas;
   - a repo with two very different sides (a PHP plugin with a React admin, an API with a worker) may
     want the build role's notes split by side;
   - an alias when the team already has a name for a role (`--alias`).
3. Ask the developer, one question at a time: which roles, and which model each runs on. Recommend:
   building, reviewing, QA and research on a model fit to judge; collecting on a cheaper one. Never
   choose a cheaper model for them to save tokens.
   ```
   muster role add build --repo <repo> --model <model id>
   muster role add qa --repo <repo> --model <model id>
   muster role add qa-head --model <model id>
   muster role add review --model <model id>
   muster role add collect --model <model id>
   muster role add research --model <model id>
   muster setup fleet --skip <name> --reason "<the developer's reason>"
   ```
   When the developer gives rules about models and effort, put them on the roles, not in prose:
   `--effort medium --effort-for large=high` (effort by the size of the task), `--model-for
   large=<model id>`, and for a role they want asked about each time, for example a final review on the
   strongest model for large tasks only: `muster role add review --name final-review --model <model id>
   --for-size large --ask-first`.
4. **Write what each role must know about this project**, from the repos themselves. A role file that is
   a header and a few notes is a weak role: the roles of a workspace made by hand for one project run 40
   to 130 lines each, and that is why they are strong. Muster's templates give the procedure; this step
   gives each role the project.
   - `muster role brief <name>` prints the reading brief for one role: what to read, the questions for
     its kind of role (commands with times, layout, the rules a builder breaks most easily, what is never
     edited by hand, the bench, the kinds of user, what to observe per risky area, what cannot run here),
     the practice values already settled, and how to write the notes.
   - Give the reading to agents, one per repo for its `build-` and `qa-` roles and one for the roles that
     cross repos (`qa-head`, `review`, `research`, `collect`), at most three at a time, on a model fit to
     judge what it reads. Each gets the output of `muster role brief` for its roles as its brief, reads
     the repo (the card is a start, not the source), writes `project/roles/<name>.md`, and changes no
     file in a repo. Where the tool has no agents, do the reading yourself, one role at a time.
   - Every line carries its source. What was looked for and not found is written as "not documented",
     never filled with a likely value.
   - `muster role check` then says, per role, whether the notes exist, are long enough to work from,
     give a source on every line, and cite lines that still exist. Fix what it reports.
   - It also lists every "not documented" line. Those, and what only a person knows (test accounts for
     outside services, the tracker, a spending cap for a costly check, which red tests are accepted), go
     to the developer as questions, once, together. Write each answer into the role's notes with
     "(developer, <date>)".
   - `muster update` puts the notes into each role's agent file in every tool.
5. **Propose the project's own skills** (`project/skills/<name>/SKILL.md`). Look for procedures this
   project repeats that no core skill covers, and show the developer a short list, each with where you
   saw it: a release (version bump, changelog, tag, build), a database migration, adding a setting or an
   endpoint end to end across the repos, publishing a package, a recurring report. Write only the ones
   they say yes to, each from the repo's own documented steps with their sources, never from a guess.
   `muster update` hands them to every tool. Fewer good skills beat many thin ones; none is a fine answer
   when the project has no such procedure yet (`suggest-skill` adds them later as patterns appear).
6. **Ask the developer for the first aim of the project**, in one sentence of their own: what must never
   go wrong here, or what the work is for ("a fix in one repo must never break a feature in another").
   Record it as they said it: `muster setup aim "<their sentence>"`. Every role's file carries it.
   **In a project with more than one repo, write the table of what crosses between them**
   (`muster seams init`, then the `side-effects` skill, "Filling the table"): one row per kind of seam,
   each with the search that finds its users, run once, and its source. `muster seams` checks it. Where
   one repo's tests must run whenever another changes, say so in the project file:
   `"depends_on": ["<the other repo>"]` on that repo's entry under `"repos"`; `muster check --task` and
   the gate then ask for its full pass without a rule in prose.
7. **Settle the project's practice** (`muster practice`). The core skills name seven values and no value
   of their own: the check level before a handover and before the gate, who pushes, the state file, the
   commit shape and format, how the product is started. For each, look in the workflow profile and the
   repos' own rules, and set what they say, with the file and line: `muster practice set <key> <value>
   --source "<file>:<line>"`, with `--repo <repo>` where one repo differs. Show the developer the list
   (`muster practice`) with each source. A value the repos do not settle is asked, once, in one question
   for all of them; what the developer keeps as Muster's default is recorded with `muster practice keep`.
   Never keep a default for them. The role files carry these values from then on.
   What the project adds to a core skill (a rule for one step, its own must-checks, what to read first) goes
   in `project/skills/<name>.add.md`, which `muster update` appends to that skill for every tool.
   **Never copy a core skill into `project/skills/` to change such a value**: a copy stops receiving the
   core's changes (`muster update` then reports it as an override, and as BEHIND once the core's copy
   changes). A project copy of a core skill is for a procedure that really differs, on the developer's
   word.
8. Start `project/qa.md` with what the QA roles need across tasks: the widths and kinds of user that
   matter here, and what earlier testing in the repos' history shows was missed, when the repos say so.

## 7. The rest of the project file

Ask only for what the repos do not already settle, and write each with its source:

- **A test site** (`"env"` in `project/muster.json`): the built-in WordPress, Laravel or Node one, or the
  project's own `up` and `down` commands. Without one, browser checks are reported as not tested.
  `muster env doctor` checks the machine and the settings.
- **The bench trial**, after the test site and the practice are settled: `muster setup bench run`. It
  starts the test site once and stops it, and looks for a headless browser. "Configured" is not "seen
  running": only this shows it. For a repo that starts its product its own way (`product_start` in
  `muster practice`), run that line once yourself, look at what answers, stop it, and record what you saw:
  `muster setup bench record start:<repo> ok|failed|not-available --note "<the address that answered, how
  long it took>"`. Never record a part you did not run. A part that failed is not fixed by working around
  it: say so to the developer with the output. What stays failed or not available is written into the QA
  roles' files, so it is reported as not tested instead of being found out in the middle of a task.
- **Prepared sites**, when testing needs more than a clean site (users per role, a sign-in factor
  enrolled, onboarding finished, a network): define each once under `"env": {"prepared": {"<name>":
  {"setup": ["<WP-CLI line>", ...], "roles": ["editor", ...], "script": "<the project's own command>",
  "multisite": "subdirectory"}}}`, then `muster env prepare <name>`. QA starts from it in seconds
  (`muster env up <slug> --from <name>`). Ask the developer which states their testers set up by hand
  today; those are the prepared sites.
- **The browser kit**, when the project has screens to test: `muster kit install` once (it puts one Node
  package in `runs/kit`, nothing in a repo, and downloads no browser), then `muster kit` to see that
  Node, the kit and a headless browser are there. QA then takes screenshots with `muster shot` and walks
  a menu with `muster walk`, and writes no sign-in script of its own.
- **The merge gate** (`"merge_gate"`): how a change reaches the shared branch here. Read it from the
  repos; never default a project that commits directly to pull requests. In vigilant mode it is what
  `project/workflow.md` says.
- **The definition of done** (`project/done.md`) and **the product's promises** (`project/invariants.md`):
  about six lines each, from what the repos already demand. A promise with no test is written as
  unguarded.
- **The first decisions** (`project/decisions.md`): rulings the repos state as fixed, and anything they
  leave open that work will hit, as `open`.
- **The time zone** (`"timezone"`) and the public links (`"links"`).
- **A tracker**, if the project uses one: which, and when a task's status changes. As plain rules in
  `project/rules.md`.
- **The commit guard** (`muster secrets guard`): a local git hook that refuses a secret. Ask; in vigilant
  mode the default is no.

## 8. Finish

1. `muster setup done`. It refuses, and says which, while the bench was never tried; while a repo has no working branch, no card, no
   saved checks or no full pass of them at its commit; while a proposed role is neither added nor turned
   down; while a role's notes do not pass `muster role check`;
   while a practice value is not settled; or while a role follows a skill the workspace does not have. A repo that really goes on without
   checks, or without a full pass yet, needs the developer's reason: `muster setup accept checks:<repo>
   --reason "..."` or `pass:<repo>`, or `role:<name>` for a role whose notes are written later. Never accept one for them.
2. `muster status` and `muster setup status`.
3. Tell the developer, in a short list: what is set up; what is not, and why; what waits on them
   (the open points, a runtime to install, a finding in a repo). Then they can give a task, in one
   sentence.

The workspace's own first commit and where it is pushed are the developer's.

## Later

- **Muster was updated** (`muster update` says setup asks for more, or the developer says "bring this
  project's setup up to date"): nothing is started again. `muster setup status` lists what is new since
  this project was set up. Do only those steps, usually step 6: the roles that are missing, the notes of
  each role (`project/roles/`), the project's practice (`muster practice`), the project's own skills. Keep every answer the developer already gave:
  the branches, the mode, the checks and the existing roles with their models stay as they are.

- **A new repo**: add it to `"repos"` in `project/muster.json`, clone it under `repos/`, then steps 1, 2,
  4 and 5 for that repo.
- **A new coding tool**: `muster tool add <tool>`. Codex reads a workspace's role files and hooks only
  after the developer trusts the folder and approves the hooks (`/hooks`): say so when Codex is added.
- **The project changed a lot**: read it again (step 2), then `muster setup needs` and
  `muster check verify`.

## Rules

- Muster proposes and the developer decides. Nothing here is written without their word.
- A check that was never seen to run is not a check. Say "not run" for what you did not run.
- A problem inside a repo that setup uncovers is a finding for the developer, with its output. It is not
  fixed as part of setup.
- Never print or copy a secret. Never write one outside the workspace's `.env`.
