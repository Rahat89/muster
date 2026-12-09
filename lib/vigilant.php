<?php
/**
 * Two ways to run a workspace.
 *
 * setup     Muster sets the project up: its own plan, build, review loop and project files.
 * vigilant  Nothing is added to the project's repos for tooling: no tracked file in a repo changes because
 *           of Muster, and Muster's own files live in the workspace only. The work itself is the same in
 *           both modes (plan, build, review, test, research), done from the workspace, by the repo's own
 *           standards where they are good.
 *
 * The mode is per workspace, and only the developer changes it (`muster mode <mode>`).
 */
declare(strict_types=1);

namespace Muster;

const MODES = ['setup', 'vigilant'];
/**
 * Core skills that belong to one mode. Every other skill, and every project skill, is handed in both: the
 * working loop and the fleet are the same everywhere. Only the vigilant rules are extra there.
 */
const SKILL_MODES = ['follow-project' => 'vigilant'];
const WORKFLOW_SECTIONS = ['Instruction files', 'Decision record', 'Current state', 'Plan and definition of done', 'Check commands', 'Branch model',
    'Merge gate', 'Commit rules', 'Release steps', 'Review practice', 'Forbidden', 'Seams between repos'];
const INSTRUCTION_FILES = ['CLAUDE.md', 'AGENTS.md', '.cursorrules', '.github/copilot-instructions.md', 'CONTRIBUTING.md'];

function mode_of(array $config): string
{
    return in_array($config['mode'] ?? null, MODES, true) ? $config['mode'] : 'setup';
}

function check_mode(string $mode): string
{
    return in_array($mode, MODES, true) ? $mode : stop("unknown mode: $mode. A workspace is in one of: " . implode(', ', MODES), 2);
}

/** What a repo already has of its own, by kind: kind => the files that show it. */
function own_tooling(string $dir): array
{
    $has = fn (array $names): array => array_values(array_filter($names, fn ($n) => file_exists("$dir/$n")));
    $found = ['instruction files' => $has(['CLAUDE.md', 'AGENTS.md', '.cursorrules', '.github/copilot-instructions.md'])];
    $decisions = [];
    foreach (['', 'docs/', 'doc/'] as $sub) {
        foreach (is_dir("$dir/$sub") ? scandir("$dir/$sub") : [] as $name) {
            if (preg_match('/^(decisions?|adrs?)(\.md)?$/i', $name)) {
                $decisions[] = $sub . $name;
            }
        }
    }
    $found['a decision record'] = $decisions;
    $checks = [];
    foreach (['composer.json', 'package.json'] as $file) {
        if (!empty(read_json("$dir/$file")['scripts'])) {
            $checks[] = "$file (scripts)";
        }
    }
    $found['check commands'] = array_merge($checks, $has(['Makefile']));
    $found['a documented merge gate'] = $has(['CONTRIBUTING.md', '.github/pull_request_template.md', '.github/PULL_REQUEST_TEMPLATE.md', 'docs/CONTRIBUTING.md']);
    return $found;
}

function cmd_mode(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $new = $opts['_'][0] ?? null;
    if ($new !== null) {
        $config['mode'] = check_mode($new);
        // While the project is still being set up nobody has chosen a gate yet, so the mode's own default applies.
        $pending = ($config['setup_project']['state'] ?? null) === 'pending';
        $default = $new === 'vigilant' ? 'project' : 'reviewed-pr';
        $gateSet = $pending && ($config['merge_gate'] ?? null) !== $default;
        if ($gateSet) {
            $config['merge_gate'] = $default;
        }
        save_config($ws, $config);
        foreach (sync_generated($ws, $config['tools'] ?? ['claude'], false, false) as $line) {
            out($line);
        }
        if ($new === 'vigilant' && !is_file("$ws/project/workflow.md")) {
            write_file("$ws/project/workflow.md", (string) file_get_contents(core_dir() . '/templates/workspace/project/workflow.md'));
            out('created  project/workflow.md');
        }
        out("Mode: $new. The project files already in project/ were kept. \"merge_gate\" in project/muster.json " . ($gateSet ? 'is now' : 'was not changed: it is') . ' "' . ($config['merge_gate'] ?? 'reviewed-pr') . '"' . ($gateSet ? ', the default of this mode, because setup is not finished.' : '.'));
        return 0;
    }
    out('Mode:         ' . mode_of($config));
    $kinds = [];
    foreach ($config['repos'] ?? [] as $repo) {
        $dir = "$ws/{$repo['path']}";
        if (!is_dir($dir)) {
            out("{$repo['name']}: not cloned, so nothing was read");
            continue;
        }
        foreach (own_tooling($dir) as $kind => $files) {
            out(sprintf('%-24s %-26s %s', $repo['name'], $kind, $files ? implode(', ', $files) : 'not found'));
            if ($files) {
                $kinds[$kind] = true;
            }
        }
    }
    $recommended = count($kinds) >= 3 ? 'vigilant' : 'setup';
    out("Recommended:  $recommended  (" . count($kinds) . ' of 4 kinds of own tooling found; vigilant is recommended from 3)');
    out('This looks at file names only. The developer decides: muster mode ' . implode('|', MODES));
    return 0;
}

