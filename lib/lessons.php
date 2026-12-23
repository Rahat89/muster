<?php
/**
 * Learning from the work, in the workspace and not in one tool's head:
 *   session close   one row per finished run in lessons/numbers.md, counted from the run folder, good runs too
 *   lesson          a lesson file when something went wrong, and the reading that turns lessons into rules
 *   memory review   a coding tool's own memory for this workspace, read beside the rules that cover it
 * A rule made at a reading names its lesson, and the tasks after it say whether it helped (`muster rule
 * confirm`): a rule that did not is retired, so the rules do not only grow.
 */
declare(strict_types=1);

namespace Muster;

const NUMBERS_HEAD = "# One row per session\n\nWritten by `muster session close`, counted from the run folder, never from memory. Good runs are here too.\n\n| Date | Run | Size, budget | Time | Review rounds | Fix passes | Bugs (blocker/major/minor/low) | Outside | Full checks | Questions | Sent back |\n|---|---|---|---|---|---|---|---|---|---|---|\n";
const READ_HEAD = "# Lessons: read up to here\n\nWhich lessons were read with the developer and what each reading changed. A lesson file not named here is new.\nA lesson changes no rule on its own: the developer reads it and decides.\n\n| Date | Lessons read | What changed | Rules |\n|---|---|---|---|\n";

/** The figures of one run, counted from its folder. */
function run_numbers(string $ws, string $dir, array $run): array
{
    $bugs = ['blocker' => 0, 'major' => 0, 'minor' => 0, 'low' => 0];
    // A finding that a later round's file repeats is one bug: its last copy is the one counted.
    $found = [];
    foreach (report_files($dir, $run) as $file) {
        foreach ((array) (json_decode((string) file_get_contents($file), true)['findings'] ?? []) as $n => $finding) {
            if (is_array($finding)) {
                $found[isset($finding['title']) ? finding_key($finding) : "$file#$n"] = $finding;
            }
        }
    }
    foreach ($found as $finding) {
        $severity = $finding['severity'] ?? '';
        if (isset($bugs[$severity]) && empty($finding['outside']) && ($finding['verified']['verdict'] ?? null) !== 'refuted') {
            $bugs[$severity]++;
        }
    }
    $start = strtotime((string) ($run['started'] ?? '')) ?: 0;
    $full = 0;
    foreach ((array) ($run['repos'] ?? []) as $repo) {
        foreach (check_records($ws, (string) $repo) as $record) {
            $full += ($record['level'] ?? '') === 'full' && $start > 0 && (strtotime((string) ($record['started'] ?? '')) ?: 0) >= $start ? 1 : 0;
        }
    }
    return ['rounds' => run_rounds($run), 'minutes' => run_minutes($run), 'budget' => $run['budget'] ?? null, 'bugs' => $bugs, 'outside' => count(outside_lines($dir)),
        'full' => $full, 'questions' => (int) ($run['asked'] ?? count((array) ($run['waiting'] ?? []))), 'sent_back' => count((array) ($run['sent_back'] ?? []))];
}

/** Why a run asks for a lesson: past its budget, more than three review rounds, sent back at the hand-over. */
function lesson_triggers(array $n): array
{
    $why = [];
    if ($n['budget'] !== null && $n['minutes'] !== null && $n['minutes'] > $n['budget']) {
        $why[] = "past its budget ({$n['minutes']} of {$n['budget']} min)";
    }
    if ($n['rounds']['review'] > 3) {
        $why[] = "{$n['rounds']['review']} review rounds";
    }
    if ($n['sent_back'] > 0) {
        $why[] = "{$n['sent_back']} build(s) sent back at the hand-over";
    }
    return $why;
}

function cmd_session(array $opts): int
{
    $ws = workspace_dir($opts);
    [$action, $slug] = ($opts['_'] ?? []) + [null, null];
    if ($action !== 'close' || $slug === null) {
        stop('usage: muster session close <slug>', 2);
    }
    $dir = find_run($ws, (string) $slug) ?? stop("no run called $slug under runs/", 2);
    $run = read_json("$dir/run.json");
    $n = run_numbers($ws, $dir, $run);
    $name = (string) ($run['slug'] ?? basename($dir));
    $file = "$ws/lessons/numbers.md";
    if (empty($run['session_closed'])) {
        if (!is_file($file)) {
            write_file($file, NUMBERS_HEAD);
        }
        $row = sprintf('| %s | %s | %s | %s | %d | %d | %s | %d | %d | %d | %d |', date('Y-m-d'), $name, ($run['size'] ?? 'standard') . ($n['budget'] !== null ? ", {$n['budget']} min" : ''),
            $n['minutes'] === null ? 'not timed' : "{$n['minutes']} min", $n['rounds']['review'], $n['rounds']['fix'], implode('/', $n['bugs']), $n['outside'], $n['full'], $n['questions'], $n['sent_back']);
        file_put_contents($file, $row . "\n", FILE_APPEND);
        $run['session_closed'] = date('c');
        $run['finished'] ??= date('c');
        write_json("$dir/run.json", $run);
        out("row      lessons/numbers.md: $row");
    } else {
        out("exists   lessons/numbers.md already has the row of $name");
    }
    $why = lesson_triggers($n);
    if ($why) {
        out('A lesson is due for this run: ' . implode(', ', $why) . ". Write it while it is fresh: muster lesson add $name \"<what it was, in a few words>\"");
    }
    if ($n['outside'] > 0) {
        out("It saw {$n['outside']} thing(s) outside its edge: muster backlog import $name");
    }
    out("What it still has on this machine: muster started list $name");
    return 0;
}

