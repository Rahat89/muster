<?php
/**
 * The pattern log and skill use (milestone 4).
 *
 * A session cannot remember what it did last week, so repeated work is written to a file. When the same
 * pattern has been logged often enough, Muster says a skill can be made from it. The developer decides:
 * a draft is written only on their command, and it reaches the coding tools only after they edit it.
 */
declare(strict_types=1);

namespace Muster;

function read_jsonl(string $file): array
{
    $rows = [];
    foreach (explode("\n", (string) @file_get_contents($file)) as $line) {
        $row = json_decode($line, true);
        if (is_array($row)) {
            $rows[] = $row;
        }
    }
    return $rows;
}

function append_jsonl(string $file, array $row): void
{
    if (!is_dir(dirname($file))) {
        mkdir(dirname($file), 0777, true);
    }
    file_put_contents($file, json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND);
}

/** Every skill by name, with where it comes from and whether it is handed to the coding tools. */
function all_skills(string $ws): array
{
    $config = read_json("$ws/project/muster.json");
    $off = (array) ($config['skills_off'] ?? []);
    $skills = [];
    foreach (['core' => core_dir() . '/skills', 'project' => "$ws/project/skills"] as $source => $root) {
        foreach (is_dir($root) ? scandir($root) : [] as $name) {
            if ($name[0] === '.' || !is_file("$root/$name/SKILL.md")) {
                continue;
            }
            $head = (string) file_get_contents("$root/$name/SKILL.md", false, null, 0, 600);
            $skills[$name] = ['dir' => "$root/$name", 'source' => $source, 'off' => in_array($name, $off, true),
                'draft' => (bool) preg_match('/^description:\s*DRAFT\b/m', $head)];
        }
    }
    ksort($skills);
    return $skills;
}

/**
 * What a project adds to a skill without replacing it: project/skills/<name>.add.md. It is appended to the
 * skill when the skill is written for the tools, so the core's copy keeps receiving the core's changes.
 * Returns name => the addendum's text, for every addendum file, also one whose skill does not exist.
 */
function skill_addenda(string $ws): array
{
    $addenda = [];
    foreach (glob("$ws/project/skills/*.add.md") ?: [] as $file) {
        $text = trim((string) file_get_contents($file));
        if ($text !== '') {
            $addenda[basename($file, '.add.md')] = $text;
        }
    }
    ksort($addenda);
    return $addenda;
}

/** A skill's SKILL.md with the project's addendum after it. */
function with_addendum(string $skill, string $name, string $addendum): string
{
    return rtrim($skill) . "\n\n## In this project\n\nThis part is the project's own (`project/skills/$name.add.md`). It is how this project does the steps above:\nwhere it and the text above differ, this part wins.\n\n" . $addendum . "\n";
}

/**
 * Corrections the developer gave more than once that no check holds yet. A line in a rules file can be
 * read and skipped; a test or a gate cannot. Returns key => how many times it was given.
 */
function open_corrections(string $ws, array $config): array
{
    $threshold = max(1, (int) ($config['correction_threshold'] ?? 2));
    $guards = read_json("$ws/project/patterns-guards.json");
    $dismissed = read_json("$ws/project/patterns-dismissed.json");
    $counts = [];
    foreach (read_jsonl("$ws/project/patterns.jsonl") as $entry) {
        if (($entry['kind'] ?? null) === 'correction') {
            $counts[$entry['key']] = ($counts[$entry['key']] ?? 0) + 1;
        }
    }
    return array_filter($counts, fn ($n, $key) => $n >= $threshold && !isset($guards[$key]) && !isset($dismissed[$key]), ARRAY_FILTER_USE_BOTH);
}

