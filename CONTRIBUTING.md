# Working on Muster

These rules are for changing Muster itself. The plan is in `docs/PLAN.md`: read
it before changing anything.

## Rules

- **Proof, not guesses.** A statement about what a tool does is backed by its documentation (link) or by a
  command that was run. Mark anything else as not verified. Never fill a gap with a plausible value.
- **Nothing tied to one coding tool in the core.** Tool-specific pieces are thin adapters, and the harness
  works without them.
- **Nothing project-specific in the core.** No product names, company names, internal addresses, people's
  names or quotes. A value that differs per project belongs in project config, which setup writes.
- **No secrets, ever.** No keys, tokens, passwords or sign-in details in any file or commit, including
  examples. Use obvious placeholders.
- **Skills first.** New knowledge goes in a skill. Add an agent template only for a new role.
- **Third-party skills and tools are pinned and referenced,** not copied into this repo.
- **A milestone is done when it ran on a real project,** not when its files exist.
- Branch from `dev` and open pull requests into `dev`. `main` is the released branch.
- Commits: one coherent change each, conventional prefix (`feat:`, `fix:`, `docs:`, `chore:`), imperative,
  under 72 characters.
- Tests: `php tests/run.php` (set `MUSTER_TESTS_NO_DOCKER=1` to skip the ones that need Docker, `MUSTER_TESTS_NO_VIDEO=1` the ones that render a film with ffmpeg). A feature's
  tests are committed and seen failing before its code. The panel docked in Claude Code has its own:
  `claude plugin validate templates/panel/claude` and `claude plugin test templates/panel/claude`.
- The documentation site is the `docs/` folder, served by GitHub Pages. `docs/guide.html` and
  `docs/commands.html` are built from `docs/GUIDE.md` and the command list: after changing either, run
  `php bin/build-site` and commit the result. The tests fail when a built page is stale.
- Writing style: plain and direct, no em dashes.
