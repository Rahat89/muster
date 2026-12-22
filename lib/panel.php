<?php
/**
 * The panel: what a developer sees at a glance while a coding tool works. One source, `muster panel --json`,
 * feeds every view: the live terminal view (`muster panel`) and the panel docked in Claude Code.
 *
 * Most of it is read live (checks, sites, git). The one thing that has to be written is the task's step,
 * with `muster step`; a stop hook in each tool asks for it when it has fallen behind.
 */
declare(strict_types=1);

namespace Muster;

/** Tool calls a session may make after its task's step was last written before its turn is held once. */
const STALE_CALLS = 8;
/** Where each tool reads its hooks. The other tools have no stop hook Muster has proven. */
const HOOK_FILES = ['claude' => '.claude/settings.json', 'codex' => '.codex/hooks.json'];
const HOOK_EVENTS = ['PreToolUse' => 'pre', 'PostToolUse' => 'tool', 'Stop' => 'stop'];
/**
 * Actions that cannot be taken back. A coding tool does not go through one on its own: the developer is
 * asked, or the command is blocked. A project adds its own under "one_way" in project/muster.json.
 */
const ONE_WAY_DOORS = [
    'merge a pull request' => '\bgh\s+pr\s+merge\b',
    'force push' => '\bgit\s+push\b.*\s(--force(-with-lease)?|-f)(\s|=|$)',
    'publish a package' => '\b(npm|pnpm|yarn)\s+publish\b',
    'publish a release' => '\bgh\s+release\s+create\b',
    'drop or reset a database' => '\bwp\s+db\s+(reset|drop)\b|\bmigrate:(fresh|reset)\b|\bdrop\s+(database|table)\b|\btruncate\s+table\b',
];
const PR_REFRESH_SECONDS = 600;
/** How long a polled panel reuses what another load just read: the repos, and which tasks are merged. */
const PANEL_SHARE_SECONDS = 10;
const PANEL_MERGED_SECONDS = 60;

// ---------------------------------------------------------------- the step record

/** The open runs of a workspace: run folder => its run.json. */
function open_runs(string $ws): array
{
    $runs = [];
    $files = glob("$ws/runs/*/run.json") ?: [];
    sort($files);
    foreach ($files as $file) {
        $run = read_json($file);
        // The standing bench is a site of the workspace's own, not a task.
        if (empty($run['closed']) && empty($run['standing'])) {
            $runs[dirname($file)] = $run;
        }
    }
    return $runs;
}

/** The coding tool a command was run from, when its environment says so. */
function tool_from_environment(): ?string
{
    if (getenv('CLAUDECODE') || getenv('CLAUDE_CODE_SESSION_ID')) {
        return 'claude';
    }
    foreach (['CODEX_THREAD_ID', 'CODEX_SESSION_ID', 'CODEX_SANDBOX', 'CODEX_CI'] as $name) {
        if (getenv($name) !== false) {
            return 'codex';
        }
    }
    return getenv('CURSOR_AGENT') ? 'cursor' : null;
}

/**
 * Tie the session a command runs in to a task, when the tool names its session in the environment. The
 * tool's hook does the same from its side; this way works where the hook was not approved.
 */
function note_session(string $ws, string $run, ?string $tool): void
{
    foreach (['CLAUDE_CODE_SESSION_ID', 'CODEX_SESSION_ID', 'CODEX_THREAD_ID'] as $name) {
        $file = getenv($name) === false ? null : session_file($ws, (string) getenv($name));
        if ($file !== null) {
            write_json($file, ['task' => $run, 'tool' => $tool, 'at' => date('c')] + read_json($file) + ['calls' => 0, 'step_seen' => 0]);
        }
    }
}

