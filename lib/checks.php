<?php
/**
 * The check set: one command runs a repo's own checks ("gates"), prints one line per gate and one overall
 * line, keeps each gate's output in a log file, and records the result against the commit it ran on.
 *
 * Levels:   quick  fast gates, and any gate that has a changed-files form, on the changed files only
 *           fast   lint, types, unit tests: every commit
 *           full   everything, before a change reaches the shared branch
 *
 * Outcomes, never folded into one: pass, fail, timeout, setup (a precondition was not met), pending (a
 * gate that has never passed yet: shown, and it does not fail the run). A gate marked with a baseline
 * fails only when it finds more than the stored count. A hosted-only gate is not run and is named.
 *
 * It never runs browser tests, never changes a project's hosted checks, and never hides a gate.
 */
declare(strict_types=1);

namespace Muster;

const CHECK_LEVELS = ['quick' => 0, 'fast' => 1, 'full' => 2];
const DEFAULT_GATE_LIMIT = 1800;

/**
 * The variables of the workspace's own .env file, handed to every check. What a check needs from this
 * machine (a database address, a local key) lives there: the file is never committed, and Muster never
 * prints a value from it.
 */
function workspace_env(string $ws): array
{
    $env = [];
    foreach (explode("\n", (string) @file_get_contents("$ws/.env")) as $line) {
        if (preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*?)\s*$/', $line, $m)) {
            $value = $m[2];
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
                $value = substr($value, 1, -1);
            }
            $env[$m[1]] = $value;
        }
    }
    return $env;
}

function gate_level(array $gate): string
{
    $level = $gate['level'] ?? (!empty($gate['slow']) ? 'full' : 'fast');
    return isset(CHECK_LEVELS[$level]) && $level !== 'quick' ? $level : 'fast';
}

/** The files changed in a checkout: uncommitted ones, and those that differ from the base branch. */
function changed_files(string $cwd, array $config): array
{
    $files = [];
    [, $status] = run(['git', 'status', '--porcelain'], $cwd);
    foreach (array_filter(explode("\n", $status)) as $line) {
        $path = substr($line, 3);
        $files[] = str_contains($path, ' -> ') ? substr($path, strpos($path, ' -> ') + 4) : $path;
    }
    [$code, $diff] = run(['git', 'diff', '--name-only', (string) ($config['base_branch'] ?? 'origin/dev') . '...HEAD'], $cwd);
    if ($code === 0) {
        $files = array_merge($files, array_filter(explode("\n", $diff)));
    }
    return array_values(array_unique(array_filter(array_map(fn ($f) => trim($f, '" '), $files), fn ($f) => is_file("$cwd/$f"))));
}

function head_state(string $cwd): array
{
    [$code, $sha] = run(['git', 'rev-parse', 'HEAD'], $cwd);
    [, $branch] = run(['git', 'rev-parse', '--abbrev-ref', 'HEAD'], $cwd);
    [, $status] = run(['git', 'status', '--porcelain'], $cwd);
    return ['commit' => $code === 0 ? $sha : null, 'short' => $code === 0 ? substr($sha, 0, 7) : 'no commit', 'branch' => $branch, 'dirty' => $status !== ''];
}

/** A mark of a repo's gate list. A pass recorded under another list says nothing about today's gates. */
function gates_mark(array $config, string $repo): string
{
    // Only what decides the result counts: a new time limit or precondition does not make an old pass wrong.
    $what = array_map(fn ($g) => array_diff_key((array) $g, ['timeout' => 1, 'needs' => 1, 'fix' => 1, 'heavy' => 1, 'shards' => 1]), $config['checks'][$repo] ?? []);
    return substr(md5((string) json_encode($what)), 0, 12);
}

function check_records(string $ws, string $repo): array
{
    return read_jsonl("$ws/runs/checks/$repo/records.jsonl");
}

/**
 * The best level that passed at the checkout's HEAD commit on a clean tree, or null. $why says, in words,
 * what is missing.
 */
function pass_at_head(string $ws, array $config, string $repo, string $cwd, ?string &$why = null): ?string
{
    $mark = gates_mark($config, $repo);
    $otherGates = false;
    $head = head_state($cwd);
    if ($head['commit'] === null) {
        $why = 'the repo has no commit';
        return null;
    }
    $best = null;
    $onDirty = false;
    foreach (check_records($ws, $repo) as $record) {
        if (($record['commit'] ?? null) !== $head['commit'] || ($record['result'] ?? null) !== 'pass' || !empty($record['php'])) {
            continue;
        }
        if (!empty($record['dirty'])) {
            $onDirty = true;
            continue;
        }
        if (($record['gates_mark'] ?? null) !== $mark) {
            $otherGates = true;
            continue;
        }
        if ($best === null || CHECK_LEVELS[$record['level']] > CHECK_LEVELS[$best]) {
            $best = $record['level'];
        }
    }
    if ($head['dirty']) {
        $why = "the checkout has uncommitted changes, so no pass counts for {$head['short']} until they are committed and the checks run again";
        return null;
    }
    $why = $best === null
        ? ($otherGates ? "the pass at {$head['short']} ran before the repo's gates changed in project/muster.json, so it does not count"
            : ($onDirty ? "the only pass at {$head['short']} ran with uncommitted changes in the tree, so it does not count" : "no pass is recorded at {$head['short']}"))
        : "best pass at {$head['short']} is $best";
    return $best;
}

/**
 * Take a named lock, waiting when another run holds it. The holder writes what it is into the lock file,
 * so the one that waits can say whom it waits for. Returns the handle to release, or null.
 */
