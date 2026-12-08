<?php
/**
 * Practice: the project facts a skill would otherwise guess.
 *
 * A core skill holds the procedure, which is the same everywhere. How this project does a step (which
 * check level before a handover, who pushes, which file holds the current state) is a fact of the
 * project, so it is settled once, with its source, under "practice" in project/muster.json. The skills
 * name the key and no value; a role file carries the values of its repo.
 *
 * Stored as practice[<key>][<scope>] = {value, source, set}; the scope is "*" for the project or a repo's name.
 */
declare(strict_types=1);

namespace Muster;

const PRACTICE = [
    'check_handover' => [
        'what' => 'the check level a builder has passed before handing work over',
        'default' => 'fast',
        'allowed' => ['quick' => 'pass `muster check <repo> --level quick` before handing over', 'fast' => 'pass `muster check <repo> --level fast` before handing over', 'full' => 'pass `muster check <repo> --level full` before handing over'],
    ],
    'check_gate_small' => [
        'what' => 'the check level a trivial or small task needs before the merge gate (a larger or risky task always needs full)',
        'default' => 'fast',
        'allowed' => ['fast' => 'a trivial or small task needs a `fast` pass before the merge gate; anything larger or risky needs `full`', 'full' => 'every task needs a `full` pass before the merge gate, whatever its size'],
    ],
    'push' => [
        'what' => 'who pushes a task branch',
        'default' => 'brief',
        'allowed' => ['brief' => 'push only when the brief says to', 'role' => 'a role may push its own task branch, and never a shared or protected branch', 'developer' => 'only the developer pushes; a role never does'],
    ],
    'handoff' => [
        'what' => 'the file that holds the current state, which a session updates before it ends',
        'default' => 'project/handoff.md',
        'allowed' => null,
        'line' => 'the current state is kept in `%s`: update it before the session ends',
    ],
    'commit_tests' => [
        'what' => 'whether a task\'s tests are committed before the code or together with it',
        'default' => 'first',
        'allowed' => ['first' => 'tests are committed first and seen failing, then the code', 'together' => 'tests and code go together in one commit; the tests are still written first and seen failing, with the failing line quoted'],
    ],
    'commit_format' => [
        'what' => 'the format of a commit message',
        'default' => 'the repo\'s own format, as its history shows it',
        'allowed' => null,
        'line' => 'commit messages: %s',
    ],
    'product_start' => [
        'what' => 'how the product is started for a test',
        'default' => 'muster env up <slug>',
        'allowed' => null,
        'line' => 'the product is started for a test with: %s',
    ],
];

/** One repo's practice (or the project's, with no repo): key => value, source, settled, scope. */
function practice_for(array $config, ?string $repo = null): array
{
    $out = [];
    foreach (PRACTICE as $key => $def) {
        $set = (array) ($config['practice'][$key] ?? []);
        $scope = $repo !== null && isset($set[$repo]) ? $repo : (isset($set['*']) ? '*' : null);
        $out[$key] = $scope === null
            ? ['value' => $def['default'], 'source' => null, 'settled' => false, 'scope' => null]
            : ['value' => (string) $set[$scope]['value'], 'source' => (string) ($set[$scope]['source'] ?? ''), 'settled' => true, 'scope' => $scope];
    }
    return $out;
}

/** The keys nobody settled: neither for the project nor for every repo. */
function practice_open(array $config): array
{
    $repos = array_column($config['repos'] ?? [], 'name');
    return array_values(array_filter(array_keys(PRACTICE), function ($key) use ($config, $repos) {
        $set = (array) ($config['practice'][$key] ?? []);
        return !isset($set['*']) && (!$repos || array_diff($repos, array_keys($set)));
    }));
}

/** One value as a sentence a role can act on. */
function practice_sentence(string $key, string $value): string
{
    $def = PRACTICE[$key];
    return $def['allowed'] !== null ? ($def['allowed'][$value] ?? $value) : sprintf($def['line'], $value);
}

/** The practice lines of a role file: its repo's values, or the project's with each repo that differs. */
function practice_lines(array $config, ?string $repo): array
{
    $lines = [];
    $mark = fn (array $p): string => $p['settled'] ? ' (' . $p['source'] . ')' : ' (Muster\'s default; not confirmed for this project)';
    foreach (practice_for($config, $repo) as $key => $p) {
        $line = '- ' . ucfirst(practice_sentence($key, $p['value'])) . '.' . $mark($p);
        if ($repo === null) {
            foreach (array_column($config['repos'] ?? [], 'name') as $name) {
                $own = practice_for($config, $name)[$key];
                if ($own['scope'] === $name) {
                    $line .= " In `$name`: " . practice_sentence($key, $own['value']) . '.' . $mark($own);
                }
            }
        }
        $lines[] = $line;
    }
    return $lines;
}

/** A source that can be checked: the developer, a commit, or a file and line that exist. Returns it cleaned. */
function practice_source(string $ws, array $config, string $source, ?string $repo): string
{
    $source = trim(str_replace('`', '', $source));
    if ($source === '' || $source === '1') {
        stop('a practice value needs its source: --source "<file>:<line>" (a file of the workspace or of the repo), --source "commit <hash>", or --source developer when the developer said it', 2);
    }
    if (preg_match('/^(the )?developer\b/i', $source) || preg_match('/^commit [0-9a-f]{7,40}$/', $source)) {
        return $source;
    }
    if (!preg_match('/^(.+?):(\d+)(?:[-,]\d+)*$/', $source, $m)) {
        stop("\"$source\" is not a source that can be checked. Give a file and line (docs/x.md:12), a commit (commit 1a2b3c4), or developer.", 2);
    }
    $roots = [$ws];
    foreach ($config['repos'] ?? [] as $entry) {
        if ($repo === null || $repo === $entry['name']) {
            $roots[] = "$ws/{$entry['path']}";
        }
    }
    foreach ($roots as $root) {
        if (is_file("$root/{$m[1]}")) {
            $count = count(file("$root/{$m[1]}"));
            if ((int) $m[2] < 1 || (int) $m[2] > $count) {
                stop("{$m[1]} has $count line" . ($count === 1 ? '' : 's') . ", so line {$m[2]} cannot be the source.", 2);
            }
            return $source;
        }
    }
    stop("the source file {$m[1]} was not found in the workspace" . ($repo !== null ? " or in $repo" : ' or in a repo') . '. Give the path from the workspace root or from the repo\'s root.', 2);
}

