<?php
/**
 * The project's own working files and what reads them: the decision ledger, the definition of done, the
 * handoff, the merge gate, pages for the browser, and closing a task.
 *
 * All of these live under project/ or runs/ in the workspace. `muster update` never changes them.
 */
declare(strict_types=1);

namespace Muster;

const PROJECT_TEMPLATES = ['decisions' => 'decisions.md', 'done' => 'done.md', 'handoff' => 'handoff.md', 'invariants' => 'invariants.md', 'features' => 'features.md', 'rules' => 'rules.md'];
const DECISION_STATUSES = ['locked', 'provisional', 'open', 'rejected'];
const MERGE_GATES = [
    'project' => [
        'The gate is the project\'s own, as project/workflow.md states it under "Merge gate", with the file and line it came from.',
        'Follow it as written. Do not add a branch, a pull request or a review round the project does not use.',
        'Where it needs a person (a merge, a release, a tag), only the developer does that, on their word for that change.',
    ],
    'reviewed-pr' => [
        'A change reaches the shared branch through a pull request that someone other than its author has reviewed.',
        'Open the pull request once the checks and the review for the task\'s size are done, show it, and leave it open.',
        'Only the developer merges, and only after saying so for that pull request. An earlier or general go-ahead does not count.',
    ],
    'self-merge-pr' => [
        'A change reaches the shared branch through a pull request that is kept as the record of the change.',
        'Its author may merge it once every check has passed at its head commit and the review has no open blocker or major finding.',
        'Say in the pull request which checks passed and at which commit before merging. A failed or missing check means it stays open.',
    ],
    'direct' => [
        'There is no pull request into the integration branch: a change is committed to it directly.',
        'The gate is local: the full check set must have passed at the commit, and the review is done before the commit is made, as a file in the run folder.',
        'Follow the project\'s own commit rules exactly. Releases go out through the project\'s release step, which is not part of a task.',
    ],
];

function template_path(string $name): string
{
    $file = PROJECT_TEMPLATES[$name];
    $inProject = core_dir() . "/templates/workspace/project/$file";
    return is_file($inProject) ? $inProject : core_dir() . "/templates/workspace/$file";
}

/** Project files a workspace should have and does not: name => relative path. */
function missing_project_files(string $ws): array
{
    $missing = [];
    // In vigilant mode the decision record, the definition of done and the handoff are the project's own.
    $vigilant = mode_of(read_json("$ws/project/muster.json")) === 'vigilant';
    foreach (PROJECT_TEMPLATES as $name => $file) {
        if (!is_file("$ws/project/$file") && (!$vigilant || $name === 'rules')) {
            $missing[$name] = "project/$file";
        }
    }
    return $missing;
}

function cmd_template(array $opts): int
{
    $ws = workspace_dir($opts);
    $name = $opts['_'][0] ?? stop('which file? One of: ' . implode(', ', array_keys(PROJECT_TEMPLATES)), 2);
    if (!isset(PROJECT_TEMPLATES[$name])) {
        stop("no template called $name. Known: " . implode(', ', array_keys(PROJECT_TEMPLATES)), 2);
    }
    $target = "$ws/project/" . PROJECT_TEMPLATES[$name];
    if (is_file($target)) {
        stop('project/' . PROJECT_TEMPLATES[$name] . ' already exists. It is yours; Muster does not overwrite it.');
    }
    write_file($target, (string) file_get_contents(template_path($name)));
    out('created  project/' . PROJECT_TEMPLATES[$name]);
    return 0;
}

// ---------------------------------------------------------------- decisions