/** The profile's sections with their state: found, not found, unfilled or no source. */
function workflow_state(string $ws, ?array &$bareLines = null): array
{
    $text = (string) @file_get_contents("$ws/project/workflow.md");
    $state = [];
    foreach (WORKFLOW_SECTIONS as $section) {
        if (!preg_match('/^## ' . preg_quote($section, '/') . '[ \t]*\n(.*?)(?=^## |\z)/ms', $text, $m)) {
            $state[$section] = 'unfilled';
            continue;
        }
        $lines = array_values(array_filter(array_map('trim', explode("\n", $m[1])), fn ($l) => $l !== ''));
        if (!$lines || array_filter($lines, fn ($l) => (bool) preg_match('/^<.*>$/', $l))) {
            $state[$section] = 'unfilled';
        } elseif (preg_match('/^not found\b/i', $lines[0])) {
            $state[$section] = 'not found';
        } else {
            // Each statement says where it came from: a file and its lines in backticks, a commit, a command
            // that was run, the developer, or that it was looked for and not found.
            $bare = array_values(array_filter($lines, fn ($l) => !preg_match('/`[^`\s]+:\d+(?:[-,]\d+)*`/', $l) && !preg_match('/`(?:git|ls|grep|find|wc|gh) [^`]+`/', $l) && !preg_match('/`commit [0-9a-f]{7,40}`/', $l)
                && !preg_match('/\((the )?developer\b/i', $l) && !preg_match('/\bnot found\b/i', $l) && !preg_match('/^(\||#)/', $l)));
            $state[$section] = $bare ? 'no source' : 'found';
            if ($bare && $bareLines !== null) {
                $bareLines[$section] = $bare;
            }
        }
    }
    return $state;
}

function cmd_workflow(array $opts): int
{
    $ws = workspace_dir($opts);
    if (!is_file("$ws/project/workflow.md")) {
        stop('there is no project/workflow.md. A vigilant workspace has one (muster mode vigilant); the read-project skill fills it in.');
    }
    $bareLines = [];
    $state = workflow_state($ws, $bareLines);
    $words = ['found' => 'found', 'not found' => 'not found', 'unfilled' => 'UNFILLED: nothing was written here yet', 'no source' => 'NO SOURCE: a line here does not say which file and line it came from'];
    foreach ($state as $section => $s) {
        out(sprintf('%-30s %s', $section, $words[$s]));
        foreach (array_slice($bareLines[$section] ?? [], 0, 5) as $line) {
            out('    ' . (strlen($line) > 150 ? substr($line, 0, 150) . '...' : $line));
        }
    }
    $count = array_count_values($state) + ['found' => 0, 'not found' => 0, 'unfilled' => 0, 'no source' => 0];
    out("{$count['found']} found, {$count['not found']} not found, {$count['unfilled']} unfilled, {$count['no source']} with a line that has no source");
    return $count['unfilled'] + $count['no source'] > 0 ? 1 : 0;
}

