<?php
/**
 * The working loop's commands: roles, checks, run folders and the report page.
 */
declare(strict_types=1);

namespace Muster;

const VERDICTS = ['pass', 'notes', 'fail'];
/** Severity => whether an open finding of it blocks. `low` is a defect below minor, to be fixed; `note` is for the record. */
const SEVERITIES = ['blocker' => true, 'major' => true, 'minor' => false, 'low' => false, 'note' => false];
const STATUSES = ['open', 'fixed', 'accepted', 'wontfix'];

/**
 * The words a report file may use in this project: the built-in ones and the project's own, from "report"
 * in project/muster.json:
 *   "severities": [{"name": "cosmetic", "blocks": false}]   more severities, each blocking or not
 *   "statuses":   [{"name": "moved-out", "blocks": false}]  more ways a finding is closed: one that does
 *                                                             not block counts like accepted, one that blocks like open
 *   "kinds":      ["bug", "choice"]                          the kinds a finding may have; any short word when not listed
 * Returns ['severities' => name => blocks, 'statuses' => name => blocks, 'kinds' => list or null].
 * $bad collects what the project wrote that cannot be used.
 */
function report_words(array $config, ?array &$bad = null): array
{
    $bad = [];
    $words = ['severities' => SEVERITIES, 'statuses' => ['open' => true, 'fixed' => false, 'accepted' => false, 'wontfix' => false], 'kinds' => null];
    foreach (['severities', 'statuses'] as $part) {
        foreach ((array) ($config['report'][$part] ?? []) as $entry) {
            $name = is_array($entry) ? (string) ($entry['name'] ?? '') : (string) $entry;
            if (!preg_match('/^[a-z][a-z0-9-]{0,30}$/', $name)) {
                $bad[] = "\"report\" > \"$part\": " . json_encode($name) . ' is not a name (lower-case letters, digits and dashes)';
            } elseif (isset($words[$part][$name])) {
                $bad[] = "\"report\" > \"$part\": $name is built in and keeps its meaning; give the project's own word another name";
            } else {
                $words[$part][$name] = is_array($entry) && !empty($entry['blocks']);
            }
        }
    }
    if (isset($config['report']['kinds'])) {
        $words['kinds'] = [];
        foreach ((array) $config['report']['kinds'] as $kind) {
            if (!is_string($kind) || !preg_match('/^[a-z][a-z0-9-]{0,30}$/', $kind)) {
                $bad[] = '"report" > "kinds": ' . json_encode($kind) . ' is not a name (lower-case letters, digits and dashes)';
            } else {
                $words['kinds'][] = $kind;
            }
        }
    }
    return $words;
}

/** What makes two findings the same one: the title, whatever its case and spacing, and the file it is about. The line moves with the code. */
function finding_key(array $finding): string
{
    return strtolower(trim((string) preg_replace('/\s+/', ' ', (string) ($finding['title'] ?? '')))) . "\n" . (is_string($finding['file'] ?? null) ? $finding['file'] : '');
}

/**
 * A run's report files in the order they first appeared, so the file of a later round comes last. The
 * order is kept in run.json ("report_files"): a file that is changed later keeps its place.
 */
function report_files(string $dir, array $run): array
{
    $files = [];
    foreach (glob("$dir/reports/*.json") ?: [] as $file) {
        $files[basename($file)] = $file;
    }
    $ordered = [];
    foreach ((array) ($run['report_files'] ?? []) as $name) {
        if (is_string($name) && isset($files[$name])) {
            $ordered[] = $files[$name];
            unset($files[$name]);
        }
    }
    $new = array_values($files);
    usort($new, fn ($a, $b) => [(int) @filemtime($a), $a] <=> [(int) @filemtime($b), $b]);
    return array_merge($ordered, $new);
}

/**
 * Each round of a review often writes a new file that repeats the earlier findings. Given the reports in
 * the order they were written, the copy in the last file speaks for a finding: it carries every role that
 * reported it ("__from"), and each earlier copy is marked ("__repeated", the file that speaks), stays in
 * its report as written, and is not counted. $names are the files' names, in the same order.
 */
function mark_repeats(array $reports, array $names = []): array
{
    $last = [];
    $roles = [];
    foreach ($reports as $i => $report) {
        foreach ($report['findings'] as $finding) {
            $key = finding_key($finding);
            $last[$key] = $i;
            $roles[$key][(string) $report['role']] = true;
        }
    }
    foreach ($reports as $i => $report) {
        foreach ($report['findings'] as $n => $finding) {
            $key = finding_key($finding);
            if ($last[$key] !== $i) {
                $reports[$i]['findings'][$n]['__repeated'] = (string) ($names[$last[$key]] ?? $reports[$last[$key]]['role']);
            } elseif (count($roles[$key]) > 1) {
                $reports[$i]['findings'][$n]['__from'] = implode(', ', array_keys($roles[$key]));
            }
        }
    }
    return $reports;
}

/** True when a finding still stands in the way or needs work: open, or closed by a project status that blocks. */
function finding_open(array $finding, array $words): bool
{
    return empty($finding['__repeated']) && empty($finding['outside']) && ($finding['verified']['verdict'] ?? null) !== 'refuted' && ($words['statuses'][$finding['status'] ?? 'open'] ?? false);
}

function save_config(string $ws, array $config): void
{
    if (empty($config['roles'])) {
        $config['roles'] = new \stdClass();
    }
    write_json("$ws/project/muster.json", $config);
}

function repo_entry(array $config, string $name): ?array
{
    foreach ($config['repos'] ?? [] as $repo) {
        if ($repo['name'] === $name) {
            return $repo;
        }
    }
    return null;
}

// ---------------------------------------------------------------- roles

/**
 * The tools a build or QA role starts with when the project names none. A Claude Code agent file with no
 * `tools:` line gets every tool of the session, every connected MCP server included, and that start is
 * read again on each step the role takes. `Skill` is in the list so the role can still load a skill by name.
 * A role that hands work on (qa-head) or reads the web (research) keeps every tool.
 */
const ROLE_TOOLS = ['build' => ['Bash', 'Read', 'Edit', 'Write', 'Grep', 'Glob', 'Skill'], 'qa' => ['Bash', 'Read', 'Edit', 'Write', 'Grep', 'Glob', 'Skill']];

function known_roles(): array
{
    $roles = array_map(fn ($f) => basename($f, '.md'), glob(core_dir() . '/templates/agents/*.md') ?: []);
    sort($roles);
    return $roles;
}

/**
 * The agent file for one role in one tool's own form, from the role's template. The body is the same for
 * every tool: who the role is, where it works, and which skill holds the procedure. Only the wrapping
 * differs. The plain name is the name; the alias is extra.
 */
