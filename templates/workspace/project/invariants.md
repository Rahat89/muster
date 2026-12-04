# Invariants

The promises this product must never break. Each one names the test that guards it and the paths whose
change triggers it. A change that touches one of those paths runs that test, at any task size, and the
report names it. `muster invariants --repo <repo>` says which are touched by the changed files.

Keep the list short: a promise belongs here when breaking it loses data, money or trust. `muster update`
never changes this file.

| Promise | Test | Paths |
|---|---|---|
| <What must always hold, in one line> | <The command that runs its guard test> | <Path patterns, in backticks, comma separated> |