function cmd_pattern(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $args = $opts['_'] ?? [];
    $action = $args[0] ?? 'list';
    $file = "$ws/project/patterns.jsonl";
    $dismissedFile = "$ws/project/patterns-dismissed.json";
    $threshold = max(1, (int) ($config['pattern_threshold'] ?? 3));
    $entries = read_jsonl($file);
    $dismissed = read_json($dismissedFile);
    $guardsFile = "$ws/project/patterns-guards.json";
    $guards = read_json($guardsFile);
    $correctionThreshold = max(1, (int) ($config['correction_threshold'] ?? 2));
    $skills = all_skills($ws);
    $byKey = [];
    foreach ($entries as $entry) {
        $byKey[$entry['key']][] = $entry;
    }
    $checkKey = function (?string $key): string {
        if ($key === null || !preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $key)) {
            stop('a pattern key is lower-case words and dashes, for example bump-plugin-version; got ' . json_encode($key), 2);
        }
        return $key;
    };
    // By reference: `add` appends to $byKey before it asks.
    $isCorrection = function (string $key) use (&$byKey): bool {
        return in_array('correction', array_column($byKey[$key] ?? [], 'kind'), true);
    };
    $needs = fn (string $key): int => $isCorrection($key) ? $correctionThreshold : $threshold;
    $open = function (string $key) use (&$byKey, $needs, $skills, $dismissed, $guards): bool {
        return count($byKey[$key] ?? []) >= $needs($key) && !isset($skills[$key]) && !isset($dismissed[$key]) && !isset($guards[$key]);
    };

    if ($action === 'add') {
        $key = $checkKey($args[1] ?? null);
        $what = trim((string) ($args[2] ?? ''));
        if ($what === '') {
            stop('say what was done, in a sentence: muster pattern add ' . $key . ' "<what was done this time>"', 2);
        }
        $entry = ['date' => date('Y-m-d'), 'key' => $key, 'what' => $what];
        if (isset($opts['kind'])) {
            if (!in_array($opts['kind'], ['procedure', 'defect', 'correction'], true)) {
                stop('a pattern\'s kind is procedure (the default: something done again and again), defect (the same kind of bug again) or correction (the developer corrected the same thing again)', 2);
            }
            $entry['kind'] = $opts['kind'];
        }
        if (isset($opts['repo'])) {
            $repo = is_array($opts['repo']) ? end($opts['repo']) : $opts['repo'];
            if (repo_entry($config, (string) $repo) === null) {
                stop("$repo is not a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
            }
            $entry['repo'] = $repo;
        }
        if (isset($opts['run'])) {
            $entry['run'] = (string) $opts['run'];
        }
        append_jsonl($file, $entry);
        $byKey[$key][] = $entry;
        $count = count($byKey[$key]);
        out("logged   $key: $count of " . $needs($key));
        if ($isCorrection($key) && $open($key)) {
            out("The developer has now corrected this $count times. Make it a check, not another rule in a file: write a test or a gate that fails when it happens again, see it fail, then record it: muster pattern check $key --guard \"<the test or gate>\" --failing \"<the line seen failing>\". Until then the gate is closed.");
        } elseif ($open($key)) {
            out(($entry['kind'] ?? null) === 'defect'
                ? "This kind of defect has now been found $count times. Stop fixing instances: propose a guard for the class. muster pattern suggest"
                : "This has now been done $count times. A skill can be suggested from it: muster pattern suggest");
        }
        return 0;
    }

    if ($action === 'list') {
        if (!$byKey) {
            out('No patterns logged yet. Log one with: muster pattern add <key> "<what was done>"');
        }
        ksort($byKey);
        foreach ($byKey as $key => $rows) {
            $state = isset($guards[$key]) ? 'guarded by ' . $guards[$key]['guard'] : (isset($skills[$key]) ? 'has a skill' : (isset($dismissed[$key]) ? 'dismissed: ' . $dismissed[$key]['reason'] : ($open($key) ? ($isCorrection($key) ? 'needs a check' : 'a skill can be suggested') : '')));
            out(sprintf('%-30s %3d  last %s  %s', $key, count($rows), end($rows)['date'], $state));
        }
        return 0;
    }

    if ($action === 'suggest') {
        $found = 0;
        foreach ($byKey as $key => $rows) {
            if (!$open($key)) {
                continue;
            }
            $found++;
            out("$key: done " . count($rows) . ' times');
            foreach ($rows as $row) {
                out('  ' . $row['date'] . (isset($row['repo']) ? "  {$row['repo']}" : '') . '  ' . $row['what']);
            }
            if ($isCorrection($key)) {
                out('  The developer corrected the same thing again. A rule in a file can be read and skipped: write a test or a gate');
                out("  that fails when it happens again, see it fail, and record it: muster pattern check $key --guard \"<the test or gate>\" --failing \"<the line seen failing>\"");
            } elseif (in_array('defect', array_column($rows, 'kind'), true)) {
                out('  The same kind of defect keeps returning. Read the codebase for the whole class, count the instances nobody filed,');
                out("  and propose a guard task (a shared helper, a lint rule or a test that makes the class impossible or loud): muster run guard-$key");
            } else {
                out("  Draft a skill:  muster pattern skill $key");
            }
            out("  Or drop it:     muster pattern dismiss $key --reason \"<why this is not a skill>\"");
        }
        if ($found === 0) {
            out("Nothing to suggest. A skill is suggested when the same pattern has been logged $threshold times.");
        }
        return 0;
    }

    if ($action === 'skill') {
        $key = $checkKey($args[1] ?? null);
        $rows = $byKey[$key] ?? [];
        if (isset($skills[$key])) {
            stop("a skill called $key already exists (" . $skills[$key]['source'] . '). It is not overwritten.');
        }
        if (count($rows) < $threshold) {
            stop("$key has been logged " . count($rows) . " time(s); a skill is drafted from $threshold. Log it each time it is done.", 2);
        }
        $title = ucfirst(str_replace('-', ' ', $key));
        $done = implode("\n", array_map(fn ($r) => '- ' . $r['date'] . (isset($r['repo']) ? " ({$r['repo']})" : '') . ': ' . $r['what'], $rows));
        $draft = "---\nname: $key\ndescription: DRAFT. Say in one sentence what this skill does and when to use it, then remove the word DRAFT.\n---\n\n"
            . "# $title\n\n"
            . 'DRAFT, written from the pattern log on ' . date('Y-m-d') . ". Edit this into the steps to follow. While the description starts\n"
            . "with DRAFT, `muster update` does not hand this skill to the coding tools.\n\n"
            . "## What was done each time\n\n$done\n\n"
            . "## Steps\n\n1. <The steps that were the same each time, as commands and checks, not as a story.>\n\n"
            . "## What differs each time\n\n<What has to be decided or looked up on each run, and where to look.>\n\n"
            . "## How to check it worked\n\n<The command or the check that proves it.>\n";
        write_file("$ws/project/skills/$key/SKILL.md", $draft);
        out("draft    project/skills/$key/SKILL.md");
        out('Edit it, take DRAFT out of its description, then run `muster update` so the coding tools get it.');
        return 0;
    }

    if ($action === 'check') {
        $key = $checkKey($args[1] ?? null);
        if (!isset($byKey[$key])) {
            stop("no pattern called $key is logged. See: muster pattern list", 2);
        }
        if (empty($opts['guard'])) {
            stop('name the check that now holds this: --guard "<the test file and case, or the gate>"', 2);
        }
        if (empty($opts['failing'])) {
            stop('a check counts once it was seen failing on the thing it guards: --failing "<the failing line>"', 2);
        }
        $guards[$key] = ['guard' => (string) $opts['guard'], 'failing' => (string) $opts['failing'], 'date' => date('Y-m-d')];
        write_json($guardsFile, $guards);
        out("guarded  $key by {$opts['guard']}");
        return 0;
    }

    if ($action === 'dismiss') {
        $key = $checkKey($args[1] ?? null);
        if (empty($opts['reason'])) {
            stop('dismissing a pattern needs a reason, so nobody suggests it again without knowing why: --reason "<why>"', 2);
        }
        $dismissed[$key] = ['reason' => (string) $opts['reason'], 'date' => date('Y-m-d')];
        write_json($dismissedFile, $dismissed);
        out("dismissed  $key: {$opts['reason']}");
        return 0;
    }

    stop("unknown action: pattern $action. Use add, list, suggest, skill, check or dismiss.", 2);
}