function take_lock(string $ws, string $lock, string $what, string $pad = '')
{
    @mkdir("$ws/runs/checks", 0777, true);
    $held = fopen("$ws/runs/checks/.lock-$lock", 'c+');
    if ($held === false) {
        return null;
    }
    if (!flock($held, LOCK_EX | LOCK_NB)) {
        $holder = trim((string) stream_get_contents($held));
        out("{$pad}waiting: the lock \"$lock\" is in use" . ($holder !== '' ? " by $holder" : ' by another check'));
        flock($held, LOCK_EX);
    }
    ftruncate($held, 0);
    rewind($held);
    fwrite($held, $what . ', since ' . date('H:i:s'));
    fflush($held);
    return $held;
}

function release_lock($held): void
{
    if (is_resource($held)) {
        ftruncate($held, 0);
        flock($held, LOCK_UN);
        fclose($held);
    }
}

/** What gate_exec returns when a gate's "before" line failed: the gate did not run. */
const GATE_NOT_SET_UP = -2;

/**
 * A database name and a port that belong to one run of one gate, so two runs never meet: the names for
 * {run_db} and {run_port}. The port is free now and held by a lock until the gate ends ($locks).
 */
function scratch(string $ws, array $config, string $repo, array &$locks): array
{
    $db = 'muster_' . trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($repo)), '_') . '_' . bin2hex(random_bytes(4));
    [$lo, $hi] = preg_match('/^(\d+)-(\d+)$/', (string) ($config['check_ports'] ?? '18400-18499'), $m) ? [(int) $m[1], (int) $m[2]] : [18400, 18499];
    $port = 0;
    @mkdir("$ws/runs/checks", 0777, true);
    for ($p = $lo; $p <= $hi && $port === 0; $p++) {
        $handle = @fopen("$ws/runs/checks/.port-$p", 'c');
        if ($handle === false) {
            continue;
        }
        if (flock($handle, LOCK_EX | LOCK_NB) && port_is_free($p)) {
            $locks[] = $handle;
            $port = $p;
        } else {
            fclose($handle);
        }
    }
    return ['{run_db}' => $db, '{run_port}' => (string) $port];
}

/** Run shell commands side by side, each with its own log (appended to) and environment. Returns their exit codes; 124 for all when the time ran out. */
function run_parallel(array $jobs, string $cwd, int $timeout): array
{
    $procs = [];
    foreach ($jobs as $key => [$command, $log, $env]) {
        $procs[$key] = proc_open(['sh', '-c', $command], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['redirect', 1]], $pipes, $cwd, $env);
    }
    $codes = [];
    $start = microtime(true);
    while (count($codes) < count($jobs)) {
        foreach ($procs as $key => $p) {
            if (isset($codes[$key])) {
                continue;
            }
            if (!is_resource($p)) {
                $codes[$key] = 127;
                continue;
            }
            $status = proc_get_status($p);
            if (!$status['running']) {
                $codes[$key] = (int) $status['exitcode'];
                proc_close($p);
            } elseif ($timeout > 0 && microtime(true) - $start > $timeout) {
                run(['pkill', '-TERM', '-P', (string) $status['pid']]);
                proc_terminate($p, 9);
                proc_close($p);
                file_put_contents($jobs[$key][1], "timed out after {$timeout}s and was stopped\n", FILE_APPEND);
                $codes[$key] = 124;
            }
        }
        usleep(50000);
    }
    return $codes;
}

/**
 * Run one gate on this machine: as one command, or in "shards" side by side, each with a database name
 * and a port of its own where the gate asks for them ({run_db}, {run_port}), its "before" line first and
 * its "after" line last. Returns [exit code, a note for the gate's line, the number of shards].
 */
