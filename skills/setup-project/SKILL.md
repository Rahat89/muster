---
name: setup-project
description: Set a project up in its Muster workspace, with the developer: the working branch of each repo, reading the repos, what the project needs to run, the mode, the checks, the roles. Use when the developer says "set up this project", when `muster init` opened you, when `muster setup status` says pending, or to add a repo or a coding tool later.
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

## 2. Read the project

Run the `read-project` skill for every repo. If your tool has agents, read the repos side by side, one
agent each; otherwise one after another. It writes a card per repo and the overview into
`project/cards/`, the feature map, and in vigilant mode the project's own workflow.

When the repos contradict each other or do not say something a later step rests on, ask the developer
then, one question at a time, and write the answer into the card with "(developer, <date>)" as its
source. What they cannot answer now goes into the card's "Not found" list and `project/to-confirm.md`.

Show the developer the overview and ask them to correct the cards. They know the project: a card they
corrected is worth more than one you wrote.

## 3. The mode

Decide it now that you have read the repos, not before. `muster mode` prints what the repos have of their
own.

- `setup`: the project has little or no workflow of its own. Muster brings one.
- `vigilant`: the project has its own workflow, or the repos are not the developer's to shape. Muster
  follows it and changes nothing tracked in a repo.

Recommend one with the evidence from the cards, ask, then `muster mode setup` or `muster mode vigilant`.
Changing the mode rewrites which skills the tools get; that is expected.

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
| A service the tests expect (a database, a cache) | Offer to start it in Docker, with the same image and version the repo's own CI uses and throwaway local credentials. Name the container `<project>-<service>`. Put its address in the workspace's `.env` under the variable the tests read. Give each check that needs it a `"needs"` command that proves it is up and a `"fix"` command that starts it. |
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
   what was dropped, and add to each check its `"timeout"` in seconds (about three times the time you
   measured, never a guess) and its `"needs"` and `"fix"` where it has a need.
5. `muster check verify`, then `muster check <repo> --level full`. The setup of a repo's checks is done
   when the full run passes, or when every line that is not a pass is one the developer has seen and
   accepted, with the reason written in the card.

## 6. Roles and models

With roles, the session the developer talks to plans and reads results, a build role writes the code and
a review role checks it. Ask which roles they want (the default: a build role per repo and one review
role) and which model each should run on. A cheaper model on the build roles saves tokens on small work.

```
muster role add build --repo <repo> --model <model id>
muster role add review --model <model id>
```

## 7. The rest of the project file

Ask only for what the repos do not already settle, and write each with its source:

- **A test site** (`"env"` in `project/muster.json`): the built-in WordPress, Laravel or Node one, or the
  project's own `up` and `down` commands. Without one, browser checks are reported as not tested.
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

1. `muster setup done`. It refuses while a repo has no working branch or no card, and says which.
2. `muster status` and `muster setup status`.
3. Tell the developer, in a short list: what is set up; what is not, and why; what waits on them
   (the open points, a runtime to install, a finding in a repo). Then they can give a task, in one
   sentence.

The workspace's own first commit and where it is pushed are the developer's.

## Later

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
