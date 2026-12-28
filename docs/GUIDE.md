# Muster: the workflow guide

How to start on a project with Muster and carry a task from the first line to the shared branch. Every
command here exists; `muster help` lists them all.

## 1. What you get

Muster is a harness for day-to-day development. You tell it the task. It does not decide what is worth
building.

- **One workspace folder per project**, beside the code, never inside it. The project's repos are cloned
  under `repos/`.
- **`project/`** is yours: the repo cards, the rules, the checks, the workflow. `muster update` never
  touches it.
- **`runs/`** holds one folder per task: the brief, logs, review and test reports. It is not committed.
- **`AGENTS.md` and the skills** are generated for your coding tool. `muster update` rewrites them.

## 2. Install, once per machine

Needs PHP 8.1 or newer and git. The secret guard needs gitleaks. The test sites need Docker. A Node site
also needs Node on the machine.

```
git clone <the Muster repo link> ~/.muster
ln -s ~/.muster/bin/muster /usr/local/bin/muster
muster version
```

## 3. Choose the mode

| Mode | Use it when | What Muster does |
|---|---|---|
| `setup` (the default) | The project has little or no tooling of its own | Brings its own flow: brief, task branch, review, test, pull request |
| `vigilant` | The project already has a good workflow, or the repos are not yours to shape | Adds no tooling file to any repo and changes nothing tracked there. The work is the same as in setup mode, done from the workspace, and finished by the repo's own workflow, rules and process |

`muster mode` in a workspace says what the repos already have and which mode it recommends. `muster mode
setup` or `muster mode vigilant` changes it later.

## 4. Start a new project

In a new, empty folder, run one command. `muster init` uses the folder you are in; it does not create one,
and the folder can have any name.

```
mkdir ~/Sites/<project>-workspace && cd ~/Sites/<project>-workspace
muster init
```

This step is small on purpose: it asks for the git link of each repo, clones them, writes the skills for
all four coding tools, and offers to open Claude Code or Codex. It decides nothing about the project.
With flags it asks nothing and opens nothing, for scripts: `muster init --name <project> --repo <git
link> --branch <repo>=<branch> --mode vigilant`.

### Set the project up, in your coding tool

The setup needs judgement, so a coding tool does it with you. If `muster init` did not open one, open
Claude Code, Codex, Gemini or Cursor in the workspace folder and say **"set up this project"**. The
`setup-project` skill works through these steps, asks one question at a time where the repos do not
settle something, and saves nothing it has not tried:

| Step | What it does | Its tool |
|---|---|---|
| Working branch | Lists each repo's branches, reads what the repo says, asks, checks the branch out and records it as the base | `muster setup branches <repo>`, `muster setup branch <repo> <branch>` |
| Reads the project | A card per repo, the overview, the feature map; in vigilant mode the project's own workflow | the `read-project` skill |
| Mode | setup or vigilant, recommended with evidence after the reading | `muster mode` |
| What the project needs | Runtimes, package managers, services its CI starts, tools its scripts call, an env file; installs packages, can start a service in Docker, asks before changing the machine | `muster setup needs`, `muster prepare` |
| Checks | The repo's own lint, type, test and build scripts, each run once before it is saved, with a time limit from the measured run and what it needs | `muster propose <repo>`, `muster check` |
| The fleet | Proposes the roles for this project (a build and a QA role per repo, a QA head, a reviewer, a collector, a researcher), asks which and on which model, writes what each must know about this project (`project/roles/<name>.md`), and proposes the project's own skills | `muster setup fleet`, `muster role add` |
| The rest | Test site, merge gate, definition of done, first decisions, commit guard | |
| Finish | Marks the project as set up; refuses while a repo has no working branch or no card, or a proposed role is neither added nor turned down | `muster setup done` |

- No task starts before the setup is finished. `muster setup status` shows what is missing.
- What a check needs from your machine (a database address, a local key) goes into the workspace's own
  `.env`, which is not committed. Muster hands its variables to every check and never prints a value.
- A problem inside a repo that the setup uncovers is reported to you, with its output. It is not fixed.

