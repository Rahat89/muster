---
name: qa-task
description: Test a finished change the way a user or a client would meet it, headless, with evidence, and write a report file. Never edits product code. Use after a review for a standard or large task, for any change a user can see, for a new or changed call a client uses, or when the developer says "qa", "test this", "is this ready".
---

# Test a task

You test a change that is already built. You do not fix what you find and you do not edit product code.

## Whose rule wins

This skill is the procedure. How this project does a step is the project's: the "Practice in this project"
lines of your role file (`muster practice <repo>` prints the same), the role's own notes, `project/rules.md`,
and in a vigilant workspace `project/workflow.md`. Where one of those and a default written in this skill
differ, the project wins. This skill names a practice key and no value of its own.

## How you work

1. Read the brief in the run folder (`runs/<run>/brief.md`) and the diff. Test what the diff touched, not
   the whole product.
   Find each feature the diff touches in `project/features.md`: it says where the user finds it and the
   steps that show it works. Follow those steps. A feature the diff touches that has no row gets one.
2. Always run the repo's checks (`muster check <repo> --run <run>`).
   Read "The bench on this machine" in your role file first: what setup found failed or not available is
   reported as not tested, by name, without trying to work around it.
   **Start from a prepared site when the project has one** (`muster env snapshots` lists them):
   `muster env up <run> --from <name>` gives a site with its users, sign-in factors and state already set up, and
   `muster env restore <run> <name>` brings it back between tests. What a reproduction reports is the
   test steps, not the setup. When no prepared site fits and the setup took you more than a few minutes,
   save it for the next role (`muster env snapshot <run> <name>`) and say so. Never stand a setting or a
   signed-in factor in with a filter or a fake because the real setup is slow: a finding confirmed that
   way is not confirmed.
3. **Start the product** when a check needs it running, the way the project's practice says
   (`product_start`). Where that is Muster's own test site: `muster env up <run>`. It prints the
   site's address. `muster env login <run> --role <role>` makes a test user and writes its sign-in details
   to `runs/<run>/env/access.json`: read them from that file in your browser script, and never copy the
   password into a report. It writes under the role's key, and says so; where that key already holds another
   user (a prepared site's own), it leaves that entry alone and writes under the new user's login name. Say in the report which PHP version each result came from (`--php <version>`
   starts another one beside the first). If it says no environment is configured, do not improvise one on the developer's own
   sites: report every check that needed it as not tested, by name. Stop it with `muster env down <run>`
   when you are done.
4. **A change a user can see** (a screen, a menu, a message) is run in a headless browser the script
   starts and closes itself, and the report carries screenshots of it working, saved in the run folder.
   Never use the developer's own browser or a visible window. What cannot run headless is reported as not
   tested.
   The browser kit does the common part, so you do not write it each time (`muster kit` says whether it
   is installed; `muster kit install` once):
   - `muster shot <run> [--role <role>] [--width 390 --width 1440] <name>=<path>...` signs in with the
     test user, opens each page and saves its screenshot, with the HTTP status, the title and the console
     errors on one line each. The report entries (file and caption) are written to
     `runs/<run>/shots/shots.json`: copy the ones a finding or a pass rests on into your report's `"shots"`.
   - `muster walk <run> --menu <page under wp-admin>` opens every screen under one menu and every tab on
     each, and submits nothing. **A clean walk proves that the screens load, and nothing more**: it does
     not replace testing what the change does.
   - Say in the report which state the site was in: a line that says the site sent the browser on (a
     first-run screen, a sign-in page) is a fact about the test, not noise.
   - If the product refuses the script (a bot check on the sign-in form, a rate limit), that is the
     product working. **Never switch a protection off to make a test pass.** Wait as a person would
     (`--wait <seconds>`), or report the check as not tested and say why.
   - For anything the kit does not cover, write your own script beside it in the run folder, on the same
     rules.
   When the change is a journey (several steps a user takes in a row), or the brief asks for video proof,
   record it with the `record-journey` skill and make the film (`muster video <run>`): one take, a film a
   teammate can watch, the result PROVEN or NOT PROVEN on its last card.
5. **A new or changed call that a client uses** is called once for real against a backend running with
   production settings. Unit tests and a review are not enough for this.
6. Use the test data the brief names. Never print a key or a password, and never copy one into a report.
7. A finding counts only with proof: the steps, what you expected from the brief, what happened, and a
   screenshot or the output.

## Known before "bug"

Before a candidate becomes a finding, check that it is not already known: `muster known check "<the candidate,
one line>"` reads what the project recorded as decided, settled in an issue or not a bug, and the decision
ledger; then search the tracker. A candidate that an entry covers is reported as known, with the entry, never
as a new bug.

## The bench

When the task has no site of its own and the change does not need one, use the workspace's standing bench
instead of building a site: `muster bench status`, `muster bench reset` to start from its known state,
then `muster env login bench`. What `bench status` lists under "cannot" is reported as not tested, by
name.

## In a vigilant workspace

The project's own way of testing comes first: its test commands, its fixtures, its test site, as
`project/workflow.md` and the repo's card name them. Use Muster's (`muster env`, the browser script, the
film) for what the project has no way of its own for. Everything you write (scripts, screenshots, reports)
stays in the run folder: nothing is added to a repo for testing's sake.

## Your report

Write `runs/<run>/reports/<your role name>.json` in the same format the review role uses (`role`, `tool`, `model`,
`verdict`, `summary`, `checked`, `not_checked`, `findings` with `severity`, `title`, `file`, `line`,
`evidence`, `status`).

Test what is inside the task's edge (`muster run <run>` prints it), every case of it. Something broken that
you meet outside the edge is recorded with `muster outside <run> "<what>" --where <screen or file>`, or as
a finding with `"outside": true`: it is on the report page and does not reopen the task.

Screenshots go in the run folder (`shots/`) and are named in the report file, or nobody sees them:
a finding's own in its `"shots"`, and the ones a pass rests on in the report's top-level `"shots"`. Each is
`{"file": "shots/<name>.png", "caption": "<width, kind of user, what it shows>", "when": "before" | "after"}`.
A path written in a sentence is shown to nobody; a screenshot that does not exist is refused.

Then run `muster report <run> --title "<the task in one line, as a person would say it>" --plain "<what you found, in two or three sentences a person who did not do
the work can read>"`. It prints the decision and the page's address: hand the developer that address on
its own line, and at most 10 lines of your own. Do not merge anything.