/** The ledger's rows: [['id' => 'D1', 'date', 'status', 'by', 'text', 'notes'], ...]. */
function decisions(string $ws): array
{
    $rows = [];
    foreach (explode("\n", (string) @file_get_contents("$ws/project/decisions.md")) as $line) {
        if (preg_match('/^\|\s*(D\d+)\s*\|\s*([^|]*)\|\s*([^|]*)\|\s*([^|]*)\|\s*([^|]*)\|\s*([^|]*)\|/', $line, $m)) {
            $rows[] = ['id' => $m[1], 'date' => trim($m[2]), 'status' => trim($m[3]), 'by' => trim($m[4]), 'text' => trim($m[5]), 'notes' => trim($m[6])];
        }
    }
    return $rows;
}

function cmd_decision(array $opts): int
{
    $ws = workspace_dir($opts);
    $args = $opts['_'] ?? [];
    $action = $args[0] ?? 'list';
    $file = "$ws/project/decisions.md";
    $rows = decisions($ws);

    if ($action === 'list') {
        $only = $opts['status'] ?? null;
        $shown = 0;
        foreach ($rows as $row) {
            if ($only !== null && $row['status'] !== $only) {
                continue;
            }
            $shown++;
            out(sprintf('%-5s%-12s %s  %s%s', $row['id'], $row['status'], $row['date'], $row['text'], $row['notes'] !== '' ? "  ({$row['notes']})" : ''));
        }
        if ($shown === 0) {
            out($only !== null ? "No decisions with status $only." : 'No decisions yet. Add one with: muster decision add "<ruling or question>" --status locked|provisional|open|rejected');
        }
        return 0;
    }

    if ($action === 'add') {
        $text = trim((string) ($args[1] ?? ''));
        if ($text === '') {
            stop('say the ruling or the question: muster decision add "<text>" --status <status>', 2);
        }
        $status = (string) ($opts['status'] ?? '');
        if (!in_array($status, DECISION_STATUSES, true)) {
            stop('a decision has a status: --status ' . implode('|', DECISION_STATUSES) . '. locked: build on it. provisional: build, and flag what would be costly to reverse. open: stop and ask. rejected: do not reopen without new evidence.', 2);
        }
        $notes = [];
        if (isset($opts['amends'])) {
            $amends = strtoupper((string) $opts['amends']);
            if (!in_array($amends, array_column($rows, 'id'), true)) {
                stop("there is no decision $amends to amend. See: muster decision list", 2);
            }
            $notes[] = "amends $amends";
        }
        if (isset($opts['blocks'])) {
            $notes[] = 'blocks: ' . $opts['blocks'];
        }
        if (!is_file($file)) {
            write_file($file, (string) file_get_contents(template_path('decisions')));
        }
        $next = 'D' . (max(array_merge([0], array_map(fn ($r) => (int) substr($r['id'], 1), $rows))) + 1);
        $clean = fn (string $v): string => trim(str_replace(['|', "\n", "\r"], ['/', ' ', ' '], $v));
        $line = "| $next | " . date('Y-m-d') . " | $status | " . $clean((string) ($opts['by'] ?? 'developer')) . ' | ' . $clean($text) . ' | ' . $clean(implode('; ', $notes)) . " |\n";
        file_put_contents($file, rtrim((string) file_get_contents($file), "\n") . "\n" . $line);
        out("$next  $status  $text");
        return 0;
    }

    stop("unknown action: decision $action. Use add or list. A ruling is changed by adding a new one with --amends, never by editing the old line.", 2);
}

