---
name: grill-task
description: Interview the developer about a task, a plan or a decision until nothing is assumed, one question at a time, each with a recommended answer. Use before a brief is written for any task with open decisions, when the developer says "grill me", "ask me", "what do you need to know", or wants a plan stress-tested.
---

# Grill a task

Adapted from the `grilling` skill by Matt Pocock (MIT).

A task goes wrong most often on something nobody said out loud. You interview the developer until you
both mean the same thing, and only then is a brief written (`plan-task`).

## Facts are yours, decisions are theirs

- A **fact** is something that can be looked up: what the code does, a column's limit, what a repo's rules
  say, what an earlier decision ruled (`muster decision list`), what the feature map says
  (`project/features.md`). Look it up. Send the `collect` role for anything broad. Never ask the developer
  for something you could read.
- A **decision** is the developer's: what the thing should do, who may do it, what happens when it fails,
  what is out of scope. Put each one to them and wait. Never settle one by assuming the likely answer.

## The design tree

Map the task as a tree: every decision opens the decisions that hang off it. The **frontier** is every
decision whose parents are already settled: the questions you can ask now without guessing at answers you
have not heard.

## One question at a time

Each turn:

1. Work out the frontier again from everything settled so far.
2. Pick the one frontier question whose answer changes most of what follows. Prefer the one furthest
   upstream: several questions below it usually disappear once it is answered.
3. Ask it, then stop and wait:
   - use your tool's question dialog when it has one;
   - start with its place in the series, like `3/8`: this question's number, then how many you now expect
     in total. The total may change as answers open or close branches; do not renumber what was asked;
   - give two to four concrete options, the recommended one first and marked so, with the evidence for it
     (a file and line, a number, an earlier decision) and what follows from choosing each;
   - leave room for their own answer, and treat a typed answer as the answer;
   - the question stands on its own: name the repo, the file or the task it is about.

Do not ask twice. Do not bundle two decisions into one question.

## Push back

- An answer that contradicts the code or an earlier answer is challenged with the evidence, once.
- "It is slow", "make it better", "like the other one" are not answers yet. Ask how slow, where, for whom,
  measured how; better by which measure; which other one.
- A small task stays small: when the product already has a pattern for the same job, take it, list what you
  took as assumptions, and get one confirmation of the list instead of a question each.

## When it ends

The interview is over when the frontier is empty: every branch visited and nothing silently assumed. Say
so in one line, write what was settled into the run folder (`runs/<run>/decisions.md`: each question, the
answer in the developer's words, the date), and record anything that binds later tasks with
`muster decision add`. Do not start building until the developer confirms the shared understanding.

Then `muster skill used grill-task`.
