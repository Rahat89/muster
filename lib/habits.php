<?php
/**
 * Working habits that are checked, not only written down:
 *
 * - a reported defect is verified against the code before anything changes, and a fix carries a test that
 *   was seen failing first (`muster verify`, read by `muster gate --task`)
 * - a security finding is a private record with a fixed shape (`muster audit record`)
 * - a product promise names the test that guards it (`muster invariants`)
 * - cards, routers and the distribution ignore file are compared with the repo (`muster scan`)
 */
declare(strict_types=1);

namespace Muster;

const TASK_TYPES = ['fix', 'change', 'feature', 'refactor', 'judge', 'judge-group'];
const VERIFY_RESULTS = ['confirmed', 'narrower', 'not-reproduced', 'owner-call'];
const FINDING_VERDICTS = ['confirmed', 'narrower', 'refuted', 'split', 'owner-call'];
const RECORD_PARTS = [
    'Where' => 'The file and line, and the request or screen that reaches it.',
    'How to reproduce' => 'The exact steps or the request, and what comes back.',
    'What an attacker needs first' => 'No account, a subscriber account, an admin account, a link the victim opens.',
    'What they gain' => 'What they can read, change or run that they should not.',
    'Severity' => 'blocker, major or minor, with the reason in one line.',
    'The fix' => 'What was changed, with the commit once it exists.',
    'The test that guards it' => 'The test that failed before the fix and passes after, by name.',
];
const ROUTER_MAX_LINES = 35;

// ---------------------------------------------------------------- verify before fixing

function write_verification(string $dir, array $v): void
{
    $cell = fn (string $s): string => str_replace(['|', "\n"], ['\|', ' '], $s);
    $text = "# Verification\n\nEach reported defect, checked against the current code before anything was changed.\n\n| Report | Result | Evidence | Date |\n|---|---|---|---|\n";
    foreach ($v['rows'] ?? [] as $row) {
        $text .= '| ' . $cell($row['report']) . " | {$row['result']} | " . $cell($row['evidence']) . " | {$row['date']} |\n";
    }
    if (isset($v['failing'])) {
        $text .= "\n## The test seen failing before the fix\n\n```\n{$v['failing']}\n```\n";
    }
    if (isset($v['untestable'])) {
        $text .= "\n## No test can hold this fix\n\n{$v['untestable']}\n";
    }
    write_file("$dir/verification.md", $text);
}

/** What still stands between a fix and the gate: [] when nothing does. $note says what was accepted. */
function fix_gaps(string $slug, array $run, ?string &$note = null): array
{
    $v = $run['verification'] ?? [];
    $rows = $v['rows'] ?? [];
    if (!$rows) {
        return ["the report was never verified against the current code. Record it: muster verify $slug add \"<the report>\" <" . implode('|', VERIFY_RESULTS) . '> --evidence "<file and line, or what you ran>"'];
    }
    $results = array_column($rows, 'result');
    if (in_array('owner-call', $results, true)) {
        return ['a verification ended as owner-call: the developer rules before anything is fixed'];
    }
    if (!array_diff($results, ['not-reproduced'])) {
        $note = 'the report was not reproduced, so there is nothing to fix. Close it with the reason, or label any change as hardening.';
        return [];
    }
    if (isset($v['failing'])) {
        $note = 'verified, and the fix has a test that was seen failing first';
        return [];
    }
    if (isset($v['untestable'])) {
        $note = "verified; marked untestable: {$v['untestable']}";
        return [];
    }
    return ["the fix has no test that was seen failing first. Record the failing line: muster verify $slug failing \"<the line>\", or say why no test can hold it: muster verify $slug untestable \"<reason>\""];
}

