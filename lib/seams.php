<?php
/**
 * What crosses between the repos of a project: the table of seams, the first cuts on a diff, the repos
 * whose checks run because another repo changed, and a hunt over a range of merged changes.
 */
declare(strict_types=1);

namespace Muster;

/** What a diff line can change that another repo may use: kind => patterns whose last group is the name. */
const CROSSING_PATTERNS = [
    'hook' => ['/\b(?:do_action|apply_filters|add_action|add_filter|do_action_ref_array|apply_filters_ref_array|has_action|has_filter)\(\s*[\'"]([^\'"$]+)[\'"]/', '/\b(?:addAction|addFilter|doAction|applyFilters)\(\s*[\'"]([^\'"$]+)[\'"]/', '/\bevent\(\s*new\s+([A-Z]\w+)/'],
    'storage' => ['/\b(?:get|update|add|delete)_(?:option|site_option|transient|site_transient)\(\s*[\'"]([^\'"$]+)[\'"]/', '/\b(?:get|update|add|delete)_(?:post|user|term|comment)_meta\(\s*[^,]+,\s*[\'"]([^\'"$]+)[\'"]/', '/\$wpdb->prefix\s*\.\s*[\'"](\w+)[\'"]/', '/\bSchema::(?:create|table|drop\w*)\(\s*[\'"](\w+)[\'"]/'],
    'route' => ['/\bregister_rest_route\(\s*[\'"]([^\'"]+)[\'"]/', '/\bRoute::(?:get|post|put|patch|delete|any|match|resource|apiResource)\(\s*[\'"]([^\'"]+)[\'"]/', '/\b(?:app|router|server|fastify)\.(?:get|post|put|patch|delete|all)\(\s*[\'"`]([^\'"`]+)[\'"`]/'],
    'signature' => ['/\bpublic\s+(?:static\s+)?function\s+(\w+)\s*\(/', '/^\s*export\s+(?:default\s+)?(?:async\s+)?function\s+(\w+)/', '/^\s*export\s+const\s+(\w+)\s*=/'],
];

/** The names a diff changes that may cross to another repo: [kind, name, file], each once. */
function first_cuts(string $diff): array
{
    $cuts = [];
    $file = '';
    foreach (explode("\n", $diff) as $line) {
        if (preg_match('~^\+\+\+ b/(.+)$~', $line, $m)) {
            $file = $m[1];
            continue;
        }
        if (!preg_match('/^[+-](?![+-])/', $line)) {
            continue;
        }
        foreach (CROSSING_PATTERNS as $kind => $patterns) {
            // A function that is only added has no user yet: a signature counts when an existing one was changed or removed.
            if ($kind === 'signature' && $line[0] === '+') {
                continue;
            }
            foreach ($patterns as $pattern) {
                if (preg_match_all($pattern, substr($line, 1), $found)) {
                    foreach ($found[1] as $name) {
                        if ($name !== '__construct' && strlen($name) >= 3) {
                            $cuts["$kind\n$name"] ??= [$kind, $name, $file];
                        }
                    }
                }
            }
        }
    }
    return array_values($cuts);
}