/** Lesson files of the workspace, relative to it. */
function lesson_files(string $ws): array
{
    $files = array_map(fn ($file) => substr($file, strlen($ws) + 1), glob("$ws/lessons/*/*.md") ?: []);
    sort($files);
    return $files;
}

function cmd_lesson(array $opts): int
{
    $ws = workspace_dir($opts);
    $args = $opts['_'] ?? [];
    $action = $args[0] ?? 'list';
    $readFile = "$ws/lessons/read-up-to.md";
    $read = (string) @file_get_contents($readFile);

    if ($action === 'add') {
        $slug = (string) ($args[1] ?? stop('usage: muster lesson add <slug> "<what it was, in a few words>"', 2));
        $title = trim((string) ($args[2] ?? stop('what was it? muster lesson add <slug> "<a few words>"', 2)));
        $dir = find_run($ws, $slug) ?? stop("no run called $slug under runs/", 2);
        $run = read_json("$dir/run.json");
        $n = run_numbers($ws, $dir, $run);
        $name = (string) ($run['slug'] ?? basename($dir));
        $rel = "lessons/$name/" . date('Y-m-d') . '-' . trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($title)), '-') . '.md';
        if (is_file("$ws/$rel")) {
            out("exists   $rel");
            return 0;
        }
        write_file("$ws/$rel", "# $title\n\nRun: $name, " . date('Y-m-d') . ".\n\n## What happened, counted\n\n"
            . '- ' . ($n['minutes'] === null ? 'not timed' : "{$n['minutes']} min" . ($n['budget'] !== null ? " of a {$n['budget']} min budget" : '')) . "\n"
            . "- {$n['rounds']['review']} review rounds, {$n['rounds']['fix']} fix passes, {$n['sent_back']} build(s) sent back at the hand-over\n"
            . '- bugs: ' . implode(', ', array_map(fn ($k, $v) => "$v $k", array_keys($n['bugs']), $n['bugs'])) . "; {$n['outside']} thing(s) seen outside the edge\n"
            . "- {$n['full']} full checks, {$n['questions']} questions put to the developer\n\n"
            . "## Why the rounds found things\n\n<!-- For each finding: the step that should have caught it (the brief, the build, the hand-over). -->\n\n"
            . "## What would have prevented it\n\n<!-- Strongest first. One line each. A rule is proposed here and decided at a reading with the developer. -->\n");
        out("added    $rel");
        out('Fill it from the run folder, not from memory. It changes no rule on its own: the developer reads it (muster lesson list --unread).');
        return 0;
    }
    if ($action === 'read') {
        $files = array_slice($args, 1);
        if (!$files) {
            stop('usage: muster lesson read <lesson file>... --changed "<what changed, or nothing>" [--rule <id>]...', 2);
        }
        foreach ($files as $rel) {
            if (!is_file("$ws/$rel") || !str_starts_with((string) $rel, 'lessons/')) {
                stop("$rel is not a lesson file of this workspace. See: muster lesson list", 2);
            }
        }
        if (!isset($opts['changed']) || trim((string) $opts['changed']) === '') {
            stop('a reading says what it changed: --changed "<what>", and "nothing" is an answer', 2);
        }
        $rules = all_rules($ws);
        $ids = array_map('strval', (array) ($opts['rule'] ?? []));
        foreach ($ids as $id) {
            $at = array_search($id, array_column($rules, 'id'), true);
            if ($at === false) {
                stop("no rule called $id. Record it first: muster rule add", 2);
            }
            $rules[$at]['lesson'] = implode(', ', $files);
        }
        if ($ids) {
            write_json("$ws/" . RULES_FILE, ['rules' => $rules]);
        }
        if (!is_file($readFile)) {
            write_file($readFile, READ_HEAD);
        }
        file_put_contents($readFile, '| ' . date('Y-m-d') . ' | ' . implode(', ', array_map(fn ($rel) => "`$rel`", $files)) . ' | ' . str_replace('|', '/', trim((string) $opts['changed'])) . ' | ' . ($ids ? implode(', ', $ids) : 'none') . " |\n", FILE_APPEND);
        out('read     ' . count($files) . ' lesson(s): ' . trim((string) $opts['changed']) . ($ids ? ' (' . implode(', ', $ids) . ')' : ''));
        out($ids ? 'The next task of that kind says whether it helped: muster rule confirm <id> --task <slug> yes|no' : 'No rule was made. That is a valid reading.');
        return 0;
    }
    if ($action !== 'list') {
        stop('usage: muster lesson add|list|read', 2);
    }
    $shown = array_filter(lesson_files($ws), fn ($rel) => empty($opts['unread']) || !str_contains($read, $rel));
    foreach ($shown as $rel) {
        out($rel . (str_contains($read, $rel) ? '' : '  (not read yet)'));
    }
    out($shown ? (!empty($opts['unread']) ? 'Read these with the developer, then: muster lesson read <file>... --changed "<what changed, or nothing>" [--rule <id>]' : count($shown) . ' lesson(s).')
        : (!empty($opts['unread']) ? 'Every lesson has been read.' : 'No lessons yet. One is written when a run went past its budget or took more than three review rounds: muster session close <slug> says so.'));
    return 0;
}

