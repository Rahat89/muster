<?php
/**
 * Setting a project up is judgement work: which branch the work happens on, what the project needs to
 * run, which of its scripts are real checks. A script that matches file names gets these wrong and nobody
 * notices. So `muster init` does only the mechanical part, then opens a coding tool, and the
 * `setup-project` skill does the rest there, with the developer, using the commands in this file as its
 * tools: they collect facts and record decisions, and decide nothing themselves.
 */
declare(strict_types=1);

namespace Muster;

const SETUP_SENTENCE = 'Set up this project.';
const SETUP_UPDATE_SENTENCE = 'Bring this project\'s setup up to date with the setup-project skill.';
const SETUP_PROMPT = 'Set up this project with the setup-project skill.';
/** The usual long-lived branches, in the order a developer looks for them. */
const USUAL_BRANCHES = ['main', 'master', 'dev', 'develop', 'development', 'staging', 'stage', 'release', 'production'];
/** Images a project's own CI or compose file starts, by the service they are. */
const SERVICE_IMAGES = ['postgres', 'postgis', 'mysql', 'mariadb', 'redis', 'valkey', 'mongo', 'elasticsearch', 'opensearch', 'rabbitmq', 'memcached', 'minio', 'mailhog', 'mailpit'];

/**
 * A clone's remote branches in the order worth reading: the default one, the usual long-lived ones, then
 * the rest by their last commit, newest first.
 */
function ordered_branches(string $dir): array
{
    [, $out] = run(['git', 'for-each-ref', '--sort=-committerdate', '--format=%(refname:short)|%(committerdate:relative)', 'refs/remotes/origin'], $dir);
    $when = [];
    foreach (array_filter(explode("\n", $out)) as $line) {
        [$ref, $date] = explode('|', $line, 2) + [1 => ''];
        if (str_starts_with($ref, 'origin/') && $ref !== 'origin/HEAD') {
            $when[substr($ref, 7)] = $date;
        }
    }
    [, $default] = remote_branches($dir);
    $first = array_values(array_unique(array_filter(array_merge([$default], USUAL_BRANCHES), fn ($b) => isset($when[$b]))));
    $rows = [];
    foreach (array_merge($first, array_diff(array_keys($when), $first)) as $branch) {
        $rows[] = ['name' => $branch, 'last_commit' => $when[$branch], 'default' => $branch === $default, 'usual' => in_array($branch, $first, true)];
    }
    return ['default' => $default, 'branches' => $rows];
}

/** The lowest version a requirement such as ">=22.3 <25" or "^8.1" asks for, or null. */
function lowest_version(string $wants): ?string
{
    return preg_match('/(\d+(?:\.\d+){0,2})/', $wants, $m) ? $m[1] : null;
}

function installed_version(array $command): ?string
{
    [$code, $out] = run($command, null, 10);
    return $code === 0 && preg_match('/(\d+\.\d+(?:\.\d+)?)/', $out, $m) ? $m[1] : null;
}

/**
 * What a repo needs from the machine before its code and checks can run, read from its own files: the
 * runtimes it names, its package manager, the services its CI or compose files start, the tools its
 * scripts call, and an env file it expects. Each with where the repo says so and how the machine stands.
 * Facts only: whether to install or start something is decided with the developer.
 */
/** Ports a developer's other projects expect to be free: a workspace's own service never takes one. */
const DEFAULT_PORTS = [80 => 'HTTP', 443 => 'HTTPS', 1433 => 'SQL Server', 3000 => 'a dev server', 3306 => 'MySQL and MariaDB', 5000 => 'a dev server', 5432 => 'Postgres',
    5672 => 'RabbitMQ', 6379 => 'Redis', 8000 => 'a dev server', 8080 => 'a dev server', 9200 => 'Elasticsearch', 11211 => 'Memcached', 27017 => 'MongoDB'];

/**
 * Containers named for this project (<project>-<service>, as the setup-project skill names them) that
 * publish a well-known default port on this machine: [['container', 'port', 'service']]. Empty when Docker
 * does not answer.
 */
function default_port_bindings(array $config): array
{
    $prefix = strtolower((string) preg_replace('/[^A-Za-z0-9_.-]+/', '-', (string) ($config['name'] ?? ''))) . '-';
    if ($prefix === '-') {
        return [];
    }
    [$code, $rows] = run(['docker', 'ps', '--format', "{{.Names}}\t{{.Ports}}"], null, 10);
    $found = [];
    foreach ($code === 0 ? explode("\n", $rows) : [] as $row) {
        [$name, $ports] = explode("\t", $row, 2) + [1 => ''];
        if (!str_starts_with(strtolower($name), $prefix)) {
            continue;
        }
        // A published port reads "<address>:<host port>-><container port>/tcp"; one that is not published has no arrow.
        preg_match_all('/:(\d+)->\d+/', $ports, $m);
        foreach (array_unique(array_map('intval', $m[1])) as $port) {
            if (isset(DEFAULT_PORTS[$port])) {
                $found[] = ['container' => $name, 'port' => $port, 'service' => DEFAULT_PORTS[$port]];
            }
        }
    }
    return $found;
}