function render_role(string $name, array $role, array $config, string $tool = 'claude', string $notes = ''): ?string
{
    $template = @file_get_contents(core_dir() . "/templates/agents/{$role['role']}.md");
    if ($template === false || !preg_match('/^---\n(.*?)\n---\n(.*)$/s', $template, $m)) {
        return null;
    }
    [, $front, $body] = $m;
    $description = preg_match('/^description:[ \t]*(.+)$/m', $front, $d) ? trim($d[1]) : $role['role'];
    $extra = trim((string) preg_replace('/^(description|tools):.*\n?/m', '', $front));
    // The role's own list ("tools" in project/muster.json, "all" for every tool) comes first, then the
    // template's, then the default for its kind. A list without a tool that writes is a read-only role.
    $own = $role['tools'] ?? null;
    $grants = $own === 'all' ? null : (is_array($own) && $own ? array_values(array_map('strval', $own))
        : (preg_match('/^tools:[ \t]*(.+)$/m', $front, $t) ? array_map('trim', explode(',', $t[1])) : (ROLE_TOOLS[$role['role']] ?? null)));
    $readOnly = $grants !== null && !array_intersect($grants, ['Edit', 'Write', 'MultiEdit']);

    $repo = $role['repo'] ?? null;
    $path = $repo !== null ? (repo_entry($config, $repo)['path'] ?? "repos/$repo") : null;
    if ($repo !== null) {
        $description .= " Repo: $repo.";
    }
    if (!empty($role['alias'])) {
        $description .= " Also called {$role['alias']}.";
    }
    $scope = $repo !== null
        ? "You work only in `$path`. Read `project/cards/$repo.md` before opening files there, and follow that repo's own instruction files inside it."
        : 'You work across this project\'s repos. Read `project/cards/_project.md` first, then the card of each repo you touch, and follow each repo\'s own instruction files inside it.';
    if (!empty($role['alias'])) {
        $scope = "In this project you are also called {$role['alias']}. $scope";
    }
    $body = strtr($body, ['{{scope}}' => $scope, '{{name}}' => $name, '{{project}}' => (string) ($config['name'] ?? ''), '{{repo}}' => (string) $repo]);
    if (mode_of($config) === 'vigilant') {
        $body = rtrim($body) . "\n\nThis workspace is vigilant: add or change no tooling file inside a repo (an instruction file, a skill, an agent,\na hook, a config or an ignore entry). Follow the repo's own standards where it has them; the\n`follow-project` skill says how. What you write for yourself goes in the run folder.\n";
    }
    if (trim((string) ($config['aim'] ?? '')) !== '') {
        $body = rtrim($body) . "\n\nThe first aim of this project, in the developer's words: " . trim((string) $config['aim']) . "\nWeigh every choice against it, and stop and say so when a task would work against it.\n";
    }
    $bySize = [];
    foreach (['model_by_size' => 'model', 'effort_by_size' => 'effort'] as $key => $word) {
        foreach ((array) ($role[$key] ?? []) as $size => $value) {
            $bySize[] = "$word $value for a $size task";
        }
    }
    if ($bySize) {
        $body = rtrim($body) . "\n\nBy task size: " . implode(', ', $bySize) . ". The session that dispatches you passes these; `muster run <slug>` prints them for the task.\n";
    }
    if (!empty($role['sizes'])) {
        $body = rtrim($body) . "\n\nYou are used only for tasks of size: " . implode(', ', (array) $role['sizes']) . ".\n";
    }
    if (!empty($role['ask_first'])) {
        $body = rtrim($body) . "\n\nYou run only after the developer said yes for that task. `muster run <slug>` says whether that word is recorded;\nif it is not, stop and say so. Nobody records it for the developer.\n";
    }
    // How this project does the steps the skill leaves open: one answer, from project/muster.json.
    $body = rtrim($body) . "\n\n## Practice in this project\n\nThese are this project's own values (`muster practice`). Where the skill names a practice key, this is its\nvalue; where a line here and a default in a skill differ, this wins.\n\n" . implode("\n", practice_lines($config, $repo)) . "\n";
    $bench = in_array($role['role'] ?? '', ['qa', 'qa-head'], true) ? bench_lines($config, $repo) : [];
    if ($bench) {
        $body = rtrim($body) . "\n\n## The bench on this machine\n\nTried at setup (`muster setup bench`).\n\n" . implode("\n", $bench) . "\n";
    }
    $own = rules_for((array) ($config['__rules'] ?? []), "role:$name", $config);
    if ($own) {
        // The rules recorded for this role, its kind or its repo, and for no other reader.
        $body = rtrim($body) . "\n\n## This project's rules for you\n\nRecorded with `muster rule add`. They win over a default in a skill.\n\n" . rule_lines($own) . "\n";
    }
    if (trim($notes) !== '') {
        // What this role must know about this project, written at setup and kept by the developer.
        $body = rtrim($body) . "\n\n## In this project\n\n" . role_note_block($name, $notes, $config) . "\n";
    }
    // A model name belongs to one tool: "model" and "effort" are Claude Code's, "models" and "efforts" hold the others'.
    $model = $tool === 'claude' ? ($role['model'] ?? null) : ($role['models'][$tool] ?? null);
    $effort = $tool === 'claude' ? ($role['effort'] ?? null) : ($role['efforts'][$tool] ?? null);

    if ($tool === 'codex') {
        $quote = fn (string $v): string => '"' . addcslashes($v, "\\\"") . '"';
        $lines = ['name = ' . $quote($name), 'description = ' . $quote($description)];
        if ($model) {
            $lines[] = 'model = ' . $quote((string) $model);
        }
        if ($effort) {
            $lines[] = 'model_reasoning_effort = ' . $quote((string) $effort);
        }
        if ($readOnly) {
            $body = rtrim($body) . "\n\nThis role is read only: change no file outside the run folder.\n";
        }
        $fence = str_repeat("'", 3);
        return implode("\n", $lines) . "\ndeveloper_instructions = $fence\n" . str_replace($fence, "'' '", $body) . "$fence\n";
    }
    if ($tool === 'gemini') {
        // Without a tools line this tool gives a subagent a small read-only set, so it is always written.
        $map = ['Read' => ['read_file'], 'Glob' => ['read_file'], 'Grep' => ['read_file'], 'Edit' => ['edit_file'], 'MultiEdit' => ['edit_file'],
            'Write' => ['write_file'], 'Bash' => ['run_command', 'manage_task'], 'WebSearch' => ['search_web'], 'WebFetch' => ['search_web']];
        $tools = $grants === null ? ['read_file', 'edit_file', 'write_file', 'run_command', 'manage_task', 'search_web']
            : array_values(array_unique(array_merge(...array_map(fn ($g) => $map[$g] ?? [], $grants))));
        return "---\nname: $name\ndescription: $description\nsubagent: true\nmainAgent: false\ntools: [" . implode(', ', $tools) . "]\n---\n" . $body;
    }
    if ($tool === 'cursor') {
        $lines = ["name: $name", "description: $description"];
        if ($model) {
            $lines[] = "model: $model";
        }
        if ($readOnly) {
            $lines[] = 'readonly: true';
        }
        return "---\n" . implode("\n", $lines) . "\n---\n" . $body;
    }

    $lines = ["name: $name", "description: $description"];
    if ($grants !== null) {
        $lines[] = 'tools: ' . implode(', ', $grants);
    }
    if ($extra !== '') {
        $lines[] = $extra;
    }
    foreach (['model' => $model, 'effort' => $effort] as $key => $value) {
        if (!empty($value)) {
            $lines[] = "$key: $value";
        }
    }
    return "---\n" . implode("\n", $lines) . "\n---\n" . $body;
}

/** Generated agent files for the project's roles, for one tool: relative path => content. */
function role_files(string $ws, string $tool = 'claude'): array
{
    $config = read_json("$ws/project/muster.json");
    $config['__rules'] = all_rules($ws);
    [$folder, $extension] = AGENT_FILES[$tool] ?? [null, null];
    $files = [];
    foreach ($folder === null ? [] : ($config['roles'] ?? []) as $name => $role) {
        $content = is_array($role) ? render_role($name, $role, $config, $tool, (string) @file_get_contents("$ws/project/roles/$name.md")) : null;
        if ($content !== null) {
            $files["$folder/$name.$extension"] = $content;
        }
    }
    return $files;
}

