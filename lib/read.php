<?php
/**
 * Reading a project in the background, and the setup wizard that ends by offering it.
 *
 * Reading the repos and writing the cards is judgement work, so a coding tool does it, not Muster. This
 * file starts that tool without a window, keeps a record of how it went, and stops a task from starting
 * on a project that was not read: a task built on empty cards is what the reading exists to prevent.
 */
declare(strict_types=1);

namespace Muster;

/** The tools Muster can run without a window. */
const READER_TOOLS = ['claude', 'codex'];

const READ_PROMPT = <<<'TXT'
Read this project with the read-project skill.

You run unattended, in the background: nobody can answer a question. Where the repos do not say
something, do not ask and do not guess. Put it in that card's "Not found" list, and add one line for it
to project/to-confirm.md (create the file; one "- " line per open point, as a question the developer can
answer).

Write only inside project/. Change no file in any repo. When you are done, run: muster workflow
TXT;

function read_dir(string $ws): string
{
    return "$ws/runs/read";
}

/** The record of the last reading, or of the first check: ['state' => never|running|done|failed|stopped, ...]. */
function job_state(string $ws, string $name = 'state'): array
{
    $file = read_dir($ws) . "/$name.json";
    $state = read_json($file) + ['state' => 'never'];
    if ($state['state'] === 'running' && !pid_alive((int) ($state['pid'] ?? 0))) {
        // The worker is gone and never wrote its end: the machine slept, or it was killed.
        $state = ['state' => 'failed', 'reason' => 'it stopped without finishing', 'ended' => date('c')] + $state;
        write_json($file, $state);
    }
    return $state;
}

/** Start `muster read <worker>` detached from this terminal. Returns its process id. */
function start_worker(string $ws, string $worker, string $log): int
{
    @mkdir(read_dir($ws), 0777, true);
    $command = 'nohup ' . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(core_dir() . '/bin/muster') . " read $worker --dir " . escapeshellarg($ws)
        . ' >> ' . escapeshellarg($log) . ' 2>&1 < /dev/null & echo $!';
    [, $pid] = run(['sh', '-c', $command], $ws);
    return (int) $pid;
}

function took(string $from, ?string $to = null): string
{
    return minutes(max(0, (strtotime($to ?? 'now') ?: time()) - (strtotime($from) ?: time())));
}

/** The open points a background reading left for the developer. */
function to_confirm(string $ws): array
{
    preg_match_all('/^\s*[-*]\s+(.+)$/m', (string) @file_get_contents("$ws/project/to-confirm.md"), $m);
    return array_map('trim', $m[1]);
}

/** Stop a task from starting while the project is being read, or before a required reading is done. */
function read_gate(string $ws, array $config): void
{
    $state = job_state($ws);
    if ($state['state'] === 'running') {
        stop('This project is still being read (started ' . date('H:i', strtotime((string) $state['started'])) . ', ' . took((string) $state['started']) . ' ago). A task starts when the reading is done. See how far it is: muster read status', 1);
    }
    if (empty($config['read']['required']) || $state['state'] === 'done') {
        return;
    }
    stop(match ($state['state']) {
        'failed' => 'The last reading of this project failed (' . ($state['reason'] ?? 'no reason recorded') . '), so no task can start. Read the log, runs/read/read.log, then start it again: muster read',
        'stopped' => 'The reading of this project was stopped before it finished, so no task can start. Start it again: muster read',
        default => 'This project has not been read yet, so no task can start: the cards and the workflow file are empty. Start the reading: muster read (it runs in the background; muster read status shows it)',
    }, 1);
}

/** The command line of the tool that reads, for the prompt. */
function reader_command(array $config, string $prompt): array
{
    $override = getenv('MUSTER_READ_COMMAND');
    if ($override !== false && $override !== '') {
        return array_merge(preg_split('/\s+/', trim($override)) ?: [], [$prompt]);
    }
    $tool = (string) ($config['read']['tool'] ?? 'claude');
    $model = $config['read']['model'] ?? null;
    if ($tool === 'codex') {
        return array_merge(['codex', 'exec', '--skip-git-repo-check', '--sandbox', 'workspace-write'], $model ? ['-m', (string) $model] : [], [$prompt]);
    }
    // Unattended, so the narrowest set that does the job: read anything, write only inside project/.
    return array_merge(['claude', '-p', $prompt, '--allowedTools', 'Read', 'Glob', 'Grep', 'Skill', 'Bash(muster:*)', 'Bash(ls:*)',
        'Bash(git log:*)', 'Bash(git status:*)', 'Bash(git branch:*)', 'Bash(git show:*)', 'Bash(git diff:*)', 'Bash(git ls-files:*)', 'Bash(git remote:*)',
        'Edit(project/**)'], $model ? ['--model', (string) $model] : []); // An Edit rule on a path covers writing new files there too.
}