function cmd_verify(array $opts): int
{
    $ws = workspace_dir($opts);
    $args = $opts['_'] ?? [];
    $slug = $args[0] ?? stop('which task? muster verify <slug> [add "<report>" <result> --evidence "<proof>" | failing "<line>" | untestable "<reason>"]', 2);
    $dir = find_run($ws, (string) $slug) ?? stop("no run called $slug under runs/", 2);
    $run = read_json("$dir/run.json");
    $v = $run['verification'] ?? [];
    $action = $args[1] ?? 'list';

    if ($action === 'list') {
        foreach ($v['rows'] ?? [] as $row) {
            out(sprintf('%-15s %s  (%s)', $row['result'], $row['report'], $row['evidence']));
        }
        out(isset($v['failing']) ? "failing first:  {$v['failing']}" : (isset($v['untestable']) ? "untestable:     {$v['untestable']}" : 'No failing test line is recorded.'));
        if (empty($v['rows'])) {
            out('No report has been verified for this task.');
        }
        return 0;
    }
    if ($action === 'add') {
        $report = trim((string) ($args[2] ?? ''));
        $result = (string) ($args[3] ?? '');
        if ($report === '' || !in_array($result, VERIFY_RESULTS, true)) {
            stop('usage: muster verify <slug> add "<the report>" <' . implode('|', VERIFY_RESULTS) . '> --evidence "<proof>"', 2);
        }
        if (empty($opts['evidence'])) {
            stop('a verification needs what it rests on: --evidence "<file and line, or the command and what it showed>"', 2);
        }
        $v['rows'][] = ['report' => $report, 'result' => $result, 'evidence' => (string) $opts['evidence'], 'date' => date('Y-m-d')];
    } elseif ($action === 'failing' || $action === 'untestable') {
        $text = trim((string) ($args[2] ?? ''));
        if ($text === '') {
            stop($action === 'failing' ? 'quote the failing line: muster verify <slug> failing "<the line the test printed before the fix>"' : 'say why no test can hold it: muster verify <slug> untestable "<reason>"', 2);
        }
        $v[$action] = $text;
    } else {
        stop("unknown action: verify $action. Use add, failing, untestable, or nothing to list.", 2);
    }
    $run['verification'] = $v;
    write_json("$dir/run.json", $run);
    write_verification($dir, $v);
    out('recorded ' . substr($dir, strlen($ws) + 1) . '/verification.md');
    return 0;
}

// ---------------------------------------------------------------- private security records

function cmd_audit_record(string $ws, array $args): int
{
    $action = $args[0];
    $slug = $args[1] ?? stop("which task? muster audit $action <slug>" . ($action === 'record' ? ' "<title>"' : ''), 2);
    $dir = find_run($ws, (string) $slug) ?? stop("no run called $slug under runs/", 2);
    $files = glob("$dir/security/finding-*.md") ?: [];
    if ($action === 'record') {
        $title = trim((string) ($args[2] ?? '')) ?: stop('give the finding a title: muster audit record <slug> "<title>"', 2);
        $file = sprintf('%s/security/finding-%02d.md', $dir, count($files) + 1);
        $text = "# $title\n\nPrivate. This file stays in the run folder until the fix is released: never in a public pull request, issue or chat.\n";
        foreach (RECORD_PARTS as $part => $hint) {
            $text .= "\n## $part\n\n<$hint>\n";
        }
        write_file($file, $text);
        out('created  ' . substr($file, strlen($ws) + 1));
        return 0;
    }
    $bad = 0;
    foreach ($files as $file) {
        $text = (string) file_get_contents($file);
        $unfilled = [];
        foreach (array_keys(RECORD_PARTS) as $part) {
            if (!preg_match('/^## ' . preg_quote($part, '/') . '[ \t]*\n(.*?)(?=^## |\z)/ms', $text, $m) || trim($m[1]) === '' || preg_match('/^<.*>$/m', $m[1])) {
                $unfilled[] = $part;
            }
        }
        $bad += $unfilled ? 1 : 0;
        out(sprintf('%-16s %s', basename($file, '.md'), $unfilled ? 'unfilled: ' . implode(', ', $unfilled) : 'complete'));
    }
    out($files ? count($files) . ' record(s), ' . $bad . ' with a part unfilled.' : 'No security record in this run.');
    return $bad > 0 ? 1 : 0;
}