function cmd_step(array $opts): int
{
    $ws = workspace_dir($opts);
    $usage = 'usage: muster step <slug> "<what is happening now>" [--item "<label>"]... [--at <n>] [--done] [--waiting "<what waits on the developer>"]... [--answered "<waiting line or its number>"]... [--no-waiting] [--built-by <role|main>] [--tool <tool>]';
    $slug = (string) ($opts['_'][0] ?? stop($usage, 2));
    $dir = find_run($ws, $slug) ?? stop("no run called $slug under runs/. Create it with: muster run $slug", 2);
    $text = isset($opts['_'][1]) ? trim((string) $opts['_'][1]) : null;
    $changes = $text !== null || isset($opts['item']) || isset($opts['at']) || !empty($opts['done']) || isset($opts['waiting']) || isset($opts['answered']) || !empty($opts['no-waiting']) || isset($opts['built-by']);
    if (!$changes || $text === '') {
        stop("nothing to record. $usage", 2);
    }
    $run = read_json("$dir/run.json");
    $list = array_values((array) ($run['checklist'] ?? []));

    if (isset($opts['item'])) {
        $known = array_column($list, 'state', 'label');
        $list = array_map(fn ($label) => ['label' => (string) $label, 'state' => $known[(string) $label] ?? 'todo'], (array) $opts['item']);
    }
    if (isset($opts['at'])) {
        $at = (int) $opts['at'];
        if ($at < 1 || $at > count($list)) {
            stop('--at ' . $opts['at'] . ' is not an item of the checklist, which has ' . count($list) . '. Set the items with --item "<label>" (repeat it).', 2);
        }
        foreach ($list as $i => $item) {
            $list[$i]['state'] = $i + 1 < $at ? 'done' : ($i + 1 === $at ? 'now' : 'todo');
        }
    }
    if (!empty($opts['done'])) {
        $list = array_map(fn ($item) => ['label' => $item['label'], 'state' => 'done'], $list);
        $text ??= 'Done';
    }
    $waiting = array_values((array) ($run['waiting'] ?? []));
    // One line is closed when the developer answered it. The lines are numbered as they stand before this call.
    $closed = [];
    foreach ((array) ($opts['answered'] ?? []) as $which) {
        $which = trim((string) $which);
        $at = ctype_digit($which) ? (int) $which - 1 : array_search($which, (array) ($run['waiting'] ?? []), true);
        if ($at === false || !isset($run['waiting'][$at])) {
            stop("--answered \"$which\" names no waiting line of this task. Waiting now:" . ($waiting ? "\n  " . implode("\n  ", array_map(fn ($i, $line) => ($i + 1) . ". $line", array_keys($waiting), $waiting)) : ' nothing'), 2);
        }
        $closed[] = $run['waiting'][$at];
    }
    $waiting = array_values(array_diff($waiting, $closed));
    $cleared = !empty($opts['no-waiting']) ? $waiting : [];
    $waiting = !empty($opts['no-waiting']) ? [] : $waiting;    foreach ((array) ($opts['waiting'] ?? []) as $line) {
        if (trim((string) $line) !== '' && !in_array(trim((string) $line), $waiting, true)) {
            $waiting[] = trim((string) $line);
            // Counted for the session's row: how many questions a task put to the developer.
            $run['asked'] = (int) ($run['asked'] ?? 0) + 1;
        }
    }
    $named = (array) ($opts['tool'] ?? []);
    $tool = ($named ? (string) end($named) : null) ?? tool_from_environment() ?? ($run['step']['tool'] ?? null);
    if ($tool !== null) {
        $tool = TOOL_ALIASES[$tool] ?? $tool;
    }

    foreach ((array) ($opts['built-by'] ?? []) as $name) {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', (string) $name)) {
            stop("--built-by takes a role's name, or main for the session that plans the task: \"$name\" is neither", 2);
        }
        $run['built_by'] = array_values(array_unique(array_merge((array) ($run['built_by'] ?? []), [(string) $name])));
    }
    if ($text !== null || array_diff(array_keys($opts), ['_', 'built-by', 'dir'])) {
        $run['step'] = ['text' => $text ?? ($run['step']['text'] ?? ''), 'at' => date('c'), 'tool' => $tool];
    }
    // A task marked --done is finished until a later step says otherwise: the panel folds finished tasks away.
    if (!empty($opts['done'])) {
        $run['finished'] = date('c');
    } elseif ($text !== null || isset($opts['at']) || isset($opts['item'])) {
        unset($run['finished']);
    }
    $run['checklist'] = $list;
    $run['waiting'] = $waiting;
    write_json("$dir/run.json", $run);
    note_session($ws, basename($dir), $tool);

    $done = count(array_filter($list, fn ($item) => $item['state'] === 'done'));
    out('step     ' . basename($dir) . ': ' . ($run['step']['text'] ?? 'no step text yet') . ($list ? " ($done/" . count($list) . ')' : ''));
    if (!empty($run['built_by'])) {
        out('built by ' . implode(', ', $run['built_by']));
    }
    foreach ($closed as $line) {
        out("answered $line");
    }
    if ($cleared) {
        // Said out loud: a question the developer has not answered must not vanish from the panel unseen.
        out('cleared ' . count($cleared) . ' waiting line' . (count($cleared) === 1 ? '' : 's') . ' (--no-waiting). If one of them is still open, record it again with --waiting:');
        foreach ($cleared as $line) {
            out("  $line");
        }
    }
    foreach ($waiting as $line) {
        out("waiting  $line");
    }
    return 0;
}

// ---------------------------------------------------------------- the one source

function session_file(string $ws, string $session): ?string
{
    $id = (string) preg_replace('/[^A-Za-z0-9_-]/', '', $session);
    return $id === '' ? null : "$ws/runs/panel/sessions/$id.json";
}

/** Open pull requests of a repo hosted on GitHub, asked at most every ten minutes; null when not known. */
function open_pull_requests(string $ws, array $repo): ?int
{
    if (!preg_match('~github\.com[:/]([^/\s]+/[^/\s]+?)(?:\.git)?/?$~', (string) ($repo['url'] ?? ''), $m)) {
        return null;
    }
    $file = "$ws/runs/panel/prs.json";
    $cache = read_json($file);
    $entry = $cache[$repo['name']] ?? null;
    if ($entry !== null && time() - (int) $entry['at'] < PR_REFRESH_SECONDS) {
        return $entry['open'];
    }
    [$code, $output] = run(['gh', 'pr', 'list', '--repo', $m[1], '--state', 'open', '--limit', '100', '--json', 'number'], null, 8);
    $list = $code === 0 ? json_decode($output, true) : null;
    // A failed call is remembered too, so a machine without `gh` or a network does not wait on every redraw.
    $cache[$repo['name']] = ['open' => is_array($list) ? count($list) : ($entry['open'] ?? null), 'at' => time()];
    write_json($file, $cache);
    return $cache[$repo['name']]['open'];
}