/** Begin a background reading. Returns the lines to print. */
function start_reading(string $ws, array &$config): array
{
    $tools = array_values(array_intersect(READER_TOOLS, $config['tools'] ?? []));
    if (empty($config['read']['tool'])) {
        if (!$tools && getenv('MUSTER_READ_COMMAND') === false) {
            stop('Reading in the background needs Claude Code or Codex among this workspace\'s tools (muster tool add claude). With another tool, open it here and say: read this project.', 1);
        }
        $config['read']['tool'] = $tools[0] ?? 'claude';
    }
    $config['read']['required'] = true;
    save_config($ws, $config);
    $log = read_dir($ws) . '/read.log';
    @mkdir(read_dir($ws), 0777, true);
    file_put_contents($log, 'Reading started ' . date('Y-m-d H:i T') . ' by ' . $config['read']['tool'] . (isset($config['read']['model']) ? ', model ' . $config['read']['model'] : '') . ".\n\nWhat the tool was told:\n" . READ_PROMPT . "\n\n");
    $pid = start_worker($ws, 'worker', $log);
    write_json(read_dir($ws) . '/state.json', ['state' => 'running', 'pid' => $pid, 'started' => date('c'), 'tool' => $config['read']['tool'], 'model' => $config['read']['model'] ?? null]);
    return [
        'Reading the project in the background, with ' . $config['read']['tool'] . (isset($config['read']['model']) ? ' (' . $config['read']['model'] . ')' : '') . '. It spends that tool\'s tokens on your account.',
        'You have your terminal back. See how far it is: muster read status. No task can start until it is done.',
    ];
}

/** Begin the first install and full check in the background. Returns the lines to print. */
function start_first_check(string $ws, array $config): array
{
    $repos = array_values(array_filter(array_column($config['repos'] ?? [], 'name'), fn ($r) => !empty($config['checks'][$r]) || !empty($config['setup'][$r])));
    if (!$repos) {
        return ['No repo has checks yet, so there is no first check to run. Add them with: muster propose <repo>'];
    }
    if (job_state($ws, 'check')['state'] === 'running') {
        return ['The first check is already running: muster read status'];
    }
    $log = read_dir($ws) . '/first-check.log';
    @mkdir(read_dir($ws), 0777, true);
    file_put_contents($log, 'First install and full check started ' . date('Y-m-d H:i T') . ".\n\n");
    $pid = start_worker($ws, 'check-worker', $log);
    write_json(read_dir($ws) . '/check.json', ['state' => 'running', 'pid' => $pid, 'started' => date('c'), 'repos' => $repos, 'results' => new \stdClass()]);
    return ['Installing packages and running the first full check in the background, for ' . implode(', ', $repos) . '. See the result: muster read status'];
}

