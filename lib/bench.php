<?php
/**
 * The standing bench: one test site of the workspace's own, not tied to a task. Whoever needs a running
 * product now (a builder before the hand-over, a reviewer, a tester) uses it instead of building a site
 * from nothing. It is started from a snapshot where there is one, and `bench reset` brings it back to
 * that state in seconds. It lives in runs/bench, which is not a task and is never listed as one.
 */
declare(strict_types=1);

namespace Muster;

function cmd_bench(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $action = $opts['_'][0] ?? 'status';
    if (!in_array($action, ['up', 'reset', 'status', 'down'], true)) {
        stop('usage: muster bench up [--php <version>] [--from <snapshot>] | bench reset | bench status | bench down', 2);
    }
    $dir = "$ws/runs/bench";
    $file = "$dir/run.json";
    if (!is_file($file)) {
        if ($action !== 'up') {
            out('The bench was never started. Start it: muster bench up' . (snapshot_names($ws) ? ' --from <snapshot> (' . implode(', ', snapshot_names($ws)) . ')' : ''));
            foreach ((array) ($config['env']['bench']['cannot'] ?? []) as $line) {
                out("  cannot: $line");
            }
            return $action === 'status' ? 0 : 1;
        }
        @mkdir($dir, 0777, true);
        write_json($file, ['slug' => 'bench', 'standing' => true, 'created' => date('Y-m-d'), 'decision' => null]);
    }
    $pass = array_diff_key($opts, ['_' => 1]);
    $run = read_json($file);

    if ($action === 'up') {
        if (isset($opts['from'])) {
            $run['bench_from'] = (string) $opts['from'];
            write_json($file, $run);
        }
        $code = cmd_env(['_' => ['up', 'bench']] + $pass);
        if ($code === 0 && empty($opts['dry-run'])) {
            out('The bench is the workspace\'s standing site. Back to its starting state: muster bench reset. Every other `muster env` command takes the slug bench (env wp bench, env login bench, env logs bench).');
        }
        return $code;
    }
    if ($action === 'down') {
        return cmd_env(['_' => ['down', 'bench']] + $pass);
    }
    if ($action === 'reset') {
        return isset($run['bench_from']) ? cmd_env(['_' => ['restore', 'bench', $run['bench_from']]] + $pass) : cmd_env(['_' => ['reset', 'bench']] + $pass);
    }
    $sites = (array) ($run['env']['sites'] ?? []);
    out($sites ? 'The bench:' : 'The bench is not running. Start it: muster bench up' . (isset($run['bench_from']) ? " (it was last started from the snapshot {$run['bench_from']})" : ''));
    foreach ($sites as $php => $site) {
        out("  {$site['address']}  PHP $php, up since " . date('Y-m-d H:i', (int) strtotime((string) ($site['started'] ?? 'now'))) . (isset($run['bench_from']) ? ", from the snapshot {$run['bench_from']}" : ', installed fresh'));
    }
    foreach ((array) ($config['env']['bench']['cannot'] ?? []) as $line) {
        // What a test on the bench does not prove, written once so nobody reports it as tested.
        out("  cannot: $line");
    }
    return 0;
}
