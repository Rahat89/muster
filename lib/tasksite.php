<?php
/**
 * Several tasks at once.
 *
 * - `muster work <slug> <repo>` gives a task its own checkout of a repo (a git worktree inside the run
 *   folder), so two tasks never share a working tree. A task's checks, gate and site use it.
 * - The built-in Node site: the app of a task runs on this machine with the Node that is installed here,
 *   on its own port, with its own database and a scratch database for tests, both in that task's own
 *   Postgres container. Nothing is written into the repo beyond what its own install and build write.
 */
declare(strict_types=1);

namespace Muster;

const NODE_PLACEHOLDERS = ['{port}', '{address}', '{db_url}', '{test_db_url}', '{db_name}', '{secret}'];

/** Where a task works in a repo: its own checkout when it has one, else the repo's main checkout. */
function task_checkout(string $ws, array $config, string $repo, ?array $run): string
{
    $own = $run['worktrees'][$repo] ?? null;
    return $own !== null && is_dir("$ws/$own") ? "$ws/$own" : "$ws/" . repo_entry($config, $repo)['path'];
}

/** Folders of installed packages and the lock files that say what is in them. */
const PACKAGE_FOLDERS = ['node_modules' => ['package-lock.json', 'npm-shrinkwrap.json', 'yarn.lock', 'bun.lockb', 'pnpm-lock.yaml'], 'vendor' => ['composer.lock']];

/** Folders of a checkout that hold installed packages, as paths from its root, at most three levels down. */
function package_folders(string $root, string $rel = '', int $depth = 0): array
{
    $found = [];
    foreach (scandir($rel === '' ? $root : "$root/$rel") ?: [] as $name) {
        $path = $rel === '' ? $name : "$rel/$name";
        if ($name[0] === '.' || !is_dir("$root/$path") || is_link("$root/$path")) {
            continue;
        }
        if (isset(PACKAGE_FOLDERS[$name])) {
            $found[] = $path;
        } elseif ($depth < 2) {
            $found = array_merge($found, package_folders($root, $path, $depth + 1));
        }
    }
    return $found;
}

/**
 * Give a new checkout the main checkout's installed packages without an install: a copy-on-write clone,
 * which takes almost no time or space until a file changes, and belongs to this checkout alone. A link to
 * the main folder would be shared: one task's install would change every other task's packages.
 * Only where the lock file is identical. Returns [lines to print, whether an install is still needed].
 */
function clone_packages(string $main, string $path): array
{
    $lines = [];
    $install = false;
    foreach (package_folders($main) as $folder) {
        $parent = dirname($folder) === '.' ? '' : dirname($folder) . '/';
        if (run(['git', 'ls-files', '--', $folder], $main)[1] !== '' || is_dir("$path/$folder")) {
            continue; // Committed to the repo: git already checked it out.
        }
        $lock = null;
        foreach (PACKAGE_FOLDERS[basename($folder)] as $name) {
            if (is_file("$main/$parent$name")) {
                $lock = $name;
                break;
            }
        }
        $why = match (true) {
            $lock === null => 'there is no lock file to compare',
            $lock === 'pnpm-lock.yaml' => 'pnpm links packages from its own store, so its install is already quick and small',
            !is_file("$path/$parent$lock") || hash_file('sha256', "$path/$parent$lock") !== hash_file('sha256', "$main/$parent$lock") => "$parent$lock differs from the main checkout's",
            default => null,
        };
        if ($why === null) {
            $cmd = PHP_OS_FAMILY === 'Darwin' ? ['cp', '-c', '-R', "$main/$folder", "$path/$folder"] : ['cp', '-R', '--reflink=always', "$main/$folder", "$path/$folder"];
            if (run($cmd, null, 600)[0] === 0) {
                $lines[] = "cloned   $folder from the main checkout (same $parent$lock)";
                continue;
            }
            run(['rm', '-rf', "$path/$folder"]);
            $why = 'it could not be cloned on this file system';
        }
        $lines[] = "install  $folder: $why";
        $install = true;
    }
    return [$lines, $install];
}