// ---------------------------------------------------------------- invariants

/** Rows of project/invariants.md: promise, test, path patterns. */
function invariants(string $ws): array
{
    $rows = [];
    foreach (explode("\n", (string) @file_get_contents("$ws/project/invariants.md")) as $line) {
        $cells = array_map('trim', explode('|', trim($line, " \t|")));
        if (count($cells) < 3 || !str_starts_with(trim($line), '|') || preg_match('/^-+$/', $cells[0]) || strcasecmp($cells[0], 'Promise') === 0 || str_starts_with($cells[0], '<')) {
            continue;
        }
        preg_match_all('/`([^`]+)`/', $cells[2], $m);
        $rows[] = ['promise' => $cells[0], 'test' => trim($cells[1], '`'), 'paths' => $m[1] ?: array_filter(array_map('trim', explode(',', $cells[2])))];
    }
    return $rows;
}

function path_matches(string $pattern, string $file): bool
{
    $re = strtr(preg_quote($pattern, '~'), ['\*\*/' => '(?:.*/)?', '\*\*' => '.*', '\*' => '[^/]*', '\?' => '[^/]']);
    return (bool) preg_match('~^' . $re . '$~', $file) || (!str_contains($pattern, '*') && str_starts_with($file, rtrim($pattern, '/') . '/'));
}