function project_needs(string $dir): array
{
    $needs = [];
    $add = function (string $kind, string $need, string $wants, string $source, ?string $have, string $state) use (&$needs): void {
        $needs["$kind $need"] ??= ['kind' => $kind, 'need' => $need, 'wants' => $wants, 'source' => $source, 'have' => $have, 'state' => $state];
    };
    $runtime = function (string $need, string $wants, string $source, array $command) use ($add): void {
        $have = installed_version($command);
        $min = lowest_version($wants);
        $add('runtime', $need, $wants, $source, $have, $have === null ? 'missing' : ($min !== null && version_compare($have, $min, '<') ? 'older' : 'met'));
    };
    $package = read_json("$dir/package.json");
    $composer = read_json("$dir/composer.json");
    if (isset($package['engines']['node'])) {
        $runtime('node', (string) $package['engines']['node'], 'package.json', ['node', '-v']);
    } elseif (is_file("$dir/.nvmrc")) {
        $runtime('node', trim((string) file_get_contents("$dir/.nvmrc")), '.nvmrc', ['node', '-v']);
    } elseif ($package) {
        $runtime('node', 'any', 'package.json', ['node', '-v']);
    }
    if ($composer) {
        $runtime('php', (string) ($composer['require']['php'] ?? 'any'), 'composer.json', [PHP_BINARY, '-r', 'echo PHP_VERSION;']);
    }
    if (is_file("$dir/go.mod") && preg_match('/^go\s+(\S+)/m', (string) file_get_contents("$dir/go.mod"), $m)) {
        $runtime('go', '>=' . $m[1], 'go.mod', ['go', 'version']);
    }
    foreach (['pnpm-lock.yaml' => 'pnpm', 'yarn.lock' => 'yarn', 'bun.lockb' => 'bun', 'package-lock.json' => 'npm', 'composer.json' => 'composer'] as $file => $tool) {
        if (is_file("$dir/$file")) {
            $have = installed_version([$tool, '--version']);
            $add('manager', $tool, 'any', $file, $have, $have === null ? 'missing' : 'met');
        }
    }

    // Services: what the repo's own CI and compose files start is what its tests expect to find.
    // A container meets a need only when it is this workspace's own (named <workspace>-...) or publishes the
    // port the repo's file names. Another project's database on another port is not this project's.
    $listing = getenv('MUSTER_DOCKER_PS');
    [, $images] = $listing ? run(['sh', '-c', $listing], null, 10) : run(['docker', 'ps', '--format', '{{.Image}} {{.Names}} {{.Ports}}'], null, 10);
    $containers = [];
    foreach (explode("\n", (string) $images) as $row) {
        if (preg_match('~^(?:\S*/)?([\w-]+)[:@]?\S*\s+(\S+)\s*(.*)$~', trim($row), $c)) {
            preg_match_all('/:(\d+)->/', $c[3], $published);
            $containers[] = ['image' => $c[1], 'name' => $c[2], 'ports' => $published[1]];
        }
    }
    $workspace = basename(dirname($dir, 2));
    // Compose files first: a service the repo starts locally is local even when the hosted workflow starts it too.
    $files = array_merge(glob("$dir/{docker-compose,compose}*.y*ml", GLOB_BRACE) ?: [], glob("$dir/.github/workflows/*.y*ml") ?: []);
    foreach ($files as $file) {
        $lines = explode("\n", (string) file_get_contents($file));
        foreach ($lines as $i => $line) {
            if (!preg_match('~^\s*(?:-\s*)?image:\s*["\']?(?:[\w.-]+/)*([\w-]+)(?::([\w.-]+))?~', $line, $m) || !in_array($m[1], SERVICE_IMAGES, true) || isset($needs["service {$m[1]}"])) {
                continue;
            }
            // The host port the file publishes for this service, when it names one in the lines that follow.
            $port = null;
            for ($j = $i + 1; $j < min(count($lines), $i + 15) && !preg_match('~^\s*(?:-\s*)?image:~', $lines[$j]); $j++) {
                if (preg_match('~^\s*-\s*["\']?(?:[\d.]+:)?(\d+):\d+~', $lines[$j], $pm)) {
                    $port = $pm[1];
                    break;
                }
            }
            $same = array_values(array_filter($containers, fn ($c) => $c['image'] === $m[1]));
            $match = current(array_filter($same, fn ($c) => str_starts_with($c['name'], "$workspace-") || ($port !== null && in_array($port, $c['ports'], true)))) ?: null;
            $add('service', $m[1], $m[2] ?? 'any', substr($file, strlen($dir) + 1) . ':' . ($i + 1), $match['name'] ?? ($same[0]['name'] ?? null), $match ? 'running' : ($same ? 'other container' : 'not running'));
            $needs["service {$m[1]}"]['where'] = str_contains($file, '/.github/workflows/') ? 'hosted' : 'local';
            if ($port !== null) {
                $needs["service {$m[1]}"]['port'] = (int) $port;
            }
        }
    }

    // Tools the repo's scripts call.
    foreach (['package.json' => $package['scripts'] ?? [], 'composer.json' => $composer['scripts'] ?? []] as $file => $scripts) {
        foreach ((array) $scripts as $name => $script) {
            $text = is_array($script) ? implode(' ', array_map('strval', $script)) : (string) $script;
            foreach (['wp-env' => ['wp-env', '--version'], 'docker' => ['docker', '--version'], 'playwright' => null] as $tool => $command) {
                if (preg_match('/\b' . preg_quote($tool, '/') . '\b/', $text)) {
                    $have = $command === null ? null : installed_version($command);
                    $add('tool', $tool, 'any', "$file (script \"$name\")", $have, $command === null ? 'not checked' : ($have === null ? 'missing' : 'met'));
                }
            }
        }
    }
    foreach (['.env.example', '.env.sample', '.env.dist'] as $example) {
        if (is_file("$dir/$example")) {
            // Names are counted, never read out: an example file can hold a real value by mistake.
            $count = preg_match_all('/^\s*[A-Za-z_][A-Za-z0-9_]*\s*=/m', (string) file_get_contents("$dir/$example"));
            $add('file', '.env', "$count variable" . ($count === 1 ? '' : 's') . " named in $example", $example, is_file("$dir/.env") ? '.env' : null, is_file("$dir/.env") ? 'present' : 'missing');
            break;
        }
    }
    return array_values($needs);
}