/** Where Claude Code keeps its own memory for a workspace folder. */
function claude_memory_dir(string $ws): string
{
    $home = getenv('CLAUDE_CONFIG_DIR') ?: ((getenv('HOME') ?: '') . '/.claude');
    return rtrim((string) $home, '/') . '/projects/' . preg_replace('/[^A-Za-z0-9]/', '-', $ws) . '/memory';
}

/** The entries of that memory: [name, description, type, text]. */
function claude_memories(string $ws): array
{
    $entries = [];
    foreach (glob(claude_memory_dir($ws) . '/*.md') ?: [] as $file) {
        if (basename($file) === 'MEMORY.md') {
            continue;
        }
        $text = (string) file_get_contents($file);
        $front = preg_match('/^---\n(.*?)\n---\n(.*)$/s', $text, $m) ? $m[1] : '';
        $entries[] = ['name' => basename($file, '.md'), 'description' => preg_match('/^description:\s*(.+)$/m', $front, $d) ? trim($d[1]) : '',
            'type' => preg_match('/^\s*type:\s*(\w+)/m', $front, $t) ? $t[1] : '', 'text' => trim($m[2] ?? $text)];
    }
    return $entries;
}

function cmd_memory(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    if (($opts['_'][0] ?? 'review') !== 'review') {
        stop('usage: muster memory review [--tool claude]', 2);
    }
    $tool = (string) (((array) ($opts['tool'] ?? ['claude']))[0]);
    if ((TOOL_ALIASES[$tool] ?? $tool) !== 'claude') {
        out("Muster can read only Claude Code's own memory (--tool claude). Where $tool keeps one, look through it by hand for rules about this project, and record each with: muster rule add");
        return 0;
    }
    $entries = claude_memories($ws);
    if (!$entries) {
        out('Claude Code holds no memory for this workspace (' . claude_memory_dir($ws) . ').');
        return 0;
    }
    $rules = array_values(array_filter(all_rules($ws), fn ($rule) => empty($rule['retired'])));
    $stem = fn (string $text): array => array_values(array_unique(array_map(fn ($word) => substr($word, 0, 6), rule_words($text))));
    $counts = ['COVERED' => 0, 'NO RULE' => 0, 'PERSONAL' => 0];
    foreach ($entries as $entry) {
        if ($entry['type'] === 'user') {
            $counts['PERSONAL']++;
            out(sprintf('%-9s %-34s %s', 'PERSONAL', $entry['name'], $entry['description']));
            continue;
        }
        $mine = $stem($entry['description'] . ' ' . $entry['text']);
        $best = null;
        foreach ($rules as $rule) {
            $theirs = $stem($rule['text']);
            $share = count(array_intersect($mine, $theirs)) / max(1, count($theirs));
            if ($share >= 0.6 && ($best === null || $share > $best[1])) {
                $best = [$rule, $share];
            }
        }
        $state = $best !== null ? 'COVERED' : 'NO RULE';
        $counts[$state]++;
        out(sprintf('%-9s %-34s %s', $state, $entry['name'], $best !== null ? "by {$best[0]['id']}: {$best[0]['text']}" : $entry['description']));
    }
    out('');
    out("{$counts['COVERED']} covered by a rule, {$counts['NO RULE']} with no rule, {$counts['PERSONAL']} personal. Nothing was changed.");
    out('COVERED: the rule is the one every tool and role reads; the memory entry can go (delete it in your coding tool).');
    out('NO RULE: if it is about how this project works, record it where every tool reads it: muster rule add "<the rule>" --for all|role:<name>|skill:<name>|repo:<name> --source "developer, <date>". Then the memory entry can go.');
    out('PERSONAL: about you, not the project. It belongs in the tool\'s memory.');
    out('The words are matched, not the meaning: read a COVERED line before you drop its entry.');
    return 0;
}
