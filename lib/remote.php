<?php
/**
 * A remote test server per developer: a machine of the developer's own that heavy gates are sent to when
 * it answers. When it does not, the run happens on this machine, exactly as with no server at all.
 *
 * The settings are each developer's own and are never committed: project/remote-test.local.json, ignored
 * by git, with project/remote-test.example.json beside it for the keys. The connection is one machine's
 * SSH key, so one person's server is of no use to another.
 *
 * What is sent is a commit, pushed with git, and nothing else: no .env file, no certificate, no snapshot,
 * no variable of the workspace's own .env. The server gets the code at the commit, runs the repo's setup
 * lines and the gate in a slot of its own, and the output comes back into the gate's usual log file.
 * Runs are made as a plain user, never root. Nothing is written inside a project repo on this machine.
 */
declare(strict_types=1);

namespace Muster;

const REMOTE_FILE = 'project/remote-test.local.json';
const REMOTE_EXAMPLE = 'project/remote-test.example.json';
/** Exit codes of the script that runs on the server, which are not a gate's own. */
const REMOTE_BUSY = 75;
const REMOTE_ROOT = 77;
const REMOTE_CHECKOUT = 78;
const REMOTE_SETUP = 79;
const REMOTE_NO_ANSWER = 255;

/**
 * The developer's remote test server, checked and filled in, or null when there is none (no file, or
 * "enabled": false). Stops with exit code 2 on a file that cannot be used: a wrong setting must not turn
 * into a silent local run.
 */