/** The branch a repo's work is merged into, as the refs to compare with: the remote's, then the local one. */
function base_refs(string $main, array $entry, array $config): array
{
    $base = $entry['base'] ?? null;
    if ($base === null) {
        [$code, $head] = run(['git', 'rev-parse', '--abbrev-ref', 'origin/HEAD'], $main);
        $base = $code === 0 && str_starts_with($head, 'origin/') ? substr($head, 7) : ($config['base_branch'] ?? 'main');
    }
    return [(string) $base, array_values(array_filter(["refs/remotes/origin/$base", "refs/heads/$base"], fn ($ref) => run(['git', 'rev-parse', '--verify', '-q', $ref], $main)[0] === 0))];
}

/**
 * The state of each checkout of a task: ['repo', 'rel', 'path', 'dirty', 'merged', 'base'].
 * Merged means the checkout's commit has work of its own and is contained in the base branch.
 */
function task_checkouts(string $ws, array $config, array $run, bool $fetch = false): array
{
    $rows = [];
    foreach ((array) ($run['worktrees'] ?? []) as $repo => $rel) {
        $entry = repo_entry($config, (string) $repo);
        $path = "$ws/$rel";
        if ($entry === null || !is_dir($path)) {
            continue;
        }
        $main = "$ws/{$entry['path']}";
        [$base, $refs] = base_refs($main, $entry, $config);
        if ($fetch) {
            run(['git', 'fetch', '-q', 'origin', $base], $main, 30);
        }
        [, $tip] = run(['git', 'rev-parse', 'HEAD'], $path);
        $own = $tip !== '' && $tip !== ($run['worktree_from'][$repo] ?? null);
        $merged = false;
        foreach ($own ? $refs : [] as $ref) {
            $merged = $merged || run(['git', 'merge-base', '--is-ancestor', $tip, $ref], $main)[0] === 0;
        }
        $rows[] = ['repo' => (string) $repo, 'rel' => (string) $rel, 'path' => $path, 'main' => $main, 'dirty' => run(['git', 'status', '--porcelain'], $path)[1] !== '', 'merged' => $merged, 'base' => $base];
    }
    return $rows;
}

/** True when a task has checkouts and every one of them is merged. */
function task_merged(string $ws, array $config, array $run): bool
{
    $rows = task_checkouts($ws, $config, $run);
    return $rows && !array_filter($rows, fn ($row) => !$row['merged']);
}

/** Remove a task's checkouts that are clean and merged (or, with $force, clean). Returns the lines to print. */
function remove_checkouts(string $ws, array $config, string $dir, bool $force): array
{
    $run = read_json("$dir/run.json");
    $lines = [];
    foreach (task_checkouts($ws, $config, $run, true) as $row) {
        if ($row['dirty']) {
            $lines[] = "kept     {$row['rel']}: it has uncommitted changes. A task's work is never removed for you.";
        } elseif (!$row['merged'] && !$force) {
            $lines[] = "kept     {$row['rel']}: its branch is not merged into {$row['base']}. Remove it with: muster work " . ($run['slug'] ?? basename($dir)) . " {$row['repo']} --remove";
        } else {
            // Clean by git's own word above; the force is for ignored files such as cloned packages.
            [$code, $output] = run(['git', 'worktree', 'remove', '--force', $row['path']], $row['main']);
            if ($code !== 0) {
                $lines[] = "kept     {$row['rel']}: git could not remove it: $output";
                continue;
            }
            unset($run['worktrees'][$row['repo']]);
            $lines[] = "removed  {$row['rel']} (" . ($row['merged'] ? "its branch is merged into {$row['base']}" : 'on your word') . '; the branch is kept)';
        }
    }
    drop_sibling_links($ws, $config, $dir, $run);
    write_json("$dir/run.json", $run);
    return $lines;
}