### What is left for you

1. Read the cards in `project/cards/` and correct them. Every later task rests on them.
2. Go through what the setup assumed and what it left open (`project/to-confirm.md`, and the panel).
3. In vigilant mode, `muster workflow`: no section should say UNFILLED.

4. `muster practice`: how your project does the steps a skill leaves open. Nothing should say "not settled".

A project is ready when the cards are right and `muster check <repo> --level full` passes.

### Practice: your project's values, not Muster's guesses

A core skill holds the procedure, which is the same for every project. Seven things differ from project to
project, and the skills name no value for them:

| Key | What it settles | Muster's default |
|---|---|---|
| `check_handover` | The check level a builder passes before handing over | `fast` |
| `check_gate_small` | The level a trivial or small task needs before the merge gate | `fast` (larger or risky is always `full`) |
| `push` | Who pushes a task branch: `brief`, `role` or `developer` | `brief` |
| `handoff` | The file that holds the current state | `project/handoff.md` |
| `commit_tests` | Tests committed `first`, or `together` with the code | `first` |
| `commit_format` | The format of a commit message | the repo's own |
| `product_start` | How the product is started for a test | `muster env up <slug>` |

Setup fills them from your repos' own rules, each with the file and line, and asks you for the rest:

```
muster practice                                   # every value, its source, what is not settled
muster practice set check_gate_small full --source "CONTRIBUTING.md:14"
muster practice set commit_tests together --repo api --source "CLAUDE.md:31"
muster practice keep                              # you keep Muster's default for what is still open
```

### Roles that know your project

Muster's role templates hold the procedure. What makes a role strong is what it knows about your repos, and
setup writes that from the repos themselves, into `project/roles/<name>.md` (yours to keep and correct):

```
muster role brief build-api     # the reading brief: what to read, the questions for that kind of role
muster role check               # per role: notes exist, long enough, a source on every line, cited lines still exist
```

`role check` also lists what the notes call "not documented": those are the questions for you. Run it
again after a repo changed a lot; a cited line that moved is reported.

### A fix in one repo must not break another

No single repo's checks see this. For a project with several repos:

```
muster seams init                                  # project/seams.md: what crosses, with the search for each
muster seams                                       # every row has a search and a source that still exists
muster consumers <slug> propose                    # the hooks, stored values, routes and signatures a diff changes
muster consumers <slug> propose --repo api --range v1.4.0..main   # the same for changes already merged
muster hunt before-release --since v1.4.0          # a run folder: every change to triage, the four passes
```

Add `"depends_on": ["api"]` to a repo's entry in `project/muster.json` and `muster check --task` runs its
full check set whenever a task changes `api`; the gate asks for that pass. The `side-effects` skill has the
method, including what no search finds: a value whose meaning changed while its shape stayed.

### Screenshots without writing a script

```
muster kit install                                   # once per workspace: one Node package in runs/kit
muster env up <slug> && muster env login <slug>      # the test site and a test user
muster shot <slug> --width 390 --width 1440 dash=index.php settings=admin.php?page=my-plugin front=/
muster walk <slug> --menu admin.php?page=my-plugin   # every screen under one menu, every tab; submits nothing
```

Each screenshot is saved in the run folder with its HTTP status, title and console errors, and its report
entry is written to `shots/shots.json`. The browser is headless and the script's own: never yours. A clean
walk shows that the screens load, and nothing more.

### The bench, tried once

Before setup is done the test site is started once and stopped, and a headless browser is looked for:

```
muster setup bench run          # site: ok, FAILED or NOT AVAILABLE; browser: the same
muster setup bench              # the state, without starting anything
```

A repo that starts its product its own way gets a part of its own (`start:<repo>`), recorded by whoever
ran the line. What failed or is not available is written into the QA roles' files, so a check that needs
it is reported as not tested, by name, and nobody finds out in the middle of a task.

A value is refused without a source that can be checked: a file and line that exist, a commit, or
`developer`. Each role file carries its repo's values, and `muster gate --task` uses the level, so a role
gets one answer. Do not copy a core skill into `project/skills/` to change one of these: a copy stops
receiving Muster's updates.