/**
 * The roles a project of this shape is proposed to have, each with why and where it stands: "added",
 * "turned down" (with the developer's reason) or "missing". The developer decides; setup is not done while
 * one is missing, so no role is left out by silence.
 */
function proposed_fleet(array $config): array
{
    $repos = array_column($config['repos'] ?? [], 'name');
    $many = count($repos) > 1;
    $proposed = [];
    foreach ($repos as $repo) {
        $proposed["build-$repo"] = ['build', $repo, "writes the changes in $repo, tests first, so the session you talk to plans and reads results"];
    }
    $proposed['review'] = ['review', null, 'reads every change against its brief before it lands; the one who built never reviews'];
    foreach ($repos as $repo) {
        $proposed["qa-$repo"] = ['qa', $repo, "tests a finished change in $repo the way a user or a client meets it, with screenshots or output as proof"];
    }
    $proposed['qa-head'] = ['qa-head', null, 'decides what a change needs tested, hands it to the QA roles' . ($many ? ', owns the check that crosses repos' : '') . ', and gives one verdict'];
    $proposed['collect'] = ['collect', null, 'finds, reads and counts on a cheaper model, with sources and no verdicts'];
    $proposed['research'] = ['research', null, 'answers a question or prepares a decision: today\'s behaviour, the options with their cost, a recommendation'];
    $skipped = (array) ($config['fleet_skipped'] ?? []);
    $roles = [];
    foreach ($proposed as $name => [$kind, $repo, $why]) {
        $state = isset($config['roles'][$name]) ? 'added' : (isset($skipped[$name]) ? 'turned down' : 'missing');
        $roles[] = ['name' => $name, 'role' => $kind, 'repo' => $repo, 'why' => $why, 'state' => $state,
            'model' => $config['roles'][$name]['model'] ?? null, 'reason' => $skipped[$name] ?? null,
            'add' => 'muster role add ' . $kind . ($repo !== null ? " --repo $repo" : '') . ' --model <model id>'];
    }
    return $roles;
}