/**
 * The other repos of the project that this repo reaches by relative path (`../<folder>`), each with the
 * first tracked file and line that does: repo name => "file:line". A checkout in a run folder is not
 * beside the other clones, so such a path would stop resolving there.
 */
function sibling_refs(array $config, string $repo, string $main): array
{
    $found = [];
    foreach ($config['repos'] ?? [] as $other) {
        if ($other['name'] === $repo) {
            continue;
        }
        $folder = basename((string) $other['path']);
        [$code, $hit] = run(['git', 'grep', '-n', '-I', '-E', '\\.\\./' . preg_quote($folder, '/') . '([^A-Za-z0-9_.-]|$)', '--', '.', ':!*.md', ':!*.lock', ':!node_modules', ':!vendor'], $main);
        if ($code === 0 && preg_match('/^([^:\n]+):(\d+):/', $hit, $m)) {
            $found[$other['name']] = "{$m[1]}:{$m[2]}";
        }
    }
    return $found;
}

/** The first tracked line that gives the repo's own test site a fixed port, as "file:line", or null. */
function fixed_port(string $main): ?string
{
    [$code, $hit] = run(['git', 'grep', '-n', '-I', '-E', '"(port|testsPort)"[[:space:]]*:[[:space:]]*[0-9]+', '--', '.wp-env.json', '.wp-env.*.json'], $main);
    if ($code !== 0) {
        [$code, $hit] = run(['git', 'grep', '-n', '-I', '-E', '^[[:space:]]*-[[:space:]]*"?[0-9]+:[0-9]+"?[[:space:]]*$', '--', 'docker-compose*.yml', 'compose*.yml', 'docker-compose*.yaml', 'compose*.yaml'], $main);
    }
    return $code === 0 && preg_match('/^([^:\n]+):(\d+):/', $hit, $m) ? "{$m[1]}:{$m[2]}" : null;
}

/** Remove the sibling links of a run that no checkout of it needs any more. Only links are removed. */
function drop_sibling_links(string $ws, array $config, string $dir, array &$run): void
{
    $needed = [];
    foreach (array_keys((array) ($run['worktrees'] ?? [])) as $repo) {
        $entry = repo_entry($config, (string) $repo);
        if ($entry !== null) {
            $needed += sibling_refs($config, (string) $repo, "$ws/{$entry['path']}");
        }
    }
    foreach ((array) ($run['sibling_links'] ?? []) as $name => $rel) {
        if (!isset($needed[$name]) && is_link("$ws/$rel")) {
            unlink("$ws/$rel");
            unset($run['sibling_links'][$name]);
        }
    }
}

