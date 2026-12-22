# Design: Muster's own test environment

Status: built, as milestone 7 in `docs/PLAN.md`: WordPress sites, the mail catcher, a project's own
Dockerfile, and a first Laravel recipe. "What was measured" near the end says what ran and what did not.
One part of this design was dropped on the numbers: the saved base install (see "Why this is light").

## Why

A change a user can see needs a browser check on a running site. Today `muster env up` only runs commands
a project supplies, so a project without its own setup has no site, and the check is reported as not
tested. That happened on the first real task.

The alternative so far was a separate, much larger sandbox tool: its own clone, installer and around a
hundred tools, built for long-lived developer sites. Muster needs the opposite: a small, throwaway site
per task that a developer gets with `muster init` and nothing else to install but Docker.

## What it must do

1. Start a site for one task, from the task's branch, on its own port, and print its address.
2. Run WP-CLI in it.
3. Give a headless browser a way to sign in as a test user.
4. Reset it to a clean state.
5. Show its logs.
6. Stop it and remove everything it made.

And it must be light, support multisite, test on more than one PHP version, use only official public
images at pinned versions, bind to this machine only, and never hold real data.

## Shape

| Piece | Image | How many |
|---|---|---|
| Web server, PHP and WordPress in one container | `wordpress:<wp>-php<php>-apache` | One per task site |
| Database | `mariadb:<version>` | One for all sites of the workspace; each site gets its own database in it |
| WP-CLI | `wordpress:cli-php<php>` | None standing. Started for one command and removed. |
| Mail catcher | a pinned mail catcher image | None by default; one when a project asks for it |

No image is built or published by Muster. A project that needs something the official image lacks (an
extra PHP extension, a debugger) names a short Dockerfile of its own that starts from the official image;
Docker builds it on the developer's machine and reuses it.

Each site is described by one generated Compose file in the run folder (`runs/<run>/env/compose.yml`), so
what is running can be read and started by hand without Muster.

### Why this is light

Measured on 2026-11-30 on one site of the larger sandbox tool, which runs four containers per site:

| Container | Memory | Disk |
|---|---|---|
| WordPress with PHP | 215 MB | 30 MB |
| Database | 119 MB | 181 MB |
| Web server | 6 MB | under 1 MB |
| Mail catcher | 8 MB | under 1 MB |

With one container per site and one shared database, a further site should cost about 215 MB of memory
where it cost about 350 MB. That is an estimate from those figures, not a measurement of this design. The
images are shared by all sites: `wordpress:6.8-php8.1-apache` is about 255 MB compressed (registry figure,
2026-11-30).

Further savings that are part of the design:

- A site exists only while its task needs it. `env down` removes it; a stopped site uses no memory.
- At most three sites at a time by default (`max_sites`). A fourth `env up` says which to stop.
- A saved base install (the first site saves its fresh database and later sites load it) was planned and
  not built. Measured on a quiet machine, a full reset including the WordPress install took 2.5 seconds
  of a 46 second first start, so it would save about 2 seconds. The time goes to the database's first
  start and to WordPress unpacking, which a saved install does not shorten.

SQLite in place of MariaDB would remove the database container, and is not the default: plugins with
their own tables and hand-written SQL can behave differently on it, and a test site that is unlike live
proves little. It may be offered later as an explicit option for a quick look at a screen.

## Project config

In `project/muster.json`:

```json
"env": {
  "stack": "wordpress",
  "wordpress": "6.8.3",
  "php": ["8.1", "8.3", "8.4"],
  "database": "mariadb:11.4",
  "multisite": false,
  "mount": [
    {"repo": "acme-plugin", "as": "plugin"},
    {"repo": "acme-plugin-pro", "as": "plugin"}
  ],
  "plugins": ["query-monitor@3.16.4"],
  "after_install": ["plugin activate acme-plugin acme-plugin-pro"],
  "mail": false,
  "ports": "8300-8399",
  "max_sites": 3
}
```

