# Muster: the plan

Status: milestone 1 is built (the `muster` command with `init`, `update`, `scan`, `self-update`, and the
`setup` and `read-project` skills), and so are the `blog-post` skill and milestone 2 (the `role`, `check`,
`run` and `report` commands, the role templates, and the `plan-task`, `build-task`, `review-task`,
`qa-task` and `run-task` skills). Milestone 2 has run on fixtures only, not yet on a real task.
Milestone 3 is built too (the `secrets` and `audit` commands, the rule set, the fixture and the
`security-audit` skill); what was measured is under "Security: what was measured". Milestone 7, the built-in test environment, is built for WordPress
(`docs/ENV.md`), with a mail catcher, a project's own Dockerfile and a first Laravel recipe. Milestone 4
is built (the `pattern` and `skill` commands and the `suggest-skill` skill), tested on fixtures; no real
pattern has reached its threshold yet, which is its condition for done. Milestones 5 and 6 are not built.

## What Muster is

Muster is a top-level development harness for PHP projects that live in one repo or in several: a WordPress
plugin with a SaaS backend and a website, a free plugin with its Pro plugin, or a solo PHP or Laravel
project. JavaScript and TypeScript are supported in full, because every one of those projects has a JS side.
Node services come next.

It is for someone who manages many parts of a product at once: the code in its repos, the website, the
blog and the documentation. Muster gathers all of it in one workspace (what each repo is, how they talk to
each other, how the product is tested and released, what the public pages say) and gives the developer a
set of reusable skills to plan, build, review and check work across them.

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

## How it is used: install once, init per project

Muster is not a plugin for one coding tool, and the developer does not work inside a copy of this repo.
It follows the installer model used by the spec and method tools: an installed tool, an `init` that writes
the files each coding tool needs into the project, and an update command that leaves the developer's own
folder alone.

1. **Install the core once per machine**, outside any project: this repo is cloned into a home folder and
   the `muster` command is put on the path. The developer never edits it, so `muster self-update` is a
   plain pull with nothing to conflict.
2. **Run `muster init` in a new folder for the project.** That folder is the project's workspace. Init asks
   for the repo links, then the website, blog and documentation links, and which coding tools the project
   uses.
3. **Work from the workspace.** The project's repos are cloned under `repos/`.
4. **Run `muster update` in the workspace after a core update.** It rewrites only what Muster generated.

### This repo: the core

```
bin/muster          the command: init, update, self-update, checks, links
skills/             core skills (read-project, plan, build, review, security audit, ...)
templates/workspace the files init writes into a new workspace
templates/agents/   role templates; nothing is prebuilt
templates/stacks/   per-stack skills, rules and checks (wordpress, laravel, php, js; node later)
hooks/              the commit guard and the adapters for each coding tool
security/           scanner settings, rule sets, the fixture project with planted vulnerabilities
docs/               principles and this plan
```

### A workspace: what init creates

```
AGENTS.md           the shared instruction file. A marked block is Muster's; the rest is the developer's.
CLAUDE.md           points to AGENTS.md (written only when the project uses Claude Code)
project/            owned by the developer. Init fills it in; update never touches it.
                    The repo manifest, one card per repo, the links to the website, blog and docs,
                    the project's rules and skills, the check commands, roles and aliases, the pattern log.
.claude/ .agents/   generated per coding tool: the core skills at the installed version, plus the
                    project's own. Marked as generated; update rewrites them.
muster.lock         the Muster version this workspace was generated from
repos/              clones of the project's repos (not committed)
runs/               reports and run folders (not committed)
```

Generated files are real files committed in the workspace, not links into the home folder. A teammate or a
second machine can open the workspace and work before installing Muster; they need Muster only to run
`init` or `update`.

The exact file names inside `project/` are decided in milestone 1.

A solo project is the same shape with one repo under `repos/`.

## Setup (`muster init`)

1. Install Muster (above).
2. Run `muster init` in a new folder. It asks for the repo links, then the website, blog and documentation
   links.
3. `read-project` reads the repos and the links and writes one card per repo: what it is, its stack, its
   commands, where things live, what it exchanges with the other repos.
