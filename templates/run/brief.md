# Brief: {{slug}}

Created {{date}}. Nobody builds from this brief until every line below is answered. "Not applicable" is an
answer; a blank is not.

## Goal

<What changes for the user, in one or two sentences.>

## Scope

- In scope (repos and areas):
- Out of scope:

## Type and size

<fix, change, feature or refactor; trivial, small, standard or large. Size is the work itself, not the
number of repos.>

## Facts looked up

<Each fact the plan rests on, with its source: a path and line, a link, a command and its output.>

## Acceptance criteria

1. <A checkable statement. For a fix: the steps to reproduce and the expected result.>

## Test cases, written first

| # | Criterion | Repo | Kind of test | Given, when, then |
|---|---|---|---|---|
| | | | | |

<"No test" is an answer for text, labels and plain settings. Say so per criterion.>

## Contract between repos

<For anything that crosses repos: the exact endpoints, fields, types and error shapes. Otherwise "one repo".>

## Tasks per repo

<Ordered, each small enough for one commit, each leaving the repo working. The base branch and the task
branch for each repo.>

## Built files

<Does the repo commit built or generated files that this change affects? Which ones does this task
commit? Are the lock files committed? If not, does the pull request carry built files at all? Or "none".>

## Test data

<Which site, backend and accounts to test with, and how the site is started (`muster env up <slug>`), or
"no test environment: the browser check is reported as not tested". Never a key or a password here.>

## Roles, models and time

<Which role does what, on which tool and model, and how long each should take.>

## Decisions made

<Each one, and who decided.>

## Assumptions

<Anything taken as a default without asking, for the developer to confirm in one go.>

## Open questions

None. <If one remains, the brief is not ready.>
