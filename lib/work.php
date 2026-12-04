<?php
/**
 * The working loop's commands: roles, checks, run folders and the report page.
 */
declare(strict_types=1);

namespace Muster;

const VERDICTS = ['pass', 'notes', 'fail'];
const SEVERITIES = ['blocker', 'major', 'minor', 'note'];
const STATUSES = ['open', 'fixed', 'accepted', 'wontfix'];

function save_config(string $ws, array $config): void
{
    if (empty($config['roles'])) {
        $config['roles'] = new \stdClass();
    }
    write_json("$ws/project/muster.json", $config);
}

function repo_entry(array $config, string $name): ?array
{
    foreach ($config['repos'] ?? [] as $repo) {
        if ($repo['name'] === $name) {
            return $repo;
        }
    }
    return null;
}

// ---------------------------------------------------------------- roles

function known_roles(): array
{
    $roles = array_map(fn ($f) => basename($f, '.md'), glob(core_dir() . '/templates/agents/*.md') ?: []);
    sort($roles);
    return $roles;
}

/** The agent file for one role, from its template. The plain name is the name; the alias is extra. */
function render_role(string $name, array $role, array $config): ?string
{
    $template = @file_get_contents(core_dir() . "/templates/agents/{$role['role']}.md");
    if ($template === false || !preg_match('/^---\n(.*?)\n---\n(.*)$/s', $template, $m)) {
        return null;
    }
    [, $front, $body] = $m;
    $description = preg_match('/^description:[ \t]*(.+)$/m', $front, $d) ? trim($d[1]) : $role['role'];
    $extra = trim((string) preg_replace('/^description:.*\n?/m', '', $front));

    $repo = $role['repo'] ?? null;
    $path = $repo !== null ? (repo_entry($config, $repo)['path'] ?? "repos/$repo") : null;
    if ($repo !== null) {
        $description .= " Repo: $repo.";
    }
    if (!empty($role['alias'])) {
        $description .= " Also called {$role['alias']}.";
    }
    $scope = $repo !== null
        ? "You work only in `$path`. Read `project/cards/$repo.md` before opening files there, and follow that repo's own instruction files inside it."
        : 'You work across this project\'s repos. Read `project/cards/_project.md` first, then the card of each repo you touch, and follow each repo\'s own instruction files inside it.';
    if (!empty($role['alias'])) {
        $scope = "In this project you are also called {$role['alias']}. $scope";
    }

    $lines = ["name: $name", "description: $description"];
    if ($extra !== '') {
        $lines[] = $extra;
    }
    foreach (['model', 'effort'] as $key) {
        if (!empty($role[$key])) {
            $lines[] = "$key: {$role[$key]}";
        }
    }
    $body = strtr($body, ['{{scope}}' => $scope, '{{name}}' => $name, '{{project}}' => (string) ($config['name'] ?? ''), '{{repo}}' => (string) $repo]);
    return "---\n" . implode("\n", $lines) . "\n---\n" . $body;
}

/** Generated agent files for the project's roles: relative path => content. */
function role_files(string $ws): array
{
    $config = read_json("$ws/project/muster.json");
    $files = [];
    foreach ($config['roles'] ?? [] as $name => $role) {
        $content = is_array($role) ? render_role($name, $role, $config) : null;
        if ($content !== null) {
            $files[".claude/agents/$name.md"] = $content;
        }
    }
    return $files;
}