/** `muster consumers <slug> propose`: the first cuts of the task's diff, or of a range that is already merged. */
function consumers_propose(string $ws, array $config, string $slug, array $run, array $opts): array
{
    $repos = array_map('strval', (array) ($opts['repo'] ?? $run['repos'] ?? []));
    if (!$repos) {
        stop("the run does not say which repos the task touches, and none was named. muster consumers $slug propose --repo <repo> [--range <a>..<b>]", 2);
    }
    $lines = [];
    $names = [];
    foreach ($repos as $repo) {
        $entry = repo_entry($config, $repo) ?? stop("$repo is not a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
        $cwd = isset($opts['range']) ? "$ws/{$entry['path']}" : task_checkout($ws, $config, $repo, $run);
        if (isset($opts['range'])) {
            $range = [(string) $opts['range']];
        } elseif (isset($run['worktree_from'][$repo])) {
            $range = [(string) $run['worktree_from'][$repo]];
        } else {
            $base = (string) ($entry['base'] ?? $config['base_branch'] ?? '');
            $range = $base !== '' && run(['git', 'rev-parse', '--verify', '-q', "$base^{commit}"], $cwd)[0] === 0 ? [$base] : ['HEAD'];
        }
        [$code, $diff] = run(array_merge(['git', 'diff', '--no-color', '-U0'], $range, ['--', '.', ':!*.lock', ':!*.min.js', ':!*.map', ':!dist', ':!build', ':!vendor', ':!node_modules']), $cwd, 120);
        if ($code !== 0) {
            stop("git could not read the diff of $repo (" . implode(' ', $range) . "):\n" . substr($diff, -400), 2);
        }
        $cuts = first_cuts($diff);
        $lines[] = "$repo (" . (isset($opts['range']) ? $opts['range'] : 'the task\'s changes since ' . substr($range[0], 0, 12)) . '): ' . ($cuts ? count($cuts) . ' name(s) that may cross' : 'no hook, stored value, route or public signature changes on a changed line');
        foreach ($cuts as [$kind, $name, $file]) {
            $lines[] = sprintf('  %-10s %-34s %-30s muster consumers %s search "%s"', $kind, $name, $file, $slug, $name);
            $names[] = $name;
        }
    }
    $lines[] = 'These are first cuts by pattern. They do not find a value whose meaning changed while its name stayed, nor what the seams table lists: the side-effects skill says how to read for those.';
    return [$lines, array_values(array_unique($names))];
}

/** The repos whose checks must also pass because a repo of the task changed: dependent => the repo it depends on. */
function dependents(array $config, array $taskRepos): array
{
    $all = array_column($config['repos'] ?? [], 'name');
    $found = [];
    foreach ($config['repos'] ?? [] as $entry) {
        foreach ((array) ($entry['depends_on'] ?? []) as $upstream) {
            if (!in_array($upstream, $all, true)) {
                stop("\"depends_on\" of {$entry['name']} in project/muster.json names $upstream, which is not a repo of this project. Repos: " . implode(', ', $all), 2);
            }
            if (in_array($upstream, $taskRepos, true) && !in_array($entry['name'], $taskRepos, true)) {
                $found[$entry['name']] ??= (string) $upstream;
            }
        }
    }
    return $found;
}

/** The state of project/seams.md: rows, and what is wrong with them. */
function seams_state(string $ws, array $config): array
{
    $file = "$ws/project/seams.md";
    if (!is_file($file)) {
        return ['state' => 'none', 'rows' => 0, 'problems' => []];
    }
    $rows = [];
    $problems = [];
    $unfilled = false;
    $roots = array_merge([$ws], array_map(fn ($r) => "$ws/{$r['path']}", $config['repos'] ?? []), array_unique(array_map(fn ($r) => dirname("$ws/{$r['path']}"), $config['repos'] ?? [])));
    $inMisses = false;
    foreach (explode("\n", (string) file_get_contents($file)) as $n => $raw) {
        $line = trim($raw);
        if (preg_match('/^##\s/', $line)) {
            $inMisses = true;
        }
        if ($inMisses || !str_starts_with($line, '|') || preg_match('/^\|[\s:|-]+\|$/', $line)) {
            continue;
        }
        $cells = array_map('trim', explode('|', trim($line, '|')));
        if (preg_match('/^what crosses$/i', $cells[0] ?? '')) {
            continue;
        }
        if (preg_match('/<[^>]+>/', $line)) {
            $unfilled = true;
            continue;
        }
        $rows[] = $cells;
        $what = $cells[0] ?? '';
        if (trim((string) ($cells[3] ?? ''), " `") === '') {
            $problems[] = "NO SEARCH line " . ($n + 1) . ": $what has no search that finds its users";
        }
        if (!preg_match('/`[^`\s]+:\d+/', $line) && !preg_match('/\bdeveloper\b/i', $line)) {
            $problems[] = "NO SOURCE line " . ($n + 1) . ": $what";
        }
        preg_match_all('/`([\w.\/@-]+\.(?:' . SOURCE_FILE_TYPES . ')):(\d+)(?:[-,]\d+)*`/i', $line, $cited, PREG_SET_ORDER);
        foreach ($cited as [, $path, $at]) {
            $found = null;
            foreach ($roots as $root) {
                if (is_file("$root/$path")) {
                    $found = "$root/$path";
                    break;
                }
            }
            if ($found === null) {
                $problems[] = "MOVED     $path:$at (line " . ($n + 1) . '): the file was not found in the workspace or a repo';
            } elseif ((int) $at > count(file($found))) {
                $problems[] = "MOVED     $path:$at (line " . ($n + 1) . '): the file has ' . count(file($found)) . ' lines';
            }
        }
    }
    return ['state' => !$rows ? 'unfilled' : ($problems || $unfilled ? 'not ok' : 'ok'), 'rows' => count($rows), 'problems' => $problems, 'placeholder' => $unfilled];
}

function cmd_seams(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $action = $opts['_'][0] ?? 'check';
    if ($action === 'init') {
        if (is_file("$ws/project/seams.md")) {
            stop('project/seams.md already exists. It is yours; Muster does not overwrite it.');
        }
        write_file("$ws/project/seams.md", (string) file_get_contents(core_dir() . '/templates/workspace/project/seams.md'));
        out('created  project/seams.md. Fill it with the side-effects skill ("Filling the table"), then: muster seams');
        return 0;
    }
    if ($action !== 'check') {
        stop("unknown action: seams $action. Use init, or nothing to check the table.", 2);
    }
    $state = seams_state($ws, $config);
    if ($state['state'] === 'none') {
        out('There is no table of what crosses between the repos yet (project/seams.md). Start one: muster seams init');
        return 1;
    }
    if ($state['state'] === 'unfilled') {
        out('project/seams.md is UNFILLED: it has no row yet. The side-effects skill says how to fill it ("Filling the table").');
        return 1;
    }
    out("project/seams.md: {$state['rows']} rows" . (!empty($state['placeholder']) ? ', and a placeholder row that was never filled in' : ''));
    foreach ($state['problems'] as $problem) {
        out("  $problem");
    }
    out($state['state'] === 'ok' ? 'Every row has a search and a source that exists.' : 'Fix the rows above: a row nobody can search for, or whose source moved, is a seam nobody watches.');
    return $state['state'] === 'ok' ? 0 : 1;
}

/** `muster hunt <slug> --since <date or ref>`: the run folder for a hunt over merged changes. */
function cmd_hunt(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $slug = (string) ($opts['_'][0] ?? stop('which hunt? muster hunt <slug> --since <date or ref>', 2));
    if (!preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug)) {
        stop("\"$slug\" is not a slug. Use lower-case words and dashes, for example hunt-before-release.", 2);
    }
    $since = (string) ($opts['since'] ?? stop("which range? muster hunt $slug --since <a date such as 2026-01-31, or a tag or commit of the repos>", 2));
    $dir = find_run($ws, $slug) ?? "$ws/runs/" . date('Y-m-d') . "-$slug";
    @mkdir("$dir/reports", 0777, true);
    @mkdir("$dir/tracker", 0777, true);
    $rel = substr($dir, strlen($ws) + 1);
    $md = "# Hunt: $slug\n\nRange: since $since. Made " . date('Y-m-d H:i') . ".\n\nThe `side-effects` skill has the method. Four passes, all needed.\n\n";
    $repos = [];
    foreach ($config['repos'] ?? [] as $entry) {
        $cwd = "$ws/{$entry['path']}";
        if (!is_dir($cwd)) {
            out("{$entry['name']}: not cloned, so not part of this hunt");
            continue;
        }
        $isRef = run(['git', 'rev-parse', '--verify', '-q', "$since^{commit}"], $cwd)[0] === 0;
        $args = $isRef ? ["$since..HEAD"] : ["--since=$since"];
        [, $log] = run(array_merge(['git', 'log', '--first-parent', '--date=short', '--format=%h | %ad | %s'], $args), $cwd, 60);
        $commits = array_values(array_filter(explode("\n", $log)));
        $head = run(['git', 'rev-parse', '--short', 'HEAD'], $cwd)[1];
        $repos[$entry['name']] = count($commits);
        $md .= "## {$entry['name']}\n\nHead: `$head`. " . count($commits) . ' change(s) on the shared branch in the range' . ($isRef ? " ($since..HEAD)" : '') . ".\n\n"
            . "| Commit | Date | Change | Crosses to another repo? What, and did the other side get what it needs? |\n|---|---|---|---|\n";
        foreach ($commits as $commit) {
            $md .= '| ' . str_replace('|', '\\|', (string) preg_replace('/^(\w+) \| (\S+) \| /', "$1 | $2 | ", $commit, 1)) . " |  |\n";
        }
        $md .= "\n";
        // The open issues, saved once: reviewers search these files, not the hosted tracker.
        $saved = false;
        [$code, $url] = run(['git', 'remote', 'get-url', 'origin'], $cwd);
        if ($code === 0 && str_contains($url, 'github.com') && installed_version(['gh', '--version']) !== null) {
            [$code, $json] = run(['gh', 'issue', 'list', '--state', 'open', '--limit', '300', '--json', 'number,title,body,labels,createdAt'], $cwd, 120);
            if ($code === 0 && is_array(json_decode($json, true))) {
                write_file("$dir/tracker/{$entry['name']}.json", $json . "\n");
                $saved = true;
                out("{$entry['name']}: " . count($commits) . ' change(s); ' . count(json_decode($json, true)) . " open issues saved to $rel/tracker/{$entry['name']}.json");
            }
        }
        if (!$saved) {
            out("{$entry['name']}: " . count($commits) . ' change(s); its open issues were not saved (no tracker that could be read from here): put them in ' . "$rel/tracker/ yourself, or say in the report that reported symptoms were not read");
        }
    }
    $seams = seams_state($ws, $config);
    $md .= "## The passes\n\n"
        . "1. **The seams as they stand.** One reviewer per group of rows of `project/seams.md` (" . ($seams['state'] === 'none' ? 'not written yet: `muster seams init`' : "{$seams['rows']} rows") . "), both sides read at the heads above.\n"
        . "2. **A history walk.** Every change in the tables above gets its one line; for each that crosses: what did the other repos need because of it, and did they get it?\n"
        . "3. **Reported symptoms as leads.** Read the saved issues in `tracker/` first. A symptom that touches a seam is traced into the other repo before it is called already reported.\n"
        . "4. **Each repo on its own.** Sibling tables: the same condition down the side, each sibling route or path across the top.\n\n"
        . "Reports go to `reports/<role>.json`. Zero findings is an acceptable result. A breakage in merged code is a report for the developer, not a fix.\n";
    write_file("$dir/hunt.md", $md);
    if (!is_file("$dir/run.json")) {
        write_json("$dir/run.json", ['slug' => $slug, 'created' => date('Y-m-d'), 'decision' => null, 'hunt' => ['since' => $since], 'repos' => array_keys($repos), 'size' => 'large', 'type' => 'change']);
    }
    out("created  $rel/hunt.md: the changes to triage and the four passes. The side-effects skill has the method.");
    return 0;
}

