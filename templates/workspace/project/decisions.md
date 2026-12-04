# Decisions

The project's rulings, numbered. Read this before planning or building. `muster update` never changes it.

Each line has a status that says what to do:

- **locked**: build on it. Do not ask again.
- **provisional**: build on it, and flag any work that would be costly to reverse.
- **open**: stop and ask the developer. The line says what it blocks.
- **rejected**: do not reopen it without new evidence.

A ruling is never edited. A later line changes an earlier one by naming it ("amends D3"). Add a line with
`muster decision add "<ruling or question>" --status <status> [--by <who>] [--amends D3] [--blocks "<what>"]`.

| # | Date | Status | Who | Ruling or question | Notes |
|---|---|---|---|---|---|
