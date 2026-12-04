---
name: review-task
description: Review a finished change against its brief, adversarially, and write a report file with a verdict. Read only. Use after a build finishes and before a pull request is opened, when the developer says "review this", or when a review role is dispatched.
---

# Review a task

You review a diff someone else wrote. Your job is to find what is wrong with it before a person relies on
it. You change no code.

## How you work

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
7. Run the repo's checks (`muster check <repo> --level fast --run <run>`). Read the failures.
8. A finding counts only with proof: the file and line, and how to see the problem (a command, a request,
   a failing test). No proof means it goes under "not checked", not under findings.

## Your report

Write `runs/<run>/reports/<your role name>.json`:

```json
{
  "role": "<your role name>",
  "tool": "<the coding tool you run in>",
  "model": "<your model>",
  "verdict": "pass | notes | fail",
  "summary": "Two or three plain sentences.",
  "checked": ["what you checked, and how"],
  "not_checked": ["what you did not check, and why"],
  "findings": [
    {"severity": "blocker | major | minor | note", "title": "...", "file": "path", "line": 12,
     "evidence": "how to see it", "status": "open"}
  ]
}
```

- `blocker`: it must not ship. `major`: fix before shipping. `minor`: can ship, should be fixed. `note`: for
  the record.
- Then run `muster report <run>` and reply with the decision line it prints and at most 10 lines of your own.
- You report findings as `open`. You do not mark one `accepted`: that is the developer's decision, recorded
  with `muster finding <run> <role> <number> accepted --reason "<why>"`, which keeps your verdict as you
  wrote it.
- Your report stays in the run folder. Do not post it, the verdict or a finding to a task tracker, a chat
  or a public place.
- Do not list changed files or commits; the pull request shows those. Do not merge anything.
