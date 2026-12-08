## The bench

- How is the product started for a test here, command by command, and at which address does it answer?
- Which services must run first (a database, a queue, a mail catcher), and how is each started?
- Which variables must be set? Names only, never values.
- How is test data made or reset?

## Kinds of user

- Which kinds of user exist (signed out, each role, free and paid)? How is a test user of each made?
- What may each kind do and not do, and where is that decided in the code?

## Screens and calls that matter

- Which screens, pages and commands does a user meet most? Where is each registered?
- Which calls does a client or another repo use? Where is each defined?

## What to observe per risky area

- For each risky area: what must be seen working, and what must be seen refused (signed out, too low a role, the right role)?
- Which changes must be shown applied and then undone?
- What must never lock an administrator out or lose data, and how is that shown?

## The matrix

- Which runtime versions, single and multi site, widths, themes or browsers does the project say it supports?

## Cannot be tested on this machine

- What cannot be tested here today, by name, and what would it need?