function cmd_read(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $action = $opts['_'][0] ?? 'start';
    $stateFile = read_dir($ws) . '/state.json';

    if ($action === 'worker') {
        // Runs detached. Everything it prints goes to the log.
        $before = tracked_changes($ws, $config);
        $command = implode(' ', array_map('escapeshellarg', reader_command($config, READ_PROMPT)));
        $code = run_logged($command, $ws, read_dir($ws) . '/read.log', (int) ($config['read']['timeout'] ?? 3600), true, array_merge(getenv(), ['MUSTER_WORKSPACE' => $ws]));
        $state = read_json($stateFile);
        if (($state['state'] ?? null) !== 'running') {
            return 0; // Stopped by the developer meanwhile: their word stands.
        }
        $changed = [];
        foreach (tracked_changes($ws, $config) as $repo => $after) {
            $files = array_keys(array_diff_assoc($after, $before[$repo] ?? []) + array_diff_assoc($before[$repo] ?? [], $after));
            if ($files) {
                $changed[] = "$repo: " . implode(', ', $files);
            }
        }
        $missing = array_values(array_filter(array_column($config['repos'] ?? [], 'name'), fn ($r) => !is_file("$ws/project/cards/$r.md")));
        $reason = match (true) {
            (bool) $changed => 'the tool changed tracked files in a repo, which a reading never does (' . implode('; ', $changed) . '). Look with git diff and undo what is not yours',
            $code === 124 => 'it ran past its time limit and was stopped',
            $code !== 0 => "the tool ended with exit code $code",
            (bool) $missing => 'no card was written for ' . implode(', ', $missing),
            default => null,
        };
        write_json($stateFile, ['state' => $reason === null ? 'done' : 'failed', 'ended' => date('c')] + ($reason === null ? [] : ['reason' => $reason]) + $state);
        return 0;
    }

    if ($action === 'check-worker') {
        $file = read_dir($ws) . '/check.json';
        $state = read_json($file);
        $results = [];
        foreach ((array) ($state['repos'] ?? []) as $repo) {
            $ok = cmd_prepare(['_' => [$repo], 'dir' => $ws]) === 0;
            $ok = $ok && (empty($config['checks'][$repo]) || cmd_check(['_' => [$repo], 'level' => 'full', 'dir' => $ws]) === 0);
            $results[$repo] = $ok ? 'pass' : 'fail';
            write_json($file, ['results' => $results] + $state);
        }
        write_json($file, ['state' => 'done', 'ended' => date('c'), 'results' => $results] + $state);
        return 0;
    }

    if ($action === 'first-check') {
        foreach (start_first_check($ws, $config) as $line) {
            out($line);
        }
        return 0;
    }

    if ($action === 'stop') {
        $state = job_state($ws);
        if ($state['state'] !== 'running') {
            out('No reading is running.');
            return 0;
        }
        run(['pkill', '-TERM', '-P', (string) $state['pid']]);
        run(['kill', '-TERM', (string) $state['pid']]);
        write_json($stateFile, ['state' => 'stopped', 'ended' => date('c')] + $state);
        out('The reading was stopped. What it wrote so far is kept in project/. Start it again with: muster read');
        return 0;
    }

    if ($action === 'status') {
        $state = job_state($ws);
        $rel = 'runs/read/read.log';
        switch ($state['state']) {
            case 'never':
                out('The project has not been read yet. Start it: muster read');
                break;
            case 'running':
                out('Reading: running since ' . date('H:i', strtotime((string) $state['started'])) . ' (' . took((string) $state['started']) . '), by ' . ($state['tool'] ?? '?') . ". Log: $rel");
                foreach (array_slice(array_filter(explode("\n", (string) @file_get_contents("$ws/$rel"))), -3) as $line) {
                    out('  ' . (strlen($line) > 160 ? substr($line, 0, 160) . '...' : $line));
                }
                break;
            case 'done':
                $cards = array_map(fn ($f) => basename($f, '.md'), glob("$ws/project/cards/*.md") ?: []);
                out('Reading: done at ' . date('H:i', strtotime((string) $state['ended'])) . ', after ' . took((string) $state['started'], (string) $state['ended']) . '. Cards: ' . implode(', ', $cards) . '.');
                $open = to_confirm($ws);
                if ($open) {
                    out('To confirm (' . count($open) . '), in project/to-confirm.md. Answer each in its card, then remove its line:');
                    foreach ($open as $line) {
                        out("  - $line");
                    }
                }
                out('Read the cards in project/cards/ and correct them: every later task rests on them.');
                break;
            default:
                out('Reading: ' . ($state['state'] === 'stopped' ? 'stopped before it finished' : 'failed: ' . ($state['reason'] ?? 'no reason recorded')) . ". Log: $rel. Start it again: muster read");
        }
        $check = job_state($ws, 'check');
        if ($check['state'] === 'running') {
            out('First check: running since ' . date('H:i', strtotime((string) $check['started'])) . ' (' . took((string) $check['started']) . '). Log: runs/read/first-check.log');
        }
        foreach ((array) ($check['results'] ?? []) as $repo => $result) {
            out("First check: $result  $repo" . ($result === 'fail' ? '  (see runs/read/first-check.log, then: muster check ' . $repo . ' --level full)' : ''));
        }
        return 0;
    }

    if ($action !== 'start') {
        stop("unknown action: read $action. Use read (start), read status, read stop or read first-check.", 2);
    }
    if (job_state($ws)['state'] === 'running') {
        stop('The project is already being read. See how far it is: muster read status. Stop it: muster read stop', 1);
    }
    foreach (['tool', 'model'] as $key) {
        $given = (array) ($opts[$key] ?? []);
        if ($given) {
            $config['read'][$key] = $key === 'tool' ? (TOOL_ALIASES[end($given)] ?? end($given)) : end($given);
        }
    }
    if (isset($config['read']['tool']) && !in_array($config['read']['tool'], READER_TOOLS, true)) {
        stop('The reading can run in the background with ' . implode(' or ', READER_TOOLS) . ', not with ' . $config['read']['tool'] . '.', 2);
    }
    foreach (start_reading($ws, $config) as $line) {
        out($line);
    }
    return 0;
}

