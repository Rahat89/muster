# The project's workflow, as found

This is what the project itself says about how work is done here, read from its repos. In vigilant mode
this is the workflow: Muster follows it and adds nothing to it.

- Every line says where it came from, as a file and line in backticks, like `CLAUDE.md:12`.
- What could not be found is written as "Not found." Nothing is guessed.
- A line the developer wrote or corrected ends with "(developer)". A rescan never changes those.
- `muster workflow` says which sections are still unfilled or have a line with no source.

## Instruction files

<Each instruction file, per repo and for the project as a whole, and which one wins when two differ.>

## Decision record

<Where decisions are recorded, and the words it uses for their state, such as locked, open, rejected.>

## Current state

<The handoff or status file a session must read first, and whether a session must update it.>

## Plan and definition of done

<Where the plan and the requirements are, and what a task must meet to count as done.>

## Check commands

<Each check with its command, per repo: which run locally, which only in the hosted checks.>

## Branch model

<The integration branch, the production branch, how task branches are named, or that there are none.>

## Merge gate

<What stands between a change and the integration branch: a reviewed pull request, local checks only, something else.>

## Commit rules

<Message format, how often to commit, what a commit may mix, hooks that run on commit.>

## Release steps

<How a release is made, and who may run each step.>

## Review practice

<Who reviews what and when, the pull request template, labels.>

## Forbidden

<Everything the project says never to do.>

## Seams between repos

<What one repo exchanges with another: shared tables, an API, a manifest one publishes for another.>