function gate_exec(string $ws, array $config, string $repo, array $gate, string $command, string $cwd, string $log, int $timeout, array $env): array
{
    $shards = max(1, (int) ($gate['shards'] ?? 1));
    $before = (string) ($gate['before'] ?? '');
    $after = (string) ($gate['after'] ?? '');
    $all = "$command $before $after";
    $scratch = str_contains($all, '{run_db}') || str_contains($all, '{run_port}');
    if ($shards === 1 && !$scratch && $before === '' && $after === '' && !str_contains($all, '{shard')) {
        return [run_logged($command, $cwd, $log, $timeout, false, $env), '', 1];
    }
    $locks = [];
    $parts = [];
    for ($i = 1; $i <= $shards; $i++) {
        $fill = ($scratch ? scratch($ws, $config, $repo, $locks) : []) + ['{shard}' => (string) $i, '{shards}' => (string) $shards];
        $parts[$i] = ['fill' => $fill, 'log' => $shards === 1 ? $log : "$log.shard$i",
            'env' => $env + ['MUSTER_RUN_DB' => $fill['{run_db}'] ?? '', 'MUSTER_RUN_PORT' => $fill['{run_port}'] ?? '', 'MUSTER_SHARD' => (string) $i, 'MUSTER_SHARDS' => (string) $shards]];
        file_put_contents($parts[$i]['log'], '');
    }
    $code = 0;
    $note = '';
    foreach ($before !== '' ? $parts : [] as $i => $part) {
        if (run_logged(strtr($before, $part['fill']), $cwd, $part['log'], 300, true, $part['env']) !== 0) {
            $code = GATE_NOT_SET_UP;
            $note = 'its "before" line failed' . ($shards > 1 ? " for shard $i" : '');
            break;
        }
    }
    if ($code === 0) {
        $codes = run_parallel(array_map(fn ($part) => [strtr($command, $part['fill']), $part['log'], $part['env']], $parts), $cwd, $timeout);
        $failed = array_keys(array_filter($codes, fn ($c) => $c !== 0));
        $code = in_array(124, $codes, true) ? 124 : ($failed ? $codes[$failed[0]] : 0);
        $note = $shards > 1 ? "  ($shards shards" . ($failed ? ', failed: shard ' . implode(', shard ', $failed) : '') . ')' : '';
    }
    foreach ($after !== '' ? $parts : [] as $part) {
        // Always: what "before" made is taken away again, whatever the gate did.
        run_logged(strtr($after, $part['fill']), $cwd, $part['log'], 300, true, $part['env']);
    }
    if ($shards > 1) {
        $whole = '';
        foreach ($parts as $i => $part) {
            $whole .= "== shard $i of $shards ==\n" . (string) file_get_contents($part['log']) . "\n";
            @unlink($part['log']);
        }
        file_put_contents($log, $whole);
    }
    foreach ($locks as $handle) {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
    return [$code, $note, $shards];
}

/** One of the places for a check on this machine ("check_limit" in project/muster.json), waited for when all are taken. */
function take_slot(string $ws, int $limit)
{
    if ($limit < 1) {
        return null;
    }
    @mkdir("$ws/runs/checks", 0777, true);
    $said = false;
    while (true) {
        for ($i = 1; $i <= $limit; $i++) {
            $handle = @fopen("$ws/runs/checks/.slot-$i", 'c');
            if ($handle !== false && flock($handle, LOCK_EX | LOCK_NB)) {
                return $handle;
            }
            if ($handle !== false) {
                fclose($handle);
            }
        }
        if (!$said) {
            out("      waiting: $limit check" . ($limit === 1 ? ' is' : 's are') . " running on this machine, the limit of $limit (\"check_limit\" in project/muster.json)");
            $said = true;
        }
        usleep(200000);
    }
}

/** Run one repo's gates at a level. Prints the lines and returns the record. */
function run_gates(string $ws, array $config, string $repo, string $level, array $opts, ?string $runDir, bool $labelWithRepo): array
{
    $cwd = $opts['dir-repo'] ?? ("$ws/" . repo_entry($config, $repo)['path']);
    $php = $opts['__php'] ?? null;
    $dry = !empty($opts['dry-run']);
    $started = date('c');
    $counts = ['pass' => 0, 'fail' => 0, 'timeout' => 0, 'setup' => 0, 'pending' => 0, 'skipped' => 0, 'hosted' => 0];
    $gates = [];
    $hostedOnly = [];
    $files = null;
    // The developer's remote test server, when this run may use one: ['remote' => settings, 'all' => every gate goes].
    $target = $opts['__remote'] ?? null;
    $away = 0;
    $line = fn (string $tag, string $label, ?float $seconds, string $rest): string => $seconds === null
        ? sprintf('%-5s %-22s %s', $tag, $label, $rest)
        : sprintf('%-5s %-22s %6.1fs  %s', $tag, $label, $seconds, $rest);

    foreach ($config['checks'][$repo] ?? [] as $gate) {
        $name = (string) ($gate['name'] ?? '');
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $name) || empty($gate['run'])) {
            stop("a check for $repo needs a \"name\" (letters, digits, dot, dash, underscore) and a \"run\" command", 2);
        }
        $label = ($labelWithRepo ? "$repo/$name" : $name) . ($php !== null && !empty($opts['__many_php']) ? "@$php" : '');
        $command = (string) $gate['run'];
        $outcome = null;

        if (($gate['where'] ?? 'local') === 'hosted') {
            out($line('HOST', $label, null, '(runs only in the hosted checks, not here)'));
            $hostedOnly[] = $name;
            $counts['hosted']++;
            $gates[] = ['name' => $name, 'outcome' => 'hosted'];
            continue;
        }
        if ($php !== null && empty($gate['php'])) {
            out($line('SKIP', $label, null, '(not marked "php": true, so it does not run inside a PHP image)'));
            $counts['skipped']++;
            $gates[] = ['name' => $name, 'outcome' => 'skipped'];
            continue;
        }
        $gateLevel = gate_level($gate);
        if ($level === 'quick') {
            if (!empty($gate['quick'])) {
                $command = (string) $gate['quick'];
                if (str_contains($command, '{files}')) {
                    $files ??= is_dir($cwd) ? changed_files($cwd, $config) : [];
                    if (!$files) {
                        out($line('SKIP', $label, null, '(no changed files)'));
                        $counts['skipped']++;
                        $gates[] = ['name' => $name, 'outcome' => 'skipped'];
                        continue;
                    }
                    $command = str_replace('{files}', implode(' ', array_map('escapeshellarg', $files)), $command);
                }
            } elseif ($gateLevel === 'full') {
                out($line('SKIP', $label, null, '(full level, and it has no quick form)'));
                $counts['skipped']++;
                $gates[] = ['name' => $name, 'outcome' => 'skipped'];
                continue;
            }
        } elseif (CHECK_LEVELS[$gateLevel] > CHECK_LEVELS[$level]) {
            out($line('SKIP', $label, null, "($gateLevel level)"));
            $counts['skipped']++;
            $gates[] = ['name' => $name, 'outcome' => 'skipped'];
            continue;
        }

        $suffix = $php !== null ? "-php$php" : '';
        $log = $runDir !== null ? "$runDir/logs/$repo-$name$suffix.log" : "$ws/runs/checks/$repo/$name$suffix.log";
        if (!is_dir(dirname($log))) {
            mkdir(dirname($log), 0777, true);
        }
        $relLog = substr($log, strlen($ws) + 1);
        $shown = str_replace("\n", ' ', $command);
        if ($php !== null) {
            // The repo is mounted into the official PHP image for that version; nothing else is in it.
            $command = 'docker run --rm -v ' . escapeshellarg((string) realpath($cwd) . ':/app') . ' -w /app ' . escapeshellarg("php:$php-cli") . ' sh -c ' . escapeshellarg($command);
            $shown = $command;
        }
        // A heavy gate goes to the developer's test server when there is one: "heavy": true on the gate, or
        // the gate listed in the developer's own file. A gate inside a PHP image stays here.
        $goes = $target !== null && $php === null && ($target['all'] || !empty($gate['heavy']) || in_array("$repo/$name", $target['remote']['gates'], true));
        if ($dry) {
            out($line('PLAN', $label, null, $shown . ($goes ? "  (on {$target['remote']['name']} when it answers, on this machine when not)" : '')));
            continue;
        }
        if (!is_dir($cwd)) {
            file_put_contents($log, "folder not found: $cwd\n");
            out($line('SETUP', $label, null, "folder not found: $cwd. Clone the repo, or name the folder with --dir-repo."));
            $counts['setup']++;
            $gates[] = ['name' => $name, 'outcome' => 'setup'];
            continue;
        }
        $code = null;
        $ranOn = 'local';
        if ($goes) {
            $remote = $target['remote'];
            $why = remote_obstacle($remote, $repo, $cwd, head_state($cwd));
            if ($why === null) {
                $start = microtime(true);
                // On the server the run's slot keeps it apart; the names a gate asks for are still filled in.
                $code = remote_gate($remote, $ws, $repo, (string) head_state($cwd)['commit'], array_map('strval', (array) ($config['setup'][$repo] ?? [])), strtr($command, ['{run_db}' => 'muster_' . bin2hex(random_bytes(4)), '{run_port}' => '0', '{shard}' => '1', '{shards}' => '1']), $log, (int) ($gate['timeout'] ?? DEFAULT_GATE_LIMIT));
                $seconds = microtime(true) - $start;
                $ranOn = $remote['name'];
                $why = [REMOTE_BUSY => trim((string) preg_replace('/^muster: /m', '', (string) file_get_contents($log))) ?: "{$remote['name']} is at its limit",
                    REMOTE_NO_ANSWER => "the connection to {$remote['name']} failed", REMOTE_ROOT => "{$remote['name']}: the user there is root, and runs are made as a plain user",
                    REMOTE_CHECKOUT => "{$remote['name']}: the commit could not be checked out there", REMOTE_SETUP => "{$remote['name']}: a setup line of $repo failed there"][$code] ?? null;
            }
            if ($why !== null && ($target['all'] || in_array($code, [REMOTE_ROOT, REMOTE_CHECKOUT, REMOTE_SETUP], true))) {
                // Asked for the server by name, or the server itself is not usable as it is: no quiet local run.
                if ($code === null) {
                    file_put_contents($log, "$why\n");
                }
                out($line('SETUP', $label, null, "not run: $why"));
                if ($code !== null) {
                    out('      ' . implode("\n      ", array_slice(explode("\n", rtrim((string) file_get_contents($log))), -10)));
                    out("      log: $relLog");
                }
                $counts['setup']++;
                $gates[] = ['name' => $name, 'outcome' => 'setup', 'on' => $remote['name']];
                continue;
            }
            if ($why !== null) {
                out("      $why, so $label runs here");
                $code = null;
                $ranOn = 'local';
            }
        }
        if ($code === null && !empty($gate['needs']) && run(['sh', '-c', (string) $gate['needs']], $cwd, 120)[0] !== 0) {
            file_put_contents($log, "precondition not met: {$gate['needs']}\n");
            out($line('SETUP', $label, null, "precondition not met: {$gate['needs']}"));
            out('      Fix it with: ' . ($gate['fix'] ?? "muster prepare $repo"));
            $counts['setup']++;
            $gates[] = ['name' => $name, 'outcome' => 'setup'];
            continue;
        }

        // Gates that share something (one test database, one port) name the same lock and never overlap,
        // across repos, tasks and sessions: the second waits for the first.
        if ($code === null) {
            $held = null;
            if (!empty($gate['lock']) && preg_match('/^[A-Za-z0-9._-]+$/', (string) $gate['lock'])) {
                @mkdir("$ws/runs/checks", 0777, true);
                $held = take_lock($ws, (string) $gate['lock'], "$repo/$name", '      ');
            }
            $slot = take_slot($ws, (int) ($config['check_limit'] ?? 0));
            $start = microtime(true);
            [$code, $shardNote, $shardCount] = gate_exec($ws, $config, $repo, $gate, $command, $cwd, $log, (int) ($gate['timeout'] ?? DEFAULT_GATE_LIMIT), array_merge(getenv(), workspace_env($ws), $opts['__env'] ?? []));
            $seconds = microtime(true) - $start;
            release_lock($held);
            release_lock($slot);
            if ($code === GATE_NOT_SET_UP) {
                out($line('SETUP', $label, null, "not run: $shardNote"));
                out('      ' . implode("\n      ", array_slice(explode("\n", rtrim((string) file_get_contents($log))), -10)));
                out("      log: $relLog");
                $counts['setup']++;
                $gates[] = ['name' => $name, 'outcome' => 'setup'];
                continue;
            }
        } else {
            $away++;
            $shown .= "  (on $ranOn)";
            [$shardNote, $shardCount] = ['', 1];
        }
        $note = '';
        if ($code === 124) {
            $outcome = 'timeout';
        } elseif (isset($gate['baseline']['match'])) {
            // A gate that is already red on the base branch: it fails only when it finds more than before.
            $found = preg_match_all('~' . str_replace('~', '\~', (string) $gate['baseline']['match']) . '~m', (string) file_get_contents($log));
            $allowed = (int) ($gate['baseline']['count'] ?? 0);
            if ($found === 0 && $code !== 0) {
                // The command broke before it counted anything (no environment, a missing tool): a baseline
                // excuses the counted failures of a run that completed, never a run that did not happen.
                $outcome = 'fail';
                $note = "  (exit $code and no finding matched, baseline $allowed: the command did not get far enough to count, so the baseline excuses nothing)";
            } else {
                $outcome = $found <= $allowed ? 'pass' : 'fail';
                $note = "  ($found finding" . ($found === 1 ? '' : 's') . ", baseline $allowed)";
            }
        } else {
            $outcome = $code === 0 ? 'pass' : 'fail';
        }
        if (!empty($gate['pending'])) {
            out($line('PEND', $label, $seconds, $shown . ($outcome === 'pass' ? '  (it passed: it can stop being pending)' : '  (has never passed on the base branch; it does not fail the run)')));
            $counts['pending']++;
            $gates[] = ['name' => $name, 'outcome' => 'pending', 'ran' => $outcome, 'seconds' => round($seconds, 1), 'on' => $ranOn];
            continue;
        }
        $counts[$outcome]++;
        $gates[] = ['name' => $name, 'outcome' => $outcome, 'seconds' => round($seconds, 1), 'on' => $ranOn] + ($shardCount > 1 ? ['shards' => $shardCount] : []);
        out($line(['pass' => 'PASS', 'fail' => 'FAIL', 'timeout' => 'TIME'][$outcome], $label, $seconds, $shown . $note . $shardNote));
        if ($outcome !== 'pass') {
            out('      ' . implode("\n      ", array_slice(explode("\n", rtrim((string) file_get_contents($log))), -15)));
            out("      log: $relLog");
        }
    }

    $head = is_dir($cwd) ? head_state($cwd) : ['commit' => null, 'short' => 'no checkout', 'branch' => '', 'dirty' => false];
    $result = $counts['fail'] + $counts['timeout'] + $counts['setup'] === 0 ? 'pass' : 'fail';
    $record = ['repo' => $repo, 'branch' => $head['branch'], 'commit' => $head['commit'], 'dirty' => $head['dirty'], 'level' => $level, 'php' => $php,
        'result' => $result, 'gates_mark' => gates_mark($config, $repo), 'gates' => $gates, 'hosted_only' => $hostedOnly, 'started' => $started, 'ended' => date('c')];
    if ($dry) {
        return $record;
    }
    $parts = [];
    foreach (['pass' => 'passed', 'fail' => 'failed', 'timeout' => 'timed out', 'setup' => 'setup', 'pending' => 'pending', 'skipped' => 'skipped', 'hosted' => 'hosted only'] as $key => $word) {
        if ($counts[$key] > 0) {
            $parts[] = "{$counts[$key]} $word";
        }
    }
    $word = $result === 'pass' && $hostedOnly ? 'local pass' : $result;
    // A check that ran somewhere other than the repo's main checkout names the folder: the commit alone is easy to miss.
    $main = (string) realpath("$ws/" . (repo_entry($config, $repo)['path'] ?? ''));
    $real = (string) realpath($cwd);
    $where = $real === '' || $real === $main ? '' : ' in ' . (str_starts_with($real, (string) realpath($ws) . '/') ? substr($real, strlen((string) realpath($ws)) + 1) : $real);
    out(sprintf('RESULT %s %s: %s  (%s)  at %s%s%s', $repo, $level . ($php !== null ? " on PHP $php" : ''), $word, implode(', ', $parts) ?: 'no gates ran', $head['short'], $where . ($away > 0 ? ", $away gate" . ($away === 1 ? '' : 's') . " on {$target['remote']['name']}" : ''), $head['dirty'] ? ', with uncommitted changes' : ''));
    if ($hostedOnly) {
        out('       Not covered locally, they run only in the hosted checks: ' . implode(', ', $hostedOnly) . '. This is not a complete pass until they pass there.');
    }
    append_jsonl("$ws/runs/checks/$repo/records.jsonl", $record);
    return $record;
}