function cmd_role(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $args = $opts['_'] ?? [];
    $action = $args[0] ?? 'list';
    $roles = (array) ($config['roles'] ?? []);

    if ($action === 'list') {
        if (!$roles) {
            out('No roles yet. Add one with: muster role add <' . implode('|', known_roles()) . '> [--repo <repo>] [--alias <name>]');
        }
        foreach ($roles as $name => $role) {
            $extra = array_filter([$role['alias'] ?? '', !empty($role['sizes']) ? implode(', ', (array) $role['sizes']) . ' only' : '',
                implode(' ', array_map(fn ($s, $v) => "$s=$v", array_keys((array) ($role['effort_by_size'] ?? [])), (array) ($role['effort_by_size'] ?? []))),
                implode(' ', array_map(fn ($s, $v) => "$s=$v", array_keys((array) ($role['model_by_size'] ?? [])), (array) ($role['model_by_size'] ?? []))),
                !empty($role['ask_first']) ? 'asks first' : '', isset($role['tools']) ? 'tools: ' . implode(', ', (array) $role['tools']) : '']);
            out(str_pad($name, 28) . str_pad($role['repo'] ?? 'all repos', 24) . implode(', ', $extra));
        }
        return 0;
    }

    if ($action === 'brief' || $action === 'check' || $action === 'size') {
        return cmd_role_notes($ws, $config, $action, $args, $opts);
    }

    if ($action === 'add') {
        $kind = $args[1] ?? stop('which role? One of: ' . implode(', ', known_roles()), 2);
        if (!in_array($kind, known_roles(), true)) {
            stop("unknown role: $kind. Known roles: " . implode(', ', known_roles()), 2);
        }
        $entry = ['role' => $kind];
        if (isset($opts['repo'])) {
            $repo = is_array($opts['repo']) ? end($opts['repo']) : $opts['repo'];
            if (repo_entry($config, $repo) === null) {
                stop("$repo is not a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
            }
            $entry['repo'] = $repo;
        }
        if (isset($opts['alias']) && $opts['alias'] !== '') {
            $entry['alias'] = $opts['alias'];
        }
        // --model <name> is Claude Code's; --model <tool>=<name> is that tool's, since a model name belongs to one tool.
        foreach (['model' => 'models', 'effort' => 'efforts'] as $key => $perTool) {
            foreach ((array) ($opts[$key] ?? []) as $value) {
                if (!str_contains((string) $value, '=')) {
                    $entry[$key] = $value;
                    continue;
                }
                [$tool, $id] = explode('=', (string) $value, 2);
                $tool = TOOL_ALIASES[$tool] ?? $tool;
                if (!isset(TOOLS[$tool])) {
                    stop("--$key $value names a tool Muster does not know: $tool. Tools: " . implode(', ', array_keys(TOOLS)), 2);
                }
                if ($tool === 'claude') {
                    $entry[$key] = $id;
                } else {
                    $entry[$perTool][$tool] = $id;
                }
            }
        }
        foreach (['model-for' => 'model_by_size', 'effort-for' => 'effort_by_size'] as $flag => $key) {
            foreach ((array) ($opts[$flag] ?? []) as $pair) {
                [$size, $value] = explode('=', (string) $pair, 2) + [1 => ''];
                if (!in_array($size, TASK_SIZES, true) || $value === '') {
                    stop("--$flag takes <size>=<value>, with a size of: " . implode(', ', TASK_SIZES) . ". \"$pair\" is not that.", 2);
                }
                $entry[$key][$size] = $value;
            }
        }
        foreach ((array) ($opts['for-size'] ?? []) as $size) {
            if (!in_array($size, TASK_SIZES, true)) {
                stop("--for-size takes a size of: " . implode(', ', TASK_SIZES) . ". \"$size\" is not one.", 2);
            }
            $entry['sizes'][] = $size;
        }
        if (!empty($opts['ask-first'])) {
            $entry['ask_first'] = true;
        }
        // --tools "<list>" (repeat it, or separate with commas); "all" gives the role every tool of the session.
        $listed = array_values(array_filter(array_map('trim', explode(',', implode(',', array_map('strval', (array) ($opts['tools'] ?? [])))))));
        if ($listed === ['all']) {
            $entry['tools'] = 'all';
        } elseif ($listed) {
            foreach ($listed as $one) {
                if (!preg_match('/^[A-Za-z][A-Za-z0-9_]*(?:__[A-Za-z0-9_*.-]+)*(?:\([^()]*\))?$/', $one) || $one === 'all') {
                    stop("--tools takes tool names separated by commas (for example \"Bash, Read, Edit, Write, Grep, Glob\", or mcp__<server>__* for one MCP server), or all. \"$one\" is not a tool name.", 2);
                }
            }
            $entry['tools'] = array_values(array_unique($listed));
        }
        $name = isset($entry['repo']) ? "$kind-{$entry['repo']}" : $kind;
        if (isset($opts['name'])) {
            // A second role of the same kind, for example a final reviewer on a stronger model.
            $name = (string) $opts['name'];
            if (!preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name)) {
                stop("\"$name\" is not a role name. Use lower-case words and dashes, for example final-review.", 2);
            }
        }
        $roles[$name] = $entry;
        out("role     $name" . (isset($entry['alias']) ? " (alias {$entry['alias']})" : ''));
    } elseif ($action === 'remove') {
        $name = $args[1] ?? stop('which role? See: muster role list', 2);
        if (!isset($roles[$name])) {
            stop("no role called $name. See: muster role list", 2);
        }
        unset($roles[$name]);
        out("removed  role $name");
    } else {
        stop("unknown action: role $action. Use add, remove, list, brief, check or size.", 2);
    }

    ksort($roles);
    $config['roles'] = $roles;
    save_config($ws, $config);
    $tools = $config['tools'] ?? ['claude'];
    foreach (sync_generated($ws, $tools, false, false) as $line) {
        out($line);
    }
    if ($action === 'add' && in_array('codex', $tools, true)) {
        out(CODEX_TRUST_NOTE);
    }
    return 0;
}

// ---------------------------------------------------------------- runs

/** The run folder for a slug: an exact folder name, or the newest dated folder ending in the slug. */
function find_run(string $ws, string $slug): ?string
{
    if (preg_match('/^[A-Za-z0-9._-]+$/', $slug) && is_dir("$ws/runs/$slug")) {
        return "$ws/runs/$slug";
    }
    $found = glob("$ws/runs/[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]-$slug", GLOB_ONLYDIR) ?: [];
    rsort($found);
    return $found[0] ?? null;
}

/** Who builds a task of this size in this project: the session that plans it, or a build role. */
const TASK_SIZES = ['trivial', 'small', 'standard', 'large'];

/** The lines `muster run` prints about the project's roles for one task: model and effort for its size, and who must be asked. */
function role_lines(array $config, array $run): array
{
    $size = (string) ($run['size'] ?? 'standard');
    $slug = (string) ($run['slug'] ?? '');
    $lines = [];
    foreach ((array) ($config['roles'] ?? []) as $name => $role) {
        if (!empty($role['sizes']) && !in_array($size, (array) $role['sizes'], true)) {
            $lines[] = sprintf('  %-26s not used for a %s task (it is for: %s)', $name, $size, implode(', ', (array) $role['sizes']));
            continue;
        }
        $model = $role['model_by_size'][$size] ?? $role['model'] ?? 'the session\'s model';
        $effort = $role['effort_by_size'][$size] ?? $role['effort'] ?? null;
        $line = sprintf('  %-26s %s', $name, $model) . ($effort !== null ? "  effort $effort" : '');
        if (!empty($role['ask_first'])) {
            $line .= isset($run['allowed'][$name])
                ? "  allowed for this task on {$run['allowed'][$name]['at']}"
                : "  NEEDS THE DEVELOPER'S WORD for this task. Ask them; on their yes: muster run $slug --allow $name";
        }
        $lines[] = $line;
    }
    return $lines;
}

/** Whether a report of this role counts for this task: an ask-first role needs the developer's word recorded. */
function role_allowed(array $config, array $run, string $name): bool
{
    return empty($config['roles'][$name]['ask_first']) || isset($run['allowed'][$name]);
}

function who_builds(array $config, ?string $size): string
{
    $main = (string) ($config['main_builds'] ?? 'trivial');
    if (!in_array($main, ['trivial', 'small'], true)) {
        stop("unknown \"main_builds\" in project/muster.json: \"$main\". It is trivial (the planning session builds only trivial tasks; the default) or small (it may build small ones too).", 2);
    }
    if ($size === 'trivial') {
        return 'this session builds it; a trivial task needs no separate review';
    }
    if ($size === 'small' && $main === 'small') {
        return 'this session or the build role builds it; the review goes to a role that did not build';
    }
    return 'the build role builds it (build-<repo>, or build; add one with: muster role add build --repo <repo> --model <id>), not this session, which plans, dispatches and reads results; the review goes to a role that did not build';
}