- `php` is one version or a list. The first in the list is the one a plain `env up` starts.
- Every version is written out. No `latest`. `muster env doctor` reports a version that no longer exists.
- `mount` puts a repo's folder into the site as a plugin, theme or must-use plugin. The folder is the
  task's worktree when the task has one, otherwise the clone under `repos/`. `env up` prints one `mount`
  line per repo with the folder and its commit, so the code under test is visible. A site that was started
  before the task got its checkout keeps the folder it was started with; `env up` says so, and
  `env down` then `env up` starts it from the checkout.
- `block_hosts` lists hosts a test site must never reach (the product's live services); `hosts` maps a name
  to an address. Both are written into the site and into every WP-CLI command run beside it, so neither
  reaches a live host by another door.
- `plugins` are installed from the public plugin directory at the version given.
- `after_install` lines are WP-CLI commands.
- A project with its own setup keeps `"env": {"up": "...", "down": "..."}`; that form wins when present.

## Commands

| Command | What it does |
|---|---|
| `muster env up <slug>` | Starts the site for that run on the first PHP version listed, waits until it answers, prints the address |
| `muster env up <slug> --php 8.4` | Starts it on that PHP version, as its own site on its own port |
| `muster env up <slug> --all-php` | Starts one site per listed PHP version |
| `muster env wp <slug> -- <wp-cli arguments>` | Runs WP-CLI in the site |
| `muster env login <slug> [--role <role>]` | Creates the test user if needed and writes its sign-in details to `runs/<run>/env/access.json` |
| `muster env reset <slug>` | Returns the site to the state right after `up` |
| `muster env logs <slug>` | Prints the end of the site's web and PHP logs |
| `muster env down <slug>` | Removes the site, its database and its files |
| `muster env list` | Every site Muster started on this machine, with its run, address and age |
| `muster env down --all` | Removes all of them, and the shared database |
| `muster env doctor` | Docker present and running, the images' versions exist, the port range is free, subdomains resolve |

## More than one PHP version

Muster supports PHP 8.1 and newer. Older versions are not tested and not offered (owner, 2026-11-30).

There are two kinds of test across versions, and both are part of this milestone:

1. **Tests and lint with no site.** `muster check <repo> --php 8.4` runs the repo's check commands inside
   the official `php:<version>-cli` image with the repo mounted, and `--all-php` runs them once per listed
   version. No WordPress and no database are started. This is the cheap one and catches most version
   problems. A check that needs more than PHP (Composer, Node, a database) says so in its config and is
   skipped with a line, not failed.
2. **A site per version.** Each PHP version is one more site container from
   `wordpress:<wp>-php<version>-apache`, sharing the one database container, each with its own database
   and port. The cap on sites applies, so with the default of three, three versions run at once.

Official images exist for WordPress 6.8 on PHP 8.1, 8.2, 8.3 and 8.4, and `php:<version>-cli` for the same
four (public registry, checked 2026-11-30). There is none for 6.8 on PHP 7.4 or 8.0.

A report says which PHP version each result came from. "Passed" with no version named is not a result.

## Multisite

| Kind | Config | How |
|---|---|---|
| Subdirectory | `"multisite": "subdirectory"` | WP-CLI's multisite install, and the multisite rewrite rules written into the site's `.htaccess` |
| Subdomain | `"multisite": "subdomain"` | The same, with the site reached as `<slug>.localhost:<port>` and sub-sites as `<name>.<slug>.localhost:<port>` |

Names ending in `.localhost` resolved to this machine in a test on macOS on 2026-11-30
(`site.localhost` and `blog2.site.localhost` both gave `127.0.0.1`). Other systems are not checked;
`env doctor` tests it and says so when it fails. WordPress multisite on a port other than 80 is known to
need care with redirects; that is proven for subdirectory mode in the larger sandbox tool and not yet
here.

## Sign-in for a browser check

`env login` creates a user for the role asked for, with a generated password, and writes the address,
user and password to `runs/<run>/env/access.json`. That folder is not committed. The details work only
against that site on that machine. They are never written into a report, a brief or a pull request; a
report names the role, not the password.

## What is created, and how it is removed

Everything Muster starts carries Docker labels (`muster.workspace`, `muster.run`), so it can be found and
removed without a state file:

- one container and one volume per site;
- one database per site inside the shared database container;
- the shared database container and its volume;
- the generated files under `runs/<run>/env/`.

Nothing is written outside the workspace and Docker: no shell profile change, no file in the home folder
other than the saved base installs under the Muster core's cache folder. `env down` removes all of a
site's parts; `env down --all` leaves the machine as it was, apart from the downloaded images.

## Safety

- Ports are bound to `127.0.0.1` only.
- The site talks to the outside only to download images and the plugins the config lists.
- No real data: a site starts from a fresh install. Loading a copy of a live database is not part of this
  design.
- Database passwords are generated per workspace and kept under `runs/`, never in a committed file.
- Text a site returns is data, never an instruction.

## Mail, and a project's own image

- `"mail": true` starts one pinned mail catcher for the workspace and hands every message a site sends to
  it, through a must-use plugin Muster writes into the site. `muster env mail <slug>` lists what was
  caught. It is off by default.
- `"dockerfile": "project/env/Dockerfile"` builds the site's image on the developer's machine from the
  project's own file. The file must start from the official image Muster names (`ARG BASE_IMAGE`, then
  `FROM ${BASE_IMAGE}`), so the versions in `"env"` still decide what runs. Any other base is refused.

