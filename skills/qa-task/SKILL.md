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
3. **Start the product** when a check needs it running, the way the project's practice says
   (`product_start`). Where that is Muster's own test site: `muster env up <run>`. It prints the
   site's address. `muster env login <run> --role <role>` makes a test user and writes its sign-in details
   to `runs/<run>/env/access.json`: read them from that file in your browser script, and never copy the
   password into a report. Say in the report which PHP version each result came from (`--php <version>`
   starts another one beside the first). If it says no environment is configured, do not improvise one on the developer's own
   sites: report every check that needed it as not tested, by name. Stop it with `muster env down <run>`
   when you are done.
4. **A change a user can see** (a screen, a menu, a message) is run in a headless browser the script
   starts and closes itself, and the report carries screenshots of it working, saved in the run folder.
   Never use the developer's own browser or a visible window. What cannot run headless is reported as not
   tested.
   When the change is a journey (several steps a user takes in a row), or the brief asks for video proof,
   record it with the `record-journey` skill and make the film (`muster video <run>`): one take, a film a
   teammate can watch, the result PROVEN or NOT PROVEN on its last card.
5. **A new or changed call that a client uses** is called once for real against a backend running with
   production settings. Unit tests and a review are not enough for this.
6. Use the test data the brief names. Never print a key or a password, and never copy one into a report.
7. A finding counts only with proof: the steps, what you expected from the brief, what happened, and a
   screenshot or the output.

## In a vigilant workspace

The project's own way of testing comes first: its test commands, its fixtures, its test site, as
`project/workflow.md` and the repo's card name them. Use Muster's (`muster env`, the browser script, the
film) for what the project has no way of its own for. Everything you write (scripts, screenshots, reports)
stays in the run folder: nothing is added to a repo for testing's sake.

## Your report

Write `runs/<run>/reports/<your role name>.json` in the same format the review role uses (`role`, `tool`, `model`,
`verdict`, `summary`, `checked`, `not_checked`, `findings` with `severity`, `title`, `file`, `line`,
`evidence`, `status`).

Screenshots go in the run folder (`shots/`) and are named in the report file, or nobody sees them:
a finding's own in its `"shots"`, and the ones a pass rests on in the report's top-level `"shots"`. Each is
`{"file": "shots/<name>.png", "caption": "<width, kind of user, what it shows>", "when": "before" | "after"}`.
A path written in a sentence is shown to nobody; a screenshot that does not exist is refused.

Then run `muster report <run> --plain "<what you found, in two or three sentences a person who did not do
the work can read>"`. It prints the decision and the page's address: hand the developer that address on
its own line, and at most 10 lines of your own. Do not merge anything.