// ---------------------------------------------------------------- the wizard

/** Ask one question. Enter takes the default. */
function ask_default(string $question, string $default = ''): string
{
    fwrite(STDOUT, $question . ($default !== '' ? " [$default]" : '') . ': ');
    $answer = fgets(STDIN);
    if ($answer === false) {
        fwrite(STDOUT, "\n");
        return $default;
    }
    return trim($answer) === '' ? $default : trim($answer);
}

function ask_yes(string $question, bool $default): bool
{
    $answer = strtolower(ask_default($question . ($default ? ' (Y/n)' : ' (y/N)')));
    return $answer === '' ? $default : $answer[0] === 'y';
}

/** The branches a clone knows from its remote, and the remote's default one. */
function remote_branches(string $dir): array
{
    [, $out] = run(['git', 'branch', '-r', '--format=%(refname:short)'], $dir);
    $branches = array_values(array_unique(array_filter(array_map(fn ($b) => str_starts_with($b, 'origin/') ? substr($b, 7) : null, explode("\n", $out)), fn ($b) => $b !== null && $b !== 'HEAD' && $b !== '')));
    sort($branches);
    [$code, $head] = run(['git', 'rev-parse', '--abbrev-ref', 'origin/HEAD'], $dir);
    return [$branches, $code === 0 && str_starts_with($head, 'origin/') ? substr($head, 7) : ($branches[0] ?? 'main')];
}

/** Put a clone on its working branch. Stops, naming the branch, when the repo does not have it. */
function use_branch(string $dir, string $repo, string $branch): void
{
    [$branches] = remote_branches($dir);
    if (!in_array($branch, $branches, true)) {
        stop("$repo has no branch called $branch. Its branches: " . implode(', ', $branches), 2);
    }
    [$code, $output] = run(['git', 'checkout', '-q', $branch], $dir);
    if ($code !== 0) {
        stop("git could not switch $repo to $branch: $output");
    }
}

/**
 * `muster init` as questions. Everything the developer would otherwise run by hand after init is asked
 * here, each with a default, and the last question offers to read the project in the background.
 */
