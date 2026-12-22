<?php
/**
 * Judging someone else's pull request, as a run of its own. It has no brief: nothing is built. It has a
 * test plan, decided before anything is run: what this change needs tested, each line a must, a should
 * or not needed. A verdict is refused while a must has no result with evidence, and while a reader the
 * project always sends has filed nothing. Several pull requests judged in one sitting share a group run
 * with one overview page.
 */
declare(strict_types=1);

namespace Muster;

const JUDGE_VERDICTS = ['merge-as-is', 'merge-after-fixes', 'not-yet', 'not-for-us'];
const JUDGE_NEEDS = ['must', 'should', 'not needed'];

/** The test plan a judge run starts with: the checks the project always asks for, and room for this change's own. */
function judge_plan(array $config, string $repo, int $number): string
{
    $rows = '';
    foreach ((array) ($config['judge']['checks'] ?? []) as $check) {
        $need = in_array($check['need'] ?? 'must', ['must', 'should'], true) ? $check['need'] ?? 'must' : 'judge';
        $rows .= '| ' . str_replace('|', '/', (string) ($check['check'] ?? '')) . " | $need |  |  |\n";
    }
    return "# Test plan: $repo #$number\n\n"
        . "Decided before anything is run. First say in one line what kind of change this is (a fix, a new\nbehaviour, a refactor, docs only) and which parts it touches: that decides the rows.\n\n"
        . "Kind of change:\n\n"
        . "- **Need** is `must`, `should` or `not needed`. A row that says `judge` is one this project always\n  asks about: decide it for this change, and give the reason under Result when it is not needed.\n"
        . "- **Result** is what the run showed, in a few words. **Evidence** is a file of this run folder (a log, a\n  screenshot, a saved answer). A must with no result, or with evidence that is not there, keeps the\n  verdict closed: `muster judge ready <slug>`.\n"
        . "- A must that could not be run is written `not run: <what stopped it>`, and stays open.\n\n"
        . "| Check | Need | Result | Evidence |\n|---|---|---|---|\n" . $rows . "|  |  |  |  |\n";
}

/** What still stands between a judge run and its verdict, as lines; an empty list means it is ready. */
function judge_open(string $ws, array $config, string $dir): array
{
    $open = [];
    $file = "$dir/test-plan.md";
    if (!is_file($file)) {
        return ['test plan    no test plan (' . substr($file, strlen($ws) + 1) . '). Write it before anything else'];
    }
    $rows = 0;
    foreach (explode("\n", (string) file_get_contents($file)) as $line) {
        if (!preg_match('/^\|(.+)\|\s*$/', $line, $m)) {
            continue;
        }
        [$check, $need, $result, $evidence] = array_map('trim', explode('|', $m[1])) + ['', '', '', ''];
        if ($check === '' || $check === 'Check' || preg_match('/^-+$/', $check)) {
            continue;
        }
        $rows++;
        $need = strtolower($need);
        if (!in_array($need, JUDGE_NEEDS, true)) {
            $open[] = "$check    not decided: say must, should or not needed for this change" . ($need === 'judge' ? '' : " (it says \"$need\")");
            continue;
        }
        if ($need === 'not needed' && $result === '') {
            $open[] = "$check    not needed, with no reason given under Result";
        }
        if ($need !== 'must') {
            continue;
        }
        if ($result === '' || preg_match('/^not run\b/i', $result)) {
            $open[] = "$check    a must with " . ($result === '' ? 'no result' : "\"$result\"");
        } elseif ($evidence === '') {
            $open[] = "$check    a must with a result and no evidence file";
        } else {
            foreach (array_filter(array_map('trim', explode(',', str_replace('`', '', $evidence)))) as $path) {
                if (str_contains($path, '..') || !file_exists("$dir/$path")) {
                    $open[] = "$check    its evidence $path is not in the run folder";
                }
            }
        }
    }
    if ($rows === 0) {
        $open[] = 'test plan    it has no row yet: decide what this change needs tested';
    }
    foreach ((array) ($config['judge']['readers'] ?? []) as $reader) {
        if (!glob("$dir/reports/$reader.{md,json}", GLOB_BRACE)) {
            $open[] = "$reader    this project always sends this reader, and it has filed nothing: " . substr($dir, strlen($ws) + 1) . "/reports/$reader.md";
        }
    }
    return $open;
}