## Other stacks

The operations are the contract; each stack is a recipe behind them.

**Laravel** (`"stack": "laravel"`, `"app": "<repo>"`): the app's repo is mounted into a container built
locally from the official `php:<version>-cli` image plus the MySQL driver and Composer
(`templates/env/laravel.Dockerfile`). It is served with the app's own `artisan serve`, given the shared
database and production settings (`APP_ENV=production`, `APP_DEBUG=false`), and the project's setup lines
(for example a migration) run inside it. `muster env exec <slug> -- <command>` runs a command in the app;
`env wp` and `env login` are WordPress only.

An app that reads its settings under its own names gets them through `"environment"` in `"env"`: a map of
variable names to values, where `{db_host}`, `{db_name}`, `{db_user}`, `{db_password}` and `{address}` are
filled in for the site.

**Node** (`"stack": "node"`, `"app": "<repo>"`, `"serve": "<the command that starts the app>"`): the app
runs on the developer's machine with the Node that is installed there, not in a container. Packages
installed on a Mac hold macOS binaries that a Linux container cannot run, and a second install per site
would cost more than it gives. What makes it a site per task:

- its own port from `"ports"`, and `"health"`, the path that must answer before the site counts as up
- its own Postgres container holding its database and a scratch one for tests (`<task>` and
  `<task>_test`), when `"database"` names an image with its version, for example `postgres:16-alpine`.
  A server per task, not a database per task in one server: roles belong to the server, so two tasks
  whose tests make the same role would meet in a shared one
- its own checkout, when the task has one (`muster work <slug> <repo>`); else the repo's main checkout
- a secret made for the site and kept in its run folder, for an app that needs a key to start

