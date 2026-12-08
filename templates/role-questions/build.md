## Commands

- How are dependencies installed, and how long does it take on this machine?
- How is the product built? Which built files are committed?
- How are the tests run: the whole set, one file, one case? How long does each check take?
- Which commit hooks run, and what do they need installed?

## Layout

- Which folders hold what, area by area? Name only the ones a change is likely to touch.
- Where does a request, a command or a page enter the code, and where is each registered?

## Rules a builder breaks most easily

- Which of the repo's own rules are easy to break without noticing? Each with its file and line.
- Which patterns must a new piece of code follow (naming, error handling, escaping, where queries live)?

## Never edited by hand

- Which files are generated, built or vendored? What regenerates each?

## How a test is written here

- Which base classes, helpers and fixtures do tests use? Where is one good example to copy?
- What must every new behaviour have a test for, by the repo's own rules?

## Risky areas

- Which paths hold sign-in, permissions, money, licensing, data changes or privileged actions?
- What has broken here before, where the history or the docs say so?

## Seams with the other repos

- What does this repo exchange with another: an API, a table, a file, a hook, a version it expects?
- Does it reach another repo by a relative path, or expect it at a fixed place or port?

## State and decisions

- Which files hold this repo's current state and its decisions, and in what format must an entry be?

## Cannot be run on this machine

- Which commands or checks cannot run here, and what do they need?
