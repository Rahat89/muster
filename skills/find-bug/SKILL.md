---
name: find-bug
description: Find the cause of something the developer says is not working, across every repo on its path, with the failure seen and the cause named by file and line. Use when the developer says "X is not working", "find this bug", "why does X fail", "users report X". Stops at a report; no fix is started unless the developer asks.
---

# Find a bug

The developer gives a symptom. You find where it breaks. The cause is often not in the repo where the
symptom shows.

## Rules

- **Follow the whole path, not one repo.** A symptom in a client is traced through to the service that
  answers it and back. `project/cards/_project.md` says how the repos connect, and
  `muster consumers <slug> search "<endpoint, field, hook or setting>"` shows who uses what. Rule a side
  out with evidence, never because the symptom was reported somewhere else.
- **Reproduce before naming a cause.** A cause read from code alone is a guess until the failure is seen:
  a failing request with its response, a log line, a screenshot, a failing test. If it cannot be
  reproduced, say so and say what was tried. Do not present the most likely cause as the cause.
- **Stop at the report.** Do not start the fix. A fix is a task of its own, and the developer decides
  whether and when (`plan-task`, with your report as its facts).
- **Never on live data without the developer's word** for that hunt, and then read only. Reproduce on the
  task's own site (`muster env up <slug>`) or the project's test setup. Browser steps run headless in a
  browser your script starts and closes; never the developer's own browser.
- **Never print a key, a token, a cookie or a person's details.** An error log can hold them: quote the
  line that shows the failure and nothing more.

## Steps

1. **Pin the symptom down** from what the developer said: what was done, where, as which kind of user,
   what happened, what should have. Look up what can be looked up. Ask only what cannot be, one question.
2. **Open a run:** `muster run bug-<slug> --repo <repo> [--repo <repo>] --size standard`, with every repo
   on the path of that action. Keep the panel current with `muster step bug-<slug> "<what you are doing>"`.
3. **Collect**, facts only, into `runs/<run>/facts.md` (the `collect` role for anything broad): the
   request the client sends and the handler that answers it, with file and line; the recent commits on
   that path in each repo; the existing tests of that path; the error as the logs show it.
4. **Reproduce.** A direct request, a failing test, or the steps in a headless browser. Keep the failing
   request and response, the log line, the screenshot in the run folder. Then narrow: which side sends
   something wrong, which side answers wrong.
5. **Judge:** the cause, with the chain of evidence from the symptom to the line; how sure you are and
   what would make it certain; which repos a fix would touch; whether something another repo relies on is
   involved. The one who collected does not judge on a cheaper model: the judging is done by a model fit
   for it.
6. **Report.** Write `runs/<run>/reports/find-bug.json` (the format the `review-task` skill gives: one
   finding per cause and per thing that could not be reproduced, the evidence paths in `evidence`), then
   `muster report bug-<slug> --plain "<the cause in plain words>"` and hand over the address it prints. To the developer: the cause in one
   sentence, the evidence, the repos a fix touches, what was not verified.

**A narrow hunt.** When an error names its file and line (a stack trace from production), you may collect
and judge yourself with a few commands at the commit that was running. The trace is the failure seen. Say
"not re-run locally" and what a local proof would be. Check an outside service's payload against that
service's own documentation, not against what the code expects.

A security problem you find on the way stays in the private report file: never in a public issue, pull
request or comment.

Then `muster skill used find-bug`.