/** The names that built a task, and the reports that count as a review of it. Returns [ok, line for the gate]. */
function review_state(string $dir, array $run, array $config = []): array
{
    $reports = [];
    $unasked = [];
    foreach (report_files($dir, $run) as $file) {
        $report = json_decode((string) file_get_contents($file), true);
        if (report_problems($report, $config)) {
            continue;
        }
        if (!role_allowed($config, $run, (string) ($report['role'] ?? ''))) {
            $unasked[] = (string) $report['role'];
            continue;
        }
        $reports[] = $report;
    }
    if ($unasked && !$reports) {
        $slug = $run['slug'] ?? basename($dir);
        return [false, 'the report by ' . implode(', ', $unasked) . " is not counted: that role runs only on the developer's word for the task, and none is recorded. On their yes: muster run $slug --allow " . $unasked[0]];
    }
    $decision = decision(mark_repeats($reports), $config);
    if ($decision === 'Fix first') {
        return [false, 'the report says Fix first. Fix what is open, or the developer accepts it with a reason (muster finding); nothing lands over a failed review'];
    }
    if (($run['size'] ?? 'standard') === 'trivial' && empty($run['risky'])) {
        return [true, 'a trivial task needs no separate review: read the change yourself and say what you ran'];
    }
    $slug = $run['slug'] ?? basename($dir);
    $builders = array_values((array) ($run['built_by'] ?? []));
    if (!$builders) {
        return [false, "nobody recorded who built this task, so no review can be shown to be someone else's. Record it: muster step $slug --built-by <the build role's name, or main for this session>"];
    }
    $who = fn (array $report): string => (string) ($report['by'] ?? $report['role']);
    $others = array_values(array_unique(array_map($who, array_filter($reports, fn ($r) => !in_array($who($r), $builders, true) && !in_array($r['role'], $builders, true)))));
    if (!$others) {
        $own = array_values(array_unique(array_map($who, $reports)));
        return [false, $own
            ? 'the only review is by ' . implode(', ', $own) . ', who built it. The builder does not review its own work: give the review-task skill to the review role, or to another coding tool'
            : 'no review report yet. The review-task skill, by a role that did not build (built by ' . implode(', ', $builders) . ')'];
    }
    return [true, 'by ' . implode(', ', $others) . " (built by " . implode(', ', $builders) . "), decision: $decision"];
}

function cmd_run(array $opts): int
{
    $ws = workspace_dir($opts);
    $slug = $opts['_'][0] ?? stop('which task? Give a short slug: muster run <slug>', 2);
    if (!preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $slug)) {
        stop("\"$slug\" is not a slug. Use lower-case words and dashes, for example fix-login-redirect.", 2);
    }
    $config = read_json("$ws/project/muster.json");
    $facts = [];
    if (isset($opts['repo'])) {
        foreach ((array) $opts['repo'] as $repo) {
            if (repo_entry($config, (string) $repo) === null) {
                stop("$repo is not a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
            }
        }
        $facts['repos'] = array_values(array_unique((array) $opts['repo']));
    }
    if (isset($opts['size'])) {
        if (!in_array($opts['size'], TASK_SIZES, true)) {
            stop('a task\'s size is trivial, small, standard or large', 2);
        }
        $facts['size'] = $opts['size'];
    }
    if (!empty($opts['risky'])) {
        $facts['risky'] = true;
    }
    if (isset($opts['budget'])) {
        if (!ctype_digit((string) $opts['budget']) || (int) $opts['budget'] < 1) {
            stop('--budget is a number of minutes, for example --budget 45', 2);
        }
        $facts['budget'] = (int) $opts['budget'];
    }
    if (isset($opts['edge']) && trim((string) $opts['edge']) !== '') {
        $facts['edge'] = trim((string) $opts['edge']);
    }
    if (isset($opts['type'])) {
        if (!in_array($opts['type'], TASK_TYPES, true)) {
            stop('a task\'s type is one of: ' . implode(', ', TASK_TYPES), 2);
        }
        $facts['type'] = $opts['type'];
    }
    if (isset($opts['pr'])) {
        // A judge run names the pull request it judges: <repo>#<number>.
        if (!preg_match('/^([^#:]+)[#:](\d+)$/', (string) $opts['pr'], $pr) || repo_entry($config, $pr[1]) === null) {
            stop('--pr is <repo>#<number>, for a repo of this project (' . implode(', ', array_column($config['repos'] ?? [], 'name')) . '); got ' . (string) $opts['pr'], 2);
        }
        $facts['pr'] = ['repo' => $pr[1], 'number' => (int) $pr[2]];
        $facts['repos'] = array_values(array_unique(array_merge($facts['repos'] ?? [], [$pr[1]])));
    }
    if (isset($opts['group'])) {
        $group = find_run($ws, (string) $opts['group']) ?? stop("no run called {$opts['group']} to group this one under. Make it first: muster run {$opts['group']} --type judge-group", 2);
        $facts['group'] = basename($group);
    }
    if (cleanup_mode($config) === 'auto') {
        // Before a new task starts, the ones whose branch is merged give their checkouts back.
        foreach (array_filter(sweep_tasks($ws, $config), fn ($l) => !str_starts_with($l, 'Nothing')) as $line) {
            out($line);
        }
    }
    $existing = find_run($ws, $slug);
    $allow = array_map('strval', (array) ($opts['allow'] ?? []));
    foreach ($allow as $name) {
        if (!isset($config['roles'][$name])) {
            stop("no role called $name. See: muster role list", 2);
        }
    }
    if ($allow && $existing === null) {
        stop("no run called $slug yet, so nothing can be allowed for it. Create it first: muster run $slug --repo <repo> --size <size>", 2);
    }
    $roleLines = function (array $run) use ($config): void {
        $lines = role_lines($config, $run);
        if ($lines) {
            out('Roles for this task (size ' . ($run['size'] ?? 'standard, by default') . '). Dispatch each with the model and effort named here:');
            foreach ($lines as $line) {
                out($line);
            }
        }
    };
    if ($existing !== null) {
        $merged = $facts + read_json("$existing/run.json");
        foreach ($allow as $name) {
            // The developer's word, recorded by the session they said it to.
            $merged['allowed'][$name] = ['at' => date('Y-m-d H:i')];
        }
        $build = who_builds($config, $merged['size'] ?? null);
        if ($facts || $allow) {
            write_json("$existing/run.json", $merged);
        }
        out('exists   ' . substr($existing, strlen($ws) + 1));
        out("Build:   $build");
        if (isset($merged['budget'])) {
            out('Budget:  ' . budget_words($merged));
        }
        if (isset($merged['edge'])) {
            out("Edge:    {$merged['edge']}");
        }
        $roleLines($merged);
        return 0;
    }
    read_gate($ws, $config);
    $build = who_builds($config, $facts['size'] ?? null);
    $date = date('Y-m-d');
    $dir = "$ws/runs/$date-$slug";
    if (in_array($facts['type'] ?? null, ['judge', 'judge-group'], true)) {
        // Nothing is built in a judge run: no brief, no builder. It starts with what the change needs tested.
        if ($facts['type'] === 'judge' && !isset($facts['pr'])) {
            stop('a judge run names its pull request: muster run ' . $slug . ' --type judge --pr <repo>#<number>', 2);
        }
        mkdir("$dir/reports", 0777, true);
        write_json("$dir/run.json", ['slug' => $slug, 'created' => $date, 'started' => date('c'), 'decision' => null] + $facts);
        out('created  ' . substr($dir, strlen($ws) + 1));
        if ($facts['type'] === 'judge-group') {
            out("A group of pull requests judged in one sitting. Add each: muster run <slug> --type judge --pr <repo>#<number> --group $slug. One page for all of them: muster judge group $slug");
            return 0;
        }
        write_file("$dir/test-plan.md", judge_plan($config, $facts['pr']['repo'], $facts['pr']['number']));
        out("Judging: {$facts['pr']['repo']} #{$facts['pr']['number']}" . (isset($facts['group']) ? " (group {$facts['group']})" : ''));
        out('Next: fill in ' . substr($dir, strlen($ws) + 1) . '/test-plan.md before anything is run: what this change needs tested, each row a must, a should or not needed.');
        out("No verdict before `muster judge ready $slug` passes. The judge-pr skill has the procedure.");
        return 0;
    }
    mkdir("$dir/reports", 0777, true);
    $brief = (string) file_get_contents(core_dir() . '/templates/run/brief.md');
    write_file("$dir/brief.md", strtr($brief, ['{{slug}}' => $slug, '{{date}}' => $date]));
    // The clock starts here. The budget is the size's unless the developer gave one.
    $facts += ['budget' => task_budget($config, $facts['size'] ?? null)];
    write_json("$dir/run.json", ['slug' => $slug, 'created' => $date, 'started' => date('c'), 'decision' => null] + $facts);
    out('created  ' . substr($dir, strlen($ws) + 1));
    out("Build:   $build");
    out("Budget:  {$facts['budget']} min for a " . ($facts['size'] ?? 'standard') . ' task, from now to its report. Change it with --budget <minutes>; the panel and the report hold the task against it.');
    out('Edge:    ' . ($facts['edge'] ?? 'not said yet. Say what is inside this task (--edge "<one line>"): what a reviewer or tester sees outside it goes to `muster outside`, not into the findings.'));
    $roleLines(['slug' => $slug] + $facts);
    out('Next: fill in brief.md (the plan-task skill does this with you).');
    return 0;
}