function cmd_gate(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $gate = (string) ($config['merge_gate'] ?? 'reviewed-pr');
    if (!isset(MERGE_GATES[$gate])) {
        stop("unknown merge_gate in project/muster.json: \"$gate\". It is one of: " . implode(', ', array_keys(MERGE_GATES)), 2);
    }
    out("Merge gate: $gate");
    foreach (MERGE_GATES[$gate] as $line) {
        out("- $line");
    }
    $open = array_values(array_filter(decisions($ws), fn ($r) => $r['status'] === 'open'));
    if ($open) {
        out('');
        out('Open decisions. Work that touches one stops until the developer rules:');
        foreach ($open as $row) {
            out("- {$row['id']}: {$row['text']}" . ($row['notes'] !== '' ? " ({$row['notes']})" : ''));
        }
    }
    if (!isset($opts['task'])) {
        return 0;
    }
    // For one task: a rule in prose is not enough, so the pass is looked up, per repo, at the commit.
    $dir = find_run($ws, (string) $opts['task']) ?? stop("no run called {$opts['task']} under runs/", 2);
    $run = read_json("$dir/run.json");
    if (($run['type'] ?? null) === 'judge') {
        // Someone else's pull request: not ours to merge. What stands before its verdict is its test plan.
        out('');
        out(basename($dir) . " judges {$run['pr']['repo']} #{$run['pr']['number']}: it is not ours to merge. Before its verdict:");
        $open = judge_open($ws, $config, $dir);
        foreach ($open as $line) {
            out('- ' . preg_replace('/\s{2,}/', ': ', $line));
        }
        out($open ? 'No verdict until every line above is met.' : '- nothing is open: muster judge verdict ' . ($run['slug'] ?? $opts['task']) . ' <verdict>');
        return $open ? 1 : 0;
    }
    if (empty($run['repos'])) {
        stop("the run does not say which repos the task touches. Record them with: muster run {$opts['task']} --repo <repo>", 2);
    }
    $need = needed_level($run, $config, $levelWhy);
    out('');
    out('Checks needed before the gate for ' . basename($dir) . ": $need" . (!empty($run['risky']) ? ' (a risky area always needs the full set)' : ($levelWhy !== null ? " ($levelWhy)" : '') . ' (size ' . ($run['size'] ?? 'standard, by default') . ')'));
    $closed = true;
    foreach ($run['repos'] as $repo) {
        $entry = repo_entry($config, (string) $repo);
        if (empty($config['checks'][$repo])) {
            out("- $repo: no checks are configured, so nothing can show a pass. Say so to the developer.");
            continue;
        }
        $best = pass_at_head($ws, $config, (string) $repo, task_checkout($ws, $config, (string) $repo, $run), $why);
        $ok = $best !== null && CHECK_LEVELS[$best] >= CHECK_LEVELS[$need];
        $closed = $closed && $ok;
        out("- $repo: " . ($ok ? "pass ($why)" : "NO $need pass: $why. Run: muster check $repo --level $need"));
    }
    foreach (dependents($config, array_map('strval', (array) $run['repos'])) as $dependent => $upstream) {
        if (empty($config['checks'][$dependent])) {
            out("- $dependent: depends on $upstream, which this task changes, and has no checks configured, so nothing can show that it still works. Say so to the developer.");
            continue;
        }
        $best = pass_at_head($ws, $config, $dependent, task_checkout($ws, $config, $dependent, $run), $why);
        $ok = $best === 'full';
        $closed = $closed && $ok;
        out("- $dependent (depends on $upstream, which this task changes): " . ($ok ? "pass ($why)" : "NO full pass: $why. Run: muster check --task " . ($run['slug'] ?? $opts['task'])));
    }
    if (($run['type'] ?? null) === 'fix') {
        $gaps = fix_gaps((string) $opts['task'], $run, $note);
        foreach ($gaps as $gap) {
            out("- fix: $gap");
        }
        if (!$gaps) {
            out("- fix: $note");
        }
        $closed = $closed && !$gaps;
    }
    foreach (open_corrections($ws, $config) as $key => $times) {
        out("- correction: \"$key\" was given $times times and no check holds it. Write the test or gate, see it fail, then: muster pattern check $key --guard \"<it>\" --failing \"<the line>\" (or muster pattern dismiss $key --reason \"<why no check can hold it>\")");
        $closed = false;
    }
    $connected = connected_state($config, $run);
    if ($connected !== null) {
        out('- connected repos: ' . $connected[1]);
        $closed = $closed && $connected[0];
    }
    if (handover_needed($config, $run)) {
        // "Built" means the product was used: the builder's hand-over, with its proof, comes before the review.
        $lacking = handover_open($dir, $handoverNotes);
        out('- hand-over: ' . ($lacking ? implode('; ', $lacking) . '. The builder fills it: muster handover ' . ($run['slug'] ?? $opts['task']) : 'complete' . ($handoverNotes ? ' (' . implode('; ', $handoverNotes) . ')' : '')));
        $closed = $closed && !$lacking;
    }
    [$reviewed, $line] = review_state($dir, $run, $config);
    out("- review: $line");
    $closed = $closed && $reviewed;
    if (!$closed) {
        out('The gate is closed for this task until every line above is met.');
    }
    return $closed ? 0 : 1;
}