4. Setup proposes what the project needs: the stack skills to install, the roles to create, the check
   commands, and a plan, build, review loop. Anything it could not read is left blank and listed, not
   guessed.
5. The developer corrects and approves. Only then are files written.

Setup writes only into `project/`. A file made from a template records which template version it came
from, so a later update can show what changed in the template.

## Skills

Skills are the main unit. They sit at four levels: core, stack, project and repo.

- **Stack skills** are installed by what `read-project` finds: WordPress, Laravel, plain PHP, JS and
  TypeScript. Third-party skills are referenced at a pinned version, never copied in.
- **Customising a core skill.** A skill in `project/skills` with the same name as a core skill replaces
  it: `muster update` generates the project's copy under that name, not the core's. Project values (branch names, tracker, check
  commands) come from project config, not from the core's text, so most projects never need to replace a
  skill.
- **The pattern log.** A session cannot remember what it did last week, so repeated work is written to a
  log on disk. When the same pattern has been logged a set number of times, Muster suggests turning it into
  a skill. The developer approves each one.
- **Content skills, not only code.** The website, the blog and the documentation are part of the project.
  Blog writing follows search rules (SEO) and the rules for being quoted by AI answer engines (GEO), so
  the content stack carries skills for both, and `read-project` records where a blog entry lives and what
  one looks like. The core has a `blog-post` skill with a post checker; what differs per project (paths,
  front matter, voice, where claims are checked) lives in `project/blog.md`. A repo that has its own blog
  skill keeps it, and that one wins inside the repo. Third-party blog skills have not been looked at.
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
- A role template is tool-neutral text. Setup writes it out in the format of each coding tool the project
  uses.

## More than one model

A role is defined by its brief and its report format, not by a vendor. Project config says which tool runs
each role, for example build on Claude Code and review on Codex.

- Models communicate through files in the run folder: a brief goes in, a report in a fixed format comes
  out. Every exchange can be read and checked afterwards. There is no live chat between agents.
- The number of review rounds between two models is capped.
- Shared instructions live in `AGENTS.md`; a tool with its own instruction file points to it.
- The first version is built and tested with Claude Code as the orchestrator and Codex as a worker that
  is called. Nothing in the core may make that the only possible arrangement.
- The model log records the vendor, model, effort, tokens and outcome of each run, so the choice of model
  per kind of work is made from numbers.

## Security

Four layers, on every change:

1. **Secrets never reach git.** A pinned existing scanner runs as a git pre-commit hook inside each repo
   and in the workspace (a git hook stops any coding tool and any person, and it must work without
   Muster), and as a watcher over every repo's new commits and full history. The host's push protection
   is the backstop.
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

## The first real task: what it showed

On 2026-11-30 two issues of the first test project's plugin went through the loop. One turned out to be
already shipped; the other became a reviewed pull request. That run is what proves milestone 2, and it
showed five gaps, each now closed in the core:

| Gap | What happened | What closes it |
|---|---|---|
| An issue that was already shipped | It took a full fact-collecting run to find that the feature had been released weeks earlier | `plan-task` starts by looking for the work in the history, the changelog and the code |
| Built files the repo commits | The repo commits its bundle and ignores its lock files; a rebuild pulled in a different library version, and a half-done build was the review's one serious finding | The brief has a "Built files" section, `scan` reports committed and ignored lock files, the card has "Build output", and `build-task` and `review-task` say what to do |
| An accepted finding | The owner accepted a finding, and the only way to change the decision was to edit the reviewer's verdict by hand | `muster finding ... accepted --reason`, and the decision follows the findings; the page lists accepted findings apart |
| No test site | The rule that a visible change gets a browser screenshot could not be met | `muster env up|down` runs the project's own environment commands; with none configured the check is reported as not tested, by name |
| Repo setup | The commit hook failed until dependencies were installed, and no skill said to install them | `"setup"` per repo and `muster prepare <repo>` |

Also added: a timeout per check, so one hung command cannot stall a task.

When the gaps were closed, Muster did not provide a test site itself: `env` only ran what a project
configured. The design for a built-in one is `docs/ENV.md` (milestone 7), and it
was built next, ahead of milestones 4 to 6, because a visible change cannot be proven without it. With it,
the browser check that was missing on the first real task was run on a site Muster started.

