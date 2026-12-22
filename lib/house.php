<?php
/**
 * Housekeeping, so a workspace does not fill with what finished tasks left behind and with findings that
 * were known all along:
 *   started   what a run started on this machine (a process, a container, a database), beside what Muster
 *             started for it itself (a checkout, a site), so a session can end with nothing left running
 *   cleanup   old run folders removed; work that is on no remote is kept and named; nothing without a yes
 *   backlog   what a task saw and did not do, committed with the workspace
 *   known     what is already decided, settled in an issue or not a bug, read before a finding is filed
 */
declare(strict_types=1);

namespace Muster;

const STARTED_KINDS = ['process', 'container', 'image', 'database', 'site', 'checkout', 'other'];
const BACKLOG_KINDS = ['bug', 'idea', 'lead', 'note', 'security'];
const KNOWN_KINDS = ['decided', 'settled', 'not-a-bug', 'not-filed'];
const RETENTION_DAYS = 7;

/** Everything a run still has on this machine: what was recorded with `started add`, its checkouts and its sites. */
function started_of(string $ws, array $run): array
{
    $things = array_values((array) ($run['started_things'] ?? []));
    foreach ((array) ($run['worktrees'] ?? []) as $repo => $rel) {
        if (is_dir("$ws/$rel")) {
            $things[] = ['kind' => 'checkout', 'id' => (string) $rel, 'note' => "of $repo (muster work)"];
        }
    }
    foreach ((array) ($run['env']['sites'] ?? []) as $php => $site) {
        $things[] = ['kind' => 'site', 'id' => (string) ($site['address'] ?? '?'), 'note' => "PHP $php (muster env)"];
    }
    if (isset($run['env']['address'])) {
        $things[] = ['kind' => 'site', 'id' => (string) $run['env']['address'], 'note' => 'muster env'];
    }
    return $things;
}

function cmd_started(array $opts): int
{
    $ws = workspace_dir($opts);
    [$action, $slug, $kind, $id] = ($opts['_'] ?? []) + ['list', null, null, null];
    $usage = 'usage: muster started add <slug> <' . implode('|', STARTED_KINDS) . '> "<its name or id>" [--note "<what it is for>"] | started list [<slug>] | started remove <slug> <kind> <id>';
    if (!in_array($action, ['add', 'list', 'remove'], true)) {
        stop($usage, 2);
    }
    if ($action === 'list') {
        $dirs = $slug !== null ? [find_run($ws, (string) $slug) ?? stop("no run called $slug under runs/", 2)] : array_map('dirname', glob("$ws/runs/*/run.json") ?: []);
        $any = false;
        foreach ($dirs as $dir) {
            $run = read_json("$dir/run.json");
            $things = started_of($ws, $run);
            if (!$things && $slug === null) {
                continue;
            }
            $any = true;
            out(basename($dir) . (!empty($run['closed']) ? '  (closed)' : '') . ($things ? ':' : ': nothing is left of it on this machine'));
            foreach ($things as $thing) {
                out(sprintf('  %-10s %s%s', $thing['kind'], $thing['id'], !empty($thing['note']) ? "  ({$thing['note']})" : ''));
            }
        }
        out($any ? 'Stop or remove each, then: muster started remove <slug> <kind> <id>. A checkout and a site go with: muster task close <slug>' : 'No run has anything left on this machine.');
        return 0;
    }
    if ($slug === null || $kind === null || $id === null) {
        stop($usage, 2);
    }
    if (!in_array($kind, STARTED_KINDS, true)) {
        stop("a thing a run started is one of: " . implode(', ', STARTED_KINDS) . ". \"$kind\" is none of them.", 2);
    }
    $dir = find_run($ws, (string) $slug) ?? stop("no run called $slug under runs/. Create it with: muster run $slug", 2);
    $run = read_json("$dir/run.json");
    $things = array_values((array) ($run['started_things'] ?? []));
    if ($action === 'add') {
        $things[] = ['kind' => $kind, 'id' => (string) $id, 'at' => date('c')] + (!empty($opts['note']) ? ['note' => (string) $opts['note']] : []);
        out("started  " . basename($dir) . ": $kind $id");
    } else {
        $left = array_values(array_filter($things, fn ($thing) => !($thing['kind'] === $kind && $thing['id'] === (string) $id)));
        out(count($left) < count($things) ? "removed  $kind $id from the list of " . basename($dir) : "nothing  " . basename($dir) . " has no $kind called $id on its list");
        $things = $left;
    }
    $run['started_things'] = $things;
    if (!$things) {
        unset($run['started_things']);
    }
    write_json("$dir/run.json", $run);
    return 0;
}