// ---------------------------------------------------------------- pages

function md_inline(string $text): string
{
    $text = e($text);
    $text = preg_replace('/`([^`]+)`/', '<code>$1</code>', $text);
    $text = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', (string) $text);
    return (string) preg_replace('/\[([^\]]+)\]\((https?:\/\/[^)\s]+)\)/', '<a href="$2">$1</a>', (string) $text);
}

/** Markdown as HTML, without a page around it. Everything is escaped first; no raw HTML passes. */
function md_body(string $markdown): string
{
    $lines = explode("\n", str_replace("\r\n", "\n", $markdown));
    $html = '';
    $paragraph = [];
    $flush = function () use (&$paragraph, &$html) {
        if ($paragraph) {
            $html .= '<p>' . md_inline(implode(' ', $paragraph)) . "</p>\n";
            $paragraph = [];
        }
    };
    $cells = fn (string $line): array => array_map('trim', explode('|', trim(trim($line), '|')));
    for ($i = 0; $i < count($lines); $i++) {
        $line = $lines[$i];
        if (preg_match('/^\s*(```|~~~)/', $line)) {
            $flush();
            $code = [];
            for ($i++; $i < count($lines) && !preg_match('/^\s*(```|~~~)/', $lines[$i]); $i++) {
                $code[] = $lines[$i];
            }
            $html .= '<pre><code>' . e(implode("\n", $code)) . "</code></pre>\n";
        } elseif (preg_match('/^(#{1,6})\s+(.*)$/', $line, $m)) {
            $flush();
            $level = strlen($m[1]);
            $html .= "<h$level>" . md_inline($m[2]) . "</h$level>\n";
        } elseif (preg_match('/^\s*\|.*\|\s*$/', $line) && isset($lines[$i + 1]) && preg_match('/^\s*\|[\s:|-]+\|\s*$/', $lines[$i + 1])) {
            $flush();
            $html .= '<table><thead><tr>' . implode('', array_map(fn ($c) => '<th>' . md_inline($c) . '</th>', $cells($line))) . "</tr></thead><tbody>\n";
            for ($i += 2; $i < count($lines) && preg_match('/^\s*\|.*\|\s*$/', $lines[$i]); $i++) {
                $html .= '<tr>' . implode('', array_map(fn ($c) => '<td>' . md_inline($c) . '</td>', $cells($lines[$i]))) . "</tr>\n";
            }
            $i--;
            $html .= "</tbody></table>\n";
        } elseif (preg_match('/^\s*([-*]|\d+\.)\s+(.*)$/', $line, $m)) {
            $flush();
            $tag = ctype_digit($m[1][0]) ? 'ol' : 'ul';
            $items = [];
            for (; $i < count($lines); $i++) {
                if (preg_match('/^\s*([-*]|\d+\.)\s+(.*)$/', $lines[$i], $m)) {
                    $items[] = $m[2];
                } elseif ($items && preg_match('/^\s{2,}\S/', $lines[$i])) {
                    $items[count($items) - 1] .= ' ' . trim($lines[$i]);
                } else {
                    break;
                }
            }
            $i--;
            $html .= "<$tag>" . implode('', array_map(fn ($item) => '<li>' . md_inline($item) . '</li>', $items)) . "</$tag>\n";
        } elseif (trim($line) === '') {
            $flush();
        } else {
            $paragraph[] = trim($line);
        }
    }
    $flush();
    return $html;
}

