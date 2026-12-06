# Muster

A top-level development harness for PHP projects that live in one repo or in several: a WordPress plugin
with a SaaS backend and a website, a free plugin with its Pro plugin, or a solo PHP or Laravel project.
JavaScript and TypeScript are supported in full. Node services come next.

It is for someone who manages many parts of a product at once: the code, the website, the blog and the
documentation. Muster gathers all of it in one workspace and gives the developer reusable skills to plan,
build, review and check work across them.

**Status: early.** The `muster` command can create a workspace, scan its repos and keep it updated, and
the skills for setup, reading a project, planning, building, reviewing, testing and blog posts exist, with
roles, a checks runner, a report page, a secrets guard and scan, a security audit, and a built-in test
site per task (WordPress with multisite and PHP 8.1 and newer side by side, and a first Laravel recipe;
needs Docker), and a log of repeated work that suggests new skills. The second-model runner is not
built yet.

## Install

Muster needs PHP 8.1 or newer and git. The secrets guard needs gitleaks, and the built-in test site needs
Docker; everything else works without them.

```
git clone <this repo's link> ~/.muster
ln -s ~/.muster/bin/muster /usr/local/bin/muster
```

Then, in a new folder for your project:

```
muster init --repo <git link> --repo <git link> --website <url> --blog <url> --docs <url> --tool claude --tool codex
```

Open your coding tool in that folder and run the `setup` skill. To update: `muster self-update`, then
`muster update` in each workspace.

## The idea

- You install Muster once on your machine.
- You run `muster init` in a new folder for your project. It asks for your repo links, then your website,
  blog and documentation links, and which coding tools you use.
- It reads the project, writes a card per repo, and proposes the skills, roles and checks the project needs.
- You correct and approve. Everything of yours goes in `project/`. What Muster generates is marked, and
  `muster update` rewrites only that, so updates never touch your work.
- It is not tied to one coding tool: instructions are in `AGENTS.md` and skills are plain skill folders,
  written out for each tool you chose.

Muster is for developers who know their project and want to shape how the work is done. It proposes, you
decide.

## What makes it different

- **Many repos, one scope.** Routing, contracts between repos and one place for the project's context.
- **Skills over agents.** Knowledge lives in reusable skills. Agents are thin roles created from templates,
  and only the ones your project needs.
- **Proof, not guesses.** Every claim and every finding is backed by something that can be checked.
- **Security in four layers.** Secrets blocked before they reach git, deterministic rules for PHP and JS,
  audit skills per stack, and a second opinion from a different model.
- **More than one model.** Roles are assigned to tools in config, and the models exchange files, not chat.

How to start on a project and carry a task through: [docs/GUIDE.md](docs/GUIDE.md).

The full plan, with what has been checked and what has not: [docs/PLAN.md](docs/PLAN.md).

## Licence

MIT. See [LICENSE](LICENSE).