/** What still stands between a project and "set up": the lines to show, empty when nothing is missing. */
function setup_missing(string $ws, array $config): array
{
    $missing = [];
    $accepted = (array) ($config['setup_accepted'] ?? []);
    $open = array_column(array_filter(proposed_fleet($config), fn ($r) => $r['state'] === 'missing'), 'name');
    if ($open) {
        $missing[] = 'the fleet is not settled: ' . implode(', ', $open) . (count($open) === 1 ? ' is' : ' are') . ' neither added nor turned down (muster setup fleet)';
    }
    foreach ($config['repos'] ?? [] as $repo) {
        if (!is_dir("$ws/{$repo['path']}")) {
            $missing[] = "{$repo['name']} is not cloned";
            continue;
        }
        if (empty($repo['base'])) {
            $missing[] = "no working branch is recorded for {$repo['name']}: muster setup branch {$repo['name']} <branch>";
        }
        if (!is_file("$ws/project/cards/{$repo['name']}.md")) {
            $missing[] = "no card was written for {$repo['name']} (project/cards/{$repo['name']}.md): the read-project skill writes it";
        }
        // Checks: saved, and seen passing at the repo's commit. Each can be accepted by the developer with a reason.
        $name = $repo['name'];
        if (empty($config['checks'][$name])) {
            if (!isset($accepted["checks:$name"])) {
                $missing[] = "no checks are saved for $name (muster propose $name). To go on without: muster setup accept checks:$name --reason \"<why>\"";
            }
        } elseif (!isset($accepted["pass:$name"])) {
            $why = '';
            $best = pass_at_head($ws, $config, $name, "$ws/{$repo['path']}", $why);
            if ($best !== 'full') {
                $missing[] = "$name has no full pass of its checks at its commit (" . ($best === null ? 'no pass' : "best is $best") . "): muster check $name --level full. To go on without: muster setup accept pass:$name --reason \"<why>\"";
            }
        }
    }
    // A role is only as good as what it knows about this project.
    foreach (array_keys((array) ($config['roles'] ?? [])) as $name) {
        $notes = isset($accepted["role:$name"]) ? null : role_notes_state($ws, $config, (string) $name);
        if ($notes !== null && $notes['state'] !== 'ok') {
            $missing[] = "the role $name has " . ($notes['state'] === 'no notes' ? 'no notes' : 'notes that do not pass (' . $notes['state'] . ')') . ": write them from the repo with muster role brief $name, then muster role check $name. To go on without: muster setup accept role:$name --reason \"<why>\"";
        }
    }
    // The bench: tried once, so nobody finds out mid-task that the site does not start.
    $untried = array_keys(array_filter(bench_parts($config), fn ($p) => $p['state'] === 'not tried'));
    if (array_intersect($untried, ['site', 'browser'])) {
        $missing[] = 'the bench was never tried (the test site started once, a headless browser looked for): muster setup bench run';
    }
    foreach (array_diff($untried, ['site', 'browser']) as $name) {
        $missing[] = "nobody has run the start line of $name: run it once, then muster setup bench record $name ok|failed|not-available --note \"<what you saw>\"";
    }
    $open = practice_open($config);
    if ($open) {
        $missing[] = 'the project\'s practice is not settled for: ' . implode(', ', $open) . '. Settle each from the project\'s own rules (muster practice set <key> <value> --source "<file>:<line>"), or keep Muster\'s default on the developer\'s word (muster practice keep)';
    }
    // A role whose file names a skill this workspace does not hand is a role that cannot work.
    $skills = array_keys(skill_sources($ws));
    foreach ((array) ($config['roles'] ?? []) as $name => $role) {
        $front = (string) @file_get_contents(core_dir() . '/templates/agents/' . ($role['role'] ?? '') . '.md');
        if (preg_match('/^skills:[ \t]*(.+)$/m', $front, $m)) {
            foreach (array_filter(array_map('trim', explode(',', $m[1]))) as $skill) {
                if (!in_array($skill, $skills, true)) {
                    $missing[] = "the role $name follows the skill $skill, which this workspace does not have (switched off in \"skills_off\", or a draft): muster skill list";
                }
            }
        }
    }
    return $missing;
}

/** Stop a task from starting in a project whose setup was begun and not finished. */
function setup_gate(array $config): void
{
    if (($config['setup_project']['state'] ?? null) === 'pending') {
        stop('This project is not set up yet, so no task can start. Open Claude Code or Codex in this folder and say: ' . SETUP_SENTENCE . ' See what is missing: muster setup status', 1);
    }
}

/** Open a coding tool in the workspace with its first sentence already given. Returns false when it could not start. */
function open_tool(string $ws, string $tool): bool
{
    $override = getenv('MUSTER_OPEN_COMMAND');
    $command = $override !== false && $override !== '' ? array_merge(preg_split('/\s+/', trim($override)) ?: [], [SETUP_PROMPT]) : [$tool === 'codex' ? 'codex' : 'claude', SETUP_PROMPT];
    $p = @proc_open($command, [STDIN, STDOUT, STDERR], $pipes, $ws);
    if (!is_resource($p)) {
        return false;
    }
    proc_close($p);
    return true;
}