function cmd_judge(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    [$action, $slug] = ($opts['_'] ?? []) + [null, null];
    $usage = 'usage: muster judge ready <slug> | judge verdict <slug> <' . implode('|', JUDGE_VERDICTS) . '> [--head <commit>] | judge group <group slug>';
    if (!in_array($action, ['ready', 'verdict', 'group'], true) || $slug === null) {
        stop($usage, 2);
    }
    $dir = find_run($ws, (string) $slug) ?? stop("no run called $slug under runs/. A judge run starts with: muster run $slug --type judge --pr <repo>#<number>", 2);
    $run = read_json("$dir/run.json");

    if ($action === 'group') {
        $rows = [];
        foreach (glob("$ws/runs/*/run.json") ?: [] as $file) {
            $child = read_json($file);
            if (($child['group'] ?? null) !== basename($dir) || !isset($child['pr'])) {
                continue;
            }
            $open = judge_open($ws, $config, dirname($file));
            $verdict = $child['verdict']['verdict'] ?? null;
            $rows[] = ['pr' => "{$child['pr']['repo']} #{$child['pr']['number']}", 'run' => basename(dirname($file)), 'verdict' => $verdict, 'open' => $open,
                'head' => $child['verdict']['head'] ?? null, 'page' => is_file(dirname($file) . '/report.html') ? '../' . basename(dirname($file)) . '/report.html' : null];
        }
        usort($rows, fn ($a, $b) => strnatcmp($a['pr'], $b['pr']));
        $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . e($run['slug'] ?? $slug) . '</title><style>body{font:16px/1.5 system-ui,sans-serif;max-width:90%;margin:2rem auto;color:#222}table{border-collapse:collapse;width:100%}td,th{border-bottom:1px solid #ddd;padding:.5rem;text-align:left;vertical-align:top}.dim{color:#777}.open{color:#b00020}</style></head><body>'
            . '<h1>' . e($run['slug'] ?? $slug) . '</h1><p class="dim">' . count($rows) . ' pull request' . (count($rows) === 1 ? '' : 's') . ' judged together. A verdict is given as soon as its own must-checks are in; it is not held for another pull request\'s suite.</p>'
            . '<table><tr><th>Pull request</th><th>Verdict</th><th>Still open</th></tr>';
        foreach ($rows as $row) {
            $state = $row['verdict'] !== null ? str_replace('-', ' ', $row['verdict']) . ($row['head'] ? ' <span class="dim">at ' . e($row['head']) . '</span>' : '') : '<span class="open">not ready</span>';
            $html .= '<tr><td>' . ($row['page'] ? '<a href="' . e($row['page']) . '">' . e($row['pr']) . '</a>' : e($row['pr'])) . '<br><span class="dim">' . e($row['run']) . '</span></td><td>' . $state . '</td><td>'
                . ($row['open'] ? '<ul><li>' . implode('</li><li>', array_map(fn ($line) => e((string) preg_replace('/\s{2,}/', ': ', $line)), $row['open'])) . '</li></ul>' : '<span class="dim">nothing</span>') . '</td></tr>';
            out(sprintf('%-28s %s', $row['pr'], $row['verdict'] ?? 'not ready (' . count($row['open']) . ' open)'));
        }
        if (!$rows) {
            out("No judge run names this group yet. Add one: muster run <slug> --type judge --pr <repo>#<number> --group $slug");
        }
        write_file("$dir/overview.html", $html . '</table><p class="dim">Made by muster judge group on ' . e(date('Y-m-d H:i T')) . '.</p></body></html>' . "\n");
        out(page_address($ws, substr($dir, strlen($ws) + 1) . '/overview.html'));
        return 0;
    }

    if (($run['type'] ?? null) !== 'judge') {
        stop("$slug is not a judge run. A judge run starts with: muster run <slug> --type judge --pr <repo>#<number>", 2);
    }
    $open = judge_open($ws, $config, $dir);
    if ($action === 'ready') {
        foreach ($open as $line) {
            out("OPEN  $line");
        }
        out($open ? count($open) . ' open. No verdict is given, said or posted before every must-check has its result and its evidence.' : 'Ready: every must-check has a result with evidence' . (!empty($config['judge']['readers']) ? ', and every reader has filed' : '') . '. Read the head commit again, then: muster judge verdict ' . $slug . ' <verdict> --head <commit>');
        return $open ? 1 : 0;
    }
    $verdict = (string) ($opts['_'][2] ?? '');
    if (!in_array($verdict, JUDGE_VERDICTS, true)) {
        stop('a verdict is one of: ' . implode(', ', JUDGE_VERDICTS), 2);
    }
    if ($open) {
        out("No verdict yet for $slug. Still open:");
        foreach ($open as $line) {
            out("  $line");
        }
        return 1;
    }
    $run['verdict'] = ['verdict' => $verdict, 'at' => date('c')] + (!empty($opts['head']) ? ['head' => (string) $opts['head']] : []);
    write_json("$dir/run.json", $run);
    out("verdict  {$run['pr']['repo']} #{$run['pr']['number']}: " . str_replace('-', ' ', $verdict) . (!empty($opts['head']) ? " (at {$opts['head']})" : '') . '. It goes to the developer; nothing is posted or merged.');
    return 0;
}
