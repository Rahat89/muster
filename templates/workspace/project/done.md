# Definition of done

The short list every task must meet, without exception. A review reports against each line: met, not met
(which blocks), or does not apply (with the reason). Keep it to about six lines. `muster update` never
changes this file.

Setup proposes lines from what it read in the repos; the developer corrects them. Until then the list
below is a starting point, and each line is to be kept, changed or deleted.

1. Every acceptance criterion in the brief is shown to hold, with its evidence.
2. A change in behaviour has a test that was seen failing before the change.
3. The repo's own checks pass at the commit that is handed over.
4. A change a user can see was run in a browser, and the report has the screenshot.
5. Nothing in the diff is outside the brief's scope.
6. The handoff says what was done, what is next and what waits on whom.