/** `muster init` with no flags: the repo links, then the coding tool. Everything else is the setup-project skill's. */
function ask_init(string $ws, array $opts): int
{
    out('Muster: a new workspace in ' . $ws);
    out('This step only clones the repos and writes the skills. The setup itself happens in your coding tool, with you.');
    out('');
    $urls = (array) ($opts['repo'] ?? []);
    while (!isset($opts['repo']) && ($link = ask_default('Repo link (Enter when you have given them all)')) !== '') {
        $urls[] = $link;
    }
    if (!$urls) {
        stop('at least one repo is needed', 2);
    }
    $entries = [];
    foreach ($urls as $url) {
        $repo = repo_name((string) $url);
        if (isset($entries[$repo])) {
            stop("two repos would be called $repo", 2);
        }
        $entries[$repo] = ['name' => $repo, 'url' => $url, 'path' => "repos/$repo"];
    }
    ob_start();
    create_workspace($ws, (string) ($opts['name'] ?? basename($ws)), $entries, ['website' => null, 'blog' => null, 'docs' => null], array_keys(TOOLS), 'setup', true);
    $lines = array_filter(explode("\n", (string) ob_get_clean()), fn ($l) => preg_match('/^(cloned|exists|FAILED)/', $l));
    foreach ($lines as $line) {
        out($line);
    }
    $config = read_json("$ws/project/muster.json");
    $config['setup_project'] = ['state' => 'pending', 'started' => date('c')];
    save_config($ws, $config);

    out('');
    out('The workspace is written for Claude Code, Codex, Gemini and Cursor. The setup-project skill is in each.');
    $tool = strtolower(ask_default('Open one here now and start the setup? (claude, codex, or no)', 'claude'));
    if (in_array($tool, ['claude', 'codex'], true)) {
        out("Opening $tool. It reads the repos, asks you what it cannot find, and sets the project up with you.");
        if (open_tool($ws, $tool)) {
            return 0;
        }
        out("$tool could not be started from here.");
    }
    out('');
    out('When you are ready, open your coding tool in this folder and say: ' . SETUP_SENTENCE);
    out('No task can start in this project before that is done.');
    return 0;
}