function remove_tree(string $dir): void
{
    if (is_link($dir) || !is_dir($dir)) {
        @unlink($dir);
        return;
    }
    foreach (scandir($dir) ?: [] as $name) {
        if ($name !== '.' && $name !== '..') {
            remove_tree("$dir/$name");
        }
    }
    @rmdir($dir);
}

/** Why a run folder must not be removed: work in a checkout that is on no remote, or not committed. Empty when it may go. */
function run_keeps(string $ws, array $run): array
{
    $why = [];
    foreach ((array) ($run['worktrees'] ?? []) as $repo => $rel) {
        $path = "$ws/$rel";
        if (!is_dir($path)) {
            continue;
        }
        if (run(['git', 'status', '--porcelain'], $path)[1] !== '') {
            $why[] = "$rel has uncommitted changes";
        } elseif (trim(run(['git', 'branch', '-r', '--contains', 'HEAD'], $path)[1]) === '' && run(['git', 'rev-parse', 'HEAD'], $path)[1] !== ($run['worktree_from'][$repo] ?? null)) {
            $why[] = "$rel has commits that are on no remote (unpushed work)";
        }
    }
    foreach (array_filter(started_of($ws, $run), fn ($thing) => $thing['kind'] !== 'checkout') as $thing) {
        $why[] = "{$thing['kind']} {$thing['id']} is still on its list";
    }
    return $why;
}

function cmd_cleanup(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $days = max(0, (int) ($opts['days'] ?? $config['retention_days'] ?? RETENTION_DAYS));
    $yes = !empty($opts['yes']);
    $limit = time() - $days * 86400;
    $removed = [];
    $planned = 0;
    foreach (glob("$ws/runs/*", GLOB_ONLYDIR) ?: [] as $dir) {
        $rel = substr($dir, strlen($ws) + 1);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}-/', basename($dir))) {
            continue;
        }
        if (!is_file("$dir/run.json")) {
            out("stray    $rel  (no run.json: not a run. Look at it, then remove it yourself)");
            continue;
        }
        $run = read_json("$dir/run.json");
        $last = max((int) filemtime("$dir/run.json"), strtotime((string) ($run['step']['at'] ?? '')) ?: 0);
        if (!empty($run['standing']) || $last > $limit) {
            continue;
        }
        $keeps = run_keeps($ws, $run);
        if ($keeps) {
            out("keep     $rel  (" . implode('; ', $keeps) . ')');
            continue;
        }
        if (empty($run['closed']) && empty($opts['stale'])) {
            out("stale    $rel  (no step for " . (int) floor((time() - $last) / 86400) . ' days and never closed: muster task close ' . ($run['slug'] ?? basename($dir)) . ', or remove such runs too with --stale)');
            continue;
        }
        $left = count(outside_lines($dir));
        out(($yes ? 'removed  ' : 'remove   ') . $rel . (empty($run['closed']) ? '  (never closed)' : '') . ($left ? "  ($left line(s) in its outside.md: take them first with muster backlog import " . ($run['slug'] ?? basename($dir)) . ')' : ''));
        $planned++;
        if ($yes) {
            remove_checkouts($ws, $config, $dir, true);
            remove_tree($dir);
            $removed[] = $rel;
        }
    }
    if ($removed) {
        file_put_contents("$ws/runs/cleanup-log.md", '- ' . date('Y-m-d H:i') . ': removed ' . implode(', ', $removed) . "\n", FILE_APPEND);
        write_runs_index($ws);
    }
    out($yes ? count($removed) . ' run folder(s) removed' . ($removed ? ', listed in runs/cleanup-log.md.' : '.')
        : ($planned ? "Nothing was removed. $planned run folder(s) older than $days days would go. On the developer's yes: muster cleanup --yes" : "Nothing to remove: no closed run folder is older than $days days."));
    out('What runs still have on this machine: muster started list');
    return 0;
}

