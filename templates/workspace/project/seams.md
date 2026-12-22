# What crosses between the repos

One row per kind of thing that one repo changes and another depends on. The `side-effects` skill works
from this table; `muster seams` says whether it is filled in and whether the files it names still exist.

- Every row has the exact search that finds its users, and that search was run once before the row was kept.
- Every row has its source: a file and line in backticks, from the repo's root.
- Kinds to look for: classes or functions called across repos, hooks and how a callback is hooked
  (its accepted arguments and priority), stored values (tables, options),
  source files one bundle imports from another repo, routes and their clients, payloads and their readers,
  values whose meaning can change while their shape stays, fixed lists one repo keeps of another's things.

| What crosses | Changes in | Used by | The search that finds its users | Source |
|---|---|---|---|---|
| <the thing, by name> | <repo> | <repo> | <the exact search> | <`file:line`> |

## Misses

<Each bug a hunt should have found and did not: what it was, which pass should have caught it, and what was changed in the method.>