function cmd_practice(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $args = $opts['_'] ?? [];
    $action = $args[0] ?? null;
    $repoOpt = isset($opts['repo']) ? (string) end($opts['repo']) : null;
    if ($repoOpt !== null && repo_entry($config, $repoOpt) === null) {
        stop("$repoOpt is not a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
    }
    $keys = 'Keys: ' . implode(', ', array_keys(PRACTICE));
    $save = function (array $config) use ($ws): void {
        save_config($ws, $config);
        // The role files carry these values, so they are rewritten with them.
        foreach (sync_generated($ws, $config['tools'] ?? ['claude'], false, false) as $line) {
            out($line);
        }
    };

    if ($action === 'set') {
        $key = (string) ($args[1] ?? stop("which value? muster practice set <key> <value> --source \"<where it is written>\" [--repo <repo>]. $keys", 2));
        if (!isset(PRACTICE[$key])) {
            stop("$key is not a practice key. $keys", 2);
        }
        $value = trim(implode(' ', array_slice($args, 2)));
        if ($value === '') {
            stop("which value for $key? It is " . PRACTICE[$key]['what'] . '.', 2);
        }
        if (PRACTICE[$key]['allowed'] !== null && !isset(PRACTICE[$key]['allowed'][$value])) {
            stop("$key is one of: " . implode(', ', array_keys(PRACTICE[$key]['allowed'])) . ". \"$value\" is not.", 2);
        }
        $source = practice_source($ws, $config, (string) ($opts['source'] ?? ''), $repoOpt);
        $config['practice'][$key][$repoOpt ?? '*'] = ['value' => $value, 'source' => $source, 'set' => date('Y-m-d')];
        out("practice $key = $value" . ($repoOpt !== null ? " for $repoOpt" : '') . "  ($source)");
        $save($config);
        return 0;
    }

    if ($action === 'keep') {
        // The developer keeps Muster's default: said by them, so it is recorded as their word.
        $named = array_slice($args, 1);
        foreach ($named as $key) {
            if (!isset(PRACTICE[$key])) {
                stop("$key is not a practice key. $keys", 2);
            }
        }
        $kept = [];
        foreach ($named ?: practice_open($config) as $key) {
            if (!isset($config['practice'][$key]['*'])) {
                $config['practice'][$key]['*'] = ['value' => PRACTICE[$key]['default'], 'source' => 'developer, kept Muster\'s default', 'set' => date('Y-m-d')];
                $kept[] = $key;
            }
        }
        out($kept ? 'kept     Muster\'s default for: ' . implode(', ', $kept) : 'Nothing to keep: every value is already settled.');
        $save($config);
        return 0;
    }

    if ($action === 'unset') {
        $key = (string) ($args[1] ?? stop("which value? muster practice unset <key> [--repo <repo>]. $keys", 2));
        unset($config['practice'][$key][$repoOpt ?? '*']);
        if (empty($config['practice'][$key])) {
            unset($config['practice'][$key]);
        }
        out("practice $key" . ($repoOpt !== null ? " for $repoOpt" : '') . ' is no longer set');
        $save($config);
        return 0;
    }

    $repo = $action ?? $repoOpt;
    if ($repo !== null && repo_entry($config, $repo) === null) {
        stop("$repo is neither an action (set, keep, unset) nor a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
    }
    $practice = practice_for($config, $repo);
    if (!empty($opts['json'])) {
        out((string) json_encode($practice, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        return 0;
    }
    out('Practice' . ($repo !== null ? " for $repo" : ' for the project') . ':');
    foreach (practice_table($config, $repo) as $line) {
        out($line);
    }
    $open = practice_open($config);
    out($open ? count($open) . ' of ' . count(PRACTICE) . ' are not settled: ' . implode(', ', $open) . '.' : 'Every value is settled.');
    if ($open) {
        out('Settle one from the project\'s own rules: muster practice set <key> <value> --source "<file>:<line>" [--repo <repo>].');
        out('When the developer keeps Muster\'s default: muster practice keep [<key>].');
    }
    return 0;
}

/** The values as lines of a table, with each repo that differs when no repo is named. */
function practice_table(array $config, ?string $repo): array
{
    $lines = [];
    foreach (practice_for($config, $repo) as $key => $p) {
        $lines[] = sprintf('  %-17s %-28s %s', $key, $p['value'], $p['settled'] ? $p['source'] . ($p['scope'] !== '*' ? " (for {$p['scope']})" : '') : 'Muster\'s default, not settled');
        $lines[] = '  ' . str_repeat(' ', 17) . ' ' . PRACTICE[$key]['what'];
        if ($repo === null) {
            foreach ((array) ($config['practice'][$key] ?? []) as $scope => $own) {
                if ($scope !== '*') {
                    $lines[] = sprintf('  %-17s %-28s %s', "  in $scope", $own['value'], $own['source'] ?? '');
                }
            }
        }
    }
    return $lines;
}