function panel_repo(string $ws, array $repo): array
{
    $dir = "$ws/{$repo['path']}";
    $row = ['name' => $repo['name'], 'cloned' => is_dir($dir), 'branch' => null, 'uncommitted' => null, 'base' => null, 'ahead' => null, 'behind' => null, 'prs' => null];
    if (!$row['cloned']) {
        return $row;
    }
    [, $branch] = run(['git', 'rev-parse', '--abbrev-ref', 'HEAD'], $dir);
    [, $status] = run(['git', 'status', '--porcelain'], $dir);
    $row['branch'] = $branch;
    $row['uncommitted'] = $status === '' ? 0 : count(explode("\n", $status));
    // The base is the remote's default branch as last fetched: a panel that redraws does not fetch.
    // A repo whose work branch is not the remote's default names it: "base" in its entry of project/muster.json.
    [$code, $base] = isset($repo['base']) ? [0, 'origin/' . $repo['base']] : run(['git', 'rev-parse', '--abbrev-ref', 'origin/HEAD'], $dir);
    if ($code === 0 && $base !== '') {
        [$code, $counts] = run(['git', 'rev-list', '--left-right', '--count', "$base...HEAD"], $dir);
        if ($code === 0 && preg_match('/^(\d+)\s+(\d+)$/', $counts, $m)) {
            $row['base'] = $base;
            $row['behind'] = (int) $m[1];
            $row['ahead'] = (int) $m[2];
        }
    }
    $row['prs'] = open_pull_requests($ws, $repo);
    return $row;
}

/**
 * A part of the panel that is the same for every session, kept under runs/panel/ for a few seconds so that
 * several sessions polling at once share one piece of work. With $reuse false it is built and stored anew.
 * One load builds at a time: the others wait for it and read its answer.
 */