/** A small Markdown renderer for briefs, plans and notes: one page with its own style. */
function md_to_html(string $markdown, string $title): string
{
    $html = md_body($markdown);
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($title) . '</title><style>'
        . ':root{--bg:#fff;--fg:#1a1a1a;--dim:#666;--line:#ddd;--code:#f4f4f4}'
        . '@media (prefers-color-scheme:dark){:root{--bg:#0d1117;--fg:#e6edf3;--dim:#8b949e;--line:#30363d;--code:#161b22}}'
        . 'body{background:var(--bg);color:var(--fg);font:16px/1.6 system-ui,sans-serif;max-width:820px;margin:0 auto;padding:28px 16px}'
        . 'h1{font-size:26px}h2{font-size:20px;margin-top:32px;border-bottom:1px solid var(--line);padding-bottom:4px}h3{font-size:17px}'
        . 'table{border-collapse:collapse;width:100%;margin:12px 0;display:block;overflow-x:auto}th,td{border:1px solid var(--line);padding:6px 10px;text-align:left;vertical-align:top}'
        . 'code{background:var(--code);padding:1px 4px;border-radius:4px;font-size:14px}pre{background:var(--code);padding:12px;border-radius:6px;overflow-x:auto}pre code{padding:0}'
        . 'a{color:inherit}.foot{color:var(--dim);font-size:13px;margin-top:40px}'
        . '</style></head><body>' . "\n" . $html
        . '<p class="foot">Made by muster page on ' . e(date('Y-m-d H:i T')) . ' from ' . e($title) . '.</p></body></html>' . "\n";
}

/** A path the developer gave, resolved and checked to be inside the workspace. */
function workspace_file(string $ws, string $path): string
{
    $real = realpath(str_starts_with($path, '/') ? $path : "$ws/$path");
    if ($real === false || !str_starts_with($real, $ws . '/') || !is_file($real)) {
        stop("no such file inside this workspace: $path", 2);
    }
    return $real;
}

function cmd_page(array $opts): int
{
    $ws = workspace_dir($opts);
    $file = workspace_file($ws, (string) ($opts['_'][0] ?? stop('which file? muster page <file.md>', 2)));
    if (!str_ends_with($file, '.md')) {
        stop('muster page turns a Markdown file into a page; this is not one: ' . substr($file, strlen($ws) + 1), 2);
    }
    $target = substr($file, 0, -3) . '.html';
    write_file($target, md_to_html((string) file_get_contents($file), substr($file, strlen($ws) + 1)));
    $rel = substr($target, strlen($ws) + 1);
    out("page     $rel");
    out(page_address($ws, $rel));
    return 0;
}

function serve_port(array $config): int
{
    return (int) ($config['serve_port'] ?? 8791);
}

/** Which workspace answers on a port: the page server says so itself. Null when nothing of Muster's is there. */
function served_root(int $port): ?string
{
    $ctx = stream_context_create(['http' => ['timeout' => 1, 'ignore_errors' => true]]);
    $body = @file_get_contents("http://127.0.0.1:$port/__muster", false, $ctx);
    return is_string($body) && str_starts_with($body, 'muster ') ? trim(substr($body, 7)) : null;
}

/**
 * The port this workspace's pages are served on, with the server started when it is not running. Several
 * workspaces can serve at once: each takes the first port from its own that is free or already its own.
 * Null when it could not be started (or MUSTER_NO_AUTOSERVE is set).
 */
