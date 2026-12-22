<?php
/**
 * What keeps a task from turning into a night of review rounds: a budget from its size, an edge that says
 * what is inside it, a count of its review rounds and fix passes with a limit on the passes, and a place
 * for what somebody saw outside the edge, which is recorded and does not reopen the task.
 */
declare(strict_types=1);

namespace Muster;

/** Minutes a task of each size should take, from its start to its report. A project sets its own under "budgets". */
const TASK_BUDGETS = ['trivial' => 20, 'small' => 45, 'standard' => 150, 'large' => 240];
/** Fix passes a task may take before the developer is asked. A project sets its own under "fix_passes". */
const FIX_PASSES = 2;

function task_budget(array $config, ?string $size): int
{
    $size = $size ?? 'standard';
    return max(1, (int) ($config['budgets'][$size] ?? TASK_BUDGETS[$size] ?? TASK_BUDGETS['standard']));
}

/** Minutes from a run's start to its end (closed, or marked done), or to now. Null for a run that has no start recorded. */
function run_minutes(array $run): ?int
{
    $start = strtotime((string) ($run['started'] ?? '')) ?: null;
    if ($start === null) {
        return null;
    }
    $end = strtotime((string) ($run['finished'] ?? '')) ?: (is_string($run['closed'] ?? null) ? (strtotime($run['closed']) ?: time()) : time());
    return max(0, (int) floor(($end - $start) / 60));
}

/** ['review' => n, 'fix' => n] */
function run_rounds(array $run): array
{
    $kinds = array_column((array) ($run['rounds'] ?? []), 'kind');
    return ['review' => count(array_keys($kinds, 'review', true)), 'fix' => count(array_keys($kinds, 'fix', true))];
}

function rounds_words(array $rounds): string
{
    return "{$rounds['review']} review" . ($rounds['review'] === 1 ? '' : 's') . ", {$rounds['fix']} fix pass" . ($rounds['fix'] === 1 ? '' : 'es');
}

/** "52 min of a 30 min budget, past it by 22 min", or null when the run has no start. */
function budget_words(array $run): ?string
{
    $minutes = run_minutes($run);
    if ($minutes === null) {
        return null;
    }
    if (!isset($run['budget'])) {
        return "$minutes min";
    }
    $budget = (int) $run['budget'];
    return "$minutes min of a $budget min budget" . ($minutes > $budget ? ', past it by ' . ($minutes - $budget) . ' min' : '');
}

/** The sightings recorded outside a task's edge: the lines of runs/<run>/outside.md. */
function outside_lines(string $dir): array
{
    preg_match_all('/^- (.+)$/m', (string) @file_get_contents("$dir/outside.md"), $m);
    return $m[1];
}

function cmd_round(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    [$slug, $kind] = ($opts['_'] ?? []) + [null, null];
    $usage = 'usage: muster round <slug> review|fix [--allowed "<the developer\'s word for a fix pass past the limit>"]';
    if ($slug === null || !in_array($kind, ['review', 'fix'], true)) {
        stop($usage, 2);
    }
    $dir = find_run($ws, (string) $slug) ?? stop("no run called $slug under runs/. Create it with: muster run $slug", 2);
    $run = read_json("$dir/run.json");
    $limit = max(1, (int) ($config['fix_passes'] ?? FIX_PASSES));
    $before = run_rounds($run);
    if ($kind === 'fix' && $before['fix'] >= $limit && empty($opts['allowed'])) {
        out("This task is at its limit of $limit fix passes (" . rounds_words($before) . '). Another pass is the developer\'s call: say what is still open, what it would cost, and ask.');
        out("On their yes: muster round $slug fix --allowed \"<what they said>\". What is not a blocker or a major goes to the backlog instead: muster outside $slug \"<what>\"");
        return 1;
    }
    $run['rounds'][] = ['kind' => $kind, 'at' => date('c')] + (!empty($opts['allowed']) ? ['allowed' => (string) $opts['allowed']] : []);
    write_json("$dir/run.json", $run);
    $now = run_rounds($run);
    out('round    ' . basename($dir) . ': ' . rounds_words($now) . (($time = budget_words($run)) !== null ? "; $time" : ''));
    if ($kind === 'fix') {
        out('From here only blockers and majors go back to the builder. A minor or a low is fixed in this pass or left as it is with its reason; what is outside the task\'s edge goes to: muster outside ' . $slug . ' "<what>"');
        out('The full check runs once, at the final commit, not after each fix.');
    }
    return 0;
}

function cmd_outside(array $opts): int
{
    $ws = workspace_dir($opts);
    [$slug, $text] = ($opts['_'] ?? []) + [null, null];
    if ($slug === null) {
        stop('usage: muster outside <slug> "<what was seen that is not part of this task>" [--where <file>:<line>] [--by <role>]; with no text it lists them', 2);
    }
    $dir = find_run($ws, (string) $slug) ?? stop("no run called $slug under runs/. Create it with: muster run $slug", 2);
    if ($text === null) {
        $lines = outside_lines($dir);
        out($lines ? 'Seen outside the edge of ' . basename($dir) . ' (they do not change its decision):' : 'Nothing was recorded outside the edge of ' . basename($dir) . '.');
        foreach ($lines as $line) {
            out("  $line");
        }
        return 0;
    }
    $text = trim(str_replace("\n", ' ', (string) $text));
    if ($text === '') {
        stop('what was seen? muster outside <slug> "<one line>"', 2);
    }
    $line = $text . (!empty($opts['where']) ? " (`{$opts['where']}`)" : '') . (!empty($opts['by']) ? ", seen by {$opts['by']}" : '') . ', ' . date('Y-m-d');
    $file = "$dir/outside.md";
    $head = is_file($file) ? '' : "# Outside this task\n\nSeen while working on it, and not part of it. Nothing here reopens the task or changes its decision.\n\n";
    file_put_contents($file, $head . "- $line\n", FILE_APPEND);
    out('outside  ' . basename($dir) . ": $text");
    out('It stays out of the findings and out of the decision. It is on the report page, for the developer to file or drop.');
    return 0;
}
