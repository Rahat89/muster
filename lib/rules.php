<?php
/**
 * The project's rules: one home for a correction. A rule is one dated, sourced sentence in
 * project/rules.json, and it says who it is for: every session, a role, a skill, or the roles of a repo.
 * It is written only into what that reader loads: the role's file, the skill, or the Muster block of the
 * instruction file. So a rule for the reviewer costs the builder nothing, and a rule lives in one place
 * instead of in the instruction file, the rules file, five role notes and one tool's own memory at once.
 *
 * A rule can be retired, with the reason kept. `muster rule check` reads the set as a whole: what each
 * reader has to read, two rules that say nearly the same, a path that is gone, a rule that is also written
 * out by hand somewhere else.
 */
declare(strict_types=1);

namespace Muster;

const RULES_FILE = 'project/rules.json';
/** Words of rules one reader takes in before it is told so. A project sets its own under "rules" > "max_words". */
const RULES_MAX_WORDS = 400;

/** Every rule of the project, retired ones included. */
function all_rules(string $ws): array
{
    return array_values((array) (read_json("$ws/" . RULES_FILE)['rules'] ?? []));
}

/** The rules in force for one reader: 'all', "role:<name>", "skill:<name>". A role also reads its kind's and its repo's. */
function rules_for(array $rules, string $reader, array $config = []): array
{
    $wanted = [$reader];
    if (str_starts_with($reader, 'role:')) {
        $role = $config['roles'][substr($reader, 5)] ?? [];
        if (isset($role['role'])) {
            $wanted[] = "role:{$role['role']}";
        }
        if (isset($role['repo'])) {
            $wanted[] = "repo:{$role['repo']}";
        }
    }
    return array_values(array_filter($rules, fn ($rule) => empty($rule['retired']) && array_intersect((array) ($rule['for'] ?? []), $wanted)));
}

/** The rules as lines for a file a reader loads. */
function rule_lines(array $rules): string
{
    return implode("\n", array_map(fn ($rule) => "- {$rule['id']}: {$rule['text']} ({$rule['source']})", $rules));
}

/** One scope as written by the developer, checked against what exists: "all", "role:x", "skill:x", "repo:x". */
function rule_scope(string $ws, array $config, string $given): string
{
    $roles = array_merge(array_keys((array) ($config['roles'] ?? [])), known_roles());
    $skills = array_keys(skill_sources($ws));
    $repos = array_column($config['repos'] ?? [], 'name');
    $have = ['role' => $roles, 'skill' => $skills, 'repo' => $repos];
    if ($given === 'all') {
        return 'all';
    }
    if (preg_match('/^(role|skill|repo):(.+)$/', $given, $m)) {
        if (!in_array($m[2], $have[$m[1]], true)) {
            stop("there is no {$m[1]} called {$m[2]} here. " . ucfirst($m[1]) . 's: ' . implode(', ', array_unique($have[$m[1]])), 2);
        }
        return $given;
    }
    // A bare name is taken when one kind of thing has it.
    $fits = array_keys(array_filter($have, fn ($names) => in_array($given, $names, true)));
    if (count($fits) === 1) {
        return "{$fits[0]}:$given";
    }
    stop($fits ? "\"$given\" is the name of a " . implode(' and a ', $fits) . ': say which, as ' . implode(' or ', array_map(fn ($kind) => "$kind:$given", $fits))
        : "--for takes all, role:<name>, skill:<name> or repo:<name>. \"$given\" is none of the roles (" . implode(', ', array_unique($roles)) . '), skills or repos of this workspace.', 2);
}

function rule_words(string $text): array
{
    return array_values(array_unique(array_filter(preg_split('/[^a-z0-9]+/', strtolower($text)) ?: [], fn ($word) => strlen($word) > 3)));
}

