---
name: suggest-skill
description: Notice repeated work and turn it into a skill with the developer. Use at the end of a task to log what was done if it is likely to be done again, when `muster pattern add` says a pattern reached its threshold, when the developer says "we keep doing this", "make a skill for this", "what skills do we have", "which skills are unused".
---

# Suggest a skill

A session does not remember last week. The pattern log does. Your part is to write to it honestly and to
help the developer turn a real pattern into a skill. The developer decides which skills exist.

## Log what is likely to recur

At the end of a task, ask: was any part of this a procedure that will come up again, with the same steps?
A release bump, a migration in several repos, adding a setting end to end, a recurring report. If yes:

```
muster pattern list
muster pattern add <key> "<what was done this time, in one sentence>" --repo <repo>
```

- Look at the list first and reuse the key that is there. Two keys for one pattern never reach the threshold.
- The sentence says what was done and what was particular this time. It is the raw material of the skill.
- Do not log one-off work, and do not log a pattern to make it reach the threshold.

## When a pattern reaches the threshold

`muster pattern add` says so. Then run `muster pattern suggest` and show the developer the pattern with
its entries. Ask one question: draft a skill, or dismiss it with a reason. Do not draft without their word.

- **Draft:** `muster pattern skill <key>` writes `project/skills/<key>/SKILL.md` with the entries in it.
  Fill it in with the developer: the steps that were the same each time as commands and checks, what
  differs each time and where to look it up, and how to check it worked. Write the description last: one
  sentence on what it does and when to use it, with the words a developer would say. Take DRAFT out of
  the description only when the developer has read the skill, then run `muster update`.
- **Dismiss:** `muster pattern dismiss <key> --reason "<why>"`. A pattern that is really a bug to fix or
  a missing tool is not a skill; say that in the reason.

A good skill is short, names its commands exactly, and says how to prove the result. If the steps differ
every time, there is no skill in it: dismiss it.

## Keep the set small

Every skill's description is read by the coding tool in every session, used or not.

- When you follow a skill, record it: `muster skill used <name>`.
- `muster skill list` shows each skill with its source and how often it was used. Show the developer the
  ones never used after a few weeks of work.
- A core skill the project does not need is switched off by adding its name to `"skills_off"` in
  `project/muster.json` and running `muster update`. A project skill nobody uses is deleted by the
  developer.
- A project skill that proved itself is worth offering to Muster itself as a pull request.
