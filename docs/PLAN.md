# Muster: the plan

Status: plan and empty structure only. Nothing below is built yet unless a line says so.

## What Muster is

Muster is a top-level development harness for PHP projects that live in one repo or in several: a WordPress
plugin with a SaaS backend and a website, a free plugin with its Pro plugin, or a solo PHP or Laravel
project. JavaScript and TypeScript are supported in full, because every one of those projects has a JS side.
Node services come next.

It gathers a project's context in one place (what each repo is, how they talk to each other, how the product
is tested and released) and gives the developer a set of reusable skills to plan, build, review and check
work across those repos.

## Who it is for

A developer who knows the project and is willing to shape the setup. Muster proposes; the developer decides.
Rules and loops are curated by the developer, not generated and left alone. In exchange the developer gets
flexibility and everything in one place.

It is not a tool for running code without understanding it, and it is not a general bag of agents and
skills for any stack.

## Principles

These are the rules the harness is built to hold. Each gets its own page in `docs/` as it is written.

1. **Proof, not guesses.** Every claim is backed by something that can be checked: a file and line, a
   command and its output, a measured number. An unverified value is marked as unverified, never filled in.
2. **Skills over agents.** Knowledge lives in skills. Agents are thin roles that set a model and isolate
   context. A new project needs new skills and cards, not new agents.
3. **Tools detect, models judge.** Secrets, known-bad patterns and dependency problems are found by
   deterministic tools. A model reads, weighs and proves.
4. **Tests first.** Feature tests from the plan before the code, unit tests while coding, a browser check
   after.
5. **Small tasks stay small.** Size lowers ceremony. It never removes the checks that follow what a change
   touches.
6. **State lives on disk.** Briefs, reports and decisions are files, so nothing depends on a conversation
   surviving, and a second model can read the same files.
7. **Every repo stands alone.** Nothing committed to a project repo depends on Muster being installed.

## The three layers

| Layer | Where it lives | Who edits it |
|---|---|---|
| **Core** | This repo, installed as a Claude Code plugin | The Muster maintainers. Users never edit it. |
| **Project workspace** | The user's own private repo, created by setup | The project's developers |
| **Repos** | Each project repo, with its own instruction files | The project's developers |

A user does not fork Muster to use it. They install the plugin, run setup in an empty folder, and own only
the project workspace. A fork is for someone who wants to change the principles themselves.

### Core (this repo)

```
.claude-plugin/     plugin manifest and marketplace file
skills/             core skills (setup, read-project, plan, build, review, security audit, ...)
templates/agents/   role templates; nothing is prebuilt
templates/stacks/   per-stack skills, rules and checks (wordpress, laravel, php, js; node later)
hooks/              session hooks and the commit guard
bin/                the `muster` command
security/           scanner settings, rule sets, the fixture project with planted vulnerabilities
docs/               principles and this plan
```

### Project workspace (created by setup)

Holds the repo manifest, one card per repo, the project's instruction file, the project's own skills and
rules, the check commands per repo, the pattern log, and run folders for reports. The exact file names are
decided in milestone 1.

A solo project has one repo. Whether its workspace is a separate folder or a folder inside that repo is an
open decision (see "Open decisions").

## Setup

1. Install the plugin.
2. Run setup in an empty folder. It asks for the repo links, then the website, blog and documentation links.
3. `read-project` reads the repos and the links and writes one card per repo: what it is, its stack, its
   commands, where things live, what it exchanges with the other repos.
4. Setup proposes what the project needs: the stack skills to install, the roles to create, the check
   commands, and a plan, build, review loop. Anything it could not read is left blank and listed, not
   guessed.
5. The developer corrects and approves. Only then are files written.

Setup copies as little as possible into the workspace and records which template version each file came
from, so a later upgrade can show what changed in the core.

## Skills

Skills are the main unit. They sit at four levels: core, stack, project and repo.

- **Stack skills** are installed by what `read-project` finds: WordPress, Laravel, plain PHP, JS and
  TypeScript. Third-party skills are referenced at a pinned version, never copied in.
- **Customising a core skill.** A project skill with the same name does not replace a plugin skill: both
  load, because plugin skills are namespaced. So each core skill reads a project rules file for its own
  job when one exists, and project values (branch names, tracker, check commands) come from project
  config, not from the core's text.
- **The pattern log.** A session cannot remember what it did last week, so repeated work is written to a
  log on disk. When the same pattern has been logged a set number of times, Muster suggests turning it into
  a skill. The developer approves each one.
- **Usage and retirement.** Every skill's description is loaded in every session, so each skill has a usage
  count and unused ones are proposed for removal.
- **Promotion.** A project skill that proves itself in a second project is offered to this repo as a pull
  request and moves to the stack level.

## Agents

- Nothing is prebuilt. Agents are created from role templates during setup, and only the roles a project
  needs: a plugin-only project gets no backend agent.
- Names are role first: `qa-plugin`, `build-backend`, `review`. This is the fixed name used in files and
  briefs.
- Each agent may have an alias. Setup offers the plain names as the default and, optionally, a themed set
  or the developer's own names. The alias is a display name kept in project config next to the plain name.
  Agent files have no alias field of their own.

## More than one model

A role is defined by its brief and its report format, not by a vendor. Project config says which tool runs
each role, for example build on Claude Code and review on Codex.