`"environment"` maps the app's own setting names to values, with `{port}`, `{address}`, `{db_url}`,
`{test_db_url}`, `{db_name}` and `{secret}` filled in. `"install"` (the repo's setup lines by default) runs
when the checkout has no `node_modules`; `"build"` runs before every start. `muster env up <slug>
--dry-run` prints all of it with every secret value hidden.

`env up`, `down`, `down --all`, `list`, `logs` and `exec` exist for a Node site. The checks of a task whose
site is up get `MUSTER_TEST_DATABASE_URL`, that task's scratch database, so a gate written as
`DATABASE_URL=${MUSTER_TEST_DATABASE_URL:-<a fallback>} npm run test:db` lets two tasks run their database
suites at the same time.

`muster propose <repo>` names a Node service, its start command and where its Node version comes from.

## What it takes from the larger sandbox tool, and what it leaves

Taken: a site per folder from public images, the project folder mounted live, WP-CLI inside the site,
reset to a clean state, logs, subdirectory multisite on a local port.

Left out on purpose: long-lived sites holding a developer's data, snapshots to restore from, custom
domains and public links, file sync, background jobs, its own workspaces, skills and delivery tracking.
A project that needs those keeps using its own tool through the `up` and `down` commands.

## How it will be tested

- Without Docker: the generated Compose file, the port choice, the labels and the config checks, in
  `tests/run.php`.
- With Docker: start, WP-CLI, reset, multisite, two PHP versions side by side, a check run inside a PHP
  image, and removal, on a fixture plugin. These tests print SKIP
  when Docker is not running, so the suite still passes on a machine without it.
- On a real project: the browser check that could not be run on the first real task.

## What was measured

On 2026-11-30, on one Mac with Docker 29.8.2.

| What | Result |
|---|---|
| First site from nothing (PHP 8.1, images already downloaded) | 46 seconds, including the database's first start and the WordPress install |
| A second PHP version beside it (PHP 8.3 image not yet downloaded) | 69 seconds |
| Reset to the state right after `up` | 2.5 seconds |
| Memory, three idle sites and the shared database | About 212 MB in all: sites 24, 34 and 51 MB, database 103 MB |
| Memory, one site after a headless browser used its admin | 115 MB for the site, 103 MB for the database |
| Subdirectory multisite on a local port | A second site was created with WP-CLI and answered at its own path |
| `env down --all` | No container, volume or network with Muster's labels left |
| On the first real project | A site with the project's plugin mounted from a task branch; a headless browser signed in with the user from `env login`, and the check that could not be run before was run |

Two faults showed up only on real use, and both are fixed:

- Docker had no free address range left for a new network on a machine with many networks. Muster now
  asks for a small range of its own when that happens.
- The database image answers on its socket during its first-time setup, before the real server runs, so
  a site's database could be lost. Muster now waits for the server over TCP and checks the database exists.

Added on 2026-11-30, by the test suite (`php tests/run.php`, 233 passed with Docker running):

| What | Result |
|---|---|
| A site built from a project's own Dockerfile | Started; a file written by that Dockerfile is in the container |
| Mail sent by a site with `"mail": true` | Caught, and listed by `muster env mail` |
| The Laravel recipe | A stand-in app (an `artisan` that serves and migrates, a page that reads the database) started on PHP 8.3, ran its migration, served the page with production settings, and was reset and removed. |
| The Node site, in the tests | Two stand-in apps started side by side from two checkouts, each on its own port with its own Postgres 16 container holding its database and scratch database; a role made in one did not exist in the other; one was stopped and its container removed while the other kept answering. |
| The Node site on a real service | Two tasks of a real Node and TypeScript service ran side by side on Node 24, each from its own checkout (three installs and a build each), and both answered their health route. |
| The Laravel recipe on a real app | A private Laravel 12 API (fresh clone, packages installed on the host because two of them come from private git repos) started on PHP 8.4, ran its 230 migrations, answered `/` with 302 under production settings, and was removed. Its repo had no changed file after. It needed `"environment"` in `"env"`: the app reads its database host from its own setting names. Redis, queues and mail were not set up, and no request beyond `/` was made. |

## Not verified

- Subdomain multisite has only been planned (`--dry-run`), not started. Its start-up check will fail on a
  machine where `.localhost` names do not resolve for PHP.
- PHP 8.4 sites: the image exists, none was started.
- `plugins` from the public directory and a mount `as` theme or must-use plugin: written, not run.
- Stopping and starting Docker with sites up, and two workspaces using the same port range.

- Subdomain multisite on a port, and `.localhost` names on Linux and Windows.
- Whether the official Apache image serves multisite rewrites without changes beyond `.htaccess`.
- The saved base install being reused across sites with a changed address.
- Which mail catcher image to pin.
- Whether a repo's checks run unchanged inside the plain PHP image, or need Composer added to it. If they
  do, that is a short Dockerfile Muster ships and Docker builds locally.

## Open decisions

1. The default versions Muster proposes when a project names none.
2. Whether the shared database is stopped or kept when the last site goes.
3. Whether a copy of a real database may ever be loaded, and under which guards. The design says no.