function ensure_served(string $ws): ?int
{
    $first = serve_port(read_json("$ws/project/muster.json"));
    $mine = sha1($ws);
    $free = null;
    for ($port = $first; $port < $first + 10; $port++) {
        if (served_root($port) === $mine) {
            return $port;
        }
        if ($free === null && port_is_free($port)) {
            $free = $port;
        }
    }
    if ($free === null || getenv('MUSTER_NO_AUTOSERVE')) {
        return null;
    }
    @mkdir("$ws/runs/panel", 0777, true);
    $command = 'MUSTER_SERVE_ROOT=' . escapeshellarg($ws) . ' nohup ' . escapeshellarg(PHP_BINARY) . ' -S ' . escapeshellarg("127.0.0.1:$free") . ' ' . escapeshellarg(__DIR__ . '/serve-router.php')
        . ' > ' . escapeshellarg("$ws/runs/panel/serve.log") . ' 2>&1 & echo $!';
    $pid = (int) trim((string) shell_exec($command));
    for ($i = 0; $i < 30 && served_root($free) !== $mine; $i++) {
        usleep(100000);
    }
    if (served_root($free) !== $mine) {
        return null;
    }
    write_json("$ws/runs/panel/serve.json", ['pid' => $pid, 'port' => $free, 'started' => date('c')]);
    return $free;
}

/** The address of a page or an image of this workspace, as one line a person can click. */
function page_address(string $ws, string $rel): string
{
    $port = ensure_served($ws);
    return $port !== null ? "http://127.0.0.1:$port/$rel"
        : 'http://127.0.0.1:' . serve_port(read_json("$ws/project/muster.json")) . "/$rel" . (getenv('MUSTER_NO_AUTOSERVE') ? '' : "\n(the page server could not be started: run `muster serve` in another terminal)");
}

/** runs/index.html: every run that has a report page, newest first, with its decision and open findings. */
function write_runs_index(string $ws): int
{
    $rows = '';
    $count = 0;
    $dirs = glob("$ws/runs/*", GLOB_ONLYDIR) ?: [];
    rsort($dirs);
    foreach ($dirs as $dir) {
        if (!is_file("$dir/report.html")) {
            continue;
        }
        $run = read_json("$dir/run.json");
        $name = basename($dir);
        $decision = (string) ($run['decision'] ?? 'No verdict yet');
        $rows .= '<tr><td class="dim">' . e(substr($name, 0, 10)) . '</td><td><a href="' . e($name) . '/report.html">' . e(substr($name, 11) ?: $name) . '</a>'
            . (!empty($run['plain']) ? '<br><span class="dim">' . e($run['plain']) . '</span>' : '') . '</td><td>' . e(implode(', ', (array) ($run['repos'] ?? []))) . '</td>'
            . '<td class="' . e(strtolower(str_replace(' ', '-', $decision))) . '"><strong>' . e($decision) . '</strong></td><td>' . e((string) ($run['open_findings'] ?? '')) . '</td>'
            . '<td>' . (is_file("$dir/video/film.mp4") ? 'film' : '') . '</td></tr>';
        $count++;
    }
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Runs</title><style>'
        . ':root{--bg:#fff;--fg:#1a1a1a;--dim:#666;--line:#ddd;--ship:#1a7f37;--notes:#9a6700;--fix:#cf222e;--none:#57606a}'
        . '@media (prefers-color-scheme:dark){:root{--bg:#0d1117;--fg:#e6edf3;--dim:#8b949e;--line:#30363d;--ship:#3fb950;--notes:#d29922;--fix:#f85149;--none:#8b949e}}'
        . 'body{background:var(--bg);color:var(--fg);font:15px/1.5 system-ui,sans-serif;max-width:960px;margin:0 auto;padding:24px 16px}a{color:inherit}'
        . 'table{border-collapse:collapse;width:100%}th,td{border-bottom:1px solid var(--line);padding:6px 8px;text-align:left;vertical-align:top}.dim{color:var(--dim)}'
        . '.ship{color:var(--ship)}.ship-with-notes{color:var(--notes)}.fix-first{color:var(--fix)}.no-verdict-yet{color:var(--none)}'
        . '</style></head><body><h1>Runs</h1>'
        . ($rows === '' ? '<p class="dim">No run has a report page yet.</p>' : '<table><tr><th>Date</th><th>Task</th><th>Repos</th><th>Decision</th><th>Open findings</th><th></th></tr>' . $rows . '</table>')
        . '<p class="dim">Made by muster report on ' . e(date('Y-m-d H:i T')) . '.</p></body></html>' . "\n";
    write_file("$ws/runs/index.html", $html);
    return $count;
}