// ---------------------------------------------------------------- checks

/**
 * Run a shell command with its output in a log file. Returns its exit code, or 124 when it ran past
 * $timeout seconds and was stopped (0 means no limit).
 */
function run_logged(string $command, string $cwd, string $log, int $timeout = 0, bool $append = false, ?array $env = null): int
{
    $p = proc_open(['sh', '-c', $command], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, $append ? 'a' : 'w'], 2 => ['redirect', 1]], $pipes, $cwd, $env);
    if (!is_resource($p)) {
        return 127;
    }
    // A long suite must not be cut in two by the machine going to sleep: on macOS the system is kept awake
    // for exactly as long as the command runs. MUSTER_NO_WAKE_LOCK=1 switches this off.
    if (PHP_OS_FAMILY === 'Darwin' && !getenv('MUSTER_NO_WAKE_LOCK')) {
        $pid = (int) proc_get_status($p)['pid'];
        @exec('command -v caffeinate >/dev/null 2>&1 && (caffeinate -i -w ' . $pid . ' >/dev/null 2>&1 &)');
    }
    $start = microtime(true);
    while (true) {
        $status = proc_get_status($p);
        if (!$status['running']) {
            proc_close($p);
            return (int) $status['exitcode'];
        }
        if ($timeout > 0 && microtime(true) - $start > $timeout) {
            run(['pkill', '-TERM', '-P', (string) $status['pid']]);
            proc_terminate($p, 9);
            proc_close($p);
            file_put_contents($log, "timed out after {$timeout}s and was stopped\n", FILE_APPEND);
            return 124;
        }
        usleep(50000);
    }
}