- Models communicate through files in the run folder: a brief goes in, a report in a fixed format comes
  out. Every exchange can be read and checked afterwards. There is no live chat between agents.
- The number of review rounds between two models is capped.
- Shared instructions live in `AGENTS.md`; the Claude Code instruction file points to it.
- Claude Code is the orchestrator in the first version. Codex is a worker that is called.
- The model log records the vendor, model, effort, tokens and outcome of each run, so the choice of model
  per kind of work is made from numbers.

## Security

Four layers, on every change:

1. **Secrets never reach git.** A pinned existing scanner runs as a pre-commit hook inside each repo (it
   must work without Muster), as a Muster hook that refuses an agent's commit or push, and as a watcher
   over every repo's new commits and full history. The host's push protection is the backstop.
2. **Deterministic rules for PHP and JS.** Coding standard security rules, taint analysis, pattern rules
   and dependency audits, run with the fast checks.
3. **Audit skills per stack.** Checklists a model follows for WordPress, Laravel and JS.
4. **An independent second opinion.** A security pass by a different model family on high-risk areas
   (payments, sign-in, licensing, data changes, privileged actions).

Rules that go with them:

- A finding counts only with proof: a reproduction or a failing test.
- The quality of the audit is a measured number. A fixture project with planted, known vulnerabilities is
  kept in `security/`, and each model and skill is scored against it.
- Findings stay private until fixed: a report file, never a public pull request or issue.
- The harness is itself a target. Hooks run code, third-party skills are someone else's text, and
  `read-project` reads web pages. Everything installed is pinned and reviewed, and text read from a repo or
  a website is treated as data, never as instructions.

No tool can promise a product with no security risk. What Muster can show is the detection rate on the
fixture and that each change passed the four layers.

## Distribution and updates

- This repo is its own plugin marketplace. A user adds it and installs the plugin from it.
- Updates of a third-party plugin are manual unless the user turns auto-update on.
- The plugin manifest carries no fixed version during development, so each commit is a new version.
  A fixed version string keeps every user on their cached copy until the string changes.
- The plugin ships a `bin/` folder, so it installs in Claude Code only.

## Facts checked

Checked on 2026-11-29 against the official documentation. Claude Code pages are under
`https://code.claude.com/docs/en/`; Codex pages are under `https://learn.chatgpt.com/docs/`.

| Fact | Source |
|---|---|
| A plugin can contain skills, agents, hooks, MCP settings and a `bin/` folder; the manifest is `.claude-plugin/plugin.json` | `plugins/manifest-reference.md` |
| Files in a plugin's `bin/` are on the path for the Bash tool while the plugin is enabled | `plugins/manifest-reference.md` |
| A plugin with a top-level `bin/` is not installed on claude.ai or Cowork | `plugins/host-marketplace.md` |
| Plugin skills and agents are namespaced as `plugin:name`; a project skill of the same name loads beside it | `skills.md`, `plugins/manifest-reference.md` |
| Agent files have `name` and `description` and no alias or display-name field | `sub-agents.md` (first 100,000 characters read) |
| A plugin hook can run at session start and before a tool call, and can refuse a Bash call | `hooks.md` (first 100,000 characters read) |
| The marketplace file is `.claude-plugin/marketplace.json`; auto-update is off by default for third-party marketplaces | `plugins/create-marketplace.md`, `plugins/host-marketplace.md` |
| Codex reads `AGENTS.md` from the project root down to the current folder | `agent-configuration/agents-md` |
| Codex loads skills in the `SKILL.md` format from `.agents/skills` | `build-skills` |
| Codex has a non-interactive mode that can write its final message to a file and hold it to a JSON schema | `non-interactive-mode` |

## Not verified yet

- The Codex flag names came from a summarised page. Check them against the installed tool before the
  runner is written.
- Which official or widely used skills exist for WordPress and Laravel, and at which versions.
- Which secret scanner and which PHP and JS rule sets to pin.
- The split between two project shapes is proven on one project only. The free plus Pro plugin shape and
  the solo project shape are designs until a real project runs on them.

## Open decisions

1. Solo project: is the workspace a separate folder, or a folder inside the one repo?
2. The file names and format of the project config and the pattern log.
3. How many logged repeats trigger a skill suggestion.
4. How the workspace reaches Codex with the same skills (a link to one skills folder, or two copies).
5. When this repo becomes public.

## Milestones

Each one ends with something run on a real project, not with files written.

| # | What | Done when |
|---|---|---|
| 0 | This plan, the structure, the plugin manifest | The manifest passes the plugin validator and the repo exists |
| 1 | `setup` and `read-project`, the project config, the repo cards | The first test project is set up from its repo links and its cards are correct on a developer's read |
| 2 | The loop: plan, build and review skills, role templates with aliases, the checks runner, the report format | One real task on the first test project goes from brief to reviewed pull request |
| 3 | Security: the commit guard, the secrets watcher, PHP and JS rules, audit skills, the fixture | A planted secret is refused at commit, and the audit has a measured score on the fixture |
| 4 | The pattern log, skill suggestion, usage counts | A repeated pattern on the test project produces one approved skill |
| 5 | The Codex runner for review and audit | One real diff is reviewed by Codex into the report format and the fixes are made from that file |
| 6 | The Node template, a second project shape, the upgrade command | A second project is set up, and a core update reaches the first without losing its changes |

The repo goes public after the first version has been read through by its owner.