function wizard_init(string $ws, array $opts): int
{
    out('Muster setup. Press Enter to take the answer in [brackets].');
    out('');
    $name = ask_default('Project name', basename($ws));
    $urls = (array) ($opts['repo'] ?? []);
    while (!isset($opts['repo']) && ($link = ask_default('Repo link (empty to finish)')) !== '') {
        $urls[] = $link;
    }
    if (!$urls) {
        stop('at least one repo is needed', 2);
    }
    $entries = [];
    @mkdir("$ws/repos", 0777, true);
    foreach ($urls as $url) {
        $repo = repo_name((string) $url);
        $entries[$repo] = ['name' => $repo, 'url' => $url, 'path' => "repos/$repo"];
        if (!is_dir("$ws/repos/$repo")) {
            [$code, $output] = run(['git', 'clone', '-q', (string) $url, "$ws/repos/$repo"]);
            if ($code !== 0) {
                stop("could not clone $url: $output");
            }
            out("cloned   repos/$repo");
        }
    }

    out('');
    $kinds = [];
    foreach ($entries as $repo => $entry) {
        [$branches, $default] = remote_branches("$ws/repos/$repo");
        out("Working branch for $repo. Its branches: " . implode(', ', $branches) . '.');
        $branch = ask_default('  Which one does the work happen on', $default);
        use_branch("$ws/repos/$repo", $repo, $branch);
        $entries[$repo]['base'] = $branch;
        foreach (own_tooling("$ws/repos/$repo") as $kind => $files) {
            if ($files) {
                $kinds[$kind] = true;
            }
        }
    }

    out('');
    $recommended = count($kinds) >= 3 ? 'vigilant' : 'setup';
    out('Mode. setup: Muster brings its own flow. vigilant: Muster follows the project\'s own workflow and changes nothing tracked in its repos.');
    out('  ' . count($kinds) . " of 4 kinds of own tooling were found in the repos (file names only). Recommended: $recommended.");
    $mode = check_mode(ask_default('  setup or vigilant', $recommended));
    $tools = array_values(array_unique(array_map(fn ($t) => TOOL_ALIASES[trim($t)] ?? trim($t), explode(',', ask_default('Coding tools', implode(', ', array_keys(TOOLS)))))));
    foreach ($tools as $tool) {
        if (!isset(TOOLS[$tool])) {
            stop("unknown coding tool: $tool. Allowed: " . implode(', ', array_keys(TOOLS)), 2);
        }
    }
    $links = [];
    foreach (['website', 'blog', 'docs'] as $kind) {
        $value = $opts[$kind] ?? ask_default(ucfirst($kind) . ' link (empty if none)');
        $links[$kind] = $value === '' ? null : $value;
    }

    out('');
    create_workspace($ws, $name, $entries, $links, $tools, $mode, false);
    $quiet = function (callable $run): string {
        ob_start();
        try {
            $run();
        } catch (Stop $e) {
            echo 'muster: ' . $e->getMessage() . "\n";
        }
        return (string) ob_get_clean();
    };

    foreach (array_keys($entries) as $repo) {
        out('');
        cmd_propose(['_' => [$repo], 'dir' => $ws]);
        if (ask_yes("Write these checks for $repo?", true)) {
            echo $quiet(fn () => cmd_propose(['_' => [$repo], 'write' => true, 'dir' => $ws]));
        }
    }

    out('');
    if (ask_yes('Add a build role for each repo and one review role? The session you talk to then plans, and the roles build and review.', true)) {
        $build = ask_default('  Model for the build roles (empty: the tool\'s own default)');
        $review = ask_default('  Model for the review role (empty: the tool\'s own default)');
        foreach (array_keys($entries) as $repo) {
            $quiet(fn () => cmd_role(['_' => ['add', 'build'], 'repo' => [$repo], 'dir' => $ws] + ($build !== '' ? ['model' => [$build]] : [])));
            out("role     build-$repo" . ($build !== '' ? " ($build)" : ''));
        }
        $quiet(fn () => cmd_role(['_' => ['add', 'review'], 'dir' => $ws] + ($review !== '' ? ['model' => [$review]] : [])));
        out('role     review' . ($review !== '' ? " ($review)" : ''));
    }

    out('');
    if (ask_yes('Install the commit guard that refuses a secret? It is a local git hook in each repo; nothing tracked changes.', $mode !== 'vigilant')) {
        echo $quiet(fn () => cmd_secrets(['_' => ['guard'], 'yes' => true, 'dir' => $ws]));
    }

    out('');
    $config = read_json("$ws/project/muster.json");
    $readers = array_values(array_intersect(READER_TOOLS, $tools));
    if (!$readers) {
        out('Reading the project in the background needs Claude Code or Codex. Open your coding tool here and say: read this project.');
        return 0;
    }
    out('Reading the project: a coding tool reads every repo and writes the cards' . ($mode === 'vigilant' ? ', the workflow file' : '') . ' and the feature map into project/.');
    $reader = ask_default('  Which tool reads (' . implode(' or ', $readers) . ')', $readers[0]);
    $reader = TOOL_ALIASES[$reader] ?? $reader;
    if (!in_array($reader, $readers, true)) {
        stop("the reading can run with " . implode(' or ', $readers) . ", not with $reader", 2);
    }
    $model = ask_default('  Model for the reading (empty: the tool\'s own default)');
    $config['read'] = ['tool' => $reader, 'required' => true] + ($model !== '' ? ['model' => $model] : []);
    save_config($ws, $config);

    out('');
    if (ask_yes('Read the project now, in the background? It spends tokens on your account. No is "I will do this later"', true)) {
        foreach (array_merge(start_reading($ws, $config), start_first_check($ws, read_json("$ws/project/muster.json"))) as $line) {
            out($line);
        }
    } else {
        out('Not started. When you are ready: muster read. No task can start in this project before it was read.');
    }
    out('');
    out("Workspace ready: $ws");
    return 0;
}