## Security: what was measured

Measured on 2026-11-30. The fixture is `security/fixture/acme-notes`: a small WordPress plugin with 15
planted vulnerabilities and two files of safe look-alike code. The answers are in
`security/fixture/expected.json`.

| What | Result | How |
|---|---|---|
| Commit guard | A commit that adds a secret is refused, the file is named, the value is not printed | `tests/run.php`, with a token-shaped string built at run time |
| History scan | A secret committed and then deleted is still found | `tests/run.php` |
| Pattern rules | 13 of the 13 planted items they are meant to find; 0 leads on the safe files; 1 lead on a line that is not planted | `muster audit score` |
| Audit skill, one blind run | 15 of 15 planted items found, 0 findings on the safe files, 0 findings that were not planted | One model run (Claude Opus) given only the skill and a copy of the fixture without the answer file; scored by hand against `expected.json` |
| Pattern rules on the harder fixture | 3 of the 3 planted items they are meant to find, 0 leads on safe code. The other 9 of its 12 have no line a pattern can match. | `muster audit score` |
| Audit skill on the harder fixture, one blind run | All 12 planted problems identified, none invented, no safe code reported. Ten as findings; the upload and the file download as notes, because the fixture then never created the nonce those two handlers check. That was a flaw in the fixture and is fixed; the run has not been repeated on the fixed fixture. | One model run (Claude Opus), same conditions; scored by hand against `security/fixture-hard/expected.json` |

What these numbers do not show:

- The rules were written with the fixture in view. 13 of 13 shows that they work, not how many real
  problems they would find in other code.
- Each audit score is one run of one model. It is not a rate, and two fixtures are not a benchmark. The
  first fixture's planted functions are mostly not called from anywhere, which the audit noticed and
  graded as notes. The harder fixture (`security/fixture-hard/acme-desk`) has reachable problems spread
  over several files and safe look-alike code beside them.
- On the first real project the rules gave 96 leads in product code across three repos, and the history
  scan gave 16 matches in test files, docs and an example file. None of those has been judged yet.
- The dependency audit has been run only on a folder with no lock file.
- The second opinion from a different model family waits for milestone 5.

## Distribution and updates

- Muster is distributed as this git repo. The first version installs by cloning it into a home folder.
  A package installer can come later; the package name `muster` on npm is taken, so it would need another
  name.
- `muster self-update` updates the core. `muster update`, run in a workspace, regenerates the generated
  files from the new core and shows what changed before applying it. `project/` is never part of an update.
- Releases are tags. `muster.lock` in a workspace records the version it was generated from.
- A generated file that the developer edited by hand is reported by the update and not overwritten without
  their word. The supported way to change behaviour is `project/`.
- Plugin manifests for Claude Code and Codex can be added to this repo later as a second way to get the
  core skills. They do not replace init: a plugin cannot create a workspace.

## Facts checked

Checked on 2026-11-29 against the official documentation. Claude Code pages are under
`https://code.claude.com/docs/en/`; Codex pages are under `https://learn.chatgpt.com/docs/`.

| Fact | Source |
|---|---|
| Claude Code agent files have `name` and `description` and no alias or display-name field | `sub-agents.md` (first 100,000 characters read) |
| Claude Code loads project skills from `.claude/skills/<name>/SKILL.md` | `skills.md` |
| Codex reads `AGENTS.md` from the project root down to the current folder | `agent-configuration/agents-md` |
| Codex loads skills in the `SKILL.md` format from `.agents/skills`, and follows linked skill folders | `build-skills` |
| Codex has a non-interactive mode that can write its final message to a file and hold it to a JSON schema | `non-interactive-mode` |

## Not verified yet

- How other public harnesses install and update was read from their READMEs on 2026-11-29. None of the
  seven checked uses a clone as the workspace; three use an installer with an update command and a user
  folder that updates leave alone. The details of two of them are on external sites and were not read.
- The Codex flag names came from a summarised page. Check them against the installed tool before the
  runner is written.
- Which official or widely used skills exist for WordPress and Laravel, and at which versions.
- Which secret scanner and which PHP and JS rule sets to pin.
- The split between two project shapes is proven on one project only. The free plus Pro plugin shape and
  the solo project shape are designs until a real project runs on them.