function cmd_role(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $args = $opts['_'] ?? [];
    $action = $args[0] ?? 'list';
    $roles = (array) ($config['roles'] ?? []);

    if ($action === 'list') {
        if (!$roles) {
            out('No roles yet. Add one with: muster role add <' . implode('|', known_roles()) . '> [--repo <repo>] [--alias <name>]');
        }
        foreach ($roles as $name => $role) {
            out(str_pad($name, 28) . str_pad($role['repo'] ?? 'all repos', 24) . ($role['alias'] ?? ''));
        }
        return 0;
    }

    if ($action === 'add') {
        $kind = $args[1] ?? stop('which role? One of: ' . implode(', ', known_roles()), 2);
        if (!in_array($kind, known_roles(), true)) {
            stop("unknown role: $kind. Known roles: " . implode(', ', known_roles()), 2);
        }
        $entry = ['role' => $kind];
        if (isset($opts['repo'])) {
            $repo = is_array($opts['repo']) ? end($opts['repo']) : $opts['repo'];
            if (repo_entry($config, $repo) === null) {
                stop("$repo is not a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
            }
            $entry['repo'] = $repo;
        }
        foreach (['alias', 'model', 'effort'] as $key) {
            if (isset($opts[$key]) && $opts[$key] !== '') {
                $entry[$key] = $opts[$key];
            }
        }
        $name = isset($entry['repo']) ? "$kind-{$entry['repo']}" : $kind;
        $roles[$name] = $entry;
        out("role     $name" . (isset($entry['alias']) ? " (alias {$entry['alias']})" : ''));
    } elseif ($action === 'remove') {
        $name = $args[1] ?? stop('which role? See: muster role list', 2);
        if (!isset($roles[$name])) {
            stop("no role called $name. See: muster role list", 2);
        }
        unset($roles[$name]);
        out("removed  role $name");
    } else {
        stop("unknown action: role $action. Use add, remove or list.", 2);
    }

    ksort($roles);
    $config['roles'] = $roles;
    save_config($ws, $config);
    $tools = $config['tools'] ?? ['claude'];
    foreach (sync_generated($ws, $tools, false, false) as $line) {
        out($line);
    }
    if (!in_array('claude', $tools, true)) {
        out('Agent files are written for Claude Code only. Other tools get the role from project/muster.json.');
    }
    return 0;
}

// ---------------------------------------------------------------- runs

/** The run folder for a slug: an exact folder name, or the newest dated folder ending in the slug. */
function find_run(string $ws, string $slug): ?string
{
    if (preg_match('/^[A-Za-z0-9._-]+$/', $slug) && is_dir("$ws/runs/$slug")) {
        return "$ws/runs/$slug";
    }
    $found = glob("$ws/runs/[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]-$slug", GLOB_ONLYDIR) ?: [];
    rsort($found);
    return $found[0] ?? null;
}

function cmd_run(array $opts): int
{
    $ws = workspace_dir($opts);
    $slug = $opts['_'][0] ?? stop('which task? Give a short slug: muster run <slug>', 2);
    if (!preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug)) {
        stop("\"$slug\" is not a slug. Use lower-case words and dashes, for example fix-login-redirect.", 2);
    }
    $existing = find_run($ws, $slug);
    if ($existing !== null) {
        out('exists   ' . substr($existing, strlen($ws) + 1));
        return 0;
    }
    $date = date('Y-m-d');
    $dir = "$ws/runs/$date-$slug";
    mkdir("$dir/reports", 0777, true);
    $brief = (string) file_get_contents(core_dir() . '/templates/run/brief.md');
    write_file("$dir/brief.md", strtr($brief, ['{{slug}}' => $slug, '{{date}}' => $date]));
    write_json("$dir/run.json", ['slug' => $slug, 'created' => $date, 'decision' => null]);
    out('created  ' . substr($dir, strlen($ws) + 1));
    out('Next: fill in brief.md (the plan-task skill does this with you).');
    return 0;
}

// ---------------------------------------------------------------- checks

/**
 * Run a shell command with its output in a log file. Returns its exit code, or 124 when it ran past
 * $timeout seconds and was stopped (0 means no limit).
 */
function run_logged(string $command, string $cwd, string $log, int $timeout = 0, bool $append = false, ?array $env = null): int
{
    $p = proc_open(['sh', '-c', $command], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, $append ? 'a' : 'w'], 2 => ['redirect', 1]], $pipes, $cwd, $env);
    if (!is_resource($p)) {
        return 127;
    }
    $start = microtime(true);
    while (true) {
        $status = proc_get_status($p);
        if (!$status['running']) {
            proc_close($p);
            return (int) $status['exitcode'];
        }
        if ($timeout > 0 && microtime(true) - $start > $timeout) {
            run(['pkill', '-TERM', '-P', (string) $status['pid']]);
            proc_terminate($p, 9);
            proc_close($p);
            file_put_contents($log, "timed out after {$timeout}s and was stopped\n", FILE_APPEND);
            return 124;
        }
        usleep(50000);
    }
}