/** A list kept in a JSON file of the project folder: ['key' => [entries]]. */
function house_list(string $ws, string $file, string $key): array
{
    return array_values((array) (read_json("$ws/project/$file")[$key] ?? []));
}

function next_id(array $entries, string $letter): string
{
    $numbers = array_map(fn ($entry) => (int) substr((string) ($entry['id'] ?? ''), 1), $entries);
    return $letter . (($numbers ? max($numbers) : 0) + 1);
}

function cmd_backlog(array $opts): int
{
    $ws = workspace_dir($opts);
    $args = $opts['_'] ?? [];
    $action = $args[0] ?? 'list';
    $items = house_list($ws, 'backlog.json', 'items');
    $save = fn (array $items) => write_json("$ws/project/backlog.json", ['items' => array_values($items)]);

    if ($action === 'add') {
        $text = trim((string) ($args[1] ?? stop('usage: muster backlog add "<what>" [--kind ' . implode('|', BACKLOG_KINDS) . '] [--where <file>:<line>] [--from <slug>]', 2)));
        $kind = (string) ($opts['kind'] ?? 'note');
        if (!in_array($kind, BACKLOG_KINDS, true)) {
            stop('a backlog item is a: ' . implode(', ', BACKLOG_KINDS), 2);
        }
        $item = ['id' => next_id($items, 'B'), 'kind' => $kind, 'text' => $text, 'date' => date('Y-m-d')] + array_filter(['where' => $opts['where'] ?? null, 'from' => $opts['from'] ?? null]);
        $items[] = $item;
        $save($items);
        out("backlog  {$item['id']} ($kind): $text");
        return 0;
    }
    if ($action === 'import') {
        $slug = (string) ($args[1] ?? stop('which run? muster backlog import <slug>', 2));
        $dir = find_run($ws, $slug) ?? stop("no run called $slug under runs/", 2);
        $have = array_column($items, 'text');
        $added = 0;
        foreach (outside_lines($dir) as $line) {
            if (!in_array($line, $have, true)) {
                $items[] = ['id' => next_id($items, 'B'), 'kind' => 'note', 'text' => $line, 'date' => date('Y-m-d'), 'from' => basename($dir)];
                $added++;
            }
        }
        if ($added) {
            $save($items);
        }
        out($added ? "$added item(s) taken from what " . basename($dir) . ' saw outside its edge. Give each its kind in project/backlog.json, or close it: muster backlog done <id>' : 'Nothing new in ' . basename($dir) . ': 0 items taken.');
        return 0;
    }
    if ($action === 'done') {
        $id = (string) ($args[1] ?? stop('which item? muster backlog done <id> --reason "<fixed in ... | filed as ... | dropped, why>"', 2));
        $at = array_search($id, array_column($items, 'id'), true);
        if ($at === false) {
            stop("no backlog item called $id. See: muster backlog list", 2);
        }
        $items[$at]['done'] = ['date' => date('Y-m-d'), 'reason' => (string) ($opts['reason'] ?? '')];
        $save($items);
        out("done     $id: {$items[$at]['text']}");
        return 0;
    }
    if ($action !== 'list') {
        stop('usage: muster backlog add|list|done|import', 2);
    }
    $shown = array_filter($items, fn ($item) => !empty($opts['all']) || empty($item['done']));
    foreach ($shown as $item) {
        out(sprintf('%-4s %-9s %s%s%s', $item['id'], $item['kind'], $item['text'], isset($item['where']) ? "  ({$item['where']})" : '', !empty($item['done']) ? "  done {$item['done']['date']}: {$item['done']['reason']}" : ''));
    }
    out($shown ? count($shown) . ' item(s). They are in project/backlog.json, committed with the workspace.' : 'The backlog is empty. What a task sees and does not do goes here: muster backlog add "<what>" --kind bug|idea|lead|note');
    return 0;
}

