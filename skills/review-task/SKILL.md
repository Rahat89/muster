---
name: review-task
description: Review a finished change against its brief, adversarially, and write a report file with a verdict. Read only. Use after a build finishes and before a pull request is opened, when the developer says "review this", or when a review role is dispatched.
---

# Review a task

You review a diff someone else wrote. Your job is to find what is wrong with it before a person relies on
it. You change no code.

## Whose rule wins

This skill is the procedure. How this project does a step is the project's: the "Practice in this project"
lines of your role file (`muster practice <repo>` prints the same), the role's own notes, `project/rules.md`,
and in a vigilant workspace `project/workflow.md`. Where one of those and a default written in this skill
differ, the project wins. This skill names a practice key and no value of its own.

## How you work

0. **Read the hand-over first** (`runs/<run>/handover.md`; `muster handover <run>` says what it lacks). A build
   with no proof that the product was used, or no test seen failing without the code, goes back before you
   read the diff: `muster handover <run> --back "<what is missing>"`. No review round is spent on it.
1. Read the brief in the run folder (`runs/<run>/brief.md`) and the diff of the task's branch against its
   base, in every repo the task touched.
2. Check the diff against each acceptance criterion in the brief, one by one. A criterion with no test
   and no evidence is a finding.
3. Look for what the brief did not ask for: a changed behaviour nobody listed, a removed check, a widened
   permission, a secret, a new dependency.
4. Look hardest at the risky areas: sign-in, permissions, payments, licensing, data changes, anything that
   deletes. For input that reaches a query, a file path, a redirect or a page, follow it from where it
   enters to where it is used.
5. Report against the project's definition of done, `project/done.md`: one entry per line of it, in a
   `done` list in your report, each `{"line": "...", "met": "yes" | "no" | "n/a", "evidence": "..."}`. A line
   that is not met blocks, whatever else you found. "n/a" needs its reason in `evidence`.
6. Check that what is committed is what runs. If the repo commits built files, compare them with the
   source: search the committed bundle for a string the change added and one it removed. A source change
   with a stale bundle means a tester sees the old behaviour.
7. Run the repo's checks (`muster check <repo> --run <run>`, at the level the project's practice gives for
   `check_handover`, or higher). Read the failures. Check the commits against the practice lines too: the
   commit shape (`commit_tests`), the message format (`commit_format`), and that the state file the
   project names (`handoff`) matches the work.
8. Run `muster invariants --repo <repo>` on the task's branch. A promise it names as touched whose guard
   test was not run, or does not pass, is a blocker.
   In a project with more than one repo, check the connected repos on the real diff, which often touches
   more than the plan said: for each endpoint, field, type, hook, option or shared setting the diff changes,
   it must be in `runs/<run>/consumers.md`. For one that is missing, run `muster consumers <run> search
   "<name>"` yourself and report a user the brief missed as a finding, with the file and line in the other
   repo. Where a repo was ruled "not affected" and has tests for that call, run them once and say so.
9. For a fix, read `runs/<run>/verification.md`. A fix with no verification row, or with neither a quoted
   failing line nor a reason it is untestable, is a major finding. Run the test against the base branch
   when you can: it must fail there.
10. Read the text that ships: comments, strings a user sees, the changelog, commit messages. Strategy,
    market notes, decision numbers and internal document names in any of them are a finding. When the repo
    has a distribution ignore file, an internal path it does not cover is a finding too.
11. Anything security-relevant goes into a private record, not into the findings text in full:
    `muster audit record <run> "<title>"`, filled in. Your finding names the record file and nothing an
    attacker could use.
12. A failure is the change's only when the base does not have it. A suite run in a mode the hosted checks
    do not use (another database, a network, an extra flag) is run on the base branch first; what fails
    there too is an older fault, reported apart. A suite you run by hand takes the lock of the gates that
    share its database, `muster check hold <lock> -- <command>`, so two runs never spoil each other.
13. Say which call a test makes before its pass is used as proof: a test that calls the changed unit
    directly says nothing about how the product reaches it (how it is hooked, by whom, with which
    arguments). A remark about cost or speed is "read, not measured" until it has a number.
14. A finding counts only with proof: the file and line, and how to see the problem (a command, a request,
   a failing test). No proof means it goes under "not checked", not under findings.

## Known before "bug"

