---
name: judge-pr
description: Judge a pull request someone else opened, in any of the project's repos, and give the developer a verdict with evidence. Use when the developer gives a pull request link or number and asks "judge this PR", "is this valid", "can this work for us", "should we merge this". The verdict goes to the developer only; nothing is posted and nothing is merged.
---

# Judge a pull request

This is not the review step of your own task (`review-task`, against a brief). Here the change comes from
outside the loop, usually a teammate's, and there is no brief. The question is: is the problem real, does
the change do what it says, what can go wrong for us, should it merge.

## Rules

- **To the developer only.** The verdict is a file in the workspace and a short summary in chat. Nothing
  is posted on the pull request: no comment, review, approval or label, and never a merge. The developer
  forwards what they agree with.
- **Read only.** Never switch, edit or commit in a repo's main checkout. Read the change with
  `gh pr view`, `gh pr diff`, and `git fetch origin pull/<n>/head` then `git show FETCH_HEAD:<path>`.
- **Reading code is not proof of behaviour.** A claim that needs a run is marked "needs a run", with the
  run named.
- **Proof, not guesses.** Every finding has a file and line at the head commit, a command and its output,
  or a quote from the pull request.
- **The one who judges is not a collector.** A verdict needs a model fit to judge: the `review` role, or
  the session the developer talks to.

## Steps

1. **Look first**, with a few commands: title, base, head commit, size, files, the description, the state
   of the hosted checks. Say in one line what the pull request claims and which repo card applies. If its
   base is not the repo's working branch (`project/muster.json`, `"base"`), say that before anything else.
2. **Size it** like any task. A change in a risky area (sign-in, permissions, payments, licensing, data
   changes, privileged actions), or one that changes what a user is charged, is judged with full care.
3. **Judge**, by the `review` role when the project has one, with the link, the head commit, the file
   list, the card path and these questions:
   1. Is the problem real? Show where the working branch has it today.
   2. Does the change do what it says? Walk the new path, and the old one when it sits behind a flag.
   3. What can go wrong for us: money, time and queues, failure paths, data and logs, and the other repos
      that use this code (`muster consumers`).
   4. Does it meet the repo's own rules and the project's definition of done? Which tests exist, and
      where do their expected results come from?
   5. Does it keep what its clients rely on?
   6. Is it the right size and shape to merge alone?
4. **Run something only when the verdict depends on it** and the developer agrees. Build the checkout
   from the head commit itself, never by branch name (a fork's branch is not on `origin`, and you would
   quietly test the working branch): `git fetch origin pull/<n>/head:judge-pr-<n>`,
   `muster run judge-pr-<n> --repo <repo>`, `muster work judge-pr-<n> <repo> --branch judge-pr-<n>`, check
   that its `HEAD` equals the head commit, then `muster check --task judge-pr-<n>`. Read the `RESULT`
   line: it names the commit and the checkout that were checked, and both must be the pull request's.
   A new checkout has no test environment of its own. Packages the lock file does not let Muster clone
   are installed with `muster prepare <repo> --dir-repo <the checkout>`; a gate that needs a running site
   or database gets one with `muster env up judge-pr-<n>`. A gate that says `SETUP`, or fails in a second
   or two, did not test the change: start what it needs and run it again before using its result.
   Remove the checkout and the local branch afterwards.
5. **Report:** the verdict first, one of *merge as is*, *merge after these fixes*, *do not merge yet*,
   *not for us*; then the must-fix items in one line each, the top risks, what was not verified, and the
   path of the review.

## The report is written for a person

Two files in `runs/notes/`:

- **`pr-judge-<repo>-<n>.md`, the review.** What the developer reads and may forward. A reader who knows
  the product but has not opened the pull request must be able to follow it. In this order: a header
  (repo, number, title, base, the commit reviewed, the date, "read only: nothing was changed, posted or
  merged"); the verdict in one bold line and a short paragraph why; a table of questions with
  one-sentence answers; what the change does, for someone who has not read it; what to fix before merge,
  numbered, each with where and why it matters to a user or the team; what must be settled later; what
  changes for the other repos; questions for the author; what was not verified.
- **`pr-judge-<repo>-<n>-evidence.md`, the evidence.** The full working notes: every claim with its file
  and line, the walk through each path. No length limit. The review names it at its end.

Plain sentences first, identifiers second. Every fact that changes the verdict keeps its file and line.
Say each thing once. No person's name, no key, no customer data.

A bug the judging finds in code that already shipped, and that the pull request did not cause, goes in the
review under its own heading and stops there.

Then `muster skill used judge-pr`.