**What this project adds to a skill** goes in `project/skills/<name>.add.md`: a rule for one step, the
project's own must-checks, what to read first. `muster update` appends it to that skill for every tool, under
"In this project", where it wins over the text above it. The core skill keeps updating and the file stays
yours. `muster skill list` shows which skills carry one. Replacing a skill whole
(`project/skills/<name>/SKILL.md`) is the last resort, for a procedure that really differs: `muster status`
counts the replaced ones and says how many are behind the core.
`muster read` does the reading alone, in the background and without questions, and leaves a list to
confirm (`muster read status`). Use it to read a project again after it changed a lot.

## 5. A task, start to finish

Tell your coding tool the task. It runs the `run-task` skill; in vigilant mode the `follow-project` skill
adds the repo's own workflow on top.

Both modes have the same core skills and the same fleet of roles:

| You say | Skill | Who does it |
|---|---|---|
| "do this task" | `grill-task` (questions, one at a time), `plan-task`, `run-task` | the session you talk to, then `build-<repo>` |
| a task in several repos, or several tasks | `orchestrate` | the session you talk to, handing parts to the roles |
| "test this", "is this ready" | `qa-lead`, `qa-task` | `qa-head`, then `qa-<repo>` |
| "research X", "should we X or Y" | `research` | `research`, with `collect` gathering facts |
| "X is not working" | `find-bug` | stops at a report page; no fix unless you ask |
| "judge this PR" | `judge-pr` | `review`; the verdict comes to you only |

You do not type the commands below: the tool runs them, because its skills tell it when. They are commands
and not advice so that every tool gets the same result, a record stays on disk, and a gate can refuse.
What you type yourself is short: `muster init` once,
`muster panel` to watch, `muster task list` and `muster task close` now and then, and "merge" in words.

The commands the tool runs:

| Step | What | Command or skill |
|---|---|---|
| 1. Open | A run folder for the task | `muster run <slug> --repo <repo> --size small --type fix` |
| 2. Plan | Scope, facts, your decisions one question at a time, the brief | `plan-task`; the brief is shown as a page with `muster page runs/<run>/brief.md` |
| 3. Build | Tests first and seen failing, then the code, small commits | `muster prepare <repo>`, `build-task` |
| 4. Check | The repo's own lint, types, tests and builds | `muster check --task <slug>` |
| 4b. Hand over | The builder used the change on the running product, saw the new test fail without the code, read its own diff | `muster handover <slug>`; the gate looks for it above a trivial task |
| 5. Review | The diff against the brief, by a role that did not write it | `review-task` |
| 6. Test | The change as a user meets it, on the task's own site | `muster env up <slug>`, `qa-task` |
| 7. Report | One page, the decision first | `muster report <slug>` |
| 8. Gate | Whether the task may go to the shared branch | `muster gate --task <slug>` |
| 9. Close | Stop the site, close the run | `muster env down <slug>`, `muster task close <slug>` |

**Judging someone else's pull request** is a run of its own: `muster run judge-41 --type judge --pr api#41`
makes a test plan in place of a brief. The plan is filled first (each check a must, a should or not
needed), `muster judge ready judge-41` says what still stands before the verdict, and `muster judge verdict`
is refused until nothing does. The checks a project always asks about and the readers it always sends are
`"judge": {"checks": [...], "readers": [...]}` in `project/muster.json`. Several pull requests judged together
share a group (`--type judge-group`, then `--group`) and one overview page: `muster judge group <group>`.

**A task has a budget and an edge.** `muster run` gives it a budget in minutes from its size (20, 45, 150,
240; `"budgets"` in `project/muster.json`, or `--budget`) and takes `--edge "<what is inside it>"`. The panel
and `muster report` show the minutes against the budget and the count of review rounds and fix passes
(`muster round <slug> review|fix`). A fix pass past the limit (`"fix_passes"`, 2) is refused until you said
so. What a reviewer or tester sees outside the edge goes to `muster outside <slug> "<what>"`, or is marked
`"outside": true` in their report: it is listed on the page and does not change the decision.