function remote_config(string $ws): ?array
{
    $file = "$ws/" . REMOTE_FILE;
    if (!is_file($file)) {
        return null;
    }
    $raw = json_decode((string) file_get_contents($file), true);
    if (!is_array($raw)) {
        stop(REMOTE_FILE . ' is not valid JSON. See ' . REMOTE_EXAMPLE . ' (muster remote init writes it).', 2);
    }
    if (empty($raw['enabled'])) {
        return null;
    }
    $host = (string) ($raw['host'] ?? '');
    if (!preg_match('/^(?:([A-Za-z0-9._-]+)@)?([A-Za-z0-9][A-Za-z0-9._-]*)$/', $host, $m)) {
        stop(REMOTE_FILE . ': "host" is <user>@<server> or a host name of your SSH config; got ' . json_encode($host), 2);
    }
    if ($m[1] === 'root') {
        stop(REMOTE_FILE . ': the runs on a test server are made as a plain user, never as root. Give "host" another user.', 2);
    }
    $work = (string) ($raw['work_dir'] ?? 'muster-remote');
    if (!preg_match('~^/?[A-Za-z0-9._-]+(/[A-Za-z0-9._-]+)*$~', $work) || str_contains($work, '..')) {
        stop(REMOTE_FILE . ': "work_dir" is a folder under the user\'s home, or an absolute path, of letters, digits, dot, dash and underscore; got ' . json_encode($work), 2);
    }
    $environment = [];
    foreach ((array) ($raw['environment'] ?? []) as $key => $value) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $key)) {
            stop(REMOTE_FILE . ': a name in "environment" must be a variable name; got ' . json_encode((string) $key), 2);
        }
        $environment[(string) $key] = (string) $value;
    }
    $max = $raw['max_parallel_suites'] ?? $raw['max_parallel'] ?? null;
    return [
        'host' => $host, 'name' => (string) ($raw['name'] ?? $m[2]), 'ssh' => (string) ($raw['ssh'] ?? 'ssh'),
        'options' => array_values(array_map('strval', (array) ($raw['ssh_options'] ?? []))),
        'timeout' => max(1, (int) ($raw['timeout'] ?? 5)), 'work' => $work, 'max' => $max === null ? null : max(1, (int) $max),
        'gates' => array_values(array_map('strval', (array) ($raw['gates'] ?? []))), 'environment' => $environment,
        'prepare' => !array_key_exists('prepare', $raw) || !empty($raw['prepare']),
        'packages' => array_values(array_filter(array_map('strval', (array) ($raw['packages'] ?? ['git'])), fn ($p) => (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9.+_-]*$/', $p))),
        'package_manager' => isset($raw['package_manager']) ? (string) $raw['package_manager'] : null,
    ];
}

/** The ssh command line up to and including the host, as one shell string. */
function remote_ssh(array $remote): string
{
    $parts = array_merge([$remote['ssh'], '-o', 'BatchMode=yes', '-o', "ConnectTimeout={$remote['timeout']}"], $remote['options'], [$remote['host']]);
    return implode(' ', array_map('escapeshellarg', $parts));
}

/** Run a short shell script on the server. Returns [exit code, output]. */
function remote_run(array $remote, string $script, int $timeout = 60): array
{
    return run(['sh', '-c', remote_ssh($remote) . ' ' . escapeshellarg($script)], null, $timeout);
}

/** Whether the server answers within the configured time. Asked once per command. */
function remote_answers(array $remote): bool
{
    static $known = [];
    return $known[$remote['host']] ??= remote_run($remote, 'true', $remote['timeout'] + 2)[0] === 0;
}

/** The work folder as the server's shell reads it, and as git's scp-like address reads it. */
function remote_work(array $remote): string
{
    return str_starts_with($remote['work'], '/') ? $remote['work'] : '$HOME/' . $remote['work'];
}

/**
 * Send one commit of a repo to the server: a push of that commit and what it needs, into a bare repo there.
 * Only what git tracks at that commit travels. Returns null, or why it could not be sent.
 */
function remote_send(array $remote, string $repo, string $cwd, string $commit): ?string
{
    static $sent = [];
    if (isset($sent["$repo@$commit"])) {
        return $sent["$repo@$commit"] ?: null;
    }
    $bare = remote_work($remote) . "/repos/$repo.git";
    [$code, $out] = remote_run($remote, "mkdir -p \"$bare\" && cd \"$bare\" && { [ -f HEAD ] || git init -q --bare . ; }");
    if ($code !== 0) {
        return $sent["$repo@$commit"] = 'its folder for the repo could not be made there (' . trim(substr($out, -200)) . ')';
    }
    $ssh = implode(' ', array_map('escapeshellarg', array_merge([$remote['ssh'], '-o', 'BatchMode=yes', '-o', "ConnectTimeout={$remote['timeout']}"], $remote['options'])));
    $address = $remote['host'] . ':' . $remote['work'] . "/repos/$repo.git";
    $p = proc_open(['git', 'push', '-q', '--force', $address, "$commit:refs/muster/$commit"], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd, array_merge(getenv(), ['GIT_SSH_COMMAND' => $ssh, 'GIT_SSH_VARIANT' => 'ssh']));
    $out = is_resource($p) ? (string) stream_get_contents($pipes[1]) : 'git could not be started';
    $code = is_resource($p) ? proc_close($p) : 127;
    $sent["$repo@$commit"] = $code === 0 ? '' : 'the commit could not be pushed there (' . trim(substr($out, -200)) . ')';
    return $sent["$repo@$commit"] ?: null;
}

/**
 * The script that runs one gate on the server: refuse root, take a free slot (never more at once than the
 * limit), check the commit out in the slot's own folder, run the repo's setup lines, then the gate.
 */
function remote_script(array $remote, string $repo, string $commit, array $setup, string $command, int $timeout): string
{
    $q = fn (string $v): string => escapeshellarg($v);
    $work = remote_work($remote);
    $lines = [
        'set -u',
        "W=\"$work\"",
        '[ "$(id -u)" != 0 ] || { echo "muster: this is root on the test server; runs are made as a plain user"; exit ' . REMOTE_ROOT . '; }',
        'mkdir -p "$W" || exit ' . REMOTE_CHECKOUT,
        // The limit is the server's cores unless the developer set one. A machine without swap kills a process
        // when memory runs out, and a killed suite looks like a failed one.
        'MAX=' . ($remote['max'] === null ? '$(nproc 2>/dev/null || getconf _NPROCESSORS_ONLN 2>/dev/null || echo 1)' : (string) $remote['max']),
        'SLOT=; i=1',
        'while [ "$i" -le "$MAX" ]; do',
        '  L="$W/slot-$i.busy"',
        '  if mkdir "$L" 2>/dev/null; then SLOT=$i; break; fi',
        // A slot whose run died is free again.
        '  if [ -f "$L/pid" ] && ! kill -0 "$(cat "$L/pid")" 2>/dev/null; then rm -rf "$L"; continue; fi',
        '  i=$((i + 1))',
        'done',
        '[ -n "$SLOT" ] || { echo "muster: the test server is at its limit of $MAX runs at once"; exit ' . REMOTE_BUSY . '; }',
        'echo $$ > "$L/pid"',
        'trap \'rm -rf "$L"\' EXIT',
        'trap \'exit 143\' INT TERM HUP',
        'D="$W/slot-$SLOT/"' . $q($repo),
        'mkdir -p "$D" && cd "$D" || exit ' . REMOTE_CHECKOUT,
        '[ -d .git ] || git init -q . || exit ' . REMOTE_CHECKOUT,
        'git fetch -q "$W/repos/"' . $q("$repo.git") . ' ' . $q("refs/muster/$commit") . ' && git checkout -q -f --detach FETCH_HEAD || { echo "muster: the commit could not be checked out on the test server"; exit ' . REMOTE_CHECKOUT . '; }',
        'export MUSTER_REMOTE_SLOT="$SLOT" MUSTER_REMOTE_DIR="$D"',
    ];
    foreach ($remote['environment'] as $key => $value) {
        // {slot} gives each run its own database name, port or folder, so two runs share nothing.
        $lines[] = "export $key=" . str_replace('{slot}', '"$SLOT"', implode('{slot}', array_map($q, explode('{slot}', $value))));
    }
    $lines[] = 'echo "muster: on $(hostname) as $(id -un), slot $SLOT of $MAX, commit ' . substr($commit, 0, 7) . '"';
    foreach ($remote['prepare'] ? $setup : [] as $one) {
        $lines[] = '( ' . $one . "\n) || { echo " . $q("muster: a setup line failed on the test server: $one") . '; exit ' . REMOTE_SETUP . '; }';
    }
    $gate = '( ' . $command . "\n)";
    $lines[] = $timeout > 0 ? 'if command -v timeout >/dev/null 2>&1; then timeout ' . $timeout . ' sh -c ' . $q($command) . '; else ' . $gate . '; fi' : $gate;
    return implode("\n", $lines) . "\n";
}

/**
 * Run one gate on the server, its output in $log. Returns the gate's exit code, one of the REMOTE_* codes,
 * or 124 when it ran past its time.
 */
function remote_gate(array $remote, string $ws, string $repo, string $commit, array $setup, string $command, string $log, int $timeout): int
{
    $script = "$log.remote.sh";
    file_put_contents($script, remote_script($remote, $repo, $commit, $setup, $command, $timeout));
    // The script goes in on standard input; the environment of this machine and of the workspace's .env stays here.
    $code = run_logged(remote_ssh($remote) . ' sh -s < ' . escapeshellarg($script), $ws, $log, $timeout > 0 ? $timeout + 60 : 0);
    @unlink($script);
    return $code;
}

/** Why a gate that should go to the server runs here instead, or null when it can go. */
function remote_obstacle(array $remote, string $repo, string $cwd, array $head): ?string
{
    if ($head['commit'] === null) {
        return 'the checkout has no commit to send';
    }
    if ($head['dirty']) {
        return 'the checkout has uncommitted changes, and only a commit is sent';
    }
    if (!remote_answers($remote)) {
        return "{$remote['name']} does not answer within {$remote['timeout']} seconds";
    }
    $why = remote_send($remote, $repo, $cwd, $head['commit']);
    return $why === null ? null : "{$remote['name']}: $why";
}

function cmd_remote(array $opts): int
{
    $ws = workspace_dir($opts);
    $action = $opts['_'][0] ?? 'status';

    if ($action === 'init') {
        $example = [
            'enabled' => false,
            'host' => '<user>@<your server, or a host name of your SSH config>',
            'name' => '<a short name for the result line; the host name when left out>',
            'ssh_options' => ['-i', '<path to the key for this server, when it is not your default>'],
            'timeout' => 5,
            'work_dir' => 'muster-remote',
            'max_parallel_suites' => null,
            'gates' => ['<repo>/<gate that goes to the server; a gate with "heavy": true in muster.json goes without being listed>'],
            'environment' => ['<NAME>' => '<a value for runs on the server; {slot} is the number of the run\'s slot>'],
            'prepare' => true,
            'packages' => ['git'],
        ];
        if (is_file("$ws/" . REMOTE_EXAMPLE)) {
            out('exists   ' . REMOTE_EXAMPLE);
        } else {
            write_file("$ws/" . REMOTE_EXAMPLE, json_encode($example, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            out('added    ' . REMOTE_EXAMPLE . ' (the keys, with no address in it; this one is committed)');
        }
        $ignore = is_file("$ws/.gitignore") ? (string) file_get_contents("$ws/.gitignore") : '';
        if (!preg_match('/^' . preg_quote(REMOTE_FILE, '/') . '$/m', $ignore)) {
            write_file("$ws/.gitignore", ($ignore === '' ? '' : rtrim($ignore, "\n") . "\n") . REMOTE_FILE . "\n");
            out('ignored  ' . REMOTE_FILE . ' (.gitignore): your server\'s address stays on this machine');
        }
        out('Copy the example to ' . REMOTE_FILE . ', fill in "host", set "enabled": true, then: muster remote status');
        return 0;
    }

    if (!in_array($action, ['status', 'setup'], true)) {
        stop('usage: muster remote init | status | setup [--yes]', 2);
    }
    $remote = remote_config($ws);
    if ($remote === null) {
        out('No remote test server is configured for this machine' . (is_file("$ws/" . REMOTE_FILE) ? ' ("enabled" is false in ' . REMOTE_FILE . ')' : '') . ': every check runs here.');
        out('To use a server of your own for heavy gates: muster remote init');
        return 0;
    }
    if (!remote_answers($remote)) {
        out("{$remote['name']} does not answer within {$remote['timeout']} seconds ({$remote['host']}). Checks run on this machine until it does.");
        return 1;
    }

    if ($action === 'status') {
        $probe = 'echo "system   $(uname -sm)"; echo "user     $(id -un)"; echo "cores    $(nproc 2>/dev/null || getconf _NPROCESSORS_ONLN 2>/dev/null || echo unknown)";'
            . ' echo "load     $(uptime | sed "s/.*load average[s]*: *//")";'
            . ' for tool in git docker php node composer; do if command -v $tool >/dev/null 2>&1; then echo "$tool $($tool --version 2>/dev/null | head -1)"; else echo "$tool not found"; fi; done;'
            . ' W="' . remote_work($remote) . '"; echo "running  $(ls -d "$W"/slot-*.busy 2>/dev/null | wc -l | tr -d " ") run(s) now, in $W"';
        [$code, $out] = remote_run($remote, $probe, 30);
        out("{$remote['name']} answers ({$remote['host']}).");
        foreach (array_filter(explode("\n", $out)) as $line) {
            [$key, $rest] = explode(' ', $line, 2) + [1 => ''];
            out(sprintf('  %-9s %s', $key, trim($rest)));
        }
        out('  limit     ' . ($remote['max'] === null ? 'one run per core' : "{$remote['max']} run(s) at once") . '; a gate goes there when it has "heavy": true in project/muster.json or is listed under "gates" in ' . REMOTE_FILE);
        return $code === 0 ? 0 : 1;
    }

    // setup: the list first, and nothing is installed without the developer's yes.
    $manager = $remote['package_manager'] ?? trim(remote_run($remote, 'for m in apt-get dnf yum apk zypper pacman; do command -v $m >/dev/null 2>&1 && { echo $m; break; }; done', 30)[1]);
    $install = ['apt-get' => 'sudo apt-get install -y', 'dnf' => 'sudo dnf install -y', 'yum' => 'sudo yum install -y', 'apk' => 'sudo apk add', 'zypper' => 'sudo zypper install -y', 'pacman' => 'sudo pacman -S --noconfirm'][$manager] ?? null;
    out("Packages for {$remote['name']}, from \"packages\" in " . REMOTE_FILE . ' (the distribution\'s own packages; a project that tests in containers adds Docker\'s package and uses official images):');
    foreach ($remote['packages'] as $package) {
        out("  $package");
    }
    if ($install === null) {
        out('No package manager Muster knows was found there' . ($manager !== '' ? " ($manager)" : '') . '. Install the packages by hand, or name it: "package_manager" in ' . REMOTE_FILE);
        return 1;
    }
    $command = "$install " . implode(' ', $remote['packages']);
    out("The command, run there as your user: $command");
    if (empty($opts['yes'])) {
        out('Nothing was installed. On your yes: muster remote setup --yes');
        return 0;
    }
    $p = proc_open(['sh', '-c', remote_ssh($remote) . ' ' . escapeshellarg($command)], [STDIN, STDOUT, STDERR], $pipes);
    $code = is_resource($p) ? proc_close($p) : 127;
    out($code === 0 ? 'Installed. See what the server has now: muster remote status' : "The install ended with exit code $code.");
    return $code === 0 ? 0 : 1;
}