## Open decisions

1. The file names and format of the project config and the pattern log.
2. How many logged repeats trigger a skill suggestion.
3. Which coding tools get an adapter in the first version besides Claude Code and Codex.
4. When this repo becomes public.

## Milestones

Each one ends with something run on a real project, not with files written.

| # | What | Done when |
|---|---|---|
| 0 | This plan and the structure | The repo exists |
| 1 | The `muster` command with `init`, the `read-project` skill, the project config, the repo cards | The first test project is set up from its repo links and its cards are correct on a developer's read |
| 2 | The loop: plan, build and review skills, role templates with aliases, the checks runner, the report format | One real task on the first test project goes from brief to reviewed pull request |
| 3 | Security: the commit guard, the secrets watcher, PHP and JS rules, audit skills, the fixture | A planted secret is refused at commit, and the audit has a measured score on the fixture |
| 4 | The pattern log, skill suggestion, usage counts | A repeated pattern on the test project produces one approved skill |
| 5 | The Codex runner for review and audit | One real diff is reviewed by Codex into the report format and the fixes are made from that file |
| 6 | The Node template, a second project shape, `muster update` and `self-update` | A second project is set up, and a core update reaches the first without touching `project/` |
| 7 | A built-in test environment: a light WordPress site per task from official images, with multisite and PHP 8.1 and newer side by side; design in `docs/ENV.md` | The browser check that could not be run on the first real task is run on a site Muster started, and `env down --all` leaves nothing behind |

Built after these milestones, outside their numbering (the guide, `docs/GUIDE.md`, describes each):

| What | Done when it was |
|---|---|
| One workspace for Claude Code, Codex, Gemini and Cursor, with a role file in each tool's own form | A real small fix was carried through Muster in Claude Code, in Codex and in the Antigravity CLI, and Codex finished a task the Antigravity CLI started. Cursor was not run. |
| The built-in Node site, a checkout per task, a Postgres server per task | Two tasks ran their tests side by side on a real Node project |
| The panel: `muster panel`, `muster step`, stop hooks, the plugin docked in Claude Code | A real Claude Code session was held by the stop hook and recorded its step; a real Codex session recorded its step from the instructions alone. Codex's stop hook was not run live. |
| The planning session delegates; the gate needs a review by someone who did not build | Covered by the tests only; no real session yet |
| Connected repos, corrections that become checks, one-way doors, the feature map | Tests; the door hook stopped a stand-in command in a real Claude Code session |
| Journey films (`muster video`, the `record-journey` skill) | A real headless recording of a demo page was cut into a film and its frames looked at |
| Packages cloned into a task's checkout; cleanup once merged | Measured on a real Node project's packages: 33 MB and 4.3 s against 257 MB and 16.3 s for a plain copy |
| The `cleanup` skill: a session removes what it started and nothing of another session | Tests only, on the skill's text and its place in a workspace. No real session has followed it yet |
| The report page made to be read (the decision and why first, open findings as a list, a screenshot viewer) | Built from the report files of two real runs, copied to a scratch workspace, and driven in a headless browser: a screenshot opens large, the arrow key steps, Esc and Close return to the page, nothing overflows at 1280 or 390 px. No developer has read it on a live task yet |
| The documentation site in `docs/`, served by GitHub Pages | The three pages answer on the public address |
| `muster read`: a coding tool reads the project in the background | A real reading by Claude Code in a scratch workspace: 49 seconds, two cards, 11 open points, the repo untouched |
| A test server per developer for heavy gates (`muster remote`, `muster check --on`) | Tests only, against a stand-in for `ssh` that runs the command on the same machine. No real server yet: the timings in the issue that asked for it are still estimates |
| Setup inside the coding tool (`setup-project`), with `muster init` cut down to cloning | The terminal wizard that came first saved checks nobody had judged, on a real project. A real unattended run of the skill in Claude Code on a scratch Node project then chose the branch from the readme, started the Postgres the tests need, ran each check before saving it, and the full check passed |

Of the open decisions above: 3 is settled (all four tools by default) and 4 is done (the repo is public).