function cmd_work(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    [$slug, $repo] = ($opts['_'] ?? []) + [null, null];
    if ($slug === null || $repo === null) {
        stop('usage: muster work <slug> <repo> [--branch <name>] [--from <ref>], or --remove', 2);
    }
    $entry = repo_entry($config, (string) $repo) ?? stop("$repo is not a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
    $dir = find_run($ws, (string) $slug) ?? stop("no run called $slug. Create it with: muster run $slug --repo $repo", 2);
    $main = "$ws/{$entry['path']}";
    $path = "$dir/work/$repo";
    $rel = substr($path, strlen($ws) + 1);
    $run = read_json("$dir/run.json");

    if (!empty($opts['remove'])) {
        if (!is_dir($path)) {
            out("nothing  $rel is not there");
        } else {
            if (run(['git', 'status', '--porcelain'], $path)[1] !== '') {
                stop("$rel has uncommitted changes. Commit them or discard them yourself; a task's work is not removed for you.");
            }
            [$code, $output] = run(['git', 'worktree', 'remove', $path], $main);
            if ($code !== 0) {
                stop("git could not remove the checkout: $output");
            }
            out("removed  $rel (its branch is kept)");
        }
        unset($run['worktrees'][$repo]);
        drop_sibling_links($ws, $config, $dir, $run);
        write_json("$dir/run.json", $run);
        return 0;
    }
    $wasLink = is_link($path);
    if ($wasLink) {
        // A link put here for another checkout of this task: the repo now gets a checkout of its own.
        unlink($path);
        unset($run['sibling_links'][$repo]);
    }
    if (is_dir($path)) {
        out("exists   $rel");
        return 0;
    }
    $from = (string) ($opts['from'] ?? $config['base_branch'] ?? 'HEAD');
    if (run(['git', 'rev-parse', '--verify', '-q', "$from^{commit}"], $main)[0] !== 0) {
        stop("$from is not a commit in $repo. Name the starting point with --from <ref>.", 2);
    }
    @mkdir(dirname($path), 0777, true);
    // --branch can be repeated for `muster init`; here the last one named is the task's branch.
    $named = (array) ($opts['branch'] ?? []);
    $branch = $named ? (string) end($named) : null;
    if ($branch === null) {
        $cmd = ['git', 'worktree', 'add', '-q', '--detach', $path, $from];
    } elseif (run(['git', 'rev-parse', '--verify', '-q', "refs/heads/$branch"], $main)[0] === 0) {
        $cmd = ['git', 'worktree', 'add', '-q', $path, $branch];
    } else {
        $cmd = ['git', 'worktree', 'add', '-q', '-b', $branch, $path, $from];
    }
    [$code, $output] = run($cmd, $main);
    if ($code !== 0) {
        stop("git could not make the checkout: $output");
    }
    $run['worktrees'][$repo] = $rel;
    $run['worktree_from'][$repo] = run(['git', 'rev-parse', 'HEAD'], $path)[1];
    write_json("$dir/run.json", $run);
    out("created  $rel" . ($branch !== null ? " on branch $branch" : ", detached") . " from $from" . ($wasLink ? '. It replaces the link to the main clone that another checkout of this task used' : ''));
    // A repo that reaches a sibling by `../<folder>` finds it beside the checkout too.
    foreach (sibling_refs($config, (string) $repo, $main) as $name => $where) {
        $other = repo_entry($config, $name);
        $link = "$dir/work/" . basename((string) $other['path']);
        $state = 'this task\'s own checkout of it is beside this one';
        if (!file_exists($link) && !is_link($link)) {
            if (!is_dir("$ws/{$other['path']}")) {
                $state = "$name is not cloned, so the path will not resolve here";
            } elseif (@symlink("$ws/{$other['path']}", $link)) {
                $run['sibling_links'][$name] = substr($link, strlen($ws) + 1);
                write_json("$dir/run.json", $run);
                $state = "linked beside this checkout to the main clone ({$other['path']}), as it stands there. If the task changes $name too: muster work $slug $name";
            } else {
                $state = 'a link beside this checkout could not be made, so the path will not resolve here';
            }
        } elseif (is_link($link)) {
            $state = "linked beside this checkout to the main clone ({$other['path']})";
        }
        out("sibling  $repo reaches $name by a relative path ($where): $state");
    }
    $port = fixed_port($main);
    if ($port !== null) {
        out("ports    $repo's own test site uses a fixed port ($port): it cannot run from two checkouts at once. Stop the other one first, or use muster env.");
    }
    [$lines, $install] = empty($opts['no-clone']) ? clone_packages($main, $path) : [[], true];
    foreach ($lines as $line) {
        out($line);
    }
    out('The task\'s checks, gate and site use this checkout. ' . ($install
        ? 'Install its packages with: muster prepare ' . $repo . ' --dir-repo ' . $rel
        : 'Its packages were cloned from the main checkout, so no install is needed.'));
    return 0;
}

// ---------------------------------------------------------------- the Node site

function node_settings(string $ws, array $config): array
{
    $env = $config['env'] ?? [];
    $app = repo_entry($config, (string) ($env['app'] ?? ''))
        ?? stop('"app" in "env" names ' . json_encode($env['app'] ?? null) . ', which is not a repo of this project. Repos: ' . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
    $serve = trim((string) ($env['serve'] ?? ''));
    if ($serve === '') {
        stop('a Node site needs "serve" in "env": the command that starts the app, for example "node dist/server.js"', 2);
    }
    $database = $env['database'] ?? null;
    if ($database !== null && !preg_match('/^postgres:\d+(\.\d+)*(-[a-z0-9.]+)?$/', (string) $database)) {
        stop('the database image in "env" must be written out with its version (for example postgres:16-alpine), not "' . $database . '". A Node site\'s built-in database is Postgres.', 2);
    }
    $extra = [];
    foreach ((array) ($env['environment'] ?? []) as $key => $value) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $key)) {
            stop('a name in "environment" in "env" must be a variable name; got ' . json_encode((string) $key), 2);
        }
        if (preg_match_all('/\{[a-z_]+\}/', (string) $value, $found) && array_diff($found[0], NODE_PLACEHOLDERS)) {
            stop("unknown placeholder in \"environment\" for $key. The ones a Node site has: " . implode(', ', NODE_PLACEHOLDERS), 2);
        }
        $extra[(string) $key] = (string) $value;
    }
    if (!preg_match('/^(\d+)-(\d+)$/', (string) ($env['ports'] ?? '8800-8899'), $m) || (int) $m[1] > (int) $m[2]) {
        stop('"ports" in "env" is a range such as 8800-8899', 2);
    }
    return ['app' => $app['name'], 'serve' => $serve, 'health' => '/' . ltrim((string) ($env['health'] ?? '/'), '/'), 'database' => $database,
        'environment' => $extra, 'ports' => [(int) $m[1], (int) $m[2]], 'max_sites' => max(1, (int) ($env['max_sites'] ?? 3)),
        'install' => array_values((array) ($env['install'] ?? $config['setup'][$app['name']] ?? [])), 'build' => array_values((array) ($env['build'] ?? []))];
}