function cmd_setup(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $args = $opts['_'] ?? [];
    $action = $args[0] ?? 'status';
    $json = fn (array $data) => out((string) json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $repoDir = function (?string $name) use ($ws, $config): array {
        $entry = repo_entry($config, (string) $name) ?? stop(($name === null ? 'which repo?' : "$name is not a repo of this project.") . ' Repos: ' . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
        if (!is_dir("$ws/{$entry['path']}")) {
            stop("{$entry['name']} is not cloned at {$entry['path']}");
        }
        return [$entry['name'], "$ws/{$entry['path']}"];
    };

    if ($action === 'branches') {
        [$repo, $dir] = $repoDir($args[1] ?? null);
        $list = ordered_branches($dir);
        if (!empty($opts['json'])) {
            $json(['repo' => $repo] + $list);
            return 0;
        }
        $shown = empty($opts['all']) ? 10 : count($list['branches']);
        foreach (array_slice($list['branches'], 0, $shown) as $i => $b) {
            out(sprintf('%3d  %-32s %s', $i + 1, $b['name'], $b['default'] ? 'the default' : $b['last_commit']));
        }
        if ($shown < count($list['branches'])) {
            out('     and ' . (count($list['branches']) - $shown) . ' more: muster setup branches ' . $repo . ' --all');
        }
        return 0;
    }

    if ($action === 'branch') {
        [$repo, $dir] = $repoDir($args[1] ?? null);
        $branch = (string) ($args[2] ?? stop("which branch? muster setup branch $repo <branch>", 2));
        use_branch($dir, $repo, $branch);
        foreach ($config['repos'] as $i => $entry) {
            if ($entry['name'] === $repo) {
                $config['repos'][$i]['base'] = $branch;
            }
        }
        save_config($ws, $config);
        out("branch   $repo is on $branch, recorded as its base: ahead, behind and merged are counted against it");
        return 0;
    }

    if ($action === 'needs') {
        $only = $args[1] ?? null;
        $all = [];
        foreach ($config['repos'] ?? [] as $entry) {
            if (($only === null || $only === $entry['name']) && is_dir("$ws/{$entry['path']}")) {
                $all[$entry['name']] = project_needs("$ws/{$entry['path']}");
            }
        }
        $onDefault = default_port_bindings($config);
        if (!empty($opts['json'])) {
            $json($all + ($onDefault ? ['_default_ports' => $onDefault] : []));
            return 0;
        }
        foreach ($all as $repo => $needs) {
            out("$repo:");
            foreach ($needs as $n) {
                out(sprintf('  %-8s %-10s %-22s %-14s %s', $n['kind'], $n['need'], $n['wants'], $n['state'] . ($n['have'] && $n['kind'] !== 'file' ? " ({$n['have']})" : ''), $n['source']));
            }
            foreach (array_filter($needs, fn ($n) => ($n['where'] ?? null) === 'hosted') as $n) {
                out("  {$n['need']} is started only by the hosted workflow ({$n['source']}): start it here only if a local script uses it.");
            }
            foreach (array_filter($needs, fn ($n) => $n['state'] === 'other container') as $n) {
                out("  {$n['need']}: the container {$n['have']} runs this image but is not this project's (another name, another port). It does not meet the need.");
            }
            out($needs ? '' : "  nothing was found in its own files\n");
        }
        foreach ($onDefault as $one) {
            out("WARN     {$one['container']} publishes port {$one['port']} on this machine, the default port of {$one['service']}. That port belongs to the developer's other projects."
                . ' Start the service again on a high port of this workspace\'s own that is free, and put its address in the workspace\'s .env (or adapt the test fixture\'s config from the workspace side, not in the repo).');
        }
        out('Read from the repos\' own files. A need Muster did not find can still exist: read the repo\'s readme and CI.');
        return 0;
    }

    if ($action === 'fleet') {
        if (isset($opts['skip'])) {
            $name = (string) (is_array($opts['skip']) ? end($opts['skip']) : $opts['skip']);
            if (!in_array($name, array_column(proposed_fleet($config), 'name'), true)) {
                stop("$name is not a proposed role. See: muster setup fleet", 2);
            }
            $reason = trim((string) (is_array($opts['reason'] ?? '') ? end($opts['reason']) : ($opts['reason'] ?? '')));
            if ($reason === '' || $reason === '1') {
                stop("turning a role down needs the developer's reason: muster setup fleet --skip $name --reason \"<why this project does not need it>\"", 2);
            }
            $config['fleet_skipped'][$name] = $reason;
            save_config($ws, $config);
            out("fleet    $name is turned down: $reason");
            return 0;
        }
        $roles = proposed_fleet($config);
        if (!empty($opts['json'])) {
            $json(['roles' => $roles]);
            return 0;
        }
        foreach ($roles as $r) {
            out(sprintf('  %-28s %-12s %s', $r['name'], $r['state'], $r['state'] === 'turned down' ? $r['reason'] : ($r['state'] === 'added' ? ($r['model'] ?? 'the session\'s model') : $r['why'])));
        }
        $open = array_filter($roles, fn ($r) => $r['state'] === 'missing');
        out($open ? 'Add one: muster role add <role> [--repo <repo>] --model <model id>. Turn one down: muster setup fleet --skip <name> --reason "<why>".'
            : 'The fleet is settled. What each role must know about this project goes in project/roles/<name>.md.');
        return 0;
    }

    if ($action === 'aim') {
        $aim = trim(implode(' ', array_slice($args, 1)));
        if ($aim === '') {
            out('First aim: ' . (trim((string) ($config['aim'] ?? '')) ?: 'not set. In the developer\'s own words: muster setup aim "<what matters most in this project>"'));
            return 0;
        }
        $config['aim'] = $aim;
        save_config($ws, $config);
        sync_generated($ws, $config['tools'] ?? ['claude'], false, false);
        out("aim      $aim");
        out('         Every role\'s file carries it, and muster context prints it first.');
        return 0;
    }

    if ($action === 'bench') {
        return cmd_setup_bench($ws, $config, $args, $opts);
    }

    if ($action === 'accept') {
        $key = (string) ($args[1] ?? stop('accept what? muster setup accept <checks:<repo>|pass:<repo>|role:<name>> --reason "<why>"', 2));
        if (!preg_match('/^(checks|pass|role):(.+)$/', $key, $m) || ($m[1] === 'role' ? !isset($config['roles'][$m[2]]) : repo_entry($config, $m[2]) === null)) {
            stop("$key is not something setup can accept. It is checks:<repo> (no checks saved), pass:<repo> (no full pass yet) or role:<name> (no notes that pass yet), with a repo or a role of this project.", 2);
        }
        $reason = trim((string) ($opts['reason'] ?? ''));
        if ($reason === '' || $reason === '1') {
            stop("accepting needs the developer's reason: muster setup accept $key --reason \"<why>\"", 2);
        }
        $config['setup_accepted'][$key] = $reason;
        save_config($ws, $config);
        out("accepted $key: $reason");
        return 0;
    }

    if ($action === 'done') {
        $missing = setup_missing($ws, $config);
        if ($missing) {
            out('The project is not set up yet:');
            foreach ($missing as $line) {
                out("  - $line");
            }
            return 1;
        }
        $config['setup_project'] = ['state' => 'done', 'done' => date('c')] + (array) ($config['setup_project'] ?? []);
        save_config($ws, $config);
        $bad = array_keys(array_filter(bench_parts($config), fn ($p) => in_array($p['state'], ['failed', 'not available'], true)));
        if ($bad) {
            out('Not available on this machine, so what needs it is reported as not tested: ' . implode(', ', $bad) . ' (muster setup bench).');
        }
        out('The project is set up. A task can start: say it to your coding tool in one sentence.');
        return 0;
    }

    if ($action !== 'status') {
        stop("unknown action: setup $action. Use status, branches <repo>, branch <repo> <branch>, needs [<repo>], fleet, aim, bench, accept, or done.", 2);
    }
    $state = $config['setup_project']['state'] ?? null;
    out('Setup: ' . ($state ?? 'not tracked for this workspace (it was made with flags)'));
    foreach (setup_missing($ws, $config) as $line) {
        out("  - $line");
    }
    if ($state === 'pending') {
        out('Open Claude Code or Codex in this folder and say: ' . SETUP_SENTENCE);
    }
    return 0;
}

// ---------------------------------------------------------------- the bench trial

/**
 * The parts of the bench with their recorded state. A part is "not tried" until a trial or a person
 * recorded it; "failed" and "not available" are answers, and QA then reports what needs that part as not
 * tested. Parts: site (the test site of "env"), browser (a headless browser on this machine), and
 * start:<repo> for each repo whose product is started its own way.
 */
function bench_parts(array $config): array
{
    $recorded = (array) ($config['bench'] ?? []);
    $parts = [];
    foreach (['site' => 'the test site starts', 'browser' => 'a headless browser is on this machine'] as $name => $what) {
        $parts[$name] = ['what' => $what] + (array) ($recorded[$name] ?? ['state' => 'not tried', 'note' => '']);
    }
    foreach (array_column($config['repos'] ?? [], 'name') as $repo) {
        $start = practice_for($config, $repo)['product_start'];
        if ($start['value'] !== PRACTICE['product_start']['default']) {
            // A recorded result holds only for the line it was recorded for.
            $was = (array) ($recorded["start:$repo"] ?? []);
            $parts["start:$repo"] = ['what' => "$repo starts with: {$start['value']}", 'line' => $start['value']]
                + (($was['line'] ?? null) === $start['value'] ? $was : ['state' => 'not tried', 'note' => 'run the line once and record what you saw']);
        }
    }
    return $parts;
}

/** Where a headless browser would be: [state, note]. */
function find_browser(): array
{
    $override = getenv('MUSTER_BROWSER_DIRS');
    $home = (string) getenv('HOME');
    $dirs = $override !== false && $override !== '' ? explode(PATH_SEPARATOR, $override)
        : array_filter([(string) getenv('PLAYWRIGHT_BROWSERS_PATH'), "$home/Library/Caches/ms-playwright", "$home/.cache/ms-playwright", "$home/.cache/puppeteer"]);
    foreach ($dirs as $dir) {
        foreach (glob("$dir/{chromium,chrome,firefox,webkit}*", GLOB_BRACE | GLOB_ONLYDIR) ?: [] as $found) {
            return ['ok', basename($found) . " in $dir"];
        }
    }
    if ($override === false || $override === '') {
        foreach (['/Applications/Google Chrome.app/Contents/MacOS/Google Chrome', '/Applications/Chromium.app/Contents/MacOS/Chromium'] as $app) {
            if (is_file($app)) {
                return ['ok', "no browser of a test tool was found, but $app can be started headless with its own profile (in Playwright: channel \"chrome\")"];
            }
        }
        foreach (['chromium', 'chromium-browser', 'google-chrome'] as $binary) {
            if (installed_version([$binary, '--version']) !== null) {
                return ['ok', "$binary is on the path and can be started headless"];
            }
        }
    }
    return ['not available', 'no headless browser was found. Get one with: npx playwright install chromium'];
}

/** Start the configured test site once for a throwaway run, and stop it: [state, note]. */
function try_site(string $ws, array $config): array
{
    if (!isset($config['env']['stack']) && empty($config['env']['up'])) {
        return ['not available', 'no test site is configured: "env" in project/muster.json takes a "stack" for the built-in one, or the project\'s own "up" and "down" commands'];
    }
    $dir = "$ws/runs/" . date('Y-m-d') . '-setup-bench';
    if (is_dir($dir)) {
        return ['failed', 'runs/' . basename($dir) . ' already exists from an earlier trial: look at it, remove it, and run the trial again'];
    }
    write_json("$dir/run.json", ['slug' => 'setup-bench', 'created' => date('c'), 'bench' => true, 'repos' => []]);
    $muster = [PHP_BINARY, core_dir() . '/bin/muster'];
    $timeout = (int) ($config['env']['timeout'] ?? 900);
    [$code, $output] = run(array_merge($muster, ['env', 'up', 'setup-bench', '--dir', $ws]), $ws, $timeout + 60);
    $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), fn ($l) => $l !== ''));
    $address = read_json("$dir/run.json")['env']['address'] ?? null;
    if ($address === null) {
        foreach (array_reverse($lines) as $line) {
            if (preg_match('~https?://\S+~', $line, $m)) {
                $address = $m[0];
                break;
            }
        }
    }
    [$downCode] = run(array_merge($muster, ['env', 'down', 'setup-bench', '--dir', $ws]), $ws, 300);
    // Only the folder this function made is removed, and only when the site was stopped.
    if ($downCode === 0 && !empty(read_json("$dir/run.json")['bench'])) {
        foreach (files_in($dir) as $abs) {
            @unlink($abs);
        }
        foreach (array_reverse(glob("$dir/{,*/,*/*/}", GLOB_BRACE | GLOB_ONLYDIR) ?: []) as $sub) {
            @rmdir($sub);
        }
        @rmdir($dir);
    }
    $kept = is_dir($dir) ? ' The trial\'s folder runs/' . basename($dir) . ' was kept: muster env down setup-bench did not succeed.' : '';
    if ($code !== 0) {
        return ['failed', ($lines ? end($lines) : "env up ended with exit $code") . $kept];
    }
    return ['ok', 'started' . ($address !== null ? " at $address" : '') . ' and stopped' . $kept];
}