function cmd_invariants(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $rows = invariants($ws);
    if (!$rows) {
        out('No invariant is listed in project/invariants.md.');
        return 0;
    }
    $repos = (array) ($opts['repo'] ?? []);
    if (!$repos) {
        foreach ($rows as $row) {
            out("- {$row['promise']}\n    guard: {$row['test']}\n    paths: " . implode(', ', $row['paths']));
        }
        return 0;
    }
    $touched = 0;
    foreach ($repos as $repo) {
        $entry = repo_entry($config, (string) $repo) ?? stop("$repo is not a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
        $files = changed_files($opts['dir-repo'] ?? "$ws/{$entry['path']}", $config);
        foreach ($rows as $row) {
            $hits = array_values(array_filter($files, fn ($f) => (bool) array_filter($row['paths'], fn ($p) => path_matches((string) $p, $f))));
            if ($hits) {
                $touched++;
                out("TOUCHED  {$row['promise']}");
                out("         run its guard, at any task size: {$row['test']}");
                out("         because of: $repo: " . implode(', ', array_slice($hits, 0, 8)) . (count($hits) > 8 ? ' and ' . (count($hits) - 8) . ' more' : ''));
            }
        }
    }
    out($touched ? "$touched invariant(s) touched. The guard test of each must run and pass, and the report names it." : 'No invariant is touched by the changed files.');
    return 0;
}

// ---------------------------------------------------------------- what scan compares with the repo

function habit_warnings(string $ws, array $config): array
{
    $warnings = [];
    $skip = fn (string $t): bool => $t === '' || (bool) preg_match('/[\s*<>{}$|]|^https?:|^[.~]?\/|^-/', $t);
    foreach ($config['repos'] ?? [] as $repo) {
        $dir = "$ws/{$repo['path']}";
        $card = "$ws/project/cards/{$repo['name']}.md";
        if (!is_dir($dir)) {
            continue;
        }
        if (is_file($card)) {
            // What a card lists as looked for and not found is not a claim that the path exists.
            $cardText = (string) preg_replace('/^#{2,3} Not found\b.*?(?=^#{1,3} |\z)/msi', '', (string) file_get_contents($card));
            preg_match_all('/`([^`\n]+)`/', $cardText, $m);
            // A card also names files of the repos it works with, and files inside a sub-package.
            $elsewhere = function (string $token) use ($ws, $config, $dir): bool {
                foreach ($config['repos'] ?? [] as $other) {
                    $rest = str_starts_with($token, $other['name'] . '/') ? substr($token, strlen($other['name']) + 1) : $token;
                    if (file_exists("$ws/{$other['path']}/$rest")) {
                        return true;
                    }
                }
                if (glob("$dir/*/$token")) {
                    return true;
                }
                return run(['git', 'check-ignore', '-q', $token], $dir)[0] === 0;
            };
            $gates = [];
            foreach (array_unique($m[1]) as $token) {
                if (preg_match('/^(npm|pnpm|yarn|composer|make)\s/', $token)) {
                    $gates[] = ['name' => 'card', 'run' => $token];
                    continue;
                }
                // A path counts only when its first part is in the repo: `origin/dev` and a URL path are not paths here.
                $token = (string) preg_replace('/:\d+(?:[-,]\d+)*$/', '', $token);
                $first = explode('/', $token)[0];
                if (!$skip($token) && str_contains($token, '/') && file_exists("$dir/$first") && !file_exists("$dir/$token") && !$elsewhere($token)) {
                    $warnings[] = "card {$repo['name']}: it names `$token`, which is not in the repo any more. Update project/cards/{$repo['name']}.md.";
                }
            }
            foreach (verify_gates($ws, ['repos' => [$repo], 'checks' => [$repo['name'] => $gates]]) as $problem) {
                $warnings[] = "card {$repo['name']}: " . preg_replace('/^.*?gate card runs /', 'it names ', $problem);
            }
        }
        $ignore = is_file("$dir/.distignore") ? array_map(fn ($l) => trim(trim($l), '/'), file("$dir/.distignore")) : null;
        foreach ((array) ($config['internal'][$repo['name']] ?? []) as $path) {
            $path = trim((string) $path, '/');
            if ($ignore === null) {
                $warnings[] = "{$repo['name']}: internal path $path is listed, and the repo has no .distignore to keep it out of what ships";
            } elseif (!array_filter($ignore, fn ($l) => $l !== '' && ($l === $path || str_starts_with("$path/", "$l/")))) {
                $warnings[] = "{$repo['name']}: internal path $path is not covered by .distignore, so it would ship";
            }
        }
    }
    foreach (glob("$ws/project/routers/*.md") ?: [] as $router) {
        $name = basename($router);
        $text = (string) file_get_contents($router);
        $lines = count(explode("\n", rtrim($text)));
        if ($lines > ROUTER_MAX_LINES) {
            $warnings[] = "router $name: $lines lines. A router is a map of about 15 to " . ROUTER_MAX_LINES . ' lines: move the detail into the file it points to.';
        }
        preg_match_all('/\]\(([^)#\s]+)(?:#[^)]*)?\)/', $text, $links);
        foreach (array_unique($links[1]) as $link) {
            if (!preg_match('/^(https?:|mailto:)/', $link) && !file_exists(dirname($router) . "/$link") && !file_exists("$ws/$link")) {
                $warnings[] = "router $name: the link $link does not resolve";
            }
        }
        preg_match_all('/`((?:project|repos|runs)\/[^`\s]+)`/', $text, $paths);
        foreach (array_unique($paths[1]) as $path) {
            if (!file_exists("$ws/$path")) {
                $warnings[] = "router $name: `$path` does not exist";
            }
        }
    }
    return $warnings;
}

// ---------------------------------------------------------------- connected repos

const CONSUMER_VERDICTS = ['not-affected', 'affected', 'unknown'];

/**
 * Whether a task's change was looked for in the project's other repos. A fix in one repo can break a
 * feature in another that uses the same endpoint, field, hook or setting, and the task rarely names that
 * repo. Returns [ok, line for the gate], or null when the question does not apply.
 */
function connected_state(array $config, array $run): ?array
{
    $all = array_column($config['repos'] ?? [], 'name');
    if (count($all) < 2 || (($run['size'] ?? 'standard') === 'trivial' && empty($run['risky']))) {
        return null;
    }
    $slug = $run['slug'] ?? '?';
    $record = $run['consumers'] ?? [];
    if (!empty($record['none'])) {
        return [true, 'ok: nothing leaves the repo (' . $record['none'] . ')'];
    }
    if (empty($record['searches'])) {
        return [false, "nobody looked for what this change alters in the project's other repos. For each endpoint, field, hook or setting it changes: muster consumers $slug search \"<its name>\". When it alters nothing another repo can use: muster consumers $slug none --reason \"<why>\""];
    }
    $verdicts = [];
    foreach ($record['verdicts'] ?? [] as $v) {
        $verdicts[$v['repo'] . "\n" . $v['term']] = $v['verdict'];
    }
    $open = [];
    foreach ($record['searches'] as $term => $found) {
        foreach ($all as $repo) {
            $count = $found[$repo] ?? null;
            if (in_array($repo, (array) ($run['repos'] ?? []), true) || $count === 0) {
                continue;
            }
            $verdict = $verdicts["$repo\n$term"] ?? null;
            if ($verdict === 'not-affected') {
                continue;
            }
            $open[] = match ($verdict) {
                'affected' => "$repo uses \"$term\" and is affected, so it is part of this task: muster run $slug --repo $repo (with the task's other repos)",
                'unknown' => "$repo uses \"$term\" and nobody could tell whether it breaks: the developer's call",
                default => $count === null
                    ? "$repo was not searched for \"$term\" (not cloned): rule on it with muster consumers $slug verdict $repo \"$term\" <" . implode('|', CONSUMER_VERDICTS) . '> --evidence "<proof>"'
                    : "$repo uses \"$term\" in $count line(s) and is not in this task: muster consumers $slug verdict $repo \"$term\" <" . implode('|', CONSUMER_VERDICTS) . '> --evidence "<file and line, and why>"',
            };
        }
    }
    return $open ? [false, implode('; ', $open)] : [true, 'ok: ' . count($record['searches']) . ' name(s) searched in ' . count($all) . ' repos, every user outside the task ruled on'];
}

function cmd_consumers(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $args = $opts['_'] ?? [];
    $slug = (string) ($args[0] ?? stop('usage: muster consumers <slug> search "<name>" | verdict <repo> "<name>" <' . implode('|', CONSUMER_VERDICTS) . '> --evidence "<proof>" | none --reason "<why>"', 2));
    $dir = find_run($ws, $slug) ?? stop("no run called $slug under runs/. Create it with: muster run $slug", 2);
    $run = read_json("$dir/run.json");
    $record = ($run['consumers'] ?? []) + ['none' => null, 'searches' => [], 'verdicts' => []];
    $action = $args[1] ?? 'list';

    if ($action === 'search') {
        $term = (string) ($args[2] ?? stop('search for what? The name of the endpoint, field, hook or setting the change alters.', 2));
        if (strlen($term) < 3) {
            stop("\"$term\" is too short to search for: it would match everywhere. Give the full name.", 2);
        }
        $found = [];
        foreach ($config['repos'] ?? [] as $repo) {
            $name = $repo['name'];
            $inTask = in_array($name, (array) ($run['repos'] ?? []), true);
            $cwd = "$ws/{$repo['path']}";
            if (!is_dir($cwd)) {
                $found[$name] = null;
                out(sprintf('%-28s not cloned, so not searched%s', $name, $inTask ? '' : '  (not in this task)'));
                continue;
            }
            // Tracked files only, as plain text: no dependency folders, no build output.
            [$code, $lines] = run(['git', 'grep', '-n', '-I', '-F', '-e', $term], $cwd, 60);
            $hits = $code === 0 && $lines !== '' ? explode("\n", $lines) : [];
            $found[$name] = count($hits);
            out(sprintf('%-28s %d%s', $name, count($hits), $inTask || !$hits ? '' : '  (not in this task: rule on it)'));
            foreach (array_slice($hits, 0, 8) as $hit) {
                out('    ' . (strlen($hit) > 160 ? substr($hit, 0, 160) . '...' : $hit));
            }
            if (count($hits) > 8) {
                out('    ... and ' . (count($hits) - 8) . " more: git -C {$repo['path']} grep -n -F -e \"$term\"");
            }
        }
        $record['searches'][$term] = $found;
        $record['none'] = null;
        out('A search by name finds direct use only. Read each card\'s "Works with" for what reaches this through a helper.');
    } elseif ($action === 'propose') {
        [$lines, $names] = consumers_propose($ws, $config, $slug, $run, $opts);
        foreach ($lines as $line) {
            out($line);
        }
        $record['proposed'] = array_values(array_unique(array_merge((array) ($record['proposed'] ?? []), $names)));
        $run['consumers'] = array_filter($record, fn ($v) => $v !== null && $v !== []);
        write_json("$dir/run.json", $run);
        return 0;
    } elseif ($action === 'verdict') {
        [$repo, $term, $verdict] = [$args[2] ?? null, $args[3] ?? null, $args[4] ?? null];
        if ($repo === null || $term === null || !in_array($verdict, CONSUMER_VERDICTS, true)) {
            stop('usage: muster consumers <slug> verdict <repo> "<name>" <' . implode('|', CONSUMER_VERDICTS) . '> --evidence "<proof>"', 2);
        }
        if (repo_entry($config, (string) $repo) === null) {
            stop("$repo is not a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
        }
        if (empty($opts['evidence'])) {
            stop('a verdict needs what it rests on: --evidence "<file and line, and why it is or is not affected>"', 2);
        }
        $record['verdicts'] = array_values(array_filter($record['verdicts'], fn ($v) => !($v['repo'] === $repo && $v['term'] === $term)));
        $record['verdicts'][] = ['repo' => (string) $repo, 'term' => (string) $term, 'verdict' => $verdict, 'evidence' => (string) $opts['evidence'], 'date' => date('Y-m-d')];
        out("verdict  $repo, \"$term\": $verdict");
    } elseif ($action === 'none') {
        if (empty($opts['reason'])) {
            stop('saying that nothing leaves the repo needs its reason: --reason "<what the change alters, and why no other repo can use it>"', 2);
        }
        $record['none'] = (string) $opts['reason'];
        out('recorded nothing leaves the repo: ' . $record['none']);
    } elseif ($action !== 'list') {
        stop("unknown action: consumers $action. Use propose, search, verdict, none, or nothing to list.", 2);
    }

    if ($action !== 'list') {
        $run['consumers'] = $record;
        write_json("$dir/run.json", $run);
        $md = "# Connected repos: {$slug}\n\nWhat this task changes that another repo can use, where it was looked for, and what was ruled.\n\n";
        if ($record['none'] !== null) {
            $md .= "Nothing leaves the repo: {$record['none']}\n\n";
        }
        $md .= "| Name | Repo | Lines found | Verdict | Evidence |\n|---|---|---|---|---|\n";
        foreach ($record['searches'] as $term => $found) {
            foreach ($found as $repo => $count) {
                $v = current(array_filter($record['verdicts'], fn ($v) => $v['repo'] === $repo && $v['term'] === (string) $term)) ?: null;
                $md .= '| `' . $term . "` | $repo | " . ($count === null ? 'not searched' : $count) . ' | ' . ($v['verdict'] ?? (in_array($repo, (array) ($run['repos'] ?? []), true) ? 'in the task' : '')) . ' | ' . str_replace(['|', "\n"], ['\\|', ' '], (string) ($v['evidence'] ?? '')) . " |\n";
            }
        }
        write_file("$dir/consumers.md", $md);
        return 0;
    }

    foreach ($record['searches'] as $term => $found) {
        out("\"$term\": " . implode(', ', array_map(fn ($repo, $count) => "$repo " . ($count ?? 'not searched'), array_keys($found), $found)));
    }
    foreach ($record['verdicts'] as $v) {
        out("verdict  {$v['repo']}, \"{$v['term']}\": {$v['verdict']} ({$v['evidence']})");
    }
    $state = connected_state($config, $run);
    out($state === null ? 'Not asked for this task (one repo in the project, or a trivial task).' : 'Gate: ' . $state[1]);
    return 0;
}