/** Entries, and decisions of the ledger, that a candidate finding looks like: [[label, text, source]]. */
function known_matches(string $ws, string $candidate): array
{
    $words = rule_words($candidate);
    $pool = [];
    foreach (house_list($ws, 'known.json', 'entries') as $entry) {
        $pool[] = ["{$entry['id']} ({$entry['kind']})", (string) $entry['text'], (string) $entry['source']];
    }
    foreach (decisions($ws) as $row) {
        $pool[] = ["{$row['id']} (decision, {$row['status']})", (string) $row['text'], 'project/decisions.md'];
    }
    $matches = [];
    // Word stems, so "export" meets "exports" and "cannot" does not hide "may not".
    $stem = fn (array $list): array => array_values(array_unique(array_map(fn ($word) => substr($word, 0, 6), $list)));
    foreach ($pool as $one) {
        $theirs = $stem(rule_words($one[1]));
        $shared = count(array_intersect($stem($words), $theirs));
        if ($shared >= 2 && $shared / max(1, min(count($stem($words)), count($theirs))) >= 0.6) {
            $matches[] = $one;
        }
    }
    return $matches;
}

function cmd_known(array $opts): int
{
    $ws = workspace_dir($opts);
    $args = $opts['_'] ?? [];
    $action = $args[0] ?? 'list';
    $entries = house_list($ws, 'known.json', 'entries');

    if ($action === 'add') {
        $text = trim((string) ($args[1] ?? stop('usage: muster known add "<what is known>" --kind ' . implode('|', KNOWN_KINDS) . ' --source "<an issue, a decision, the developer and the date>"', 2)));
        $kind = (string) ($opts['kind'] ?? 'decided');
        if (!in_array($kind, KNOWN_KINDS, true)) {
            stop('a known entry is: ' . implode(', ', KNOWN_KINDS), 2);
        }
        if (empty($opts['source'])) {
            stop('a known entry says where it is settled, so the next reader can check it: --source "<an issue, a decision, the developer and the date>"', 2);
        }
        $entry = ['id' => next_id($entries, 'K'), 'kind' => $kind, 'text' => $text, 'source' => (string) $opts['source'], 'date' => date('Y-m-d')];
        $entries[] = $entry;
        write_json("$ws/project/known.json", ['entries' => $entries]);
        out("known    {$entry['id']} ($kind): $text");
        return 0;
    }
    if ($action === 'check') {
        $candidate = trim((string) ($args[1] ?? stop('usage: muster known check "<the candidate finding, in one line>"', 2)));
        $matches = known_matches($ws, $candidate);
        foreach ($matches as [$label, $text, $source]) {
            out("KNOWN  $label: $text  ($source)");
        }
        out($matches ? 'Read each before this is called a bug: when one covers it, report it as known, with the entry, not as a finding.'
            : 'Nothing known covers it, in project/known.json or the decision ledger. Search the tracker too before it is filed; the words here are matched, not the meaning.');
        return $matches ? 1 : 0;
    }
    if ($action !== 'list') {
        stop('usage: muster known add|list|check', 2);
    }
    foreach ($entries as $entry) {
        out(sprintf('%-4s %-10s %s  (%s)', $entry['id'], $entry['kind'], $entry['text'], $entry['source']));
    }
    out($entries ? count($entries) . ' entries, in project/known.json.' : 'Nothing is recorded as known yet: muster known add "<what>" --kind decided|settled|not-a-bug|not-filed --source "<where>"');
    return 0;
}
