---
name: research
description: Research a feature or a question and help the developer decide, with every statement sourced, options with their cost, and a recommendation. Use when the developer says "research X", "look into X", "how should we do X", "what are our options", "should we X or Y", "help me decide", and before a large task whose approach is not settled.
---

# Research, and help with a decision

One skill covers both: a decision is a research brief that ends with a recommendation. The developer
decides. You change no product code while researching.

## Rules

- **Collecting and judging are two jobs.** The `collect` role, or you, gathers facts with their sources
  into a file. The judging (which option is better, whether something is worth doing) is done afterwards,
  from that file, by the `research` role or the session the developer talks to, on a model fit to judge.
- **Every statement has a source:** a file and line, a link, a measured number with how it was measured,
  a ticket or a message. What could not be found is listed as unknown. Never fill a gap with a likely value.
- **Say what kind of source it is.** A vendor's marketing page is not a measurement. Documentation is not
  the running product. A claim that needs a run is marked "needs a run", with the run named.
- **No key, customer name or personal detail** goes into the brief.

## Steps

1. **Frame the question** in one sentence, and say what a good answer lets the developer do. If the topic
   is wide, ask once which part matters most (the `grill-task` skill says how to ask).
2. **Route.** From `project/cards/_project.md` and the repo cards, name the repos that hold today's
   behaviour. Say it in one line. Read no further than the question needs.
3. **Collect** into `runs/notes/research-<topic>-facts.md`:
   - what the code does today, with file and line, in every repo on the path;
   - what was already decided or tried: `muster decision list`, specs and docs in the repos, open and
     closed pull requests, the project's tracker when you can reach it;
   - what users hit: reports, error logs, issues;
   - how others do it, from the web, with links;
   - the limits that bound the answer: supported versions, plans, contracts between repos
     (`muster consumers` shows who uses what), time and money.
4. **Write the brief**, `project/research/<topic>.md`:
   - the question, and the answer in two sentences;
   - today's behaviour;
   - two to four options, each with what it changes, which repos it touches, its rough size (small,
     standard, large), its risk, and what it does not solve;
   - the recommendation, and **what would change it**;
   - the unknowns, and how each could be found out.
   The brief carries its own sources: it must read complete without the facts file.
5. **Hand it over:** the answer in a few lines and the brief's path. When the developer has to choose, ask
   with the recommended option first and its evidence. Record the choice at the top of the brief
   ("Decided, <date>: ...") in their words, and with `muster decision add` when it binds later work.
6. A chosen option that needs building becomes a task: `plan-task`, with the brief as its facts.

Then `muster skill used research`.