function pid_alive(?int $pid): bool
{
    return $pid !== null && $pid > 1 && run(['kill', '-0', (string) $pid])[0] === 0;
}

/** The Node sites of this workspace that are up: run folder => its "env" record. */
function node_sites(string $ws): array
{
    $sites = [];
    foreach (glob("$ws/runs/*/run.json") ?: [] as $file) {
        $env = read_json($file)['env'] ?? [];
        if (($env['stack'] ?? null) === 'node' && pid_alive((int) ($env['pid'] ?? 0))) {
            $sites[dirname($file)] = $env;
        }
    }
    return $sites;
}

/**
 * A task's own Postgres server. One server per task, not one database per task in a shared server: roles
 * belong to the server, so two tasks whose tests make the same role would meet in a shared one.
 */
function node_pg(string $ws, string $database, int $port = 0): array
{
    $secret = env_secret($ws);
    return ['name' => "muster-{$secret['workspace_id']}-pg-$database", 'id' => $secret['workspace_id'], 'password' => $secret['db_password'], 'port' => $port];
}

function node_db_url(array $pg, string $database, bool $masked = false): string
{
    return 'postgres://muster:' . ($masked ? '****' : $pg['password']) . "@127.0.0.1:{$pg['port']}/$database";
}

/** The settings a site's app runs with. $masked hides every secret value, for printing. */
function node_environment(array $settings, array $pg, array $site, bool $masked = false): array
{
    $fill = ['{port}' => (string) $site['port'], '{address}' => $site['address'], '{db_name}' => $site['database'],
        '{db_url}' => node_db_url($pg, $site['database'], $masked), '{test_db_url}' => node_db_url($pg, $site['database'] . '_test', $masked),
        '{secret}' => $masked ? '****' : $site['secret']];
    $vars = array_map(fn ($v) => strtr($v, $fill), $settings['environment']);
    if ($settings['database'] !== null) {
        $vars['MUSTER_TEST_DATABASE_URL'] = node_db_url($pg, $site['database'] . '_test', $masked);
    }
    return $vars;
}