**For a bug fix**, two more lines before the code: `muster verify <slug> add "<the report>" confirmed
--evidence "<proof>"` records that the report was checked against the code, and `muster verify <slug>
failing "<line>"` records the test seen failing first.

**The report page.** `muster report <slug>` writes one page, `runs/<run>/report.html`, made to be read top
down by someone who did not do the work: the task's title (`--title "<the task in one line>"`, kept once
given), its repos, size and date, the decision with the reason for it in one line, what was found in plain
words (`--plain`), and how many findings were raised, fixed and are open. Below that: what waits on you, the
open findings with the worst first (a line each; one that blocks is open, the others open when pressed), the
lines of the definition of done that are not met, the proof screenshots, what was decided and not fixed, what
was seen outside the task, then every report in full and the run's notes, folded. A screenshot that is
pressed opens large on the page: the arrow keys step to the next and the last, and Esc, the Close button or a
press beside the picture closes it. The page follows the system's light or dark setting and has a switch.
It is one file with its own style and script, so it opens from disk as well as from `muster serve`.
The page server lets that script run and no other, so text that reached a report can never run as one.

**The words of a report.** A finding has a severity: `blocker` and `major` block while open; `minor`, `low`
(a small defect, still to be fixed) and `note` (for the record) do not. It may have a `"kind"`, one short
word such as `bug` or `choice`, which the page shows and `muster report` counts among the open ones. A
finding is closed as `fixed`, `accepted` or `wontfix` with `muster finding`. When a later round writes a
new report file that repeats an earlier finding (the same title and the same file), it is one finding: the
copy in the file written last speaks for it, the earlier copies stay on the page as written and are not
counted. A project that classifies
differently adds its own words in `project/muster.json`, and says for each whether it blocks:

```json
"report": {
  "severities": [{"name": "cosmetic", "blocks": false}],
  "statuses": [{"name": "moved-out", "blocks": false}, {"name": "disputed", "blocks": true}],
  "kinds": ["bug", "possibility", "older", "choice"]
}
```

A closing status that does not block counts like `accepted` (the result is "Ship with notes", and the page
lists it under "Decided, not fixed" with its reason); one that blocks counts like `open`. A built-in word
keeps its meaning: the project's own words need other names.

### What each size runs

| Size | Plan | Check level | Review | Test |
|---|---|---|---|---|
| Trivial | One line | quick while working, fast before the gate | Your own read | Only if a user can see it |
| Small | Short brief | quick while working, fast before the gate | One review that also runs the checks | Only what the two rules below demand |
| Standard | Full brief | full | Separate review | Separate test |
| Large | Full brief, confirmed before building | full | Separate review | Separate test |

Two rules hold at any size: a change a user can see is run in a headless browser with screenshots, and a
new or changed call a client uses is called once for real against production settings. A change in a risky
area (sign-in, permissions, payments, licensing, data changes) always gets the separate review.

## 6. Reading a check run

```
muster check <repo>                  # the fast level
muster check <repo> --level full
muster check --task <slug>           # the level the task's size needs, in each of its repos
muster check status <repo> --level full
```

| Line | Meaning |
|---|---|
| `PASS`, `FAIL` | As they say. The log path is printed under a failure |
| `TIME` | The gate ran past its limit |
| `SETUP` | A precondition is missing. The line under it names the command that fixes it |
| `PEND` | A gate that has never passed on the base branch. Shown, does not fail the run |
| `HOST` | Runs only in the project's hosted checks. Not covered on this machine |

A pass is recorded per commit. It stops counting when the commit changes, when the tree has uncommitted
changes, or when the gate list changes.

### Checks that share nothing

Two full checks side by side must not spoil each other, and a site must not share a database with a suite.

- **A database and a port per run.** A gate that uses `{run_db}` or `{run_port}` gets a name and a free port
  of its own each time it runs (`MUSTER_RUN_DB` and `MUSTER_RUN_PORT` in its environment too). Its
  `"before"` line makes what it needs and its `"after"` line always takes it away:
  `{"name": "suite", "run": "DB_NAME={run_db} composer test", "before": "mysql -e 'create database {run_db}'",
  "after": "mysql -e 'drop database {run_db}'"}`.