/** Gates whose command names a script the repo no longer has. */
function verify_gates(string $ws, array $config, ?string $only = null): array
{
    $problems = [];
    foreach ($config['checks'] ?? [] as $repo => $gates) {
        $dir = "$ws/" . (repo_entry($config, (string) $repo)['path'] ?? "repos/$repo");
        if (($only !== null && $only !== $repo) || !is_dir($dir)) {
            continue;
        }
        $package = array_keys(read_json("$dir/package.json")['scripts'] ?? []);
        $composer = array_keys(read_json("$dir/composer.json")['scripts'] ?? []);
        $make = is_file("$dir/Makefile") ? (string) file_get_contents("$dir/Makefile") : '';
        $composerOwn = ['install', 'update', 'audit', 'validate', 'dump-autoload', 'dumpautoload', 'require', 'remove', 'exec', 'run-script', 'outdated', 'show', 'check-platform-reqs', 'diagnose'];
        $packageOwn = ['install', 'ci', 'audit', 'exec', 'dlx', 'add', 'remove', 'update', 'test', 'run', 'start', 'publish', 'pack', 'version', 'outdated', 'why', 'store', 'i'];
        foreach ($gates as $gate) {
            foreach ([(string) ($gate['run'] ?? ''), is_string($gate['quick'] ?? null) ? $gate['quick'] : ''] as $command) {
                if (preg_match('/\b(?:npm|pnpm|yarn|bun)\s+(?:--prefix|--dir|--cwd|-C)[ =](\S+)\s+(?:run\s+)?([\w:.-]+)/', $command, $m)) {
                    // A gate that runs a script of a sub-package: look in that package.
                    if (!in_array($m[2], $packageOwn, true) && !in_array($m[2], array_keys(read_json("$dir/{$m[1]}/package.json")['scripts'] ?? []), true)) {
                        $problems[] = "$repo: gate {$gate['name']} runs the package script \"{$m[2]}\", which is missing from {$m[1]}/package.json";
                    }
                } elseif (preg_match('/\b(?:npm|pnpm|yarn)\s+run\s+([\w:.-]+)/', $command, $m) || (preg_match('/\b(?:pnpm|yarn)\s+([\w:.-]+)/', $command, $m) && !in_array($m[1], $packageOwn, true))) {
                    if (!in_array($m[1], $package, true)) {
                        $problems[] = "$repo: gate {$gate['name']} runs the package script \"{$m[1]}\", which is missing from package.json";
                    }
                } elseif (preg_match('/\bcomposer\s+(?:run(?:-script)?\s+)?([\w:.-]+)/', $command, $m) && !in_array($m[1], $composerOwn, true)) {
                    if (!in_array($m[1], $composer, true)) {
                        $problems[] = "$repo: gate {$gate['name']} runs the Composer script \"{$m[1]}\", which is missing from composer.json";
                    }
                } elseif (preg_match('/\bmake\s+([\w.-]+)/', $command, $m) && !preg_match('/^' . preg_quote($m[1], '/') . '\s*:/m', $make)) {
                    $problems[] = "$repo: gate {$gate['name']} runs `make {$m[1]}`, and the Makefile has no such target";
                }
            }
        }
    }
    return $problems;
}