function cmd_prepare(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $setup = $config['setup'] ?? [];
    $only = $opts['_'][0] ?? null;
    if ($only !== null && repo_entry($config, $only) === null) {
        stop("$only is not a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
    }
    $repos = array_values(array_filter($only !== null ? [$only] : array_keys($setup), fn ($r) => !empty($setup[$r])));
    if (!$repos) {
        out('no setup commands configured' . ($only !== null ? " for $only" : '') . ' in project/muster.json ("setup"). They are the install steps from the repo card, run once before a repo\'s checks and commit hooks can work.');
        return 0;
    }
    foreach ($repos as $repo) {
        $cwd = $opts['dir-repo'] ?? ("$ws/" . repo_entry($config, $repo)['path']);
        $log = "$ws/runs/prepare/$repo.log";
        if (!is_dir(dirname($log))) {
            mkdir(dirname($log), 0777, true);
        }
        file_put_contents($log, '');
        foreach ($setup[$repo] as $command) {
            file_put_contents($log, "\$ $command\n", FILE_APPEND);
            $start = microtime(true);
            $code = is_dir($cwd) ? run_logged((string) $command, $cwd, $log, 1800, true) : 127;
            out(sprintf('%-5s %-10s %6.1fs  %s', $code === 0 ? 'PASS' : 'FAIL', $repo, microtime(true) - $start, $command));
            if ($code !== 0) {
                out('      ' . implode("\n      ", array_slice(explode("\n", rtrim((string) file_get_contents($log))), -15)));
                out('Stopped. Log: ' . substr($log, strlen($ws) + 1));
                return 1;
            }
        }
    }
    out('Ready. Log' . (count($repos) === 1 ? '' : 's') . ' under runs/prepare/.');
    return 0;
}

function cmd_check(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $checks = $config['checks'] ?? [];
    $only = $opts['_'][0] ?? null;
    if ($only !== null && repo_entry($config, $only) === null) {
        stop("$only is not a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
    }
    $repos = $only !== null ? [$only] : array_keys($checks);
    $repos = array_values(array_filter($repos, fn ($r) => !empty($checks[$r])));
    if (!$repos) {
        out('no checks configured' . ($only !== null ? " for $only" : '') . ' in project/muster.json ("checks"). The setup skill proposes them from the repo cards.');
        return 0;
    }
    $runDir = null;
    if (isset($opts['run'])) {
        $runDir = find_run($ws, (string) $opts['run']) ?? stop("no run called {$opts['run']}. Create it with: muster run {$opts['run']}", 2);
    }
    if (isset($opts['dir-repo']) && $only === null) {
        stop('--dir-repo needs one repo: muster check <repo> --dir-repo <folder>', 2);
    }

    $phpVersions = [null];
    if (isset($opts['php'])) {
        $phpVersions = [check_php_version((string) $opts['php'])];
    } elseif (!empty($opts['all-php'])) {
        $phpVersions = array_map(fn ($v) => check_php_version((string) $v), (array) ($config['env']['php'] ?? []));
        if (!$phpVersions) {
            stop('--all-php needs the PHP versions listed in "env" in project/muster.json', 2);
        }
    }
    $dry = !empty($opts['dry-run']);

    $failed = 0;
    foreach ($repos as $repo) {
      foreach ($phpVersions as $phpVersion) {
        $cwd = $opts['dir-repo'] ?? ("$ws/" . repo_entry($config, $repo)['path']);
        foreach ($checks[$repo] as $check) {
            $name = (string) ($check['name'] ?? '');
            if (!preg_match('/^[A-Za-z0-9._-]+$/', $name) || empty($check['run'])) {
                stop("a check for $repo needs a \"name\" (letters, digits, dot, dash, underscore) and a \"run\" command", 2);
            }
            $label = (count($repos) > 1 ? "$repo/$name" : $name) . ($phpVersion !== null && count($phpVersions) > 1 ? "@$phpVersion" : '');
            $command = $check['run'];
            if ($phpVersion !== null && empty($check['php'])) {
                out(sprintf('%-5s %-22s (not marked "php": true, so it does not run inside a PHP image)', 'SKIP', $label));
                continue;
            }
            if (!empty($opts['quick']) && !empty($check['slow'])) {
                if (empty($check['quick'])) {
                    out(sprintf('%-5s %-22s (slow, and it has no quick command)', 'SKIP', $label));
                    continue;
                }
                $command = $check['quick'];
            }
            $suffix = $phpVersion !== null ? "-php$phpVersion" : '';
            $log = $runDir !== null ? "$runDir/logs/$repo-$name$suffix.log" : "$ws/runs/checks/$repo/$name$suffix.log";
            if ($phpVersion !== null) {
                // The repo is mounted into the official PHP image for that version; nothing else is in it.
                $command = 'docker run --rm -v ' . escapeshellarg(realpath($cwd) . ':/app') . ' -w /app ' . escapeshellarg("php:$phpVersion-cli") . ' sh -c ' . escapeshellarg((string) $command);
            }
            if ($dry) {
                out(sprintf('%-5s %-22s %s', 'PLAN', $label, $command));
                continue;
            }
            if (!is_dir(dirname($log))) {
                mkdir(dirname($log), 0777, true);
            }
            $relLog = substr($log, strlen($ws) + 1);
            if (!is_dir($cwd)) {
                file_put_contents($log, "folder not found: $cwd\n");
                out(sprintf('%-5s %-22s %s', 'FAIL', $label, "folder not found: $cwd"));
                $failed++;
                continue;
            }
            $start = microtime(true);
            $code = run_logged((string) $command, $cwd, $log, (int) ($check['timeout'] ?? 0));
            out(sprintf('%-5s %-22s %6.1fs  %s', $code === 0 ? 'PASS' : 'FAIL', $label, microtime(true) - $start, $relLog));
            if ($code !== 0) {
                $failed++;
                $tail = array_slice(explode("\n", rtrim((string) file_get_contents($log))), -15);
                out('      ' . implode("\n      ", $tail));
            }
        }
      }
    }
    if ($dry) {
        out('This was a dry run: nothing was run.');
        return 0;
    }
    out($failed === 0 ? 'All checks passed.' : "$failed check" . ($failed === 1 ? '' : 's') . ' failed.');
    return $failed === 0 ? 0 : 1;
}

// ---------------------------------------------------------------- report

function e(mixed $text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Problems in one report file; an empty list means it can be used. */
function report_problems(mixed $report): array
{
    if (!is_array($report)) {
        return ['is not valid JSON'];
    }
    $problems = [];
    if (!is_string($report['role'] ?? null) || $report['role'] === '') {
        $problems[] = 'has no "role"';
    }
    if (!in_array($report['verdict'] ?? null, VERDICTS, true)) {
        $problems[] = '"verdict" must be one of ' . implode(', ', VERDICTS);
    }
    if (!is_array($report['findings'] ?? null)) {
        $problems[] = '"findings" must be a list (empty when there are none)';
        return $problems;
    }
    foreach ((array) ($report['done'] ?? []) as $i => $line) {
        if (!is_string($line['line'] ?? null) || !in_array($line['met'] ?? null, ['yes', 'no', 'n/a'], true)) {
            $problems[] = 'done line ' . ($i + 1) . ': needs "line" and "met" (yes, no or n/a)';
        }
    }
    foreach ($report['findings'] as $i => $finding) {
        $n = $i + 1;
        if (!in_array($finding['severity'] ?? null, SEVERITIES, true)) {
            $problems[] = "finding $n: \"severity\" must be one of " . implode(', ', SEVERITIES);
        }
        if (!is_string($finding['title'] ?? null) || $finding['title'] === '') {
            $problems[] = "finding $n: has no \"title\"";
        }
        if (isset($finding['status']) && !in_array($finding['status'], STATUSES, true)) {
            $problems[] = "finding $n: \"status\" must be one of " . implode(', ', STATUSES);
        }
    }
    return $problems;
}

/**
 * The decision comes from the findings, not from a reviewer's verdict alone: a finding that was fixed,
 * or accepted by the developer with a reason, no longer blocks, but it keeps the result off a plain "Ship".
 */
function decision(array $reports): string
{
    if (!$reports) {
        return 'No verdict yet';
    }
    $blocking = false;
    $notes = false;
    foreach ($reports as $report) {
        $hasSerious = false;
        foreach ($report['findings'] as $finding) {
            $status = $finding['status'] ?? 'open';
            $serious = in_array($finding['severity'], ['blocker', 'major'], true);
            $hasSerious = $hasSerious || $serious;
            if ($status === 'open') {
                $blocking = $blocking || $serious;
                $notes = $notes || !$serious;
            } elseif ($status !== 'fixed') {
                $notes = true;
            }
        }
        foreach ((array) ($report['done'] ?? []) as $line) {
            // A line of the project's definition of done that is not met blocks, whatever the verdict says.
            $blocking = $blocking || $line['met'] === 'no';
        }
        if ($report['verdict'] === 'fail') {
            // A "fail" with no serious finding behind it cannot be closed by changing a status.
            $blocking = $blocking || !$hasSerious;
            $notes = true;
        }
        $notes = $notes || $report['verdict'] === 'notes';
    }
    return $blocking ? 'Fix first' : ($notes ? 'Ship with notes' : 'Ship');
}

function finding_row(array $f, string $role): string
{
    $where = isset($f['file']) ? $f['file'] . (isset($f['line']) ? ':' . $f['line'] : '') : '';
    return '<tr><td class="sev ' . e($f['severity']) . '">' . e($f['severity']) . '</td><td><strong>' . e($f['title']) . '</strong>'
        . (isset($f['evidence']) ? '<br><span class="dim">' . e($f['evidence']) . '</span>' : '')
        . '</td><td><code>' . e($where) . '</code></td><td>' . e($role) . '</td><td>' . e($f['status'] ?? 'open')
        . (isset($f['resolution']) ? '<br><span class="dim">' . e(($f['resolution']['by'] ?? '') . ', ' . ($f['resolution']['date'] ?? '') . ': ' . ($f['resolution']['reason'] ?? '')) . '</span>' : '')
        . '</td></tr>';
}

function report_html(string $slug, string $decision, array $reports, array $notes): string
{
    $open = '';
    $openCount = 0;
    foreach ($reports as $report) {
        foreach ($report['findings'] as $f) {
            if (($f['status'] ?? 'open') === 'open') {
                $open .= finding_row($f, $report['role']);
                $openCount++;
            }
        }
    }
    $head = '<tr><th>Severity</th><th>Finding</th><th>Where</th><th>From</th><th>Status</th></tr>';
    $class = strtolower(str_replace(' ', '-', $decision));
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($slug) . ': ' . e($decision) . '</title><style>'
        . ':root{--bg:#fff;--fg:#1a1a1a;--dim:#666;--line:#ddd;--ship:#1a7f37;--notes:#9a6700;--fix:#cf222e;--none:#57606a}'
        . '@media (prefers-color-scheme:dark){:root{--bg:#0d1117;--fg:#e6edf3;--dim:#8b949e;--line:#30363d;--ship:#3fb950;--notes:#d29922;--fix:#f85149;--none:#8b949e}}'
        . 'body{background:var(--bg);color:var(--fg);font:15px/1.5 system-ui,sans-serif;max-width:960px;margin:0 auto;padding:24px 16px}'
        . 'h1{font-size:20px;margin:0 0 4px}.decision{font-size:28px;font-weight:700;margin:8px 0 20px}'
        . '.ship{color:var(--ship)}.ship-with-notes{color:var(--notes)}.fix-first{color:var(--fix)}.no-verdict-yet{color:var(--none)}'
        . 'table{border-collapse:collapse;width:100%;margin:8px 0 20px}th,td{border-bottom:1px solid var(--line);padding:6px 8px;text-align:left;vertical-align:top}'
        . '.dim{color:var(--dim)}.sev{font-weight:600;white-space:nowrap}.blocker,.major{color:var(--fix)}.minor,.note{color:var(--notes)}'
        . 'details{border:1px solid var(--line);border-radius:6px;padding:8px 12px;margin:8px 0}summary{cursor:pointer;font-weight:600}'
        . 'pre{white-space:pre-wrap;overflow-wrap:anywhere}code{font-size:13px}ul{margin:4px 0 12px}'
        . '</style></head><body>'
        . '<h1>' . e($slug) . '</h1><div class="decision ' . e($class) . '">' . e($decision) . '</div>';

    $html .= '<h2>Open findings (' . $openCount . ')</h2>' . ($openCount ? "<table>$head$open</table>" : '<p class="dim">None.</p>');
    $notDone = '';
    foreach ($reports as $report) {
        foreach ((array) ($report['done'] ?? []) as $d) {
            if ($d['met'] === 'no') {
                $notDone .= '<tr><td>' . e($d['line']) . '</td><td>' . e($d['evidence'] ?? '') . '</td><td>' . e($report['role']) . '</td></tr>';
            }
        }
    }
    if ($notDone !== '') {
        $html .= "<h2>Definition of done: not met</h2><table><tr><th>Line</th><th>Evidence</th><th>From</th></tr>$notDone</table>";
    }
    $accepted = '';
    foreach ($reports as $report) {
        foreach ($report['findings'] as $f) {
            if (in_array($f['status'] ?? 'open', ['accepted', 'wontfix'], true)) {
                $accepted .= finding_row($f, $report['role']);
            }
        }
    }
    if ($accepted !== '') {
        $html .= "<h2>Accepted, not fixed</h2><table>$head$accepted</table>";
    }

    foreach ($reports as $report) {
        $by = implode(', ', array_filter([$report['tool'] ?? null, $report['model'] ?? null]));
        $html .= '<details><summary>' . e($report['role']) . ': ' . e($report['verdict']) . ($by !== '' ? ' <span class="dim">(' . e($by) . ')</span>' : '') . '</summary>';
        if (!empty($report['summary'])) {
            $html .= '<p>' . e($report['summary']) . '</p>';
        }
        foreach (['checked' => 'Checked', 'not_checked' => 'Not checked'] as $key => $title) {
            if (!empty($report[$key]) && is_array($report[$key])) {
                $html .= "<strong>$title</strong><ul>" . implode('', array_map(fn ($x) => '<li>' . e(is_string($x) ? $x : json_encode($x)) . '</li>', $report[$key])) . '</ul>';
            }
        }
        if (!empty($report['done'])) {
            $html .= '<strong>Definition of done</strong><table><tr><th>Line</th><th>Met</th><th>Evidence</th></tr>' . implode('', array_map(
                fn ($d) => '<tr><td>' . e($d['line']) . '</td><td class="sev ' . ($d['met'] === 'no' ? 'blocker' : '') . '">' . e($d['met']) . '</td><td>' . e($d['evidence'] ?? '') . '</td></tr>',
                $report['done']
            )) . '</table>';
        }
        if ($report['findings']) {
            $html .= "<table>$head" . implode('', array_map(fn ($f) => finding_row($f, $report['role']), $report['findings'])) . '</table>';
        }
        $html .= '</details>';
    }
    foreach ($notes as $name => $text) {
        $html .= '<details><summary>' . e($name) . '</summary><pre>' . e($text) . '</pre></details>';
    }
    return $html . '<p class="dim">Made by muster report on ' . e(date('Y-m-d H:i T')) . '.</p></body></html>' . "\n";
}

function cmd_report(array $opts): int
{
    $ws = workspace_dir($opts);
    $slug = $opts['_'][0] ?? stop('which run? muster report <slug>', 2);
    $dir = find_run($ws, $slug) ?? stop("no run called $slug under runs/. Create it with: muster run $slug", 2);

    $reports = [];
    $bad = 0;
    $files = glob("$dir/reports/*.json") ?: [];
    sort($files);
    foreach ($files as $file) {
        $report = json_decode((string) file_get_contents($file), true);
        $problems = report_problems($report);
        foreach ($problems as $problem) {
            fwrite(STDERR, 'muster: ' . substr($file, strlen($ws) + 1) . ": $problem\n");
        }
        if ($problems) {
            $bad++;
        } else {
            $reports[] = $report;
        }
    }
    if ($bad > 0) {
        fwrite(STDERR, "muster: no report page was written. Fix the report file" . ($bad === 1 ? '' : 's') . " above and run it again.\n");
        return 1;
    }

    $notes = [];
    foreach (glob("$dir/*.md") ?: [] as $file) {
        $notes[basename($file)] = (string) file_get_contents($file);
    }
    $decision = decision($reports);
    write_file("$dir/report.html", report_html(basename($dir), $decision, $reports, $notes));
    $run = read_json("$dir/run.json");
    $run['decision'] = $decision;
    $run['reported'] = date('c');
    write_json("$dir/run.json", $run);

    out("Decision: $decision");
    out(count($reports) . ' report' . (count($reports) === 1 ? '' : 's') . ' read. Page: ' . substr($dir, strlen($ws) + 1) . '/report.html');
    return 0;
}

/** Change one finding's status in its report file, with who decided and why, then rebuild the page. */
function cmd_finding(array $opts): int
{
    $ws = workspace_dir($opts);
    [$slug, $role, $number, $status] = ($opts['_'] ?? []) + [null, null, null, null];
    if ($slug === null || $role === null || $number === null || $status === null) {
        stop('usage: muster finding <slug> <role> <number> <' . implode('|', STATUSES) . '> [--reason "<why>"] [--by <who>]', 2);
    }
    if (!in_array($status, STATUSES, true)) {
        stop("unknown status: $status. Allowed: " . implode(', ', STATUSES), 2);
    }
    if (in_array($status, ['accepted', 'wontfix'], true) && empty($opts['reason'])) {
        stop("a finding marked $status needs a reason: --reason \"<why it will not be fixed here>\"", 2);
    }
    $dir = find_run($ws, (string) $slug) ?? stop("no run called $slug under runs/", 2);
    foreach (glob("$dir/reports/*.json") ?: [] as $file) {
        $report = json_decode((string) file_get_contents($file), true);
        if (!is_array($report) || ($report['role'] ?? null) !== $role) {
            continue;
        }
        $index = (int) $number - 1;
        if (!isset($report['findings'][$index])) {
            stop("the $role report has " . count($report['findings'] ?? []) . " finding(s); there is no number $number", 2);
        }
        $report['findings'][$index]['status'] = $status;
        $report['findings'][$index]['resolution'] = ['by' => (string) ($opts['by'] ?? 'developer'), 'reason' => (string) ($opts['reason'] ?? ''), 'date' => date('Y-m-d')];
        write_json($file, $report);
        out("finding  $role #$number is now $status: " . $report['findings'][$index]['title']);
        return cmd_report(['_' => [$slug], 'dir' => $ws]);
    }
    stop("no report with role \"$role\" in " . substr($dir, strlen($ws) + 1) . '/reports/', 2);
}

/**
 * Start or stop the project's own test environment for a run. Muster does not know how a project's site
 * is started: the project says so in project/muster.json ("env": {"up": "...", "down": "..."}).
 */
function cmd_env(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $action = $opts['_'][0] ?? stop('usage: muster env up|down|wp|login|reset|logs <slug>, muster env list, muster env doctor', 2);
    $custom = isset($config['env']['up']) || isset($config['env']['down']);
    if (!$custom && isset($config['env']['stack'])) {
        return cmd_env_builtin($ws, $config, $action, $opts);
    }
    $slug = $opts['_'][1] ?? stop("which run? muster env $action <slug>", 2);
    if (!in_array($action, ['up', 'down'], true)) {
        stop("unknown action: env $action. This project " . ($custom ? 'uses its own up and down commands, so only those two exist' : 'has no "env" in project/muster.json') . '.', 2);
    }
    $dir = find_run($ws, (string) $slug) ?? stop("no run called $slug under runs/. Create it with: muster run $slug", 2);
    $command = $config['env'][$action] ?? null;
    if (empty($command)) {
        fwrite(STDERR, "muster: no test environment is configured in project/muster.json (\"env\": a \"stack\" for the built-in one, or the project's own \"up\" and \"down\" commands).\n"
            . "A check that needs a running site cannot be run: report it as not tested, and say so.\n");
        return 1;
    }
    $tmp = "$dir/env.$action.tmp";
    $env = array_merge(getenv(), ['MUSTER_RUN' => $dir, 'MUSTER_SLUG' => basename($dir), 'MUSTER_WORKSPACE' => $ws]);
    $code = run_logged((string) $command, $ws, $tmp, (int) ($config['env']['timeout'] ?? 900), false, $env);
    $output = (string) @file_get_contents($tmp);
    @unlink($tmp);
    file_put_contents("$dir/env.log", '$ ' . $command . "\n" . $output, FILE_APPEND);
    $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), fn ($l) => $l !== ''));
    $last = $lines ? end($lines) : '';
    $run = read_json("$dir/run.json");
    if ($code !== 0) {
        out("FAIL  env $action (exit $code). Log: " . substr($dir, strlen($ws) + 1) . '/env.log');
        out('      ' . implode("\n      ", array_slice($lines, -10)));
        return 1;
    }
    if ($action === 'up') {
        $run['env'] = ['address' => $last, 'started' => date('c')];
        out($last);
    } else {
        unset($run['env']);
        out('Environment stopped.');
    }
    write_json("$dir/run.json", $run);
    return 0;
}