- **Shards.** `"shards": 4` runs four copies of the gate side by side with `{shard}` and `{shards}` filled
  in, each with its own database name, and gives one line and one record.
- **A limit.** `"check_limit": 2` in `project/muster.json`: at most two gates at once on this machine, in
  every session; the rest wait and say so.
- **A test that fails at random** is fixed when many runs pass under load:
  `muster check flaky <repo> <gate> --runs 100 --parallel 4`.

### A test server of your own for heavy gates
One laptop that also runs the test sites, the browser checks and the roles is slow at long suites. When
you have a server of your own, the heavy gates can run there and everything else stays here.

```
muster remote init       # writes project/remote-test.example.json, and has your own file ignored by git
muster remote status     # what the server is, what it has, how many runs it holds now
muster remote setup      # prints the packages and the exact install command; installs only with --yes
```

- **Your own, never committed.** Copy the example to `project/remote-test.local.json`, fill in `"host"`
  (`<user>@<server>`, or a host name of your SSH config), set `"enabled": true`. The connection is your
  machine's SSH key. A teammate in the same workspace configures their own or leaves it out.
- **Which gates go.** A gate with `"heavy": true` in `project/muster.json`, and any gate you list as
  `"<repo>/<gate>"` under `"gates"` in your file. The rest stay on this machine.
- **Two-way by default.** `muster check` asks the server first, for at most `"timeout"` seconds. It
  answers: the gate runs there. It does not answer, the checkout has uncommitted changes, or the server is
  at its limit: the gate runs here, and the line says why. No file, or `"enabled": false`, is local as
  before. `--on remote` sends every gate and fails when the server cannot take it; `--on local` keeps
  everything here.
- **What is sent.** One commit, pushed with git, so only what git tracks at that commit: no `.env`, no
  certificate folder, no snapshot. The variables of the workspace's `.env` stay here too. What a suite
  needs on the server (a database name, a port) goes in `"environment"` in your file, with `{slot}` for the
  number of the run's slot, so two runs side by side share nothing. Use throwaway credentials there.
- **On the server.** The run is made as a plain user (root is refused), in a slot folder of its own. The
  repo's setup lines run first, then the gate. The limit is one run per core unless you set
  `"max_parallel_suites"`, and nothing more is started past it. The log comes back to the gate's usual log
  file, the `RESULT` line names the commit and the machine, and the record keeps, per gate, how long it
  took and where it ran.
## 7. The merge gate

`muster gate` prints the project's gate. `muster gate --task <slug>` also says whether each repo has the
pass it needs at its current commit.

| Gate | What it means |
|---|---|
| `reviewed-pr` (default) | One pull request per repo. Only you merge, on your word for that pull request |
| `self-merge-pr` | The pull request is the record. Its author may merge once every check passed and the review has no open blocker |
| `direct` | No pull request. The review is a file in the run folder, and the full check set must pass before the commit lands |
| `project` (vigilant) | The project's own gate, as `project/workflow.md` states it |

### What the gate asks of a task

`muster gate --task <slug>` exits 1 until all of these hold:

| Line | Needed |
|---|---|
| Checks | A pass at the task's commit, at the level its size needs, in each of its repos |
| Fix | For a fix: the report checked against the code, and the test seen failing first |
| Connected repos | In a project with several repos, above trivial: what the change alters was searched for in every repo (`muster consumers <slug> search "<name>"`), and each repo outside the task that uses it has a verdict with evidence. An affected repo joins the task; an unknown one is your call |
| Corrections | No correction given twice is left without a check (`muster pattern suggest` shows which) |
| Review | Above trivial: who built is recorded (`muster step <slug> --built-by <role|main>`), and a review report exists from someone else. At any size: no report says "Fix first" |

The session you talk to builds only trivial tasks; `muster run <slug>` prints who builds. Set
`"main_builds": "small"` in `project/muster.json` to let it build small ones.

## 8. Test sites