/** What is wrong with the rule set as a whole, as lines. */
function rule_problems(string $ws, array $config): array
{
    $rules = array_values(array_filter(all_rules($ws), fn ($rule) => empty($rule['retired'])));
    $problems = [];
    $limit = max(1, (int) ($config['rules']['max_words'] ?? RULES_MAX_WORDS));
    $readers = ['every session' => rules_for($rules, 'all')];
    foreach (array_keys((array) ($config['roles'] ?? [])) as $name) {
        $readers["the role $name"] = array_merge($readers['every session'], rules_for($rules, "role:$name", $config));
    }
    foreach (array_unique(array_merge(...array_map(fn ($rule) => array_filter((array) $rule['for'], fn ($scope) => str_starts_with($scope, 'skill:')), $rules ?: [['for' => []]]))) as $scope) {
        $readers['the skill ' . substr($scope, 6)] = rules_for($rules, $scope);
    }
    foreach ($readers as $who => $own) {
        $words = str_word_count(implode(' ', array_column($own, 'text')));
        if ($words > $limit) {
            $problems[] = "$who reads $words words of rules, past the limit of $limit: retire or merge some (muster rule list --for ...), or give a rule to the one role or skill it is for";
        }
    }
    foreach ($rules as $rule) {
        // The tasks after a rule say whether it helped. One that did not, twice, is text every reader pays for.
        $said = (array) ($rule['confirmed'] ?? []);
        $no = count(array_filter($said, fn ($one) => empty($one['held'])));
        if ($no >= 2 && $no === count($said)) {
            $problems[] = "{$rule['id']} was not confirmed by $no later tasks: retire it or write it again (muster rule retire {$rule['id']} --reason \"it did not help\")";
        }
    }
    foreach ($rules as $i => $a) {
        foreach (array_slice($rules, $i + 1) as $b) {
            $wa = rule_words($a['text']);
            $wb = rule_words($b['text']);
            $both = count(array_intersect($wa, $wb));
            if ($both > 0 && $both / max(1, count(array_unique(array_merge($wa, $wb)))) >= 0.7) {
                $problems[] = "{$a['id']} and {$b['id']} say nearly the same: keep one, for everyone who needs it (muster rule retire <id> --reason \"same as <id>\")";
            }
        }
    }
    $plain = fn (string $text): string => trim((string) preg_replace('/[^a-z0-9]+/', ' ', strtolower($text)));
    $agents = (string) @file_get_contents("$ws/AGENTS.md");
    $outside = ($begin = strpos($agents, '<!-- muster:begin')) !== false && ($end = strpos($agents, BLOCK_END)) !== false ? substr($agents, 0, $begin) . substr($agents, $end) : $agents;
    $byHand = ['project/rules.md' => $plain((string) @file_get_contents("$ws/project/rules.md")), 'AGENTS.md' => $plain($outside)];
    foreach ($rules as $rule) {
        // A path in backticks that the workspace no longer has. A repo's own path is looked for in each repo too.
        preg_match_all('/`([A-Za-z0-9_.\/-]+\/[A-Za-z0-9_.\/-]+)(?::\d+(?:-\d+)?)?`/', $rule['text'] . ' ' . $rule['source'], $m);
        foreach (array_unique($m[1]) as $path) {
            $places = array_merge([$ws], array_map(fn ($repo) => "$ws/{$repo['path']}", $config['repos'] ?? []));
            if (!array_filter($places, fn ($root) => file_exists("$root/$path"))) {
                $problems[] = "{$rule['id']} names `$path`, which is not there any more";
            }
        }
        foreach ($byHand as $file => $content) {
            if (strlen($plain($rule['text'])) > 20 && str_contains($content, $plain($rule['text']))) {
                $problems[] = "{$rule['id']} is also in $file, written out by hand: one of the two will go stale. Remove the copy there";
            }
        }
    }
    return $problems;
}