function cmd_prepare(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $setup = $config['setup'] ?? [];
    $only = $opts['_'][0] ?? null;
    if ($only !== null && repo_entry($config, $only) === null) {
        stop("$only is not a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
    }
    $repos = array_values(array_filter($only !== null ? [$only] : array_keys($setup), fn ($r) => !empty($setup[$r])));
    if (!$repos) {
        out('no setup commands configured' . ($only !== null ? " for $only" : '') . ' in project/muster.json ("setup"). They are the install steps from the repo card, run once before a repo\'s checks and commit hooks can work.');
        return 0;
    }
    foreach ($repos as $repo) {
        $cwd = $opts['dir-repo'] ?? ("$ws/" . repo_entry($config, $repo)['path']);
        $log = "$ws/runs/prepare/$repo.log";
        if (!is_dir(dirname($log))) {
            mkdir(dirname($log), 0777, true);
        }
        file_put_contents($log, '');
        foreach ($setup[$repo] as $command) {
            file_put_contents($log, "\$ $command\n", FILE_APPEND);
            $start = microtime(true);
            $code = is_dir($cwd) ? run_logged((string) $command, $cwd, $log, 1800, true) : 127;
            out(sprintf('%-5s %-10s %6.1fs  %s', $code === 0 ? 'PASS' : 'FAIL', $repo, microtime(true) - $start, $command));
            if ($code !== 0) {
                out('      ' . implode("\n      ", array_slice(explode("\n", rtrim((string) file_get_contents($log))), -15)));
                out('Stopped. Log: ' . substr($log, strlen($ws) + 1));
                return 1;
            }
        }
    }
    out('Ready. Log' . (count($repos) === 1 ? '' : 's') . ' under runs/prepare/.');
    return 0;
}

// ---------------------------------------------------------------- report

function e(mixed $text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Problems in one report file; an empty list means it can be used. */
function report_problems(mixed $report, array $config = []): array
{
    $words = report_words($config);
    if (!is_array($report)) {
        return ['is not valid JSON'];
    }
    $problems = [];
    if (!is_string($report['role'] ?? null) || $report['role'] === '') {
        $problems[] = 'has no "role"';
    }
    if (!in_array($report['verdict'] ?? null, VERDICTS, true)) {
        $problems[] = '"verdict" must be one of ' . implode(', ', VERDICTS);
    }
    if (!is_array($report['findings'] ?? null)) {
        $problems[] = '"findings" must be a list (empty when there are none)';
        return $problems;
    }
    foreach ((array) ($report['done'] ?? []) as $i => $line) {
        if (!is_string($line['line'] ?? null) || !in_array($line['met'] ?? null, ['yes', 'no', 'n/a'], true)) {
            $problems[] = 'done line ' . ($i + 1) . ': needs "line" and "met" (yes, no or n/a)';
        }
    }
    foreach ($report['findings'] as $i => $finding) {
        $n = $i + 1;
        if (!is_string($finding['severity'] ?? null) || !isset($words['severities'][$finding['severity']])) {
            $problems[] = "finding $n: \"severity\" must be one of " . implode(', ', array_keys($words['severities'])) . '. A project adds its own under "report" > "severities" in project/muster.json';
        }
        if (isset($finding['kind']) && (!is_string($finding['kind']) || !preg_match('/^[a-z][a-z0-9-]{0,30}$/', $finding['kind']) || ($words['kinds'] !== null && !in_array($finding['kind'], $words['kinds'], true)))) {
            $problems[] = "finding $n: \"kind\" must be " . ($words['kinds'] !== null ? 'one of ' . implode(', ', $words['kinds']) : 'one short word (lower-case letters, digits and dashes), for example bug or choice');
        }
        if (!is_string($finding['title'] ?? null) || $finding['title'] === '') {
            $problems[] = "finding $n: has no \"title\"";
        }
        if (isset($finding['status']) && (!is_string($finding['status']) || !isset($words['statuses'][$finding['status']]))) {
            $problems[] = "finding $n: \"status\" must be one of " . implode(', ', array_keys($words['statuses'])) . '. A project adds its own under "report" > "statuses" in project/muster.json';
        }
    }
    return $problems;
}

/**
 * The decision comes from the findings, not from a reviewer's verdict alone: a finding that was fixed,
 * or accepted by the developer with a reason, no longer blocks, but it keeps the result off a plain "Ship".
 */
function decision(array $reports, array $config = []): string
{
    $words = report_words($config);
    if (!$reports) {
        return 'No verdict yet';
    }
    $blocking = false;
    $notes = false;
    foreach ($reports as $report) {
        $hasSerious = false;
        foreach ($report['findings'] as $finding) {
            if (!empty($finding['outside'])) {
                // Seen outside the task's edge: on the record, and no part of this task's decision.
                continue;
            }
            $status = $finding['status'] ?? 'open';
            $serious = $words['severities'][$finding['severity']] ?? false;
            $hasSerious = $hasSerious || $serious;
            if (!empty($finding['__repeated'])) {
                // A later report repeats it, and that copy speaks for it.
                continue;
            }
            if (($finding['verified']['verdict'] ?? null) === 'refuted') {
                // Disproved by someone who did not write it: it no longer blocks, and it stays on the record.
                $notes = true;
                continue;
            }
            if ($words['statuses'][$status] ?? false) {
                // Open, or closed by a project status that blocks: it stands in the way like an open one.
                $blocking = $blocking || $serious;
                $notes = $notes || !$serious;
            } elseif ($status !== 'fixed') {
                $notes = true;
            }
        }
        foreach ((array) ($report['done'] ?? []) as $line) {
            // A line of the project's definition of done that is not met blocks, whatever the verdict says.
            $blocking = $blocking || $line['met'] === 'no';
        }
        if ($report['verdict'] === 'fail') {
            // A "fail" with no serious finding behind it cannot be closed by changing a status.
            $blocking = $blocking || !$hasSerious;
            $notes = true;
        }
        $notes = $notes || $report['verdict'] === 'notes';
    }
    return $blocking ? 'Fix first' : ($notes ? 'Ship with notes' : 'Ship');
}

/** The screenshots of a finding or a report: [file, caption, when], each a path inside the run folder. */
function shots_of(array $holder): array
{
    $shots = [];
    foreach ((array) ($holder['shots'] ?? []) as $shot) {
        $shots[] = is_array($shot) ? ['file' => (string) ($shot['file'] ?? ''), 'caption' => (string) ($shot['caption'] ?? ''), 'when' => (string) ($shot['when'] ?? '')]
            : ['file' => (string) $shot, 'caption' => '', 'when' => ''];
    }
    return $shots;
}

/** What is wrong with the screenshots a report names: one that is missing, or outside the run folder. */
function shot_problems(array $report, string $dir): array
{
    $problems = [];
    $real = (string) realpath($dir);
    foreach (array_merge([$report], (array) ($report['findings'] ?? [])) as $holder) {
        foreach (is_array($holder) ? shots_of($holder) : [] as $shot) {
            $path = realpath("$dir/{$shot['file']}");
            if ($shot['file'] === '' || str_starts_with($shot['file'], '/') || ($path !== false && !str_starts_with($path, "$real/"))) {
                $problems[] = "the screenshot \"{$shot['file']}\" is outside the run folder: copy it into the run folder and name it from there";
            } elseif ($path === false || !is_file($path)) {
                $problems[] = "the screenshot {$shot['file']} does not exist in the run folder";
            }
        }
    }
    return $problems;
}

function figures(array $shots): string
{
    $html = '';
    foreach ($shots as $shot) {
        $html .= '<figure><a href="' . e($shot['file']) . '"><img loading="lazy" src="' . e($shot['file']) . '" alt="' . e($shot['caption']) . '"></a><figcaption>'
            . ($shot['when'] !== '' ? '<span class="when">' . e($shot['when']) . '</span> ' : '') . e($shot['caption'] !== '' ? $shot['caption'] : $shot['file']) . '</figcaption></figure>';
    }
    return $html === '' ? '' : '<div class="shots">' . $html . '</div>';
}

/** A finding's screenshots: the ones it lists, and any image of the run folder its evidence names. */
function finding_shots(array $f, string $dir): array
{
    $shots = shots_of($f);
    $have = array_column($shots, 'file');
    if ($dir !== '' && preg_match_all('~[\w./-]+\.(?:png|jpe?g|webp|gif)~i', (string) (is_string($f['evidence'] ?? null) ? $f['evidence'] : ''), $m)) {
        $real = (string) realpath($dir);
        foreach ($m[0] as $file) {
            $path = realpath("$dir/$file");
            if ($path !== false && str_starts_with($path, "$real/") && !in_array($file, $have, true)) {
                $shots[] = ['file' => $file, 'caption' => '', 'when' => ''];
                $have[] = $file;
            }
        }
    }
    return $shots;
}

function finding_row(array $f, string $role, string $dir = ''): string
{
    $where = isset($f['file']) ? $f['file'] . (isset($f['line']) ? ':' . $f['line'] : '') : '';
    return '<tr><td class="sev ' . e($f['severity']) . '">' . e($f['severity']) . '</td><td><strong>' . e($f['title']) . '</strong>'
        . (isset($f['kind']) ? ' <span class="kind">' . e($f['kind']) . '</span>' : '')
        . (isset($f['evidence']) ? '<br><span class="dim">' . e(is_string($f['evidence']) ? $f['evidence'] : json_encode($f['evidence'])) . '</span>' : '')
        . figures(finding_shots($f, $dir))
        . '</td><td><code>' . e($where) . '</code></td><td>' . e($f['__from'] ?? $role) . '</td><td>' . e($f['status'] ?? 'open')
        . (isset($f['__repeated']) ? '<br><span class="dim">' . e('repeated in a later report (' . $f['__repeated'] . '), which speaks for it') . '</span>' : '')
        . (isset($f['verified']) ? '<br><span class="dim">' . e('verified: ' . $f['verified']['verdict'] . ' by ' . ($f['verified']['by'] ?? '') . ', ' . ($f['verified']['date'] ?? '') . ': ' . ($f['verified']['reason'] ?? '')) . '</span>' : '')
        . (isset($f['resolution']) ? '<br><span class="dim">' . e(($f['resolution']['by'] ?? '') . ', ' . ($f['resolution']['date'] ?? '') . ': ' . ($f['resolution']['reason'] ?? '')) . '</span>' : '')
        . '</td></tr>';
}

function report_html(string $slug, string $decision, array $reports, array $notes, ?array $film = null, string $dir = '', string $plain = '', array $config = []): string
{
    $words = report_words($config);
    $open = '';
    $openCount = 0;
    foreach ($reports as $report) {
        foreach ($report['findings'] as $f) {
            if (finding_open($f, $words)) {
                $open .= finding_row($f, $report['role'], $dir);
                $openCount++;
            }
        }
    }
    $head = '<tr><th>Severity</th><th>Finding</th><th>Where</th><th>From</th><th>Status</th></tr>';
    $class = strtolower(str_replace(' ', '-', $decision));
    $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($slug) . ': ' . e($decision) . '</title><style>'
        . ':root{--bg:#fff;--fg:#1a1a1a;--dim:#666;--line:#ddd;--ship:#1a7f37;--notes:#9a6700;--fix:#cf222e;--none:#57606a}'
        . '@media (prefers-color-scheme:dark){:root{--bg:#0d1117;--fg:#e6edf3;--dim:#8b949e;--line:#30363d;--ship:#3fb950;--notes:#d29922;--fix:#f85149;--none:#8b949e}}'
        . 'body{background:var(--bg);color:var(--fg);font:15px/1.5 system-ui,sans-serif;max-width:960px;margin:0 auto;padding:24px 16px}'
        . 'h1{font-size:20px;margin:0 0 4px}.decision{font-size:28px;font-weight:700;margin:8px 0 20px}'
        . '.ship{color:var(--ship)}.ship-with-notes{color:var(--notes)}.fix-first{color:var(--fix)}.no-verdict-yet{color:var(--none)}'
        . 'table{border-collapse:collapse;width:100%;margin:8px 0 20px}th,td{border-bottom:1px solid var(--line);padding:6px 8px;text-align:left;vertical-align:top}'
        . '.dim{color:var(--dim)}.sev{font-weight:600;white-space:nowrap}.blocker,.major{color:var(--fix)}.minor,.low,.note{color:var(--notes)}.kind{font-size:.8em;border:1px solid currentColor;border-radius:3px;padding:0 .35em;opacity:.75;white-space:nowrap}'
        . implode('', array_map(fn ($name, $blocks) => isset(SEVERITIES[$name]) ? '' : ".sev.$name{color:var(--" . ($blocks ? 'fix' : 'notes') . ')}', array_keys($words['severities']), $words['severities']))
        . 'details{border:1px solid var(--line);border-radius:6px;padding:8px 12px;margin:8px 0}summary{cursor:pointer;font-weight:600}'
        . 'pre{white-space:pre-wrap;overflow-wrap:anywhere}code{font-size:13px}ul{margin:4px 0 12px}'
        . '.shots{display:flex;flex-wrap:wrap;gap:10px;margin:8px 0}figure{margin:0;max-width:300px}figure img{max-width:100%;border:1px solid var(--line);border-radius:6px;display:block}'
        . 'figcaption{font-size:13px;color:var(--dim);margin-top:4px}.when{text-transform:uppercase;font-size:11px;font-weight:700;border:1px solid var(--line);border-radius:4px;padding:0 4px}'
        . '.plain{border-left:4px solid var(--line);padding:4px 12px;margin:0 0 20px;font-size:16px}.top{font-size:13px}'
        . '</style></head><body>'
        . '<p class="top"><a href="../index.html">All runs</a></p><h1>' . e($slug) . '</h1><div class="decision ' . e($class) . '">' . e($decision) . '</div>'
        . ($plain !== '' ? '<div class="plain"><strong>In plain words</strong><br>' . nl2br(e($plain)) . '</div>' : '');

    if ($film !== null) {
        // The journey, as a person can watch it, comes before anything to read.
        $html .= '<video controls preload="metadata" src="video/film.mp4"' . (!empty($film['poster']) ? ' poster="video/poster.jpg"' : '') . ' style="width:100%;border-radius:6px;background:#000"></video>'
            . '<p class="dim">The recorded journey' . (isset($film['result']) ? ', ' . e($film['result']) : '') . '. Waits are cut and marked where they were; the uncut take is in the run\'s video folder.</p>';
    }
    $html .= '<h2>Open findings (' . $openCount . ')</h2>' . ($openCount ? "<table>$head$open</table>" : '<p class="dim">None.</p>');
    $proof = [];
    foreach ($reports as $report) {
        foreach (shots_of($report) as $shot) {
            $proof[] = $shot;
        }
    }
    if ($proof) {
        $html .= '<h2>Proof screenshots (' . count($proof) . ')</h2>' . figures($proof);
    }
    $notDone = '';
    foreach ($reports as $report) {
        foreach ((array) ($report['done'] ?? []) as $d) {
            if ($d['met'] === 'no') {
                $notDone .= '<tr><td>' . e($d['line']) . '</td><td>' . e($d['evidence'] ?? '') . '</td><td>' . e($report['role']) . '</td></tr>';
            }
        }
    }
    if ($notDone !== '') {
        $html .= "<h2>Definition of done: not met</h2><table><tr><th>Line</th><th>Evidence</th><th>From</th></tr>$notDone</table>";
    }
    $accepted = '';
    foreach ($reports as $report) {
        foreach ($report['findings'] as $f) {
            if (!finding_open($f, $words) && empty($f['__repeated']) && empty($f['outside']) && ($f['status'] ?? 'open') !== 'fixed' && ($f['verified']['verdict'] ?? null) !== 'refuted') {
                $accepted .= finding_row($f, $report['role'], $dir);
            }
        }
    }
    if ($accepted !== '') {
        // A project with closing statuses of its own has more ways than "accepted" to decide and not fix.
        $html .= '<h2>' . (count($words['statuses']) > count(STATUSES) ? 'Decided, not fixed' : 'Accepted, not fixed') . "</h2><table>$head$accepted</table>";
    }
    $outside = '';
    foreach ($reports as $report) {
        foreach ($report['findings'] as $f) {
            if (!empty($f['outside']) && empty($f['__repeated'])) {
                $outside .= finding_row($f, $report['role'], $dir);
            }
        }
    }
    $seen = $dir !== '' ? outside_lines($dir) : [];
    if ($outside !== '' || $seen) {
        $html .= '<h2>Outside this task</h2><p class="dim">Seen while working on it, and not part of it. Nothing here changes the decision above; it is for the developer to file or drop.</p>'
            . ($outside !== '' ? "<table>$head$outside</table>" : '')
            . ($seen ? '<ul>' . implode('', array_map(fn ($line) => '<li>' . e($line) . '</li>', $seen)) . '</ul>' : '');
    }
    $refuted = '';
    foreach ($reports as $report) {
        foreach ($report['findings'] as $f) {
            if (($f['verified']['verdict'] ?? null) === 'refuted' && empty($f['__repeated'])) {
                $refuted .= finding_row($f, $report['role'], $dir);
            }
        }
    }
    if ($refuted !== '') {
        $html .= "<h2>Refuted on verification</h2><p class=\"dim\">Kept so that nobody reports them again.</p><table>$head$refuted</table>";
    }

    foreach ($reports as $report) {
        $by = implode(', ', array_filter([$report['tool'] ?? null, $report['model'] ?? null]));
        $html .= '<details><summary>' . e($report['role']) . ': ' . e($report['verdict']) . ($by !== '' ? ' <span class="dim">(' . e($by) . ')</span>' : '') . '</summary>';
        if (!empty($report['summary'])) {
            $html .= '<p>' . e($report['summary']) . '</p>';
        }
        foreach (['checked' => 'Checked', 'not_checked' => 'Not checked'] as $key => $title) {
            if (!empty($report[$key]) && is_array($report[$key])) {
                $html .= "<strong>$title</strong><ul>" . implode('', array_map(fn ($x) => '<li>' . e(is_string($x) ? $x : json_encode($x)) . '</li>', $report[$key])) . '</ul>';
            }
        }
        if (!empty($report['done'])) {
            $html .= '<strong>Definition of done</strong><table><tr><th>Line</th><th>Met</th><th>Evidence</th></tr>' . implode('', array_map(
                fn ($d) => '<tr><td>' . e($d['line']) . '</td><td class="sev ' . ($d['met'] === 'no' ? 'blocker' : '') . '">' . e($d['met']) . '</td><td>' . e($d['evidence'] ?? '') . '</td></tr>',
                $report['done']
            )) . '</table>';
        }
        if ($report['findings']) {
            $html .= "<table>$head" . implode('', array_map(fn ($f) => finding_row($f, $report['role'], $dir), $report['findings'])) . '</table>';
        }
        $html .= '</details>';
    }
    foreach ($notes as $name => $text) {
        $html .= '<details><summary>' . e($name) . '</summary><pre>' . e($text) . '</pre></details>';
    }
    return $html . '<p class="dim">Made by muster report on ' . e(date('Y-m-d H:i T')) . '.</p></body></html>' . "\n";
}

function cmd_report(array $opts): int
{
    $ws = workspace_dir($opts);
    $slug = $opts['_'][0] ?? null;
    if ($slug === null) {
        // No run named: the index of every run, so one address shows them all.
        $count = write_runs_index($ws);
        out("$count run" . ($count === 1 ? '' : 's') . ' with a report page. Index:');
        out(page_address($ws, 'runs/index.html'));
        return 0;
    }
    $dir = find_run($ws, $slug) ?? stop("no run called $slug under runs/. Create it with: muster run $slug", 2);
    $config = read_json("$ws/project/muster.json");
    $words = report_words($config, $badWords);
    if ($badWords) {
        stop("the project's own report words cannot be used:\n  " . implode("\n  ", $badWords), 2);
    }

    $reports = [];
    $bad = 0;
    $run = read_json("$dir/run.json");
    $files = report_files($dir, $run);
    $names = [];
    foreach ($files as $file) {
        $report = json_decode((string) file_get_contents($file), true);
        $problems = report_problems($report, $config);
        $problems = $problems ?: shot_problems($report, $dir);
        foreach ($problems as $problem) {
            fwrite(STDERR, 'muster: ' . substr($file, strlen($ws) + 1) . ": $problem\n");
        }
        if ($problems) {
            $bad++;
        } else {
            $reports[] = $report;
            $names[] = basename($file);
        }
    }
    $reports = mark_repeats($reports, $names);
    if ($bad > 0) {
        fwrite(STDERR, "muster: no report page was written. Fix the report file" . ($bad === 1 ? '' : 's') . " above and run it again.\n");
        return 1;
    }

    $notes = [];
    foreach (glob("$dir/*.md") ?: [] as $file) {
        $notes[basename($file)] = (string) file_get_contents($file);
    }
    $decision = decision($reports, $config);
    $run['report_files'] = array_map('basename', $files);
    $film = is_file("$dir/video/film.mp4") ? ['poster' => is_file("$dir/video/poster.jpg"), 'result' => $run['video']['result'] ?? null] : null;
    // What was found, in words a person who did not do the work can read. Kept until it is said again.
    $plain = $opts['plain'] ?? null;
    if (is_string($plain) && trim($plain) !== '') {
        $run['plain'] = trim($plain);
    }
    write_file("$dir/report.html", report_html(basename($dir), $decision, $reports, $notes, $film, $dir, (string) ($run['plain'] ?? ''), $config));
    foreach (report_conflicts($reports) as $line) {
        out(str_replace('<slug>', (string) $slug, $line));
    }
    $run['decision'] = $decision;
    $run['open_findings'] = count(array_filter(array_merge(...array_map(fn ($r) => array_values($r['findings']), $reports ?: [['findings' => []]])), fn ($f) => finding_open($f, $words)));
    // What is open, by the kind each finding was given: each kind is handled in its own way.
    $byKind = [];
    foreach ($reports as $report) {
        foreach ($report['findings'] as $f) {
            if (isset($f['kind']) && finding_open($f, $words)) {
                $byKind[$f['kind']] = ($byKind[$f['kind']] ?? 0) + 1;
            }
        }
    }
    $run['open_by_kind'] = $byKind;
    $run['reported'] = date('c');
    write_json("$dir/run.json", $run);

    out("Decision: $decision");
    if (!empty($run['rounds'])) {
        out('Rounds:   ' . rounds_words(run_rounds($run)));
    }
    if (($time = budget_words($run)) !== null) {
        out("Time:     $time");
    }
    if (!empty($run['sent_back'])) {
        out('Sent back at the hand-over: ' . count($run['sent_back']));
    }
    if ($byKind) {
        out('Open by kind: ' . implode(', ', array_map(fn ($kind, $n) => "$n $kind", array_keys($byKind), $byKind)));
    }
    foreach ($reports as $report) {
        $by = (string) ($report['by'] ?? $report['role']);
        if (in_array($by, (array) ($run['built_by'] ?? []), true) || in_array($report['role'], (array) ($run['built_by'] ?? []), true)) {
            out("WARN     the {$report['role']} report is by $by, who built this task: it does not count as its review at the gate.");
        }
    }
    write_runs_index($ws);
    out(count($reports) . ' report' . (count($reports) === 1 ? '' : 's') . ' read. Page: ' . substr($dir, strlen($ws) + 1) . '/report.html');
    out(page_address($ws, substr($dir, strlen($ws) + 1) . '/report.html'));
    return 0;
}

/** Change one finding's status in its report file, with who decided and why, then rebuild the page. */
function cmd_finding(array $opts): int
{
    $ws = workspace_dir($opts);
    [$slug, $role, $number, $status] = ($opts['_'] ?? []) + [null, null, null, null];
    if ($slug === null || $role === null || $number === null || $status === null) {
        stop('usage: muster finding <slug> <role or report file> <number> <' . implode('|', STATUSES) . '> [--reason "<why>"] [--by <who>]', 2);
    }
    $isVerdict = in_array($status, FINDING_VERDICTS, true);
    $words = report_words(read_json("$ws/project/muster.json"));
    if ($isVerdict) {
        // The second stage of a review: someone who did not write the finding tries to disprove it.
        if (empty($opts['by'])) {
            stop("a verdict on a finding needs who gave it: --by <the role that verified it>", 2);
        }
        if ($opts['by'] === $role) {
            stop("a finding is verified by a role that did not write it; $role wrote this one. Give it to another role.", 2);
        }
        if (empty($opts['reason'])) {
            stop("a verdict needs what it rests on: --reason \"<file and line, or what was run>\"", 2);
        }
    } elseif (!isset($words['statuses'][$status])) {
        stop("unknown status: $status. A status is one of: " . implode(', ', array_keys($words['statuses'])) . '. A verdict from verification is one of: ' . implode(', ', FINDING_VERDICTS), 2);
    }
    if (!in_array($status, ['open', 'fixed'], true) && !$isVerdict && empty($opts['reason'])) {
        stop("a finding marked $status needs a reason: --reason \"<why it will not be fixed here>\"", 2);
    }
    $dir = find_run($ws, (string) $slug) ?? stop("no run called $slug under runs/", 2);
    // The report is named by its file (with or without .json), or by its role when one file has that role.
    // Two rounds of one reviewer share a role: a role that fits two files is refused, never guessed.
    $files = glob("$dir/reports/*.json") ?: [];
    sort($files);
    $byRole = array_values(array_filter($files, fn ($f) => (json_decode((string) file_get_contents($f), true)['role'] ?? null) === $role));
    $named = array_values(array_filter($files, fn ($f) => basename($f) === $role));
    if (!$named && count($byRole) > 1) {
        stop(count($byRole) . " report files have the role \"$role\": " . implode(', ', array_map('basename', $byRole)) . ". Name the file instead of the role: muster finding $slug " . basename($byRole[0]) . " $number $status", 2);
    }
    foreach ($named ?: ($byRole ?: array_values(array_filter($files, fn ($f) => basename($f, '.json') === $role))) as $file) {
        $report = json_decode((string) file_get_contents($file), true);
        if (!is_array($report)) {
            continue;
        }
        $index = (int) $number - 1;
        if (!isset($report['findings'][$index])) {
            stop("the $role report has " . count($report['findings'] ?? []) . " finding(s); there is no number $number", 2);
        }
        if ($isVerdict) {
            $report['findings'][$index]['verified'] = ['verdict' => $status, 'by' => (string) $opts['by'], 'reason' => (string) $opts['reason'], 'date' => date('Y-m-d')];
            write_json($file, $report);
            out("finding  $role #$number was verified as $status by {$opts['by']}: " . $report['findings'][$index]['title']);
            return cmd_report(['_' => [$slug], 'dir' => $ws]);
        }
        $report['findings'][$index]['status'] = $status;
        $report['findings'][$index]['resolution'] = ['by' => (string) ($opts['by'] ?? 'developer'), 'reason' => (string) ($opts['reason'] ?? ''), 'date' => date('Y-m-d')];
        write_json($file, $report);
        out("finding  $role #$number is now $status: " . $report['findings'][$index]['title']);
        $ordered = report_files($dir, read_json("$dir/run.json"));
        foreach (array_slice($ordered, (int) array_search($file, $ordered, true) + 1) as $later) {
            $copies = array_map('Muster\finding_key', (array) (json_decode((string) file_get_contents($later), true)['findings'] ?? []));
            if (($at = array_search(finding_key($report['findings'][$index]), $copies, true)) !== false) {
                $speaks = [basename($later), $at + 1];
            }
        }
        if (isset($speaks)) {
            out("          A later report repeats this finding, and {$speaks[0]} speaks for it: this copy no longer counts. Change it there: muster finding $slug " . basename($speaks[0], '.json') . " {$speaks[1]} $status --reason \"<why>\"");
        }
        return cmd_report(['_' => [$slug], 'dir' => $ws]);
    }
    stop("no report file or role called \"$role\" in " . substr($dir, strlen($ws) + 1) . '/reports/', 2);
}

/**
 * Start or stop the project's own test environment for a run. Muster does not know how a project's site
 * is started: the project says so in project/muster.json ("env": {"up": "...", "down": "..."}).
 */
function cmd_env(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $action = $opts['_'][0] ?? stop('usage: muster env up|down|wp|login|reset|logs <slug>, muster env list, muster env doctor', 2);
    $custom = isset($config['env']['up']) || isset($config['env']['down']);
    if (!$custom && ($config['env']['stack'] ?? null) === 'node') {
        return cmd_env_node($ws, $config, (string) $action, $opts);
    }
    if (!$custom && isset($config['env']['stack'])) {
        return cmd_env_builtin($ws, $config, $action, $opts);
    }
    $slug = $opts['_'][1] ?? stop("which run? muster env $action <slug>", 2);
    if (!in_array($action, ['up', 'down'], true)) {
        stop("unknown action: env $action. This project " . ($custom ? 'uses its own up and down commands, so only those two exist' : 'has no "env" in project/muster.json') . '.', 2);
    }
    $dir = find_run($ws, (string) $slug) ?? stop("no run called $slug under runs/. Create it with: muster run $slug", 2);
    $command = $config['env'][$action] ?? null;
    if (empty($command)) {
        fwrite(STDERR, "muster: no test environment is configured in project/muster.json (\"env\": a \"stack\" for the built-in one, or the project's own \"up\" and \"down\" commands).\n"
            . "A check that needs a running site cannot be run: report it as not tested, and say so.\n");
        return 1;
    }
    $tmp = "$dir/env.$action.tmp";
    $env = array_merge(getenv(), ['MUSTER_RUN' => $dir, 'MUSTER_SLUG' => basename($dir), 'MUSTER_WORKSPACE' => $ws]);
    $code = run_logged((string) $command, $ws, $tmp, (int) ($config['env']['timeout'] ?? 900), false, $env);
    $output = (string) @file_get_contents($tmp);
    @unlink($tmp);
    file_put_contents("$dir/env.log", '$ ' . $command . "\n" . $output, FILE_APPEND);
    $lines = array_values(array_filter(array_map('trim', explode("\n", $output)), fn ($l) => $l !== ''));
    $last = $lines ? end($lines) : '';
    $run = read_json("$dir/run.json");
    if ($code !== 0) {
        out("FAIL  env $action (exit $code). Log: " . substr($dir, strlen($ws) + 1) . '/env.log');
        out('      ' . implode("\n      ", array_slice($lines, -10)));
        return 1;
    }
    if ($action === 'up') {
        $run['env'] = ['address' => $last, 'started' => date('c')];
        out($last);
    } else {
        unset($run['env']);
        out('Environment stopped.');
    }
    write_json("$dir/run.json", $run);
    return 0;
}