/** The address of a page, an image or a Markdown file of the workspace. */
function cmd_link(array $opts): int
{
    $ws = workspace_dir($opts);
    $file = workspace_file($ws, (string) ($opts['_'][0] ?? stop('which file? muster link <path>', 2)));
    $rel = substr($file, strlen($ws) + 1);
    $served = ['html', 'md', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'css', 'mp4', 'webm'];
    if (!preg_match('#^(runs|project)/#', $rel) || preg_match('#(^|/)(env/|\.)#', $rel) || !in_array(strtolower(pathinfo($rel, PATHINFO_EXTENSION)), $served, true)) {
        stop("$rel is not served: only pages, Markdown, images and films under runs/ and project/ are, and never sign-in details.", 2);
    }
    out(page_address($ws, $rel));
    return 0;
}

/** Serve the workspace's pages to this machine only. Runs until stopped. */
function cmd_serve(array $opts): int
{
    $ws = workspace_dir($opts);
    $action = $opts['_'][0] ?? null;
    if ($action === 'stop') {
        $state = read_json("$ws/runs/panel/serve.json");
        if (empty($state['pid']) || served_root((int) $state['port']) !== sha1($ws)) {
            out('No page server of this workspace is running.');
            return 0;
        }
        posix_kill((int) $state['pid'], SIGTERM);
        @unlink("$ws/runs/panel/serve.json");
        out("Stopped the page server on port {$state['port']}.");
        return 0;
    }
    if ($action === 'status') {
        $state = read_json("$ws/runs/panel/serve.json");
        out(!empty($state['port']) && served_root((int) $state['port']) === sha1($ws) ? "Serving at http://127.0.0.1:{$state['port']}/ since {$state['started']}." : 'No page server of this workspace is running. A report starts it; so does: muster serve');
        return 0;
    }
    $port = (int) ($opts['port'] ?? serve_port(read_json("$ws/project/muster.json")));
    if (served_root($port) === sha1($ws)) {
        out("Already serving this workspace at http://127.0.0.1:$port/ . Stop it with: muster serve stop");
        return 0;
    }
    if (!port_is_free($port)) {
        stop("port $port is in use. If that is an earlier `muster serve`, it is already running; otherwise set \"serve_port\" in project/muster.json.");
    }
    out("Serving pages of this workspace at http://127.0.0.1:$port/ (this machine only). Stop with Ctrl+C.");
    out('Only pages and images under runs/ and project/ are served. Sign-in details and secrets are never served.');
    passthru('MUSTER_SERVE_ROOT=' . escapeshellarg($ws) . ' ' . escapeshellarg(PHP_BINARY) . ' -S ' . escapeshellarg("127.0.0.1:$port") . ' ' . escapeshellarg(__DIR__ . '/serve-router.php'), $code);
    return (int) $code;
}

// ---------------------------------------------------------------- tasks

/** What happens to a task once its branch is merged: the developer is told (ask), or it is closed (auto). */
function cleanup_mode(array $config): string
{
    $mode = (string) ($config['cleanup'] ?? 'ask');
    if (!in_array($mode, ['ask', 'auto'], true)) {
        stop("unknown \"cleanup\" in project/muster.json: \"$mode\". It is ask (a merged task is pointed out; the default) or auto (a merged, clean task is closed and its checkout removed).", 2);
    }
    return $mode;
}