function cmd_rule(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $args = $opts['_'] ?? [];
    $action = $args[0] ?? 'list';
    $rules = all_rules($ws);
    $save = function (array $rules) use ($ws, $config): void {
        write_json("$ws/" . RULES_FILE, ['rules' => array_values($rules)]);
        foreach (sync_generated($ws, $config['tools'] ?? ['claude'], false, false) as $line) {
            out($line);
        }
    };

    if ($action === 'add') {
        $text = trim((string) ($args[1] ?? ''));
        $usage = 'usage: muster rule add "<the rule, one sentence>" --for all|role:<name>|skill:<name>|repo:<name> [--for ...] --source "<developer, date | a lesson file | file:line>"';
        if ($text === '') {
            stop($usage, 2);
        }
        if (empty($opts['source'])) {
            stop("a rule says where it comes from, so it can be weighed and retired later: --source \"developer, <date>\", a lesson file, or a file and line. $usage", 2);
        }
        $scopes = array_values(array_unique(array_map(fn ($given) => rule_scope($ws, $config, (string) $given), (array) ($opts['for'] ?? stop("who is the rule for? $usage", 2)))));
        $numbers = array_map(fn ($rule) => (int) substr((string) $rule['id'], 1), $rules);
        $rule = ['id' => 'R' . (($numbers ? max($numbers) : 0) + 1), 'text' => $text, 'for' => $scopes, 'source' => (string) $opts['source'], 'date' => date('Y-m-d')];
        $rules[] = $rule;
        out("rule     {$rule['id']} for " . implode(', ', $scopes) . ": $text");
        $save($rules);
        return 0;
    }

    if ($action === 'retire') {
        $id = (string) ($args[1] ?? stop('which rule? muster rule retire <id> --reason "<why it no longer holds>"', 2));
        $at = array_search($id, array_column($rules, 'id'), true);
        if ($at === false) {
            stop("no rule called $id. See: muster rule list", 2);
        }
        if (empty($opts['reason'])) {
            stop("a retired rule keeps why it went: --reason \"<a check holds it now | same as <id> | it did not help>\"", 2);
        }
        $rules[$at]['retired'] = ['date' => date('Y-m-d'), 'reason' => (string) $opts['reason']];
        out("retired  $id: {$rules[$at]['text']}");
        $save($rules);
        return 0;
    }

    if ($action === 'confirm') {
        $id = (string) ($args[1] ?? stop('usage: muster rule confirm <id> --task <slug> yes|no [--note "<what was seen>"]', 2));
        $answer = (string) ($args[2] ?? '');
        $at = array_search($id, array_column($rules, 'id'), true);
        if ($at === false || !in_array($answer, ['yes', 'no'], true) || empty($opts['task'])) {
            stop('usage: muster rule confirm <id> --task <slug> yes|no [--note "<what was seen>"]: did that task show the rule helped?' . ($at === false ? " There is no rule called $id." : ''), 2);
        }
        $task = find_run($ws, (string) $opts['task']) ?? stop("no run called {$opts['task']} under runs/", 2);
        $rules[$at]['confirmed'][] = ['task' => basename($task), 'held' => $answer === 'yes', 'date' => date('Y-m-d')] + (!empty($opts['note']) ? ['note' => (string) $opts['note']] : []);
        write_json("$ws/" . RULES_FILE, ['rules' => array_values($rules)]);
        out("confirm  $id: " . ($answer === 'yes' ? 'it helped' : 'it did not help') . ' on ' . basename($task));
        return 0;
    }

    if ($action === 'merge') {
        $ids = array_slice($args, 1);
        $text = trim((string) ($opts['into'] ?? ''));
        if (count($ids) < 2 || $text === '') {
            stop('usage: muster rule merge <id> <id>... --into "<the one rule>" [--source "<...>"]', 2);
        }
        $scopes = [];
        foreach ($ids as $id) {
            $at = array_search($id, array_column($rules, 'id'), true);
            if ($at === false || !empty($rules[$at]['retired'])) {
                stop("$id is not a rule in force. See: muster rule list", 2);
            }
            $scopes = array_merge($scopes, (array) $rules[$at]['for']);
        }
        // A rule for all covers every narrower reader of the same thing.
        $scopes = array_values(array_unique($scopes));
        sort($scopes);
        $numbers = array_map(fn ($rule) => (int) substr((string) $rule['id'], 1), $rules);
        $new = ['id' => 'R' . (max($numbers) + 1), 'text' => $text, 'for' => $scopes, 'source' => (string) ($opts['source'] ?? 'merged from ' . implode(', ', $ids)), 'date' => date('Y-m-d')];
        foreach ($rules as $i => $rule) {
            if (in_array($rule['id'], $ids, true)) {
                $rules[$i]['retired'] = ['date' => date('Y-m-d'), 'reason' => "merged into {$new['id']}"];
            }
        }
        $rules[] = $new;
        out("rule     {$new['id']} for " . implode(', ', $scopes) . ": $text  (it replaces " . implode(', ', $ids) . ')');
        $save($rules);
        return 0;
    }

    if ($action === 'check') {
        $problems = rule_problems($ws, $config);
        foreach ($problems as $problem) {
            out($problem);
        }
        $active = count(array_filter($rules, fn ($rule) => empty($rule['retired'])));
        out(($problems ? count($problems) . ' thing' . (count($problems) === 1 ? '' : 's') . ' to settle in ' : 'Nothing to settle in ') . "$active rule" . ($active === 1 ? '' : 's') . '.');
        return $problems ? 1 : 0;
    }

    if ($action !== 'list') {
        stop('usage: muster rule add|list|retire|merge|confirm|check', 2);
    }
    $shown = !empty($opts['retired']) ? array_filter($rules, fn ($rule) => !empty($rule['retired'])) : array_filter($rules, fn ($rule) => empty($rule['retired']));
    if (isset($opts['for'])) {
        // What one reader takes in: its own rules and the ones for every session.
        $reader = rule_scope($ws, $config, (string) ((array) $opts['for'])[0]);
        $own = array_column(array_merge(rules_for($rules, 'all'), rules_for($rules, $reader, $config)), 'id');
        $shown = array_filter($shown, fn ($rule) => in_array($rule['id'], $own, true));
    }
    if (!$shown) {
        out(!empty($opts['retired']) ? 'No rule was retired.' : 'No rules yet. Record a correction: muster rule add "<the rule>" --for all|role:<name>|skill:<name>|repo:<name> --source "<developer, date>"');
    }
    foreach ($shown as $rule) {
        $held = count(array_filter((array) ($rule['confirmed'] ?? []), fn ($one) => !empty($one['held'])));
        out(sprintf('%-4s %-24s %s  (%s, %s)%s%s%s', $rule['id'], implode(',', (array) $rule['for']), $rule['text'], $rule['source'], $rule['date'] ?? '',
            isset($rule['lesson']) ? "  from the lesson {$rule['lesson']}" : '',
            !empty($rule['confirmed']) ? "  helped on $held of " . count($rule['confirmed']) . ' later task(s)' : '',
            !empty($rule['retired']) ? "  retired {$rule['retired']['date']}: {$rule['retired']['reason']}" : ''));
    }
    return 0;
}
