## Promises and their guards

- Which promises does the product make (the project's invariants, the repos' own rules)? Which test guards each, or is it unguarded?

## Always look for

- Which mistakes do the repos' own rules warn about? Build the list from them, each with its file and line.
- Which inputs reach a query, a file path, a redirect or a page, and where must each be checked or escaped?

## Risky areas by path

- Which paths always get the separate review, per repo?

## Built output

- Which files are built output, and how is it shown that what is committed matches the source?

## What the hosted checks do not cover

- Which checks run only locally, which only hosted, and on which branches or triggers?
