---
name: cleanup
description: Clean up at the end of a session by removing what this session started and nothing of any other session (test sites, checkouts of merged tasks, containers and databases started by hand, background programs, scratch files, finished agents), keeping and naming whatever would lose work, then saying the state in a few lines. Use when the developer says "cleanup", "clean up", "clean up your mess", "close this session", and when a task has landed or was stopped. A session that died is cleaned only when the developer names it. Old leftovers of other sessions are a separate request ("clean old leftovers") and need the developer's yes for the list.
---

# Clean up a session

A session that ends leaves things behind: a test site, a checkout, a container it started for a test
suite, a background program, scratch files. The next session does not know whose they are, so nobody takes
them down, and they hold disk space, ports and memory until the machine is full.

**The clean-up is this session's, whole and only.** Remove everything this session started, in every task
it worked on. Never remove, stop or ask about what another session started. Where the project's own rules
(`project/rules.md`) differ from this skill, the project's rule wins.

`muster cleanup` is a different thing: it removes old run folders, and belongs to "Old leftovers" below.

## 1. List what this session started

Muster keeps things by task, so start from the tasks. Everything, before removing anything:

- **Tasks.** The slugs this session created (`muster run`) or worked on. Never a task it only read about,
  and never one that another session has since taken over. Where the coding tool names its session,
  `muster panel --once --session <id>` shows the task the session is on.
- **What each task has on this machine.** `muster started list <slug>`: what was recorded with
  `muster started add` (a process, a container, an image, a database), and the checkouts and sites Muster
  started for the run.
- **Sites.** `muster env list`, the rows of its own slugs. A row marked as another workspace's is never
  touched.
- **What it started and did not record.** A container, a database or a process started by hand for a task:
  record it now (`muster started add <slug> <kind> "<name or id>"`), so the list is whole.
- **Programs.** Background commands and agents it started that still run.
- **Scratch files.** What it wrote outside the run folders: its own scratch folder, temporary files.

Write the list down before step 2: a thing that is not on it is not removed.

## 2. Remove what loses nothing, through the command that started it

| Thing | How | When |
|---|---|---|
| A task's test site | `muster env down <slug>` | Always. A later check starts it again |
| A container, database, image or process recorded for a task | Stop or remove that one thing by its name or id, then `muster started remove <slug> <kind> <id>` | Always, unless the developer asked to keep it |
| A task whose branches are all merged | `muster task close <slug>`: its sites stop, its clean and merged checkouts go, the run is marked closed | On the developer's yes, asked once for all such tasks. Without asking where the project set `"cleanup": "auto"` |
| A checkout of an open pull request, clean and pushed | Kept and named, with its size | Removed only on the developer's word: `muster work <slug> <repo> --remove`. The branch stays |
| A background program it started | Stop it by its id, only when the same command still runs under that id | Always |
| A finished agent still listed | Stop it | Always |
| Scratch files | Delete its own. Leave what a running agent is using | Always |

Never a raw `docker rm`, `docker volume rm` or `rm -rf` on a site or a checkout Muster made: `muster env
down` removes the container, its volume, its database and the entry in `run.json` together, and a checkout
deleted by hand leaves git with a worktree that is gone.

`muster task list` marks the tasks whose branch is merged. Read the lines `muster task close` prints: a
checkout it kept has uncommitted changes or a branch that is not merged, and you say so.

## 3. Ask only where something would be lost

One question for each thing, all in one turn, with what each answer loses:

- A checkout with uncommitted files, or with commits that are on no remote: keep it, or do what the
  developer says with the work (commit, push, drop). Muster's commands refuse to remove uncommitted work.
  Never work around that refusal.
- A task whose branches are merged and that is still open: close it or leave it. No question where the
  project set `"cleanup": "auto"`.
- Something that carries one of this session's slugs but that it has no record of starting.
- A removal that failed: say the command's own line.

Where none of these exists, there is no question at all.

## 4. What must last leaves the run folder

A run folder is not committed, and `muster cleanup` removes a closed one once it is past the retention (7
days, or `"retention_days"` in `project/muster.json`). Before the session ends:

- What a task saw outside its edge and did not do goes to the backlog, which is committed with the
  workspace: `muster backlog import <slug>`, or `muster backlog add "<what>" --from <slug>` for one thing.
  Write each entry so it stands without the run folder.
- The state of each task goes in the file the project's practice names (`handoff`; `muster practice`): what
  is done, what is next, which branches and pull requests exist. A new session must be able to go on from
  that file alone.

## 5. Say the state

A few lines to the developer: what was removed, what was kept and why (with sizes), what is still running
and until when, what went to the backlog, the address of the state file or the report page (`muster link
<path>`), and the free disk space now.

## What a session's clean-up never touches

- **Another session's things,** also when they look dead. Listing them is fine. Removing them is a separate
  request.
- **The machine.** Never a prune across the machine (`docker system prune`, `docker volume prune` and the
  like). A prune picks what no container uses at that moment, not what this session made
  ([docker volume prune](https://docs.docker.com/reference/cli/docker/volume/prune/)), so it takes what
  other sessions and other projects on the machine still need.
- **What the workspace shares:** the standing test site (`muster bench`), the page server (`muster serve`),
  the database the test sites share, saved snapshots of a test site, the main clones under
  `repos/`, anything outside the workspace. `muster env down --all` removes every site of the workspace, so
  it is never part of a session's clean-up. Say in the state which of the shared things are running.
- **Branches and remotes.** A clean-up pushes nothing, merges nothing and deletes no branch.

## A session that died

Only when the developer names it, by its task. List what `muster started list <slug>` and `muster env
list` show for its tasks, show that one list, and after one yes remove it the same way as in step 2.

## Old leftovers are a separate request

"Clean old leftovers" is for the whole workspace, so it is not part of a session's clean-up. Make one list,
with sizes where they can be measured, and ask once:

- `muster task list`: the open tasks, with the merged ones marked. `muster task sweep` closes every task
  that is merged and clean.
- `muster started list`: what every run still has on this machine.
- `muster env list`: every test site, with its state and its age.
- `muster cleanup`: the run folders that can go, and the ones it keeps and why. `muster cleanup --yes`
  removes them.

Removing another session's thing needs the developer's yes for that list. Things of other workspaces and
other projects on the machine are never part of it.