One site per task, on its own port, removed when the task is tested.

```
muster env up <slug> --dry-run   # the plan, every secret hidden
muster env up <slug>
muster env list
muster env logs <slug>
muster env exec <slug> -- <command>
muster env down <slug>
muster env down --all
```

| Stack | Where it runs | Database |
|---|---|---|
| WordPress | Docker, PHP 8.1 and newer side by side, multisite when asked | In Docker |
| Laravel | Docker, served with the app's own `artisan serve` | In Docker |
| Node | On the machine, with the installed Node | The task's own Postgres container |

The settings, with examples: [ENV.md](ENV.md).

### The standing bench

`muster bench up --from <snapshot>` starts one test site that belongs to the workspace, not to a task, so a
builder, a reviewer or a tester who needs a running product does not build one from nothing. `muster bench
reset` brings it back to the snapshot in seconds, `muster bench status` says what it is and what it cannot
do (`"env": {"bench": {"cannot": ["send real mail"]}}`), so nobody reports as tested what the bench could
not show. Every `muster env` command works on it with the slug `bench`.

## 9. Several tasks at once

Give each task its own checkout, so two tasks never share a working tree:

```
muster work <slug> <repo> --branch <name>   # a git worktree inside the run folder
muster env up <slug>                        # its own site and database
muster check --task <slug>                  # the gates, in that checkout
muster task close <slug>                    # after the merge: removes the checkout too
```