/** The level a task must have passed at before its merge gate. */
function needed_level(array $run, array $config = [], ?string &$why = null): string
{
    $why = null;
    if (!in_array($run['size'] ?? 'standard', ['trivial', 'small'], true) || !empty($run['risky'])) {
        return 'full';
    }
    // What a small task needs is the project's practice; where the task's repos differ, the stricter one.
    foreach ((array) ($run['repos'] ?? [null]) as $repo) {
        $p = practice_for($config, $repo === null ? null : (string) $repo)['check_gate_small'];
        if ($p['value'] === 'full') {
            $why = 'the project\'s practice asks for the full set at any size: ' . $p['source'];
            return 'full';
        }
    }
    return 'fast';
}

function cmd_check(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $checks = $config['checks'] ?? [];
    $args = $opts['_'] ?? [];
    $known = fn (?string $repo): string => $repo !== null && repo_entry($config, $repo) !== null ? $repo
        : stop(($repo ?? 'that') . ' is not a repo of this project. Repos: ' . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);

    if (($args[0] ?? null) === 'verify') {
        $problems = verify_gates($ws, $config, isset($args[1]) ? $known($args[1]) : null);
        foreach ($problems as $problem) {
            out($problem);
        }
        out($problems ? count($problems) . ' gate(s) name a script that is gone. Fix the gate in project/muster.json, or restore the script.' : 'Every configured gate names a script the repo still has.');
        return $problems ? 1 : 0;
    }

    if (($args[0] ?? null) === 'flaky') {
        // A test that fails at random is fixed when many runs pass, side by side so the machine is under load.
        $repo = $known($args[1] ?? null);
        $gateName = $args[2] ?? stop('which gate? muster check flaky <repo> <gate> [--runs 100] [--parallel 4]', 2);
        $gate = current(array_filter($config['checks'][$repo] ?? [], fn ($g) => ($g['name'] ?? null) === $gateName)) ?: stop("$repo has no gate called $gateName", 2);
        $runs = max(1, (int) ($opts['runs'] ?? 100));
        $parallel = max(1, (int) ($opts['parallel'] ?? 4));
        $cwd = $opts['dir-repo'] ?? ("$ws/" . repo_entry($config, $repo)['path']);
        $dir = "$ws/runs/checks/$repo/flaky";
        @mkdir($dir, 0777, true);
        array_map('unlink', glob("$dir/$gateName-*.log") ?: []);
        $env = array_merge(getenv(), workspace_env($ws));
        $failed = [];
        $start = microtime(true);
        for ($from = 1; $from <= $runs; $from += $parallel) {
            $locks = [];
            $jobs = [];
            for ($i = $from; $i < $from + $parallel && $i <= $runs; $i++) {
                $fill = scratch($ws, $config, $repo, $locks) + ['{shard}' => '1', '{shards}' => '1'];
                file_put_contents("$dir/$gateName-$i.log", '');
                $jobs[$i] = [strtr((string) $gate['run'], $fill), "$dir/$gateName-$i.log", $env + ['MUSTER_RUN_DB' => $fill['{run_db}'], 'MUSTER_RUN_PORT' => $fill['{run_port}']]];
            }
            foreach (run_parallel($jobs, $cwd, (int) ($gate['timeout'] ?? DEFAULT_GATE_LIMIT)) as $i => $code) {
                $code === 0 ? @unlink("$dir/$gateName-$i.log") : $failed[] = $i;
            }
            foreach ($locks as $handle) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
        out(sprintf('%s/%s: %d of %d runs passed, %d at a time, in %.0fs  at %s', $repo, $gateName, $runs - count($failed), $runs, $parallel, microtime(true) - $start, head_state($cwd)['short']));
        foreach (array_slice($failed, 0, 5) as $i) {
            out("  failed: run $i, log " . substr("$dir/$gateName-$i.log", strlen($ws) + 1));
        }
        out($failed ? 'It still fails at random: not fixed. Read every timed or ordered line in a failing log before the next change.' : 'No run failed. A gate with "before" and "after" lines is run without them here: this runs its command only.');
        return $failed ? 1 : 0;
    }

    if (($args[0] ?? null) === 'hold') {
        // A suite run by hand, outside the gates: it takes the gates' lock, so it never shares what they share.
        $usage = 'usage: muster check hold <lock> -- <command>  (the lock is the "lock" name of the gates that share the same database or port)';
        $lock = (string) ($args[1] ?? stop($usage, 2));
        $command = array_map('strval', (array) ($opts['--'] ?? []));
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $lock)) {
            stop("\"$lock\" is not a lock name (letters, digits, dot, dash, underscore). $usage", 2);
        }
        if (!$command) {
            stop($usage, 2);
        }
        $held = take_lock($ws, $lock, 'a command run by hand (' . implode(' ', $command) . ')');
        $process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, null, array_merge(getenv(), workspace_env($ws)));
        $code = is_resource($process) ? proc_close($process) : 127;
        release_lock($held);
        return $code;
    }

    if (($args[0] ?? null) === 'status') {
        $repo = $known($args[1] ?? null);
        $need = (string) ($opts['level'] ?? 'quick');
        if (!isset(CHECK_LEVELS[$need])) {
            stop('unknown level: ' . $need . '. Levels: ' . implode(', ', array_keys(CHECK_LEVELS)), 2);
        }
        $best = pass_at_head($ws, $config, $repo, "$ws/" . repo_entry($config, $repo)['path'], $why);
        $ok = $best !== null && CHECK_LEVELS[$best] >= CHECK_LEVELS[$need];
        out(($ok ? 'PASS     ' : 'NO PASS  ') . "$repo  needs $need: " . ($ok ? $why : ($best === null ? "no pass: $why" : "no $need pass: $why")));
        return $ok ? 0 : 1;
    }

    if (($args[0] ?? null) === 'time') {
        // Measure a gate and write its time limit: three times the measured run, never under a minute.
        $repo = $known($args[1] ?? null);
        $cwd = "$ws/" . repo_entry($config, $repo)['path'];
        $done = 0;
        foreach ($config['checks'][$repo] ?? [] as $i => $gate) {
            if (isset($args[2]) && ($gate['name'] ?? null) !== $args[2]) {
                continue;
            }
            $done++;
            if (!empty($gate['needs']) && run(['sh', '-c', (string) $gate['needs']], $cwd, 120)[0] !== 0) {
                out(sprintf('  %-24s not timed: its precondition is not met (%s)', $gate['name'], $gate['needs']));
                continue;
            }
            $log = "$ws/runs/checks/$repo/{$gate['name']}.log";
            if (!is_dir(dirname($log))) {
                mkdir(dirname($log), 0777, true);
            }
            $start = microtime(true);
            $code = run_logged((string) $gate['run'], $cwd, $log, DEFAULT_GATE_LIMIT, false, array_merge(getenv(), workspace_env($ws), $opts['__env'] ?? []));
            $seconds = microtime(true) - $start;
            if ($code === 124) {
                out(sprintf('  %-24s not timed: it did not finish in %d seconds', $gate['name'], DEFAULT_GATE_LIMIT));
                continue;
            }
            $timeout = max(60, (int) ceil($seconds * 3));
            $config['checks'][$repo][$i]['timeout'] = $timeout;
            out(sprintf('  %-24s ran %.1fs (exit %d): timeout %d seconds', $gate['name'], $seconds, $code, $timeout));
        }
        if ($done === 0) {
            stop(isset($args[2]) ? "$repo has no gate called {$args[2]}" : "$repo has no checks saved", 2);
        }
        save_config($ws, $config);
        out('Written to project/muster.json. Time a gate alone: one measured while another suite runs is too long.');
        return 0;
    }

    if (($args[0] ?? null) === 'baseline') {
        $repo = $known($args[1] ?? null);
        $gateName = $args[2] ?? stop('which gate? muster check baseline <repo> <gate> [--match "<pattern that counts one finding per line>"]', 2);
        foreach ($config['checks'][$repo] ?? [] as $i => $gate) {
            if (($gate['name'] ?? null) !== $gateName) {
                continue;
            }
            $match = (string) ($opts['match'] ?? $gate['baseline']['match'] ?? stop('say how a finding is counted: --match "<pattern>", one match per finding in the gate\'s output', 2));
            $cwd = "$ws/" . repo_entry($config, $repo)['path'];
            $log = "$ws/runs/checks/$repo/$gateName.log";
            if (!is_dir(dirname($log))) {
                mkdir(dirname($log), 0777, true);
            }
            if (!empty($opts['from-log'])) {
                // Count from the run that is already there: a long suite is not run a second time for a number.
                if (!is_file($log)) {
                    stop("there is no log of $repo/$gateName yet ($log). Run it first: muster check $repo");
                }
                $code = null;
            } else {
                // Run it exactly as `muster check` does: the same precondition, the same environment.
                if (!empty($gate['needs']) && run(['sh', '-c', (string) $gate['needs']], $cwd, 120)[0] !== 0) {
                    stop("baseline $repo/$gateName: its precondition is not met ({$gate['needs']}), so nothing was run or recorded. Fix it with: " . ($gate['fix'] ?? "muster prepare $repo"));
                }
                $code = run_logged((string) $gate['run'], $cwd, $log, (int) ($gate['timeout'] ?? DEFAULT_GATE_LIMIT), false, array_merge(getenv(), workspace_env($ws), $opts['__env'] ?? []));
            }
            $count = (int) preg_match_all('~' . str_replace('~', '\~', $match) . '~m', (string) file_get_contents($log));
            if ($count === 0 && $code !== null && $code !== 0) {
                // A gate that broke before it tested anything has no findings to count: 0 would hide every real one.
                stop("baseline $repo/$gateName: the gate failed (exit $code) with no finding that matches, so it did not get far enough to count. Nothing was recorded. Read the log: " . substr($log, strlen($ws) + 1));
            }
            $config['checks'][$repo][$i]['baseline'] = ['count' => $count, 'match' => $match, 'date' => date('Y-m-d'), 'commit' => head_state($cwd)['short']];
            save_config($ws, $config);
            out("baseline $repo/$gateName: $count finding" . ($count === 1 ? '' : 's') . ' recorded in project/muster.json. The gate now fails only when it finds more. Lowering the number is an ordinary change to that file.');
            return 0;
        }
        stop("$repo has no gate called $gateName", 2);
    }

    $level = !empty($opts['quick']) ? 'quick' : (string) ($opts['level'] ?? 'full');
    if (!isset(CHECK_LEVELS[$level])) {
        stop('unknown level: ' . $level . '. Levels: ' . implode(', ', array_keys(CHECK_LEVELS)), 2);
    }
    // Where the heavy gates run: on the developer's own test server when one is configured and answers
    // (auto, the default), only there (remote), or only here (local).
    $on = (string) ($opts['on'] ?? 'auto');
    if (!in_array($on, ['auto', 'remote', 'local'], true)) {
        stop("--on takes auto, remote or local; got $on", 2);
    }
    $remote = $on === 'local' ? null : remote_config($ws);
    if ($on === 'remote' && $remote === null) {
        stop('--on remote needs a test server of your own: ' . REMOTE_FILE . ' with "enabled": true (muster remote init writes the example)', 2);
    }
    if ($remote !== null) {
        $opts['__remote'] = ['remote' => $remote, 'all' => $on === 'remote'];
    }
    $runDir = null;
    $task = null;
    if (isset($opts['task'])) {
        $runDir = find_run($ws, (string) $opts['task']) ?? stop("no run called {$opts['task']}. Create it with: muster run {$opts['task']} --repo <repo>", 2);
        $task = read_json("$runDir/run.json");
        if (empty($task['repos'])) {
            stop("the run does not say which repos the task touches. Record them with: muster run {$opts['task']} --repo <repo> [--repo <repo>]", 2);
        }
        if (!isset($opts['level']) && empty($opts['quick'])) {
            $level = needed_level($task, $config);
        }
    } elseif (isset($opts['run'])) {
        $runDir = find_run($ws, (string) $opts['run']) ?? stop("no run called {$opts['run']}. Create it with: muster run {$opts['run']}", 2);
        $ofRun = read_json("$runDir/run.json");
    }

    $only = $task === null ? ($args[0] ?? null) : null;
    if ($only !== null) {
        $known($only);
    }
    $repos = $task !== null ? array_map($known, $task['repos']) : ($only !== null ? [$only] : array_keys($checks));
    // A repo whose full set also runs when another repo changes ("depends_on") joins the task's checks.
    $also = $task !== null ? dependents($config, $repos) : [];
    foreach ($also as $dependent => $upstream) {
        $repos[] = $dependent;
        out("also   $dependent is checked at the full level: it depends on $upstream, which this task changes" . (empty($checks[$dependent]) ? ' (it has no checks configured, so nothing can show that it still works)' : ''));
    }
    $repos = array_values(array_filter($repos, fn ($r) => !empty($checks[$r])));
    if (!$repos) {
        out('no checks configured' . ($only !== null ? " for $only" : '') . ' in project/muster.json ("checks"). The setup-project skill proposes them from the repo cards.');
        return 0;
    }
    if (isset($opts['dir-repo']) && count($repos) !== 1) {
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

    $failed = false;
    $perRepo = [];
    foreach ($repos as $repo) {
        foreach ($phpVersions as $php) {
            // A task works in its own checkout when it has one, and its checks get its site's scratch database.
            $forTask = $task !== null ? ['dir-repo' => task_checkout($ws, $config, $repo, $task), '__env' => task_site_env($ws, $config, $task)] : [];
            // --run names where the logs go. When that run has its own checkout of the repo, the checkout is
            // what is checked: a pass at the main checkout's commit says nothing about the run's change.
            if ($task === null && isset($ofRun) && !isset($opts['dir-repo']) && isset($ofRun['worktrees'][$repo]) && is_dir("$ws/{$ofRun['worktrees'][$repo]}")) {
                $forTask = ['dir-repo' => "$ws/{$ofRun['worktrees'][$repo]}"];
                out("checkout $repo: {$ofRun['worktrees'][$repo]}, this run's own checkout (the main one: --dir-repo " . repo_entry($config, $repo)['path'] . ')');
            }
            $repoLevel = isset($also[$repo]) && empty($opts['quick']) && !isset($opts['level']) ? 'full' : $level;
            $record = run_gates($ws, $config, $repo, $repoLevel, $forTask + $opts + ['__php' => $php, '__many_php' => count($phpVersions) > 1], $runDir, count($repos) > 1);
            $failed = $failed || $record['result'] !== 'pass';
            $perRepo[$repo] = ($perRepo[$repo] ?? true) && $record['result'] === 'pass';
        }
    }
    if (!empty($opts['dry-run'])) {
        out('This was a dry run: nothing was run.');
        return 0;
    }
    if ($task !== null) {
        out('');
        foreach ($perRepo as $repo => $ok) {
            out(sprintf('       %-24s %-6s %s', $repo, $level, $ok ? 'pass' : 'fail'));
        }
        out('TASK   ' . (string) $opts['task'] . ": $level " . ($failed ? 'fail' : 'pass') . ' in ' . count($perRepo) . ' repo' . (count($perRepo) === 1 ? '' : 's'));
    }
    return $failed ? 1 : 0;
}