/** What a task's checks get from its site: the scratch database, when the site is up. */
function task_site_env(string $ws, array $config, ?array $run): array
{
    $env = $run['env'] ?? [];
    if (($env['stack'] ?? null) !== 'node' || !pid_alive((int) ($env['pid'] ?? 0)) || empty($config['env']['database'])) {
        return [];
    }
    return ['MUSTER_TEST_DATABASE_URL' => node_db_url(node_pg($ws, (string) $env['database'], (int) ($env['pg_port'] ?? 0)), $env['database'] . '_test')];
}

function node_pg_up(array $settings, array &$pg): void
{
    need_docker();
    [, $state] = docker('ps', '-a', '--filter', "name=^{$pg['name']}$", '--format', '{{.State}}');
    if ($state === '') {
        for ($port = 55500, $code = 1, $out = ''; $port < 55600 && $code !== 0; $port++) {
            if (!port_is_free($port)) {
                continue;
            }
            // Two tasks started at the same moment can pick the same port: the one that loses takes the next.
            [$code, $out] = docker('run', '-d', '--name', $pg['name'], '--label', "muster.workspace={$pg['id']}", '--label', 'muster.kind=node-db',
                '-e', 'POSTGRES_USER=muster', '-e', 'POSTGRES_PASSWORD=' . $pg['password'], '-p', "127.0.0.1:$port:5432", (string) $settings['database']);
            if ($code !== 0) {
                docker('rm', '-f', '-v', $pg['name']);
                if (!str_contains($out, 'port is already allocated') && !str_contains($out, 'address already in use')) {
                    break;
                }
            }
        }
        if ($code !== 0) {
            stop("the task's Postgres could not be started:\n" . substr($out, -800));
        }
    } elseif ($state !== 'running') {
        docker('start', $pg['name']);
    }
    // Over TCP, not the socket: while the image sets itself up, a temporary server answers on the socket only and then stops.
    $pg['port'] = preg_match('/:(\d+)\s*$/m', docker('port', $pg['name'], '5432/tcp')[1], $m) ? (int) $m[1] : 0;
    if ($pg['port'] === 0 || !wait_until(fn () => docker('exec', $pg['name'], 'psql', '-h', '127.0.0.1', '-U', 'muster', '-d', 'postgres', '-Atc', 'select 1')[0] === 0, 90)) {
        stop("the task's Postgres did not become ready in 90 seconds. See: docker logs {$pg['name']}");
    }
}

function node_stop(array $env): void
{
    $pid = (int) ($env['pid'] ?? 0);
    if (pid_alive($pid)) {
        run(['pkill', '-TERM', '-P', (string) $pid]);
        run(['kill', '-TERM', (string) $pid]);
        if (!wait_until(fn () => !pid_alive($pid), 10)) {
            run(['kill', '-KILL', (string) $pid]);
        }
    }
}