- **Small checkouts.** Where the task's lock file is the same as the main checkout's, `muster work` clones
  `node_modules` and `vendor` from it (copy-on-write: near zero time and disk, and the task's own), and
  no install is needed. Where the lock file differs it tells you to install. Measured on a Node project
  with 219 MB of packages: the clone took 4 seconds and 33 MB of disk, a plain copy 16 seconds and 257 MB.
- **Cleanup after the merge.** `muster task list` and the panel mark a task whose branch is in the base
  branch. `muster task close <slug>` removes its checkouts that are clean and merged; `muster task sweep`
  does that for every such task. `"cleanup": "auto"` in `project/muster.json` runs the sweep whenever a
  task starts or the list is shown. Branches are never removed.
- A pull request merged by squashing is not seen as merged, because its commits are not in the base
  branch: close that task with `muster task close <slug> --remove-work`.

A worktree with uncommitted work is never removed for you. A suite that is sensitive to timing can fail
when two full runs share the machine: run the failing file again alone before reading it as real.

## 10. Any coding tool, and switching in the middle

One workspace serves Claude Code, Codex, Gemini (the Antigravity CLI) and Cursor.

| Tool | Instructions | Skills | Roles |
|---|---|---|---|
| Claude Code | `CLAUDE.md`, one line that imports `AGENTS.md` | `.claude/skills` | `.claude/agents/<role>.md` |
| Codex | `AGENTS.md` | `.agents/skills` | `.codex/agents/<role>.toml` |
| Gemini | `AGENTS.md` | `.agents/skills` | `.agents/agents/<role>.md` |
| Cursor | `AGENTS.md` | `.agents/skills` | `.cursor/agents/<role>.md` |

```
muster tool list
muster tool add codex
muster tool remove cursor
muster role add review --model <claude model> --model codex=<codex model>
```

- **What a role starts with.** A Claude Code agent file with no `tools:` line gets every tool of the
  session, every connected MCP server included, and that start is read again on each step the role takes.
  So a build or QA role is written with `Bash, Read, Edit, Write, Grep, Glob, Skill` unless you say
  otherwise: `muster role add build --repo api --tools "Bash, Read, Edit, Write, Grep, Glob, mcp__tracker__*"`
  sets its list, `--tools all` gives it everything. The list is kept in `project/muster.json` (`"tools"`
  in the role), so `muster update` keeps it. Gemini gets the list in its own names; Codex and Cursor have
  no tool list in a role file. The first `muster update` after this version shows the new line in each
  build and QA role before it applies it.

- **Switching tools in a task.** A task's state is its run folder: the brief, `run.json`, the reports, the
  pass records. Open the other tool in the workspace and say "continue <slug>". It reads the run folder
  and `muster check status`, and goes on.
- **Codex and trust.** Codex reads `.codex/agents` only in a folder it trusts. Answer its trust question
  on first open, or run `codex exec --trust` in the workspace once. Untrusted, it ignores the role files
  and says nothing.
- **A model name belongs to one tool.** `--model <name>` is Claude Code's; `--model codex=<name>` is
  Codex's. Gemini's role files carry no model: choose it for the session.
- **Keep `AGENTS.md` short.** Every tool loads it whole in every session. `muster status` shows its size
  and warns past 200 lines or 32 KB.

## 11. The panel

What you look at instead of asking "where are we": `muster panel`.

| Block | What it shows |
|---|---|
| Current task | Its type and size, the tool working on it, the step and how long ago it was recorded, the checklist |
| Waiting on you | What a tool recorded as needing your word, and every open decision |
| Checks | Per repo of the task: the commit, the best pass there, and whether the gate is open |
| Test sites | Each recorded site with its address |
| Other tasks | One line each, with the tool that recorded its last step. Tasks marked `--done` and not closed yet are counted in one line, not listed |
| Repos | Branch, uncommitted files, ahead or behind the base branch as last fetched, open pull requests (asked every 10 minutes at most) |

- **Claude Code:** the panel is docked beside the chat as soon as you open the workspace. `/muster-panel`
  opens it again after you close it. It shows the task of its own session: a session that has not started
  or touched a task says "no task in this session yet" and lists the others, so two sessions in one
  workspace never show each other's task as their own. It loads every 30 seconds and at once after a
  `muster` command in the session, never two loads at a time; when a load fails it keeps the last answer
  and says since when it was not refreshed.
- **Several sessions at once:** a polled load (`--session`, or the live terminal view) reuses the repo
  lines another load read in the last 10 seconds (`"panel": {"share_seconds": <n>}` in
  `project/muster.json`; 0 turns it off), so open sessions share one piece of work. `--fresh` reads
  everything again. `panel --json` says which other tasks are merged only with `--merged`; the terminal
  view always does.
- **Codex:** keep `muster panel` running in a split next to it. `--task <slug>` pins it to one task;
  otherwise it follows the task whose step was written last.
- **Kept current by the tool:** `muster step <slug> "<what is happening now>"`, with `--item` for the
  checklist, `--at <n>` for the item in work, `--waiting "<line>"` for what needs you, `--done` at the end.
  The workspace instructions tell every tool to do this.
- **When the tool forgets:** a stop hook holds its turn once after 8 tool calls with no new step (set
  `"panel": {"stale_calls": <n>}` in `project/muster.json` to change that). `muster update` writes the hooks
  into `.claude/settings.json` and `.codex/hooks.json`, beside your own. In Codex, approve them once with
  `/hooks`; until then Codex skips them and says nothing.
- **A repo whose work branch is not the remote's default:** add `"base": "dev"` to its entry in
  `project/muster.json`, so ahead and behind are counted against that branch.

## 12. Vigilant mode, in short

- No tracked file in a repo changes because of Muster. A command that did so exits 3 with `VIGILANT`.
- The project's instruction files and rules win over Muster's. `muster context --repo <repo>` names what
  to read, in order, with the gates and the merge gate.
- Muster adds no branch, pull request or review round the project does not use, and leaves no sign of
  itself in a commit or a pull request.
- The review still happens before each commit, as a file in the run folder.

## 13. Keeping it healthy

| When | Command |
|---|---|
| After updating Muster | `muster update` in each workspace (`--check` shows what would change) |
| Before you trust an update | `muster update --diff` shows each file's change and writes nothing. For a file you edited by hand it shows how yours differs from the core's copy |
| A generated file is yours now (the panel, a role file) | `muster keep <path or pattern>`: no update writes it again, not even with `--force`. `muster keep` lists them |
| You want one file from an update, not all | `muster update <path>` |
| You do not want one of Muster's hooks | `"hooks": {"claude": {"stop": false}}` in `project/muster.json` (`pre`, `tool`, `stop`; `false` for a whole tool). Update takes it out and never writes it back. `muster doors` says when the hook that stops a one-way door is off |
| `muster update` says BEHIND for a skill | Your `project/skills/<name>` replaces a core skill that changed. Compare the two, take over what applies, then `muster skill compared <name>` |
| A repo changed a lot | "update the card for <repo>", then `muster scan` |
| Before a release, or on a schedule | `muster secrets scan`, `muster audit leads <repo>`, `muster audit deps <repo>` |
| The same job done a third time | `muster pattern add <key> "<what was done>"`, then `muster pattern suggest` |
| A ruling that must not be re-asked | `muster decision add "<ruling>" --status locked` |
| You corrected the tool on how this project works | `muster rule add "<the rule>" --for all\|role:<name>\|skill:<name>\|repo:<name> --source "developer, <date>"`. One sentence, one home (`project/rules.json`), written only into what that reader loads: the role's file, the skill, or the Muster block of `AGENTS.md` for `all`. Not into a tool's own memory, which no other tool or role sees |
| A run is finished | `muster session close <slug>`: one row in `lessons/numbers.md`, counted from the run folder. It says when a lesson is due |
| Something went wrong on a run | `muster lesson add <slug> "<a few words>"`, filled from the run folder. `muster lesson list --unread`, then read them with your tool and record the reading: `muster lesson read <file> --changed "<what, or nothing>" --rule <id>` |
| Did a rule help | `muster rule confirm <id> --task <slug> yes\|no` on the tasks after it. `muster rule check` names a rule two later tasks did not confirm; `muster rule merge <id> <id> --into "<one rule>"` folds two into one |
| Your coding tool remembers things about the project | `muster memory review`: each entry of Claude Code's own memory for this workspace, beside the rule that covers it or the command that records it where every tool and role reads it. It changes nothing |
| The rules have grown | `muster rule check`: a reader whose rules pass the limit, two rules that say nearly the same, a path that is gone, a rule also written out by hand in `project/rules.md` or `AGENTS.md`. `muster rule retire <id> --reason "<why>"` takes one out and keeps the reason |
| You corrected the tool on the same thing again | The tool logs it (`--kind correction`); the second time it must write a check that fails on it |
| An action that must never run without you | Add it under `"one_way"` in `project/muster.json`; `muster doors` lists them |
| A feature that is a journey needs showing | "record the journey" (the `record-journey` skill), then `muster video <slug>`; the film is `runs/<run>/video/film.mp4` and on the report page |
| What is still open | `muster task list`, `muster env list`, `muster started list` (what runs still have on this machine) |
| A session is ending | Say "clean up" (the `cleanup` skill): the tool removes what that session started (test sites, checkouts of merged tasks, what `muster started list` shows) and nothing of another session, keeps and names whatever would lose work, and says the state. "Clean old leftovers" is the request for the whole workspace, and it asks you once with one list |
| Run folders pile up | `muster cleanup` says what it would remove (closed, older than 7 days) and what it keeps (work on no remote, something still running); `--yes` does it |
| A task saw something it did not do | `muster outside <slug> "<what>"` during the task, `muster backlog import <slug>` after; `muster backlog list` |
| A reviewer reported something everyone knew | `muster known add "<what>" --kind decided\|settled\|not-a-bug --source "<where>"`. The skills run `muster known check` before a candidate becomes a finding |

## 14. Limits today

- Tried on macOS only.
- The remote test server is covered by tests against a stand-in for `ssh` that runs the command on this
  machine. It has not carried a real suite on a real server yet. It does not combine with `--php`, a gate's
  `"needs"` is not asked on the server, and it does not clear old commits from the server's copy of a repo.
- `muster init` checks out the default branch, not the working branch.
- `muster mode` judges a project by file names only. Read its recommendation, then decide.
- `muster self-update` has not been exercised. Update with `git pull` in the Muster folder.
- The security pattern scan has rules for PHP and JavaScript, not Go.
- Cursor's files follow its documentation and have not been run. Claude Code, Codex and the Antigravity
  CLI have each run a real task.