function cmd_skill(array $opts): int
{
    $ws = workspace_dir($opts);
    $args = $opts['_'] ?? [];
    $action = $args[0] ?? 'list';
    $file = "$ws/project/skill-use.jsonl";
    $skills = all_skills($ws);

    if ($action === 'used') {
        $name = (string) ($args[1] ?? '');
        if (!isset($skills[$name])) {
            stop('no skill called ' . json_encode($name) . '. Known skills: ' . implode(', ', array_keys($skills)), 2);
        }
        append_jsonl($file, ['date' => date('Y-m-d'), 'skill' => $name]);
        out("noted    $name");
        return 0;
    }

    if ($action === 'list') {
        $uses = [];
        foreach (read_jsonl($file) as $row) {
            $uses[$row['skill']][] = $row['date'];
        }
        $addenda = skill_addenda($ws);
        foreach ($skills as $name => $skill) {
            $dates = $uses[$name] ?? [];
            $note = ($dates ? 'last used ' . end($dates) : 'never used') . ($skill['off'] ? ', switched off' : '') . ($skill['draft'] ? ', draft' : '');
            $source = $skill['source'] . (isset($addenda[$name]) ? ' + project addendum (' . (substr_count($addenda[$name], "\n") + 1) . ' lines)' : '');
            out(sprintf('%-28s %-8s %4d  %s', $name, $source, count($dates), $note));
        }
        out('');
        out('Every skill\'s description is read by the coding tool in every session. One that is never used can be switched off');
        out('for this project by adding its name to "skills_off" in project/muster.json, then running `muster update`.');
        out('To add this project\'s own steps to a core skill, write them in project/skills/<name>.add.md: the core skill keeps updating.');
        return 0;
    }

    if ($action === 'compared') {
        $name = (string) ($args[1] ?? '');
        $mark = ($skills[$name]['source'] ?? null) === 'project' ? core_skill_mark($name) : null;
        if ($mark === null) {
            stop(json_encode($name) . ' is not a project skill that replaces a core skill. See: muster skill list', 2);
        }
        $lock = read_json("$ws/muster.lock");
        $lock['overrides'][$name] = $mark;
        write_json("$ws/muster.lock", $lock);
        out("compared project/skills/$name against the core's copy as it is now");
        return 0;
    }

    stop("unknown action: skill $action. Use used, list or compared.", 2);
}