function cmd_env_node(string $ws, array $config, string $action, array $opts): int
{
    $settings = node_settings($ws, $config);
    $rel = fn (string $path): string => substr($path, strlen($ws) + 1);

    if ($action === 'list') {
        $sites = node_sites($ws);
        foreach ($sites as $dir => $env) {
            out(sprintf('%-34s %s  pid %d  database %s', basename($dir), $env['address'], $env['pid'], $env['database'] ?? 'none'));
        }
        out($sites ? '' : 'No Node site of this workspace is running.');
        return 0;
    }
    if ($action === 'down' && !empty($opts['all'])) {
        foreach (node_sites($ws) as $dir => $env) {
            node_stop($env);
            $run = read_json("$dir/run.json");
            unset($run['env']);
            write_json("$dir/run.json", $run);
        }
        $id = env_secret($ws)['workspace_id'];
        foreach (array_filter(explode("\n", docker('ps', '-aq', '--filter', "label=muster.workspace=$id", '--filter', 'label=muster.kind=node-db')[1])) as $container) {
            docker('rm', '-f', '-v', $container);
        }
        out('Stopped every Node site of this workspace and removed every task\'s Postgres with its data. The downloaded image is kept.');
        return 0;
    }

    $slug = $opts['_'][1] ?? stop("which run? muster env $action <slug>", 2);
    $dir = find_run($ws, (string) $slug) ?? stop("no run called $slug under runs/. Create it with: muster run $slug --repo {$settings['app']}", 2);
    $run = read_json("$dir/run.json");
    $cwd = task_checkout($ws, $config, $settings['app'], $run);
    $short = trim((string) preg_replace('/^\d{4}-\d{2}-\d{2}-/', '', basename($dir)), '-');
    $database = substr((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($short)), 0, 50);
    $state = "$dir/env";
    $pg = node_pg($ws, $database, (int) ($run['env']['pg_port'] ?? 0));
    $up = ($run['env']['stack'] ?? null) === 'node' && pid_alive((int) ($run['env']['pid'] ?? 0));

    if ($action === 'up') {
        if ($up) {
            out("The site of this task is already running. Nothing was started.");
            out($run['env']['address']);
            return 0;
        }
        $taken = array_column(node_sites($ws), 'port');
        $port = null;
        for ($p = $settings['ports'][0]; $p <= $settings['ports'][1]; $p++) {
            if (!in_array($p, $taken, true) && port_is_free($p)) {
                $port = $p;
                break;
            }
        }
        if ($port === null) {
            stop("no free port in {$settings['ports'][0]}-{$settings['ports'][1]}. Stop a site (muster env list), or widen \"ports\" in \"env\".");
        }
        $dry = !empty($opts['dry-run']);
        if (!$dry && count($taken) >= $settings['max_sites']) {
            stop(count($taken) . " sites are running, and \"max_sites\" is {$settings['max_sites']}. Stop one first: muster env list, then muster env down <slug>.");
        }
        if ($pg['port'] === 0 && $dry) {
            for ($pg['port'] = 55500; $pg['port'] < 55600 && !port_is_free($pg['port']); $pg['port']++);
        }
        $site = ['port' => $port, 'address' => "http://127.0.0.1:$port", 'database' => $database, 'secret' => ''];
        if ($dry) {
            out('PLAN  checkout   ' . $rel($cwd));
            out("PLAN  address    {$site['address']}  (health: {$settings['health']})");
            out($settings['database'] !== null ? "PLAN  database   $database, and $database" . "_test as the scratch one for tests, in this task's own {$settings['database']}" : 'PLAN  database   none');
            foreach (array_merge(is_dir("$cwd/node_modules") ? [] : $settings['install'], $settings['build']) as $line) {
                out("PLAN  before     $line");
            }
            out("PLAN  start      {$settings['serve']}");
            foreach (node_environment($settings, $pg, $site, true) as $key => $value) {
                out("PLAN  setting    $key=$value");
            }
            out('This was a dry run: nothing was started.');
            return 0;
        }
        [$hasNode, $version] = run(['node', '-v']);
        if ($hasNode !== 0) {
            stop('node is not installed on this machine. A Node site runs with the Node that is here.');
        }
        if ($settings['database'] !== null) {
            node_pg_up($settings, $pg);
            foreach ([$database, $database . '_test'] as $name) {
                if (!str_contains(docker('exec', $pg['name'], 'psql', '-h', '127.0.0.1', '-U', 'muster', '-d', 'postgres', '-Atc', "select 1 from pg_database where datname='$name'")[1], '1')
                    && docker('exec', $pg['name'], 'createdb', '-h', '127.0.0.1', '-U', 'muster', $name)[0] !== 0) {
                    stop("the database $name could not be created. See: docker logs {$pg['name']}");
                }
            }
        }
        @mkdir($state, 0777, true);
        if (!is_file("$state/secret")) {
            file_put_contents("$state/secret", base64_encode(random_bytes(32)));
            chmod("$state/secret", 0600);
        }
        $site['secret'] = (string) file_get_contents("$state/secret");
        $vars = array_merge(getenv(), node_environment($settings, $pg, $site));
        foreach (array_merge(is_dir("$cwd/node_modules") ? [] : $settings['install'], $settings['build']) as $line) {
            if (run_logged((string) $line, $cwd, "$state/prepare.log", 1800, true, $vars) !== 0) {
                stop("a line failed before the start: $line\n" . implode("\n", array_slice(explode("\n", rtrim((string) file_get_contents("$state/prepare.log"))), -15)));
            }
        }
        $p = proc_open(['sh', '-c', 'nohup sh -c ' . escapeshellarg('exec ' . $settings['serve']) . ' > ' . escapeshellarg("$state/server.log") . ' 2>&1 & echo $!'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $cwd, $vars);
        $pid = (int) trim((string) stream_get_contents($pipes[1]));
        proc_close($p);
        $answers = fn (): bool => ($s = http_status($site['address'] . $settings['health'])) >= 200 && $s < 400;
        if (!wait_until(fn () => !pid_alive($pid) || $answers(), 90) || !pid_alive($pid) || !$answers()) {
            node_stop(['pid' => $pid]);
            stop("the app did not answer {$site['address']}{$settings['health']}. Its log (" . $rel("$state/server.log") . "):\n"
                . implode("\n", array_slice(explode("\n", rtrim((string) @file_get_contents("$state/server.log"))), -15)));
        }
        $run['env'] = ['stack' => 'node', 'address' => $site['address'], 'port' => $port, 'pid' => $pid, 'database' => $settings['database'] !== null ? $database : null, 'pg_port' => $pg['port'],
            'checkout' => $rel($cwd), 'node' => $version, 'started' => date('c')];
        write_json("$dir/run.json", $run);
        out("Node $version, from " . $rel($cwd) . ($settings['database'] !== null ? ", database $database (scratch for tests: {$database}_test)" : '') . '. Log: ' . $rel("$state/server.log"));
        out($site['address']);
        return 0;
    }

    if ($action === 'down') {
        node_stop($run['env'] ?? []);
        if ($settings['database'] !== null && docker('ps', '-aq', '--filter', "name=^{$pg['name']}$")[1] !== '') {
            docker('rm', '-f', '-v', $pg['name']);
        }
        @unlink("$state/secret");
        unset($run['env']);
        write_json("$dir/run.json", $run);
        out('Stopped, and its Postgres is removed with its data. Other tasks are not touched.');
        return 0;
    }
    if (!$up) {
        stop("the site of this task is not running. Start it with: muster env up $slug");
    }
    $site = ['port' => $run['env']['port'], 'address' => $run['env']['address'], 'database' => $database, 'secret' => (string) @file_get_contents("$state/secret")];
    if ($action === 'logs') {
        out(implode("\n", array_slice(explode("\n", rtrim((string) @file_get_contents("$state/server.log"))), -(int) ($opts['lines'] ?? 60))));
        return 0;
    }
    if ($action === 'exec') {
        $command = $opts['--'] ?? stop('what should run? muster env exec <slug> -- <command>', 2);
        $p = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => STDOUT, 2 => STDERR], $pipes, $cwd, array_merge(getenv(), node_environment($settings, $pg, $site)));
        return is_resource($p) ? proc_close($p) : 127;
    }
    stop("unknown action: env $action. A Node site has up, down, list, logs and exec.", 2);
}
