# Muster

A top-level development harness for PHP projects that live in one repo or in several: a WordPress plugin
with a SaaS backend and a website, a free plugin with its Pro plugin, or a solo PHP or Laravel project.
JavaScript and TypeScript are supported in full. Node services come next.

Muster gathers a project's context in one place and gives the developer reusable skills to plan, build,
review and check work across the project's repos.

**Status: planning.** This repo holds the plan and an empty structure. Nothing is usable yet.

## The idea

- You clone Muster into a folder named for your project. The clone is your project's workspace.
- You run setup in it. It asks for your repo links, then your website, blog and documentation links.
- It reads the project, writes a card per repo, and proposes the skills, roles and checks the project needs.
- You correct and approve. Everything of yours goes in `project/`; `core/` stays Muster's, so you can pull
  updates without conflicts.
- It is not tied to one coding tool: instructions are in `AGENTS.md` and skills are plain skill folders.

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

The full plan, with what has been checked and what has not: [docs/PLAN.md](docs/PLAN.md).

## Licence

MIT. See [LICENSE](LICENSE).