function panel_shared(string $ws, string $key, int $seconds, bool $reuse, string $mark, callable $build): array
{
    @mkdir("$ws/runs/panel", 0777, true);
    $file = "$ws/runs/panel/shared.json";
    $lock = @fopen("$ws/runs/panel/shared.lock", 'c');
    if ($lock !== false) {
        flock($lock, LOCK_EX);
    }
    try {
        $all = read_json($file);
        $entry = $all[$key] ?? null;
        if ($reuse && is_array($entry) && ($entry['mark'] ?? null) === $mark && abs(time() - (int) ($entry['at'] ?? 0)) < $seconds) {
            return (array) $entry['value'];
        }
        $value = $build();
        $all = read_json($file);
        $all[$key] = ['at' => time(), 'mark' => $mark, 'value' => $value];
        write_json($file, $all);
        return $value;
    } finally {
        if ($lock !== false) {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}

/** A task the developer marked done (`muster step --done`) and has not closed yet. */
function run_finished(array $run): bool
{
    return !empty($run['finished']);
}

/**
 * Everything the panel shows, as one array.
 *
 * A polled load (one with --session, or the live terminal view: $opts['__live']) reuses the repos another
 * load read in the last seconds; --fresh, and any other call, reads them again. "merged" is worked out for
 * the other tasks only when a view asks (--merged, or the terminal view): it costs several git commands
 * per checkout, and the docked panel does not draw it.
 */
function panel_data(string $ws, array $config, array $opts): array
{
    $polled = (isset($opts['session']) || !empty($opts['__live'])) && empty($opts['fresh']);
    $share = max(0, (int) ($config['panel']['share_seconds'] ?? PANEL_SHARE_SECONDS));
    $runs = open_runs($ws);
    $order = array_keys($runs);
    // Newest step first; a task with no step yet is ordered by when its run.json was last written.
    usort($order, fn ($a, $b) => [strtotime((string) ($runs[$b]['step']['at'] ?? '')) ?: 0, (int) @filemtime("$b/run.json")] <=> [strtotime((string) ($runs[$a]['step']['at'] ?? '')) ?: 0, (int) @filemtime("$a/run.json")]);

    $currentDir = $order[0] ?? null;
    $sessionTool = null;
    if (isset($opts['task'])) {
        $currentDir = find_run($ws, (string) $opts['task']) ?? stop("no run called {$opts['task']} under runs/", 2);
        $runs[$currentDir] ??= read_json("$currentDir/run.json");
    } elseif (isset($opts['session'])) {
        // A session shows its own task or none: the workspace's newest task belongs to another session.
        $currentDir = null;
        $file = session_file($ws, (string) $opts['session']);
        $session = $file === null ? [] : read_json($file);
        $sessionTool = $session['tool'] ?? null;
        if (isset($session['task']) && isset($runs["$ws/runs/{$session['task']}"])) {
            $currentDir = "$ws/runs/{$session['task']}";
        }
    }

    $current = null;
    $checks = [];
    if ($currentDir !== null) {
        $run = $runs[$currentDir];
        $list = array_values((array) ($run['checklist'] ?? []));
        $at = strtotime((string) ($run['step']['at'] ?? '')) ?: null;
        $current = [
            'run' => basename($currentDir), 'slug' => $run['slug'] ?? basename($currentDir), 'size' => $run['size'] ?? null, 'type' => $run['type'] ?? null,
            'risky' => !empty($run['risky']), 'repos' => array_values((array) ($run['repos'] ?? [])), 'step' => $run['step']['text'] ?? null,
            'step_at' => $run['step']['at'] ?? null, 'step_age' => $at === null ? null : max(0, time() - $at), 'tool' => $sessionTool ?? ($run['step']['tool'] ?? null),
            'checklist' => $list, 'done' => count(array_filter($list, fn ($item) => ($item['state'] ?? '') === 'done')), 'total' => count($list), 'decision' => $run['decision'] ?? null,
            'built_by' => array_values((array) ($run['built_by'] ?? [])),
            'pr' => isset($run['pr']) ? "{$run['pr']['repo']} #{$run['pr']['number']}" : null, 'verdict' => $run['verdict']['verdict'] ?? null,
            'budget' => isset($run['budget']) ? (int) $run['budget'] : null, 'minutes' => run_minutes($run), 'edge' => $run['edge'] ?? null, 'rounds' => run_rounds($run),
        ];
        $current['over_budget'] = $current['budget'] !== null && $current['minutes'] !== null && $current['minutes'] > $current['budget'];
        [$reviewed, $line] = review_state($currentDir, $run, $config);
        if (($run['type'] ?? null) === 'judge') {
            // A judge run has no review of our own work: what stands before its verdict is its test plan.
            $stillOpen = judge_open($ws, $config, $currentDir);
            [$reviewed, $line] = [!$stillOpen, isset($run['verdict']) ? 'verdict: ' . str_replace('-', ' ', $run['verdict']['verdict']) : ($stillOpen ? count($stillOpen) . ' open before the verdict: muster judge ready ' . ($run['slug'] ?? '') : 'ready for the verdict')];
        }
        $current['review'] = ['ok' => $reviewed, 'text' => $line];
        $current['merged'] = task_merged($ws, $config, $run);
        $connected = connected_state($config, $run);
        $current['connected'] = $connected === null ? null : ['ok' => $connected[0], 'text' => $connected[1]];
        $need = needed_level($run, $config);
        foreach ($current['repos'] as $repo) {
            $cwd = repo_entry($config, (string) $repo) === null ? null : task_checkout($ws, $config, (string) $repo, $run);
            if ($cwd === null || !is_dir($cwd)) {
                $checks[] = ['repo' => $repo, 'commit' => null, 'branch' => null, 'dirty' => null, 'need' => $need, 'best' => null, 'gate' => 'closed', 'why' => 'the repo is not cloned'];
                continue;
            }
            $head = head_state($cwd);
            $row = ['repo' => $repo, 'commit' => $head['commit'] === null ? null : $head['short'], 'branch' => $head['branch'], 'dirty' => $head['dirty'], 'need' => $need, 'best' => null, 'gate' => 'no checks', 'why' => 'no checks are configured for this repo'];
            if (!empty($config['checks'][$repo])) {
                $row['best'] = pass_at_head($ws, $config, (string) $repo, $cwd, $why);
                $row['gate'] = $row['best'] !== null && CHECK_LEVELS[$row['best']] >= CHECK_LEVELS[$need] ? 'open' : 'closed';
                $row['why'] = $why;
            }
            $checks[] = $row;
        }
    }

    $waiting = [];
    $tasks = [];
    $sites = [];
    $finished = 0;
    $others = array_filter($order, fn ($dir) => $dir !== $currentDir && !run_finished($runs[$dir]));
    $merged = null;
    if (!empty($opts['merged'])) {
        $withWork = array_filter($others, fn ($dir) => !empty($runs[$dir]['worktrees']));
        $build = fn () => array_combine(array_map('basename', $withWork), array_map(fn ($dir) => task_merged($ws, $config, $runs[$dir]), $withWork));
        $merged = panel_shared($ws, 'merged', PANEL_MERGED_SECONDS, $polled && $share > 0, md5(implode(',', $withWork)), $build);
    }
    foreach ($order as $dir) {
        $run = $runs[$dir];
        foreach ((array) ($run['waiting'] ?? []) as $line) {
            $waiting[] = ['task' => basename($dir), 'text' => (string) $line];
        }
        if ($dir === $currentDir) {
            continue;
        }
        if (run_finished($run)) {
            $finished++;
            continue;
        }
        $tasks[] = ['run' => basename($dir), 'slug' => $run['slug'] ?? basename($dir), 'decision' => $run['decision'] ?? null, 'step' => $run['step']['text'] ?? null, 'step_at' => $run['step']['at'] ?? null,
            'tool' => $run['step']['tool'] ?? null, 'merged' => $merged === null ? null : ($merged[basename($dir)] ?? false)];
    }
    $reading = job_state($ws);
    foreach ($reading['state'] === 'done' ? to_confirm($ws) : [] as $line) {
        $waiting[] = ['task' => null, 'text' => "To confirm from the reading: $line"];
    }
    foreach (decisions($ws) as $row) {
        if ($row['status'] === 'open') {
            $waiting[] = ['task' => null, 'text' => "{$row['id']}: {$row['text']}" . ($row['notes'] !== '' ? " ({$row['notes']})" : '')];
        }
    }
    // Sites are read from every run, a closed one too: a site left running is what the developer must see.
    foreach (glob("$ws/runs/*/run.json") ?: [] as $file) {
        $env = read_json($file)['env'] ?? [];
        $task = basename(dirname($file));
        foreach ((array) ($env['sites'] ?? []) as $php => $site) {
            $sites[] = ['task' => $task, 'address' => $site['address'] ?? null, 'started' => $site['started'] ?? null, 'kind' => "php $php"];
        }
        if (isset($env['address']) && (($env['stack'] ?? null) !== 'node' || pid_alive((int) ($env['pid'] ?? 0)))) {
            $sites[] = ['task' => $task, 'address' => $env['address'], 'started' => $env['started'] ?? null, 'kind' => $env['stack'] ?? 'own'];
        }
    }

    return [
        'project' => $config['name'] ?? null, 'mode' => mode_of($config), 'generated' => date('c'),
        'setup_project' => $config['setup_project']['state'] ?? null,
        'reading' => ['state' => $reading['state'], 'started' => $reading['started'] ?? null, 'reason' => $reading['reason'] ?? null, 'required' => !empty($config['read']['required'])],
        'session' => isset($opts['session']) ? ['task' => $currentDir === null ? null : basename($currentDir)] : null,
        'current' => $current, 'waiting' => $waiting, 'checks' => $checks, 'sites' => $sites, 'tasks' => $tasks, 'finished' => $finished,
        'repos' => panel_shared($ws, 'repos', $share, $polled && $share > 0, md5((string) json_encode($config['repos'] ?? [])),
            fn () => array_map(fn ($repo) => panel_repo($ws, $repo), array_values($config['repos'] ?? []))),
    ];
}

// ---------------------------------------------------------------- the terminal view

function age(?int $seconds): string
{
    if ($seconds === null) {
        return '';
    }
    return $seconds < 90 ? "{$seconds}s ago" : ($seconds < 5400 ? round($seconds / 60) . 'm ago' : ($seconds < 172800 ? round($seconds / 3600) . 'h ago' : round($seconds / 86400) . 'd ago'));
}

/** The panel as lines of text. With $color, headings and marks carry terminal colours. */
function panel_text(array $p, bool $color): string
{
    $c = fn (string $code, string $text): string => $color ? "\033[{$code}m$text\033[0m" : $text;
    $head = fn (string $title): string => $c('1;36', $title);
    $dim = fn (string $text): string => $c('2', $text);
    $lines = [$c('1', 'MUSTER') . '  ' . ($p['project'] ?? '') . $dim('  ' . $p['mode'] . ' mode, ' . date('H:i:s')), ''];

    $reading = $p['reading'];
    if ($p['setup_project'] === 'pending') {
        $lines[] = $c('1;31', 'PROJECT NOT SET UP') . $dim('  no task can start before it. Say to your coding tool: ' . SETUP_SENTENCE);
        $lines[] = '';
    }
    if ($reading['state'] === 'running') {
        $lines[] = $c('1;33', 'READING THE PROJECT') . $dim('  since ' . date('H:i', (int) strtotime((string) $reading['started'])) . '. No task can start until it is done: muster read status');
        $lines[] = '';
    } elseif ($reading['required'] && $reading['state'] !== 'done') {
        $lines[] = $c('1;31', 'PROJECT NOT READ') . $dim('  ' . ($reading['state'] === 'failed' ? 'the last reading failed: ' . $reading['reason'] : 'no task can start before it') . '. Start it: muster read');
        $lines[] = '';
    }
    $lines[] = $head('CURRENT TASK');
    $cur = $p['current'];
    if ($cur === null) {
        $lines[] = $dim(($p['session'] ?? null) !== null
            ? '  No task in this session yet. Start one with: muster run <slug>, or record a step of an open one: muster step <slug> "<what is happening now>"'
            : '  No open task. Start one with: muster run <slug>');
    } else {
        $facts = implode(', ', array_filter([$cur['pr'] ?? null, $cur['type'], $cur['size'], $cur['risky'] ? 'risky' : null, $cur['tool'] ? "by {$cur['tool']}" : null]));
        $lines[] = '  ' . $c('1', $cur['slug']) . ($facts !== '' ? $dim("  $facts") : '');
        $stale = $cur['step_age'] !== null && $cur['step_age'] > 900;
        $lines[] = $cur['step'] === null
            ? $c('33', '  no step recorded yet') . $dim('  (muster step ' . $cur['slug'] . ' "<what is happening now>")')
            : '  ' . $cur['step'] . '  ' . $c($stale ? '33' : '2', age($cur['step_age'])) . ($cur['total'] ? '  ' . $c('1', "{$cur['done']}/{$cur['total']}") : '');
        foreach ($cur['checklist'] as $item) {
            $state = $item['state'] ?? 'todo';
            $lines[] = '    ' . ($state === 'done' ? $c('32', '[x] ') . $dim($item['label']) : ($state === 'now' ? $c('33', '[>] ') . $item['label'] : $dim('[ ] ' . $item['label'])));
        }
        if ($cur['minutes'] !== null && $cur['budget'] !== null) {
            $lines[] = '  ' . ($cur['over_budget'] ? $c('1;31', "past its budget: {$cur['minutes']} of {$cur['budget']} min") : $dim("{$cur['minutes']} of {$cur['budget']} min"))
                . ($cur['rounds']['review'] + $cur['rounds']['fix'] > 0 ? $dim('  ' . rounds_words($cur['rounds'])) : '');
        }
        if ($cur['decision'] !== null) {
            $lines[] = '  report: ' . $cur['decision'];
        }
        if ($cur['merged']) {
            $lines[] = '  ' . $c('32', 'merged') . $dim('  its branch is in the base branch: muster task close ' . $cur['slug']);
        }
    }

    $lines[] = '';
    $lines[] = $head('WAITING ON YOU') . ($p['waiting'] ? ' ' . $c('1;33', '(' . count($p['waiting']) . ')') : '');
    foreach ($p['waiting'] as $w) {
        $lines[] = '  ' . $c('33', '!') . ' ' . $w['text'] . ($w['task'] !== null && ($cur === null || $w['task'] !== $cur['run']) ? $dim("  ({$w['task']})") : '');
    }
    if (!$p['waiting']) {
        $lines[] = $dim('  Nothing.');
    }

    $lines[] = '';
    $lines[] = $head('CHECKS');
    foreach ($p['checks'] as $row) {
        $mark = $row['gate'] === 'open' ? $c('32', 'gate open  ') : ($row['gate'] === 'closed' ? $c('31', 'gate closed') : $c('33', 'no checks  '));
        $lines[] = "  $mark {$row['repo']}" . $dim('  ' . ($row['branch'] ?? '') . ($row['commit'] ? " @ {$row['commit']}" : '') . ($row['dirty'] ? ', uncommitted changes' : ''));
        $lines[] = $dim('              ' . ($row['gate'] === 'open' ? "passed {$row['best']}, needs {$row['need']}" : "needs {$row['need']}: {$row['why']}"));
    }
    if ($cur !== null) {
        $lines[] = '  ' . ($cur['review']['ok'] ? $c('32', 'review ok   ') : $c('31', 'review open ')) . $dim(' ' . $cur['review']['text']);
    }
    if ($cur !== null && $cur['connected'] !== null) {
        $lines[] = '  ' . ($cur['connected']['ok'] ? $c('32', 'other repos ') : $c('31', 'other repos ')) . $dim(' ' . $cur['connected']['text']);
    }
    if (!$p['checks']) {
        $lines[] = $dim($cur === null ? '  No task.' : '  The task names no repo yet: muster run ' . $cur['slug'] . ' --repo <repo>');
    }

    $lines[] = '';
    $lines[] = $head('TEST SITES');
    foreach ($p['sites'] as $site) {
        $started = strtotime((string) $site['started']) ?: null;
        $lines[] = '  ' . ($site['address'] ?? '?') . $dim("  {$site['task']}, {$site['kind']}" . ($started ? ', up ' . str_replace(' ago', '', age(time() - $started)) : ''));
    }
    if (!$p['sites']) {
        $lines[] = $dim('  None running.');
    }

    $lines[] = '';
    $lines[] = $head('OTHER TASKS') . ($p['tasks'] ? $dim(' (' . count($p['tasks']) . ')') : '');
    foreach ($p['tasks'] as $task) {
        $lines[] = '  ' . $task['slug'] . $dim('  ' . ($task['step'] ?? ($task['decision'] ?? 'no step yet')) . (!empty($task['tool']) ? "  (by {$task['tool']})" : '')) . (!empty($task['merged']) ? '  ' . $c('32', 'merged, close it') : '');
    }
    if (!$p['tasks'] && empty($p['finished'])) {
        $lines[] = $dim('  None.');
    }
    if (!empty($p['finished'])) {
        $lines[] = $dim("  {$p['finished']} finished, not closed yet: muster task list, then muster task close <slug>");
    }

    $lines[] = '';
    $lines[] = $head('REPOS');
    foreach ($p['repos'] as $repo) {
        if (!$repo['cloned']) {
            $lines[] = "  {$repo['name']}" . $dim('  not cloned');
            continue;
        }
        $facts = [$repo['branch']];
        $facts[] = $repo['uncommitted'] ? $c('33', "{$repo['uncommitted']} uncommitted") : 'clean';
        if ($repo['base'] !== null) {
            $facts[] = $repo['ahead'] || $repo['behind'] ? trim(($repo['ahead'] ? "{$repo['ahead']} ahead " : '') . ($repo['behind'] ? $c('33', "{$repo['behind']} behind") : '')) . " {$repo['base']}" : "level with {$repo['base']}";
        }
        if ($repo['prs'] !== null) {
            $facts[] = $repo['prs'] . ' open PR' . ($repo['prs'] === 1 ? '' : 's');
        }
        $lines[] = '  ' . $c('1', $repo['name']) . '  ' . implode($dim(' · '), $facts);
    }
    return implode("\n", $lines) . "\n";
}

function cmd_panel(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    if (!empty($opts['json'])) {
        out((string) json_encode(panel_data($ws, $config, $opts), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return 0;
    }
    $live = empty($opts['once']) && function_exists('stream_isatty') && @stream_isatty(STDOUT);
    if (!$live) {
        echo panel_text(panel_data($ws, $config, $opts + ['merged' => true]), false);
        return 0;
    }
    $every = max(1, (int) ($opts['every'] ?? 3));
    while (true) {
        // Each line is cleared to its end and the rest of the screen after the last one, so nothing flickers.
        $text = panel_text(panel_data($ws, read_json("$ws/project/muster.json"), $opts + ['merged' => true, '__live' => true]), getenv('NO_COLOR') === false);
        echo "\033[H" . str_replace("\n", "\033[K\n", $text) . "\033[2m  every {$every}s, Ctrl-C to close\033[0m\033[K\033[J";
        sleep($every);
    }
}

// ---------------------------------------------------------------- one-way doors

/** The doors of a project: name => pattern. $bad collects the names whose pattern is not valid. */
function doors(array $config, ?array &$bad = null): array
{
    $doors = ONE_WAY_DOORS;
    $bad = [];
    foreach ((array) ($config['one_way'] ?? []) as $door) {
        $name = (string) ($door['name'] ?? '');
        $match = (string) ($door['match'] ?? '');
        if ($name === '' || $match === '' || @preg_match('~' . str_replace('~', '\\~', $match) . '~i', '') === false) {
            $bad[] = $name !== '' ? $name : '(no name)';
            continue;
        }
        $doors[$name] = $match;
    }
    return $doors;
}

/** The name of the one-way door a shell command goes through, or null. */
function door_of(array $config, string $command): ?string
{
    foreach (doors($config) as $name => $match) {
        if (preg_match('~' . str_replace('~', '\\~', $match) . '~i', $command) === 1) {
            return $name;
        }
    }
    return null;
}

function cmd_doors(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $doors = doors($config, $bad);
    if ($bad) {
        stop('a one-way door in project/muster.json ("one_way") needs a "name" and a "match" that is a valid regular expression. Not usable: ' . implode(', ', $bad), 2);
    }
    if (($opts['_'][0] ?? 'list') === 'test') {
        $command = (string) ($opts['_'][1] ?? stop('usage: muster doors test "<command>"', 2));
        $door = door_of($config, $command);
        out($door === null ? 'Not a one-way door.' : "One-way door: $door. A coding tool does not run this on its own.");
        return $door === null ? 0 : 1;
    }
    out('One-way doors: a coding tool is stopped before a command that matches one (Claude Code asks you; Codex is blocked).');
    foreach (array_keys(HOOK_FILES) as $tool) {
        if (in_array($tool, $config['tools'] ?? [], true) && !in_array('pre', hooks_wanted($config, $tool), true)) {
            out("  In $tool the hook that does this is switched off for this project (\"hooks\" in project/muster.json): nothing stops $tool before a one-way door.");
        }
    }
    foreach ($doors as $name => $match) {
        out(sprintf('  %-28s %s%s', $name, $match, isset(ONE_WAY_DOORS[$name]) ? '' : '  (this project)'));
    }
    out('Add your own under "one_way" in project/muster.json: [{"name": "send the newsletter", "match": "newsletter:send"}]. Try one: muster doors test "<command>"');
    return 0;
}

// ---------------------------------------------------------------- the hooks

/**
 * Called by a coding tool's own hooks, with the event as JSON on standard input. A hook must never break
 * the tool it runs in: whatever is wrong, it says nothing and exits 0.
 */
function cmd_hook(array $opts): int
{
    try {
        $event = $opts['_'][0] ?? '';
        $input = json_decode((string) stream_get_contents(STDIN), true);
        if (!is_array($input) || !in_array($event, HOOK_EVENTS, true)) {
            return 0;
        }
        $ws = realpath((string) ($input['cwd'] ?? getcwd()));
        while ($ws !== false && $ws !== '/' && !is_file("$ws/project/muster.json")) {
            $ws = dirname($ws);
        }
        if ($event === 'pre') {
            if ($ws === false || !is_file("$ws/project/muster.json")) {
                return 0;
            }
            $command = $input['tool_input']['command'] ?? null;
            $command = is_array($command) ? implode(' ', array_map('strval', $command)) : $command;
            // Only a command that is about to be run is judged: not text written to a file.
            $runs = in_array($input['tool_name'] ?? '', ['Bash', 'shell', 'exec_command', 'local_shell', 'unified_exec'], true);
            $door = is_string($command) && $runs ? door_of(read_json("$ws/project/muster.json"), $command) : null;
            if ($door === null) {
                return 0;
            }
            $reason = "Muster: this command goes through a one-way door of this project ($door). It cannot be taken back, so the developer decides.";
            $named = (array) ($opts['tool'] ?? []);
            if (($named ? end($named) : 'claude') === 'claude') {
                out((string) json_encode(['hookSpecificOutput' => ['hookEventName' => 'PreToolUse', 'permissionDecision' => 'ask', 'permissionDecisionReason' => $reason]], JSON_UNESCAPED_SLASHES));
                return 0;
            }
            fwrite(STDERR, "$reason Do not run it another way: tell the developer the exact command and stop.\n");
            return 2;
        }
        $file = $ws === false || !is_file("$ws/project/muster.json") ? null : session_file($ws, (string) ($input['session_id'] ?? ''));
        if ($file === null) {
            return 0;
        }
        $config = read_json("$ws/project/muster.json");
        use_timezone(in_array($config['timezone'] ?? null, \DateTimeZone::listIdentifiers(), true) ? $config['timezone'] : null);
        $session = read_json($file) + ['calls' => 0, 'task' => null, 'step_seen' => 0];
        $named = (array) ($opts['tool'] ?? []);
        $tool = $named ? (string) end($named) : ($session['tool'] ?? null);
        $session['tool'] = $tool === null ? null : (TOOL_ALIASES[$tool] ?? $tool);

        $command = $input['tool_input']['command'] ?? '';
        $command = is_array($command) ? implode(' ', array_map('strval', $command)) : (string) $command;
        $ranStep = false;
        if ($event === 'tool' && preg_match('/\bmuster\s+(step|run)\s+["\']?([a-z0-9]+(?:-[a-z0-9]+)*)/', $command, $m) && ($dir = find_run($ws, $m[2])) !== null) {
            $session['task'] = basename($dir);
            $ranStep = $m[1] === 'step';
        }
        $run = $session['task'] === null ? [] : read_json("$ws/runs/{$session['task']}/run.json");
        $stepAt = strtotime((string) ($run['step']['at'] ?? '')) ?: 0;
        if ($stepAt > (int) $session['step_seen']) {
            $session['step_seen'] = $stepAt;
            $session['calls'] = 0;
        }

        $block = null;
        if ($event === 'tool') {
            $session['calls'] += $ranStep ? 0 : 1;
        } elseif (empty($input['stop_hook_active']) && $run && empty($run['closed']) && $session['calls'] >= (int) ($config['panel']['stale_calls'] ?? STALE_CALLS)) {
            $slug = $run['slug'] ?? $session['task'];
            $block = "Muster: {$session['calls']} tool calls since the step of task $slug was last recorded" . ($stepAt ? ' (' . age(time() - $stepAt) . ')' : ' (never)')
                . ", so the developer's panel is behind. Before you end the turn, run: muster step $slug \"<what is happening now>\""
                . ' with --at <n> for the checklist item in work, --waiting "<what waits on the developer>" for anything that needs their word, --answered "<line or its number>" for one they answered, --done when the task is finished. Then finish your reply.';
            $session['calls'] = 0;
        }
        $session['at'] = date('c');
        write_json($file, $session);
        if ($block !== null) {
            out((string) json_encode(['decision' => 'block', 'reason' => $block], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
    } catch (\Throwable) {
        // Silent by design.
    }
    return 0;
}

/**
 * Keep Muster's hooks in a tool's own hooks file, beside whatever the developer has there. Returns the
 * line to report, or null when nothing changes.
 */
/**
 * The hooks of Muster a project wants for a tool: the names among pre, tool and stop. A project switches
 * them off under "hooks" in project/muster.json: false for all tools, {"claude": false} for one tool,
 * {"claude": {"stop": false}} for one hook. $bad collects names that are not a hook.
 */
function hooks_wanted(array $config, string $tool, ?array &$bad = null): array
{
    $bad ??= [];
    $names = array_values(HOOK_EVENTS);
    $set = $config['hooks'] ?? true;
    if ($set === false) {
        return [];
    }
    $forTool = is_array($set) ? ($set[$tool] ?? true) : true;
    if ($forTool === false) {
        return [];
    }
    foreach (is_array($forTool) ? $forTool : [] as $name => $on) {
        if (!in_array($name, $names, true)) {
            $bad[] = "\"hooks\" > \"$tool\" > \"$name\" in project/muster.json is not a hook of Muster. The hooks: " . implode(', ', $names);
        } elseif ($on === false) {
            $names = array_values(array_diff($names, [$name]));
        }
    }
    return $names;
}

/** $wanted: true for every hook, false for none, or the names (pre, tool, stop) to keep. */
function sync_hooks(string $ws, string $tool, bool|array $wanted, bool $check): ?string
{
    $names = $wanted === true ? array_values(HOOK_EVENTS) : ($wanted === false ? [] : $wanted);
    $wanted = (bool) $names;    $rel = HOOK_FILES[$tool];
    $path = "$ws/$rel";
    $exists = is_file($path);
    $data = $exists ? json_decode((string) file_get_contents($path)) : new \stdClass();
    if (!$data instanceof \stdClass) {
        return $wanted ? "kept     $rel (it is not a JSON object, so Muster's hooks were not written)" : null;
    }
    $before = json_encode($data);
    $hooks = isset($data->hooks) && $data->hooks instanceof \stdClass ? $data->hooks : new \stdClass();
    foreach (get_object_vars($hooks) as $event => $groups) {
        $kept = [];
        foreach (is_array($groups) ? $groups : [] as $group) {
            if ($group instanceof \stdClass && is_array($group->hooks ?? null)) {
                $mine = fn ($h) => $h instanceof \stdClass && str_starts_with((string) ($h->command ?? ''), 'muster hook ');
                if (array_filter($group->hooks, $mine)) {
                    $group->hooks = array_values(array_filter($group->hooks, fn ($h) => !$mine($h)));
                    if (!$group->hooks) {
                        continue;
                    }
                }
            }
            $kept[] = $group;
        }
        if (is_array($groups)) {
            if ($kept) {
                $hooks->$event = $kept;
            } else {
                unset($hooks->$event);
            }
        }
    }
    if ($wanted) {
        foreach (array_filter(HOOK_EVENTS, fn ($name) => in_array($name, $names, true)) as $event => $name) {
            $hooks->$event = array_merge($hooks->$event ?? [], [(object) ['hooks' => [(object) ['type' => 'command', 'command' => "muster hook $name --tool $tool"]]]]);
        }
    }
    if (get_object_vars($hooks)) {
        $data->hooks = $hooks;
    } else {
        unset($data->hooks);
    }
    if (json_encode($data) === $before && ($exists || !$wanted)) {
        return null;
    }
    if (!get_object_vars($data)) {
        if ($exists && !$check) {
            unlink($path);
            if (count(scandir(dirname($path)) ?: []) === 2) {
                rmdir(dirname($path));
            }
        }
        return $exists ? "removed  $rel" : null;
    }
    if (!$check) {
        write_file($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }
    return ($exists ? 'updated  ' : 'added    ') . "$rel (Muster's hooks: the panel's step record and the one-way doors)";
}
