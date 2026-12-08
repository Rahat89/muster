# Muster

A development harness for day-to-day work on real projects, in one repo or several: a WordPress plugin
with its SaaS backend and website, a Laravel app, a Node service. You give the task. Muster gives your
coding tool the project's facts, the steps, the checks and the gate, and keeps the proof.

It works with **Claude Code, Codex, Gemini (the Antigravity CLI) and Cursor** from one workspace. Start a
task in one tool and finish it in another: a task's state is in files, not in a tool's memory.

**Status: early.** It is used on its author's own projects. No task by anyone else has been run through
it yet. It is tried on macOS only. Expect rough edges, and read [what is not proven](#limits-today).

**New here? Start with the site: [rahat89.github.io/muster](https://rahat89.github.io/muster/)** (a nine-stage starter, the
full guide, and every command).

## What it does

- **One workspace per project, beside the code.** Your repos are cloned under `repos/`. Nothing of Muster's
  has to live inside them.
- **A card per repo.** The stack, the commands and where things live, each fact with its file and line, so
  a coding tool reads one page before opening code.
- **Skills for the work:** plan a task, build it tests first, review it, test it as a user meets it, audit
  it for security. Plain `SKILL.md` folders, the same for every tool.
- **A check set per repo.** The repo's own lint, type, test and build commands, as gates with levels
  (quick, fast, full), measured time limits and a pass recorded per commit.
- **A merge gate.** What stands between a change and the shared branch in this project, and whether the
  task has the pass it needs. Only you merge.
- **A test site per task.** WordPress and Laravel in Docker, a Node app on the machine with its own
  Postgres. Several tasks can run side by side, each with its own checkout, site and database.
- **Secrets and security.** A commit guard and a history scan (gitleaks), pattern rules for PHP and
  JavaScript, and an audit skill that asks for proof with every finding.
- **Two modes.** `setup` brings a full flow to a project that has none. `vigilant` adds no tooling file to
  the repos and finishes work by their own workflow. The skills and the fleet of roles are the same in both.

## Install

Needs PHP 8.1 or newer and git. Optional: gitleaks for the secret guard, Docker for the test sites, Node
for a Node site.

```
git clone https://github.com/Rahat89/muster.git ~/.muster
ln -s ~/.muster/bin/muster /usr/local/bin/muster
muster version
```

## Start a project

```
mkdir ~/Sites/my-project-workspace && cd ~/Sites/my-project-workspace
muster init
```

`muster init` asks for the repo links, clones them, writes the skills, and opens Claude Code or Codex.
The setup happens there, with you: the tool finds each repo's working branch, reads the repos, works out
what the project needs to run, tries each check before saving it, and asks you one question at a time
where the repos do not settle something. A script cannot make those calls; a tool that reads the code
can. No task starts before the setup is done.

After that, a task is one sentence to your coding tool, and the tool runs Muster's commands for you. The
full walk-through, from a new project to a landed change: **[docs/GUIDE.md](docs/GUIDE.md)**.

## Any coding tool

`muster init` sets a workspace up for all four tools unless you name some with `--tool`. `muster tool
list`, `muster tool add <tool>` and `muster tool remove <tool>` change that at any time.

| Tool | Instructions | Skills | Roles (build, review, QA) |
|---|---|---|---|
| Claude Code | `CLAUDE.md`, one line that imports `AGENTS.md` | `.claude/skills` | `.claude/agents/<role>.md` |
| Codex | `AGENTS.md` | `.agents/skills` | `.codex/agents/<role>.toml`, read only in a folder Codex trusts |
| Gemini (Antigravity CLI) | `AGENTS.md` | `.agents/skills` | `.agents/agents/<role>.md` |
| Cursor | `AGENTS.md` | `.agents/skills` | `.cursor/agents/<role>.md` |

Everything else is the `muster` command, which any tool that can run a shell command can use: checks,
gates, runs, test sites, reports. A role can have a model per tool: `muster role add review --model
codex=<model>`.

Proven by a real run: Claude Code, Codex and the Antigravity CLI. Cursor's files follow its documentation
and have not been run.

## The panel

One overview of your work, the same in every tool: the current task with its step and checklist, what
waits on you, check results and whether the gate is open, running test sites, the other open tasks, and
each repo's branch, uncommitted files and open pull requests.

| Where | How you see it |
|---|---|
| Claude Code | Docked beside the chat. `muster init` writes it as a plugin into the workspace; `/muster-panel` opens it again. It also lists the session's agents with their time and tokens. |
| Codex | `muster panel` in a terminal split beside Codex: a live view that redraws every 3 seconds. Codex cannot dock a custom panel. |
| Anything else | The same `muster panel`, or `muster panel --json`, the one source every view reads. |

The coding tool keeps it current with `muster step <slug> "<what is happening now>"`. A stop hook in Claude
Code and in Codex holds a turn once when the step has fallen 8 tool calls behind. Codex runs a workspace's
hooks only after you approve them once inside Codex: type `/hooks`.

## How a task goes

| Step | Command or skill |
|---|---|
| Open a run folder | `muster run <slug> --repo <repo> --size small` |
| Plan, with your decisions | `plan-task` |
| Build, tests first | `build-task` |
| Check | `muster check --task <slug>` |
| Review, by a role that did not write it | `review-task` |
| Test on the task's own site | `muster env up <slug>`, `qa-task` |
| Gate | `muster gate --task <slug>` |
| Close | `muster env down <slug>`, `muster task close <slug>` |

Small tasks run less of this; risky ones never skip the review. `muster help` lists every command.

## Who builds, who reviews

- The session you talk to plans, dispatches and reads results. It builds only trivial changes; a small task
  goes to the build role, on the model you set for it (`muster role add build --repo <repo> --model <id>`),
  so a costly main model is not spent on a few-line fix. `"main_builds": "small"` in `project/muster.json`
  lets the main session build small tasks too.
- The builder never reviews its own work. `muster step <slug> --built-by <role|main>` records who built,
  and `muster gate --task <slug>` stays closed until a review by someone else is filed, and while a report
  says "Fix first".
- These names are declared by the tools, not detected: Muster checks what was recorded.

## Several repos

A change to an API in one repo can break a feature in another that uses it, and the task often names
neither. `muster consumers <slug> search "<endpoint, field, hook or setting>"` looks in every repo of the
project and records what it found; each repo outside the task that uses it gets a verdict with evidence
(not affected, affected, unknown). The gate stays closed until that is done. The search is by name, so it
finds direct use only.

## Checks, not more rules

- **A correction given twice becomes a check.** `muster pattern add <key> "<what>" --kind correction` logs
  it; the second time, the gate closes until a test or gate that fails on it was seen failing and recorded
  (`muster pattern check`), or you dismiss it with a reason.
- **One-way doors.** Merging, a force push, publishing, dropping a database, and what you add under
  `"one_way"` in `project/muster.json`. Before such a command Claude Code asks you, and Codex is blocked
  (once you approved its hooks). `muster doors` lists them; `muster doors test "<command>"` tries one.
- **A feature map.** `project/features.md`: every feature as its user meets it, where it is, and the steps
  that show it works. QA follows it.

## Tasks side by side

`muster work <slug> <repo> --branch <name>` gives a task its own checkout, so two tasks never share a
working tree. Installed packages are cloned from the main checkout when the lock file is the same
(copy-on-write, so the checkout costs almost no disk and needs no install), never linked. Once the task's
branch is merged, `muster task close` removes the checkout; `muster task sweep`, or `"cleanup": "auto"`,
does it for every merged task. Uncommitted work is never removed.

## Journey films

A recorded test run proves a journey works, but nobody can sit through a raw take. `muster video <slug>`
turns the take and its timeline into one film fit to show a teammate or a manager:

- a title card that says what the film shows;
- the recording with a caption on every step, a label for where you are, and a visible pointer;
- waits cut to a moment and marked on screen with how long they were, and nothing else cut;
- side-by-side pictures of what changed, each marked MATCH or DIFFERS;
- an end card: PROVEN or NOT PROVEN, the length of the real run and of the film;
- H.264 at 1920 by 1080 with chapters, so it plays in a browser or a chat tool.

The `record-journey` skill holds the rules for a recording worth cutting (one take, one window, a drawn
pointer, human pacing, no secrets on screen). The uncut take stays beside the film as the proof, and the
report page shows the film first. It needs `ffmpeg` and PHP's GD; without them the film is reported as
not made.

## The principles

- **Proof, not guesses.** Every claim and every finding is backed by a file and line, a command and its
  output, or a measured number.
- **You decide.** Muster proposes cards, checks and roles; you correct and approve. It never merges.
- **Your work is yours.** Everything you write goes in `project/`. `muster update` rewrites only what
  Muster generated.
- **Every repo stands alone.** Removing the workspace leaves the project fully workable.
- **Skills over agents.** Knowledge is in reusable skills. A role is a thin file that names a skill.

## Limits today

- Tried on macOS only.
- `muster init` checks out a repo's default branch; switch to the working branch once by hand.
- `muster self-update` has not been exercised. Update with `git pull` in the Muster folder, then `muster
  update` in each workspace.
- The security pattern rules cover PHP and JavaScript, not Go.
- The built-in Node site's database is Postgres only.
- Cursor support is written from its documentation and not run.
- The panel: Codex's stop hook has not been run live, because Codex wants each hook approved by a person
  first. The docked Claude Code panel is covered by its own tests, not by a recorded session.

## Docs

- [docs/GUIDE.md](docs/GUIDE.md): the workflow, start to finish.
- [docs/ENV.md](docs/ENV.md): the test sites and their settings.
- [docs/PLAN.md](docs/PLAN.md): the plan, with what has been checked and what has not.

## Licence

MIT. See [LICENSE](LICENSE).