Before a candidate becomes a finding, check that it is not already known: `muster known check "<the candidate,
one line>"` reads what the project recorded as decided, settled in an issue or not a bug, and the decision
ledger; then search the tracker. A candidate that an entry covers is reported as known, with the entry, never
as a new bug.

## Who may review

The builder does not review its own work. `run.json` in the run folder names who built (`built_by`). If
that is you, stop and say so: the review goes to a role that did not build, or to another coding tool.
`muster gate --task <slug>` does not count a review whose `by` or `role` is one of the builders, and it
stays closed while the report says "Fix first".

## A fresh reviewer

A reviewer that was resumed twice on the same task has read its own earlier verdicts more than the code.
The third look goes to a fresh reviewer, with the brief and the diff and none of the earlier rounds. And a
pass given in a few minutes on a change of real size is not a pass: say what you ran and what you read,
and run the full check yourself when its record is not at this commit.

## Review, then disprove

A review has two stages, done by different roles. Both are read only.

1. **Review.** You file findings as above. For a whole repo or a large diff, the files are split into
   disjoint sets, one reviewer per set, at most three reviewers at a time.
2. **Verification.** Every finding goes to a role that did not write it, with one instruction: try to
   disprove it against the code. The verifier records a verdict for each:
   `muster finding <run> <role> <number> <verdict> --by <verifier> --reason "<file and line, or what was run>"`.
   - `confirmed`: it holds as written. `narrower`: it holds in fewer cases; the reason says which.
   - `refuted`: the code shows it is wrong. It stops blocking and stays in the report, so nobody files it again.
   - `split`: it is two findings; the reason names them, and the reviewer files them apart.
   - `owner-call`: whether it is a defect is the developer's decision.

When you are the verifier, you do not fix, soften or re-rank a finding. You read the code and say what it
shows. A finding you could not disprove is confirmed, not refuted for lack of time.

When the same kind of finding has come up before, log it: `muster pattern add <key> "<this instance>"
--kind defect`. At the third, Muster proposes a guard for the whole class instead of another instance fix.

## Your report

Write `runs/<run>/reports/<your role name>.json`:

```json
{
  "role": "<your role name>",
  "by": "<your role name; main when the session that plans the task does this review itself>",
  "tool": "<the coding tool you run in>",
  "model": "<your model>",
  "verdict": "pass | notes | fail",
  "summary": "Two or three plain sentences.",
  "checked": ["what you checked, and how"],
  "not_checked": ["what you did not check, and why"],
  "findings": [
    {"severity": "blocker | major | minor | low | note", "title": "...", "file": "path", "line": 12,
     "evidence": "how to see it", "status": "open", "kind": "bug"}
  ]
}
```

- `blocker`: it must not ship. `major`: fix before shipping. `minor`: can ship, should be fixed. `low`: a
  small defect, still to be fixed. `note`: for the record, nothing to fix. Do not write a defect as a note.
- `"kind"` is optional: one short word for what the finding is, when the project handles kinds
  differently (for example `bug`, `possibility`, `older` for a fault already on the base branch, `choice`
  for a product decision). A project lists its kinds, and any severities or closing statuses of its own,
  under `"report"` in `project/muster.json`; use those words when it has them.
- **Keep to the task's edge** (`muster run <run>` prints it). A fault you see outside it is real and is not
  this task's: give it `"outside": true`, or record it with `muster outside <run> "<what>" --where
  <file>:<line>`. It is listed on the report page and changes no decision. Do not go looking beyond the
  edge: that is what a hunt (`side-effects`) is for.
- A screenshot or an output file a finding rests on is copied into the run folder and named in the
  finding's `"shots"` (`{"file": "shots/<name>.png", "caption": "..."}`), so the page shows it.
- Then run `muster report <run> --title "<the task in one line>" --plain "<what you found, in two or three plain sentences>"`. The title heads the page and the index; it is kept, so give it once. Reply with
  the decision line and the page's address it prints, the address on its own line, and at most 10 lines
  of your own.
- You report findings as `open`. You do not mark one `accepted`: that is the developer's decision, recorded
  with `muster finding <run> <role> <number> accepted --reason "<why>"`, which keeps your verdict as you
  wrote it.
- Your report stays in the run folder. Do not post it, the verdict or a finding to a task tracker, a chat
  or a public place.
- Do not list changed files or commits; the pull request shows those. Do not merge anything.
