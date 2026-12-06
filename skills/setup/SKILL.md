---
name: setup
description: Set up or extend a Muster workspace with the developer: create it, read the project, and propose the skills, roles and checks it needs. Use when the developer says "set up this project", "muster setup", "add a repo", "add a coding tool", or opens a folder that has no `project/muster.json` yet.
---

# Set up a workspace

Muster proposes and the developer decides. Nothing in this skill is written into `project/` without the
developer's word, and nothing is guessed: a value you cannot find is asked for or left empty and listed.

## 1. Create the workspace, if there is none

If `project/muster.json` does not exist, collect what `muster init` needs, one question at a time, each
with what you already found:

1. The repo links, every repo that belongs to the project.
2. The website, blog and documentation links. Look in the repos' own files first (a site address in a
   config file, links in a readme) and offer what you found with its source.
3. The coding tools the project uses (`claude`, `codex`, `gemini`, `cursor`). With no answer the workspace
   is written for all four, so a task can move between them.

Then run it, for example:

```
muster init --name <project> --repo <link> --repo <link> --website <url> --blog <url> --docs <url> --tool claude
```

Report what it printed, including anything it marked FAILED.

## 2. Read the project

Run the `read-project` skill. It writes the repo cards and the overview under `project/cards/`.

Show the developer the overview and the "Not found" list, and ask them to correct the cards. They know the
project; a card they corrected is worth more than one you wrote. Put their corrections in the cards.

## 3. Propose, from the cards

Write the proposal to `project/proposal.md` and show it. Each line names the evidence it rests on (a card
section, a scan fact). Propose only what the evidence supports:

- **Stack skills** for each stack the scan found. Name the source and the version to pin for any skill
  that is not Muster's own, and say when you have not verified that it exists.
- **Roles**, role first: `build-<repo>`, `qa-<repo>`, `review`. Only the roles this project needs. Offer
  the plain names as the default and ask once whether the developer wants aliases.
- **Checks per repo**: the lint, type, test and build commands from each card's "Commands" table, exactly
  as the repo defines them. Start from `muster propose <repo>`: it reads the repo's lock files and scripts
  and prints the setup lines and gates, for PHP, JavaScript, Node services and Go modules alike. Compare it with the
  card, show the developer, then `muster propose <repo> --write`. Each one is a gate: `"name"`, `"run"`, and what you can show from the repo:
  - `"level"`: `fast` (lint, types, unit tests: every commit) or `full` (builds, slow suites: before the
    shared branch). `"quick"`: the same check on changed files only, with `{files}` where the paths go.
  - `"timeout"` in seconds, from a timed run, not a guess. `"needs"`: a command that proves the
    precondition (installed packages, a running service), with `"fix"`: the command that meets it.
  - `"where"`: `hosted` for a gate that can only run in the project's hosted checks (a version matrix, a
    browser grid), `both` for one that runs in both. Read the hosted checks' files to fill this in; never
    leave a hosted gate out, and never change the hosted checks.
  - A gate that is already red on the base branch: run `muster check baseline <repo> <gate> --match
    "<pattern for one finding>"` and show the developer the count. A gate that has never passed:
    propose `"pending": true` and let the developer decide. Neither is yours to set quietly.
  Finish with `muster check verify`: it names every gate whose script the repo does not have.
- **Invariants** (`project/invariants.md`): ask the developer for the promises the product must never
  break, and for each find the test that guards it and the paths that trigger it. A promise with no test
  is written down as unguarded, and a task to add the test is proposed. Do not invent promises.
- **Internal paths per repo** (`"internal"` in `project/muster.json`): folders that hold plans, notes or
  decisions and must not ship. `muster scan` warns when the repo's `.distignore` does not cover one.
- **Setup commands per repo** (`"setup"` in `project/muster.json`): the install steps from the card, in
  order, so `muster prepare <repo>` can make a fresh clone ready for its checks and commit hooks.
- **A test environment** (`"env"` in `project/muster.json`). For a WordPress project propose the built-in
  one: `"stack": "wordpress"`, with the WordPress, PHP and database versions written out (take them from
  the plugin header and the repo card; PHP 8.1 or newer, never `latest`), the repos to mount, the
  multisite mode, and the WP-CLI lines to run after install. Run `muster env doctor` and show its output.
  A project with its own way of starting a site gives an `up` and a `down` command in `"env"` and that
  form wins. If neither is possible, say so: browser checks will be reported as not tested.
- **The merge gate** (`"merge_gate"` in `project/muster.json`): `reviewed-pr`, `self-merge-pr` or `direct`.
  Read it from the repos (instruction files, a contributing guide, the hosted checks' triggers, recent
  history) and say what you found, with the source. Do not default a project that commits directly to
  pull requests.
- **The time zone** (`"timezone"`), so every date Muster shows is the developer's local date.
- **The definition of done** (`project/done.md`): about six lines, taken from what the repos already
  demand. Replace the starting lines; do not just keep them.
- **The first decisions** (`project/decisions.md`): rulings the repos state as fixed, each added with
  `muster decision add` and its source, and anything the repos leave open that work will hit, as `open`.
- **The loop** for a task: plan, build, review, and which checks run at each size of task.
- **Content work.** If the project has a blog or documentation, say whether the repo that builds it has
  its own writing skill (the card's "Blog and documentation" section). If it has, that skill stays in
  charge inside the repo. If it has none, propose a blog profile (`project/blog.md`, from the `blog-post`
  skill's template) built from the card.
- **What already exists.** A repo that has its own instruction files, agents or skills keeps them. Say
  what is there and propose only what is missing.
- **Open questions**: everything in the cards' "Not found" lists that the proposal depends on.

## 4. Apply what was approved

Only after the developer approves, and only the lines they approved:

- Roles, aliases and checks go into `project/muster.json`.
- Project rules go into `project/rules.md`.
- A new project skill goes into `project/skills/<name>/SKILL.md`.

Then run `muster update` so every coding tool gets the new skills, and report what it changed.

## Adding to a workspace later

- **A new repo**: add it to `repos` in `project/muster.json`, clone it under `repos/`, run `read-project`
  for that repo, and propose what it needs.
- **A new coding tool**: `muster tool add <tool>`. It writes the instructions, the skills and every role
  for that tool. `muster tool list` shows which are on. Codex reads its role files only in a folder it
  trusts, so say so when Codex is added.