function cmd_setup_bench(string $ws, array $config, array $args, array $opts): int
{
    $action = $args[1] ?? 'status';
    $states = ['ok', 'failed', 'not-available'];
    if ($action === 'record') {
        $name = (string) ($args[2] ?? stop('which part? muster setup bench record <part> <' . implode('|', $states) . '> --note "<what you saw>". Parts: ' . implode(', ', array_keys(bench_parts($config))), 2));
        $parts = bench_parts($config);
        if (!isset($parts[$name])) {
            stop("$name is not a part of this project's bench. Parts: " . implode(', ', array_keys($parts)), 2);
        }
        $state = (string) ($args[3] ?? '');
        if (!in_array($state, $states, true)) {
            stop("the result is one of: " . implode(', ', $states), 2);
        }
        $note = trim((string) ($opts['note'] ?? ''));
        if ($note === '' || $note === '1') {
            stop("a recorded part needs a note of what was seen: muster setup bench record $name $state --note \"<the command, what answered, how long it took>\"", 2);
        }
        $config['bench'][$name] = ['state' => str_replace('-', ' ', $state), 'note' => $note, 'at' => date('Y-m-d')] + (isset($parts[$name]['line']) ? ['line' => $parts[$name]['line']] : []);
    } elseif ($action === 'run') {
        out('Trying the bench: the test site is started once and stopped. This can take a few minutes the first time.');
        [$state, $note] = try_site($ws, $config);
        $config['bench']['site'] = ['state' => $state, 'note' => $note, 'at' => date('Y-m-d')];
        [$state, $note] = find_browser();
        $config['bench']['browser'] = ['state' => $state, 'note' => $note, 'at' => date('Y-m-d')];
    } elseif ($action !== 'status') {
        stop("unknown action: setup bench $action. Use run, record <part> <result> --note \"...\", or nothing to see the state.", 2);
    }
    if ($action !== 'status') {
        save_config($ws, $config);
        // The QA roles' files say what is not available.
        sync_generated($ws, $config['tools'] ?? ['claude'], false, false);
    }
    $parts = bench_parts($config);
    if (!empty($opts['json'])) {
        out((string) json_encode($parts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return 0;
    }
    foreach ($parts as $name => $part) {
        out(sprintf('  %-22s %-14s %s', $name, in_array($part['state'], ['ok', 'not tried'], true) ? $part['state'] : strtoupper($part['state']), $part['state'] === 'not tried' ? $part['what'] : $part['note']));
    }
    $untried = array_keys(array_filter($parts, fn ($p) => $p['state'] === 'not tried'));
    if (array_intersect($untried, ['site', 'browser'])) {
        out('Try the site and the browser: muster setup bench run');
    }
    foreach (array_diff($untried, ['site', 'browser']) as $name) {
        out("Run the line of $name once yourself, then: muster setup bench record $name ok|failed|not-available --note \"<what you saw>\"");
    }
    $bad = array_filter($parts, fn ($p) => in_array($p['state'], ['failed', 'not available'], true));
    if ($bad) {
        out('What is failed or not available is in the QA roles\' files: a check that needs it is reported as not tested, by name.');
    }
    return $action === 'run' && $bad ? 1 : 0;
}

/** The lines a QA role file carries about the bench: only what was tried. */
function bench_lines(array $config, ?string $repo): array
{
    $lines = [];
    foreach (bench_parts($config) as $name => $part) {
        if ($part['state'] === 'not tried' || (str_starts_with($name, 'start:') && $repo !== null && $name !== "start:$repo")) {
            continue;
        }
        $subject = ['site' => 'The test site', 'browser' => 'A headless browser'][$name] ?? ('`' . substr($name, 6) . '` (`' . ($part['line'] ?? '') . '`)');
        $at = isset($part['at']) ? " on {$part['at']}" : '';
        $lines[] = match ($part['state']) {
            'ok' => "- $subject: worked$at ({$part['note']}).",
            'failed' => "- $subject did not start$at ({$part['note']}). Until that is fixed, report every check that needs it as not tested, by name.",
            default => "- $subject is not available$at ({$part['note']}). Report every check that needs it as not tested, by name.",
        };
    }
    return $lines;
}