/** Close every open task whose checkouts are all merged and clean. Returns the lines to print. */
function sweep_tasks(string $ws, array $config): array
{
    $lines = [];
    foreach (open_runs($ws) as $dir => $run) {
        $rows = task_checkouts($ws, $config, $run, true);
        if (!$rows || array_filter($rows, fn ($row) => !$row['merged'] || $row['dirty'])) {
            continue;
        }
        $lines[] = 'sweep    ' . basename($dir) . ': its branch is merged';
        ob_start();
        cmd_task(['_' => ['close', basename($dir)], 'dir' => $ws]);
        $lines = array_merge($lines, array_filter(explode("\n", (string) ob_get_clean()), fn ($l) => str_starts_with($l, 'removed') || str_starts_with($l, 'kept')));
    }
    return $lines ?: ['Nothing to sweep: no open task has all its checkouts merged and clean.'];
}

function cmd_task(array $opts): int
{
    $ws = workspace_dir($opts);
    $args = $opts['_'] ?? [];
    $action = $args[0] ?? 'list';
    $config = read_json("$ws/project/muster.json");
    $auto = cleanup_mode($config) === 'auto';
    if ($action === 'sweep' || ($auto && $action === 'list')) {
        foreach (sweep_tasks($ws, $config) as $line) {
            out($line);
        }
        if ($action === 'sweep') {
            return 0;
        }
    }

    if ($action === 'list') {
        $shown = 0;
        foreach (glob("$ws/runs/[0-9][0-9][0-9][0-9]-*", GLOB_ONLYDIR) ?: [] as $stray) {
            if (!is_file("$stray/run.json")) {
                out(sprintf('%-40s %s', basename($stray), 'no run.json: not a run (muster cleanup names these too)'));
            }
        }
        $files = glob("$ws/runs/*/run.json") ?: [];
        sort($files);
        foreach ($files as $file) {
            $run = read_json($file);
            if (!empty($run['closed']) || !empty($run['standing'])) {
                continue;
            }
            $shown++;
            $sites = count($run['env']['sites'] ?? []);
            $merged = task_merged($ws, $config, $run) ? 'merged: close it with muster task close ' . ($run['slug'] ?? basename(dirname($file))) : '';
            out(rtrim(sprintf('%-40s %-16s %s', basename(dirname($file)), $run['decision'] ?? 'no report yet', implode('  ', array_filter([$sites ? "$sites test site(s) recorded" : '', $merged])))));
        }
        out($shown === 0 ? 'No open tasks.' : "$shown open task(s). Close a finished one, on the developer's word, with: muster task close <slug>");
        return 0;
    }

    if ($action === 'close') {
        $slug = $args[1] ?? stop('which task? muster task close <slug>', 2);
        $dir = find_run($ws, (string) $slug) ?? stop("no run called $slug under runs/", 2);
        $run = read_json("$dir/run.json");
        if (!empty($run['env']['sites']) && isset($config['env']['stack'])) {
            cmd_env_builtin($ws, $config, 'down', ['_' => ['down', basename($dir)]]);
            $run = read_json("$dir/run.json");
        } elseif (!empty($run['env']) && !empty($config['env']['down'])) {
            cmd_env(['_' => ['down', basename($dir)], 'dir' => $ws]);
            $run = read_json("$dir/run.json");
        }
        write_json("$dir/run.json", $run);
        foreach (remove_checkouts($ws, $config, $dir, !empty($opts['remove-work'])) as $line) {
            out($line);
        }
        $run = read_json("$dir/run.json");
        $run['closed'] = date('c');
        write_json("$dir/run.json", $run);
        out('closed   ' . substr($dir, strlen($ws) + 1));
        out('Its run folder is kept, with the brief and the reports. A checkout is removed only when it is clean and its branch is merged (or with --remove-work); branches are never removed.');
        return 0;
    }

    stop("unknown action: task $action. Use list, close or sweep.", 2);
}