/** What a session needs before it works in the named repos, and nothing else. */
function cmd_context(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $repos = (array) ($opts['repo'] ?? []);
    if (!$repos) {
        stop('which repos does the task touch? muster context --repo <repo> [--repo <repo>]', 2);
    }
    foreach ($repos as $repo) {
        if (repo_entry($config, (string) $repo) === null) {
            stop("$repo is not a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
        }
    }
    $mode = mode_of($config);
    $exists = fn (string $rel, string $missing): string => is_file("$ws/$rel") ? $rel : "$rel  ($missing)";
    if (trim((string) ($config['aim'] ?? '')) !== '') {
        out('First aim: ' . trim((string) $config['aim']));
    }
    out("Mode: $mode");
    out('');
    out('Read, in this order:');
    if ($mode === 'vigilant') {
        out('  ' . $exists('project/workflow.md', 'not written yet: muster mode vigilant creates it') . '  the project\'s workflow as found. It is the workflow.');
    }
    foreach ($repos as $repo) {
        $path = repo_entry($config, (string) $repo)['path'];
        foreach (INSTRUCTION_FILES as $file) {
            if (is_file("$ws/$path/$file")) {
                out("  $path/$file  the repo's own rules. They win over Muster's.");
            }
        }
        out('  ' . $exists("project/cards/$repo.md", 'not written yet: the read-project skill writes it'));
    }
    foreach (['project/decisions.md' => 'rulings; work that touches an open one stops', 'project/rules.md' => 'this workspace\'s rules, where the project is silent'] as $rel => $what) {
        if (is_file("$ws/$rel")) {
            out("  $rel  $what");
        }
    }
    if (count($repos) > 1) {
        out('  The task crosses repos: write the contract between them in the run folder before any code.');
    }
    foreach ($repos as $repo) {
        out('');
        out("Practice for $repo:");
        foreach (practice_table($config, (string) $repo) as $line) {
            out($line);
        }
        out('');
        $gates = $config['checks'][$repo] ?? [];
        out("Gates for $repo:" . ($gates ? '' : ' none configured in project/muster.json'));
        foreach ($gates as $gate) {
            out(sprintf('  %-18s %-5s %s', $gate['name'] ?? '?', gate_level($gate), $gate['run'] ?? ''));
        }
    }
    out('');
    out('Merge gate: ' . ($config['merge_gate'] ?? 'reviewed-pr') . ' (muster gate)');
    return 0;
}

/** The tracked files that differ from HEAD in each cloned repo, with a mark of their content. */
function tracked_changes(string $ws, array $config): array
{
    $state = [];
    foreach ($config['repos'] ?? [] as $repo) {
        $dir = "$ws/{$repo['path']}";
        if (!is_dir("$dir/.git") && !is_file("$dir/.git")) {
            continue;
        }
        [$code, $names] = run(['git', 'diff', 'HEAD', '--name-only'], $dir);
        if ($code !== 0) {
            continue;
        }
        $state[$repo['name']] = [];
        foreach (array_filter(explode("\n", $names)) as $file) {
            $state[$repo['name']][$file] = is_file("$dir/$file") ? md5_file("$dir/$file") : 'gone';
        }
    }
    return $state;
}

/** Start the watch for a command in a vigilant workspace; null when there is nothing to watch. */
function watch_start(array $opts): ?array
{
    $ws = realpath((string) ($opts['dir'] ?? getcwd()));
    if ($ws === false || !is_file("$ws/project/muster.json")) {
        return null;
    }
    $config = read_json("$ws/project/muster.json");
    return mode_of($config) === 'vigilant' ? ['ws' => $ws, 'config' => $config, 'before' => tracked_changes($ws, $config)] : null;
}

/** True when the command changed a tracked file in a project repo. Prints which. */
function watch_end(array $watch, string $command): bool
{
    $changed = false;
    foreach (tracked_changes($watch['ws'], $watch['config']) as $repo => $after) {
        $before = $watch['before'][$repo] ?? [];
        $files = array_keys(array_diff_assoc($after, $before) + array_diff_assoc($before, $after));
        if ($files) {
            $changed = true;
            out("VIGILANT  $repo: `muster $command` changed tracked file" . (count($files) === 1 ? '' : 's') . ': ' . implode(', ', $files));
        }
    }
    if ($changed) {
        out('          In vigilant mode nothing tracked changes in a project repo because of Muster. Read the change with git diff');
        out('          and undo it unless it is yours. A check that rewrites files belongs in the project\'s own flow, not in a gate.');
    }
    return $changed;
}