/** Findings of different reports on the same file, a few lines apart, that disagree: the lines to print. */
function report_conflicts(array $reports): array
{
    $all = [];
    foreach ($reports as $report) {
        foreach ((array) ($report['findings'] ?? []) as $f) {
            if (!empty($f['file']) && isset($f['line'])) {
                $all[] = ['role' => (string) ($report['by'] ?? $report['role'] ?? '?'), 'file' => (string) $f['file'], 'line' => (int) $f['line'],
                    'severity' => (string) ($f['severity'] ?? ''), 'status' => (string) ($f['status'] ?? 'open'), 'title' => (string) ($f['title'] ?? '')];
            }
        }
    }
    $lines = [];
    foreach ($all as $i => $a) {
        foreach (array_slice($all, $i + 1) as $b) {
            if ($a['role'] !== $b['role'] && $a['file'] === $b['file'] && abs($a['line'] - $b['line']) <= 3 && ($a['severity'] !== $b['severity'] || $a['status'] !== $b['status'])) {
                $lines[] = "CHECK  {$a['file']}:{$a['line']} is described differently by {$a['role']} ({$a['severity']}, {$a['status']}: {$a['title']}) and {$b['role']} ({$b['severity']}, {$b['status']}: {$b['title']}). A third role verifies before either is called confirmed: muster finding <slug> <role> <number> confirmed|refuted --by <another role> --reason \"<proof>\"";
            }
        }
    }
    return $lines;
}
