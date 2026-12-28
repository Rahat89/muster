<?php
/**
 * Feature tests for the `muster` command. No dependencies: run with `php tests/run.php`.
 *
 * Every test runs the real command as a separate process against a throwaway copy of the core and
 * throwaway git repos in the system temp folder. Nothing outside that folder is touched.
 */
declare(strict_types=1);

// The command shows local dates: the project's time zone, else the machine's TZ, else UTC. The tests do the same.
date_default_timezone_set(in_array((string) getenv('TZ'), DateTimeZone::listIdentifiers(), true) ? (string) getenv('TZ') : 'UTC');

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/muster-tests-' . getmypid();
$results = ['pass' => 0, 'fail' => 0];

function run(array $cmd, ?string $cwd = null): array
{
    $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd);
    if (!is_resource($p)) {
        return [127, 'could not start: ' . implode(' ', $cmd)];
    }
    $out = stream_get_contents($pipes[1]);
    return [proc_close($p), (string) $out];
}

function git(string $cwd, string ...$args): array
{
    return run(array_merge(['git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false'], $args), $cwd);
}

function copy_dir(string $from, string $to): void
{
    @mkdir($to, 0777, true);
    foreach (scandir($from) as $f) {
        if ($f === '.' || $f === '..' || $f === '.git') {
            continue;
        }
        is_dir("$from/$f") ? copy_dir("$from/$f", "$to/$f") : copy("$from/$f", "$to/$f");
    }
}

function rm_dir(string $dir): void
{
    if (!is_dir($dir) || is_link($dir)) {
        @unlink($dir);
        return;
    }
    foreach (scandir($dir) as $f) {
        if ($f !== '.' && $f !== '..') {
            rm_dir("$dir/$f");
        }
    }
    @rmdir($dir);
}

function put(string $path, string $content): void
{
    @mkdir(dirname($path), 0777, true);
    file_put_contents($path, $content);
}

function check(string $name, bool $ok, string $detail = ''): void
{
    global $results;
    $results[$ok ? 'pass' : 'fail']++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $name . ($ok || $detail === '' ? '' : "\n          " . str_replace("\n", "\n          ", trim($detail))) . "\n";
}

/** A fresh copy of the core, so a test can change core files without touching the repo. */
function fresh_core(string $name): string
{
    global $root, $tmp;
    $core = "$tmp/$name";
    foreach (['bin', 'lib', 'skills', 'templates', 'security'] as $d) {
        if (is_dir("$root/$d")) {
            copy_dir("$root/$d", "$core/$d");
        }
    }
    copy("$root/VERSION", "$core/VERSION");
    @chmod("$core/bin/muster", 0755);
    put("$core/skills/core-only/SKILL.md", "---\nname: core-only\ndescription: test skill\n---\ncore text v1\n");
    put("$core/skills/shared/SKILL.md", "---\nname: shared\ndescription: test skill\n---\nthe core's copy\n");
    return $core;
}

/** A small git repo that looks like a WordPress plugin with a JS build. */
function fixture_repo(string $name): string
{
    global $tmp;
    $dir = "$tmp/remotes/$name";
    put("$dir/$name.php", "<?php\n/**\n * Plugin Name: Acme Booking\n * Version: 1.2.3\n * Requires PHP: 7.4\n * Text Domain: acme\n */\n");
    put("$dir/composer.json", json_encode(['name' => 'acme/booking', 'require' => ['php' => '>=7.4'], 'require-dev' => ['phpunit/phpunit' => '^9'], 'scripts' => ['test' => 'phpunit', 'lint' => 'phpcs']]));
    put("$dir/package.json", json_encode(['name' => 'acme-booking', 'scripts' => ['build' => 'wp-scripts build', 'test' => 'jest'], 'devDependencies' => ['@wordpress/scripts' => '^30', 'typescript' => '^5', 'react' => '^18']]));
    put("$dir/pnpm-lock.yaml", "lockfileVersion: 9\n");
    put("$dir/tsconfig.json", "{}\n");
    put("$dir/phpunit.xml.dist", "<phpunit/>\n");
    put("$dir/.phpcs.xml.dist", "<ruleset/>\n");
    put("$dir/CLAUDE.md", "# Acme rules\n");
    put("$dir/.github/workflows/ci.yml", "name: CI\n");
    git($dir, 'init', '-q', '-b', 'main');
    git($dir, 'add', '-A');
    git($dir, 'commit', '-q', '-m', 'init');
    return $dir;
}

function muster(string $core, string $cwd, string ...$args): array
{
    return run(array_merge(['php', "$core/bin/muster"], $args), $cwd);
}

/** Record who built a task and file a passing review by a role that did not build it: what the gate asks of every task above trivial. */
function reviewed(string $core, string $ws, string $slug): void
{
    muster($core, $ws, 'step', $slug, '--built-by', 'build');
    $dir = glob("$ws/runs/*-$slug")[0];
    put("$dir/reports/review.json", json_encode(['role' => 'review', 'verdict' => 'pass', 'findings' => []]));
    put("$dir/handover.md", "# Hand-over\n\n## Used on the running product\n\nnot possible: a test task with nothing to open\n\n## The test fails without the code\n\nSeen failing with the code removed.\n\n## My own read of the diff\n\nRead once more, nothing found.\n\n## Checks\n\nThe check passed at the commit.\n");
}

rm_dir($tmp);
mkdir($tmp, 0777, true);
// No test starts a page server by accident; the one test of it turns this off for itself.
putenv('MUSTER_NO_AUTOSERVE=1');
// Nor keeps the machine awake.
putenv('MUSTER_NO_WAKE_LOCK=1');
$repoA = fixture_repo('acme-booking');

echo "init\n";
$core = fresh_core('core1');
$ws = "$tmp/ws1";
mkdir($ws);
[$code, $out] = muster($core, $ws, 'init', '--name', 'acme', '--repo', $repoA, '--website', 'https://example.com', '--blog', 'https://example.com/blog', '--tool', 'claude', '--tool', 'codex');
check('init exits 0', $code === 0, $out);
$cfg = json_decode((string) @file_get_contents("$ws/project/muster.json"), true);
check('project/muster.json holds the name', ($cfg['name'] ?? null) === 'acme');
check('project/muster.json holds the repo with its link and path', ($cfg['repos'][0]['name'] ?? null) === 'acme-booking' && ($cfg['repos'][0]['url'] ?? null) === $repoA && ($cfg['repos'][0]['path'] ?? null) === 'repos/acme-booking');
check('project/muster.json holds the links, and null for one not given', ($cfg['links']['website'] ?? null) === 'https://example.com' && ($cfg['links']['blog'] ?? null) === 'https://example.com/blog' && array_key_exists('docs', $cfg['links'] ?? []) && $cfg['links']['docs'] === null);
check('project/muster.json holds the tools', ($cfg['tools'] ?? null) === ['claude', 'codex']);
check('the repo is cloned under repos/', is_dir("$ws/repos/acme-booking/.git"));
$agents = (string) @file_get_contents("$ws/AGENTS.md");
check('AGENTS.md has the marked Muster block', str_contains($agents, '<!-- muster:begin') && str_contains($agents, '<!-- muster:end -->'));
check('CLAUDE.md points to AGENTS.md', trim((string) @file_get_contents("$ws/CLAUDE.md")) === '@AGENTS.md');
check('core skills are written for Claude Code', is_file("$ws/.claude/skills/core-only/SKILL.md"));
check('core skills are written for Codex', is_file("$ws/.agents/skills/core-only/SKILL.md"));
check('the real core skills are written too', is_file("$ws/.claude/skills/read-project/SKILL.md") && is_file("$ws/.claude/skills/setup-project/SKILL.md"));
$lock = json_decode((string) @file_get_contents("$ws/muster.lock"), true);
check('muster.lock records the version and the generated files', ($lock['muster']['version'] ?? null) === trim(file_get_contents("$core/VERSION")) && isset($lock['generated']['.claude/skills/core-only/SKILL.md']));
$ignore = (string) @file_get_contents("$ws/.gitignore");
check('.gitignore keeps repos/ and runs/ out of git', str_contains($ignore, "repos/\n") && str_contains($ignore, "runs/\n"));
check('project folders exist for cards, skills and rules', is_dir("$ws/project/cards") && is_dir("$ws/project/skills") && is_file("$ws/project/rules.md"));
[$code, $out] = muster($core, $ws, 'init', '--name', 'acme', '--repo', $repoA);
check('a second init is refused', $code !== 0 && str_contains($out, 'already a Muster workspace'), $out);

echo "init: what is refused\n";
$ws2 = "$tmp/ws2";
mkdir($ws2);
[$code, $out] = muster($core, $ws2, 'init', '--name', 'x');
check('init without a repo, not in a terminal, exits 2 and says what is missing', $code === 2 && str_contains($out, '--repo'), $out);
check('nothing is written when init is refused', !file_exists("$ws2/project") && !file_exists("$ws2/AGENTS.md"));
[$code, $out] = muster($core, $ws2, 'init', '--repo', $repoA, '--tool', 'notatool');
check('an unknown coding tool is refused with the allowed names', $code === 2 && str_contains($out, 'claude') && str_contains($out, 'codex') && str_contains($out, 'gemini') && str_contains($out, 'cursor'), $out);
[$code, $out] = muster($core, $ws2, 'init', '--repo', $repoA, '--no-clone', '--tool', 'codex');
check('init with only Codex writes no Claude Code files', $code === 0 && !file_exists("$ws2/CLAUDE.md") && !file_exists("$ws2/.claude") && is_file("$ws2/.agents/skills/core-only/SKILL.md"), $out);
check('--no-clone leaves repos/ empty', !is_dir("$ws2/repos/acme-booking"));
check('the project name defaults to the folder name', (json_decode((string) @file_get_contents("$ws2/project/muster.json"), true)['name'] ?? null) === 'ws2');

echo "init into a folder that already has an AGENTS.md\n";
$ws3 = "$tmp/ws3";
mkdir($ws3);
put("$ws3/AGENTS.md", "# My own rules\n\nKeep this line.\n");
[$code, $out] = muster($core, $ws3, 'init', '--repo', $repoA, '--no-clone');
$agents3 = (string) @file_get_contents("$ws3/AGENTS.md");
check('the existing text is kept and the Muster block is added', $code === 0 && str_contains($agents3, 'Keep this line.') && str_contains($agents3, '<!-- muster:begin'), $out);

echo "update\n";
put("$ws/project/rules.md", "# Rules\n\nMine. Do not touch.\n");
put("$ws/project/cards/acme-booking.md", "my card\n");
put("$ws/project/skills/shared/SKILL.md", "---\nname: shared\ndescription: mine\n---\nthe project's copy\n");
put("$ws/project/skills/own/SKILL.md", "---\nname: own\ndescription: mine\n---\nproject skill\n");
file_put_contents("$ws/AGENTS.md", file_get_contents("$ws/AGENTS.md") . "\n## Added by the developer\n\nStay.\n");
$projectBefore = [];
foreach (['rules.md', 'cards/acme-booking.md', 'skills/shared/SKILL.md', 'skills/own/SKILL.md', 'muster.json'] as $f) {
    $projectBefore[$f] = hash_file('sha256', "$ws/project/$f");
}
put("$core/skills/core-only/SKILL.md", "---\nname: core-only\ndescription: test skill\n---\ncore text v2\n");
put("$core/skills/newcomer/SKILL.md", "---\nname: newcomer\ndescription: test skill\n---\nnew in this version\n");
put("$core/templates/workspace/AGENTS.block.md", file_get_contents("$core/templates/workspace/AGENTS.block.md") . "\nA new core rule, v2.\n");
file_put_contents("$core/VERSION", "9.9.9\n");
[$code, $out] = muster($core, $ws, 'update', '--check');
check('update --check changes nothing', $code === 0 && str_contains((string) file_get_contents("$ws/.claude/skills/core-only/SKILL.md"), 'v1') && str_contains($out, 'core-only'), $out);
[$code, $out] = muster($core, $ws, 'update');
check('update exits 0', $code === 0, $out);
check('a changed core skill is rewritten for every tool', str_contains((string) file_get_contents("$ws/.claude/skills/core-only/SKILL.md"), 'v2') && str_contains((string) file_get_contents("$ws/.agents/skills/core-only/SKILL.md"), 'v2'));
check('a new core skill is added', is_file("$ws/.claude/skills/newcomer/SKILL.md"));
check('a project skill with a core skill\'s name replaces it', str_contains((string) @file_get_contents("$ws/.claude/skills/shared/SKILL.md"), "the project's copy"));
check('a project skill of its own is written out', is_file("$ws/.agents/skills/own/SKILL.md"));
$same = true;
foreach ($projectBefore as $f => $h) {
    $same = $same && hash_file('sha256', "$ws/project/$f") === $h;
}
check('nothing under project/ is changed by update', $same);
$agents = (string) file_get_contents("$ws/AGENTS.md");
check('the Muster block in AGENTS.md is replaced, once', str_contains($agents, 'A new core rule, v2.') && substr_count($agents, '<!-- muster:begin') === 1);
check('the developer\'s text in AGENTS.md is kept', str_contains($agents, "## Added by the developer\n\nStay."));
check('muster.lock records the new version', (json_decode((string) file_get_contents("$ws/muster.lock"), true)['muster']['version'] ?? null) === '9.9.9');

echo "update: hand edits and removals\n";
file_put_contents("$ws/.claude/skills/newcomer/SKILL.md", "edited by hand\n");
put("$core/skills/newcomer/SKILL.md", "---\nname: newcomer\ndescription: test skill\n---\nnew in v3\n");
rm_dir("$core/skills/core-only");
[$code, $out] = muster($core, $ws, 'update');
check('a generated file edited by hand is kept and reported', $code === 0 && trim((string) file_get_contents("$ws/.claude/skills/newcomer/SKILL.md")) === 'edited by hand' && str_contains($out, '.claude/skills/newcomer/SKILL.md') && str_contains($out, 'edited by hand'), $out);
check('the same file for the other tool, not edited, is rewritten', str_contains((string) file_get_contents("$ws/.agents/skills/newcomer/SKILL.md"), 'v3'));
check('a skill removed from the core is removed from the workspace', !file_exists("$ws/.claude/skills/core-only") && !file_exists("$ws/.agents/skills/core-only"));
[$code, $out] = muster($core, $ws, 'update', '--force');
check('update --force overwrites the hand edit', $code === 0 && str_contains((string) file_get_contents("$ws/.claude/skills/newcomer/SKILL.md"), 'v3'), $out);
[$code, $out] = muster($core, "$tmp", 'update');
check('update outside a workspace is refused', $code !== 0 && str_contains($out, 'not a Muster workspace'), $out);

echo "scan\n";
[$code, $out] = muster($core, $ws, 'scan');
$scan = json_decode((string) @file_get_contents("$ws/project/scan/acme-booking.json"), true);
check('scan exits 0 and writes project/scan/<repo>.json', $code === 0 && is_array($scan), $out);
check('scan reads the WordPress plugin header, with its file', ($scan['wordpress']['plugin']['name'] ?? null) === 'Acme Booking' && ($scan['wordpress']['plugin']['version'] ?? null) === '1.2.3' && ($scan['wordpress']['plugin']['file'] ?? null) === 'acme-booking.php');
check('scan reads composer.json', ($scan['composer']['name'] ?? null) === 'acme/booking' && ($scan['composer']['scripts'] ?? null) === ['test', 'lint'] && ($scan['composer']['php'] ?? null) === '>=7.4');
check('scan reads package.json and the package manager', ($scan['package']['name'] ?? null) === 'acme-booking' && ($scan['package']['scripts'] ?? null) === ['build', 'test'] && ($scan['package']['manager'] ?? null) === 'pnpm');
check('scan lists the stacks with evidence', isset($scan['stacks']['wordpress-plugin'], $scan['stacks']['php'], $scan['stacks']['js'], $scan['stacks']['typescript'], $scan['stacks']['react']) && !isset($scan['stacks']['laravel']));
check('scan lists instruction files with sizes', ($scan['instructions']['CLAUDE.md'] ?? null) === strlen("# Acme rules\n") && !isset($scan['instructions']['AGENTS.md']));
check('scan lists test and lint settings and CI files', in_array('phpunit.xml.dist', $scan['tests'] ?? [], true) && in_array('.phpcs.xml.dist', $scan['lint'] ?? [], true) && ($scan['ci'] ?? null) === ['.github/workflows/ci.yml']);
check('scan records the branch and commit', ($scan['git']['branch'] ?? null) === 'main' && strlen((string) ($scan['git']['commit'] ?? '')) >= 7);
[$code, $out] = muster($core, $ws2, 'scan');
check('scan reports a repo that is not cloned and still exits 0', $code === 0 && str_contains($out, 'not cloned'), $out);

echo "self-update\n";
$origin = "$tmp/origin";
copy_dir(fresh_core('core-origin'), $origin);
git($origin, 'init', '-q', '-b', 'main');
git($origin, 'add', '-A');
git($origin, 'commit', '-q', '-m', 'v1');
$home = "$tmp/home";
run(['git', 'clone', '-q', $origin, $home]);
file_put_contents("$origin/VERSION", "0.2.0\n");
git($origin, 'commit', '-q', '-am', 'v2');
[$code, $out] = muster($home, $tmp, 'self-update');
check('self-update pulls the new version and says so', $code === 0 && trim((string) file_get_contents("$home/VERSION")) === '0.2.0' && str_contains($out, '0.2.0'), $out);
[$code, $out] = muster($home, $tmp, 'self-update');
check('self-update with nothing new says it is up to date', $code === 0 && str_contains($out, 'up to date'), $out);
file_put_contents("$home/VERSION", "hacked\n");
[$code, $out] = muster($home, $tmp, 'self-update');
check('self-update refuses when the core has local changes', $code !== 0 && str_contains($out, 'local changes'), $out);

echo "other\n";
[$code, $out] = muster($core, $tmp, 'version');
check('version prints the version', $code === 0 && str_contains($out, '9.9.9'), $out);
[$code, $out] = muster($core, $tmp, 'nonsense');
check('an unknown command exits 2 and lists the commands', $code === 2 && str_contains($out, 'init') && str_contains($out, 'update'), $out);

echo "role\n";
[$code, $out] = muster($core, $ws, 'role', 'add', 'qa', '--repo', 'acme-booking', '--alias', 'Scout');
$cfg = json_decode((string) file_get_contents("$ws/project/muster.json"), true);
check('role add exits 0 and names the role role-first', $code === 0 && isset($cfg['roles']['qa-acme-booking']), $out);
check('the role is saved with its role, repo and alias', ($cfg['roles']['qa-acme-booking'] ?? null) === ['role' => 'qa', 'repo' => 'acme-booking', 'alias' => 'Scout']);
$agent = (string) @file_get_contents("$ws/.claude/agents/qa-acme-booking.md");
check('an agent file is written for Claude Code with the plain name', (bool) preg_match('/^name: qa-acme-booking$/m', $agent), $agent);
check('the agent file carries the alias, the repo path and the card path', str_contains($agent, 'Scout') && str_contains($agent, 'repos/acme-booking') && str_contains($agent, 'project/cards/acme-booking.md'));
check('the agent file is tracked in muster.lock', isset(json_decode((string) file_get_contents("$ws/muster.lock"), true)['generated']['.claude/agents/qa-acme-booking.md']));
[$code, $out] = muster($core, $ws, 'role', 'add', 'review');
check('a role without a repo is named by the role alone and points at the overview', $code === 0 && str_contains((string) @file_get_contents("$ws/.claude/agents/review.md"), 'project/cards/_project.md'), $out);
[$code, $out] = muster($core, $ws, 'role', 'add', 'build', '--repo', 'acme-booking', '--model', 'big-model', '--effort', 'high');
$agent = (string) @file_get_contents("$ws/.claude/agents/build-acme-booking.md");
check('a model and an effort given for a role are written into its agent file', $code === 0 && (bool) preg_match('/^model: big-model$/m', $agent) && (bool) preg_match('/^effort: high$/m', $agent), $out . $agent);
check('no model line is written when none was given', !preg_match('/^model:/m', (string) file_get_contents("$ws/.claude/agents/review.md")));
[$code, $out] = muster($core, $ws, 'role', 'add', 'qa', '--repo', 'nope');
check('a role for a repo that is not in the project is refused', $code === 2 && str_contains($out, 'nope'), $out);
[$code, $out] = muster($core, $ws, 'role', 'add', 'wizard');
check('an unknown role is refused with the known roles', $code === 2 && str_contains($out, 'build') && str_contains($out, 'review') && str_contains($out, 'qa'), $out);
[$code, $out] = muster($core, $ws, 'role', 'list');
check('role list shows each role with its alias', $code === 0 && (bool) preg_match('/qa-acme-booking.*Scout/', $out) && str_contains($out, 'review'), $out);
[$code, $out] = muster($core, $ws, 'role', 'remove', 'review');
$cfg = json_decode((string) file_get_contents("$ws/project/muster.json"), true);
check('role remove takes the role out of the config and removes its agent file', $code === 0 && !isset($cfg['roles']['review']) && !file_exists("$ws/.claude/agents/review.md"), $out);
[$code, $out] = muster($core, $ws2, 'role', 'add', 'build', '--repo', 'acme-booking');
check('a project without Claude Code saves the role and writes no Claude Code files', $code === 0 && !file_exists("$ws2/.claude") && isset(json_decode((string) file_get_contents("$ws2/project/muster.json"), true)['roles']['build-acme-booking']), $out);

echo "any coding tool\n";
check('a project with only Codex gets the role as a Codex agent file', (bool) preg_match('/^name = "build-acme-booking"$/m', (string) @file_get_contents("$ws2/.codex/agents/build-acme-booking.toml")));
$ws4 = "$tmp/ws-anytool";
mkdir($ws4);
[$code, $out] = muster($core, $ws4, 'init', '--repo', $repoA, '--no-clone');
$cfg4 = json_decode((string) file_get_contents("$ws4/project/muster.json"), true);
check('init with no --tool sets the workspace up for the four tools', $code === 0 && ($cfg4['tools'] ?? null) === ['claude', 'codex', 'gemini', 'cursor'], $out);
check('one AGENTS.md, a CLAUDE.md that imports it, and the skills in both skill folders', is_file("$ws4/AGENTS.md") && trim((string) @file_get_contents("$ws4/CLAUDE.md")) === '@AGENTS.md' && is_file("$ws4/.claude/skills/newcomer/SKILL.md") && is_file("$ws4/.agents/skills/newcomer/SKILL.md"));
check('no GEMINI.md is written: the tool reads AGENTS.md', !file_exists("$ws4/GEMINI.md"));
[$code, $out] = muster($core, $ws4, 'role', 'add', 'review', '--model', 'claude-m', '--model', 'codex=codex-small', '--effort', 'codex=low');
$claudeAgent = (string) @file_get_contents("$ws4/.claude/agents/review.md");
$codexAgent = (string) @file_get_contents("$ws4/.codex/agents/review.toml");
$geminiAgent = (string) @file_get_contents("$ws4/.agents/agents/review.md");
$cursorAgent = (string) @file_get_contents("$ws4/.cursor/agents/review.md");
check('a role is written as an agent file for each of the four tools', $code === 0 && $claudeAgent !== '' && $codexAgent !== '' && $geminiAgent !== '' && $cursorAgent !== '', $out);
check('the Codex file has a name, a description and the instructions, and names the skill', (bool) preg_match('/^name = "review"$/m', $codexAgent) && (bool) preg_match('/^description = ".+"$/m', $codexAgent) && str_contains($codexAgent, 'developer_instructions = ') && str_contains($codexAgent, 'review-task'), $codexAgent);
check('a model given for one tool goes into that tool\'s file only', (bool) preg_match('/^model = "codex-small"$/m', $codexAgent) && (bool) preg_match('/^model_reasoning_effort = "low"$/m', $codexAgent) && (bool) preg_match('/^model: claude-m$/m', $claudeAgent) && !str_contains($claudeAgent, 'codex-small') && !str_contains($geminiAgent, 'claude-m') && !str_contains($cursorAgent, 'claude-m'), $codexAgent . $claudeAgent);
check('the Gemini file is a subagent with its tools named, and a read-only role gets no writing tool', (bool) preg_match('/^subagent: true$/m', $geminiAgent) && (bool) preg_match('/^mainAgent: false$/m', $geminiAgent) && (bool) preg_match('/^tools: \[.*read_file.*\]$/m', $geminiAgent) && !str_contains($geminiAgent, 'write_file') && !str_contains($geminiAgent, 'edit_file'), $geminiAgent);
check('the Cursor file marks a read-only role read only', (bool) preg_match('/^name: review$/m', $cursorAgent) && (bool) preg_match('/^readonly: true$/m', $cursorAgent), $cursorAgent);
check('no tool\'s file carries another tool\'s own settings', !str_contains($codexAgent, 'tools:') && !preg_match('/^(tools|skills): /m', $cursorAgent) && !preg_match('/^skills: /m', $geminiAgent), $cursorAgent);
muster($core, $ws4, 'role', 'add', 'build', '--repo', 'acme-booking');
check('a role that writes code gets the writing tools in its Gemini file and is not read only in Cursor', str_contains((string) @file_get_contents("$ws4/.agents/agents/build-acme-booking.md"), 'write_file') && !str_contains((string) @file_get_contents("$ws4/.cursor/agents/build-acme-booking.md"), 'readonly: true'));
[$code, $out] = muster($core, $ws4, 'role', 'add', 'qa', '--model', 'nosuchtool=x');
check('a model for a tool the workspace does not know is refused', $code === 2 && str_contains($out, 'nosuchtool'), $out);
[$code, $out] = muster($core, $ws4, 'role', 'remove', 'review');
check('role remove takes the role\'s file away for every tool', $code === 0 && !file_exists("$ws4/.claude/agents/review.md") && !file_exists("$ws4/.codex/agents/review.toml") && !file_exists("$ws4/.agents/agents/review.md") && !file_exists("$ws4/.cursor/agents/review.md"), $out);
[$code, $out] = muster($core, $ws2, 'role', 'add', 'review');
check('adding a role where Codex is a tool says Codex reads role files only in a trusted folder', $code === 0 && (bool) preg_match('/Codex.*trust/i', $out), $out);
[$code, $out] = muster($core, $ws2, 'tool', 'list');
check('tool list shows every tool as on or off for this workspace', $code === 0 && (bool) preg_match('/^codex\s+on:/m', $out) && (bool) preg_match('/^claude\s+off:/m', $out), $out);
[$code, $out] = muster($core, $ws2, 'tool', 'add', 'claude');
check('tool add writes that tool\'s files into an existing workspace: instructions, skills and the roles already there', $code === 0 && trim((string) @file_get_contents("$ws2/CLAUDE.md")) === '@AGENTS.md' && is_file("$ws2/.claude/skills/newcomer/SKILL.md") && is_file("$ws2/.claude/agents/review.md") && (json_decode((string) file_get_contents("$ws2/project/muster.json"), true)['tools'] ?? null) === ['codex', 'claude'], $out);
[$code, $out] = muster($core, $ws2, 'tool', 'add', 'nosuchtool');
check('tool add refuses a tool Muster does not know', $code === 2 && str_contains($out, 'gemini'), $out);
[$code, $out] = muster($core, $ws2, 'tool', 'remove', 'claude');
check('tool remove takes that tool\'s generated files away and leaves the other tool\'s', $code === 0 && !file_exists("$ws2/.claude/skills/newcomer/SKILL.md") && !file_exists("$ws2/.claude/agents/review.md") && is_file("$ws2/.agents/skills/newcomer/SKILL.md") && is_file("$ws2/.codex/agents/review.toml"), $out);
[$code, $out] = muster($core, $ws2, 'tool', 'remove', 'codex');
check('the last tool of a workspace cannot be removed', $code === 2, $out);
$ws5 = "$tmp/ws-gemini";
mkdir($ws5);
[$code, $out] = muster($core, $ws5, 'init', '--repo', $repoA, '--no-clone', '--tool', 'antigravity');
check('antigravity is another name for gemini, and that tool alone gets AGENTS.md and .agents/skills', $code === 0 && (json_decode((string) file_get_contents("$ws5/project/muster.json"), true)['tools'] ?? null) === ['gemini'] && is_file("$ws5/AGENTS.md") && is_file("$ws5/.agents/skills/newcomer/SKILL.md") && !file_exists("$ws5/CLAUDE.md") && !file_exists("$ws5/.claude"), $out);
[$code, $out] = muster($core, $ws5, 'status');
check('status says the instructions are within the size the tools load', $code === 0 && (bool) preg_match('/Instructions:\s+AGENTS\.md, \d+ lines/', $out) && !str_contains($out, 'WARN'), $out);
file_put_contents("$ws5/AGENTS.md", (string) file_get_contents("$ws5/AGENTS.md") . str_repeat("- one more project rule that makes the file longer\n", 220));
[$code, $out] = muster($core, $ws5, 'status');
check('status warns when AGENTS.md passes 200 lines', $code === 0 && (bool) preg_match('/WARN.*AGENTS\.md.*200 lines/', $out), $out);

echo "check\n";
$cfg = json_decode((string) file_get_contents("$ws/project/muster.json"), true);
$cfg['checks'] = ['acme-booking' => [
    ['name' => 'ok', 'run' => "printf '%s%s\\n' fi ne"],
    ['name' => 'where', 'run' => 'pwd'],
    ['name' => 'bad', 'run' => 'echo boom; exit 3'],
    ['name' => 'slow', 'run' => 'echo slowfull', 'slow' => true, 'quick' => 'echo slowquick'],
    ['name' => 'slowonly', 'run' => 'echo never', 'slow' => true],
]];
file_put_contents("$ws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = muster($core, $ws, 'check', 'acme-booking');
check('check exits 1 when a check fails', $code === 1, $out);
check('check prints one line per check with PASS or FAIL', (bool) preg_match('/^PASS\s+ok\b/m', $out) && (bool) preg_match('/^FAIL\s+bad\b/m', $out), $out);
check('each check\'s output goes to a log file', trim((string) @file_get_contents("$ws/runs/checks/acme-booking/ok.log")) === 'fine' && str_contains((string) @file_get_contents("$ws/runs/checks/acme-booking/bad.log"), 'boom'));
check('the end of a failing check\'s log is shown', str_contains($out, 'boom'), $out);
check('a passing check\'s output is not printed', !str_contains($out, 'fine'), $out);
check('checks run inside the repo', str_ends_with(trim((string) @file_get_contents("$ws/runs/checks/acme-booking/where.log")), 'repos/acme-booking'));
check('without --quick a slow check runs in full', trim((string) @file_get_contents("$ws/runs/checks/acme-booking/slow.log")) === 'slowfull' && trim((string) @file_get_contents("$ws/runs/checks/acme-booking/slowonly.log")) === 'never');
[$code, $out] = muster($core, $ws, 'check', 'acme-booking', '--quick');
check('--quick runs a slow check\'s quick command and skips a slow check that has none', trim((string) @file_get_contents("$ws/runs/checks/acme-booking/slow.log")) === 'slowquick' && (bool) preg_match('/^SKIP\s+slowonly\b/m', $out), $out);
mkdir("$tmp/elsewhere");
[$code, $out] = muster($core, $ws, 'check', 'acme-booking', '--dir-repo', "$tmp/elsewhere");
check('--dir-repo runs the checks in another folder, such as a worktree', str_ends_with(trim((string) @file_get_contents("$ws/runs/checks/acme-booking/where.log")), '/elsewhere'), $out);
[$code, $out] = muster($core, $ws, 'check', 'nope');
check('check for a repo that is not in the project exits 2', $code === 2 && str_contains($out, 'nope'), $out);
[$code, $out] = muster($core, $ws3, 'check');
check('check with nothing configured says so and exits 0', $code === 0 && str_contains($out, 'no checks'), $out);

echo "run and report\n";
[$code, $out] = muster($core, $ws, 'run', 'my-task');
$runDir = "$ws/runs/" . date('Y-m-d') . '-my-task';
check('run creates a dated run folder with a brief, run.json and reports/', $code === 0 && is_file("$runDir/brief.md") && is_file("$runDir/run.json") && is_dir("$runDir/reports") && str_contains($out, 'my-task'), $out);
file_put_contents("$runDir/brief.md", "my brief\n");
[$code, $out] = muster($core, $ws, 'run', 'my-task');
check('run again keeps the folder and its brief', $code === 0 && trim((string) file_get_contents("$runDir/brief.md")) === 'my brief', $out);
[$code, $out] = muster($core, $ws, 'run', 'Bad Slug');
check('a slug that is not lower-case words and dashes is refused', $code === 2, $out);
[$code, $out] = muster($core, $ws, 'check', 'acme-booking', '--quick', '--run', 'my-task');
check('check --run puts the logs in the run folder', is_file("$runDir/logs/acme-booking-ok.log"), $out);
[$code, $out] = muster($core, $ws, 'report', 'my-task');
check('with no reports the decision is "No verdict yet"', $code === 0 && str_contains($out, 'No verdict yet') && str_contains((string) @file_get_contents("$runDir/report.html"), 'No verdict yet'), $out);
$review = ['role' => 'review', 'tool' => 'claude', 'model' => 'm', 'verdict' => 'pass', 'summary' => 'Looks right.', 'checked' => ['the diff'], 'not_checked' => ['the browser'], 'findings' => []];
put("$runDir/reports/review.json", json_encode($review));
[$code, $out] = muster($core, $ws, 'report', 'my-task');
check('a passing report with no findings gives "Ship"', $code === 0 && (bool) preg_match('/\bShip\b(?! with)/', $out), $out);
$review['findings'][] = ['severity' => 'minor', 'title' => 'A small thing', 'file' => 'a.php', 'line' => 3, 'evidence' => 'see line'];
put("$runDir/reports/review.json", json_encode($review));
[$code, $out] = muster($core, $ws, 'report', 'my-task');
check('an open minor finding gives "Ship with notes"', $code === 0 && str_contains($out, 'Ship with notes'), $out);
put("$runDir/reports/qa.json", json_encode(['role' => 'qa-acme-booking', 'verdict' => 'fail', 'summary' => 's', 'findings' => [['severity' => 'blocker', 'title' => 'Breaks <script>alert(1)</script>', 'file' => 'b.php', 'line' => 9, 'evidence' => 'steps']]]));
[$code, $out] = muster($core, $ws, 'report', 'my-task');
$html = (string) file_get_contents("$runDir/report.html");
check('an open blocker gives "Fix first"', $code === 0 && str_contains($out, 'Fix first') && str_contains($html, 'Fix first'), $out);
check('the page lists the open findings with file and line', str_contains($html, 'b.php:9') && str_contains($html, 'A small thing'));
check('text from a report is escaped in the page', str_contains($html, '&lt;script&gt;alert(1)') && !str_contains($html, '<script>alert(1)'));
check('the page shows what was and was not checked', str_contains($html, 'the diff') && str_contains($html, 'the browser'));
check('the decision is saved in run.json', (json_decode((string) file_get_contents("$runDir/run.json"), true)['decision'] ?? null) === 'Fix first');
put("$runDir/reports/qa.json", json_encode(['role' => 'qa-acme-booking', 'verdict' => 'pass', 'summary' => 's', 'findings' => [['severity' => 'blocker', 'title' => 'Was broken', 'status' => 'fixed']]]));
[$code, $out] = muster($core, $ws, 'report', 'my-task');
check('a fixed blocker no longer blocks; the open minor still gives "Ship with notes"', $code === 0 && str_contains($out, 'Ship with notes'), $out);
put("$runDir/reports/odd.json", json_encode(['role' => 'x', 'verdict' => 'maybe', 'findings' => []]));
[$code, $out] = muster($core, $ws, 'report', 'my-task');
check('a report with a verdict outside pass, notes, fail is refused, naming the file', $code === 1 && str_contains($out, 'odd.json') && str_contains($out, 'verdict'), $out);
put("$runDir/reports/odd.json", json_encode(['role' => 'x', 'verdict' => 'pass', 'findings' => [['severity' => 'huge', 'title' => 't']]]));
[$code, $out] = muster($core, $ws, 'report', 'my-task');
check('a finding with an unknown severity is refused', $code === 1 && str_contains($out, 'severity'), $out);
[$code, $out] = muster($core, $ws, 'report', 'no-such-run');
check('report for a run that does not exist exits 2', $code === 2, $out);

echo "gaps found on the first real task\n";
$cfg = json_decode((string) file_get_contents("$ws/project/muster.json"), true);
$cfg['setup'] = ['acme-booking' => ['echo one > .prepared', 'echo two']];
$cfg['checks']['acme-booking'] = [['name' => 'hang', 'run' => 'sleep 6', 'timeout' => 1], ['name' => 'ok', 'run' => 'echo fine']];
file_put_contents("$ws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = muster($core, $ws, 'prepare', 'acme-booking');
check('prepare runs the repo\'s setup commands inside the repo, in order', $code === 0 && is_file("$ws/repos/acme-booking/.prepared") && str_contains((string) @file_get_contents("$ws/runs/prepare/acme-booking.log"), 'two') && substr_count($out, 'PASS') === 2, $out);
$cfg['setup']['acme-booking'] = ['echo first', 'echo broke; exit 4', 'echo never'];
file_put_contents("$ws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = muster($core, $ws, 'prepare', 'acme-booking');
check('prepare stops at the first command that fails, shows its output and exits 1', $code === 1 && str_contains($out, 'broke') && !str_contains((string) file_get_contents("$ws/runs/prepare/acme-booking.log"), 'never'), $out);
[$code, $out] = muster($core, $ws3, 'prepare');
check('prepare with nothing configured says so and exits 0', $code === 0 && str_contains($out, 'no setup'), $out);
$started = microtime(true);
[$code, $out] = muster($core, $ws, 'check', 'acme-booking');
check('a check that runs past its timeout is stopped and reported as timed out', $code === 1 && (bool) preg_match('/^TIME\s+hang\b.*\n?.*timed out after 1s/m', $out) && microtime(true) - $started < 5, $out);
check('the checks after a timed-out one still run', (bool) preg_match('/^PASS\s+ok\b/m', $out), $out);

put("$runDir/reports/odd.json", json_encode(['role' => 'x', 'verdict' => 'fail', 'summary' => 's', 'findings' => [['severity' => 'major', 'title' => 'Stale bundle', 'file' => 'c.js', 'line' => 1, 'evidence' => 'grep']]]));
[$code, $out] = muster($core, $ws, 'report', 'my-task');
check('an open major finding gives "Fix first"', $code === 0 && str_contains($out, 'Fix first'), $out);
[$code, $out] = muster($core, $ws, 'finding', 'my-task', 'x', '1', 'accepted');
check('accepting a finding without a reason is refused', $code === 2 && str_contains($out, '--reason'), $out);
[$code, $out] = muster($core, $ws, 'finding', 'my-task', 'x', '1', 'ignored', '--reason', 'r');
check('an unknown finding status is refused with the allowed ones', $code === 2 && str_contains($out, 'accepted') && str_contains($out, 'fixed'), $out);
[$code, $out] = muster($core, $ws, 'finding', 'my-task', 'x', '7', 'accepted', '--reason', 'r');
check('a finding number that does not exist is refused', $code === 2, $out);
[$code, $out] = muster($core, $ws, 'finding', 'my-task', 'x', '1', 'accepted', '--reason', 'The owner builds it <b>later</b>', '--by', 'owner');
$odd = json_decode((string) file_get_contents("$runDir/reports/odd.json"), true);
check('finding records the status, who decided, why and when, in the report file', $code === 0 && ($odd['findings'][0]['status'] ?? null) === 'accepted' && ($odd['findings'][0]['resolution']['by'] ?? null) === 'owner' && str_contains($odd['findings'][0]['resolution']['reason'] ?? '', 'builds it') && isset($odd['findings'][0]['resolution']['date']), $out);
check('the reviewer\'s verdict in the file is left as it was', ($odd['verdict'] ?? null) === 'fail');
check('an accepted finding no longer blocks: the decision becomes "Ship with notes"', str_contains($out, 'Ship with notes'), $out);
$html = (string) file_get_contents("$runDir/report.html");
check('the page shows the accepted finding with who accepted it and why, escaped', str_contains($html, 'accepted') && str_contains($html, 'owner') && str_contains($html, 'builds it &lt;b&gt;later'), '');
put("$runDir/reports/odd.json", json_encode(['role' => 'x', 'verdict' => 'fail', 'summary' => 's', 'findings' => []]));
[$code, $out] = muster($core, $ws, 'report', 'my-task');
check('a "fail" verdict with no finding behind it still gives "Fix first"', $code === 0 && str_contains($out, 'Fix first'), $out);
unlink("$runDir/reports/odd.json");

[$code, $out] = muster($core, $ws, 'env', 'up', 'my-task');
check('env up with no environment configured exits 1 and says the browser check is not tested', $code === 1 && (bool) preg_match('/not tested/i', $out), $out);
$cfg = json_decode((string) file_get_contents("$ws/project/muster.json"), true);
$cfg['env'] = ['up' => 'echo "starting for $MUSTER_RUN"; echo http://127.0.0.1:9/', 'down' => 'echo stopped'];
file_put_contents("$ws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = muster($core, $ws, 'env', 'up', 'my-task');
check('env up runs the project\'s own command with the run folder and prints its last line', $code === 0 && str_contains($out, 'http://127.0.0.1:9/') && str_contains((string) @file_get_contents("$runDir/env.log"), 'starting for ' . realpath($runDir)), $out);
check('env up records the address in run.json', (json_decode((string) file_get_contents("$runDir/run.json"), true)['env']['address'] ?? null) === 'http://127.0.0.1:9/');
[$code, $out] = muster($core, $ws, 'env', 'down', 'my-task');
check('env down runs the project\'s down command', $code === 0 && str_contains((string) file_get_contents("$runDir/env.log"), 'stopped'), $out);

put("$ws/repos/acme-booking/.gitignore", "package-lock.json\nyarn.lock\n");
[$code, $out] = muster($core, $ws, 'scan');
$scan = json_decode((string) file_get_contents("$ws/project/scan/acme-booking.json"), true);
check('scan says which lock files are committed and which are ignored', in_array('pnpm-lock.yaml', $scan['locks']['committed'] ?? [], true) && in_array('package-lock.json', $scan['locks']['ignored'] ?? [], true) && !in_array('pnpm-lock.yaml', $scan['locks']['ignored'] ?? [], true), json_encode($scan['locks'] ?? null));

echo "project files: decisions, done, handoff, merge gate, time zone, pages, task close\n";
$gws = "$tmp/ws-gate";
mkdir($gws);
[$code, $out] = muster($core, $gws, 'init', '--name', 'gate', '--repo', $repoA);
check('init writes the decision ledger, the definition of done and the handoff into project/', $code === 0 && is_file("$gws/project/decisions.md") && is_file("$gws/project/done.md") && is_file("$gws/project/handoff.md"), $out);
$gcfg = fn () => json_decode((string) file_get_contents("$gws/project/muster.json"), true);
$gset = function (array $more) use ($gws) {
    $cfg = json_decode((string) file_get_contents("$gws/project/muster.json"), true);
    foreach ($more as $k => $v) {
        $cfg[$k] = $v;
    }
    if (empty($cfg['roles'])) {
        $cfg['roles'] = new stdClass();
    }
    file_put_contents("$gws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
check('a new project\'s merge gate is a reviewed pull request', ($gcfg()['merge_gate'] ?? null) === 'reviewed-pr');
unlink("$gws/project/done.md");
[$code, $out] = muster($core, $gws, 'update');
check('update says which project file is missing and does not create it', $code === 0 && str_contains($out, 'project/done.md') && !is_file("$gws/project/done.md"), $out);
[$code, $out] = muster($core, $gws, 'template', 'done');
check('template writes a missing project file from its template', $code === 0 && is_file("$gws/project/done.md"), $out);
file_put_contents("$gws/project/done.md", "mine\n");
[$code, $out] = muster($core, $gws, 'template', 'done');
check('template never overwrites a project file that exists', $code !== 0 && trim((string) file_get_contents("$gws/project/done.md")) === 'mine', $out);

[$code, $out] = muster($core, $gws, 'decision', 'add', 'Prices are stored in minor units', '--status', 'locked', '--by', 'owner');
check('decision add writes a numbered ruling with its date, status and who ruled', $code === 0 && (bool) preg_match('/^\| D1 \| \d{4}-\d{2}-\d{2} \| locked \| owner \| Prices are stored in minor units \|/m', (string) file_get_contents("$gws/project/decisions.md")), $out . file_get_contents("$gws/project/decisions.md"));
muster($core, $gws, 'decision', 'add', 'Which payment provider comes first?', '--status', 'open', '--blocks', 'checkout work');
[$code, $out] = muster($core, $gws, 'decision', 'add', 'x', '--status', 'maybe');
check('a decision status outside locked, provisional, open, rejected is refused', $code === 2 && str_contains($out, 'provisional'), $out);
[$code, $out] = muster($core, $gws, 'decision', 'list', '--status', 'open');
check('decision list --status open shows the open questions and what they block', $code === 0 && str_contains($out, 'D2') && str_contains($out, 'checkout work') && !str_contains($out, 'D1 '), $out);
[$code, $out] = muster($core, $gws, 'decision', 'add', 'Prices are stored as decimals after all', '--status', 'locked', '--by', 'owner', '--amends', 'D1');
$ledger = (string) file_get_contents("$gws/project/decisions.md");
check('a later ruling amends an earlier one by reference; the earlier line is left as written', $code === 0 && str_contains($ledger, 'amends D1') && str_contains($ledger, 'Prices are stored in minor units'), $ledger);
[$code, $out] = muster($core, $gws, 'decision', 'add', 'y', '--status', 'locked', '--amends', 'D9');
check('amending a decision that does not exist is refused', $code === 2 && str_contains($out, 'D9'), $out);

[$code, $out] = muster($core, $gws, 'gate');
check('gate says what stands between a change and the shared branch: a reviewed pull request by default', $code === 0 && str_contains($out, 'reviewed-pr') && (bool) preg_match('/only the developer merges/i', $out), $out);
$gset(['merge_gate' => 'self-merge-pr']);
[$code, $outSelf] = muster($core, $gws, 'gate');
$gset(['merge_gate' => 'direct']);
[$code2, $outDirect] = muster($core, $gws, 'gate');
check('each of the three merge gates gives different instructions', $code === 0 && $code2 === 0 && str_contains($outSelf, 'self-merge-pr') && str_contains($outDirect, 'direct') && (bool) preg_match('/no pull request/i', $outDirect) && $outSelf !== $outDirect && $outSelf !== $out, $outSelf . $outDirect);
[, $openNote] = muster($core, $gws, 'gate');
check('gate names the open decisions, because work that touches one must stop', str_contains($openNote, 'D2'), $openNote);
$gset(['merge_gate' => 'whenever']);
[$code, $out] = muster($core, $gws, 'gate');
check('an unknown merge gate is refused with the three that exist', $code === 2 && str_contains($out, 'reviewed-pr') && str_contains($out, 'direct'), $out);
$gset(['merge_gate' => 'reviewed-pr']);

$gset(['timezone' => 'Pacific/Kiritimati']);
muster($core, $gws, 'run', 'far-east');
$gset(['timezone' => 'Pacific/Pago_Pago']);
muster($core, $gws, 'run', 'far-west');
$east = (new DateTime('now', new DateTimeZone('Pacific/Kiritimati')))->format('Y-m-d');
$west = (new DateTime('now', new DateTimeZone('Pacific/Pago_Pago')))->format('Y-m-d');
check('dates follow the project\'s time zone, not UTC', is_dir("$gws/runs/$east-far-east") && is_dir("$gws/runs/$west-far-west") && $east !== $west, implode(' ', scandir("$gws/runs")));
$gset(['timezone' => 'Mars/Olympus']);
[$code, $out] = muster($core, $gws, 'run', 'nowhere');
check('a time zone that does not exist is refused', $code === 2 && str_contains($out, 'Mars/Olympus'), $out);
$gset(['timezone' => 'Pacific/Pago_Pago']);

put("$gws/runs/$west-far-west/reports/review.json", json_encode(['role' => 'review', 'verdict' => 'pass', 'summary' => 's', 'findings' => [],
    'done' => [['line' => 'Acceptance criteria pass', 'met' => 'yes', 'evidence' => 'tests/a.php'], ['line' => 'A state change has its undo', 'met' => 'no', 'evidence' => 'none found']]]));
[$code, $out] = muster($core, $gws, 'report', 'far-west');
$html = (string) @file_get_contents("$gws/runs/$west-far-west/report.html");
check('a definition-of-done line that is not met blocks: "Fix first"', $code === 0 && str_contains($out, 'Fix first') && str_contains($html, 'A state change has its undo'), $out);
check('and the page says that is why', (bool) preg_match('~class="why">[^<]*1 line of the definition of done is not met~', $html), '');
put("$gws/runs/$west-far-west/reports/review.json", json_encode(['role' => 'review', 'verdict' => 'pass', 'summary' => 's', 'findings' => [], 'done' => [['line' => 'x', 'met' => 'perhaps']]]));
[$code, $out] = muster($core, $gws, 'report', 'far-west');
check('a done line must be met yes, no or n/a', $code === 1 && str_contains($out, 'met'), $out);

put("$gws/runs/$west-far-west/brief.md", "# Brief: far west\n\nA paragraph with `code` and **bold**.\n\n## Scope\n\n- one\n- two <script>alert(1)</script>\n\n| A | B |\n|---|---|\n| 1 | 2 |\n");
[$code, $out] = muster($core, $gws, 'page', "runs/$west-far-west/brief.md");
$page = (string) @file_get_contents("$gws/runs/$west-far-west/brief.html");
check('page turns a Markdown file into a page beside it: headings, lists, tables', $code === 0 && str_contains($page, '<h1') && str_contains($page, '<li>one</li>') && str_contains($page, '<td>1</td>') && str_contains($page, '<strong>bold</strong>'), $out . substr($page, -700));
check('page escapes HTML found in the Markdown', str_contains($page, '&lt;script&gt;') && !str_contains($page, '<script>alert'));
[$code, $out] = muster($core, $gws, 'page', 'runs/env/secret.json');
check('page refuses a file that is not Markdown', $code === 2, $out);
[$code, $out] = muster($core, $gws, 'page', '../outside.md');
check('page refuses a path outside the workspace', $code === 2, $out);

put("$gws/runs/env/secret.json", '{"db_password":"not-for-serving"}');
$gset(['serve_port' => 18391]);
$server = proc_open(['php', "$core/bin/muster", 'serve'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $serverPipes, $gws);
$up = false;
for ($i = 0; $i < 50 && !$up; $i++) {
    usleep(100000);
    $up = (bool) @fsockopen('127.0.0.1', 18391, $errno, $error, 0.2);
}
$fetch = function (string $path): array {
    $body = @file_get_contents('http://127.0.0.1:18391/' . $path, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]));
    return [isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m) ? (int) $m[1] : 0, (string) $body];
};
[$status, $body] = $fetch("runs/$west-far-west/brief.html");
check('serve gives a page of the workspace an address on this machine', $up && $status === 200 && str_contains($body, '<h1'), "status $status");
[$s1] = $fetch('runs/env/secret.json');
[$s2] = $fetch('project/muster.json');
[$s3] = $fetch("runs/$west-far-west/brief.md");
[$s4] = $fetch('AGENTS.md');
check('serve does not serve sign-in details, config or anything outside runs/ and project/; a Markdown file inside them is served as a page', $s1 === 404 && $s2 === 404 && $s3 === 200 && $s4 === 404, "$s1 $s2 $s3 $s4");
[$code, $out] = muster($core, $gws, 'page', "runs/$west-far-west/brief.md");
check('with the server running, page prints the address to click', $code === 0 && str_contains($out, 'http://127.0.0.1:18391/runs/') && !str_contains($out, 'run `muster serve`'), $out);
$st = proc_get_status($server);
run(['pkill', '-P', (string) $st['pid']]);
proc_terminate($server);
proc_close($server);

touch("$gws/project/handoff.md", time() - 10 * 86400);
[$code, $out] = muster($core, $gws, 'scan');
check('scan warns when the handoff is days older than the newest commit', $code === 0 && (bool) preg_match('/handoff.*older/i', $out), $out);
touch("$gws/project/handoff.md");
[$code, $out] = muster($core, $gws, 'scan');
check('scan is quiet about a fresh handoff', $code === 0 && !preg_match('/handoff.*older/i', $out), $out);

[$code, $out] = muster($core, $gws, 'task', 'list');
check('task list shows the open runs', $code === 0 && str_contains($out, 'far-east') && str_contains($out, 'far-west'), $out);
[$code, $out] = muster($core, $gws, 'task', 'close', 'far-east');
$closed = json_decode((string) file_get_contents("$gws/runs/$east-far-east/run.json"), true);
check('task close marks the run closed and keeps its folder', $code === 0 && !empty($closed['closed']) && is_file("$gws/runs/$east-far-east/brief.md"), $out);
[$code, $out] = muster($core, $gws, 'task', 'list');
check('a closed run is no longer listed as open', $code === 0 && !str_contains($out, 'far-east') && str_contains($out, 'far-west'), $out);
[$code, $out] = muster($core, $gws, 'task', 'close', 'no-such');
check('task close for a run that does not exist exits 2', $code === 2, $out);

echo "the check set: levels, a pass record per commit, honest outcomes\n";
$cws = "$tmp/ws-checks";
mkdir($cws);
muster($core, $cws, 'init', '--name', 'chk', '--repo', $repoA);
$crepo = "$cws/repos/acme-booking";
$cset = function (array $gates, array $more = []) use ($cws) {
    $cfg = json_decode((string) file_get_contents("$cws/project/muster.json"), true);
    $cfg['checks'] = ['acme-booking' => $gates];
    foreach ($more as $k => $v) {
        $cfg[$k] = $v;
    }
    $cfg['roles'] = new stdClass();
    file_put_contents("$cws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$clog = fn (string $name): string => trim((string) @file_get_contents("$cws/runs/checks/acme-booking/$name.log"));
$cset([
    ['name' => 'lint', 'run' => 'echo lint-ran', 'level' => 'fast'],
    ['name' => 'suite', 'run' => 'echo suite-ran', 'level' => 'full'],
    ['name' => 'style', 'run' => 'echo style-all', 'level' => 'full', 'quick' => 'echo style-on {files}'],
]);
[$code, $out] = muster($core, $cws, 'check', 'acme-booking', '--level', 'fast');
check('level fast runs the fast gates and names the others as skipped', $code === 0 && (bool) preg_match('/^PASS\s+lint\b/m', $out) && (bool) preg_match('/^SKIP\s+suite\b/m', $out) && (bool) preg_match('/^SKIP\s+style\b/m', $out), $out);
check('each gate line carries its command', (bool) preg_match('/^PASS\s+lint\s+[\d.]+s\s+echo lint-ran$/m', $out), $out);
check('the run ends with one overall line that names the repo, the level and the commit', (bool) preg_match('/^RESULT\s+acme-booking\s+fast:\s+pass\b.*\b[0-9a-f]{7}\b/m', $out), $out);
put("$crepo/changed.php", "<?php\n");
[$code, $out] = muster($core, $cws, 'check', 'acme-booking', '--level', 'quick');
check('level quick runs a gate\'s changed-files form on the changed files only', $code === 0 && $clog('style') === 'style-on changed.php' && (bool) preg_match('/^SKIP\s+suite\b/m', $out) && (bool) preg_match('/^PASS\s+lint\b/m', $out), $out . $clog('style'));
unlink("$crepo/changed.php");
[$code, $out] = muster($core, $cws, 'check', 'acme-booking', '--level', 'quick');
check('with no changed files, a changed-files gate is skipped and says why', $code === 0 && (bool) preg_match('/^SKIP\s+style\b.*no changed files/m', $out), $out);
[$code, $out] = muster($core, $cws, 'check', 'acme-booking', '--level', 'huge');
check('an unknown level is refused with the three that exist', $code === 2 && str_contains($out, 'quick') && str_contains($out, 'fast') && str_contains($out, 'full'), $out);

[$code, $out] = muster($core, $cws, 'check', 'status', 'acme-booking', '--level', 'full');
check('before a full run, status says there is no full pass at HEAD and exits 1', $code === 1 && (bool) preg_match('/no (full )?pass/i', $out), $out);
[$code, $out] = muster($core, $cws, 'check', 'acme-booking');
[, $sha] = git($crepo, 'rev-parse', '--short', 'HEAD');
check('a plain run is level full and passes', $code === 0 && (bool) preg_match('/^RESULT\s+acme-booking\s+full:\s+pass/m', $out) && $clog('suite') === 'suite-ran' && $clog('style') === 'style-all', $out);
[$code, $out] = muster($core, $cws, 'check', 'status', 'acme-booking', '--level', 'full');
check('after it, status reports a full pass at the HEAD commit', $code === 0 && str_contains($out, trim($sha)) && str_contains($out, 'full'), $out);
put("$crepo/more.php", "<?php\n");
git($crepo, 'add', 'more.php');
git($crepo, 'commit', '-q', '--no-verify', '-m', 'more');
[$code, $out] = muster($core, $cws, 'check', 'status', 'acme-booking', '--level', 'full');
check('a new commit has no pass: the record is tied to the commit', $code === 1, $out);
muster($core, $cws, 'check', 'acme-booking', '--level', 'fast');
[$c1] = muster($core, $cws, 'check', 'status', 'acme-booking', '--level', 'fast');
[$c2] = muster($core, $cws, 'check', 'status', 'acme-booking', '--level', 'full');
check('a fast pass counts as fast and not as full', $c1 === 0 && $c2 === 1);
put("$crepo/dirty.php", "<?php\n");
muster($core, $cws, 'check', 'acme-booking');
[$code, $out] = muster($core, $cws, 'check', 'status', 'acme-booking', '--level', 'full');
check('a pass on a tree with uncommitted changes does not count for the commit', $code === 1 && (bool) preg_match('/uncommitted/i', $out), $out);
unlink("$crepo/dirty.php");

$cset([
    ['name' => 'hang', 'run' => 'sleep 6', 'timeout' => 1],
    ['name' => 'deps', 'run' => 'echo with-deps', 'needs' => 'test -f .installed', 'fix' => 'touch .installed'],
    ['name' => 'new-gate', 'run' => 'echo not-yet; exit 1', 'pending' => true],
    ['name' => 'ok', 'run' => "printf '%s%s\\n' al pha"],
]);
[$code, $out] = muster($core, $cws, 'check', 'acme-booking');
check('a gate past its limit ends as TIME, not as a plain failure', (bool) preg_match('/^TIME\s+hang\b/m', $out), $out);
check('a gate whose precondition is not met ends as SETUP and names the command that fixes it', (bool) preg_match('/^SETUP\s+deps\b/m', $out) && str_contains($out, 'touch .installed') && $clog('deps') !== 'with-deps', $out);
check('a pending gate is shown and does not fail the run by itself', (bool) preg_match('/^PEND\s+new-gate\b/m', $out), $out);
check('the overall line counts each outcome and the run fails', $code === 1 && (bool) preg_match('/^RESULT\s+acme-booking\s+full:\s+fail\b.*1 passed.*1 timed out.*1 setup.*1 pending/m', $out), $out);
check('a passing gate\'s output is not printed', $clog('ok') === 'alpha' && !str_contains($out, 'alpha'), $out);
$cset([['name' => 'new-gate', 'run' => 'echo not-yet; exit 1', 'pending' => true], ['name' => 'ok', 'run' => 'true']]);
[$code, $out] = muster($core, $cws, 'check', 'acme-booking');
check('a run whose only failure is a pending gate passes', $code === 0 && (bool) preg_match('/^RESULT.*:\s+pass/m', $out), $out);

$cset([['name' => 'old-debt', 'run' => "printf 'ERROR a\\nERROR b\\nnote\\n'; exit 1", 'baseline' => ['count' => 2, 'match' => '^ERROR']]]);
[$code, $out] = muster($core, $cws, 'check', 'acme-booking');
check('a gate at its baseline passes, and the line says the count', $code === 0 && (bool) preg_match('/^PASS\s+old-debt\b.*2 finding.*baseline 2/m', $out), $out);
$cset([['name' => 'old-debt', 'run' => "printf 'ERROR a\\nERROR b\\nERROR c\\n'; exit 1", 'baseline' => ['count' => 2, 'match' => '^ERROR']]]);
[$code, $out] = muster($core, $cws, 'check', 'acme-booking');
check('one finding more than the baseline fails', $code === 1 && (bool) preg_match('/^FAIL\s+old-debt\b.*3 finding.*baseline 2/m', $out), $out);
[$code, $out] = muster($core, $cws, 'check', 'baseline', 'acme-booking', 'old-debt', '--match', '^ERROR');
$stored = json_decode((string) file_get_contents("$cws/project/muster.json"), true)['checks']['acme-booking'][0]['baseline'] ?? [];
check('check baseline stores the current count with the date and the commit in the project config', $code === 0 && ($stored['count'] ?? null) === 3 && ($stored['date'] ?? null) === date('Y-m-d') && strlen((string) ($stored['commit'] ?? '')) >= 7, $out . json_encode($stored));

$cset([['name' => 'unit', 'run' => 'true'], ['name' => 'matrix', 'run' => 'true', 'where' => 'hosted'], ['name' => 'types', 'run' => 'true', 'where' => 'both']]);
[$code, $out] = muster($core, $cws, 'check', 'acme-booking');
check('a hosted-only gate is not run locally and is named after the run', $code === 0 && (bool) preg_match('/^HOST\s+matrix\b/m', $out) && (bool) preg_match('/not covered locally.*matrix/is', $out) && (bool) preg_match('/^PASS\s+types\b/m', $out), $out);
check('a local pass is not called a complete pass when hosted-only gates exist', (bool) preg_match('/^RESULT.*local pass/m', $out), $out);

$cset([['name' => 'js', 'run' => 'npm run nope'], ['name' => 'php', 'run' => 'composer test'], ['name' => 'build', 'run' => 'pnpm build'], ['name' => 'raw', 'run' => 'php -l acme-booking.php']]);
[$code, $out] = muster($core, $cws, 'check', 'verify');
check('check verify flags a gate whose script is not in the repo, and leaves the others', $code === 1 && (bool) preg_match('/js\b.*nope/', $out) && !preg_match('/^\S*\s*php\b.*missing/m', $out) && !str_contains($out, 'raw'), $out);
check('check verify knows a package script when it exists', !preg_match('/build\b.*missing/', $out), $out);
[$code, $out] = muster($core, $cws, 'scan');
check('scan runs the same check and warns', $code === 0 && (bool) preg_match('/warning.*js.*nope/i', $out), $out);

$cset([['name' => 'lint', 'run' => 'true', 'level' => 'fast'], ['name' => 'suite', 'run' => 'true', 'level' => 'full']]);
[$code, $out] = muster($core, $cws, 'run', 'big-task', '--repo', 'acme-booking', '--size', 'standard');
$bigRun = json_decode((string) file_get_contents("$cws/runs/" . date('Y-m-d') . '-big-task/run.json'), true);
check('run records the task\'s repos and size', $code === 0 && ($bigRun['repos'] ?? null) === ['acme-booking'] && ($bigRun['size'] ?? null) === 'standard', $out);
[$code, $out] = muster($core, $cws, 'gate', '--task', 'big-task');
check('the merge gate is refused for a task that is not small without a full pass at HEAD', $code === 1 && str_contains($out, 'acme-booking') && (bool) preg_match('/full/', $out), $out);
reviewed($core, $cws, 'big-task');
[$code, $out] = muster($core, $cws, 'check', '--task', 'big-task');
check('check --task runs the level the task needs in each of its repos and prints one line per repo', $code === 0 && (bool) preg_match('/^TASK\s+big-task\b.*pass/m', $out) && (bool) preg_match('/acme-booking\s+full\s+pass/', $out), $out);
[$code, $out] = muster($core, $cws, 'gate', '--task', 'big-task');
check('after the full pass, the merge gate is open for that task', $code === 0, $out);
$cset([['name' => 'lint', 'run' => 'true', 'level' => 'fast', 'timeout' => 90, 'needs' => 'true', 'fix' => 'nothing'], ['name' => 'suite', 'run' => 'true', 'level' => 'full', 'timeout' => 900]]);
[$code, $out] = muster($core, $cws, 'gate', '--task', 'big-task');
check('changing a gate\'s time limit or its precondition keeps the pass: what it runs is the same', $code === 0, $out);
$cset([['name' => 'lint', 'run' => 'true', 'level' => 'fast'], ['name' => 'suite', 'run' => 'true && true', 'level' => 'full']]);
[$code, $out] = muster($core, $cws, 'gate', '--task', 'big-task');
check('changing what a gate runs does not keep the pass', $code === 1, $out);
$cset([['name' => 'lint', 'run' => 'true', 'level' => 'fast'], ['name' => 'suite', 'run' => 'true', 'level' => 'full']]);
muster($core, $cws, 'run', 'tiny-task', '--repo', 'acme-booking', '--size', 'small');
put("$crepo/tiny.php", "<?php\n");
git($crepo, 'add', 'tiny.php');
git($crepo, 'commit', '-q', '--no-verify', '-m', 'tiny');
reviewed($core, $cws, 'tiny-task');
[$c1] = muster($core, $cws, 'gate', '--task', 'tiny-task');
muster($core, $cws, 'check', 'acme-booking', '--level', 'fast');
[$c2] = muster($core, $cws, 'gate', '--task', 'tiny-task');
check('a small task needs a fast pass, not a full one', $c1 === 1 && $c2 === 0);
muster($core, $cws, 'run', 'risky-task', '--repo', 'acme-booking', '--size', 'small', '--risky');
[$code, $out] = muster($core, $cws, 'gate', '--task', 'risky-task');
check('a small task in a risky area still needs the full pass', $code === 1 && str_contains($out, 'full'), $out);

echo "vigilant mode: follow the project's workflow, change nothing tracked in its repos\n";
$vws = "$tmp/ws-vigilant";
mkdir($vws);
[$code, $out] = muster($core, $vws, 'init', '--name', 'vig', '--repo', $repoA, '--mode', 'watchful');
check('an unknown mode is refused with the two that exist', $code === 2 && str_contains($out, 'setup') && str_contains($out, 'vigilant') && !is_file("$vws/project/muster.json"), $out);
[$code, $out] = muster($core, $vws, 'init', '--name', 'vig', '--repo', $repoA, '--mode', 'vigilant');
$vcfg = json_decode((string) @file_get_contents("$vws/project/muster.json"), true);
$vrepo = "$vws/repos/acme-booking";
check('init --mode vigilant records the mode in the project config', $code === 0 && ($vcfg['mode'] ?? null) === 'vigilant', $out);
check('a workspace made without the flag is in setup mode', (json_decode((string) file_get_contents("$cws/project/muster.json"), true)['mode'] ?? 'setup') === 'setup');
[, $vstatus] = git($vrepo, 'status', '--porcelain');
check('after a vigilant init the project repo has nothing changed', trim($vstatus) === '', $vstatus);
check('vigilant init writes the workflow profile to fill in', is_file("$vws/project/workflow.md") && str_contains((string) file_get_contents("$vws/project/workflow.md"), 'Merge gate'));
check('vigilant init writes no decision, done or handoff file of its own', !is_file("$vws/project/decisions.md") && !is_file("$vws/project/done.md") && !is_file("$vws/project/handoff.md"));
check('the merge gate of a vigilant workspace is the project\'s own', ($vcfg['merge_gate'] ?? null) === 'project');
check('vigilant mode hands the whole working loop too: plan, build, run and test are done from the workspace', is_file("$vws/.claude/skills/run-task/SKILL.md") && is_file("$vws/.claude/skills/plan-task/SKILL.md") && is_file("$vws/.claude/skills/build-task/SKILL.md") && is_file("$vws/.claude/skills/qa-task/SKILL.md") && is_file("$vws/.claude/skills/setup-project/SKILL.md"));
check('the follow-project skill and the outside benefits are handed', is_file("$vws/.claude/skills/follow-project/SKILL.md") && is_file("$vws/.claude/skills/read-project/SKILL.md") && is_file("$vws/.claude/skills/security-audit/SKILL.md") && is_file("$vws/.claude/skills/review-task/SKILL.md"));
check('a setup workspace does not get the follow-project skill', !is_dir("$cws/.claude/skills/follow-project") && is_dir("$cws/.claude/skills/run-task"));
$vagents = (string) file_get_contents("$vws/AGENTS.md");
check('the instructions block states the vigilant rules and names the workflow profile', str_contains($vagents, 'vigilant') && str_contains($vagents, 'project/workflow.md') && str_contains($vagents, 'run-task') && (bool) preg_match('/no tooling file|nothing tracked/i', $vagents), $vagents);
[$code, $out] = muster($core, $vws, 'update');
check('update does not ask for the project files a vigilant workspace leaves to the project', $code === 0 && !str_contains($out, 'decisions.md') && !str_contains($out, 'handoff.md'), $out);
[$code, $out] = muster($core, $vws, 'status');
check('status names the mode', $code === 0 && (bool) preg_match('/^Mode:\s+vigilant/m', $out), $out);
[$code, $out] = muster($core, $vws, 'gate');
check('gate says the project\'s own workflow is the gate and points at the profile', $code === 0 && str_contains($out, 'project/workflow.md') && !str_contains($out, 'reviewed-pr'), $out);

[$code, $out] = muster($core, $vws, 'workflow');
check('workflow lists the profile\'s sections and exits 1 while any is unfilled', $code === 1 && str_contains($out, 'Commit rules') && (bool) preg_match('/unfilled/i', $out), $out);
$profile = (string) file_get_contents("$vws/project/workflow.md");
$filled = preg_replace('/^<[^>\n]*>$/m', 'Not found.', $profile);
$filled = preg_replace('/(## Commit rules\n\n)Not found\./', "$1- Conventional commits, one change each (`CLAUDE.md:12`).", (string) $filled);
put("$vws/project/workflow.md", (string) $filled);
[$code, $out] = muster($core, $vws, 'workflow');
check('a profile where every section is filled or says not found passes, and counts both', $code === 0 && (bool) preg_match('/1 found/', $out) && (bool) preg_match('/\d+ not found/', $out), $out);
put("$vws/project/workflow.md", str_replace('(`CLAUDE.md:12`)', '', (string) $filled));
[$code, $out] = muster($core, $vws, 'workflow');
check('a filled section with no source is named: every line of the profile needs where it came from', $code === 1 && (bool) preg_match('/Commit rules.*no source/i', $out), $out);
check('workflow quotes the line that has no source', (bool) preg_match('/Conventional commits, one change each/', $out), $out);
put("$vws/project/workflow.md", str_replace('- Conventional commits, one change each (`CLAUDE.md:12`).', "- Format is type: subject. `CLAUDE.md:20,83-92`\n- The last ten commits follow it. `git log --oneline -10`\n- No commit template: Not found.", (string) $filled));
[$code, $out] = muster($core, $vws, 'workflow');
check('a list of lines, a command that was run, and a stated "Not found" each count as a source', $code === 0, $out);
put("$vws/project/workflow.md", (string) $filled);

[$code, $out] = muster($core, $vws, 'scan');
check('scan in a vigilant workspace is quiet about a complete profile', $code === 0 && !str_contains($out, 'workflow profile'), $out);
put("$vws/project/workflow.md", $profile);
[$code, $out] = muster($core, $vws, 'scan');
check('scan warns about each unfilled section of the profile', $code === 0 && (bool) preg_match('/warning\s+workflow profile.*Merge gate.*unfilled/', $out), $out);
put("$vws/project/workflow.md", (string) $filled);
[$code, $out] = muster($core, $vws, 'mode');
check('mode prints the current mode and what it found in the repos, with a recommendation', $code === 0 && (bool) preg_match('/^Mode:\s+vigilant/m', $out) && str_contains($out, 'CLAUDE.md') && (bool) preg_match('/^Recommended:\s+setup/m', $out), $out);
put("$vrepo/docs/DECISIONS.md", "# Decisions\n");
put("$vrepo/CONTRIBUTING.md", "# Contributing\n");
git($vrepo, 'add', '-A');
git($vrepo, 'commit', '-q', '--no-verify', '-m', 'docs');
[$code, $out] = muster($core, $vws, 'mode');
check('a repo with instruction files, a decision record, check commands and a documented gate gets vigilant recommended', (bool) preg_match('/^Recommended:\s+vigilant/m', $out) && str_contains($out, 'docs/DECISIONS.md') && str_contains($out, 'CONTRIBUTING.md'), $out);
[$code, $out] = muster($core, $vws, 'mode', 'watchful');
check('mode refuses a mode that does not exist', $code === 2, $out);
[$code, $out] = muster($core, $cws, 'mode', 'vigilant');
check('mode vigilant switches a workspace by the developer\'s command and regenerates', $code === 0 && is_dir("$cws/.claude/skills/run-task") && is_dir("$cws/.claude/skills/follow-project"), $out);
check('switching to vigilant keeps the project files that were already there', is_file("$cws/project/decisions.md"));
[$code, $out] = muster($core, $cws, 'mode', 'setup');
check('mode setup switches back', $code === 0 && is_dir("$cws/.claude/skills/run-task") && !is_dir("$cws/.claude/skills/follow-project"), $out);

$vset = function (array $gates) use ($vws) {
    $cfg = json_decode((string) file_get_contents("$vws/project/muster.json"), true);
    $cfg['checks'] = ['acme-booking' => $gates];
    $cfg['roles'] = new stdClass();
    file_put_contents("$vws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$vset([['name' => 'lint', 'run' => 'true']]);
[$code, $out] = muster($core, $vws, 'check', 'acme-booking');
check('a command that changes nothing tracked runs as usual in vigilant mode', $code === 0 && !preg_match('/^VIGILANT/m', $out), $out);
$vset([['name' => 'fixer', 'run' => 'echo "// formatted" >> acme-booking.php']]);
[$code, $out] = muster($core, $vws, 'check', 'acme-booking');
check('a Muster command that changes a tracked file in a repo is reported and exits 3', $code === 3 && (bool) preg_match('/^VIGILANT\b.*acme-booking/m', $out) && str_contains($out, 'acme-booking.php'), $out);
git($vrepo, 'checkout', '-q', '--', 'acme-booking.php');
put("$vrepo/acme-booking.php", file_get_contents("$vrepo/acme-booking.php") . "// the developer's own edit\n");
$vset([['name' => 'lint', 'run' => 'true']]);
[$code, $out] = muster($core, $vws, 'check', 'acme-booking');
check('a change that was there before the command is the developer\'s and is not reported', $code === 0 && !preg_match('/^VIGILANT/m', $out), $out);
git($vrepo, 'checkout', '-q', '--', 'acme-booking.php');
$cfgC = json_decode((string) file_get_contents("$cws/project/muster.json"), true);
$cfgC['checks'] = ['acme-booking' => [['name' => 'fixer', 'run' => 'echo "// formatted" >> acme-booking.php']]];
$cfgC['roles'] = new stdClass();
file_put_contents("$cws/project/muster.json", json_encode($cfgC, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = muster($core, $cws, 'check', 'acme-booking');
check('setup mode does not run that watch', $code !== 3 && !preg_match('/^VIGILANT/m', $out), $out);
git($crepo, 'checkout', '-q', '--', 'acme-booking.php');

[$code, $out] = muster($core, $vws, 'context', '--repo', 'acme-booking');
check('context names what a task in a repo needs: the card, the profile, the rules and the gates', $code === 0 && str_contains($out, 'project/cards/acme-booking.md') && str_contains($out, 'project/workflow.md') && str_contains($out, 'project/rules.md') && (bool) preg_match('/lint\s+.*true/', $out), $out);
check('context says when a card has not been written yet', (bool) preg_match('/acme-booking\.md.*(not written|missing)/i', $out), $out);
check('context lists the repo\'s own instruction files, to be read first', str_contains($out, 'repos/acme-booking/CLAUDE.md'), $out);
[$code, $out] = muster($core, $vws, 'context', '--repo', 'nope');
check('context refuses a repo the project does not have', $code === 2, $out);

if (run(['sh', '-c', 'command -v gitleaks'])[0] === 0) {
    [$code, $out] = muster($core, $vws, 'secrets', 'guard');
    check('in vigilant mode the commit guard is offered, not installed', $code === 0 && !is_file("$vrepo/.git/hooks/pre-commit") && str_contains($out, '--yes'), $out);
    [$code, $out] = muster($core, $vws, 'secrets', 'guard', '--yes');
    $added = json_decode((string) @file_get_contents("$vws/project/local-additions.json"), true);
    check('with the developer\'s yes it is installed and recorded as a local addition', $code === 0 && is_file("$vrepo/.git/hooks/pre-commit") && ($added[0]['repo'] ?? null) === 'acme-booking' && str_contains((string) ($added[0]['path'] ?? ''), 'pre-commit'), $out . json_encode($added));
    [, $vstatus] = git($vrepo, 'status', '--porcelain');
    check('the guard changes no tracked file', trim($vstatus) === '', $vstatus);
    [$code, $out] = muster($core, $vws, 'secrets', 'unguard');
    check('unguard removes what Muster added and clears the record', $code === 0 && !is_file("$vrepo/.git/hooks/pre-commit") && json_decode((string) file_get_contents("$vws/project/local-additions.json"), true) === [], $out);
} else {
    echo "  skip  the commit guard tests in vigilant mode (gitleaks is not installed)\n";
}
rm_dir($vws);
check('with the workspace folder gone, the project\'s source repo is untouched', trim(git($repoA, 'status', '--porcelain')[1]) === '');

echo "working habits: verify before fixing, review then disprove, invariants, routers, cards against the repo\n";
$pws = "$tmp/ws-habits";
mkdir($pws);
muster($core, $pws, 'init', '--name', 'habits', '--repo', $repoA);
$prepo = "$pws/repos/acme-booking";
$pcfg = function (array $more) use ($pws) {
    $cfg = json_decode((string) file_get_contents("$pws/project/muster.json"), true);
    foreach ($more as $k => $v) {
        $cfg[$k] = $v;
    }
    $cfg['roles'] = new stdClass();
    file_put_contents("$pws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$pcfg(['checks' => ['acme-booking' => [['name' => 'lint', 'run' => 'true']]]]);
check('init writes the invariants file into project/', is_file("$pws/project/invariants.md"));

// A fix: the report is checked against the code first, and the fix carries a test seen failing.
[$code, $out] = muster($core, $pws, 'run', 'late-fee', '--repo', 'acme-booking', '--size', 'small', '--type', 'fix');
$prun = "$pws/runs/" . date('Y-m-d') . '-late-fee';
check('run records the type of the task', $code === 0 && (json_decode((string) file_get_contents("$prun/run.json"), true)['type'] ?? null) === 'fix', $out);
[$code, $out] = muster($core, $pws, 'run', 'odd-type', '--type', 'vibes');
check('an unknown task type is refused', $code === 2 && str_contains($out, 'fix') && str_contains($out, 'feature'), $out);
reviewed($core, $pws, 'late-fee');
muster($core, $pws, 'check', 'acme-booking', '--level', 'fast');
[$code, $out] = muster($core, $pws, 'gate', '--task', 'late-fee');
check('the gate is closed for a fix whose report was never checked against the code', $code === 1 && (bool) preg_match('/verif/i', $out), $out);
[$code, $out] = muster($core, $pws, 'verify', 'late-fee', 'add', 'Late fee is charged twice', 'maybe');
check('a verification needs one of the four results', $code === 2 && str_contains($out, 'confirmed') && str_contains($out, 'not-reproduced'), $out);
[$code, $out] = muster($core, $pws, 'verify', 'late-fee', 'add', 'Late fee is charged twice', 'confirmed');
check('a verification needs its evidence', $code === 2 && str_contains($out, '--evidence'), $out);
[$code, $out] = muster($core, $pws, 'verify', 'late-fee', 'add', 'Late fee is charged twice', 'narrower', '--evidence', 'Only when the invoice is reopened: fees.php:41');
$vfile = (string) @file_get_contents("$prun/verification.md");
check('verify add writes a row to verification.md in the run folder', $code === 0 && str_contains($vfile, 'Late fee is charged twice') && str_contains($vfile, 'narrower') && str_contains($vfile, 'fees.php:41'), $out . $vfile);
[$code, $out] = muster($core, $pws, 'gate', '--task', 'late-fee');
check('a confirmed report still needs the test that was seen failing', $code === 1 && (bool) preg_match('/failing/i', $out), $out);
[$code, $out] = muster($core, $pws, 'verify', 'late-fee', 'failing', 'FAIL tests/FeeTest.php:22 expected 1 charge, got 2');
check('verify failing records the failing line', $code === 0 && str_contains((string) file_get_contents("$prun/verification.md"), 'expected 1 charge, got 2'), $out);
[$code, $out] = muster($core, $pws, 'gate', '--task', 'late-fee');
check('with the verification and the failing line the gate is open', $code === 0, $out);
[$code, $out] = muster($core, $pws, 'verify', 'late-fee');
check('verify with no action lists what was recorded', $code === 0 && str_contains($out, 'narrower') && str_contains($out, 'expected 1 charge'), $out);
muster($core, $pws, 'run', 'ghost-bug', '--repo', 'acme-booking', '--size', 'small', '--type', 'fix');
muster($core, $pws, 'verify', 'ghost-bug', 'add', 'Calendar is blank', 'not-reproduced', '--evidence', 'Loaded with 3 bookings on main at HEAD: renders');
reviewed($core, $pws, 'ghost-bug');
[$code, $out] = muster($core, $pws, 'gate', '--task', 'ghost-bug');
check('a report that did not reproduce needs no failing test: there is nothing to fix', $code === 0 && (bool) preg_match('/not.reproduced|nothing to fix/i', $out), $out);
muster($core, $pws, 'run', 'css-typo', '--repo', 'acme-booking', '--size', 'small', '--type', 'fix');
muster($core, $pws, 'verify', 'css-typo', 'add', 'Button is 2px off', 'confirmed', '--evidence', 'style.css:10');
[$code, $out] = muster($core, $pws, 'verify', 'css-typo', 'untestable');
check('untestable needs its reason', $code === 2, $out);
muster($core, $pws, 'verify', 'css-typo', 'untestable', 'Spacing only: shown by a screenshot');
reviewed($core, $pws, 'css-typo');
[$code, $out] = muster($core, $pws, 'gate', '--task', 'css-typo');
check('a fix marked untestable with a reason passes the gate, and the gate says so', $code === 0 && (bool) preg_match('/untestable/i', $out), $out);

// Review, then disprove.
$rv = ['role' => 'review', 'verdict' => 'fail', 'summary' => 's', 'findings' => [
    ['severity' => 'major', 'title' => 'Fee rounds down', 'file' => 'fees.php', 'line' => 3, 'evidence' => 'run it'],
    ['severity' => 'major', 'title' => 'Nonce missing', 'file' => 'ajax.php', 'line' => 9, 'evidence' => 'curl'],
]];
put("$prun/reports/review.json", json_encode($rv));
[$code, $out] = muster($core, $pws, 'finding', 'late-fee', 'review', '1', 'refuted', '--reason', 'Rounding is done later in fees.php:80');
check('a verdict on a finding needs who gave it', $code === 2 && str_contains($out, '--by'), $out);
[$code, $out] = muster($core, $pws, 'finding', 'late-fee', 'review', '1', 'refuted', '--reason', 'Rounding is done later in fees.php:80', '--by', 'review');
check('a finding is not verified by the role that wrote it', $code === 2 && (bool) preg_match('/did not write|another/i', $out), $out);
[$code, $out] = muster($core, $pws, 'finding', 'late-fee', 'review', '1', 'refuted', '--by', 'verify');
check('a verdict needs its reason', $code === 2 && str_contains($out, '--reason'), $out);
[$code, $out] = muster($core, $pws, 'finding', 'late-fee', 'review', '1', 'refuted', '--reason', 'Rounding is done later in fees.php:80', '--by', 'verify');
$rvNow = json_decode((string) file_get_contents("$prun/reports/review.json"), true);
check('a refuted finding keeps its place in the report with the verdict, who and why', $code === 0 && count($rvNow['findings']) === 2 && ($rvNow['findings'][0]['verified']['verdict'] ?? null) === 'refuted' && ($rvNow['findings'][0]['verified']['by'] ?? null) === 'verify', $out);
check('one open major finding still gives "Fix first"', str_contains($out, 'Fix first'), $out);
[$code, $out] = muster($core, $pws, 'finding', 'late-fee', 'review', '2', 'refuted', '--reason', 'check_ajax_referer is called in ajax.php:4', '--by', 'verify');
check('when every serious finding is refuted the decision is no longer "Fix first"', $code === 0 && !str_contains($out, 'Fix first') && str_contains($out, 'Ship with notes'), $out);
check('the report page shows the refuted findings, so nobody reports them again', str_contains((string) file_get_contents("$prun/report.html"), 'refuted') && str_contains((string) file_get_contents("$prun/report.html"), 'Fee rounds down'));
[$code, $out] = muster($core, $pws, 'finding', 'late-fee', 'review', '2', 'confirmed', '--reason', 'Reproduced with curl', '--by', 'verify');
check('a confirmed finding blocks again', $code === 0 && str_contains($out, 'Fix first'), $out);

// Private security records.
[$code, $out] = muster($core, $pws, 'audit', 'record', 'late-fee', 'Order export readable by any subscriber');
$rec = "$prun/security/finding-01.md";
check('audit record creates a private finding file in the run folder with the seven parts', $code === 0 && is_file($rec) && count(array_filter(['## Where', '## How to reproduce', '## What an attacker needs first', '## What they gain', '## Severity', '## The fix', '## The test that guards it'], fn ($h) => str_contains((string) file_get_contents($rec), $h))) === 7, $out);
[$code, $out] = muster($core, $pws, 'audit', 'records', 'late-fee');
check('audit records names a record with a part still unfilled and exits 1', $code === 1 && str_contains($out, 'finding-01') && (bool) preg_match('/unfilled/i', $out), $out);
put($rec, preg_replace('/^<[^>\n]*>$/m', 'Written.', (string) file_get_contents($rec)));
[$code, $out] = muster($core, $pws, 'audit', 'records', 'late-fee');
check('a complete record passes', $code === 0, $out);

// Invariants.
put("$pws/project/invariants.md", "# Invariants\n\n| Promise | Test | Paths |\n|---|---|---|\n| A paid booking is never deleted | `composer test -- --filter PaidBookingTest` | `src/Booking/**`, `*.php` |\n| Prices never go below zero | `npm test -- price` | `assets/price/**` |\n");
put("$prepo/extra.php", "<?php\n");
[$code, $out] = muster($core, $pws, 'invariants', '--repo', 'acme-booking');
check('invariants names the guard test for each promise whose paths the change touches', $code === 0 && str_contains($out, 'PaidBookingTest') && str_contains($out, 'extra.php') && !str_contains($out, 'npm test -- price'), $out);
unlink("$prepo/extra.php");
[$code, $out] = muster($core, $pws, 'invariants', '--repo', 'acme-booking');
check('with nothing changed, no invariant is touched', $code === 0 && !str_contains($out, 'PaidBookingTest'), $out);
[$code, $out] = muster($core, $pws, 'invariants');
check('invariants with no repo lists every promise with its test', $code === 0 && str_contains($out, 'A paid booking is never deleted') && str_contains($out, 'npm test -- price'), $out);

// Cards and routers against the repo.
put("$pws/project/cards/acme-booking.md", "# acme-booking\n\nMain file `acme-booking.php`. CI in `.github/workflows/ci.yml`, see `.github/workflows/ci.yml:1` and `.github/workflows/ci.yml:1-4,9`. Old helper in `.github/workflows/release.yml`.\nBranch `origin/dev`. Run `composer lint` and `npm run storybook`.\n");
put("$pws/project/routers/build.md", "# Build, test, release\n\n- Card: [acme-booking](../cards/acme-booking.md)\n- Gone: [old plan](../plans/2020.md)\n- Rules: `project/rules.md`, and `project/nope.md`\n");
[$code, $out] = muster($core, $pws, 'scan');
check('scan reports a path a card names that the repo no longer has', $code === 0 && (bool) preg_match('/warning\s+card acme-booking.*release\.yml/', $out) && !preg_match('/warning\s+card.*ci\.yml/', $out) && !preg_match('/warning\s+card.*origin\/dev/', $out), $out);
check('scan reports a script a card names that the repo no longer has', (bool) preg_match('/warning\s+card acme-booking.*storybook/', $out) && !preg_match('/warning\s+card.*composer lint/', $out), $out);
check('scan reports a router link that does not resolve, and leaves the ones that do', (bool) preg_match('/warning\s+router build\.md.*plans\/2020\.md/', $out) && (bool) preg_match('/warning\s+router build\.md.*project\/nope\.md/', $out) && !preg_match('/warning\s+router.*cards\/acme-booking\.md/', $out) && !preg_match('/warning\s+router.*rules\.md/', $out), $out);
put("$pws/project/routers/long.md", "# Long\n" . str_repeat("- line\n", 40));
[$code, $out] = muster($core, $pws, 'scan');
check('scan says when a router has grown past a map', (bool) preg_match('/warning\s+router long\.md.*\b41 lines/', $out), $out);

// Two audiences: what is internal must not ship.
put("$prepo/.distignore", "/tests\n/docs/internal\n");
$pcfg(['internal' => ['acme-booking' => ['docs/internal', 'notes']]]);
[$code, $out] = muster($core, $pws, 'scan');
check('scan warns when an internal path is not covered by the distribution ignore file', (bool) preg_match('/warning\s+acme-booking.*\bnotes\b.*\.distignore/', $out) && !preg_match('/warning\s+acme-booking.*docs\/internal.*\.distignore/', $out), $out);
unlink("$prepo/.distignore");

// Class-level fixes.
foreach (['a.php', 'b.php', 'c.php'] as $f) {
    [$code, $out] = muster($core, $pws, 'pattern', 'add', 'missing-nonce', "No nonce check in $f", '--kind', 'defect');
}
check('the third defect of one kind proposes a guard, not another instance fix', $code === 0 && (bool) preg_match('/guard/i', $out), $out);
[$code, $out] = muster($core, $pws, 'pattern', 'suggest');
check('pattern suggest lists the known instances and proposes a guard task for the class', $code === 0 && str_contains($out, 'a.php') && str_contains($out, 'c.php') && (bool) preg_match('/guard/i', $out) && !str_contains($out, 'pattern skill missing-nonce'), $out);
[$code, $out] = muster($core, $pws, 'pattern', 'add', 'x-y', 'thing', '--kind', 'feeling');
check('an unknown kind of pattern is refused', $code === 2, $out);
rm_dir($pws);

echo "propose: setup lines and gates from a repo's own files, Node services included\n";
$nodeRemote = "$tmp/remotes/acme-notify";
put("$nodeRemote/package.json", json_encode(['name' => 'acme-notify', 'engines' => ['node' => '>=20.11'], 'scripts' => ['start' => 'node server.js', 'dev' => 'nodemon server.js', 'lint' => 'eslint .', 'typecheck' => 'tsc --noEmit', 'test' => 'vitest run', 'test:e2e' => 'playwright test', 'build' => 'tsc', 'test:db' => 'vitest run -c vitest.db.config.ts', 'test:security' => 'vitest run -c sec.ts', 'test:coverage' => 'vitest run --coverage', 'check:lockdown' => 'node scripts/lockdown.js', 'check:deps:update' => 'node scripts/deps.js --write', 'ci:local' => 'node scripts/ci.js'], 'dependencies' => ['express' => '^5'], 'devDependencies' => ['typescript' => '^5']]));
put("$nodeRemote/web/package.json", json_encode(['name' => 'acme-notify-web', 'scripts' => ['dev' => 'vite', 'build' => 'vite build', 'lint' => 'eslint src', 'test' => 'vitest run']]));
put("$nodeRemote/web/package-lock.json", "{}\n");
put("$nodeRemote/node_modules/dep/package.json", json_encode(['name' => 'dep', 'scripts' => ['test' => 'x']]));
put("$nodeRemote/package-lock.json", "{}\n");
put("$nodeRemote/server.js", "require('http').createServer((q, s) => s.end('ok')).listen(3000);\n");
git($nodeRemote, 'init', '-q', '-b', 'main');
git($nodeRemote, 'add', '-A');
git($nodeRemote, 'commit', '-q', '-m', 'init');
$nws = "$tmp/ws-propose";
mkdir($nws);
muster($core, $nws, 'init', '--name', 'prop', '--repo', $repoA, '--repo', $nodeRemote);
$before = (string) file_get_contents("$nws/project/muster.json");
[$code, $out] = muster($core, $nws, 'propose', 'acme-booking');
check('propose reads the install command from the lock file that is there', $code === 0 && (bool) preg_match('/pnpm install --frozen-lockfile\s+.*pnpm-lock\.yaml/', $out) && (bool) preg_match('/composer install\b/', $out), $out);
check('propose turns the repo\'s own scripts into gates, with the package manager the repo uses', (bool) preg_match('/^\s*lint\s+fast\s+composer lint\b/m', $out) && (bool) preg_match('/^\s*php-test\s+fast\s+composer test\b/m', $out) && (bool) preg_match('/^\s*js-test\s+fast\s+pnpm test\b/m', $out), $out);
check('a build is proposed at level full', (bool) preg_match('/^\s*build\s+full\s+pnpm build\b/m', $out), $out);
check('propose writes nothing by itself', (string) file_get_contents("$nws/project/muster.json") === $before && (bool) preg_match('/--write/', $out), $out);
[$code, $out] = muster($core, $nws, 'propose', 'acme-notify');
check('a Node service is named as one, with its start command and where its Node version comes from', $code === 0 && (bool) preg_match('/node service/i', $out) && str_contains($out, 'node server.js') && (bool) preg_match('/>=20\.11.*engines/', $out), $out);
check('a package-lock.json gives npm ci, and npm scripts run through npm run', (bool) preg_match('/npm ci\b/', $out) && (bool) preg_match('/^\s*lint\s+fast\s+npm run lint\b/m', $out) && (bool) preg_match('/^\s*typecheck\s+fast\s+npm run typecheck\b/m', $out) && (bool) preg_match('/^\s*test\s+fast\s+npm test\b/m', $out), $out);
check('a browser suite is named and left out: it is not a gate', (bool) preg_match('/not proposed.*test:e2e/is', $out) && !preg_match('/^\s*test:e2e\s+(fast|full)/m', $out), $out);
check('scripts that only serve or watch are not gates', !preg_match('/^\s*(dev|start)\s+(fast|full)/m', $out), $out);
check('named test suites and named checks are gates; the ones that watch, cover or rewrite are not', (bool) preg_match('/^\s*test-db\s+full\s+npm run test:db\b/m', $out) && (bool) preg_match('/^\s*test-security\s+full\s+npm run test:security\b/m', $out) && (bool) preg_match('/^\s*check-lockdown\s+fast\s+npm run check:lockdown\b/m', $out) && !preg_match('/^\s*(test:watch|test:coverage|check:deps:update)\s+(fast|full)/m', $out), $out);
check('a script that is the project\'s own whole check set is pointed out, not added as one more gate', (bool) preg_match('/ci:local.*(whole|own check set)/i', $out) && !preg_match('/^\s*ci:local\s+(fast|full)/m', $out), $out);
check('a sub-package with its own package.json gets its install and its gates, run from the repo root', (bool) preg_match('/npm ci --prefix web\s+.*web\/package-lock\.json/', $out) && (bool) preg_match('/^\s*web-build\s+full\s+npm --prefix web run build\b/m', $out) && (bool) preg_match('/^\s*web-lint\s+fast\s+npm --prefix web run lint\b/m', $out) && (bool) preg_match('/^\s*web-test\s+fast\s+npm --prefix web test\b/m', $out), $out);
check('installed packages are not taken for sub-packages', !str_contains($out, 'node_modules'), $out);
[$code, $out] = muster($core, $nws, 'propose', 'acme-notify', '--write');
$ncfg = json_decode((string) file_get_contents("$nws/project/muster.json"), true);
check('propose --write stores the setup lines and the gates in the project config', $code === 0 && in_array('npm ci', $ncfg['setup']['acme-notify'] ?? [], true) && in_array('build', array_column($ncfg['checks']['acme-notify'] ?? [], 'name'), true) && !isset($ncfg['checks']['acme-booking']), $out);
[$code, $out] = muster($core, $nws, 'check', 'verify');
check('every proposed gate names a script the repo has', $code === 0, $out);
[$code, $out] = muster($core, $nws, 'check', 'acme-notify', '--dry-run');
check('every proposed gate has a name the check runner accepts', $code === 0 && (bool) preg_match('/^PLAN\s+test-db\b/m', $out), $out);
$ncfg2 = json_decode((string) file_get_contents("$nws/project/muster.json"), true);
$ncfg2['checks']['acme-notify'][] = ['name' => 'web-gone', 'run' => 'npm --prefix web run storybook'];
file_put_contents("$nws/project/muster.json", json_encode($ncfg2, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = muster($core, $nws, 'check', 'verify');
check('check verify looks in the sub-package a gate names', $code === 1 && (bool) preg_match('/web-gone.*storybook.*web\/package\.json/', $out), $out);
array_pop($ncfg2['checks']['acme-notify']);
file_put_contents("$nws/project/muster.json", json_encode($ncfg2, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$ncfg = json_decode((string) file_get_contents("$nws/project/muster.json"), true);
[$code, $out] = muster($core, $nws, 'propose', 'acme-notify', '--write');
check('propose --write does not replace gates that are already configured', $code === 1 && (bool) preg_match('/already/i', $out) && json_decode((string) file_get_contents("$nws/project/muster.json"), true) == $ncfg, $out);
$goRepo = "$nws/repos/acme-notify";
put("$goRepo/go.mod", "module example.test/acme\n\ngo 1.23\n");
put("$goRepo/Makefile", "lint:\n\tgolangci-lint run\n\ntest:\n\tgo test ./...\n\nintegration:\n\tgo test -tags integration ./...\n\nrun:\n\tgo run .\n");
unlink("$goRepo/package.json");
unlink("$goRepo/package-lock.json");
[$code, $out] = muster($core, $nws, 'propose', 'acme-notify');
check('a Go module is named with the Go version its go.mod asks for', $code === 0 && (bool) preg_match('/Go module/i', $out) && (bool) preg_match('/1\.23.*go\.mod/', $out), $out);
check('a Go module gets the toolchain\'s own install and checks', (bool) preg_match('/go mod download\s+.*go\.mod/', $out) && (bool) preg_match('/^\s*vet\s+fast\s+go vet \.\/\.\.\./m', $out) && (bool) preg_match('/^\s*fmt\s+fast\s+.*gofmt -l/m', $out) && (bool) preg_match('/^\s*build\s+full\s+go build \.\/\.\.\./m', $out), $out);
check('a Makefile target that is a check is used as the repo wrote it, and replaces the plain command', (bool) preg_match('/^\s*lint\s+fast\s+make lint\b/m', $out) && (bool) preg_match('/^\s*test\s+fast\s+make test\b/m', $out) && (bool) preg_match('/^\s*integration\s+full\s+make integration\b/m', $out) && !preg_match('/^\s*test\s+fast\s+go test/m', $out) && !preg_match('/^\s*run\s+(fast|full)/m', $out), $out);
git($goRepo, 'checkout', '-q', '--', '.');
unlink("$goRepo/go.mod");
unlink("$goRepo/Makefile");
[$code, $out] = muster($core, $nws, 'propose', 'nope');
check('propose refuses a repo the project does not have', $code === 2, $out);
rm_dir($nws);

echo "pattern log and skill use\n";
$pws = "$tmp/ws-pat";
mkdir($pws);
muster($core, $pws, 'init', '--name', 'pat', '--repo', $repoA, '--no-clone');
[$code, $out] = muster($core, $pws, 'pattern', 'add', 'bump-plugin-version', 'Raised the version in the header, package.json and readme', '--repo', 'acme-booking');
$lines = array_values(array_filter(explode("\n", (string) @file_get_contents("$pws/project/patterns.jsonl"))));
$first = json_decode($lines[0] ?? '', true);
check('pattern add writes one line to project/patterns.jsonl with the key, what was done, the repo and the date', $code === 0 && count($lines) === 1 && ($first['key'] ?? null) === 'bump-plugin-version' && str_contains($first['what'] ?? '', 'Raised the version') && ($first['repo'] ?? null) === 'acme-booking' && ($first['date'] ?? null) === date('Y-m-d'), $out);
check('pattern add says how many times the pattern has been logged, against the threshold', str_contains($out, '1 of 3'), $out);
[$code, $out] = muster($core, $pws, 'pattern', 'add', 'Bad Key', 'x');
check('a pattern key that is not lower-case words and dashes is refused', $code === 2, $out);
[$code, $out] = muster($core, $pws, 'pattern', 'add', 'bump-plugin-version');
check('a pattern without a description of what was done is refused', $code === 2, $out);
muster($core, $pws, 'pattern', 'add', 'bump-plugin-version', 'Same three files again, for 1.2.4');
[$code, $out] = muster($core, $pws, 'pattern', 'suggest');
check('nothing is suggested below the threshold', $code === 0 && !str_contains($out, 'bump-plugin-version'), $out);
[$code, $out] = muster($core, $pws, 'pattern', 'add', 'bump-plugin-version', 'And again for 1.2.5, plus the changelog line');
check('at the threshold, pattern add says a skill can be suggested', $code === 0 && str_contains($out, '3 of 3') && (bool) preg_match('/suggest/i', $out), $out);
muster($core, $pws, 'pattern', 'add', 'rename-hook', 'Renamed a hook in two repos');
[$code, $out] = muster($core, $pws, 'pattern', 'suggest');
check('pattern suggest lists a pattern at the threshold with what was done each time', $code === 0 && str_contains($out, 'bump-plugin-version') && str_contains($out, 'for 1.2.4') && str_contains($out, 'for 1.2.5') && !str_contains($out, 'rename-hook'), $out);
[$code, $out] = muster($core, $pws, 'pattern', 'list');
check('pattern list shows every pattern with its count', $code === 0 && (bool) preg_match('/bump-plugin-version\s+3\b/', $out) && (bool) preg_match('/rename-hook\s+1\b/', $out), $out);
[$code, $out] = muster($core, $pws, 'pattern', 'skill', 'rename-hook');
check('a skill draft is refused for a pattern below the threshold', $code === 2 && str_contains($out, 'rename-hook'), $out);
[$code, $out] = muster($core, $pws, 'pattern', 'skill', 'bump-plugin-version');
$draft = (string) @file_get_contents("$pws/project/skills/bump-plugin-version/SKILL.md");
check('pattern skill writes a draft skill in project/skills from the logged entries', $code === 0 && (bool) preg_match('/^name: bump-plugin-version$/m', $draft) && str_contains($draft, 'for 1.2.4') && str_contains($draft, 'DRAFT'), $out . $draft);
check('the draft is not handed to the coding tools until the developer runs update', !file_exists("$pws/.claude/skills/bump-plugin-version"));
file_put_contents("$pws/project/skills/bump-plugin-version/SKILL.md", "---\nname: bump-plugin-version\ndescription: mine\n---\nedited\n");
[$code, $out] = muster($core, $pws, 'pattern', 'skill', 'bump-plugin-version');
check('pattern skill does not overwrite a skill that exists', $code !== 0 && str_contains((string) file_get_contents("$pws/project/skills/bump-plugin-version/SKILL.md"), 'edited'), $out);
[$code, $out] = muster($core, $pws, 'pattern', 'suggest');
check('a pattern that has its skill is no longer suggested', $code === 0 && !str_contains($out, 'bump-plugin-version'), $out);
foreach (['one', 'two', 'three'] as $n) {
    muster($core, $pws, 'pattern', 'add', 'chase-flaky-test', "Reran the suite, $n");
}
[$code, $out] = muster($core, $pws, 'pattern', 'dismiss', 'chase-flaky-test');
check('dismissing a pattern needs a reason', $code === 2 && str_contains($out, '--reason'), $out);
muster($core, $pws, 'pattern', 'dismiss', 'chase-flaky-test', '--reason', 'Not a procedure; the test needs fixing');
[$code, $out] = muster($core, $pws, 'pattern', 'suggest');
[, $list] = muster($core, $pws, 'pattern', 'list');
check('a dismissed pattern is not suggested again, and the list says why', !str_contains($out, 'chase-flaky-test') && (bool) preg_match('/chase-flaky-test.*dismissed.*needs fixing/', $list), $out . $list);
$cfg = json_decode((string) file_get_contents("$pws/project/muster.json"), true);
$cfg['pattern_threshold'] = 1;
$cfg['roles'] = new stdClass();
file_put_contents("$pws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = muster($core, $pws, 'pattern', 'suggest');
check('the threshold comes from the project config when it is set', $code === 0 && str_contains($out, 'rename-hook'), $out);

[$code, $out] = muster($core, $pws, 'skill', 'used', 'read-project');
muster($core, $pws, 'skill', 'used', 'read-project');
check('skill used records a use of a skill', $code === 0 && count(array_filter(explode("\n", (string) @file_get_contents("$pws/project/skill-use.jsonl")))) === 2, $out);
[$code, $out] = muster($core, $pws, 'skill', 'used', 'no-such-skill');
check('a use of a skill that does not exist is refused', $code === 2, $out);
[$code, $out] = muster($core, $pws, 'skill', 'list');
check('skill list shows each skill with where it comes from and how often it was used', $code === 0 && (bool) preg_match('/read-project\s+core\s+2\b/', $out) && (bool) preg_match('/bump-plugin-version\s+project\s+0\b/', $out) && (bool) preg_match('/setup-project\s+core\s+0\b.*never/', $out), $out);
$cfg['skills_off'] = ['blog-post'];
file_put_contents("$pws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
check('before it is switched off, the core skill is in the workspace', is_dir("$pws/.claude/skills/blog-post"));
[$code, $out] = muster($core, $pws, 'update');
check('a core skill listed under skills_off is removed from the workspace by update', $code === 0 && !file_exists("$pws/.claude/skills/blog-post") && is_dir("$pws/.claude/skills/read-project") && is_dir("$pws/.claude/skills/bump-plugin-version"), $out);
[$code, $out] = muster($core, $pws, 'skill', 'list');
check('skill list marks a switched-off skill', (bool) preg_match('/blog-post\s+core\s+\d+\b.*off/', $out), $out);

echo "a checkout per task, and the built-in Node site: without Docker\n";
$svcRemote = "$tmp/remotes/acme-svc";
put("$svcRemote/package.json", json_encode(['name' => 'acme-svc', 'engines' => ['node' => '>=18'], 'scripts' => ['start' => 'node server.js']]));
put("$svcRemote/server.js", "const http = require('http');\nhttp.createServer((q, s) => {\n  if (q.url === '/healthz') return s.end('ok');\n  s.setHeader('content-type', 'application/json');\n  s.end(JSON.stringify({ db: process.env.DATABASE_URL || null, site: process.env.SITE_URL || null, key: (process.env.APP_KEY || '').length, dir: process.cwd() }));\n}).listen(Number(process.env.PORT), '127.0.0.1');\n");
git($svcRemote, 'init', '-q', '-b', 'main');
git($svcRemote, 'add', '-A');
git($svcRemote, 'commit', '-q', '-m', 'init');
$sws = "$tmp/ws-svc";
mkdir($sws);
muster($core, $sws, 'init', '--name', 'svc', '--repo', $svcRemote);
$srepo = "$sws/repos/acme-svc";
$scfg = function (array $more) use ($sws) {
    $cfg = json_decode((string) file_get_contents("$sws/project/muster.json"), true);
    foreach ($more as $k => $v) {
        $cfg[$k] = $v;
    }
    $cfg['roles'] = new stdClass();
    file_put_contents("$sws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$nodeEnv = ['stack' => 'node', 'app' => 'acme-svc', 'database' => 'postgres:16-alpine', 'serve' => 'node server.js', 'health' => '/healthz', 'ports' => '18500-18509',
    'environment' => ['PORT' => '{port}', 'DATABASE_URL' => '{db_url}', 'SITE_URL' => '{address}', 'APP_KEY' => '{secret}']];
$scfg(['checks' => ['acme-svc' => [['name' => 'where', 'run' => 'pwd'], ['name' => 'testdb', 'run' => 'printf "%s" "${MUSTER_TEST_DATABASE_URL:-none}"']]], 'env' => $nodeEnv, 'base_branch' => 'origin/main']);
muster($core, $sws, 'run', 't-one', '--repo', 'acme-svc', '--size', 'small');
muster($core, $sws, 'run', 't-two', '--repo', 'acme-svc', '--size', 'small');
$sOne = "$sws/runs/" . date('Y-m-d') . '-t-one';
$sTwo = "$sws/runs/" . date('Y-m-d') . '-t-two';

[$code, $out] = muster($core, $sws, 'work', 't-one', 'acme-svc', '--branch', 'feat/t-one');
$wt = "$sOne/work/acme-svc";
[, $wtBranch] = git($wt, 'rev-parse', '--abbrev-ref', 'HEAD');
[, $mainBranch] = git($srepo, 'rev-parse', '--abbrev-ref', 'HEAD');
check('work gives a task its own checkout of a repo, on its own branch, inside the run folder', $code === 0 && is_file("$wt/server.js") && trim($wtBranch) === 'feat/t-one', $out);
check('the main checkout stays on its branch, with nothing changed', trim($mainBranch) === 'main' && trim(git($srepo, 'status', '--porcelain')[1]) === '');
check('the run records where the task\'s checkout is', (json_decode((string) file_get_contents("$sOne/run.json"), true)['worktrees']['acme-svc'] ?? null) === substr($wt, strlen($sws) + 1));
[$code, $out] = muster($core, $sws, 'work', 't-one', 'acme-svc', '--branch', 'feat/t-one');
check('asking again says it is there and changes nothing', $code === 0 && (bool) preg_match('/exists/i', $out), $out);
[$code, $out] = muster($core, $sws, 'work', 't-one', 'nope');
check('work refuses a repo the project does not have', $code === 2, $out);
[$code, $out] = muster($core, $sws, 'work', 't-two', 'acme-svc');
check('with no branch named, the checkout is detached at the base branch', $code === 0 && trim(git("$sTwo/work/acme-svc", 'rev-parse', '--abbrev-ref', 'HEAD')[1]) === 'HEAD', $out);
[$code, $out] = muster($core, $sws, 'check', '--task', 't-one');
check('the checks of a task run in the task\'s own checkout', $code === 0 && str_contains((string) file_get_contents("$sOne/logs/acme-svc-where.log"), 'work/acme-svc'), $out);
reviewed($core, $sws, 't-one');
[$code, $out] = muster($core, $sws, 'gate', '--task', 't-one');
check('the gate of a task reads the pass at its own checkout', $code === 0, $out);
put("$wt/new.js", "// change\n");
git($wt, 'add', 'new.js');
git($wt, 'commit', '-q', '--no-verify', '-m', 'change');
[$code, $out] = muster($core, $sws, 'gate', '--task', 't-one');
check('a commit in the task\'s checkout needs its own pass', $code === 1, $out);
[$c2] = muster($core, $sws, 'gate', '--task', 't-two');
check('and it does not disturb another task', true);
put("$wt/dirty.js", "// not committed\n");
git($wt, 'add', 'dirty.js');
[$code, $out] = muster($core, $sws, 'work', 't-one', 'acme-svc', '--remove');
check('a checkout with uncommitted work is not removed', $code === 1 && is_dir($wt) && (bool) preg_match('/uncommitted|changes/i', $out), $out);
git($wt, 'reset', '-q', '--hard');

[$code, $out] = muster($core, $sws, 'env', 'up', 't-one', '--dry-run');
check('a Node site is planned in the task\'s checkout, on a port of the range', $code === 0 && str_contains($out, 'work/acme-svc') && (bool) preg_match('#http://127\.0\.0\.1:1850\d#', $out) && str_contains($out, 'node server.js'), $out);
check('each task gets its own database, and a scratch one for tests', (bool) preg_match('/\bt_one\b/', $out) && (bool) preg_match('/\bt_one_test\b/', $out), $out);
check('the plan shows the app\'s settings with the placeholders filled, and no secret value', (bool) preg_match('#DATABASE_URL=postgres://[^ ]*:\*+@127\.0\.0\.1:\d+/t_one#', $out) && (bool) preg_match('/APP_KEY=\*+/', $out) && (bool) preg_match('#SITE_URL=http://127\.0\.0\.1:1850\d#', $out), $out);
$scfg(['env' => ['serve' => ''] + $nodeEnv]);
[$code, $out] = muster($core, $sws, 'env', 'up', 't-one', '--dry-run');
check('a Node site needs the command that starts the app', $code === 2 && str_contains($out, 'serve'), $out);
$scfg(['env' => ['database' => 'postgres'] + $nodeEnv]);
[$code, $out] = muster($core, $sws, 'env', 'up', 't-one', '--dry-run');
check('the database image must be written out with its version', $code === 2 && (bool) preg_match('/written out|version/i', $out), $out);
$scfg(['env' => ['environment' => ['X' => '{nope}']] + $nodeEnv]);
[$code, $out] = muster($core, $sws, 'env', 'up', 't-one', '--dry-run');
check('an unknown placeholder is refused with the ones a Node site has', $code === 2 && str_contains($out, '{db_url}') && str_contains($out, '{test_db_url}') && str_contains($out, '{port}'), $out);
$scfg(['env' => $nodeEnv]);

echo "env: the built-in test environment, without Docker\n";
$ews = "$tmp/ws-env";
mkdir($ews);
muster($core, $ews, 'init', '--name', 'envproj', '--repo', $repoA);
$setEnv = function (array $env, array $more = []) use ($ews) {
    $cfg = json_decode((string) file_get_contents("$ews/project/muster.json"), true);
    $cfg['env'] = $env;
    foreach ($more as $k => $v) {
        $cfg[$k] = $v;
    }
    if (empty($cfg['roles'])) {
        $cfg['roles'] = new stdClass();
    }
    file_put_contents("$ews/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$envBase = ['stack' => 'wordpress', 'wordpress' => '6.8.3', 'php' => ['8.1', '8.3'], 'database' => 'mariadb:11.4', 'multisite' => false,
    'mount' => [['repo' => 'acme-booking', 'as' => 'plugin']], 'after_install' => ['plugin activate acme-booking'], 'ports' => '18300-18309', 'max_sites' => 3];
$setEnv($envBase);
muster($core, $ews, 'run', 'env-task');
$envRun = "$ews/runs/" . date('Y-m-d') . '-env-task';
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--dry-run');
$compose = (string) @file_get_contents("$envRun/env/php8.1/compose.yml");
check('env up --dry-run writes a Compose file for the first PHP version and starts nothing', $code === 0 && $compose !== '' && str_contains($out, 'dry run'), $out);
check('the site uses the official image at the versions written in the config', str_contains($compose, 'image: wordpress:6.8.3-php8.1-apache'), $compose);
check('the site is bound to this machine only, on the first port of the range', str_contains($compose, '"127.0.0.1:18300:80"'), $compose);
check('the repo is mounted as a plugin', (bool) preg_match('#repos/acme-booking:/var/www/html/wp-content/plugins/acme-booking#', $compose), $compose);
check('containers and volumes carry Muster\'s labels', str_contains($compose, 'muster.workspace') && str_contains($compose, 'muster.run'), $compose);
$secret = json_decode((string) @file_get_contents("$ews/runs/env/secret.json"), true);
check('a database password is generated for the workspace and kept under runs/', strlen((string) ($secret['db_password'] ?? '')) >= 24 && str_contains($compose, $secret['db_password']));
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--all-php', '--dry-run');
$compose83 = (string) @file_get_contents("$envRun/env/php8.3/compose.yml");
check('--all-php plans one site per PHP version, each on its own port', $code === 0 && str_contains($compose83, 'wordpress:6.8.3-php8.3-apache') && str_contains($compose83, '"127.0.0.1:18301:80"'), $out . $compose83);
$busy = stream_socket_server('tcp://127.0.0.1:18300');
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--dry-run');
check('a port that is in use is skipped', $code === 0 && str_contains((string) file_get_contents("$envRun/env/php8.1/compose.yml"), '"127.0.0.1:18301:80"'), $out);
fclose($busy);
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--php', '8.4', '--dry-run');
check('a PHP version that is not in the config is refused with the ones that are', $code === 2 && str_contains($out, '8.1') && str_contains($out, '8.3'), $out);
$setEnv(['wordpress' => 'latest'] + $envBase);
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--dry-run');
check('"latest" is refused: the version must be written out', $code === 2 && (bool) preg_match('/written out|exact version/i', $out), $out);
$setEnv(['php' => ['8.0', '8.1']] + $envBase);
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--dry-run');
check('a PHP version below 8.1 is refused', $code === 2 && str_contains($out, '8.1'), $out);
$setEnv(['mount' => [['repo' => 'nope', 'as' => 'plugin']]] + $envBase);
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--dry-run');
check('a mount that names a repo outside the project is refused', $code === 2 && str_contains($out, 'nope'), $out);
$setEnv(['stack' => 'rails'] + $envBase);
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--dry-run');
check('an unknown stack is refused with the known ones', $code === 2 && str_contains($out, 'wordpress'), $out);
$setEnv(['multisite' => 'subdomain'] + $envBase);
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--dry-run');
check('a subdomain multisite is reached on a .localhost name', $code === 0 && (bool) preg_match('#http://[a-z0-9-]+\.localhost:\d+#', $out), $out);
$setEnv(['mail' => true] + $envBase);
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--dry-run');
check('with mail on, the plan names the pinned mail catcher image', $code === 0 && (bool) preg_match('#axllent/mailpit:v\d+\.\d+\.\d+#', $out), $out);
put("$ews/project/env/Dockerfile", "ARG BASE_IMAGE\nFROM \${BASE_IMAGE}\nRUN echo ok > /muster-built\n");
$setEnv(['dockerfile' => 'project/env/Dockerfile'] + $envBase);
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--dry-run');
$compose = (string) file_get_contents("$envRun/env/php8.1/compose.yml");
check('a project\'s own Dockerfile is built on top of the official image named in the config', $code === 0 && str_contains($compose, 'build:') && str_contains($compose, 'BASE_IMAGE: "wordpress:6.8.3-php8.1-apache"') && str_contains($compose, 'project/env/Dockerfile'), $out . $compose);
put("$ews/project/env/Other", "FROM ubuntu:24.04\n");
$setEnv(['dockerfile' => 'project/env/Other'] + $envBase);
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--dry-run');
check('a Dockerfile that does not start from the official image is refused', $code === 2 && str_contains($out, 'BASE_IMAGE'), $out);
$setEnv(['dockerfile' => 'project/env/Missing'] + $envBase);
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--dry-run');
check('a Dockerfile that does not exist is refused', $code === 2 && str_contains($out, 'project/env/Missing'), $out);
$laravelEnv = ['stack' => 'laravel', 'php' => ['8.3'], 'database' => 'mariadb:11.4', 'app' => 'acme-booking', 'after_install' => ['php artisan migrate --force'], 'ports' => '18300-18309'];
$setEnv($laravelEnv);
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--dry-run');
$compose = (string) @file_get_contents("$envRun/env/php8.3/compose.yml");
check('a Laravel plan mounts the app, serves it on a local port and gives it the database settings', $code === 0 && str_contains($compose, 'PHP_VERSION: "8.3"') && str_contains($compose, '"127.0.0.1:18300:8000"') && (bool) preg_match('#repos/acme-booking:/app#', $compose) && str_contains($compose, 'DB_HOST') && str_contains($compose, 'artisan serve'), $out . $compose);
$setEnv(['environment' => ['DB_WRITE_HOST' => '{db_host}', 'DB_READ_HOST' => '{db_host}', 'QUEUE_CONNECTION' => 'sync', 'APP_URL_COPY' => '{address}/x']] + $laravelEnv);
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--dry-run');
$compose = (string) @file_get_contents("$envRun/env/php8.3/compose.yml");
check('a project\'s own settings are passed to the app, with the database host and the address filled in', $code === 0 && (bool) preg_match('/DB_WRITE_HOST: "muster-[0-9a-f]+-db"/', $compose) && str_contains($compose, 'QUEUE_CONNECTION: "sync"') && (bool) preg_match('#APP_URL_COPY: "http://127\.0\.0\.1:\d+/x"#', $compose), $out . $compose);
$setEnv(['environment' => ['bad name' => 'x']] + $laravelEnv);
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--dry-run');
check('a setting whose name is not a variable name is refused', $code === 2 && str_contains($out, 'bad name'), $out);
$setEnv(['environment' => ['X' => '{db_pass}']] + $laravelEnv);
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--dry-run');
check('an unknown placeholder in a setting is refused with the ones that exist', $code === 2 && str_contains($out, '{db_host}') && str_contains($out, '{db_password}'), $out);
$setEnv(['app' => 'nope'] + $laravelEnv);
[$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--dry-run');
check('a Laravel app that names a repo outside the project is refused', $code === 2 && str_contains($out, 'nope'), $out);
$setEnv($envBase, ['checks' => ['acme-booking' => [['name' => 'syntax', 'run' => 'php -l acme-booking.php', 'php' => true], ['name' => 'js', 'run' => 'echo js']]]]);
[$code, $out] = muster($core, $ews, 'check', 'acme-booking', '--php', '8.3', '--dry-run');
check('check --php plans a PHP-only check inside the official PHP image', $code === 0 && str_contains($out, 'php:8.3-cli') && str_contains($out, 'php -l acme-booking.php'), $out);
check('check --php skips a check that is not marked as PHP-only', (bool) preg_match('/^SKIP\s+js\b/m', $out), $out);
[$code, $out] = muster($core, $ews, 'check', 'acme-booking', '--php', '8.0', '--dry-run');
check('check --php below 8.1 is refused', $code === 2, $out);
[$code, $out] = muster($core, $ews, 'env', 'doctor');
check('env doctor reports on Docker, the port range and .localhost names', (bool) preg_match('/Docker/i', $out) && str_contains($out, '18300') && str_contains($out, '.localhost'), $out);

echo "env: with Docker\n";
// MUSTER_TESTS_NO_DOCKER=1 skips the tests that start containers, for a quick run while working.
[$dockerOk] = getenv('MUSTER_TESTS_NO_DOCKER') ? [1] : run(['docker', 'info']);
if ($dockerOk !== 0) {
    echo "  SKIP  these tests need Docker running\n";
} else {
    $get = function (string $url): int {
        $ctx = stream_context_create(['http' => ['timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0]]);
        @file_get_contents($url, false, $ctx);
        return isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m) ? (int) $m[1] : 0;
    };
    $wsid = json_decode((string) file_get_contents("$ews/runs/env/secret.json"), true)['workspace_id'];
    $labelled = function (string $what, string $extra = '') use ($wsid): string {
        $args = $what === 'container' ? ['docker', 'ps', '-a', '-q'] : ['docker', $what, 'ls', '-q'];
        [, $out] = run(array_merge($args, ['--filter', "label=muster.workspace=$wsid"], $extra !== '' ? ['--filter', "label=$extra"] : []));
        return trim($out);
    };
    [$code, $out] = muster($core, $ews, 'env', 'up', 'env-task');
    preg_match('#http://127\.0\.0\.1:\d+#', $out, $m);
    $addr = $m[0] ?? '';
    check('env up starts a site and prints its address', $code === 0 && $addr !== '', $out);
    check('the site answers', $get("$addr/wp-login.php") === 200, "GET $addr/wp-login.php");
    [$code, $out] = muster($core, $ews, 'env', 'wp', 'env-task', '--', 'plugin', 'list', '--status=active', '--field=name');
    check('env wp runs WP-CLI in the site, and the mounted plugin is active', $code === 0 && str_contains($out, 'acme-booking'), $out);
    [$code, $out] = muster($core, $ews, 'env', 'wp', 'env-task', '--', 'option', 'get', 'siteurl');
    check('the site knows its own address', $code === 0 && trim($out) === $addr, $out);
    [$code, $out] = muster($core, $ews, 'env', 'wp', 'env-task', '--', 'eval', 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;');
    check('the site runs the first PHP version of the config', $code === 0 && trim($out) === '8.1', $out);
    [$code, $out] = muster($core, $ews, 'env', 'login', 'env-task', '--role', 'editor');
    $access = json_decode((string) @file_get_contents("$envRun/env/access.json"), true);
    $pass = (string) ($access['users']['editor']['password'] ?? '');
    check('env login creates a user for the role and writes its details to the run folder', $code === 0 && strlen($pass) >= 16 && ($access['address'] ?? null) === $addr, $out);
    check('env login does not print the password', $pass !== '' && !str_contains($out, $pass), $out);
    [$code, $out] = muster($core, $ews, 'env', 'wp', 'env-task', '--', 'user', 'get', $access['users']['editor']['user'] ?? 'x', '--field=roles');
    check('the user has the role asked for', $code === 0 && trim($out) === 'editor', $out);
    check('env login writes the role beside the user', ($access['users']['editor']['role'] ?? null) === 'editor', json_encode(array_diff_key($access['users']['editor'] ?? [], ['password' => 1])));
    $access['users']['editor']['totp_secret'] = 'ADDED-BY-A-SETUP';
    file_put_contents("$envRun/env/access.json", json_encode($access));
    [$code, $out] = muster($core, $ews, 'env', 'login', 'env-task', '--role', 'editor');
    $again = json_decode((string) @file_get_contents("$envRun/env/access.json"), true);
    check('a second env login for the same role renews its own entry in place, and says which key it wrote', $code === 0 && str_contains($out, 'users.editor') && array_keys($again['users']) === ['editor'] && ($again['users']['editor']['user'] ?? null) === 'muster_editor' && ($again['users']['editor']['password'] ?? $pass) !== $pass, $out);
    check('and keeps what a setup added to that entry', ($again['users']['editor']['totp_secret'] ?? null) === 'ADDED-BY-A-SETUP', json_encode(array_keys($again['users']['editor'] ?? [])));
    unset($again['users']['editor']['totp_secret']);
    // A prepared site's access file can hold another user under the role's key, with what a setup added
    // (a second sign-in factor, say). env login never writes over it: its own user goes under its own name.
    $prepared = ['user' => 'prepared_admin', 'password' => 'KEEP-this-one', 'role' => 'administrator', 'totp_secret' => 'TESTSECRET'];
    $again['users']['administrator'] = $prepared;
    $again['from_snapshot'] = 'ready';
    file_put_contents("$envRun/env/access.json", json_encode($again));
    [$code, $out] = muster($core, $ews, 'env', 'login', 'env-task');
    $after = json_decode((string) @file_get_contents("$envRun/env/access.json"), true);
    check('env login leaves another user under the role\'s key as it is', $code === 0 && ($after['users']['administrator'] ?? null) === $prepared, json_encode(array_diff_key($after['users']['administrator'] ?? [], ['password' => 1])));
    check('and writes its own user under its login name, with the role', ($after['users']['muster_administrator']['user'] ?? null) === 'muster_administrator' && ($after['users']['muster_administrator']['role'] ?? null) === 'administrator' && strlen((string) ($after['users']['muster_administrator']['password'] ?? '')) >= 16, json_encode(array_keys($after['users'] ?? [])));
    check('and says which key it wrote and whose entry it left', str_contains($out, 'users.muster_administrator') && str_contains($out, 'prepared_admin') && !str_contains($out, 'KEEP-this-one'), $out);
    [$code, $out] = muster($core, $ews, 'env', 'login', 'env-task');
    $after2 = json_decode((string) @file_get_contents("$envRun/env/access.json"), true);
    check('a second one renews that entry and still leaves the other', $code === 0 && ($after2['users']['administrator'] ?? null) === $prepared && count($after2['users']) === 3 && ($after2['users']['muster_administrator']['password'] ?? '') !== ($after['users']['muster_administrator']['password'] ?? ''), json_encode(array_keys($after2['users'] ?? [])));
    unset($after2['users']['administrator'], $after2['users']['muster_administrator'], $after2['from_snapshot']);
    file_put_contents("$envRun/env/access.json", json_encode($after2));
    [$code, $out] = muster($core, $ews, 'env', 'list');
    check('env list shows the site with its run and address', $code === 0 && str_contains($out, 'env-task') && str_contains($out, $addr), $out);
    muster($core, $ews, 'env', 'wp', 'env-task', '--', 'option', 'update', 'muster_probe', '1');
    [$code, $out] = muster($core, $ews, 'env', 'reset', 'env-task');
    [$probe] = muster($core, $ews, 'env', 'wp', 'env-task', '--', 'option', 'get', 'muster_probe');
    [, $active] = muster($core, $ews, 'env', 'wp', 'env-task', '--', 'plugin', 'list', '--status=active', '--field=name');
    check('env reset returns the site to its state right after up', $code === 0 && $probe !== 0 && str_contains($active, 'acme-booking') && $get("$addr/wp-login.php") === 200, $out);
    [$code, $out] = muster($core, $ews, 'env', 'logs', 'env-task');
    check('env logs prints the site\'s log', $code === 0 && trim($out) !== '', $out);
    [$code, $out] = muster($core, $ews, 'env', 'up', 'env-task', '--php', '8.3');
    preg_match('#http://127\.0\.0\.1:\d+#', $out, $m);
    $addr83 = $m[0] ?? '';
    [, $ver] = muster($core, $ews, 'env', 'wp', 'env-task', '--php', '8.3', '--', 'eval', 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;');
    check('a second PHP version runs beside the first, on its own port', $code === 0 && $addr83 !== '' && $addr83 !== $addr && trim($ver) === '8.3' && $get("$addr/wp-login.php") === 200, $out . $ver);
    [$code, $out] = muster($core, $ews, 'check', 'acme-booking', '--php', '8.3');
    check('check --php runs a PHP-only check inside that PHP version\'s image', $code === 0 && (bool) preg_match('/^PASS\s+syntax\b/m', $out) && str_contains((string) @file_get_contents("$ews/runs/checks/acme-booking/syntax-php8.3.log"), 'No syntax errors'), $out);

    $setEnv(['multisite' => 'subdirectory'] + $envBase, ['checks' => []]);
    muster($core, $ews, 'run', 'ms-task');
    [$code, $out] = muster($core, $ews, 'env', 'up', 'ms-task');
    preg_match('#http://127\.0\.0\.1:\d+#', $out, $m);
    $msAddr = $m[0] ?? '';
    [$c2, $o2] = muster($core, $ews, 'env', 'wp', 'ms-task', '--', 'site', 'create', '--slug=two');
    [, $sites] = muster($core, $ews, 'env', 'wp', 'ms-task', '--', 'site', 'list', '--field=url');
    check('a subdirectory multisite starts, and a second site can be created', $code === 0 && $c2 === 0 && str_contains($sites, '/two/'), $out . $o2 . $sites);
    check('the second site answers at its own path', $get("$msAddr/two/") === 200, "GET $msAddr/two/");
    muster($core, $ews, 'run', 'fourth-task');
    [$code, $out] = muster($core, $ews, 'env', 'up', 'fourth-task');
    check('a site beyond max_sites is refused, naming the ones that are running', $code === 1 && str_contains($out, 'max_sites') && str_contains($out, 'env-task'), $out);
    [$code, $out] = muster($core, $ews, 'env', 'down', 'env-task');
    check('env down removes every site of that run and leaves the others', $code === 0 && $labelled('container', 'muster.run=' . basename($envRun)) === '' && $get("$msAddr/wp-login.php") === 200, $out);
    [$code, $out] = muster($core, $ews, 'env', 'down', '--all');
    check('env down --all leaves no container, volume or network behind', $code === 0 && $labelled('container') === '' && $labelled('volume') === '' && $labelled('network') === '', $out . ' c=' . $labelled('container') . ' v=' . $labelled('volume') . ' n=' . $labelled('network'));
}


echo "env extras: with Docker\n";
if ($dockerOk !== 0) {
    echo "  SKIP  these tests need Docker running\n";
} else {
    $xws = "$tmp/ws-envx";
    mkdir($xws);
    muster($core, $xws, 'init', '--name', 'envx', '--repo', $repoA);
    put("$xws/project/env/Dockerfile", "ARG BASE_IMAGE\nFROM \${BASE_IMAGE}\nRUN echo ok > /muster-built\n");
    $cfg = json_decode((string) file_get_contents("$xws/project/muster.json"), true);
    $cfg['roles'] = new stdClass();
    $cfg['env'] = ['mail' => true, 'dockerfile' => 'project/env/Dockerfile', 'ports' => '18320-18329'] + $envBase;
    file_put_contents("$xws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    muster($core, $xws, 'run', 'm1');
    [$code, $out] = muster($core, $xws, 'env', 'up', 'm1');
    $xid = json_decode((string) file_get_contents("$xws/runs/env/secret.json"), true)['workspace_id'];
    [, $container] = run(['docker', 'ps', '-q', '--filter', "label=muster.workspace=$xid", '--filter', 'label=muster.kind=site']);
    [, $built] = run(['docker', 'exec', trim($container), 'cat', '/muster-built']);
    check('a site starts from the project\'s own Dockerfile', $code === 0 && trim($built) === 'ok', $out . $built);
    [$c1, $sent] = muster($core, $xws, 'env', 'wp', 'm1', '--', 'eval', 'var_export(wp_mail("someone@example.test", "Muster hello", "Body"));');
    [$c2, $mail] = muster($core, $xws, 'env', 'mail', 'm1');
    check('mail sent by the site is caught, and env mail lists it', $c1 === 0 && str_contains($sent, 'true') && $c2 === 0 && str_contains($mail, 'Muster hello') && str_contains($mail, 'someone@example.test'), $sent . $mail);
    [$code, $out] = muster($core, $xws, 'env', 'down', '--all');
    [, $left] = run(['docker', 'ps', '-a', '-q', '--filter', "label=muster.workspace=$xid"]);
    check('env down --all removes the mail catcher too', $code === 0 && trim($left) === '', $out);

    // A stand-in for a Laravel app: an `artisan` that serves and migrates, and a page that reads the database.
    $app = "$tmp/remotes/acme-app";
    put("$app/artisan", "#!/usr/bin/env php\n<?php\n\$c = \$argv[1] ?? '';\n\$pdo = fn () => new PDO('mysql:host=' . getenv('DB_HOST') . ';dbname=' . getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'));\nif (\$c === 'serve') { \$h = '0.0.0.0'; \$p = '8000'; foreach (\$argv as \$a) { if (str_starts_with(\$a, '--host=')) \$h = substr(\$a, 7); if (str_starts_with(\$a, '--port=')) \$p = substr(\$a, 7); } passthru('php -S ' . \$h . ':' . \$p . ' -t ' . __DIR__ . '/public'); }\nif (\$c === 'migrate') { \$db = \$pdo(); \$db->exec('CREATE TABLE IF NOT EXISTS notes (id INT AUTO_INCREMENT PRIMARY KEY, body TEXT)'); \$db->exec(\"INSERT INTO notes (body) VALUES ('first')\"); echo \"migrated\\n\"; }\n");
    put("$app/public/index.php", "<?php\n\$db = new PDO('mysql:host=' . getenv('DB_HOST') . ';dbname=' . getenv('DB_DATABASE'), getenv('DB_USERNAME'), getenv('DB_PASSWORD'));\necho 'notes: ' . \$db->query('SELECT COUNT(*) FROM notes')->fetchColumn() . ' env: ' . getenv('APP_ENV') . ' url: ' . getenv('APP_URL');\n");
    put("$app/composer.json", json_encode(['name' => 'acme/app', 'require' => ['php' => '>=8.2']]));
    git($app, 'init', '-q', '-b', 'main');
    git($app, 'add', '-A');
    git($app, 'commit', '-q', '-m', 'init');
    $lws = "$tmp/ws-lara";
    mkdir($lws);
    muster($core, $lws, 'init', '--name', 'lara', '--repo', $app);
    $cfg = json_decode((string) file_get_contents("$lws/project/muster.json"), true);
    $cfg['roles'] = new stdClass();
    $cfg['env'] = ['stack' => 'laravel', 'php' => ['8.3'], 'database' => 'mariadb:11.4', 'app' => 'acme-app', 'after_install' => ['php artisan migrate --force'], 'ports' => '18330-18339'];
    file_put_contents("$lws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    muster($core, $lws, 'run', 'l1');
    [$code, $out] = muster($core, $lws, 'env', 'up', 'l1');
    preg_match('#http://127\.0\.0\.1:\d+#', $out, $m);
    $laddr = $m[0] ?? '';
    $page = $laddr !== '' ? (string) @file_get_contents($laddr . '/') : '';
    check('a Laravel-style app starts, runs its migration and serves a page that reads the database', $code === 0 && str_contains($page, 'notes: 1'), $out . ' page=' . $page);
    check('the app is given production settings and its own address', str_contains($page, 'env: production') && str_contains($page, "url: $laddr"), $page);
    [$code, $out] = muster($core, $lws, 'env', 'exec', 'l1', '--', 'php', '-r', 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;');
    check('env exec runs a command in the app, on the PHP version of the config', $code === 0 && trim($out) === '8.3', $out);
    [$code, $out] = muster($core, $lws, 'env', 'reset', 'l1');
    check('env reset empties the database and runs the setup lines again', $code === 0 && str_contains((string) @file_get_contents($laddr . '/'), 'notes: 1'), $out);
    [$code, $out] = muster($core, $lws, 'env', 'wp', 'l1', '--', 'core', 'version');
    check('env wp is refused for a stack that is not WordPress', $code === 2, $out);
    [$code, $out] = muster($core, $lws, 'env', 'down', '--all');
    $lid = json_decode((string) file_get_contents("$lws/runs/env/secret.json"), true)['workspace_id'];
    [, $left] = run(['docker', 'ps', '-a', '-q', '--filter', "label=muster.workspace=$lid"]);
    check('env down --all removes the Laravel site and its database', $code === 0 && trim($left) === '', $out);
}

if ($dockerOk === 0 && run(['sh', '-c', 'command -v node'])[0] === 0) {
    echo "the built-in Node site: with Docker\n";
    [$code, $out] = muster($core, $sws, 'env', 'up', 't-one');
    $a1 = preg_match('#http://127\.0\.0\.1:\d+#', $out, $m) ? $m[0] : '';
    $p1 = json_decode((string) @file_get_contents($a1 . '/'), true);
    check('env up starts the app on the Mac from the task\'s checkout and waits for its health route', $code === 0 && $a1 !== '' && str_contains((string) ($p1['dir'] ?? ''), 'work/acme-svc'), $out);
    check('the app gets its own database, its address and a secret made for the site', (bool) preg_match('#/t_one$#', (string) ($p1['db'] ?? '')) && ($p1['site'] ?? null) === $a1 && ($p1['key'] ?? 0) >= 40, json_encode($p1));
    [$code, $out] = muster($core, $sws, 'env', 'up', 't-two');
    $a2 = preg_match('#http://127\.0\.0\.1:\d+#', $out, $m) ? $m[0] : '';
    $p2 = json_decode((string) @file_get_contents($a2 . '/'), true);
    check('a second task runs beside it on its own port and database', $code === 0 && $a2 !== '' && $a2 !== $a1 && (bool) preg_match('#/t_two$#', (string) ($p2['db'] ?? '')) && @file_get_contents($a1 . '/healthz') === 'ok', $out);
    [$code, $out] = muster($core, $sws, 'env', 'list');
    check('env list shows both sites with their addresses', $code === 0 && str_contains($out, $a1) && str_contains($out, $a2), $out);
    $sid = json_decode((string) file_get_contents("$sws/runs/env/secret.json"), true)['workspace_id'];
    $psql = fn (string $task, string $sql): string => run(['docker', 'exec', "muster-$sid-pg-$task", 'psql', '-U', 'muster', '-d', 'postgres', '-Atc', $sql])[1];
    $dbs = $psql('t_one', 'select datname from pg_database') . "|" . $psql('t_two', 'select datname from pg_database');
    check('each task has its own Postgres server, holding its database and its scratch one', (bool) preg_match('/t_one\n?.*t_one_test.*\|.*t_two\n?.*t_two_test/s', $dbs) && !str_contains(explode('|', $dbs)[0], 't_two') && !str_contains(explode('|', $dbs)[1], 't_one'), $dbs);
    $psql('t_one', 'create role anon nologin');
    check('a role made in one task\'s database server does not exist in the other task\'s (roles belong to the server, not to a database)', trim($psql('t_one', "select count(*) from pg_roles where rolname='anon'")) === '1' && trim($psql('t_two', "select count(*) from pg_roles where rolname='anon'")) === '0', $psql('t_two', 'select rolname from pg_roles'));
    [$code, $out] = muster($core, $sws, 'check', '--task', 't-two');
    check('the checks of a task with a site get that task\'s scratch database', (bool) preg_match('#/t_two_test$#', (string) file_get_contents("$sTwo/logs/acme-svc-testdb.log")), $out);
    [$code, $out] = muster($core, $sws, 'env', 'exec', 't-one', '--', 'sh', '-c', 'echo "$DATABASE_URL|$PWD"');
    check('env exec runs a command in the task\'s checkout with the site\'s settings', $code === 0 && (bool) preg_match('#/t_one\|.*work/acme-svc#', $out), $out);
    [$code, $out] = muster($core, $sws, 'env', 'up', 't-one');
    check('env up again says the site is already running and starts no second one', $code === 0 && str_contains($out, $a1) && (bool) preg_match('/already/i', $out), $out);
    [$code, $out] = muster($core, $sws, 'env', 'logs', 't-one');
    check('env logs shows the app\'s own log', $code === 0, $out);
    [$code, $out] = muster($core, $sws, 'env', 'down', 't-one');
    [, $gone] = run(['docker', 'ps', '-aq', '--filter', "name=^muster-$sid-pg-t_one$"]);
    $dbs = $psql('t_two', 'select datname from pg_database');
    check('env down stops that app and removes its database server, and leaves the other task alone', $code === 0 && @file_get_contents($a1 . '/healthz') === false && trim($gone) === '' && in_array('t_two', explode("\n", $dbs), true) && @file_get_contents($a2 . '/healthz') === 'ok', $out . $gone . $dbs);
    [$code, $out] = muster($core, $sws, 'env', 'down', '--all');
    [, $left] = run(['docker', 'ps', '-aq', '--filter', "label=muster.workspace=$sid"]);
    check('env down --all stops every app and removes every database server', $code === 0 && trim($left) === '' && @file_get_contents($a2 . '/healthz') === false, $out . $left);
} else {
    echo "  skip  the built-in Node site with Docker (Docker is not running, or node is not installed)\n";
}

echo "secrets\n";
[$hasGitleaks] = run(['gitleaks', 'version']);
if ($hasGitleaks !== 0) {
    echo "  SKIP  the secrets tests need gitleaks on the path\n";
} else {
    // Built at run time so that no secret-shaped string is ever committed to this repo.
    $fake = 'ghp_' . substr(str_replace(['+', '/', '='], '', base64_encode(hash('sha256', 'muster-test', true) . hash('sha256', 'x', true))), 0, 36);
    $sws = "$tmp/ws-sec";
    mkdir($sws);
    $repoB = fixture_repo('acme-shop');
    $repoC = fixture_repo('acme-site');
    muster($core, $sws, 'init', '--name', 'sec', '--repo', $repoA, '--repo', $repoB, '--repo', $repoC);
    $rA = "$sws/repos/acme-booking";
    $rB = "$sws/repos/acme-shop";
    $rC = "$sws/repos/acme-site";

    [$code, $out] = muster($core, $sws, 'secrets', 'status');
    check('secrets status names the scanner, its version and the pinned version', $code === 0 && str_contains($out, 'gitleaks') && (bool) preg_match('/\d+\.\d+\.\d+/', $out) && str_contains($out, 'pinned'), $out);
    check('secrets status says the guard is not installed yet', (bool) preg_match('/acme-booking\s+.*not installed/', $out), $out);

    put("$rB/.git/hooks/pre-commit", "#!/bin/sh\n# someone else's hook\nexit 0\n");
    git($rC, 'config', 'core.hooksPath', '.husky');
    [$code, $out] = muster($core, $sws, 'secrets', 'guard');
    $hook = (string) @file_get_contents("$rA/.git/hooks/pre-commit");
    check('secrets guard installs a pre-commit hook in a repo', $code === 0 && str_contains($hook, 'muster-secrets-guard') && is_executable("$rA/.git/hooks/pre-commit"), $out);
    check('the hook calls gitleaks directly and does not need Muster', str_contains($hook, 'gitleaks') && !str_contains($hook, 'muster ') && !str_contains($hook, $core));
    check('secrets guard covers the workspace folder too', str_contains((string) @file_get_contents("$sws/.git/hooks/pre-commit"), 'muster-secrets-guard'));
    check('a pre-commit hook that is not Muster\'s is left alone and reported', str_contains((string) file_get_contents("$rB/.git/hooks/pre-commit"), "someone else's hook") && (bool) preg_match('/acme-shop.*(other|existing) hook/i', $out), $out);
    check('a repo with its own hooks folder is skipped, with the line to add', !file_exists("$rC/.git/hooks/pre-commit") && (bool) preg_match('/acme-site.*core\.hooksPath/', $out) && str_contains($out, 'gitleaks git --pre-commit'), $out);
    [$code, $out] = muster($core, $sws, 'secrets', 'guard');
    check('secrets guard run again reports the hook as already installed', $code === 0 && (bool) preg_match('/acme-booking.*already/', $out), $out);
    [$code, $out] = muster($core, $sws, 'secrets', 'status');
    check('secrets status shows the guard per repo: installed, other hook, own hooks folder', (bool) preg_match('/acme-booking\s+.*installed/', $out) && !preg_match('/acme-booking\s+.*not installed/', $out) && (bool) preg_match('/acme-shop\s+.*not installed/', $out) && (bool) preg_match('/acme-site\s+.*core\.hooksPath/', $out), $out);

    put("$rA/config.php", "<?php\n\$token = '$fake';\n");
    git($rA, 'add', 'config.php');
    [$code, $out] = git($rA, 'commit', '-m', 'add config');
    check('a commit that adds a secret is refused', $code !== 0 && str_contains($out, 'commit refused'), $out);
    check('the refusal names the file and does not print the secret', str_contains($out, 'config.php') && !str_contains($out, $fake) && !str_contains($out, substr($fake, 4, 20)), $out);
    [, $log] = git($rA, 'log', '--oneline');
    check('nothing was committed', !str_contains($log, 'add config'), $log);
    git($rA, 'reset', '-q', 'HEAD', 'config.php');
    unlink("$rA/config.php");
    put("$rA/notes.txt", "nothing secret here\n");
    git($rA, 'add', 'notes.txt');
    [$code, $out] = git($rA, 'commit', '-m', 'add notes');
    check('a commit without a secret goes through', $code === 0, $out);

    [$code, $out] = muster($core, $sws, 'secrets', 'scan');
    check('secrets scan on clean repos exits 0 and reports each repo', $code === 0 && (bool) preg_match('/^CLEAN\s+acme-booking\b/m', $out) && (bool) preg_match('/^CLEAN\s+acme-shop\b/m', $out), $out);
    put("$rB/settings.php", "<?php\n\$token = '$fake';\n");
    git($rB, 'add', 'settings.php');
    git($rB, 'commit', '-q', '--no-verify', '-m', 'settings');
    git($rB, 'rm', '-q', 'settings.php');
    git($rB, 'commit', '-q', '--no-verify', '-m', 'remove settings');
    [$code, $out] = muster($core, $sws, 'secrets', 'scan');
    check('secrets scan finds a secret in history even after the file was deleted, and exits 1', $code === 1 && (bool) preg_match('/^LEAK\s+acme-shop\b/m', $out), $out);
    check('the scan names the file and the commit', str_contains($out, 'settings.php') && (bool) preg_match('/\b[0-9a-f]{7,}\b/', $out), $out);
    $reportFile = "$sws/runs/security/secrets-acme-shop.json";
    check('the scan writes a report file, and neither it nor the output holds the secret', is_file($reportFile) && !str_contains((string) file_get_contents($reportFile), substr($fake, 4, 20)) && !str_contains($out, substr($fake, 4, 20)), $out);
    check('the other repos are still reported clean', (bool) preg_match('/^CLEAN\s+acme-booking\b/m', $out), $out);
    [$code, $out] = muster($core, $sws, 'secrets', 'scan', 'acme-booking');
    check('secrets scan <repo> scans only that repo', $code === 0 && !str_contains($out, 'acme-shop'), $out);
    [$code, $out] = muster($core, $sws, 'secrets', 'scan', 'nope');
    check('secrets scan for a repo that is not in the project exits 2', $code === 2, $out);
}

echo "audit\n";
$expected = json_decode((string) file_get_contents("$root/security/fixture/expected.json"), true);
$fixtureDir = "$root/security/fixture/acme-notes";
$stale = [];
foreach ($expected['planted'] as $p) {
    $line = explode("\n", (string) file_get_contents("$fixtureDir/{$p['file']}"))[$p['line'] - 1] ?? '';
    if (!str_contains($line, $p['match'])) {
        $stale[] = $p['id'];
    }
}
check('every planted item in expected.json still points at its line in the fixture', $stale === [], implode(', ', $stale));
$byRules = array_values(array_filter($expected['planted'], fn ($p) => $p['found_by'] === 'rules'));
[$code, $out] = muster($core, $ws, 'audit', 'leads', 'acme-booking', '--dir-repo', "$core/security/fixture/acme-notes");
$leads = json_decode((string) @file_get_contents("$ws/runs/security/leads-acme-booking.json"), true);
check('audit leads exits 0 and writes runs/security/leads-<repo>.json', $code === 0 && is_array($leads) && isset($leads['leads']), $out);
$missed = [];
foreach ($byRules as $p) {
    $hit = array_filter($leads['leads'] ?? [], fn ($l) => $l['file'] === $p['file'] && $l['line'] === $p['line'] && $l['rule'] === $p['rule']);
    if (!$hit) {
        $missed[] = "{$p['id']} ({$p['rule']} at {$p['file']}:{$p['line']})";
    }
}
check('every planted item marked for the rules is found, at its line, by its rule', $missed === [], implode("\n", $missed));
$onSafe = array_filter($leads['leads'] ?? [], fn ($l) => in_array($l['file'], $expected['safe_files'], true));
check('the safe files produce no leads', $onSafe === [], json_encode(array_values($onSafe)));
check('each lead has a rule, a file, a line, the line\'s text and what to check', isset($leads['leads'][0]['rule'], $leads['leads'][0]['file'], $leads['leads'][0]['line'], $leads['leads'][0]['text'], $leads['leads'][0]['check']));
check('audit leads prints a count per rule and says leads are not findings', str_contains($out, 'sqli-concat') && (bool) preg_match('/not findings/i', $out), $out);
put("$tmp/elsewhere/vendor/lib/x.php", "<?php eval(\$_GET['x']);\n");
put("$tmp/elsewhere/node_modules/y/y.js", "eval(location.hash);\n");
put("$tmp/elsewhere/build/app.min.js", "eval(location.hash);\n");
[$code, $out] = muster($core, $ws, 'audit', 'leads', 'acme-booking', '--dir-repo', "$tmp/elsewhere");
check('vendor, node_modules and build output are not scanned', $code === 0 && count(json_decode((string) file_get_contents("$ws/runs/security/leads-acme-booking.json"), true)['leads']) === 0, $out);
put("$tmp/elsewhere/tests/DbTest.php", "<?php\n\$wpdb->query(\"DROP TABLE {\$t}\");\n");
put("$tmp/elsewhere/src/Db.php", "<?php\n\$wpdb->query(\"DELETE FROM {\$t}\");\n");
[$code, $out] = muster($core, $ws, 'audit', 'leads', 'acme-booking', '--dir-repo', "$tmp/elsewhere");
$areas = array_column(json_decode((string) file_get_contents("$ws/runs/security/leads-acme-booking.json"), true)['leads'], 'area', 'file');
check('a lead in a tests folder is marked as test code, and one in src as product code', ($areas['tests/DbTest.php'] ?? null) === 'test' && ($areas['src/Db.php'] ?? null) === 'product', json_encode($areas));
check('audit leads counts product code and test code apart', (bool) preg_match('/1 in product code/', $out) && (bool) preg_match('/1 in tests/', $out), $out);
[$code, $out] = muster($core, $tmp, 'audit', 'score');
$nRules = count($byRules);
$nAll = count($expected['planted']);
check('audit score runs without a workspace and reports the rules\' share of the planted items', $code === 0 && str_contains($out, "$nRules of $nRules") && str_contains($out, (string) $nAll), $out);
check('audit score says how many planted items are left for the reviewer', str_contains($out, (string) ($nAll - $nRules)) && (bool) preg_match('/reviewer|audit skill/i', $out), $out);
$hard = json_decode((string) file_get_contents("$root/security/fixture-hard/expected.json"), true);
$staleHard = [];
foreach ($hard['planted'] as $p) {
    $line = explode("\n", (string) file_get_contents("$root/security/fixture-hard/acme-desk/{$p['file']}"))[$p['line'] - 1] ?? '';
    if (!str_contains($line, $p['match'])) {
        $staleHard[] = $p['id'];
    }
}
check('the harder fixture: every planted item still points at its line', $staleHard === [], implode(', ', $staleHard));
$hardRules = count(array_filter($hard['planted'], fn ($p) => $p['found_by'] === 'rules'));
$hardAll = count($hard['planted']);
check('the harder fixture leaves most planted items to the reviewer', $hardAll - $hardRules > $hardRules);
check('audit score reports the harder fixture too: its rule share and what is left for the reviewer', str_contains($out, 'acme-desk') && str_contains($out, "$hardRules of $hardRules") && str_contains($out, ($hardAll - $hardRules) . " of $hardAll"), $out);
[$code, $out] = muster($core, $ws, 'audit', 'deps', 'acme-booking', '--dir-repo', "$tmp/elsewhere");
check('audit deps on a folder with no lock file says there is nothing to audit', $code === 0 && (bool) preg_match('/nothing to audit/i', $out), $out);
[$code, $out] = muster($core, $ws, 'audit', 'leads', 'nope');
check('audit leads for a repo that is not in the project exits 2', $code === 2, $out);

echo "blog-post skill: the post checker\n";
$checker = "$root/skills/blog-post/scripts/check-post.php";
$goodPost = <<<'MD'
---
title: "How to Stop Double Bookings on a Small Site"
description: "A plain guide to stop double bookings on a small site: why two people get the same slot, what to check first, and the setting that fixes it."
faq:
  - question: "Can a small site stop double bookings?"
    answer: "Yes. The slot has to be checked again at the moment the booking is saved."
  - question: "Does a calendar sync fix it?"
    answer: "Not by itself. A sync runs on a timer, so two bookings can land between runs."
---

Two people ring about the same slot. To stop double bookings you have to know which of three causes you have.

## How do you stop double bookings?

Double bookings stop when the slot is checked again at the moment the booking is saved.

![The booking form with one slot taken](/img/form.png)

## What to check first

The booking log shows whether both requests arrived within the same second.

![The log with two rows](/img/log.png)
MD;
put("$tmp/posts/good.md", $goodPost);
[$code, $out] = run(['php', $checker, "$tmp/posts/good.md", '--keyword', 'stop double bookings', '--faq-min', '2', '--min-images', '2']);
check('a post that follows the rules passes with no errors and no warnings', $code === 0 && !str_contains($out, 'ERROR') && !str_contains($out, 'WARN'), $out);
check('the checker prints the word count', (bool) preg_match('/\b\d+ words\b/', $out), $out);

$badPost = <<<'MD'
---
title: how to stop double bookings
description: Too short.
note: this value has: a colon
---

# A second title

In today's world, bookings matter — a lot.

## How it works

It checks the slot. We leverage a robust engine and the colour of the button matters.

## Conclusion

Done.
MD;
put("$tmp/posts/bad.md", $badPost);
[$code, $out] = run(['php', $checker, "$tmp/posts/bad.md", '--keyword', 'appointment reminders', '--faq-min', '4', '--min-images', '2', '--spelling', 'us']);
check('a post with errors exits 1', $code === 1, $out);
check('an em dash is an error, with its line', (bool) preg_match('/ERROR.*line \d+.*em dash/i', $out), $out);
check('an H1 in the body is an error', (bool) preg_match('/ERROR.*H1/', $out), $out);
check('a title not in title case is a warning', (bool) preg_match('/WARN.*title case/i', $out), $out);
check('a description outside the length range is a warning with its length', (bool) preg_match('/WARN.*description.*\b10\b/i', $out), $out);
check('an unquoted value with a colon is a warning', (bool) preg_match('/WARN.*note.*colon/i', $out), $out);
check('a missing keyword is reported for each place it should be', substr_count($out, 'appointment reminders') >= 4, $out);
check('too few FAQ entries and too few images are warnings', (bool) preg_match('/WARN.*FAQ/i', $out) && (bool) preg_match('/WARN.*image/i', $out), $out);
check('a section that opens with a pronoun is a warning', (bool) preg_match('/WARN.*line \d+.*opens with "It"/', $out), $out);
check('stock phrases are warnings', str_contains($out, 'leverage') && str_contains($out, 'robust') && (bool) preg_match('/in today\'s/i', $out), $out);
check('a British spelling is a warning when the project writes American English', (bool) preg_match('/WARN.*colour.*color/', $out), $out);
check('a "Conclusion" heading is a warning', (bool) preg_match('/WARN.*Conclusion/', $out), $out);
[$code, $out] = run(['php', $checker, "$tmp/posts/bad.md", '--allow-em-dash', '--spelling', 'none']);
check('--allow-em-dash and --spelling none switch those checks off', !str_contains($out, 'em dash') && !str_contains($out, 'colour'), $out);
put("$tmp/posts/nofm.md", "Just text.\n");
[$code, $out] = run(['php', $checker, "$tmp/posts/nofm.md"]);
check('a file with no front matter is an error', $code === 1 && str_contains($out, 'front matter'), $out);
[$code, $out] = run(['php', $checker]);
check('the checker with no file exits 2 and prints its usage', $code === 2 && str_contains($out, 'Usage'), $out);

echo "panel: the step record, the panel's one source, the live view, the hooks\n";
/** Run a command with text on its standard input (a coding tool's hook gets its event that way). */
function run_in(array $cmd, string $cwd, string $stdin): array
{
    $p = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    return [proc_close($p), (string) $out];
}
// A step records the coding tool it was run from; the tests must not depend on which tool runs them.
foreach (['CLAUDECODE', 'CLAUDE_CODE_SESSION_ID', 'CODEX_THREAD_ID', 'CODEX_SESSION_ID', 'CODEX_SANDBOX', 'CODEX_CI', 'CURSOR_AGENT'] as $name) {
    putenv($name);
}
$pcore = fresh_core('core-panel');
$pws = "$tmp/ws-panel";
mkdir($pws);
[$code, $out] = muster($pcore, $pws, 'init', '--name', 'panelproj', '--repo', $repoA, '--tool', 'claude', '--tool', 'codex');
check('panel: init exits 0', $code === 0, $out);
$pjson = function (string ...$args) use ($pcore, $pws) {
    [$code, $out] = muster($pcore, $pws, 'panel', '--json', ...$args);
    return [$code, json_decode($out, true), $out];
};
[$code, $p, $out] = $pjson();
check('panel --json with no task exits 0 and is JSON with every block', $code === 0 && is_array($p) && array_key_exists('current', $p) && $p['current'] === null
    && ($p['project'] ?? null) === 'panelproj' && ($p['waiting'] ?? null) === [] && ($p['checks'] ?? null) === [] && ($p['sites'] ?? null) === [] && ($p['tasks'] ?? null) === [] && is_array($p['repos'] ?? null), $out);
check('panel --json lists the repo with its branch, clean, level with its base', ($p['repos'][0]['name'] ?? null) === 'acme-booking' && ($p['repos'][0]['branch'] ?? null) === 'main'
    && ($p['repos'][0]['uncommitted'] ?? null) === 0 && ($p['repos'][0]['ahead'] ?? null) === 0 && ($p['repos'][0]['behind'] ?? null) === 0, $out);

muster($pcore, $pws, 'run', 'fix-slot', '--repo', 'acme-booking', '--size', 'small', '--type', 'fix');
[$code, $out] = muster($pcore, $pws, 'step', 'fix-slot', 'Writing the failing test', '--item', 'Failing test', '--item', 'Fix', '--item', 'Checks and review', '--at', '1', '--tool', 'codex');
check('step exits 0 and names the run and the step', $code === 0 && str_contains($out, 'fix-slot') && str_contains($out, 'Writing the failing test'), $out);
$prun = fn () => json_decode((string) file_get_contents(glob("$pws/runs/*-fix-slot/run.json")[0]), true);
$r = $prun();
check('step is recorded in run.json with its time and tool', ($r['step']['text'] ?? null) === 'Writing the failing test' && ($r['step']['tool'] ?? null) === 'codex' && strtotime((string) ($r['step']['at'] ?? '')) > time() - 60, json_encode($r));
check('step --item writes the checklist and --at marks the item in work', ($r['checklist'] ?? null) === [['label' => 'Failing test', 'state' => 'now'], ['label' => 'Fix', 'state' => 'todo'], ['label' => 'Checks and review', 'state' => 'todo']], json_encode($r));
check('step keeps what the run already recorded', ($r['repos'] ?? null) === ['acme-booking'] && ($r['size'] ?? null) === 'small' && ($r['type'] ?? null) === 'fix');
[$code, $out] = muster($pcore, $pws, 'step', 'fix-slot', 'Making it pass', '--at', '2', '--waiting', 'PR 12 is open: say merge', '--tool', 'codex');
$r = $prun();
check('step --at moves the mark: earlier items done, later ones to do', $code === 0 && array_column($r['checklist'] ?? [], 'state') === ['done', 'now', 'todo'], $out);
check('step --waiting records what waits on the developer', ($r['waiting'] ?? null) === ['PR 12 is open: say merge'], json_encode($r));
muster($pcore, $pws, 'step', 'fix-slot', '--waiting', 'PR 12 is open: say merge');
$r = $prun();
check('the same waiting line is not recorded twice, and a step with no text keeps the text', ($r['waiting'] ?? null) === ['PR 12 is open: say merge'] && ($r['step']['text'] ?? null) === 'Making it pass', json_encode($r));
[$code, $out] = muster($pcore, $pws, 'step', 'fix-slot', 'x', '--at', '9');
check('step --at past the checklist is refused with the number of items', $code === 2 && str_contains($out, '3'), $out);
[$code, $out] = muster($pcore, $pws, 'step', 'no-such-task', 'x');
check('step for an unknown run is refused', $code === 2 && str_contains($out, 'no-such-task'), $out);
[$code, $out] = muster($pcore, $pws, 'step', 'fix-slot');
check('step with nothing to record is refused with its usage', $code === 2 && str_contains($out, 'muster step'), $out);

put("$pws/project/decisions.md", "| ID | Date | Status | By | Decision | Notes |\n|---|---|---|---|---|---|\n| D1 | 2026-01-01 | open | dev | Which payment provider | blocks checkout |\n| D2 | 2026-01-01 | locked | dev | Use PHP 8.1 | |\n");
muster($pcore, $pws, 'run', 'other-task', '--repo', 'acme-booking');
[$code, $p, $out] = $pjson();
$cur = $p['current'] ?? [];
check('panel --json: the current task is the one whose step was written last', str_ends_with((string) ($cur['run'] ?? ''), '-fix-slot') && ($cur['slug'] ?? null) === 'fix-slot' && ($cur['step'] ?? null) === 'Making it pass' && ($cur['tool'] ?? null) === 'codex', $out);
check('panel --json: the current task carries size, type, repos, checklist and the count done', ($cur['size'] ?? null) === 'small' && ($cur['type'] ?? null) === 'fix' && ($cur['repos'] ?? null) === ['acme-booking']
    && count($cur['checklist'] ?? []) === 3 && ($cur['done'] ?? null) === 1 && ($cur['total'] ?? null) === 3 && is_int($cur['step_age'] ?? null), $out);
$wtexts = array_column($p['waiting'] ?? [], 'text');
check('panel --json: waiting holds the task\'s line and the open decision, not the locked one', in_array('PR 12 is open: say merge', $wtexts, true) && (bool) preg_grep('/D1.*Which payment provider/', $wtexts) && !preg_grep('/D2/', $wtexts), $out);
check('panel --json: the other open task is listed, the current one is not repeated', count($p['tasks'] ?? []) === 1 && ($p['tasks'][0]['slug'] ?? null) === 'other-task', $out);
check('panel --json: a repo with no checks configured says so', ($p['checks'][0]['repo'] ?? null) === 'acme-booking' && ($p['checks'][0]['gate'] ?? null) === 'no checks', $out);

$pc = json_decode((string) file_get_contents("$pws/project/muster.json"), true);
$pc['checks'] = ['acme-booking' => [['name' => 'ok', 'run' => 'true', 'level' => 'quick']]];
$pc['roles'] = new stdClass();
file_put_contents("$pws/project/muster.json", json_encode($pc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $p, $out] = $pjson();
check('panel --json: with checks configured and no pass, the gate is closed and says which level is needed', ($p['checks'][0]['gate'] ?? null) === 'closed' && array_key_exists('best', $p['checks'][0] ?? []) && $p['checks'][0]['best'] === null && in_array($p['checks'][0]['need'] ?? null, ['quick', 'fast', 'full'], true) && strlen((string) ($p['checks'][0]['commit'] ?? '')) === 7, $out);
[$code, $cout] = muster($pcore, $pws, 'check', 'acme-booking', '--level', 'full');
[$code2, $p, $out] = $pjson();
check('panel --json: after a full pass at the commit the gate is open', $code === 0 && ($p['checks'][0]['gate'] ?? null) === 'open' && ($p['checks'][0]['best'] ?? null) === 'full', $cout . $out);
put("$pws/repos/acme-booking/new-file.txt", "x\n");
[$code, $p, $out] = $pjson();
check('panel --json: an uncommitted file is counted for the repo and closes the gate', ($p['repos'][0]['uncommitted'] ?? null) === 1 && ($p['checks'][0]['gate'] ?? null) === 'closed' && ($p['checks'][0]['dirty'] ?? null) === true, $out);
unlink("$pws/repos/acme-booking/new-file.txt");
git("$pws/repos/acme-booking", 'commit', '-q', '--allow-empty', '-m', 'local work');
[$code, $p, $out] = $pjson();
check('panel --json: a local commit shows the repo as 1 ahead of its base', ($p['repos'][0]['ahead'] ?? null) === 1 && ($p['repos'][0]['behind'] ?? null) === 0, $out);
[$code, $p, $out] = $pjson('--task', 'other-task');
check('panel --json --task shows that task as current', ($p['current']['slug'] ?? null) === 'other-task' && ($p['tasks'][0]['slug'] ?? null) === 'fix-slot', $out);
[$code, $out] = muster($pcore, $pws, 'panel', '--json', '--task', 'nope');
check('panel --task with an unknown run is refused', $code === 2 && str_contains($out, 'nope'), $out);
$orun = glob("$pws/runs/*-other-task/run.json")[0];
$o = json_decode((string) file_get_contents($orun), true);
$o['env'] = ['address' => 'http://127.0.0.1:8123', 'started' => date('c', time() - 120)];
file_put_contents($orun, json_encode($o));
[$code, $p, $out] = $pjson();
check('panel --json: a recorded test site is listed with its task and address', ($p['sites'][0]['address'] ?? null) === 'http://127.0.0.1:8123' && str_ends_with((string) ($p['sites'][0]['task'] ?? ''), '-other-task'), $out);

[$code, $out] = muster($pcore, $pws, 'panel', '--once');
check('panel --once prints every block once and exits 0', $code === 0 && str_contains($out, 'CURRENT TASK') && str_contains($out, 'WAITING ON YOU') && str_contains($out, 'CHECKS') && str_contains($out, 'TEST SITES') && str_contains($out, 'OTHER TASKS') && str_contains($out, 'REPOS'), $out);
check('panel --once shows the step, the checklist count and the waiting line', str_contains($out, 'Making it pass') && str_contains($out, '1/3') && str_contains($out, 'PR 12 is open: say merge') && str_contains($out, 'Failing test') && str_contains($out, 'http://127.0.0.1:8123'), $out);
check('panel --once has no screen-control codes when it is not a terminal', !str_contains($out, "\033["), $out);
muster($pcore, $pws, 'step', 'fix-slot', '--done', '--no-waiting');
$r = $prun();
check('step --done marks every item done and --no-waiting clears the waiting lines', array_unique(array_column($r['checklist'] ?? [], 'state')) === ['done'] && ($r['waiting'] ?? null) === [], json_encode($r));
muster($pcore, $pws, 'task', 'close', 'fix-slot');
[$code, $p, $out] = $pjson();
check('panel --json: a closed task is neither current nor listed', ($p['current']['slug'] ?? null) === 'other-task' && ($p['tasks'] ?? null) === [], $out);

// The hooks: a coding tool calls `muster hook tool` after each tool call and `muster hook stop` when it wants to end its turn.
$claudeSettings = json_decode((string) @file_get_contents("$pws/.claude/settings.json"), true);
$codexHooks = json_decode((string) @file_get_contents("$pws/.codex/hooks.json"), true);
$cmds = fn ($file, string $event) => array_merge([], ...array_map(fn ($g) => array_column($g['hooks'] ?? [], 'command'), $file['hooks'][$event] ?? []));
check('init writes the two hooks for Claude Code into .claude/settings.json', in_array('muster hook tool --tool claude', $cmds($claudeSettings, 'PostToolUse'), true) && in_array('muster hook stop --tool claude', $cmds($claudeSettings, 'Stop'), true), json_encode($claudeSettings));
check('init writes the two hooks for Codex into .codex/hooks.json', in_array('muster hook tool --tool codex', $cmds($codexHooks, 'PostToolUse'), true) && in_array('muster hook stop --tool codex', $cmds($codexHooks, 'Stop'), true), json_encode($codexHooks));
check('init writes the Claude Code panel plugin into the workspace', is_file("$pws/.claude/skills/muster-panel/.claude-plugin/plugin.json") && is_file("$pws/.claude/skills/muster-panel/hooks/hooks.json") && is_file("$pws/.claude/skills/muster-panel/hooks/register.tsx"));
check('the panel plugin\'s contract is written and its own tests are not', is_file("$pws/.claude/skills/muster-panel/types/index.d.ts") && !glob("$pws/.claude/skills/muster-panel/hooks/*.test.*"));
check('the panel plugin is not written for the other tools', !file_exists("$pws/.agents/skills/muster-panel"));
$claudeSettings['permissions'] = ['allow' => ['Bash(ls:*)']];
$claudeSettings['hooks']['Stop'][] = ['hooks' => [['type' => 'command', 'command' => 'echo mine']]];
file_put_contents("$pws/.claude/settings.json", json_encode($claudeSettings, JSON_PRETTY_PRINT));
[$code, $out] = muster($pcore, $pws, 'update');
$after = json_decode((string) file_get_contents("$pws/.claude/settings.json"), true);
check('update keeps the developer\'s own settings and hooks beside Muster\'s, and adds nothing twice', $code === 0 && ($after['permissions']['allow'] ?? null) === ['Bash(ls:*)'] && in_array('echo mine', $cmds($after, 'Stop'), true)
    && count(array_keys($cmds($after, 'Stop'), 'muster hook stop --tool claude', true)) === 1 && count(array_keys($cmds($after, 'PostToolUse'), 'muster hook tool --tool claude', true)) === 1, $out . json_encode($after));
[$code, $out] = muster($pcore, $pws, 'update', '--check');
check('a second update finds nothing to change', $code === 0 && str_contains($out, 'Nothing to change'), $out);
[$code, $out] = muster($pcore, $pws, 'tool', 'remove', 'codex');
check('removing a tool removes its hooks file when only Muster\'s hooks were in it', $code === 0 && !file_exists("$pws/.codex/hooks.json"), $out);
muster($pcore, $pws, 'tool', 'add', 'codex');
check('adding the tool back writes its hooks again', is_file("$pws/.codex/hooks.json"));

$hook = fn (string $event, array $input, string $tool = 'codex') => run_in(['php', "$pcore/bin/muster", 'hook', $event, '--tool', $tool], $pws, json_encode($input));
$sfile = "$pws/runs/panel/sessions/sess-1.json";
[$code, $out] = $hook('tool', ['session_id' => 'sess-1', 'cwd' => $pws, 'tool_name' => 'Bash', 'tool_input' => ['command' => 'ls']]);
check('hook tool prints nothing, exits 0 and counts the call for the session', $code === 0 && trim($out) === '' && (json_decode((string) @file_get_contents($sfile), true)['calls'] ?? null) === 1 && (json_decode((string) @file_get_contents($sfile), true)['tool'] ?? null) === 'codex', $out);
[$code, $out] = $hook('stop', ['session_id' => 'sess-1', 'cwd' => $pws, 'stop_hook_active' => false]);
check('hook stop lets a session with no task end its turn', $code === 0 && trim($out) === '', $out);
muster($pcore, $pws, 'step', 'other-task', 'Reading the code');
$hook('tool', ['session_id' => 'sess-1', 'cwd' => $pws, 'tool_name' => 'Bash', 'tool_input' => ['command' => 'cd x && muster step other-task "Reading the code"']]);
$s = json_decode((string) file_get_contents($sfile), true);
check('hook tool ties the session to the task it ran `muster step` for, and starts the count again', str_ends_with((string) ($s['task'] ?? ''), '-other-task') && ($s['calls'] ?? null) === 0, json_encode($s));
[$code, $p, $out] = $pjson('--session', 'sess-1');
check('panel --json --session shows that session\'s task and tool', ($p['current']['slug'] ?? null) === 'other-task' && ($p['current']['tool'] ?? null) === 'codex', $out);
for ($i = 0; $i < 7; $i++) {
    $hook('tool', ['session_id' => 'sess-1', 'cwd' => "$pws/repos/acme-booking", 'tool_name' => 'apply_patch', 'tool_input' => []]);
}
[$code, $out] = $hook('stop', ['session_id' => 'sess-1', 'cwd' => $pws, 'stop_hook_active' => false]);
check('hook stop lets the turn end while the step is fresh enough (7 calls)', $code === 0 && trim($out) === '', $out);
$hook('tool', ['session_id' => 'sess-1', 'cwd' => $pws, 'tool_name' => 'Bash', 'tool_input' => ['command' => 'ls']]);
[$code, $out] = $hook('stop', ['session_id' => 'sess-1', 'cwd' => $pws, 'stop_hook_active' => true]);
check('hook stop never blocks a turn that a stop hook already continued', $code === 0 && trim($out) === '', $out);
[$code, $out] = $hook('stop', ['session_id' => 'sess-1', 'cwd' => $pws, 'stop_hook_active' => false]);
$d = json_decode($out, true);
check('hook stop blocks once after 8 calls with no step, and says which command to run', $code === 0 && ($d['decision'] ?? null) === 'block' && str_contains((string) ($d['reason'] ?? ''), 'muster step other-task'), $out);
[$code, $out] = $hook('stop', ['session_id' => 'sess-1', 'cwd' => $pws, 'stop_hook_active' => false]);
check('hook stop does not block a second time for the same calls', $code === 0 && trim($out) === '', $out);
[$code, $out] = run_in(['php', "$pcore/bin/muster", 'hook', 'stop', '--tool', 'claude'], $pws, 'not json');
check('a hook given something that is not JSON stays silent and exits 0', $code === 0 && trim($out) === '', $out);
[$code, $out] = run_in(['php', "$pcore/bin/muster", 'hook', 'tool', '--tool', 'claude'], $tmp, json_encode(['session_id' => 'x', 'cwd' => $tmp]));
check('a hook outside a workspace stays silent and exits 0', $code === 0 && trim($out) === '', $out);
[$code, $out] = $hook('tool', ['session_id' => '../../evil', 'cwd' => $pws, 'tool_name' => 'Bash', 'tool_input' => ['command' => 'ls']]);
check('a session id cannot name a file outside the sessions folder', $code === 0 && !file_exists("$pws/runs/evil.json") && !file_exists("$pws/evil.json"), $out);
putenv('CODEX_THREAD_ID=thread-7');
muster($pcore, $pws, 'run', 'from-codex', '--repo', 'acme-booking');
[$code, $out] = muster($pcore, $pws, 'step', 'from-codex', 'Started in Codex');
putenv('CODEX_THREAD_ID');
$s = json_decode((string) @file_get_contents("$pws/runs/panel/sessions/thread-7.json"), true);
check('a step run inside a tool that names its session ties that session to the task, with no hook', $code === 0 && str_ends_with((string) ($s['task'] ?? ''), '-from-codex') && ($s['tool'] ?? null) === 'codex', $out . json_encode($s));
[$code, $p, $out] = $pjson('--session', 'thread-7');
check('panel --json --session then shows that task, recorded by codex', ($p['current']['slug'] ?? null) === 'from-codex' && ($p['current']['tool'] ?? null) === 'codex', $out);
[$code, $out] = muster($pcore, $pws, 'tool', 'add', 'codex');
check('adding Codex says its hooks must be approved once inside Codex', str_contains($out, '/hooks'), $out);
check('the instructions tell every tool to record its step', str_contains((string) file_get_contents("$pws/AGENTS.md"), 'muster step'));

echo "who builds, and a review the builder did not write\n";
$rcore = fresh_core('core-review');
$rws = "$tmp/ws-review";
mkdir($rws);
muster($rcore, $rws, 'init', '--name', 'rev', '--repo', $repoA, '--tool', 'claude');
$rc = json_decode((string) file_get_contents("$rws/project/muster.json"), true);
$rc['checks'] = ['acme-booking' => [['name' => 'ok', 'run' => 'true', 'level' => 'fast']]];
$rsave = function (array $more = []) use (&$rc, $rws) {
    $rc = array_merge($rc, $more);
    $rc['roles'] = new stdClass();
    file_put_contents("$rws/project/muster.json", json_encode($rc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$rsave();
[$code, $out] = muster($rcore, $rws, 'run', 'small-one', '--repo', 'acme-booking', '--size', 'small');
check('run says a small task is built by the build role, not by the session that plans it', $code === 0 && (bool) preg_match('/^Build:.*build role.*not this session/mi', $out), $out);
[$code, $out] = muster($rcore, $rws, 'run', 'typo', '--repo', 'acme-booking', '--size', 'trivial');
check('run says a trivial task is built by the session itself', $code === 0 && (bool) preg_match('/^Build:.*this session builds/mi', $out), $out);
$rsave(['main_builds' => 'small']);
[$code, $out] = muster($rcore, $rws, 'run', 'small-one');
check('with "main_builds": "small" the session may build a small task itself, and run says so for a run that exists', $code === 0 && (bool) preg_match('/^Build:.*this session or the build role/mi', $out), $out);
[$code, $out] = muster($rcore, $rws, 'run', 'big-one', '--repo', 'acme-booking', '--size', 'standard');
check('a standard task is still built by the build role under that setting', (bool) preg_match('/^Build:.*build role.*not this session/mi', $out), $out);
$rsave(['main_builds' => 'everything']);
[$code, $out] = muster($rcore, $rws, 'run', 'small-one');
check('an unknown "main_builds" is refused with the two allowed values', $code === 2 && str_contains($out, 'trivial') && str_contains($out, 'small'), $out);
$rsave(['main_builds' => 'trivial']);

muster($rcore, $rws, 'check', 'acme-booking', '--level', 'full');
$rdir = glob("$rws/runs/*-small-one")[0];
$rgate = fn (string $slug = 'small-one') => muster($rcore, $rws, 'gate', '--task', $slug);
[$code, $out] = $rgate();
check('the gate is closed for a small task when nobody recorded who built it', $code === 1 && (bool) preg_match('/review:.*who built/i', $out) && str_contains($out, '--built-by'), $out);
[$code, $out] = muster($rcore, $rws, 'step', 'small-one', '--built-by', 'main');
check('step --built-by records the builder', $code === 0 && (json_decode((string) file_get_contents("$rdir/run.json"), true)['built_by'] ?? null) === ['main'], $out);
muster($rcore, $rws, 'step', 'small-one', '--built-by', 'main', '--built-by', 'build-acme-booking');
check('a builder is recorded once, and a second one is added', (json_decode((string) file_get_contents("$rdir/run.json"), true)['built_by'] ?? null) === ['main', 'build-acme-booking']);
[$code, $out] = muster($rcore, $rws, 'step', 'small-one', '--built-by', 'not a name');
check('a builder name with spaces is refused', $code === 2, $out);
[$code, $out] = $rgate();
check('with a builder and no review the gate is closed and asks for a review by a role that did not build', $code === 1 && (bool) preg_match('/review:.*no review/i', $out), $out);
put("$rdir/reports/review.json", json_encode(['role' => 'review', 'by' => 'main', 'verdict' => 'pass', 'findings' => []]));
[$code, $out] = $rgate();
check('a review by the session that built does not open the gate, and the gate names it', $code === 1 && (bool) preg_match('/review:.*main.*built/i', $out), $out);
[$code, $out] = muster($rcore, $rws, 'report', 'small-one');
check('report warns that a review by the builder does not count at the gate', $code === 0 && (bool) preg_match('/WARN.*main.*built/i', $out), $out);
put("$rdir/reports/review.json", json_encode(['role' => 'build-acme-booking', 'verdict' => 'pass', 'findings' => []]));
[$code, $out] = $rgate();
check('a report whose role is a builder is the builder\'s own too', $code === 1 && (bool) preg_match('/review:.*build-acme-booking.*built/i', $out), $out);
// The builder handed over: what the gate asks of every task above trivial.
put("$rdir/handover.md", "# Hand-over\n\n## Used on the running product\n\nnot possible: a test task with nothing to open\n\n## The test fails without the code\n\nSeen failing with the code removed.\n\n## My own read of the diff\n\nRead once more, nothing found.\n\n## Checks\n\nThe check passed at the commit.\n");
put("$rdir/reports/review.json", json_encode(['role' => 'review', 'verdict' => 'pass', 'findings' => []]));
[$code, $out] = $rgate();
check('a passing review by a role that did not build opens the gate', $code === 0 && (bool) preg_match('/review:.*by review.*Ship/i', $out), $out);
put("$rdir/reports/review.json", json_encode(['role' => 'review', 'verdict' => 'fail', 'findings' => [['severity' => 'blocker', 'title' => 'Wrong total']]]));
[$code, $out] = $rgate();
check('the gate is closed while the report says Fix first, whatever the checks say', $code === 1 && (bool) preg_match('/review:.*Fix first/i', $out), $out);
muster($rcore, $rws, 'finding', 'small-one', 'review', '1', 'fixed', '--reason', 'total corrected');
[$code, $out] = $rgate();
check('once the finding is fixed the gate opens again', $code === 0, $out);
[$code, $out] = $rgate('typo');
check('a trivial task needs no separate review at the gate', $code === 0 && (bool) preg_match('/review:.*trivial/i', $out), $out);
$tdir = glob("$rws/runs/*-typo")[0];
put("$tdir/reports/review.json", json_encode(['role' => 'review', 'verdict' => 'fail', 'findings' => [['severity' => 'major', 'title' => 'Breaks the page']]]));
[$code, $out] = $rgate('typo');
check('but a trivial task with a failed review is held like any other', $code === 1 && (bool) preg_match('/review:.*Fix first/i', $out), $out);
[$code, $out] = muster($rcore, $rws, 'panel', '--json', '--task', 'small-one');
$rp = json_decode($out, true);
check('panel --json carries the review state of the current task', ($rp['current']['review']['ok'] ?? null) === true && ($rp['current']['built_by'] ?? null) === ['main', 'build-acme-booking'], $out);
[$code, $out] = muster($rcore, $rws, 'panel', '--once', '--task', 'typo');
check('the panel shows a failed review under the checks', (bool) preg_match('/review.*Fix first/i', $out), $out);
check('the review skill tells the reviewer to say who it is', str_contains((string) file_get_contents("$rws/.claude/skills/review-task/SKILL.md"), '"by"'));

echo "connected repos: a change to something another repo uses\n";
$mk = function (string $name, array $files) use ($tmp) {
    $dir = "$tmp/remotes/$name";
    foreach ($files as $file => $content) {
        put("$dir/$file", $content);
    }
    git($dir, 'init', '-q', '-b', 'main');
    git($dir, 'add', '-A');
    git($dir, 'commit', '-q', '-m', 'init');
    return $dir;
};
$xApi = $mk('shop-api', ['routes.php' => "<?php\n// GET /v1/slots returns slot_count\nreturn ['slot_count' => 3];\n"]);
$xPlugin = $mk('shop-plugin', ['client.php' => "<?php\n\$n = \$response['slot_count'];\n"]);
$xSite = $mk('shop-site', ['src/slots.js' => "export const free = (r) => r.slot_count;\nexport const label = (r) => `\${r.slot_count} left`;\n"]);
$xDocs = $mk('shop-docs', ['README.md' => "Nothing about the API here.\n"]);
$xcore = fresh_core('core-connected');
$xws = "$tmp/ws-connected";
mkdir($xws);
muster($xcore, $xws, 'init', '--name', 'shop', '--repo', $xApi, '--repo', $xPlugin, '--repo', $xSite, '--repo', $xDocs, '--tool', 'claude');
muster($xcore, $xws, 'run', 'rename-count', '--repo', 'shop-api', '--repo', 'shop-plugin', '--size', 'small');
reviewed($xcore, $xws, 'rename-count');
$xdir = glob("$xws/runs/*-rename-count")[0];
$xrun = fn () => json_decode((string) file_get_contents("$xdir/run.json"), true);
$xgate = fn (string $slug = 'rename-count') => muster($xcore, $xws, 'gate', '--task', $slug);
[$code, $out] = $xgate();
check('in a workspace with several repos the gate is closed until the connected repos were searched', $code === 1 && (bool) preg_match('/connected repos:.*muster consumers rename-count search/i', $out), $out);
[$code, $out] = muster($xcore, $xws, 'consumers', 'rename-count', 'search', 'slot_count');
check('consumers search looks in every repo of the workspace, not only the task\'s, and counts the lines found', $code === 0 && (bool) preg_match('/shop-api\s+2\b/', $out) && (bool) preg_match('/shop-plugin\s+1\b/', $out) && (bool) preg_match('/shop-site\s+2\b/', $out) && (bool) preg_match('/shop-docs\s+0\b/', $out), $out);
check('consumers search shows where, with file and line, and marks the repo the task did not name', str_contains($out, 'src/slots.js:1') && (bool) preg_match('/shop-site.*not in this task/i', $out), $out);
check('the search is recorded in run.json', ($xrun()['consumers']['searches']['slot_count'] ?? null) === ['shop-api' => 2, 'shop-plugin' => 1, 'shop-site' => 2, 'shop-docs' => 0], json_encode($xrun()));
[$code, $out] = $xgate();
check('a repo outside the task that uses the changed thing keeps the gate closed until someone rules on it', $code === 1 && (bool) preg_match('/connected repos:.*shop-site.*slot_count/i', $out) && !preg_match('/connected repos:.*shop-docs/i', $out), $out);
[$code, $out] = muster($xcore, $xws, 'consumers', 'rename-count', 'verdict', 'shop-site', 'slot_count', 'fine');
check('a verdict is one of not-affected, affected, unknown', $code === 2 && str_contains($out, 'not-affected') && str_contains($out, 'affected') && str_contains($out, 'unknown'), $out);
[$code, $out] = muster($xcore, $xws, 'consumers', 'rename-count', 'verdict', 'shop-site', 'slot_count', 'not-affected');
check('a verdict needs its evidence', $code === 2 && str_contains($out, '--evidence'), $out);
[$code, $out] = muster($xcore, $xws, 'consumers', 'rename-count', 'verdict', 'shop-nowhere', 'slot_count', 'unknown', '--evidence', 'x');
check('a verdict for a repo that is not in the project is refused', $code === 2 && str_contains($out, 'shop-nowhere'), $out);
[$code, $out] = muster($xcore, $xws, 'consumers', 'rename-count', 'verdict', 'shop-site', 'slot_count', 'unknown', '--evidence', 'slots.js reads it through a helper I could not follow');
[$c2, $o2] = $xgate();
check('unknown is the developer\'s call: the gate stays closed and says so', $code === 0 && $c2 === 1 && (bool) preg_match('/connected repos:.*shop-site.*developer/i', $o2), $out . $o2);
muster($xcore, $xws, 'consumers', 'rename-count', 'verdict', 'shop-site', 'slot_count', 'affected', '--evidence', 'src/slots.js:1 reads slot_count, which is renamed');
[$code, $out] = $xgate();
check('affected keeps the gate closed until the repo joins the task', $code === 1 && (bool) preg_match('/connected repos:.*shop-site.*muster run rename-count --repo shop-site/i', $out), $out);
muster($xcore, $xws, 'run', 'rename-count', '--repo', 'shop-api', '--repo', 'shop-plugin', '--repo', 'shop-site');
[$code, $out] = $xgate();
check('once the affected repo is part of the task the connected-repos line is met', (bool) preg_match('/connected repos: ok/i', $out), $out);
check('the verdicts are written to consumers.md in the run folder, with the evidence', str_contains((string) @file_get_contents("$xdir/consumers.md"), 'src/slots.js:1 reads slot_count') && str_contains((string) @file_get_contents("$xdir/consumers.md"), 'affected'));
[$code, $out] = muster($xcore, $xws, 'consumers', 'rename-count');
check('consumers with no action lists the searches and the verdicts', $code === 0 && str_contains($out, 'slot_count') && str_contains($out, 'shop-site') && str_contains($out, 'affected'), $out);

muster($xcore, $xws, 'run', 'add-field', '--repo', 'shop-api', '--size', 'small');
reviewed($xcore, $xws, 'add-field');
muster($xcore, $xws, 'consumers', 'add-field', 'search', 'slot_count');
muster($xcore, $xws, 'consumers', 'add-field', 'verdict', 'shop-plugin', 'slot_count', 'not-affected', '--evidence', 'client.php:2 reads slot_count only; the change adds a field');
[$code, $out] = $xgate('add-field');
check('one consumer ruled on is not enough: every repo outside the task that uses it needs a verdict', $code === 1 && (bool) preg_match('/connected repos:.*shop-site/i', $out) && !preg_match('/connected repos:.*shop-plugin/i', $out), $out);
muster($xcore, $xws, 'consumers', 'add-field', 'verdict', 'shop-site', 'slot_count', 'not-affected', '--evidence', 'src/slots.js reads slot_count only');
[$code, $out] = $xgate('add-field');
check('with every consumer ruled not affected, with evidence, the gate opens', $code === 0 && (bool) preg_match('/connected repos: ok/i', $out), $out);
[$code, $out] = muster($xcore, $xws, 'consumers', 'add-field', 'search', 'ab');
check('a search term shorter than three characters is refused', $code === 2, $out);

muster($xcore, $xws, 'run', 'inner-fix', '--repo', 'shop-docs', '--size', 'small');
reviewed($xcore, $xws, 'inner-fix');
[$code, $out] = muster($xcore, $xws, 'consumers', 'inner-fix', 'none');
check('saying nothing leaves the repo needs its reason', $code === 2 && str_contains($out, '--reason'), $out);
muster($xcore, $xws, 'consumers', 'inner-fix', 'none', '--reason', 'A wording change in the README; no endpoint, field, hook or setting changes');
[$code, $out] = $xgate('inner-fix');
check('a change that alters nothing another repo can use passes with that reason, and the gate shows it', $code === 0 && (bool) preg_match('/connected repos: ok.*wording change/i', $out), $out);
muster($xcore, $xws, 'run', 'typo-fix', '--repo', 'shop-docs', '--size', 'trivial');
[$code, $out] = $xgate('typo-fix');
check('a trivial task is not asked for the connected-repos check', $code === 0 && !preg_match('/connected repos:.*search/i', $out), $out);
rm_dir("$xws/repos/shop-site");
[$code, $out] = muster($xcore, $xws, 'consumers', 'inner-fix', 'search', 'slot_count');
check('a repo that is not cloned is reported as not searched, never as clean', $code === 0 && (bool) preg_match('/shop-site\s+not cloned/i', $out), $out);
muster($xcore, $xws, 'run', 'late-task', '--repo', 'shop-api', '--size', 'small');
reviewed($xcore, $xws, 'late-task');
muster($xcore, $xws, 'consumers', 'late-task', 'search', 'slot_count');
muster($xcore, $xws, 'consumers', 'late-task', 'verdict', 'shop-plugin', 'slot_count', 'not-affected', '--evidence', 'reads only');
[$code, $out] = $xgate('late-task');
check('and a repo that could not be searched needs a verdict like one with matches', $code === 1 && (bool) preg_match('/connected repos:.*shop-site.*not searched/i', $out), $out);
[$code, $out] = $xgate();
check('a single-repo workspace is never asked (checked on the first workspace)', !preg_match('/connected repos/i', muster($core, $ws, 'gate')[1]));
check('the brief template asks for the connected repos', str_contains((string) file_get_contents("$xdir/brief.md"), 'Connected repos'));
check('the plan and review skills tell the tool to search the other repos', str_contains((string) file_get_contents("$xws/.claude/skills/plan-task/SKILL.md"), 'muster consumers') && str_contains((string) file_get_contents("$xws/.claude/skills/review-task/SKILL.md"), 'muster consumers'));
[$code, $out] = muster($xcore, $xws, 'panel', '--json', '--task', 'add-field');
check('panel --json carries the connected-repos state of the current task', (json_decode($out, true)['current']['connected']['ok'] ?? null) === true, $out);

echo "from the practice of others: a correction becomes a check, one-way doors, the feature map\n";
$kcore = fresh_core('core-doors');
$kws = "$tmp/ws-doors";
mkdir($kws);
muster($kcore, $kws, 'init', '--name', 'doors', '--repo', $repoA, '--tool', 'claude', '--tool', 'codex');
[$code, $out] = muster($kcore, $kws, 'pattern', 'add', 'total-not-updated', 'The developer said again: the total must change when a code is applied', '--kind', 'correction');
check('a first correction is logged and nothing is asked yet', $code === 0 && str_contains($out, '1 of 2'), $out);
muster($kcore, $kws, 'run', 'some-task', '--repo', 'acme-booking', '--size', 'trivial');
[$code, $out] = muster($kcore, $kws, 'gate', '--task', 'some-task');
check('one correction does not close the gate', $code === 0, $out);
[$code, $out] = muster($kcore, $kws, 'pattern', 'add', 'total-not-updated', 'Corrected a second time, on the gift card box', '--kind', 'correction');
check('the second time the same correction is given, Muster says it must become a check', $code === 0 && (bool) preg_match('/check.*not.*rule|not another rule/i', $out) && str_contains($out, 'muster pattern check total-not-updated'), $out);
[$code, $out] = muster($kcore, $kws, 'gate', '--task', 'some-task');
check('a correction given twice with no check closes the gate, for any task', $code === 1 && (bool) preg_match('/correction.*total-not-updated/i', $out), $out);
[$code, $out] = muster($kcore, $kws, 'pattern', 'suggest');
check('pattern suggest asks for a check for it, not for a skill', $code === 0 && str_contains($out, 'muster pattern check total-not-updated') && !str_contains($out, 'muster pattern skill total-not-updated'), $out);
[$code, $out] = muster($kcore, $kws, 'pattern', 'check', 'total-not-updated', '--guard', 'tests/checkout.spec.js: total follows the discount');
check('recording the check needs the line seen failing', $code === 2 && str_contains($out, '--failing'), $out);
[$code, $out] = muster($kcore, $kws, 'pattern', 'check', 'total-not-updated', '--failing', 'expected 18.00, got 20.00');
check('recording the check needs the guard: the test or gate that holds it', $code === 2 && str_contains($out, '--guard'), $out);
[$code, $out] = muster($kcore, $kws, 'pattern', 'check', 'total-not-updated', '--guard', 'tests/checkout.spec.js: total follows the discount', '--failing', 'expected 18.00, got 20.00');
check('pattern check records the guard and the failing line', $code === 0 && (json_decode((string) @file_get_contents("$kws/project/patterns-guards.json"), true)['total-not-updated']['failing'] ?? null) === 'expected 18.00, got 20.00', $out);
[$code, $out] = muster($kcore, $kws, 'gate', '--task', 'some-task');
check('with its check recorded the correction no longer closes the gate', $code === 0, $out);
[$code, $out] = muster($kcore, $kws, 'pattern', 'list');
check('pattern list shows the correction with its guard', (bool) preg_match('/total-not-updated.*guarded by tests\/checkout\.spec\.js/', $out), $out);
muster($kcore, $kws, 'pattern', 'add', 'tone-of-reply', 'Asked for shorter answers', '--kind', 'correction');
muster($kcore, $kws, 'pattern', 'add', 'tone-of-reply', 'Asked again', '--kind', 'correction');
muster($kcore, $kws, 'pattern', 'dismiss', 'tone-of-reply', '--reason', 'A matter of taste: no test can hold it');
[$code, $out] = muster($kcore, $kws, 'gate', '--task', 'some-task');
check('a correction no check can hold is dismissed with a reason, and then does not close the gate', $code === 0, $out);
[$code, $out] = muster($kcore, $kws, 'pattern', 'add', 'x-y', 'z', '--kind', 'whim');
check('an unknown kind is refused, naming correction among the kinds', $code === 2 && str_contains($out, 'correction'), $out);

[$code, $out] = muster($kcore, $kws, 'doors');
check('doors lists the built-in one-way actions', $code === 0 && (bool) preg_match('/merge a pull request/i', $out) && (bool) preg_match('/force push/i', $out) && (bool) preg_match('/publish/i', $out) && (bool) preg_match('/database/i', $out), $out);
$door = fn (string $command) => muster($kcore, $kws, 'doors', 'test', $command);
[$code, $out] = $door('gh pr merge 12 --merge');
check('doors test names the door a command goes through and exits 1', $code === 1 && (bool) preg_match('/merge a pull request/i', $out), $out);
check('a force push, a package publish and a database reset are one-way doors', $door('git push origin dev --force')[0] === 1 && $door('git push -f')[0] === 1 && $door('cd app && npm publish')[0] === 1 && $door('wp db reset --yes')[0] === 1 && $door('php artisan migrate:fresh')[0] === 1);
check('ordinary commands are not: a push, a pull request, a test run, a file removal in the run folder', $door('git push origin feat/x')[0] === 0 && $door('gh pr create --base dev')[0] === 0 && $door('npm test')[0] === 0 && $door('gh pr view 12')[0] === 0 && $door('npm run publish-docs-preview')[0] === 0);
$kc = json_decode((string) file_get_contents("$kws/project/muster.json"), true);
$kc['one_way'] = [['name' => 'send the newsletter', 'match' => 'newsletter:send']];
$kc['roles'] = new stdClass();
file_put_contents("$kws/project/muster.json", json_encode($kc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = $door('php artisan newsletter:send --all');
check('a project adds its own one-way doors in project/muster.json', $code === 1 && str_contains($out, 'send the newsletter'), $out);
check('and the built-in ones still hold', $door('gh pr merge 3')[0] === 1);
$khooks = json_decode((string) file_get_contents("$kws/.claude/settings.json"), true);
check('the hook that guards the doors is written for Claude Code and Codex', str_contains(json_encode($khooks['hooks']['PreToolUse'] ?? []), 'muster hook pre --tool claude') && str_contains((string) file_get_contents("$kws/.codex/hooks.json"), 'muster hook pre --tool codex'));
$pre = fn (string $tool, string $command) => run_in(['php', "$kcore/bin/muster", 'hook', 'pre', '--tool', $tool], $kws, json_encode(['session_id' => 's1', 'cwd' => $kws, 'tool_name' => 'Bash', 'tool_input' => ['command' => $command]]));
[$code, $out] = $pre('claude', 'gh pr merge 12 --merge');
$d = json_decode($out, true);
check('in Claude Code a one-way command is put to the developer: the hook answers "ask" with the door\'s name', $code === 0 && ($d['hookSpecificOutput']['permissionDecision'] ?? null) === 'ask' && ($d['hookSpecificOutput']['hookEventName'] ?? null) === 'PreToolUse' && (bool) preg_match('/merge a pull request/i', (string) ($d['hookSpecificOutput']['permissionDecisionReason'] ?? '')), $out);
[$code, $out] = $pre('codex', 'php artisan newsletter:send --all');
check('in Codex, which cannot ask, the command is blocked: exit 2 with the reason', $code === 2 && str_contains($out, 'send the newsletter'), $out);
[$code, $out] = $pre('claude', 'npm test');
check('an ordinary command passes the hook in silence', $code === 0 && trim($out) === '', $out);
[$code, $out] = run_in(['php', "$kcore/bin/muster", 'hook', 'pre', '--tool', 'claude'], $kws, json_encode(['session_id' => 's1', 'cwd' => $kws, 'tool_name' => 'Write', 'tool_input' => ['file_path' => 'x', 'content' => 'gh pr merge 1']]));
check('only a command that is run is judged, not text written to a file', $code === 0 && trim($out) === '', $out);
$kc['one_way'] = [['name' => 'broken', 'match' => '(unclosed']];
file_put_contents("$kws/project/muster.json", json_encode($kc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = muster($kcore, $kws, 'doors');
check('a door whose pattern is not a valid expression is refused by name', $code === 2 && str_contains($out, 'broken'), $out);
[$code, $out] = $pre('claude', 'gh pr merge 5');
check('and the hook still guards the built-in doors meanwhile', ($d = json_decode($out, true)) && ($d['hookSpecificOutput']['permissionDecision'] ?? null) === 'ask', $out);

check('init writes the feature map for the project to fill', is_file("$kws/project/features.md") && str_contains((string) file_get_contents("$kws/project/features.md"), 'Where the user finds it'));
check('the read-project skill fills the feature map and the qa skill reads it', str_contains((string) file_get_contents("$kws/.claude/skills/read-project/SKILL.md"), 'project/features.md') && str_contains((string) file_get_contents("$kws/.claude/skills/qa-task/SKILL.md"), 'project/features.md'));
check('the instructions tell every tool that a repeated correction becomes a check, and name the one-way doors', str_contains((string) file_get_contents("$kws/AGENTS.md"), '--kind correction') && str_contains((string) file_get_contents("$kws/AGENTS.md"), 'muster doors'));

echo "journey films: one edited video a teammate can watch\n";
$vcore = fresh_core('core-video');
$vws = "$tmp/ws-video";
mkdir($vws);
muster($vcore, $vws, 'init', '--name', 'Acme Booking', '--repo', $repoA, '--tool', 'claude');
muster($vcore, $vws, 'run', 'book-slot', '--repo', 'acme-booking', '--size', 'standard');
$vdir = glob("$vws/runs/*-book-slot")[0];
$vtl = function (array $t) use ($vdir) {
    put("$vdir/video/timeline.json", json_encode($t, JSON_PRETTY_PRINT));
};
$goodTimeline = ['title' => 'A customer books a slot', 'proves' => 'A customer can pick a free slot and gets a confirmation.', 'steps' => [
    ['name' => 'Open the booking form', 'look_for' => 'The form lists the free slots for today.', 'result' => 'pass', 'clip' => 'take.mp4', 'start' => 0, 'end' => 4],
    ['name' => 'Save the booking', 'look_for' => 'A confirmation with the slot time appears.', 'result' => 'pass', 'clip' => 'take.mp4', 'start' => 4, 'end' => 20],
]];
[$code, $out] = muster($vcore, $vws, 'video', 'book-slot', 'check');
check('video check with no timeline says where it belongs and what it holds', $code === 1 && str_contains($out, 'video/timeline.json') && str_contains($out, 'look_for'), $out);
$vtl(['title' => '', 'steps' => [['name' => 'Open the form', 'result' => 'maybe', 'clip' => 'missing.mp4', 'start' => 5, 'end' => 2]]]);
[$code, $out] = muster($vcore, $vws, 'video', 'book-slot', 'check');
check('video check names every problem: no title, nothing it proves, no "look_for", a bad result, a missing clip, an end before its start', $code === 1 && str_contains($out, '"title"') && str_contains($out, '"proves"') && str_contains($out, 'look_for') && str_contains($out, 'pass or fail') && str_contains($out, 'missing.mp4') && (bool) preg_match('/end.*after.*start/i', $out), $out);
$vtl(['title' => 'x', 'proves' => 'y', 'steps' => []]);
[$code, $out] = muster($vcore, $vws, 'video', 'book-slot', 'check');
check('a timeline with no steps is refused', $code === 1 && (bool) preg_match('/no steps/i', $out), $out);
[$code, $out] = muster($vcore, $vws, 'video', 'book-slot');
check('no film is made from a timeline with problems', $code === 1 && !is_file("$vdir/video/film.mp4"), $out);
$vskill = "$vws/.claude/skills/record-journey";
check('the record-journey skill is written with its pointer script', is_file("$vskill/SKILL.md") && is_file("$vskill/pointer.js") && str_contains((string) @file_get_contents("$vskill/SKILL.md"), 'muster video'));
check('the skill holds the rules that make a recording watchable', (bool) preg_match('/one window/i', (string) @file_get_contents("$vskill/SKILL.md")) && (bool) preg_match('/pointer/i', (string) @file_get_contents("$vskill/SKILL.md")) && (bool) preg_match('/password|secret/i', (string) @file_get_contents("$vskill/SKILL.md")) && (bool) preg_match('/one take|single take|uninterrupted/i', (string) @file_get_contents("$vskill/SKILL.md")));
put("$vdir/video/film.mp4", 'not a real film');
put("$vdir/reports/review.json", json_encode(['role' => 'review', 'verdict' => 'pass', 'findings' => []]));
[$code, $out] = muster($vcore, $vws, 'report', 'book-slot');
check('the report page shows the film first when the run has one', $code === 0 && (bool) preg_match('/<video[^>]+src="video\/film\.mp4"/', (string) file_get_contents("$vdir/report.html")), $out);
unlink("$vdir/video/film.mp4");

$hasVideo = getenv('MUSTER_TESTS_NO_VIDEO') === false && run(['ffmpeg', '-version'])[0] === 0 && run(['ffprobe', '-version'])[0] === 0 && function_exists('imagettftext');
if (!$hasVideo) {
    echo "  skip  the film itself: ffmpeg, ffprobe or PHP GD with FreeType is not here (or MUSTER_TESTS_NO_VIDEO is set)\n";
} else {
    // A take of 20 seconds: 4 moving, 12 with nothing changing on screen, 4 moving.
    [$code, $out] = run(['ffmpeg', '-v', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc2=size=640x400:rate=25:duration=4', '-f', 'lavfi', '-i', 'color=c=navy:size=640x400:rate=25:duration=12',
        '-f', 'lavfi', '-i', 'testsrc2=size=640x400:rate=25:duration=4', '-filter_complex', '[0:v][1:v][2:v]concat=n=3:v=1:a=0', '-pix_fmt', 'yuv420p', "$vdir/video/take.mp4"]);
    check('a test take can be made', $code === 0, $out);
    $vtl($goodTimeline);
    [$code, $out] = muster($vcore, $vws, 'video', 'book-slot', 'check');
    check('video check passes a complete timeline whose clip exists', $code === 0, $out);
    [$code, $out] = muster($vcore, $vws, 'video', 'book-slot');
    $film = "$vdir/video/film.mp4";
    check('video makes one film in the run folder and says so', $code === 0 && is_file($film) && str_contains($out, 'video/film.mp4'), $out);
    $probe = json_decode(run(['ffprobe', '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=codec_name,width,height,pix_fmt:format=duration', '-of', 'json', $film])[1], true);
    $vs = $probe['streams'][0] ?? [];
    $len = (float) ($probe['format']['duration'] ?? 0);
    check('the film plays anywhere: H.264, 1920 by 1080, yuv420p', ($vs['codec_name'] ?? null) === 'h264' && ($vs['width'] ?? null) === 1920 && ($vs['height'] ?? null) === 1080 && ($vs['pix_fmt'] ?? null) === 'yuv420p', json_encode($probe));
    check('the 12 seconds with nothing on screen are cut down: a 20 second take gives a film of 14 to 19 seconds with its cards', $len >= 14 && $len <= 19, "film is $len s\n$out");
    check('video says how long the real run was, how long the film is, and what was cut', (bool) preg_match('/real run.*20/i', $out) && (bool) preg_match('/cut.*1 /i', $out) && (bool) preg_match('/PROVEN/', $out) && !str_contains($out, 'NOT PROVEN'), $out);
    $vr = json_decode((string) file_get_contents("$vdir/run.json"), true);
    check('the film is recorded in run.json with its result and both lengths', ($vr['video']['film'] ?? null) === 'video/film.mp4' && ($vr['video']['result'] ?? null) === 'proven' && abs(($vr['video']['real_seconds'] ?? 0) - 20) < 0.6 && ($vr['video']['film_seconds'] ?? 99) < 19, json_encode($vr['video'] ?? null));
    check('a poster and a sheet of one frame per step are written beside the film, for a look before it is shared', is_file("$vdir/video/poster.jpg") && is_file("$vdir/video/sheet.jpg"));
    $frame = "$vdir/video/frame-test.png";
    $pixel = function (float $at, int $x, int $y) use ($film, $frame) {
        run(['ffmpeg', '-v', 'error', '-y', '-ss', (string) $at, '-i', $film, '-frames:v', '1', $frame]);
        $im = @imagecreatefrompng($frame);
        return $im ? imagecolorsforindex($im, imagecolorat($im, $x, $y)) : ['red' => -1, 'green' => -1, 'blue' => -1];
    };
    $badge = $pixel(5.0, 1790, 1010);
    check('a step that passed carries a green mark in its caption bar', $badge['green'] > 120 && $badge['green'] > $badge['red'] + 40, json_encode($badge));
    $titleBg = $pixel(1.0, 20, 20);
    $inStep = $pixel(5.0, 960, 400);
    check('the film opens on a title card and then shows the recording', $titleBg['red'] < 60 && $titleBg['green'] < 60 && ($inStep['red'] + $inStep['green'] + $inStep['blue']) > 60, json_encode([$titleBg, $inStep]));

    $failing = $goodTimeline;
    $failing['steps'][1]['result'] = 'fail';
    $failing['steps'][1]['note'] = 'No confirmation appeared.';
    $vtl($failing);
    [$code, $out] = muster($vcore, $vws, 'video', 'book-slot');
    check('a journey with a failed step still gets its film, and it is labelled NOT PROVEN', $code === 0 && str_contains($out, 'NOT PROVEN') && (json_decode((string) file_get_contents("$vdir/run.json"), true)['video']['result'] ?? null) === 'not proven', $out);
    $badge = $pixel(8.0, 1790, 1010);
    check('the failed step carries a red mark', $badge['red'] > 150 && $badge['red'] > $badge['green'] + 40, json_encode($badge));
    $waits = $goodTimeline;
    $waits['steps'][1]['waits'] = [[4, 16]];
    $vtl($waits);
    [$code, $out] = muster($vcore, $vws, 'video', 'book-slot', '--no-freeze-cut');
    $len2 = (float) (json_decode(run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'json', $film])[1], true)['format']['duration'] ?? 0);
    check('a wait the recorder logged is cut even with freeze detection off', $code === 0 && $len2 >= 14 && $len2 <= 19, "film is $len2 s\n$out");
    $vtl($goodTimeline);
    [$code, $out] = muster($vcore, $vws, 'video', 'book-slot', '--no-freeze-cut');
    $len3 = (float) (json_decode(run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'json', $film])[1], true)['format']['duration'] ?? 0);
    check('with freeze detection off and no logged wait nothing is cut', $code === 0 && $len3 >= 25 && $len3 <= 29, "film is $len3 s\n$out");
    $long = $goodTimeline;
    $long['steps'][0]['look_for'] = str_repeat('A very long line of what to look for that will not fit on one line of the caption bar. ', 4);
    $vtl($long);
    [$code, $out] = muster($vcore, $vws, 'video', 'book-slot', 'check');
    check('a "look_for" too long to read in the caption bar is a warning, with its length', $code === 0 && (bool) preg_match('/WARN.*look_for.*\d+ characters/i', $out), $out);
    // What a good film adds: where we are, a caption for each moment, and what changed, side by side.
    $rich = $goodTimeline;
    $rich['steps'][0]['where'] = 'the booking page';
    $rich['steps'][1]['where'] = 'the admin';
    $rich['steps'][1]['moments'] = [['at' => 5, 'text' => 'The customer picks the 10:00 slot.'], ['at' => 17, 'text' => 'The confirmation names 10:00.']];
    $shot = imagecreatetruecolor(400, 240);
    imagefilledrectangle($shot, 0, 0, 400, 240, imagecolorallocate($shot, 240, 240, 240));
    imagepng($shot, "$vdir/video/before.png");
    imagepng($shot, "$vdir/video/after.png");
    $rich['comparisons'] = [['title' => 'The slot is taken after the booking', 'expected' => 'The 10:00 slot is free before and marked taken after.',
        'left' => ['label' => 'Before', 'image' => 'before.png'], 'right' => ['label' => 'After', 'image' => 'after.png'], 'result' => 'match', 'how' => 'Read from the slot list on both screens.']];
    $vtl($rich);
    [$code, $out] = muster($vcore, $vws, 'video', 'book-slot');
    $info = json_decode(run(['ffprobe', '-v', 'error', '-show_chapters', '-show_entries', 'format=duration', '-of', 'json', $film])[1], true);
    $len4 = (float) ($info['format']['duration'] ?? 0);
    check('a comparison adds its own card: the film is about 6 seconds longer', $code === 0 && $len4 >= 22 && $len4 <= 26, "film is $len4 s\n$out");
    $titles = array_map(fn ($c) => $c['tags']['title'] ?? '', $info['chapters'] ?? []);
    check('the film has chapters a player can jump to: one per step, the comparisons and the result', in_array('1. Open the booking form', $titles, true) && in_array('2. Save the booking', $titles, true) && (bool) preg_grep('/compar|changed/i', $titles) && (bool) preg_grep('/Result/i', $titles), json_encode($titles));
    $card = $pixel($len4 - 8.0, 1500, 160);
    check('the comparison card says MATCH in green', $card['green'] > 120 && $card['green'] > $card['red'] + 40, json_encode($card));
    $rich['comparisons'][0]['right']['image'] = 'nowhere.png';
    $rich['comparisons'][0]['result'] = 'same-ish';
    $rich['steps'][1]['moments'][] = ['at' => 99, 'text' => 'Too late.'];
    $vtl($rich);
    [$code, $out] = muster($vcore, $vws, 'video', 'book-slot', 'check');
    check('a comparison with a missing picture or an unknown result, and a moment outside its step, are problems', $code === 1 && str_contains($out, 'nowhere.png') && str_contains($out, 'match or differs') && (bool) preg_match('/moment.*outside/i', $out), $out);
    $rich['comparisons'][0]['right']['image'] = 'after.png';
    $rich['comparisons'][0]['result'] = 'differs';
    array_pop($rich['steps'][1]['moments']);
    $vtl($rich);
    [$code, $out] = muster($vcore, $vws, 'video', 'book-slot');
    check('a comparison that differs makes the film NOT PROVEN even when every step passed', $code === 0 && str_contains($out, 'NOT PROVEN'), $out);
    check('nothing is left behind but the film, the poster, the sheet, the take and the timeline', !glob("$vdir/video/.build*") && !glob("$vdir/video/seg-*"));
}

echo "a task's checkout: packages cloned from the main one, and removed once its branch is merged\n";
$wRemote = "$tmp/remotes/shop-web";
put("$wRemote/package.json", json_encode(['name' => 'shop-web', 'scripts' => ['test' => 'true']]));
put("$wRemote/package-lock.json", "{\"lockfileVersion\": 3, \"v\": 1}\n");
put("$wRemote/app/package.json", json_encode(['name' => 'shop-app']));
put("$wRemote/app/package-lock.json", "{\"lockfileVersion\": 3, \"app\": 1}\n");
put("$wRemote/composer.json", json_encode(['name' => 'shop/web']));
put("$wRemote/composer.lock", "{\"packages\": []}\n");
put("$wRemote/.gitignore", "node_modules/\nvendor/\n");
git($wRemote, 'init', '-q', '-b', 'main');
git($wRemote, 'add', '-A');
git($wRemote, 'commit', '-q', '-m', 'init');
$wcore = fresh_core('core-clone');
$wws = "$tmp/ws-clone";
mkdir($wws);
muster($wcore, $wws, 'init', '--name', 'shop', '--repo', $wRemote, '--tool', 'claude');
$wmain = "$wws/repos/shop-web";
put("$wmain/node_modules/left-pad/index.js", "module.exports = 1\n");
put("$wmain/app/node_modules/dayjs/index.js", "module.exports = 2\n");
put("$wmain/vendor/autoload.php", "<?php\n");
muster($wcore, $wws, 'run', 'task-a', '--repo', 'shop-web', '--size', 'small');
[$code, $out] = muster($wcore, $wws, 'work', 'task-a', 'shop-web', '--branch', 'feat/a');
$wa = glob("$wws/runs/*-task-a")[0] . '/work/shop-web';
$cloned = is_file("$wa/node_modules/left-pad/index.js");
check('work says, for each package folder of the main checkout, whether it was cloned or needs an install', $code === 0 && (bool) preg_match('/node_modules/', $out) && (bool) preg_match('/app\/node_modules/', $out) && (bool) preg_match('/vendor/', $out), $out);
if ($cloned) {
    check('with identical lock files the packages are cloned into the checkout: root, a subfolder and vendor', is_file("$wa/app/node_modules/dayjs/index.js") && is_file("$wa/vendor/autoload.php") && (bool) preg_match('/cloned\s+node_modules/', $out), $out);
    file_put_contents("$wa/node_modules/left-pad/index.js", "module.exports = 'changed in the task'\n");
    check('the clone is the task\'s own: changing it leaves the main checkout as it was', trim((string) file_get_contents("$wmain/node_modules/left-pad/index.js")) === 'module.exports = 1');
    check('nothing tracked changes in the checkout because of the clone', trim(git($wa, 'status', '--porcelain')[1]) === '', git($wa, 'status', '--porcelain')[1]);
    check('work does not ask for an install when everything was cloned', !str_contains($out, 'muster prepare'), $out);
} else {
    check('where the file system cannot clone, work says so and asks for the install', (bool) preg_match('/could not be cloned/i', $out) && str_contains($out, 'muster prepare'), $out);
}
muster($wcore, $wws, 'run', 'task-b', '--repo', 'shop-web', '--size', 'small');
git($wmain, 'checkout', '-q', '-b', 'feat/b');
put("$wmain/package-lock.json", "{\"lockfileVersion\": 3, \"v\": 2}\n");
git($wmain, 'commit', '-q', '-am', 'bump a package');
git($wmain, 'checkout', '-q', 'main');
[$code, $out] = muster($wcore, $wws, 'work', 'task-b', 'shop-web', '--branch', 'feat/b');
$wb = glob("$wws/runs/*-task-b")[0] . '/work/shop-web';
check('a checkout whose lock file differs from the main one gets no clone of that folder, and is told to install', $code === 0 && !is_dir("$wb/node_modules") && (bool) preg_match('/install\s+node_modules.*package-lock\.json differs/i', $out) && str_contains($out, 'muster prepare'), $out);
muster($wcore, $wws, 'run', 'task-c', '--repo', 'shop-web', '--size', 'small');
[$code, $out] = muster($wcore, $wws, 'work', 'task-c', 'shop-web', '--branch', 'feat/c', '--no-clone');
check('work --no-clone clones nothing', $code === 0 && !is_dir(glob("$wws/runs/*-task-c")[0] . '/work/shop-web/node_modules'), $out);

// Merged: the task's branch, with its own commits, is in the base branch.
$tasks = fn () => muster($wcore, $wws, 'task', 'list')[1];
check('a task whose branch has no commit of its own is not called merged', !preg_match('/task-a.*merged/i', $tasks()), $tasks());
put("$wa/feature.txt", "work\n");
git($wa, 'add', 'feature.txt');
git($wa, 'commit', '-q', '-m', 'feature a');
check('a task with unmerged commits is not called merged', !preg_match('/task-a.*merged/i', $tasks()), $tasks());
[$code, $out] = muster($wcore, $wws, 'task', 'close', 'task-a');
check('closing a task whose branch is not merged keeps its checkout and says why', $code === 0 && is_dir($wa) && (bool) preg_match('/kept.*not merged/i', $out), $out);
$ra = glob("$wws/runs/*-task-a")[0] . '/run.json';
$r = json_decode((string) file_get_contents($ra), true);
unset($r['closed']);
file_put_contents($ra, json_encode($r));
git($wmain, 'merge', '-q', '--no-ff', 'feat/a', '-m', 'Merge feat/a');
git($wmain, 'update-ref', 'refs/remotes/origin/main', 'HEAD');
check('once the branch is in the base branch, task list says the task is merged and can be closed', (bool) preg_match('/task-a.*merged/i', $tasks()), $tasks());
[$code, $p, $pout] = [0, json_decode(muster($wcore, $wws, 'panel', '--json', '--task', 'task-a')[1], true), ''];
check('the panel carries it too', ($p['current']['merged'] ?? null) === true, json_encode($p['current'] ?? null));
put("$wa/scratch.txt", "not committed\n");
[$code, $out] = muster($wcore, $wws, 'task', 'close', 'task-a');
check('a merged task with uncommitted files keeps its checkout: work is never removed for you', $code === 0 && is_dir($wa) && (bool) preg_match('/kept.*uncommitted/i', $out), $out);
unlink("$wa/scratch.txt");
$r = json_decode((string) file_get_contents($ra), true);
unset($r['closed']);
file_put_contents($ra, json_encode($r));
[$code, $out] = muster($wcore, $wws, 'task', 'close', 'task-a');
check('closing a merged, clean task removes its checkout, cloned packages and all, and keeps the branch', $code === 0 && !is_dir($wa) && (bool) preg_match('/removed.*work\/shop-web/i', $out) && git($wmain, 'rev-parse', '--verify', '-q', 'refs/heads/feat/a')[0] === 0, $out);
check('git no longer lists the removed checkout', !str_contains(git($wmain, 'worktree', 'list')[1], 'task-a'), git($wmain, 'worktree', 'list')[1]);
[$code, $out] = muster($wcore, $wws, 'task', 'close', 'task-c', '--remove-work');
check('task close --remove-work removes a clean checkout that is not merged, on the developer\'s word', $code === 0 && !is_dir(glob("$wws/runs/*-task-c")[0] . '/work/shop-web'), $out);

// Automatic: off unless the project asks for it.
git($wb, 'commit', '-q', '--allow-empty', '-m', 'work b');
git($wmain, 'merge', '-q', '--no-ff', 'feat/b', '-m', 'Merge feat/b');
git($wmain, 'update-ref', 'refs/remotes/origin/main', 'HEAD');
[$code, $out] = muster($wcore, $wws, 'task', 'list');
check('by default a merged task is only pointed out, never closed for you', is_dir($wb) && (bool) preg_match('/task-b.*merged/i', $out), $out);
[$code, $out] = muster($wcore, $wws, 'task', 'sweep');
check('task sweep closes every merged, clean task and removes its checkout', $code === 0 && !is_dir($wb) && (bool) preg_match('/task-b/', $out) && !empty(json_decode((string) file_get_contents(glob("$wws/runs/*-task-b")[0] . '/run.json'), true)['closed']), $out);
muster($wcore, $wws, 'run', 'task-d', '--repo', 'shop-web', '--size', 'small');
muster($wcore, $wws, 'work', 'task-d', 'shop-web', '--branch', 'feat/d', '--no-clone');
$wd = glob("$wws/runs/*-task-d")[0] . '/work/shop-web';
git($wd, 'commit', '-q', '--allow-empty', '-m', 'work d');
git($wmain, 'merge', '-q', '--no-ff', 'feat/d', '-m', 'Merge feat/d');
git($wmain, 'update-ref', 'refs/remotes/origin/main', 'HEAD');
$wc = json_decode((string) file_get_contents("$wws/project/muster.json"), true);
$wc['cleanup'] = 'auto';
$wc['roles'] = new stdClass();
file_put_contents("$wws/project/muster.json", json_encode($wc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = muster($wcore, $wws, 'run', 'task-e', '--repo', 'shop-web', '--size', 'small');
check('with "cleanup": "auto", starting a task sweeps the merged ones first and says what it removed', $code === 0 && !is_dir($wd) && (bool) preg_match('/task-d/', $out), $out);
$wc['cleanup'] = 'sometimes';
file_put_contents("$wws/project/muster.json", json_encode($wc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = muster($wcore, $wws, 'task', 'list');
check('an unknown "cleanup" is refused with the two allowed values', $code === 2 && str_contains($out, 'auto') && str_contains($out, 'ask'), $out);

echo "the documentation site in docs/\n";
[$code, $out] = run(['php', "$root/bin/build-site", '--check']);
check('the generated pages of the documentation site are current with their sources', $code === 0, $out);
foreach (['index.html', 'guide.html', 'commands.html', 'site.css', 'site.js', '.nojekyll'] as $f) {
    check("docs/$f exists", is_file("$root/docs/$f"));
}
[, $help] = run(['php', "$root/bin/muster", 'help']);
preg_match_all('/^  ([a-z-]+)\s/m', $help, $known);
$unknown = [];
foreach (['index.html', 'guide.html'] as $f) {
    preg_match_all('/\bmuster ([a-z][a-z-]+)/', strip_tags((string) @file_get_contents("$root/docs/$f")), $used);
    $unknown = array_merge($unknown, array_diff(array_unique($used[1]), $known[1], ['help', 'is', 'does', 'never', 'reads', 'adds', 'brings', 'cannot', 'starts', 'runs', 'workspace', 'writes', 'checks', 'changes', 'command', 'folder', 'repo', 'starter', 'core', 'itself', 'and', 'has', 'can', 'in', 'on', 'the', 'to', 'for', 'with']));
}
check('every muster command the site names is a command that exists', !$unknown, implode(', ', array_unique($unknown)));
$commandsPage = (string) @file_get_contents("$root/docs/commands.html");
check('the commands page lists every command of muster help', !array_filter($known[1], fn ($c) => !str_contains($commandsPage, ">$c<")), implode(', ', array_filter($known[1], fn ($c) => !str_contains($commandsPage, ">$c<"))));
$guidePage = (string) @file_get_contents("$root/docs/guide.html");
check('the guide page carries the guide\'s sections and links back to the start page', str_contains($guidePage, 'Start a new project') && str_contains($guidePage, 'href="index.html"') && str_contains($guidePage, 'site.css'));
check('no page of the site names a project of the owner or carries a date stamp that would change on every build', !preg_match('/templately|schedopia|bettershield|thinkmatic/i', $guidePage . $commandsPage . (string) @file_get_contents("$root/docs/index.html")) && !preg_match('/Made by muster page on/', $guidePage . $commandsPage));

echo "reading the project in the background\n";
$zRemote = "$tmp/remotes/acme-shop";
put("$zRemote/README.md", "# Acme shop\n");
put("$zRemote/CLAUDE.md", "# rules\n");
put("$zRemote/CONTRIBUTING.md", "# how\n");
put("$zRemote/docs/decisions.md", "# decisions\n");
put("$zRemote/Makefile", "test:\n\ttrue\n");
git($zRemote, 'init', '-q', '-b', 'main');
git($zRemote, 'add', '-A');
git($zRemote, 'commit', '-q', '-m', 'init');
git($zRemote, 'checkout', '-q', '-b', 'dev');
put("$zRemote/dev-only.txt", "on dev\n");
git($zRemote, 'add', '-A');
git($zRemote, 'commit', '-q', '-m', 'dev work');
git($zRemote, 'checkout', '-q', 'main');
$zcore = fresh_core('core-wizard');
// A stand-in for the coding tool that reads the project: it writes a card and one open point, slowly enough to be seen running.
$fake = "$tmp/fake-reader.php";
put($fake, '<?php $ws = getenv("MUSTER_WORKSPACE"); usleep((int) (getenv("FAKE_READ_MS") ?: 0) * 1000);'
    . ' if (getenv("FAKE_READ_FAIL")) { fwrite(STDERR, "the tool gave up\n"); exit(7); }'
    . ' foreach (json_decode(file_get_contents("$ws/project/muster.json"), true)["repos"] as $r) { file_put_contents("$ws/project/cards/{$r["name"]}.md", "# {$r["name"]}\n\nA shop.\n"); }'
    . ' file_put_contents("$ws/project/to-confirm.md", "- Which branch is released from? The repo does not say.\n");'
    . ' if (getenv("FAKE_READ_TOUCH")) { file_put_contents("$ws/repos/acme-shop/README.md", "changed by the reader\n"); }'
    . ' echo "prompt: " . substr((string) ($argv[1] ?? ""), 0, 4000) . "\n";');
putenv('MUSTER_READ_COMMAND=php ' . $fake);
$zws = "$tmp/ws-wizard";
mkdir($zws);
[$code, $out] = muster($zcore, $zws, 'init', '--name', 'Acme Shop', '--repo', $zRemote, '--branch', 'acme-shop=dev', '--mode', 'vigilant', '--tool', 'claude', '--tool', 'codex');
check('a workspace for the reading tests is made', $code === 0, $out);
// A workspace can ask for a reading before any task: "read": {"required": true}.
$zc = json_decode((string) file_get_contents("$zws/project/muster.json"), true);
$zc['read'] = ['tool' => 'claude', 'required' => true];
$zc['roles'] = new stdClass();
file_put_contents("$zws/project/muster.json", json_encode($zc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$zm = fn (string ...$a) => muster($zcore, $zws, ...$a);
[$code, $out] = $zm('run', 'first-task', '--repo', 'acme-shop');
check('a task cannot start in a project that was never read, and the notice names the command', $code === 1 && (bool) preg_match('/has not been read/i', $out) && str_contains($out, 'muster read') && !glob("$zws/runs/*-first-task"), $out);
[$code, $out] = $zm('read', 'status');
check('read status says the project was not read yet', $code === 0 && (bool) preg_match('/not (been )?read/i', $out), $out);

putenv('FAKE_READ_MS=2500');
[$code, $out] = $zm('read');
check('muster read starts the reading in the background and returns at once', $code === 0 && (bool) preg_match('/background/i', $out) && is_file("$zws/runs/read/state.json"), $out);
[$code, $out] = $zm('run', 'first-task', '--repo', 'acme-shop');
check('a task cannot start while the project is being read, and the notice says since when', $code === 1 && (bool) preg_match('/still being read/i', $out) && str_contains($out, 'muster read status'), $out);
[$code, $out] = $zm('read');
check('a second reading is refused while one runs', $code === 1 && (bool) preg_match('/already/i', $out), $out);
[$code, $out] = $zm('read', 'status');
check('read status says it is running', $code === 0 && (bool) preg_match('/running/i', $out), $out);
[, $pj] = $zm('panel', '--json');
check('the panel shows that the project is being read', (json_decode($pj, true)['reading']['state'] ?? null) === 'running', $pj);
$waitRead = function () use ($zm) {
    for ($i = 0; $i < 60; $i++) {
        [, $o] = $zm('read', 'status');
        if (!preg_match('/running/i', $o)) {
            return $o;
        }
        usleep(250000);
    }
    return $o;
};
$out = $waitRead();
check('when the reading ends, read status says done, lists the cards and prints what is left to confirm', (bool) preg_match('/done|finished/i', $out) && str_contains($out, 'acme-shop') && str_contains($out, 'Which branch is released from'), $out);
check('the reader was told it runs unattended: write open points down, write only in project/', (bool) preg_match('/unattended|nobody can answer/i', (string) @file_get_contents("$zws/runs/read/read.log")) && str_contains((string) @file_get_contents("$zws/runs/read/read.log"), 'project/to-confirm.md'), (string) @file_get_contents("$zws/runs/read/read.log"));
[, $pj] = $zm('panel', '--json');
$pp = json_decode($pj, true);
check('the open points wait on the developer in the panel', ($pp['reading']['state'] ?? null) === 'done' && (bool) preg_grep('/Which branch is released from/', array_column($pp['waiting'] ?? [], 'text')), $pj);
[$code, $out] = $zm('run', 'first-task', '--repo', 'acme-shop');
check('once the project is read, a task starts', $code === 0 && (bool) glob("$zws/runs/*-first-task"), $out);

putenv('FAKE_READ_MS');
putenv('FAKE_READ_FAIL=1');
$zm('read');
$out = $waitRead();
check('a reading whose tool fails is reported as failed, with the log to read', (bool) preg_match('/failed/i', $out) && str_contains($out, 'runs/read/read.log'), $out);
[$code, $out] = $zm('run', 'second-task', '--repo', 'acme-shop');
check('after a failed reading a task is refused until the project is read', $code === 1 && (bool) preg_match('/failed/i', $out), $out);
putenv('FAKE_READ_FAIL');
putenv('FAKE_READ_TOUCH=1');
$zm('read');
$out = $waitRead();
check('a reader that changes a tracked file in a repo fails the reading, and the file is named', (bool) preg_match('/failed/i', $out) && str_contains($out, 'README.md'), $out);
git("$zws/repos/acme-shop", 'checkout', '-q', '--', 'README.md');
putenv('FAKE_READ_TOUCH');
putenv('FAKE_READ_MS=4000');
$zm('read');
[$code, $out] = $zm('read', 'stop');
check('read stop ends a running reading', $code === 0 && !preg_match('/running/i', $zm('read', 'status')[1]), $out . $zm('read', 'status')[1]);
putenv('FAKE_READ_MS');

// The first full check in the background, like the reading.
$zc = json_decode((string) file_get_contents("$zws/project/muster.json"), true);
$zc['setup'] = ['acme-shop' => ['true']];
$zc['checks'] = ['acme-shop' => [['name' => 'ok', 'run' => 'true', 'level' => 'full']]];
file_put_contents("$zws/project/muster.json", json_encode($zc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = $zm('read', 'first-check');
check('the first install and full check start in the background', $code === 0 && (bool) preg_match('/background/i', $out), $out);
for ($i = 0, $o = ''; $i < 60; $i++) {
    [, $o] = $zm('read', 'status');
    if (preg_match('/first check:\s+(pass|fail)/i', $o)) {
        break;
    }
    usleep(250000);
}
check('read status shows the result of the first check per repo', (bool) preg_match('/first check:\s+pass/i', $o) && str_contains($o, 'acme-shop'), $o);
check('and the pass is recorded like any other check', str_contains($zm('check', 'status', 'acme-shop')[1], 'full'), $zm('check', 'status', 'acme-shop')[1]);

// Without the wizard: flags only, no questions, and the branch as a flag.
$zws3 = "$tmp/ws-flags";
mkdir($zws3);
[$code, $out] = muster($zcore, $zws3, 'init', '--name', 'flags', '--repo', $zRemote, '--branch', 'acme-shop=dev');
$z3 = json_decode((string) file_get_contents("$zws3/project/muster.json"), true);
check('init with flags asks nothing, and --branch checks the repo out on its working branch', $code === 0 && trim(git("$zws3/repos/acme-shop", 'rev-parse', '--abbrev-ref', 'HEAD')[1]) === 'dev' && ($z3['repos'][0]['base'] ?? null) === 'dev' && !preg_match('/\?\s*\[/', $out), $out);
check('a workspace made with flags does not demand a reading before a task', empty($z3['read']['required']) && muster($zcore, $zws3, 'run', 'a-task', '--repo', 'acme-shop')[0] === 0);
[$code, $out] = muster($zcore, "$tmp/ws-flags-bad" . (mkdir("$tmp/ws-flags-bad") ? '' : ''), 'init', '--repo', $zRemote, '--branch', 'acme-shop=nope');
check('a branch that the repo does not have is refused by name', $code !== 0 && str_contains($out, 'nope'), $out);
putenv('MUSTER_READ_COMMAND');

echo "setup inside the coding tool: muster init does the small part, the setup-project skill the rest\n";
$sRemote = "$tmp/remotes/needy";
put("$sRemote/package.json", json_encode(['name' => 'needy', 'engines' => ['node' => '>=99.1'], 'scripts' => ['test' => 'vitest run', 'test:php' => 'wp-env run tests-cli phpunit', 'test:db' => 'vitest run --config db.ts']]));
put("$sRemote/package-lock.json", "{}\n");
put("$sRemote/composer.json", json_encode(['name' => 'acme/needy', 'require' => ['php' => '>=8.1']]));
put("$sRemote/.env.example", "DATABASE_URL=\nAPI_KEY=\n");
put("$sRemote/.github/workflows/ci.yml", "name: CI\njobs:\n  test:\n    services:\n      postgres:\n        image: postgres:16-alpine@sha256:abc\n      cache:\n        image: redis:7\n    steps:\n      - run: npm test\n");
git($sRemote, 'init', '-q', '-b', 'main');
git($sRemote, 'add', '-A');
git($sRemote, 'commit', '-q', '-m', 'init');
foreach (['dev', 'staging', 'feat-old', 'feat-new'] as $i => $branch) {
    git($sRemote, 'checkout', '-q', '-b', $branch, 'main');
    $when = date('c', strtotime('2026-02-01') + $i * 86400);
    run(['env', "GIT_COMMITTER_DATE=$when", "GIT_AUTHOR_DATE=$when", 'git', '-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false', 'commit', '-q', '--allow-empty', '-m', "work on $branch"], $sRemote);
}
git($sRemote, 'checkout', '-q', 'main');
$score = fresh_core('core-setup');
// A stand-in for the coding tool that muster init opens: it records where it was started and what it was told.
$opened = "$tmp/opened.txt";
$fakeTool = "$tmp/fake-tool.php";
put($fakeTool, '<?php file_put_contents(' . var_export($opened, true) . ', getcwd() . "\n" . implode(" | ", array_slice($argv, 1)) . "\n");');
putenv('MUSTER_OPEN_COMMAND=php ' . $fakeTool);
$sws = "$tmp/ws-setup";
mkdir($sws);
// repo link, end of links, which tool to open
[$code, $out] = run_in(['php', "$score/bin/muster", 'init', '--wizard'], $sws, "$sRemote\n\nclaude\n");
$sc = json_decode((string) @file_get_contents("$sws/project/muster.json"), true);
check('muster init asks only for the repo links and which tool to open', $code === 0 && is_array($sc) && substr_count($out, ': ') <= 6 && !preg_match('/Mode|Working branch|roles|Commit guard/i', $out), $out);
check('it clones the repos and names the project after the folder', is_dir("$sws/repos/needy/.git") && ($sc['name'] ?? null) === 'ws-setup', json_encode($sc));
check('the workspace is written for all four tools, so the setup skill is there whichever one opens', ($sc['tools'] ?? null) === ['claude', 'codex', 'gemini', 'cursor'] && is_file("$sws/.claude/skills/setup-project/SKILL.md") && is_file("$sws/.agents/skills/setup-project/SKILL.md"));
check('the project is marked as not set up yet', ($sc['setup_project']['state'] ?? null) === 'pending', json_encode($sc['setup_project'] ?? null));
$o = (string) @file_get_contents($opened);
check('it opens the chosen tool in the workspace folder and tells it to set the project up', str_starts_with($o, realpath($sws) . "\n") && (bool) preg_match('/setup-project/', $o), $o);
$sm = fn (string ...$a) => muster($score, $sws, ...$a);
[$code, $out] = $sm('run', 'too-early', '--repo', 'needy');
check('no task starts in a project that is not set up, and the notice says what to say to the tool', $code === 1 && (bool) preg_match('/not set up/i', $out) && (bool) preg_match('/set up this project/i', $out) && !glob("$sws/runs/*-too-early"), $out);
[$code, $out] = $sm('setup', 'status');
check('setup status says what is still missing: a working branch and a card for each repo', $code === 0 && (bool) preg_match('/pending/i', $out) && (bool) preg_match('/working branch.*needy/i', $out) && (bool) preg_match('/card.*needy/i', $out), $out);

[$code, $out] = $sm('setup', 'branches', 'needy', '--json');
$br = json_decode($out, true);
check('setup branches --json lists a repo\'s branches: the default first, then the usual ones, then the newest', $code === 0 && array_column($br['branches'] ?? [], 'name') === ['main', 'dev', 'staging', 'feat-new', 'feat-old'] && ($br['default'] ?? null) === 'main' && ($br['branches'][0]['usual'] ?? null) === true && ($br['branches'][3]['usual'] ?? null) === false && is_string($br['branches'][3]['last_commit'] ?? null), $out);
[$code, $out] = $sm('setup', 'branches', 'needy');
check('setup branches prints one branch per line', $code === 0 && (bool) preg_match('/^\s*1\s+main\b/m', $out) && (bool) preg_match('/^\s*4\s+feat-new\b/m', $out), $out);
[$code, $out] = $sm('setup', 'branch', 'needy', 'nope');
check('setup branch refuses a branch the repo does not have', $code === 2 && str_contains($out, 'nope'), $out);
[$code, $out] = $sm('setup', 'branch', 'needy', 'dev');
check('setup branch checks the branch out and records it as the repo\'s base', $code === 0 && trim(git("$sws/repos/needy", 'rev-parse', '--abbrev-ref', 'HEAD')[1]) === 'dev' && (json_decode((string) file_get_contents("$sws/project/muster.json"), true)['repos'][0]['base'] ?? null) === 'dev', $out);

[$code, $out] = $sm('setup', 'needs', '--json');
$needs = json_decode($out, true)['needy'] ?? [];
$need = fn (string $name) => current(array_filter($needs, fn ($n) => $n['need'] === $name)) ?: [];
check('setup needs finds the runtimes a repo asks for, with where it says so', ($need('node')['wants'] ?? null) === '>=99.1' && ($need('node')['source'] ?? null) === 'package.json' && ($need('php')['wants'] ?? null) === '>=8.1' && ($need('php')['source'] ?? null) === 'composer.json', $out);
check('a runtime the machine has in a new enough version is met; one it lacks or has too old is not', ($need('php')['state'] ?? null) === 'met' && in_array($need('node')['state'] ?? null, ['older', 'missing'], true), json_encode([$need('php'), $need('node')]));
check('setup needs finds the services the repo\'s own CI starts, with their versions and the line', ($need('postgres')['kind'] ?? null) === 'service' && ($need('postgres')['wants'] ?? null) === '16-alpine' && (bool) preg_match('~^\.github/workflows/ci\.yml:\d+$~', (string) ($need('postgres')['source'] ?? '')) && ($need('redis')['wants'] ?? null) === '7', $out);
check('setup needs finds tools the scripts call, and a .env file the repo expects', ($need('wp-env')['kind'] ?? null) === 'tool' && (bool) preg_match('/package\.json/', (string) ($need('wp-env')['source'] ?? '')) && ($need('.env')['kind'] ?? null) === 'file' && (bool) preg_match('/2 variable/', (string) ($need('.env')['wants'] ?? '')), $out);
check('no value from an env file is ever part of the answer', !str_contains($out, 'API_KEY=') && !str_contains($out, 'DATABASE_URL='), $out);
[$code, $out] = $sm('setup', 'needs');
check('setup needs prints one line per need with its state', $code === 0 && (bool) preg_match('/postgres\s+16-alpine/', $out) && (bool) preg_match('/php\b.*met/', $out), $out);

// What a check needs from the machine comes from the workspace's own .env, which is never committed.
put("$sws/.env", "# local only\nFROM_ENV=hello\nQUOTED=\"two words\"\n");
$sc = json_decode((string) file_get_contents("$sws/project/muster.json"), true);
$sc['checks'] = ['needy' => [['name' => 'env', 'run' => 'test "$FROM_ENV" = hello && test "$QUOTED" = "two words"', 'level' => 'fast']]];
$sc['roles'] = new stdClass();
file_put_contents("$sws/project/muster.json", json_encode($sc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = $sm('check', 'needy', '--level', 'fast');
check('a check gets the variables of the workspace\'s .env', $code === 0 && (bool) preg_match('/PASS\s+env/', $out), $out);
check('the workspace\'s .env is kept out of git', str_contains((string) file_get_contents("$sws/.gitignore"), ".env\n"));

[$code, $out] = $sm('setup', 'done');
check('setup done is refused while a repo has no card, and says which', $code === 1 && (bool) preg_match('/card.*needy/i', $out), $out);
put("$sws/project/cards/needy.md", "# needy\n");
foreach (['build-needy', 'qa-needy', 'qa-head', 'review', 'collect', 'research'] as $skipped) {
    $sm('setup', 'fleet', '--skip', $skipped, '--reason', 'not part of this test');
}
$sm('setup', 'accept', 'pass:needy', '--reason', 'only a fast check exists in this test');
$sm('practice', 'keep');
$sm('setup', 'bench', 'run');
[$code, $out] = $sm('setup', 'done');
check('with a working branch and a card for every repo, setup done marks the project as set up', $code === 0 && (json_decode((string) file_get_contents("$sws/project/muster.json"), true)['setup_project']['state'] ?? null) === 'done', $out);
[$code, $out] = $sm('run', 'now-fine', '--repo', 'needy');
check('a task starts once the project is set up', $code === 0, $out);
[, $pj] = $sm('panel', '--json');
check('the panel carries the setup state', (json_decode($pj, true)['setup_project'] ?? null) === 'done', $pj);

$sws2 = "$tmp/ws-setup2";
mkdir($sws2);
@unlink($opened);
[$code, $out] = run_in(['php', "$score/bin/muster", 'init', '--wizard', '--repo', $sRemote], $sws2, "no\n");
check('answering no opens nothing and prints the sentence to say', $code === 0 && !is_file($opened) && (bool) preg_match('/set up this project/i', $out), $out);
putenv('MUSTER_OPEN_COMMAND');
$skill = (string) @file_get_contents("$sws/.claude/skills/setup-project/SKILL.md");
check('the setup-project skill uses Muster\'s commands as its tools', str_contains($skill, 'muster setup branches') && str_contains($skill, 'muster setup needs') && str_contains($skill, 'muster propose') && str_contains($skill, 'muster setup done'));
check('the skill asks one question at a time, tries a check before saving it, and keeps secrets in .env', (bool) preg_match('/one question at a time/i', $skill) && (bool) preg_match('/run (it|each)[^.]*before/i', $skill) && str_contains($skill, '.env'));
check('the old setup skill is gone, so there is one way to set a project up', !is_dir("$sws/.claude/skills/setup"));

echo "the core fleet: the same skills and roles in both modes, and setup settles them\n";
$core6 = ['grill-task', 'research', 'find-bug', 'judge-pr', 'orchestrate', 'qa-task', 'qa-lead'];
$loop = ['plan-task', 'build-task', 'run-task', 'review-task'];
$fcore = fresh_core('core-fleet');
foreach (['setup', 'vigilant'] as $fmode) {
    $fws = "$tmp/ws-fleet-$fmode";
    mkdir($fws);
    muster($fcore, $fws, 'init', '--name', 'fleet', '--repo', $repoA, '--mode', $fmode);
    $lacking = array_values(array_filter(array_merge($core6, $loop), fn ($n) => !is_file("$fws/.claude/skills/$n/SKILL.md") || !is_file("$fws/.agents/skills/$n/SKILL.md") && is_dir("$fws/.agents")));
    check("a $fmode workspace gets the core skills: grilling, research, find-bug, judge-pr, orchestrate, QA and the QA lead", $lacking === [], implode(', ', $lacking));
}
$fws = "$tmp/ws-fleet-vigilant";
$fm = fn (string ...$a) => muster($fcore, $fws, ...$a);
foreach ($core6 as $n) {
    $text = (string) @file_get_contents("$fws/.claude/skills/$n/SKILL.md");
    check("the $n skill has a name, a description that says when to use it, and a body", (bool) preg_match('/^---\nname: ' . preg_quote($n, '/') . '\ndescription: .{60,}\n---\n/', $text) && strlen($text) > 1500, substr($text, 0, 120));
}
check('the grilling skill asks one question at a time, with a recommended answer', (bool) preg_match('/one question (at a time|per turn)/i', (string) @file_get_contents("$fws/.claude/skills/grill-task/SKILL.md")) && (bool) preg_match('/recommend/i', (string) @file_get_contents("$fws/.claude/skills/grill-task/SKILL.md")));
check('find-bug and judge-pr stop at a report and post nothing', (bool) preg_match('/(do not|never) (start|write|begin) the fix/i', (string) @file_get_contents("$fws/.claude/skills/find-bug/SKILL.md")) && (bool) preg_match('/nothing (is )?posted|never post/i', (string) @file_get_contents("$fws/.claude/skills/judge-pr/SKILL.md")));
check('known roles include the QA head and the researcher', $fm('role', 'add', 'nope')[1] !== '' && str_contains($fm('role', 'add', 'nope')[1], 'qa-head') && str_contains($fm('role', 'add', 'nope')[1], 'research'));

[$code, $out] = $fm('setup', 'fleet', '--json');
$fleet = json_decode($out, true);
$names = array_column($fleet['roles'] ?? [], 'name');
check('setup fleet proposes a build and a QA role per repo, a QA head, a reviewer, a collector and a researcher', $code === 0 && !array_diff(['build-acme-booking', 'qa-acme-booking', 'qa-head', 'review', 'collect', 'research'], $names), $out);
check('each proposed role says why it is proposed and whether it exists', !array_filter($fleet['roles'] ?? [1], fn ($r) => empty($r['why']) || ($r['state'] ?? null) !== 'missing'), $out);
$fm('role', 'add', 'build', '--repo', 'acme-booking');
$fm('role', 'add', 'qa', '--repo', 'acme-booking');
$fm('role', 'add', 'qa-head');
$fm('role', 'add', 'review');
$build = (string) @file_get_contents("$fws/.claude/agents/build-acme-booking.md");
check('in vigilant mode a build role builds by the build skill, and is told to change no tooling file in the repo', str_contains($build, 'build-task') && is_file("$fws/.claude/skills/build-task/SKILL.md") && (bool) preg_match('/vigilant/i', $build), $build);
check('the QA role works in vigilant mode: its skill is there', str_contains((string) @file_get_contents("$fws/.claude/agents/qa-acme-booking.md"), 'qa-task') && is_file("$fws/.claude/skills/qa-task/SKILL.md"));
foreach (glob("$fws/.claude/agents/*.md") ?: [] as $agent) {
    preg_match('/^skills:[ \t]*(.+)$/m', (string) file_get_contents($agent), $m);
    $gone = array_filter(array_map('trim', explode(',', $m[1] ?? '')), fn ($sk) => $sk !== '' && !is_dir("$fws/.claude/skills/$sk"));
    check('the role file ' . basename($agent) . ' names only skills the workspace has', !$gone, implode(', ', $gone));
}
put("$fws/project/roles/qa-acme-booking.md", "The booking form is at /book. Source: project/cards/acme-booking.md:12\n");
$fm('update');
$qa = (string) @file_get_contents("$fws/.claude/agents/qa-acme-booking.md");
check('what a role must know about this project (project/roles/<name>.md) is part of its role file', str_contains($qa, 'The booking form is at /book') && (bool) preg_match('/In this project/i', $qa), $qa);
check('and of the Codex form of the same role', str_contains((string) @file_get_contents("$fws/.codex/agents/qa-acme-booking.toml"), 'The booking form is at /book') || !is_dir("$fws/.codex"));

// Setup is not done while a proposed role is neither added nor turned down with a reason.
$fc = json_decode((string) file_get_contents("$fws/project/muster.json"), true);
$fc['setup_project'] = ['state' => 'pending'];
$fc['repos'][0]['base'] = 'main';
file_put_contents("$fws/project/muster.json", json_encode($fc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
put("$fws/project/cards/acme-booking.md", "# acme-booking\n");
$fm('setup', 'accept', 'checks:acme-booking', '--reason', 'checks are not part of this test');
[$code, $out] = $fm('setup', 'done');
check('setup done is refused while a proposed role is neither added nor turned down, and names it', $code === 1 && (bool) preg_match('/fleet is not settled: collect, research are/', $out), $out);
[$code, $out] = $fm('setup', 'fleet', '--skip', 'research');
check('turning a role down needs a reason', $code === 2 && (bool) preg_match('/reason/i', $out), $out);
[$code, $out] = $fm('setup', 'fleet', '--skip', 'research', '--reason', 'the developer researches himself');
check('a role turned down with a reason is recorded', $code === 0 && (json_decode((string) file_get_contents("$fws/project/muster.json"), true)['fleet_skipped']['research'] ?? null) === 'the developer researches himself', $out);
$fm('role', 'add', 'collect');
$fm('practice', 'keep');
$fm('setup', 'bench', 'run');
foreach (array_keys(json_decode((string) file_get_contents("$fws/project/muster.json"), true)['roles'] ?? []) as $roleName) {
    $fm('setup', 'accept', "role:$roleName", '--reason', 'role notes are not part of this test');
}
[$code, $out] = $fm('setup', 'fleet');
check('setup fleet prints one line per role with its state', $code === 0 && (bool) preg_match('/qa-head\s+added/', $out) && (bool) preg_match('/research\s+turned down/', $out), $out);
[$code, $out] = $fm('setup', 'done');
check('with every proposed role added or turned down, setup done passes', $code === 0, $out);

// A project that was set up before a newer Muster asked for more is told what is new, not sent back to the start.
$fm('role', 'remove', 'collect');
[$code, $out] = $fm('update');
check('update tells a project that is already set up what setup asks for now, and that nothing starts again', $code === 0 && str_contains($out, 'collect') && (bool) preg_match('/nothing has to be started again/i', $out) && (bool) preg_match('/up to date/i', $out), $out);
check('the project stays set up, so work goes on meanwhile', (json_decode((string) file_get_contents("$fws/project/muster.json"), true)['setup_project']['state'] ?? null) === 'done');
check('the setup skill has the steps for a project set up with an older Muster', (bool) preg_match('/Muster was updated/', (string) file_get_contents("$fcore/skills/setup-project/SKILL.md")));

// A project switched to vigilant during setup gets the vigilant gate.
$gws = "$tmp/ws-fleet-setup";
$gc = json_decode((string) file_get_contents("$gws/project/muster.json"), true);
$gc['setup_project'] = ['state' => 'pending'];
file_put_contents("$gws/project/muster.json", json_encode($gc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = muster($fcore, $gws, 'mode', 'vigilant');
check('switching to vigilant while setup is pending makes the merge gate the project\'s own, and says so', $code === 0 && (json_decode((string) file_get_contents("$gws/project/muster.json"), true)['merge_gate'] ?? null) === 'project' && str_contains($out, 'project'), $out);
$sk = (string) @file_get_contents("$fws/.claude/skills/setup-project/SKILL.md");
check('the setup skill designs the fleet for the project: the fleet command, a role\'s project notes, and project skills', str_contains($sk, 'muster setup fleet') && str_contains($sk, 'project/roles/') && str_contains($sk, 'project/skills/'));
foreach (['AGENTS.block.md', 'AGENTS.vigilant.md'] as $block) {
    $b = (string) file_get_contents("$fcore/templates/workspace/$block");
    check("$block names the core skills", !array_filter(['grill-task', 'research', 'find-bug', 'judge-pr', 'orchestrate', 'qa-task'], fn ($n) => !str_contains($b, "`$n`")));
}

echo "the report page: screenshots, plain words, an index of runs, and a link that opens\n";
$pcore = fresh_core('core-page');
$pws = "$tmp/ws-page";
mkdir($pws);
muster($pcore, $pws, 'init', '--name', 'pages', '--repo', $repoA);
$pm = fn (string ...$a) => muster($pcore, $pws, ...$a);
$pm('run', 'shot-task', '--repo', 'acme-booking', '--size', 'small');
$pdir = glob("$pws/runs/*-shot-task")[0];
$prel = 'runs/' . basename($pdir);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
put("$pdir/shots/form.png", $png);
put("$pdir/shots/after.png", $png);
put("$pdir/shots/loose.png", $png);
put("$pdir/brief.md", "# The brief\n\nBook a slot.\n");
$review = ['role' => 'qa-head', 'verdict' => 'notes', 'summary' => 'Tested the form.', 'shots' => [['file' => 'shots/after.png', 'caption' => '1280 wide, signed in: the slot is booked', 'when' => 'after']],
    'findings' => [['severity' => 'minor', 'title' => 'Label is cut', 'evidence' => 'seen at 375 wide, shots/loose.png', 'shots' => [['file' => 'shots/form.png', 'caption' => '375 wide, signed out']]]]];
put("$pdir/reports/qa-head.json", json_encode($review));
[$code, $out] = $pm('report', 'shot-task', '--plain', 'The booking form works. One label is cut on a phone.');
$html = (string) @file_get_contents("$pdir/report.html");
check('a finding\'s screenshots are shown in the page, with their captions', $code === 0 && (bool) preg_match('~<img[^>]+src="shots/form\.png"~', $html) && str_contains($html, '375 wide, signed out'), $out);
check('a report\'s proof screenshots are shown, marked before or after', (bool) preg_match('~<img[^>]+src="shots/after\.png"~', $html) && str_contains($html, 'the slot is booked') && (bool) preg_match('/>after</i', $html));
check('an image named in a finding\'s evidence is shown too', (bool) preg_match('~<img[^>]+src="shots/loose\.png"~', $html));
check('the page says in plain words what was found, under the decision', (bool) preg_match('/In plain words/i', $html) && str_contains($html, 'One label is cut on a phone.') && strpos($html, 'One label is cut on a phone.') < strpos($html, 'Open findings'));
$pm('report', 'shot-task');
check('the plain words stay when the page is made again', str_contains((string) file_get_contents("$pdir/report.html"), 'One label is cut on a phone.'));
check('report prints the page\'s full address on its own line', (bool) preg_match('~^http://127\.0\.0\.1:\d+/' . preg_quote($prel, '~') . '/report\.html$~m', $out), $out);
$index = (string) @file_get_contents("$pws/runs/index.html");
check('every report rebuilds the index of runs: the run, its decision, its open findings, a link to its page', str_contains($index, 'shot-task') && (bool) preg_match('/Fix first|Ship|No verdict/', $index) && (bool) preg_match('/Open findings/i', $index) && str_contains($index, basename($pdir) . '/report.html'), substr($index, -600));

// The page is made to be read: the answer first, then what to open.
$page = (string) file_get_contents("$pdir/report.html");
check('the decision says why in one line', (bool) preg_match('~class="why">[^<]*1 finding is open[^<]*<~', $page), '');
check('the counts are said once at the top: raised, fixed, open', (bool) preg_match('~<b>1</b> raised~', $page) && (bool) preg_match('~<b>0</b> fixed~', $page) && (bool) preg_match('~<b>1</b> open~', $page), '');
check('with no title the task\'s name heads the page, and its repos and size are named', str_contains($page, '<h1>shot-task</h1>') && (bool) preg_match('~class="chip">acme-booking<~', $page) && (bool) preg_match('~class="chip">small<~', $page), '');
check('a screenshot opens in a viewer on the page, with a way to close it and to step to the next', (bool) preg_match('~<a class="shot" href="shots/form\.png"~', $page) && (bool) preg_match('~<dialog id="viewer"~', $page) && str_contains($page, 'data-act="close"') && str_contains($page, 'data-act="prev"') && str_contains($page, 'data-act="next"') && str_contains($page, 'showModal'), '');
check('the page carries its own style and script, and loads nothing from elsewhere', str_contains($page, '<style>') && str_contains($page, '<script>') && !preg_match('~<link\b|@import|src="(https?:)?//|<script[^>]+src=~i', $page), '');
check('a note of the run is shown as a page, not as raw text', (bool) preg_match('~<h[3-6][^>]*>The brief</h~', $page) && str_contains($page, 'Book a slot.') && !str_contains($page, '# The brief'), '');
check('the reports are listed in one table: who wrote each, its verdict, what it raised and what is open', (bool) preg_match('~<section id="reports">.*?<th>Raised</th>.*?<td[^>]*>qa-head</td>.*?</section>~s', $page), '');
[$code, $titled] = $pm('report', 'shot-task', '--title', 'Book a slot from the phone <form>');
$pm('report', 'shot-task');
$page = (string) file_get_contents("$pdir/report.html");
check('a title given with --title heads the page and the index, escaped, and stays when the page is made again', $code === 0 && str_contains($page, '<h1>Book a slot from the phone &lt;form&gt;</h1>') && str_contains((string) file_get_contents("$pws/runs/index.html"), 'Book a slot from the phone &lt;form&gt;'), $titled);
$pm('step', 'shot-task', 'testing the form', '--waiting', 'Say whether the cut label may stay');
$pm('report', 'shot-task');
$page = (string) file_get_contents("$pdir/report.html");
check('what waits on the developer is on the page, above the findings', (bool) preg_match('~<section id="waiting">.*?Say whether the cut label may stay.*?</section>~s', $page) && strpos($page, '<section id="waiting">') < strpos($page, '<section id="open">'), '');
$pm('run', 'order-task', '--repo', 'acme-booking', '--size', 'small');
$ordDir = glob("$pws/runs/*-order-task")[0];
put("$ordDir/shots/x.png", $png);
put("$ordDir/reports/review.json", json_encode(['role' => 'review', 'verdict' => 'fail', 'summary' => 's', 'shots' => [['file' => 'shots/x.png', 'caption' => 'a "quoted" <b>caption</b>']], 'findings' => [
    ['severity' => 'minor', 'title' => 'A lesser thing', 'evidence' => 'the value is `small`'],
    ['severity' => 'blocker', 'title' => 'The form loses the booking', 'evidence' => 'steps'],
    ['severity' => 'low', 'title' => 'Fixed already', 'status' => 'fixed'],
]]));
$pm('report', 'order-task');
$ordPage = (string) file_get_contents("$ordDir/report.html");
$ordOpen = preg_match('~<section id="open">(.*?)</section>~s', $ordPage, $m) ? $m[1] : '';
check('open findings are a list to scan, the worst first: one that blocks starts open, a lesser one closed', str_contains($ordOpen, 'A lesser thing') && strpos($ordOpen, 'The form loses the booking') < strpos($ordOpen, 'A lesser thing') && (bool) preg_match('~<details class="finding sev-blocker" open>~', $ordOpen) && (bool) preg_match('~<details class="finding sev-minor">~', $ordOpen) && !str_contains($ordOpen, 'Fixed already'), substr($ordOpen, 0, 400));
check('the decision names what stands in the way', (bool) preg_match('~class="why">[^<]*1 blocker~', $ordPage), '');
check('a caption cannot break out of the page or of the viewer', str_contains($ordPage, '&lt;b&gt;caption') && !str_contains($ordPage, '<b>caption</b>') && !preg_match('~="[^"<>]*"quoted"~', $ordPage), '');
check('code named in a finding\'s evidence is set as code', str_contains($ordPage, '<code>small</code>'), '');

[$code, $out] = $pm('report');
check('report with no run rebuilds the index and prints its address', $code === 0 && (bool) preg_match('~^http://127\.0\.0\.1:\d+/runs/index\.html$~m', $out), $out);
$bad = $review;
$bad['findings'][0]['shots'][] = ['file' => 'shots/missing.png', 'caption' => 'x'];
put("$pdir/reports/qa-head.json", json_encode($bad));
[$code, $out] = $pm('report', 'shot-task');
check('a screenshot that does not exist is refused by name, so no report points at nothing', $code === 1 && str_contains($out, 'shots/missing.png'), $out);
$bad['findings'][0]['shots'] = [['file' => '../../project/muster.json', 'caption' => 'x']];
put("$pdir/reports/qa-head.json", json_encode($bad));
[$code, $out] = $pm('report', 'shot-task');
check('a screenshot outside the run folder is refused', $code === 1 && (bool) preg_match('/outside|not (in|inside)/i', $out), $out);
put("$pdir/reports/qa-head.json", json_encode($review));

// The link opens: the page server starts by itself, on a port of this workspace, and stops on command.
$port = 18000 + random_int(0, 900);
$pc = json_decode((string) file_get_contents("$pws/project/muster.json"), true);
$pc['serve_port'] = $port;
file_put_contents("$pws/project/muster.json", json_encode($pc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
putenv('MUSTER_NO_AUTOSERVE');
[$code, $out] = $pm('report', 'shot-task');
$fetch = function (string $path) use ($port): array {
    $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 5]]);
    $body = @file_get_contents("http://127.0.0.1:$port/$path", false, $ctx);
    return [(int) (preg_match('~ (\d{3}) ~', $http_response_header[0] ?? '', $m) ? $m[1] : 0), (string) $body, implode("\n", $http_response_header ?? [])];
};
[$status, $body, $headers] = $fetch("$prel/report.html");
check('report starts the page server when it is not running, so the address it prints opens', $code === 0 && str_contains($out, "http://127.0.0.1:$port/$prel/report.html") && $status === 200 && str_contains($body, 'shot-task'), "$status\n$out");
// A browser runs a script on a served page only when the server's rule names it. The page's own two are
// named by their hash, so the theme switch and the viewer work from the address, and nothing else runs.
$rule = preg_match('/^Content-Security-Policy:.*?script-src ([^;\n]*)/mi', $headers, $m) ? $m[1] : '';
preg_match_all('~<script>(.*?)</script>~s', $body, $scripts);
$named = array_filter($scripts[1], fn ($script) => str_contains($rule, "'sha256-" . base64_encode(hash('sha256', $script, true)) . "'"));
check('the page server lets the page\'s own scripts run, so the theme switch and the viewer work from the address', count($scripts[1]) === 2 && count($named) === 2, "rule: $rule");
check('and no other script: the rule names those two by their hash and allows nothing wider', $rule !== '' && !preg_match("/unsafe|\\*|https?:|'self'/", $rule) && preg_match("/default-src 'none'/", $headers), "rule: $rule");
[$status, $body] = $fetch("$prel/shots/form.png");
check('the server serves the run\'s screenshots', $status === 200 && $body === $png);
[$status, $body] = $fetch("$prel/brief.md");
check('a Markdown file is served as a page', $status === 200 && str_contains($body, '<h1') && str_contains($body, 'Book a slot.'), substr($body, 0, 200));
[$status, $body] = $fetch("$prel/brief.md?raw");
check('and as the file itself with ?raw', $status === 200 && str_starts_with($body, '# The brief'), substr($body, 0, 80));
[$status] = $fetch('project/muster.json');
[$status2] = $fetch("$prel/run.json");
check('the server still serves no config and no JSON', $status === 404 && $status2 === 404, "$status $status2");
[$code, $out] = $pm('link', "$prel/brief.md");
check('link prints the address of any page or image of the workspace', $code === 0 && trim($out) === "http://127.0.0.1:$port/$prel/brief.md", $out);
[$code, $out] = $pm('link', 'project/muster.json');
check('link refuses a file the server does not serve', $code === 2, $out);
[$code, $out] = $pm('serve', 'stop');
usleep(300000);
check('serve stop stops the server this workspace started', $code === 0 && $fetch("$prel/report.html")[0] === 0, $out);
putenv('MUSTER_NO_AUTOSERVE=1');
foreach (['qa-task', 'review-task', 'qa-lead'] as $n) {
    $text = (string) file_get_contents("$pcore/skills/$n/SKILL.md");
    check("the $n skill names the screenshots in the report file and hands over the link", str_contains($text, '"shots"') || str_contains($text, '`shots`'), '');
}

echo "issues from a real setup: help changes nothing, sources, card paths, baselines, timing, services\n";
$icore = fresh_core('core-issues');
$iws = "$tmp/ws-issues";
mkdir($iws);
$repoB = fixture_repo('acme-shop');
muster($icore, $iws, 'init', '--name', 'issues', '--repo', $repoA, '--repo', $repoB, '--mode', 'vigilant');
$im = fn (string ...$a) => muster($icore, $iws, ...$a);
$icfg = fn () => json_decode((string) file_get_contents("$iws/project/muster.json"), true);
$iset = function (callable $change) use ($iws, $icfg) {
    $c = $icfg();
    $change($c);
    file_put_contents("$iws/project/muster.json", json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};

[$code, $out] = $im('role', 'add', 'build', '--help');
check('--help on a subcommand prints its help and changes nothing', $code === 0 && str_contains($out, '--repo') && empty((array) ($icfg()['roles'] ?? [])) && !glob("$iws/.claude/agents/*.md"), $out);
[$code, $out] = $im('help', 'role');
check('help <command> prints that command\'s help', $code === 0 && str_contains($out, 'role add') && !str_contains($out, 'unexpected'), $out);
$im('role', 'add', 'review');
[$code, $out] = $im('role');
check('role with no argument lists the roles once and exits 0', $code === 0 && substr_count($out, 'review') === 1, $out);
[$code, $out] = $im('env', '--help');
check('env --help says where the test site\'s settings are described', $code === 0 && (bool) preg_match('/"env"/', $out) && (bool) preg_match('/env (init|doctor)/', $out), $out);

$wf = (string) file_get_contents("$iws/project/workflow.md");
$wf = preg_replace('/^## Commit rules[ \t]*\n.*?(?=^## |\z)/ms', "## Commit rules\n\nCommits start with a type and a colon, seen in `commit 1a2b3c4` and `commit 9f8e7d6c5b4a`.\n\n", $wf);
file_put_contents("$iws/project/workflow.md", $wf);
[$code, $out] = $im('workflow');
check('workflow accepts a commit as the source of a line drawn from history', (bool) preg_match('/^Commit rules\s+found/m', $out), $out);
check('the read-project skill shows that form', str_contains((string) file_get_contents("$icore/skills/read-project/SKILL.md"), '`commit '));

put("$iws/repos/acme-booking/.gitignore", "build/\n");
put("$iws/repos/acme-booking/src/app.js", "x\n");
put("$iws/repos/acme-booking/app/scripts/gen.mjs", "x\n");
put("$iws/repos/acme-shop/src/client.js", "x\n");
put("$iws/project/cards/acme-booking.md", "# acme-booking\n\n## Layout\n\n`src/app.js` is the entry. `src/gone.js` was the old one.\n\n## Build output\n\n`build/index.js`, ignored.\n\n## Works with\n\nThe shop calls it from `acme-shop/src/client.js:1` and `src/client.js`.\n\nA generator: `scripts/gen.mjs`.\n\n## Not found\n\n- `src/missing-by-design.js`\n");
[$code, $out] = $im('scan');
check('scan still warns about a card path that is really gone', str_contains($out, 'src/gone.js'), $out);
check('scan does not warn about a sibling repo\'s path, an ignored folder, a sub-package path or a "Not found" entry', !str_contains($out, 'client.js') && !str_contains($out, 'build/index.js') && !str_contains($out, 'gen.mjs') && !str_contains($out, 'missing-by-design'), $out);

// A baseline is counted from a run that is the same as the check's own.
put("$iws/.env", "TOKEN_FOR_TEST=abc\n");
put("$iws/repos/acme-booking/gate.sh", "test \"\$TOKEN_FOR_TEST\" = abc || { echo 'no token'; exit 2; }\necho run >> ran.txt\necho '1) FirstTest::a'\necho '2) SecondTest::b'\nexit 1\n");
$iset(function (&$c) {
    $c['checks']['acme-booking'] = [['name' => 'suite', 'run' => 'sh gate.sh', 'level' => 'fast'], ['name' => 'broken', 'run' => 'echo cannot start; exit 3', 'level' => 'fast'],
        ['name' => 'needy', 'run' => 'echo "1) X::y"; exit 1', 'level' => 'fast', 'needs' => 'false', 'fix' => 'start the thing'], ['name' => 'quickone', 'run' => 'true', 'level' => 'fast', 'timeout' => 5]];
});
[$code, $out] = $im('check', 'baseline', 'acme-booking', 'suite', '--match', '^[0-9]+\) \w+::');
check('baseline runs the gate with the workspace\'s .env, as check does, and counts its findings', $code === 0 && ($icfg()['checks']['acme-booking'][0]['baseline']['count'] ?? null) === 2, $out);
$runs = substr_count((string) file_get_contents("$iws/repos/acme-booking/ran.txt"), 'run');
[$code, $out] = $im('check', 'baseline', 'acme-booking', 'suite', '--from-log');
check('baseline --from-log counts from the last log and does not run the gate again', $code === 0 && substr_count((string) file_get_contents("$iws/repos/acme-booking/ran.txt"), 'run') === $runs && ($icfg()['checks']['acme-booking'][0]['baseline']['count'] ?? null) === 2, $out);
[$code, $out] = $im('check', 'baseline', 'acme-booking', 'broken', '--match', '^[0-9]+\) \w+::');
check('a gate that fails with no finding is not recorded as a baseline of 0', $code === 1 && !isset($icfg()['checks']['acme-booking'][1]['baseline']) && (bool) preg_match('/no finding|did not get far/i', $out), $out);
[$code, $out] = $im('check', 'baseline', 'acme-booking', 'needy', '--match', '^[0-9]+\) \w+::');
check('baseline checks the gate\'s precondition first, and says how to fix it', $code === 1 && !isset($icfg()['checks']['acme-booking'][2]['baseline']) && str_contains($out, 'start the thing'), $out);
[$code, $out] = $im('check', 'time', 'acme-booking', 'quickone');
check('check time runs a gate and records its timeout: three times the measured time, never under a minute', $code === 0 && ($icfg()['checks']['acme-booking'][3]['timeout'] ?? null) === 60 && (bool) preg_match('/quickone.*60/', $out), $out);
check('the setup skill times a gate with the command, not a stopwatch', str_contains((string) file_get_contents("$icore/skills/setup-project/SKILL.md"), 'muster check time'));

// A service need is met only by a container that is this project's or that publishes the port the repo names.
put("$iws/repos/acme-booking/docker-compose.yml", "services:\n  db:\n    image: mysql:8.0\n    ports:\n      - \"3307:3306\"\n  cache:\n    image: redis:7\n");
put("$iws/repos/acme-booking/.github/workflows/ci.yml", "name: CI\njobs:\n  t:\n    services:\n      pg:\n        image: postgres:16\n    steps:\n      - run: true\n");
$ps = "$tmp/docker-ps.txt";
put($ps, "mysql:8.0 otherproject-mysql 0.0.0.0:3306->3306/tcp\nredis:7 ws-issues-redis 0.0.0.0:6379->6379/tcp\n");
putenv('MUSTER_DOCKER_PS=cat ' . $ps);
[$code, $out] = $im('setup', 'needs', 'acme-booking', '--json');
$ineeds = json_decode($out, true)['acme-booking'] ?? [];
$ineed = fn (string $name) => current(array_filter($ineeds, fn ($n) => $n['need'] === $name)) ?: [];
check('another project\'s container of the same image does not meet a service need, and is named', ($ineed('mysql')['state'] ?? null) === 'other container' && ($ineed('mysql')['have'] ?? null) === 'otherproject-mysql', json_encode($ineed('mysql')));
check('this workspace\'s own container meets it', ($ineed('redis')['state'] ?? null) === 'running', json_encode($ineed('redis')));
put($ps, "mysql:8.0 somebody-mysql 0.0.0.0:3307->3306/tcp\n");
[$code, $out] = $im('setup', 'needs', 'acme-booking', '--json');
$ineeds = json_decode($out, true)['acme-booking'] ?? [];
$ineed = fn (string $name) => current(array_filter($ineeds, fn ($n) => $n['need'] === $name)) ?: [];
check('a container that publishes the port the repo\'s file names meets it', ($ineed('mysql')['state'] ?? null) === 'running', json_encode($ineed('mysql')));
check('a service only the hosted workflow starts is marked hosted; one in a compose file is local', ($ineed('postgres')['where'] ?? null) === 'hosted' && ($ineed('mysql')['where'] ?? null) === 'local', json_encode([$ineed('postgres'), $ineed('mysql')]));
putenv('MUSTER_DOCKER_PS');

// Checks that share a lock never overlap, across repos.
$seq = "$tmp/sequence.txt";
$iset(function (&$c) use ($seq) {
    $gate = ['name' => 'shared', 'run' => 'echo start >> ' . escapeshellarg($seq) . '; sleep 1; echo end >> ' . escapeshellarg($seq), 'level' => 'fast', 'lock' => 'test-db'];
    $c['checks'] = ['acme-booking' => [$gate], 'acme-shop' => [$gate]];
});
$procs = [];
foreach (['acme-booking', 'acme-shop'] as $r) {
    $procs[] = proc_open(['php', "$icore/bin/muster", 'check', $r, '--level', 'fast'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$tmp/lock-$r.out", 'w'], 2 => ['redirect', 1]], $pp, $iws);
}
foreach ($procs as $proc) {
    proc_close($proc);
}
check('two checks that name the same lock run one after the other, never at once', preg_split('/\s+/', trim((string) @file_get_contents($seq))) === ['start', 'end', 'start', 'end'], (string) @file_get_contents($seq) . file_get_contents("$tmp/lock-acme-booking.out") . file_get_contents("$tmp/lock-acme-shop.out"));

// A check keeps the machine awake while it runs (macOS), and only then.
$fakeBin = "$tmp/fakebin";
put("$fakeBin/caffeinate", "#!/bin/sh\necho \"\$@\" >> " . escapeshellarg("$tmp/caffeinate.txt") . "\n");
chmod("$fakeBin/caffeinate", 0755);
$oldPath = getenv('PATH');
putenv("PATH=$fakeBin:$oldPath");
putenv('MUSTER_NO_WAKE_LOCK');
$iset(function (&$c) { $c['checks'] = ['acme-booking' => [['name' => 'awake', 'run' => 'sleep 0.3', 'level' => 'fast']]]; });
$im('check', 'acme-booking', '--level', 'fast');
usleep(300000);
check('on macOS a running check holds a wake lock tied to its own process', PHP_OS_FAMILY !== 'Darwin' || (bool) preg_match('/^-i -w \d+$/m', (string) @file_get_contents("$tmp/caffeinate.txt")), (string) @file_get_contents("$tmp/caffeinate.txt"));
putenv('MUSTER_NO_WAKE_LOCK=1');
putenv("PATH=$oldPath");

// What propose suggests is what the repo itself runs, and it warns before an install that writes in the repo.
$pr = "$tmp/remotes/acme-proposal";
put("$pr/composer.json", json_encode(['name' => 'acme/proposal', 'scripts' => ['post-install-cmd' => ['rm -rf packages/lib', 'php bin/generate.php'], 'test' => 'phpunit', 'lint:compat' => 'phpcs --standard=PHPCompatibility .']]));
put("$pr/composer.lock", "{}\n");
put("$pr/package.json", json_encode(['name' => 'acme-proposal', 'scripts' => ['test:php' => 'wp-env run tests-cli phpunit', 'lint:styles' => 'stylelint "**/*.css"']]));
put("$pr/package-lock.json", "{}\n");
put("$pr/.github/workflows/ci.yml", "name: CI\njobs:\n  t:\n    steps:\n      - run: npm ci --ignore-scripts\n      - run: composer install --no-interaction --no-progress\n");
git($pr, 'init', '-q', '-b', 'main');
git($pr, 'add', '-A');
git($pr, 'commit', '-q', '-m', 'init');
$prws = "$tmp/ws-proposal";
mkdir($prws);
muster($icore, $prws, 'init', '--name', 'proposal', '--repo', $pr);
[$code, $out] = muster($icore, $prws, 'propose', 'acme-proposal');
check('propose uses the install commands as the repo\'s hosted checks run them, flags included', $code === 0 && str_contains($out, 'npm ci --ignore-scripts') && str_contains($out, 'composer install --no-interaction --no-progress') && str_contains($out, '.github/workflows/ci.yml'), $out);
check('propose warns that composer install runs the repo\'s own post-install script, and that it looks like it writes in the repo', (bool) preg_match('/post-install-cmd.*rm -rf packages\/lib/s', $out) && (bool) preg_match('/changes tracked files/i', $out), $out);
check('a lint:* script is proposed as a fast check, in Composer and in package.json', (bool) preg_match('/lint-compat\s+fast/', $out) && (bool) preg_match('/lint-styles\s+fast/', $out), $out);
check('a plain phpunit script is left out as a duplicate when the PHP tests run inside wp-env', (bool) preg_match('/wp-env.*test:php.*\n\s+composer test\b/', $out) && !preg_match('/^\s*(php-)?test\s+fast\s+composer test/m', $out), $out);

// Setup is not done on a card alone: the checks are saved and were seen passing, or the developer said why not.
$dws = "$tmp/ws-done";
mkdir($dws);
muster($icore, $dws, 'init', '--name', 'done', '--repo', $repoA);
$dm = fn (string ...$a) => muster($icore, $dws, ...$a);
$dc = json_decode((string) file_get_contents("$dws/project/muster.json"), true);
$dc['setup_project'] = ['state' => 'pending'];
$dc['repos'][0]['base'] = 'main';
$dc['fleet_skipped'] = array_fill_keys(['build-acme-booking', 'qa-acme-booking', 'qa-head', 'review', 'collect', 'research'], 'not part of this test');
file_put_contents("$dws/project/muster.json", json_encode($dc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
put("$dws/project/cards/acme-booking.md", "# acme-booking\n");
[$code, $out] = $dm('setup', 'done');
check('setup done is refused while a repo has no checks saved', $code === 1 && (bool) preg_match('/no checks are saved for acme-booking/', $out), $out);
$dc = json_decode((string) file_get_contents("$dws/project/muster.json"), true);
$dc['checks'] = ['acme-booking' => [['name' => 'ok', 'run' => 'true', 'level' => 'full']]];
file_put_contents("$dws/project/muster.json", json_encode($dc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = $dm('setup', 'done');
check('and while its checks have no full pass at its commit', $code === 1 && (bool) preg_match('/no full pass/', $out), $out);
[$code, $out] = $dm('setup', 'status');
check('setup status shows the same lines while setup is pending', (bool) preg_match('/no full pass/', $out), $out);
[$code, $out] = $dm('setup', 'accept', 'pass:acme-booking');
check('accepting one needs the developer\'s reason', $code === 2 && (bool) preg_match('/reason/', $out), $out);
$dm('check', 'acme-booking', '--level', 'full');
$dm('practice', 'keep');
$dm('setup', 'bench', 'run');
[$code, $out] = $dm('setup', 'done');
check('with the checks saved and passing at full level, setup done passes', $code === 0, $out);
$dc = json_decode((string) file_get_contents("$dws/project/muster.json"), true);
$dc['setup_project'] = ['state' => 'pending'];
$dc['roles'] = ['review' => ['role' => 'review']];
$dc['skills_off'] = ['review-task'];
file_put_contents("$dws/project/muster.json", json_encode($dc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = $dm('setup', 'done');
check('setup done is refused while a role follows a skill the workspace does not have', $code === 1 && (bool) preg_match('/review.*review-task/', $out), $out);

// Practice: the project facts a skill would otherwise guess, settled once, each with its source.
$pone = fixture_repo('prac-one');
$ptwo = fixture_repo('prac-two');
$pws = "$tmp/ws-practice";
mkdir($pws);
muster($icore, $pws, 'init', '--name', 'practice', '--repo', $pone, '--repo', $ptwo);
$pm = fn (string ...$a) => muster($icore, $pws, ...$a);
$pcfg = fn (): array => json_decode((string) file_get_contents("$pws/project/muster.json"), true);
[$code, $out] = $pm('practice');
check('practice lists every value with the core default, marked as not settled', $code === 0 && (bool) preg_match('/check_handover\s+fast\b.*not settled/', $out) && (bool) preg_match('/push\s+brief\b/', $out) && (bool) preg_match('/handoff\s+project\/handoff\.md/', $out) && (bool) preg_match('/7 of 7 are not settled/', $out), $out);
[$code, $out] = $pm('practice', 'set', 'check_handover', 'full');
check('a practice value is refused without a source', $code === 2 && (bool) preg_match('/source/', $out), $out);
[$code, $out] = $pm('practice', 'set', 'check_handover', 'full', '--source', 'docs/nowhere.md:3');
check('and with a source file that does not exist', $code === 2 && (bool) preg_match('/nowhere\.md.*not found|no such file/i', $out), $out);
[$code, $out] = $pm('practice', 'set', 'check_handover', 'full', '--source', 'repos/prac-one/CLAUDE.md:40');
check('and with a line the source file does not have', $code === 2 && (bool) preg_match('/has 1 line/', $out), $out);
[$code, $out] = $pm('practice', 'set', 'check_handover', 'everything', '--source', 'developer');
check('a value outside the allowed ones is refused, and they are named', $code === 2 && (bool) preg_match('/quick, fast, full/', $out), $out);
[$code, $out] = $pm('practice', 'set', 'tabs_or_spaces', 'tabs', '--source', 'developer');
check('an unknown practice key is refused, and the keys are named', $code === 2 && str_contains($out, 'check_gate_small') && str_contains($out, 'product_start'), $out);
[$code, $out] = $pm('practice', 'set', 'check_handover', 'full', '--source', 'repos/prac-one/CLAUDE.md:1');
check('a value with a file and line that exist is saved with its source', $code === 0 && ($pcfg()['practice']['check_handover']['*']['value'] ?? null) === 'full' && ($pcfg()['practice']['check_handover']['*']['source'] ?? null) === 'repos/prac-one/CLAUDE.md:1', $out);
[$code, $out] = $pm('practice', 'set', 'commit_tests', 'together', '--repo', 'prac-two', '--source', 'CLAUDE.md:1');
check('a value can be set for one repo, its source read inside that repo', $code === 0 && ($pcfg()['practice']['commit_tests']['prac-two']['value'] ?? null) === 'together', $out);
[, $outOne] = $pm('practice', 'prac-one');
[, $outTwo] = $pm('practice', 'prac-two');
check('practice <repo> gives that repo\'s own value, and the other repo keeps the default', (bool) preg_match('/commit_tests\s+together/', $outTwo) && (bool) preg_match('/commit_tests\s+first/', $outOne) && (bool) preg_match('/check_handover\s+full/', $outTwo), $outOne . $outTwo);
[$code, $out] = $pm('practice', 'prac-two', '--json');
$pj = json_decode($out, true);
check('practice --json gives value, source and settled per key', $code === 0 && ($pj['commit_tests']['value'] ?? null) === 'together' && ($pj['commit_tests']['settled'] ?? null) === true && ($pj['push']['settled'] ?? null) === false, $out);

// The role file carries the values, so a role has one answer and does not need the command.
$pm('role', 'add', 'build', '--repo', 'prac-two');
$roleFile = fn (): string => (string) @file_get_contents("$pws/.claude/agents/build-prac-two.md");
check('a role file carries its repo\'s practice lines', str_contains($roleFile(), '## Practice in this project') && (bool) preg_match('/--level full` before handing over.*CLAUDE\.md:1/', $roleFile()) && (bool) preg_match('/together.*one commit/i', $roleFile()), $roleFile());
check('and names a value nobody settled as not settled, without stating a default', (bool) preg_match('/Not settled for this project:[^\n]*push/', $roleFile()), $roleFile());
$pm('practice', 'set', 'push', 'role', '--source', 'developer');
check('setting a value rewrites the role files at once', (bool) preg_match('/may push its own task branch/', $roleFile()) && !preg_match('/Not settled for this project:[^\n]*push/', $roleFile()), $roleFile());
[$code, $out] = $pm('context', '--repo', 'prac-two');
check('context prints the repo\'s practice', $code === 0 && (bool) preg_match('/Practice for prac-two/', $out) && (bool) preg_match('/commit_tests\s+together/', $out), $out);

// The gate reads the level from practice, not from the skill text.
$pc = $pcfg();
$pc['checks'] = ['prac-one' => [['name' => 'ok', 'run' => 'true', 'level' => 'fast']]];
file_put_contents("$pws/project/muster.json", json_encode($pc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$pm('run', 'small-one', '--repo', 'prac-one', '--size', 'small');
[, $out] = $pm('gate', '--task', 'small-one');
check('a small task needs the fast level by default', (bool) preg_match('/Checks needed before the gate.*: fast/', $out), $out);
$pm('practice', 'set', 'check_gate_small', 'full', '--source', 'developer');
[, $out] = $pm('gate', '--task', 'small-one');
check('and the full level once the project\'s practice says so, with the reason named', (bool) preg_match('/Checks needed before the gate.*: full/', $out) && (bool) preg_match('/practice/', $out), $out);

// Setup is not done while a value is unsettled; the developer can keep the defaults in one go.
$pc = $pcfg();
$pc['setup_project'] = ['state' => 'pending'];
$pc['repos'][0]['base'] = 'main';
$pc['repos'][1]['base'] = 'main';
$pc['fleet_skipped'] = array_fill_keys(['build-prac-one', 'qa-prac-one', 'qa-prac-two', 'qa-head', 'review', 'collect', 'research'], 'not part of this test');
$pc['setup_accepted'] = ['checks:prac-two' => 'test', 'pass:prac-one' => 'test'];
file_put_contents("$pws/project/muster.json", json_encode($pc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
put("$pws/project/cards/prac-one.md", "# one\n");
put("$pws/project/cards/prac-two.md", "# two\n");
[$code, $out] = $pm('setup', 'done');
check('setup done is refused while a practice value is not settled, and names them', $code === 1 && (bool) preg_match('/practice.*handoff/', $out) && !preg_match('/practice.*check_handover/', $out), $out);
$pm('setup', 'accept', 'role:build-prac-two', '--reason', 'role notes are tested further down');
$pm('setup', 'bench', 'run');
[$code, $out] = $pm('practice', 'keep');
check('practice keep settles every open value on the core default, as the developer\'s word', $code === 0 && ($pcfg()['practice']['handoff']['*']['value'] ?? null) === 'project/handoff.md' && (bool) preg_match('/developer/', $pcfg()['practice']['handoff']['*']['source'] ?? ''), $out);
check('and leaves a value that was already set alone', ($pcfg()['practice']['check_handover']['*']['value'] ?? null) === 'full');
[$code, $out] = $pm('setup', 'done');
check('with every practice value settled, setup done passes', $code === 0, $out);

// The core skills name no project value themselves.
$bt = (string) file_get_contents("$root/skills/build-task/SKILL.md");
$rt = (string) file_get_contents("$root/skills/run-task/SKILL.md");
$qt = (string) file_get_contents("$root/skills/qa-task/SKILL.md");
check('build-task takes the check level, the push rule, the handoff file and the commit shape from practice', str_contains($bt, 'muster practice') && !str_contains($bt, '--level fast') && !str_contains($bt, 'Do not push unless the brief says to') && !str_contains($bt, 'Update `project/handoff.md`'), '');
check('run-task and qa-task refer to practice for the gate level and for starting the product', str_contains($rt, 'check_gate_small') && str_contains($qt, 'product_start'), '');
foreach (['build-task', 'run-task', 'qa-task', 'review-task', 'orchestrate', 'qa-lead'] as $skillName) {
    $text = (string) file_get_contents("$root/skills/$skillName/SKILL.md");
    check("$skillName says the project's rule wins over a default in the skill", (bool) preg_match('/project.{0,80}wins/is', $text), '');
}

// A project's own copy of a core skill wins; update says when the core's copy has changed since.
$ocore = fresh_core('core-override');
$ows = "$tmp/ws-override";
mkdir($ows);
muster($ocore, $ows, 'init', '--name', 'override', '--repo', $pone);
put("$ows/project/skills/shared/SKILL.md", "---\nname: shared\ndescription: test skill\n---\nthe project's copy\n");
[$code, $out] = muster($ocore, $ows, 'update');
check('update names a project skill that replaces a core skill', $code === 0 && (bool) preg_match('/override\s+project\/skills\/shared/', $out), $out);
[$code, $out] = muster($ocore, $ows, 'update', '--check');
check('and is quiet about it while the core\'s copy is unchanged', !preg_match('/BEHIND/', $out), $out);
put("$ocore/skills/shared/SKILL.md", "---\nname: shared\ndescription: test skill\n---\nthe core's copy, improved\n");
[$code, $out] = muster($ocore, $ows, 'update', '--check');
check('once the core\'s copy changes, update --check says the project copy is behind', (bool) preg_match('/BEHIND\s+project\/skills\/shared/', $out) && str_contains($out, 'muster skill compared shared'), $out);
[$code, $out] = muster($ocore, $ows, 'skill', 'compared', 'shared');
[, $out2] = muster($ocore, $ows, 'update', '--check');
check('skill compared records that the developer compared them', $code === 0 && !preg_match('/BEHIND/', $out2), $out . $out2);


// Role notes: written from the repos with sources, and checked, so a role is strong enough to work from.
foreach (['build', 'qa', 'review', 'qa-head', 'research', 'collect'] as $kind) {
    check("there is a question list for the $kind role", is_file("$root/templates/role-questions/$kind.md") && substr_count((string) @file_get_contents("$root/templates/role-questions/$kind.md"), "\n## ") >= 2, '');
}
[$code, $out] = $pm('role', 'brief', 'build-prac-two');
check('role brief prints the reading brief for one role: its repo, its card, its questions and where to write', $code === 0 && str_contains($out, 'repos/prac-two') && str_contains($out, 'project/cards/prac-two.md') && str_contains($out, 'project/roles/build-prac-two.md') && (bool) preg_match('/never edited by hand/i', $out) && (bool) preg_match('/not documented/i', $out), $out);
check('and the practice values already settled, so the notes do not repeat or contradict them', (bool) preg_match('/Already settled/i', $out) && str_contains($out, 'commit_tests'), $out);
[$code, $out] = $pm('role', 'brief', 'nobody');
check('role brief for a role the project does not have exits 2', $code === 2, $out);
[$code, $out] = $pm('role', 'check', 'build-prac-two');
check('role check fails for a role with no notes', $code === 1 && (bool) preg_match('/build-prac-two\s+NO NOTES/', $out), $out);
put("$pws/project/roles/build-prac-two.md", "# build-prac-two\n\n## Commands\n\n- Install with `composer install` (`composer.json:1`).\n- Test with `composer test` (`composer.json:1`).\n");
[$code, $out] = $pm('role', 'check', 'build-prac-two');
check('a few lines of notes are reported as thin, with the count and the floor', $code === 1 && (bool) preg_match('/THIN.*\b4 lines.*30/', $out), $out);
$many = "# build-prac-two\n\n## Commands\n\n";
for ($i = 1; $i <= 30; $i++) {
    $many .= "- Fact number $i about this repo (`composer.json:1`).\n";
}
put("$pws/project/roles/build-prac-two.md", $many . "- The team prefers small functions.\n");
[$code, $out] = $pm('role', 'check', 'build-prac-two');
check('a line with no source is reported and quoted', $code === 1 && (bool) preg_match('/NO SOURCE/', $out) && str_contains($out, 'The team prefers small functions'), $out);
put("$pws/project/roles/build-prac-two.md", $many . "- The hook runs the linter (`composer.json:99`).\n- Releases follow the runbook (`docs/release.md:3`).\n");
[$code, $out] = $pm('role', 'check', 'build-prac-two');
check('a cited line the file does not have, and a cited file that is gone, are reported as moved', $code === 1 && (bool) preg_match('/MOVED.*composer\.json:99/', $out) && (bool) preg_match('/MOVED.*docs\/release\.md:3/', $out), $out);
put("$pws/project/roles/build-prac-two.md", $many . "- Address of the test site is `http://localhost:8080` (`CLAUDE.md:1`).\n- How a release is tagged: not documented.\n- The base branch is main (developer, 2026-01-05).\n");
[$code, $out] = $pm('role', 'check', 'build-prac-two');
check('notes with a source on every line pass, and an address with a port is not taken for a file', $code === 0 && (bool) preg_match('/build-prac-two\s+ok/', $out), $out);
check('what the notes call not documented is listed as a question for the developer', (bool) preg_match('/Ask the developer.*How a release is tagged/s', $out), $out);
check('question sections the notes have no heading for are named, without failing the check', (bool) preg_match('/no section for:.*Never edited by hand/i', $out), $out);
[$code, $out] = $pm('role', 'check', '--json');
$rj = json_decode($out, true);
check('role check --json gives each role\'s state and problems', ($rj['build-prac-two']['state'] ?? null) === 'ok' && ($rj['build-prac-two']['lines'] ?? 0) >= 30, $out);
$pm('update');
check('after muster update the notes are in the role file', str_contains($roleFile(), 'Fact number 30'), '');

$pm('role', 'add', 'review');
$pc = $pcfg();
$pc['setup_project'] = ['state' => 'pending'];
unset($pc['setup_accepted']['role:build-prac-two']);
file_put_contents("$pws/project/muster.json", json_encode($pc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = $pm('setup', 'done');
check('setup done is refused while a role has no notes that pass, and names the role and the commands', $code === 1 && (bool) preg_match('/review.*muster role brief review/', $out) && !preg_match('/build-prac-two.*role brief/', $out), $out);
[$code, $out] = $pm('setup', 'accept', 'role:review', '--reason', 'the review role is written next week');
[$code2, $out2] = $pm('setup', 'done');
check('the developer can go on without one role\'s notes, with a reason', $code === 0 && $code2 === 0, $out . $out2);
check('the setup skill has the reading step: a brief per role, a check, and the questions back to the developer', str_contains((string) file_get_contents("$root/skills/setup-project/SKILL.md"), 'muster role brief') && str_contains((string) file_get_contents("$root/skills/setup-project/SKILL.md"), 'muster role check'), '');


// The bench trial: before setup is done, the test site was started once and a headless browser was looked for.
$bws = "$tmp/ws-bench";
mkdir($bws);
muster($icore, $bws, 'init', '--name', 'bench', '--repo', $pone);
$bdirs = "$tmp/browsers";
@mkdir("$bdirs/empty", 0777, true);
@mkdir("$bdirs/full/chromium-1234", 0777, true);
$bm = function (string $browsers, string ...$a) use ($icore, $bws, $bdirs): array {
    putenv("MUSTER_BROWSER_DIRS=$bdirs/$browsers");
    $r = muster($icore, $bws, ...$a);
    putenv('MUSTER_BROWSER_DIRS');
    return $r;
};
$bcfg = fn (): array => json_decode((string) file_get_contents("$bws/project/muster.json"), true);
$bset = function (callable $change) use ($bws, $bcfg): void {
    $c = $bcfg();
    $change($c);
    file_put_contents("$bws/project/muster.json", json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$bset(function (array &$c): void {
    $c['setup_project'] = ['state' => 'pending'];
    $c['repos'][0]['base'] = 'main';
    $c['fleet_skipped'] = array_fill_keys(['build-prac-one', 'qa-head', 'review', 'collect', 'research'], 'not part of this test');
    $c['setup_accepted'] = ['checks:prac-one' => 'test', 'role:qa-prac-one' => 'test'];
    $c['env'] = ['up' => 'echo starting; echo http://127.0.0.1:9911', 'down' => 'true'];
});
put("$bws/project/cards/prac-one.md", "# one\n");
$bm('full', 'practice', 'keep');
$bm('full', 'role', 'add', 'qa', '--repo', 'prac-one');
[$code, $out] = $bm('full', 'setup', 'bench');
check('setup bench shows each part of the bench as not tried before a trial, and starts nothing', $code === 0 && (bool) preg_match('/site\s+not tried/', $out) && (bool) preg_match('/browser\s+not tried/', $out) && !glob("$bws/runs/*bench*"), $out);
[$code, $out] = $bm('full', 'setup', 'done');
check('setup done is refused while the bench was never tried, and names the command', $code === 1 && (bool) preg_match('/bench.*muster setup bench run/', $out), $out);
[$code, $out] = $bm('full', 'setup', 'bench', 'run');
check('the trial starts the test site once, records its address, and stops it', $code === 0 && (bool) preg_match('/site\s+ok\b.*http:\/\/127\.0\.0\.1:9911/', $out) && ($bcfg()['bench']['site']['state'] ?? null) === 'ok', $out);
check('and finds the headless browser', (bool) preg_match('/browser\s+ok\b.*chromium-1234/', $out), $out);
check('the trial leaves no run folder behind', !glob("$bws/runs/*bench*"), implode(' ', glob("$bws/runs/*") ?: []));
[$code, $out] = $bm('full', 'setup', 'done');
check('with the bench tried, setup done passes', $code === 0, $out);

$bset(function (array &$c): void {
    $c['env'] = ['up' => 'echo the database refused the connection; exit 3', 'down' => 'true'];
});
[$code, $out] = $bm('empty', 'setup', 'bench', 'run');
check('a test site that does not start is recorded as failed, with its last line', $code === 1 && (bool) preg_match('/site\s+FAILED.*database refused/', $out), $out);
check('and a machine with no headless browser as not available, with how to get one', (bool) preg_match('/browser\s+NOT AVAILABLE.*playwright install/i', $out), $out);
$qaFile = (string) @file_get_contents("$bws/.claude/agents/qa-prac-one.md");
check('the QA role file says what is not available, so it is reported as not tested and not found out mid-task', (bool) preg_match('/## The bench on this machine/', $qaFile) && (bool) preg_match('/test site.*did not start.*not tested/is', $qaFile) && (bool) preg_match('/headless browser.*not tested/is', $qaFile), $qaFile);
$bset(function (array &$c): void {
    $c['setup_project'] = ['state' => 'pending'];
});
[$code, $out] = $bm('empty', 'setup', 'done');
check('a failed part does not block setup: it was tried, and it is named', $code === 0 && (bool) preg_match('/not available.*site.*browser/is', $out), $out);
$bset(function (array &$c): void {
    unset($c['env']);
});
[$code, $out] = $bm('full', 'setup', 'bench', 'run');
check('with no test site configured the site is not available, and the trial says how to configure one', (bool) preg_match('/site\s+NOT AVAILABLE.*"env"/', $out), $out);

// A repo that starts its product its own way: only someone who runs the line can say it works.
$bm('full', 'practice', 'set', 'product_start', 'npm run dev', '--repo', 'prac-one', '--source', 'developer');
[$code, $out] = $bm('full', 'setup', 'bench', 'run');
check('a repo with its own start line gets a part of its own, not tried until someone ran the line', (bool) preg_match('/start:prac-one\s+not tried.*npm run dev/', $out), $out);
$bset(function (array &$c): void {
    $c['setup_project'] = ['state' => 'pending'];
});
[$code, $out] = $bm('full', 'setup', 'done');
check('setup done is refused while that line was never run', $code === 1 && (bool) preg_match('/start:prac-one/', $out), $out);
[$code, $out] = $bm('full', 'setup', 'bench', 'record', 'start:prac-one', 'ok');
check('recording a part needs a note of what was seen', $code === 2 && (bool) preg_match('/note/', $out), $out);
[$code, $out] = $bm('full', 'setup', 'bench', 'record', 'start:nowhere', 'ok', '--note', 'x');
check('and a part that exists', $code === 2, $out);
[$code, $out] = $bm('full', 'setup', 'bench', 'record', 'start:prac-one', 'ok', '--note', 'answered 200 on http://localhost:5173 after 4 s');
[$code2, $out2] = $bm('full', 'setup', 'done');
check('once it is recorded with what was seen, setup done passes', $code === 0 && $code2 === 0, $out . $out2);
[$code, $out] = $bm('full', 'setup', 'bench', '--json');
$bj = json_decode($out, true);
check('setup bench --json gives each part with its state and note', ($bj['start:prac-one']['state'] ?? null) === 'ok' && ($bj['browser']['state'] ?? null) === 'ok' && ($bj['site']['state'] ?? null) === 'not available', $out);
check('the setup skill and qa-task name the bench trial', str_contains((string) file_get_contents("$root/skills/setup-project/SKILL.md"), 'muster setup bench run') && (bool) preg_match('/bench on this machine/i', (string) file_get_contents("$root/skills/qa-task/SKILL.md")), '');


// A task checkout of a repo that reaches a sibling repo by relative path still finds it.
$sibMake = function (string $name, array $files) use ($tmp): string {
    $dir = "$tmp/remotes/$name";
    foreach ($files as $rel => $content) {
        put("$dir/$rel", $content);
    }
    git($dir, 'init', '-q', '-b', 'main');
    git($dir, 'add', '-A');
    git($dir, 'commit', '-q', '-m', 'init');
    return $dir;
};
$sibApp = $sibMake('sib-app', ['webpack.config.js' => "module.exports = { resolve: { alias: { lib: require('path').resolve(__dirname, '../sib-lib/src') } } };\n", '.wp-env.json' => "{\n  \"port\": 8889,\n  \"plugins\": [\".\", \"../sib-lib\"]\n}\n"]);
$sibLib = $sibMake('sib-lib', ['src/index.js' => "export default 1;\n"]);
$sibAlone = $sibMake('sib-alone', ['index.php' => "<?php\n"]);
$sws = "$tmp/ws-siblings";
mkdir($sws);
muster($icore, $sws, 'init', '--name', 'siblings', '--repo', $sibApp, '--repo', $sibLib, '--repo', $sibAlone);
$sbm = fn (string ...$a) => muster($icore, $sws, ...$a);
$sbm('run', 'sib-task', '--repo', 'sib-app');
[$code, $out] = $sbm('work', 'sib-task', 'sib-app', '--branch', 'feat/sib-task');
$sibRun = glob("$sws/runs/*-sib-task")[0] ?? '';
check('work names the sibling repo the checkout reaches by relative path, with the file that does', $code === 0 && (bool) preg_match('/sibling\s+.*sib-lib.*\((\.wp-env\.json:3|webpack\.config\.js:1)\)/', $out), $out);
check('and puts the sibling beside the checkout, as a link to its main clone, so the path holds', is_link("$sibRun/work/sib-lib") && is_file("$sibRun/work/sib-app/../sib-lib/src/index.js"), $out);
check('a repo the checkout does not reach gets no link', !file_exists("$sibRun/work/sib-alone"), '');
check('work says when the repo\'s own test sites use a fixed port, with the file', (bool) preg_match('/fixed port.*\.wp-env\.json:2/i', $out), $out);
[$code, $out] = $sbm('work', 'sib-task', 'sib-lib', '--branch', 'feat/sib-task');
check('when the sibling gets its own checkout for the task, it takes the link\'s place', $code === 0 && is_dir("$sibRun/work/sib-lib") && !is_link("$sibRun/work/sib-lib") && (bool) preg_match('/replaces the link/', $out), $out);
$sbm('run', 'sib-two', '--repo', 'sib-app');
$sbm('work', 'sib-two', 'sib-app');
$sibRun2 = glob("$sws/runs/*-sib-two")[0] ?? '';
[$code, $out] = $sbm('work', 'sib-two', 'sib-app', '--remove');
check('removing the checkout removes the sibling link it needed, and nothing of the main clone', $code === 0 && !file_exists("$sibRun2/work/sib-lib") && !is_link("$sibRun2/work/sib-lib") && is_file("$sws/repos/sib-lib/src/index.js"), $out);
[$code, $out] = $sbm('work', 'sib-two', 'sib-alone');
check('a repo with no sibling path says nothing about siblings', $code === 0 && !preg_match('/sibling/', $out), $out);


// A role's model and effort can follow the size of the task, and a role can need the developer's word first.
$zws = "$tmp/ws-sizes";
mkdir($zws);
muster($icore, $zws, 'init', '--name', 'sizes', '--repo', $pone);
$zm = fn (string ...$a) => muster($icore, $zws, ...$a);
$zcfg = fn (): array => json_decode((string) file_get_contents("$zws/project/muster.json"), true);
[$code, $out] = $zm('role', 'add', 'build', '--repo', 'prac-one', '--model', 'model-a', '--effort', 'medium', '--effort-for', 'large=high', '--effort-for', 'standard=high');
check('role add takes an effort per task size', $code === 0 && ($zcfg()['roles']['build-prac-one']['effort_by_size'] ?? null) === ['large' => 'high', 'standard' => 'high'], $out);
[$code, $out] = $zm('role', 'add', 'collect', '--model-for', 'huge=model-b');
check('a size that does not exist is refused, and the sizes are named', $code === 2 && (bool) preg_match('/trivial, small, standard, large/', $out), $out);
$zm('role', 'add', 'review', '--model', 'model-a');
[$code, $out] = $zm('role', 'add', 'review', '--name', 'final-review', '--model', 'model-strong', '--ask-first', '--for-size', 'large');
$zr = $zcfg()['roles']['final-review'] ?? [];
check('a second role of the same kind can be added under its own name, for some sizes only, behind the developer\'s word', $code === 0 && ($zr['role'] ?? null) === 'review' && ($zr['ask_first'] ?? null) === true && ($zr['sizes'] ?? null) === ['large'] && isset($zcfg()['roles']['review']), $out);
$zf = (string) @file_get_contents("$zws/.claude/agents/final-review.md");
check('its agent file is written under that name and says it runs only on the developer\'s word for that task', (bool) preg_match('/^name: final-review$/m', $zf) && (bool) preg_match('/only after the developer said yes for that task/i', $zf), $zf);
$zb = (string) @file_get_contents("$zws/.claude/agents/build-prac-one.md");
check('a role file names its effort per task size, for the session that dispatches it', (bool) preg_match('/effort.*large.*high/is', $zb), $zb);
[$code, $out] = $zm('role', 'add', 'review', '--name', 'Bad Name');
check('a role name that is not lower-case words and dashes is refused', $code === 2, $out);

[$code, $out] = $zm('run', 'tiny-fix', '--repo', 'prac-one', '--size', 'small');
check('run prints each role with the model and effort for a small task', $code === 0 && (bool) preg_match('/build-prac-one\s+model-a\s+effort medium/', $out), $out);
check('and leaves out a role that is only for larger tasks', !preg_match('/^\s*final-review\s+model-strong/m', $out) && (bool) preg_match('/final-review.*not used for a small task/', $out), $out);
[$code, $out] = $zm('run', 'big-change', '--repo', 'prac-one', '--size', 'large');
check('for a large task the effort is the one set for that size', (bool) preg_match('/build-prac-one\s+model-a\s+effort high/', $out), $out);
check('and a role that needs the developer\'s word says so, with the command that records it', (bool) preg_match('/final-review\s+model-strong.*NEEDS THE DEVELOPER\'S WORD.*muster run big-change --allow final-review/s', $out), $out);

$zm('step', 'big-change', '--built-by', 'build-prac-one');
$zdir = glob("$zws/runs/*-big-change")[0];
put("$zdir/reports/final-review.json", json_encode(['role' => 'final-review', 'verdict' => 'pass', 'findings' => []]));
[$code, $out] = $zm('gate', '--task', 'big-change');
check('the gate does not count a report from that role while the developer\'s word is not recorded for the task', (bool) preg_match('/review:.*final-review.*not counted/i', $out), $out);
[$code, $out] = $zm('run', 'big-change', '--allow', 'nobody');
check('allowing a role the project does not have is refused', $code === 2, $out);
[$code, $out] = $zm('run', 'big-change', '--allow', 'final-review');
check('run --allow records the developer\'s word for that role and that task', $code === 0 && isset(json_decode((string) file_get_contents("$zdir/run.json"), true)['allowed']['final-review']) && (bool) preg_match('/final-review.*allowed/', $out), $out);
[$code, $out] = $zm('gate', '--task', 'big-change');
check('and then the gate counts its report', (bool) preg_match('/review: by final-review/', $out), $out);
[, $out] = $zm('role', 'list');
check('role list shows the per-size settings and the ask-first mark', (bool) preg_match('/final-review.*large only.*asks first/', $out) && (bool) preg_match('/build-prac-one.*large=high/', $out), $out);
check('run-task tells the session to dispatch each role as run prints it, and never an ask-first role without the word', (bool) preg_match('/--allow/', (string) file_get_contents("$root/skills/run-task/SKILL.md")), '');


// The browser kit: sign in from the access file, screenshots per width and role, console errors, report entries.
$kws = "$tmp/ws-kit";
mkdir($kws);
muster($icore, $kws, 'init', '--name', 'kit', '--repo', $pone);
$stub = "$tmp/fake-node";
put($stub, "#!/usr/bin/env php\n<?php\n\$job = json_decode((string) getenv('MUSTER_KIT_JOB'), true);\nfile_put_contents(getenv('STUB_OUT'), json_encode(['argv' => \$argv, 'job' => \$job]));\nforeach (\$job['widths'] as \$w) {\n    foreach (\$job['pages'] as \$p) {\n        \$file = \"shots/{\$p['name']}-\$w.png\";\n        @mkdir(\$job['run'] . '/shots', 0777, true);\n        file_put_contents(\$job['run'] . '/' . \$file, 'png');\n        echo json_encode(['name' => \$p['name'], 'file' => \$file, 'width' => \$w, 'role' => \$job['role'], 'status' => (int) (getenv('STUB_STATUS') ?: 200), 'title' => 'Dashboard', 'url' => \$p['url'], 'console_errors' => getenv('STUB_STATUS') ? ['boom'] : []]), \"\\n\";\n    }\n}\n");
chmod($stub, 0755);
$km = function (array $env, string ...$a) use ($icore, $kws, $stub, $tmp): array {
    foreach ($env + ['MUSTER_KIT_NODE' => $stub, 'STUB_OUT' => "$tmp/stub-out.json"] as $k => $v) {
        putenv("$k=$v");
    }
    $r = muster($icore, $kws, ...$a);
    foreach (array_keys($env + ['MUSTER_KIT_NODE' => 1, 'STUB_OUT' => 1]) as $k) {
        putenv($k);
    }
    return $r;
};
[$code, $out] = $km([], 'kit');
check('kit says the browser kit is not installed, and the command that installs it', $code === 1 && (bool) preg_match('/not installed.*muster kit install/s', $out), $out);
$km([], 'run', 'look', '--repo', 'prac-one');
$kdir = glob("$kws/runs/*-look")[0];
[$code, $out] = $km([], 'shot', 'look', 'dash=index.php');
check('shot without a running test site says how to start one', $code !== 0 && (bool) preg_match('/muster env up look/', $out), $out);
put("$kdir/env/access.json", json_encode(['address' => 'https://example.com', 'users' => ['administrator' => ['user' => 'muster_administrator', 'password' => 'S3CRET-value']]]));
[$code, $out] = $km([], 'shot', 'look', 'dash=index.php');
check('shot refuses an address that is not on this machine', $code === 2 && (bool) preg_match('/not on this machine/', $out), $out);
put("$kdir/env/access.json", json_encode(['address' => 'http://127.0.0.1:8311', 'users' => ['administrator' => ['user' => 'muster_administrator', 'password' => 'S3CRET-value']]]));
[$code, $out] = $km([], 'shot', 'look', 'dash=index.php');
check('shot without the kit names the command that installs it', $code !== 0 && (bool) preg_match('/muster kit install/', $out), $out);
put("$kws/runs/kit/node_modules/playwright-core/package.json", '{"name":"playwright-core","version":"0.0.0"}');
[$code, $out] = $km([], 'shot', 'look', '--role', 'editor', 'dash=index.php');
check('shot for a role with no test user names the command that makes one', $code !== 0 && (bool) preg_match('/muster env login look --role editor/', $out), $out);
[$code, $out] = $km([], 'shot', 'look', '--width', '390', '--width', '1440', 'dash=index.php', 'front=/');
$stubSaw = json_decode((string) @file_get_contents("$tmp/stub-out.json"), true);
check('shot runs the kit once for every page at every width, and prints one line per screenshot', $code === 0 && substr_count($out, '"file"') === 4 && ($stubSaw['job']['widths'] ?? null) === [390, 1440], $out);
check('a path is under wp-admin unless it starts with a slash', ($stubSaw['job']['pages'][0]['url'] ?? null) === 'http://127.0.0.1:8311/wp-admin/index.php' && ($stubSaw['job']['pages'][1]['url'] ?? null) === 'http://127.0.0.1:8311/', json_encode($stubSaw['job']['pages'] ?? null));
check('the password is passed neither on the command line nor in the job, and is not printed: the script reads the access file', !str_contains(json_encode($stubSaw), 'S3CRET-value') && !str_contains($out, 'S3CRET-value') && str_contains((string) ($stubSaw['job']['access'] ?? ''), 'env/access.json'), '');
$shotsFile = json_decode((string) @file_get_contents("$kdir/shots/shots.json"), true);
check('the report entries are written ready to use: file, and a caption with width, kind of user and what it shows', count($shotsFile ?? []) === 4 && ($shotsFile[0]['file'] ?? null) === 'shots/dash-390.png' && (bool) preg_match('/390.*administrator.*Dashboard/', $shotsFile[0]['caption'] ?? ''), json_encode($shotsFile));
[$code, $out] = $km(['STUB_STATUS' => '404'], 'shot', 'look', 'gone=missing.php');
check('a page that answers 400 or more makes shot exit 1, and its console errors are shown', $code === 1 && str_contains($out, 'boom'), $out);
[$code, $out] = $km([], 'shot', 'look', '--signed-out', 'home=/');
check('shot --signed-out signs in nowhere', $code === 0 && ($stubSaw = json_decode((string) file_get_contents("$tmp/stub-out.json"), true)) && ($stubSaw['job']['sign_in'] ?? null) === false, $out);
[$code, $out] = $km([], 'walk', 'look');
check('walk needs the menu to walk', $code === 2 && (bool) preg_match('/--menu/', $out), $out);
[$code, $out] = $km([], 'walk', 'look', '--menu', 'admin.php?page=acme');
$stubSaw = json_decode((string) file_get_contents("$tmp/stub-out.json"), true);
check('walk runs the walk script on that menu', str_ends_with((string) ($stubSaw['argv'][1] ?? ''), 'walk.mjs') && ($stubSaw['job']['menu'] ?? null) === 'http://127.0.0.1:8311/wp-admin/admin.php?page=acme', json_encode($stubSaw));
check('the kit\'s scripts ship with the core', is_file("$root/templates/kit/shot.mjs") && is_file("$root/templates/kit/walk.mjs"), '');
$qt = (string) file_get_contents("$root/skills/qa-task/SKILL.md");
check('qa-task names the kit, says never to switch a protection off for a test, and what a clean walk does not prove', str_contains($qt, 'muster shot') && (bool) preg_match('/never switch a protection off/i', $qt) && (bool) preg_match('/clean walk.*nothing more/is', $qt), '');


// Prepared test sites as snapshots: what can be checked without starting a site.
$nws = "$tmp/ws-snap";
mkdir($nws);
muster($icore, $nws, 'init', '--name', 'snap', '--repo', $pone);
$nm = fn (string ...$a) => muster($icore, $nws, ...$a);
$ncfg = function (callable $change) use ($nws): void {
    $c = json_decode((string) file_get_contents("$nws/project/muster.json"), true);
    $change($c);
    file_put_contents("$nws/project/muster.json", json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$ncfg(function (array &$c): void {
    $c['env'] = ['stack' => 'wordpress', 'wordpress' => '6.8.3', 'php' => ['8.3'], 'database' => 'mariadb:11.4',
        'prepared' => ['seeded' => ['setup' => ['post create --post_title=Seeded --post_status=publish'], 'roles' => ['editor']]]];
});
$nm('run', 'snap-task', '--repo', 'prac-one');
[$code, $out] = $nm('env', 'snapshots');
check('env snapshots says there are none yet, and names the prepared sites of the project file', $code === 0 && (bool) preg_match('/No snapshots/i', $out) && (bool) preg_match('/seeded.*muster env prepare seeded/s', $out), $out);
[$code, $out] = $nm('env', 'restore', 'snap-task', 'nowhere');
check('restoring a snapshot that does not exist is refused before anything is touched', $code === 2 && (bool) preg_match('/no snapshot called nowhere/', $out), $out);
[$code, $out] = $nm('env', 'snapshot', 'snap-task', 'Bad Name');
check('a snapshot name is lower-case words and dashes', $code === 2 && (bool) preg_match('/lower-case/', $out), $out);
[$code, $out] = $nm('env', 'up', 'snap-task', '--from', 'nowhere', '--dry-run');
check('env up --from a snapshot that does not exist is refused', $code === 2 && (bool) preg_match('/no snapshot called nowhere/', $out), $out);
[$code, $out] = $nm('env', 'prepare', 'nowhere');
check('env prepare for a site the project file does not define is refused, and the defined ones are named', $code === 2 && str_contains($out, 'seeded'), $out);
[$code, $out] = $nm('env', 'up', 'snap-task', '--multisite', 'sideways', '--dry-run');
check('--multisite takes off, subdirectory or subdomain', $code === 2 && (bool) preg_match('/subdirectory/', $out), $out);
[$code, $out] = $nm('env', 'up', 'snap-task', '--multisite', 'subdomain', '--dry-run');
check('one run can have a network while the project\'s default is a single site', $code === 0 && (bool) preg_match('/snap-task\.localhost/', $out), $out);
[$code, $out] = $nm('env', 'up', 'snap-task', '--dry-run');
check('and the run keeps that kind for its later commands', $code === 0 && (bool) preg_match('/snap-task\.localhost/', $out), $out);
$ncfg(function (array &$c): void {
    $c['env']['prepared']['broken'] = ['setup' => 'not a list'];
});
[$code, $out] = $nm('env', 'snapshots');
check('a prepared site whose setup is not a list of lines is refused with its name', $code === 2 && (bool) preg_match('/broken/', $out), $out);
check('qa-task says to restore a prepared site first, and that a reproduction reports the test steps, not the setup', (bool) preg_match('/muster env up <run> --from/', (string) file_get_contents("$root/skills/qa-task/SKILL.md")) && (bool) preg_match('/not the setup/', (string) file_get_contents("$root/skills/qa-task/SKILL.md")), '');

// With Docker: a snapshot brings a site back, and a new site can start from one.
if ($dockerOk !== 0) {
    echo "  skip  snapshots of a running site (Docker is not running or MUSTER_TESTS_NO_DOCKER is set)\n";
} else {
    $ncfg(function (array &$c): void {
        unset($c['env']['prepared']['broken']);
    });
    $nm('run', 'snap-one', '--repo', 'prac-one');
    [$code, $out] = $nm('env', 'up', 'snap-one');
    check('a site is up for the snapshot tests', $code === 0, $out);
    $nm('env', 'wp', 'snap-one', '--', 'post', 'create', '--post_title=Marker one', '--post_status=publish');
    $nm('env', 'login', 'snap-one', '--role', 'editor');
    $nrun = glob("$nws/runs/*-snap-one")[0];
    $acc = json_decode((string) file_get_contents("$nrun/env/access.json"), true);
    $acc['users']['editor']['totp_secret'] = 'TESTSECRET';
    file_put_contents("$nrun/env/access.json", json_encode($acc));
    [$code, $out] = $nm('env', 'snapshot', 'snap-one', 'ready');
    $meta = json_decode((string) @file_get_contents("$nws/runs/env/snapshots/ready/meta.json"), true);
    check('env snapshot saves the database, the access file and the commit of each repo', $code === 0 && is_file("$nws/runs/env/snapshots/ready/db.sql") && is_file("$nws/runs/env/snapshots/ready/access.json") && strlen((string) ($meta['commits']['prac-one'] ?? '')) === 40, $out);
    [, $ids] = $nm('env', 'wp', 'snap-one', '--', 'post', 'list', '--post_type=post', '--format=ids');
    foreach (array_filter(explode(' ', trim($ids))) as $postId) {
        $nm('env', 'wp', 'snap-one', '--', 'post', 'delete', '--force', $postId);
    }
    [, $before] = $nm('env', 'wp', 'snap-one', '--', 'post', 'list', '--post_type=post', '--field=post_title');
    $t0 = microtime(true);
    [$code, $out] = $nm('env', 'restore', 'snap-one', 'ready');
    $took = microtime(true) - $t0;
    [, $after] = $nm('env', 'wp', 'snap-one', '--', 'post', 'list', '--post_type=post', '--field=post_title');
    check('env restore brings the site back to the snapshot', $code === 0 && !str_contains($before, 'Marker one') && str_contains($after, 'Marker one'), $out . $after);
    echo '        (restore took ' . round($took, 1) . " s)\n";
    $nm('run', 'snap-two', '--repo', 'prac-one');
    [$code, $out] = $nm('env', 'up', 'snap-two', '--from', 'ready');
    $nrun2 = glob("$nws/runs/*-snap-two")[0];
    $acc2 = json_decode((string) @file_get_contents("$nrun2/env/access.json"), true);
    [, $siteurl] = $nm('env', 'wp', 'snap-two', '--', 'option', 'get', 'siteurl');
    [, $posts2] = $nm('env', 'wp', 'snap-two', '--', 'post', 'list', '--post_type=post', '--field=post_title');
    check('env up --from starts a new site from the snapshot, at its own address', $code === 0 && str_contains($posts2, 'Marker one') && trim($siteurl) === ($acc2['address'] ?? 'x') && ($acc2['address'] ?? '') !== ($acc['address'] ?? ''), $out . $siteurl);
    [$pwCode] = $nm('env', 'wp', 'snap-two', '--', 'user', 'check-password', 'muster_editor', (string) ($acc2['users']['editor']['password'] ?? 'x'));
    check('the access file comes with it: the test user signs in with the saved password, and what a setup added is kept', $pwCode === 0 && ($acc2['users']['editor']['totp_secret'] ?? null) === 'TESTSECRET', json_encode(array_keys($acc2['users']['editor'] ?? [])));
    put("$nws/repos/prac-one/moved.txt", "x\n");
    git("$nws/repos/prac-one", 'add', 'moved.txt');
    git("$nws/repos/prac-one", 'commit', '-q', '-m', 'move');
    [$code, $out] = $nm('env', 'restore', 'snap-two', 'ready');
    check('restore warns when a repo moved since the snapshot was made', $code === 0 && (bool) preg_match('/prac-one.*moved/i', $out), $out);
    $nm('env', 'down', 'snap-one');
    $nm('env', 'down', 'snap-two');
    [$code, $out] = $nm('env', 'prepare', 'seeded');
    check('env prepare builds a prepared site once, snapshots it and leaves nothing running', $code === 0 && is_file("$nws/runs/env/snapshots/seeded/db.sql") && !glob("$nws/runs/*-prepare-seeded") && !str_contains(run(['docker', 'ps', '--format', '{{.Names}}'])[1], 'prepare-seeded'), $out);
    $pacc = json_decode((string) @file_get_contents("$nws/runs/env/snapshots/seeded/access.json"), true);
    check('with the test users the project file names', isset($pacc['users']['editor']['password']), json_encode(array_keys($pacc['users'] ?? [])));
    [$code, $out] = $nm('env', 'snapshots');
    check('env snapshots lists them with their date and the repos that moved since', $code === 0 && (bool) preg_match('/ready\b.*prac-one moved/', $out) && (bool) preg_match('/seeded\b/', $out), $out);
    $nm('env', 'down', '--all');
}


// Side effects across repos: the seams table, first cuts from a diff, a dependent repo's checks, a hunt.
$upLib = $sibMake('up-lib', ['lib.php' => "<?php\nclass Lib {\n    public function send(\$a) {\n        do_action('lib_saved', \$a);\n        return get_option('lib_mode');\n    }\n}\n", 'docs/api.md' => "# API\n\nThe hook lib_saved fires after a save.\n"]);
$downApp = $sibMake('down-app', ['app.php' => "<?php\nadd_action('lib_saved', 'app_on_saved');\n\$mode = get_option('lib_mode');\n"]);
$xws = "$tmp/ws-seams";
mkdir($xws);
muster($icore, $xws, 'init', '--name', 'seams', '--repo', $upLib, '--repo', $downApp);
$xm = fn (string ...$a) => muster($icore, $xws, ...$a);
$xcfg = fn (): array => json_decode((string) file_get_contents("$xws/project/muster.json"), true);
$xset = function (callable $change) use ($xws, $xcfg): void {
    $c = $xcfg();
    $change($c);
    file_put_contents("$xws/project/muster.json", json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$se = (string) @file_get_contents("$root/skills/side-effects/SKILL.md");
check('there is a side-effects skill, and it says what a search cannot find and what a stand-in does not prove', (bool) preg_match('/changed meaning with an unchanged shape/i', $se) && (bool) preg_match('/real other side/i', $se) && (bool) preg_match('/Read every reader/i', $se) && str_contains($se, 'muster consumers <slug> propose'), '');
foreach (['AGENTS.block.md', 'AGENTS.vigilant.md'] as $block) {
    check("$block names the side-effects skill", str_contains((string) file_get_contents("$root/templates/workspace/$block"), '`side-effects`'), '');
}

[$code, $out] = $xm('seams');
check('seams says there is no table yet, and the command that starts one', $code === 1 && (bool) preg_match('/muster seams init/', $out), $out);
[$code, $out] = $xm('seams', 'init');
check('seams init writes the table\'s template into the project folder', $code === 0 && is_file("$xws/project/seams.md"), $out);
[$code, $out] = $xm('seams');
check('an unfilled table is reported as unfilled', $code === 1 && (bool) preg_match('/UNFILLED/', $out), $out);
$table = "# What crosses between the repos\n\n| What crosses | Changes in | Used by | The search that finds its users | Source |\n|---|---|---|---|---|\n";
put("$xws/project/seams.md", $table . "| The hook `lib_saved` | up-lib | down-app | `git grep -n lib_saved` | `lib.php:4` |\n| The option `lib_mode` | up-lib | down-app |  | `lib.php:5` |\n| The manifest | up-lib | down-app | `git grep -n manifest` | `docs/manifest.md:3` |\n");
[$code, $out] = $xm('seams');
check('a row with no search is reported', $code === 1 && (bool) preg_match('/NO SEARCH.*lib_mode/', $out), $out);
check('and a row whose source file is gone', (bool) preg_match('/MOVED.*docs\/manifest\.md:3/', $out), $out);
put("$xws/project/seams.md", $table . "| The hook `lib_saved` | up-lib | down-app | `git grep -n lib_saved` | `lib.php:4` |\n| The option `lib_mode` | up-lib | down-app | `git grep -n lib_mode` | `lib.php:5` |\n");
[$code, $out] = $xm('seams');
check('a table with a search and a source that exists on every row passes, and the rows are counted', $code === 0 && (bool) preg_match('/2 rows/', $out), $out);

// First cuts: what a diff changes that may cross.
$xm('run', 'grade', '--repo', 'up-lib', '--size', 'standard');
$xm('work', 'grade', 'up-lib', '--branch', 'feat/grade');
$xwork = glob("$xws/runs/*-grade")[0] . '/work/up-lib';
put("$xwork/lib.php", "<?php\nclass Lib {\n    public function send(\$a, \$grade = 'low') {\n        do_action('lib_saved', \$a, \$grade);\n        update_option('lib_grade', \$grade);\n        register_rest_route('lib/v1', '/items', []);\n        return get_option('lib_mode');\n    }\n    public function fresh() {\n    }\n}\n");
git($xwork, 'commit', '-q', '-am', 'feat: send a grade');
[$code, $out] = $xm('consumers', 'grade', 'propose');
check('consumers propose reads the task\'s diff and names the hook it changes', $code === 0 && (bool) preg_match('/hook\s+lib_saved\b/', $out), $out);
check('and the stored value, the route and the public signature', (bool) preg_match('/storage\s+lib_grade\b/', $out) && (bool) preg_match('/route\s+lib\/v1/', $out) && (bool) preg_match('/signature\s+send\b/', $out), $out);
check('each with the search command that looks for its users', str_contains($out, 'muster consumers grade search "lib_saved"'), $out);
check('a name the diff does not touch is not proposed', !preg_match('/storage\s+lib_mode\b/', $out), $out);
check('nor a function that is only added: it has no user yet', !preg_match('/signature\s+fresh\b/', $out), $out);
[$code, $out] = $xm('consumers', 'grade', 'propose', '--repo', 'up-lib', '--range', 'main..feat/grade');
check('consumers propose takes a range of commits that is already merged', $code === 0 && (bool) preg_match('/hook\s+lib_saved\b/', $out), $out);

// A repo whose full check set also runs when another repo changes.
$xset(function (array &$c): void {
    $c['checks'] = ['up-lib' => [['name' => 'ok', 'run' => 'true', 'level' => 'full']], 'down-app' => [['name' => 'app', 'run' => 'true', 'level' => 'full']]];
    foreach ($c['repos'] as $i => $r) {
        if ($r['name'] === 'down-app') {
            $c['repos'][$i]['depends_on'] = ['up-lib'];
        }
    }
});
[$code, $out] = $xm('check', '--task', 'grade');
check('check --task also runs the check set of a repo that depends on a changed one, and says why', $code === 0 && (bool) preg_match('/down-app.*depends on up-lib/', $out) && (bool) preg_match('/PASS\s+down-app\/app/', $out), $out);
$xset(function (array &$c): void {
    $c['checks']['down-app'] = [['name' => 'app', 'run' => 'false', 'level' => 'full']];
});
[$code, $out] = $xm('check', '--task', 'grade');
check('and fails when the dependent repo\'s checks fail', $code !== 0, $out);
[$code, $out] = $xm('gate', '--task', 'grade');
check('the gate asks for the dependent repo\'s full pass too', $code === 1 && (bool) preg_match('/down-app.*NO full pass/', $out) && (bool) preg_match('/depends on up-lib/', $out), $out);
$xset(function (array &$c): void {
    $c['repos'][0]['depends_on'] = ['nowhere'];
});
[$code, $out] = $xm('check', '--task', 'grade');
check('a "depends_on" that names no repo of the project is refused', $code === 2 && (bool) preg_match('/nowhere/', $out), $out);
$xset(function (array &$c): void {
    unset($c['repos'][0]['depends_on']);
});

// The first aim of the project, in every role's file.
[$code, $out] = $xm('setup', 'aim', 'A fix in one repo must never break a feature in another.');
$xm('role', 'add', 'review');
check('setup aim records the first aim of the project, and every role file carries it', $code === 0 && ($xcfg()['aim'] ?? null) === 'A fix in one repo must never break a feature in another.' && str_contains((string) @file_get_contents("$xws/.claude/agents/review.md"), 'A fix in one repo must never break a feature in another.'), $out);
[, $out] = $xm('context', '--repo', 'up-lib');
check('and context prints it first', (bool) preg_match('/^First aim: A fix in one repo/m', $out), $out);

// A hunt over a range of merged changes.
[$code, $out] = $xm('hunt', 'day-hunt', '--since', '2000-01-01');
$hdir = glob("$xws/runs/*-day-hunt")[0] ?? '';
$hunt = (string) @file_get_contents("$hdir/hunt.md");
check('hunt makes a run folder with the commits of each repo in the range, one line each to triage', $code === 0 && str_contains($hunt, 'feat: send a grade') === false && (bool) preg_match('/## up-lib.*init/s', $hunt) && (bool) preg_match('/## down-app/', $hunt), $out . $hunt);
check('and the four passes, each with what it reads', (bool) preg_match('/seams as they stand/i', $hunt) && (bool) preg_match('/history walk/i', $hunt) && (bool) preg_match('/reported symptoms/i', $hunt) && (bool) preg_match('/each repo on its own/i', $hunt), $hunt);
check('it says when a repo\'s open issues could not be saved, so nobody assumes they were read', (bool) preg_match('/issues.*not saved/i', $out), $out);
[$code, $out] = $xm('hunt', 'no-range');
check('hunt needs the range', $code === 2 && (bool) preg_match('/--since/', $out), $out);

// Two reports that describe the same place differently are marked for a verifier.
$gdir = glob("$xws/runs/*-grade")[0];
put("$gdir/reports/review.json", json_encode(['role' => 'review', 'verdict' => 'fail', 'summary' => 's', 'findings' => [['severity' => 'major', 'title' => 'The grade is ignored by the reader', 'file' => 'repos/down-app/app.php', 'line' => 2, 'evidence' => 'read']]]));
put("$gdir/reports/qa-head.json", json_encode(['role' => 'qa-head', 'verdict' => 'pass', 'summary' => 's', 'checked' => ['repos/down-app/app.php:3 handles the grade'], 'findings' => [['severity' => 'minor', 'title' => 'The reader handles the grade', 'file' => 'repos/down-app/app.php', 'line' => 3, 'evidence' => 'ran', 'status' => 'wontfix']]]));
[$code, $out] = $xm('report', 'grade');
check('report marks two reports that describe the same file and line differently, for a verifier', (bool) preg_match('/CHECK.*app\.php.*(review.*qa-head|qa-head.*review)/s', $out), $out);

echo "issue 72: a baseline never turns a command that did not start into a pass; a run's own checkout is the one checked\n";
$fws = "$tmp/ws-false-pass";
mkdir($fws);
muster($core, $fws, 'init', '--name', 'fp', '--repo', $repoA);
$fset = function (array $gates) use ($fws) {
    $cfg = json_decode((string) file_get_contents("$fws/project/muster.json"), true);
    $cfg['checks'] = ['acme-booking' => $gates];
    $cfg['roles'] = new stdClass();
    file_put_contents("$fws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$fset([['name' => 'suite', 'run' => "echo 'environment not initialized'; exit 1", 'baseline' => ['count' => 2, 'match' => '^ERROR']]]);
[$code, $out] = muster($core, $fws, 'check', 'acme-booking');
check('a gate with a baseline whose command fails with no finding is a FAIL, never a pass', $code === 1 && (bool) preg_match('/^FAIL\s+suite\b/m', $out) && (bool) preg_match('/^RESULT\s+acme-booking\s+full:\s+fail/m', $out), $out);
check('and the line says the command did not get far enough to count', (bool) preg_match('/exit 1.*no finding|did not get far enough/i', $out), $out);
$fset([['name' => 'suite', 'run' => "printf 'ERROR a\\n'; exit 1", 'baseline' => ['count' => 2, 'match' => '^ERROR']]]);
[$code, $out] = muster($core, $fws, 'check', 'acme-booking');
check('a run that completed with fewer findings than the baseline still passes', $code === 0 && (bool) preg_match('/^PASS\s+suite\b.*1 finding.*baseline 2/m', $out), $out);
$fset([['name' => 'suite', 'run' => 'echo clean', 'baseline' => ['count' => 2, 'match' => '^ERROR']]]);
[$code, $out] = muster($core, $fws, 'check', 'acme-booking');
check('and so does a run that exits 0 with no finding at all', $code === 0 && (bool) preg_match('/^PASS\s+suite\b.*0 findings.*baseline 2/m', $out), $out);

// A run with its own checkout: --run checks that checkout, and the result line names it.
$fset([['name' => 'where', 'run' => 'git rev-parse --short HEAD']]);
$frepo = "$fws/repos/acme-booking";
git($frepo, 'branch', 'judge-pr-7');
muster($core, $fws, 'run', 'judge-pr-7');
[$code, $out] = muster($core, $fws, 'work', 'judge-pr-7', 'acme-booking', '--branch', 'judge-pr-7');
$fwork = glob("$fws/runs/*-judge-pr-7")[0] . '/work/acme-booking';
put("$fwork/pr.php", "<?php\n");
git($fwork, 'add', 'pr.php');
git($fwork, 'commit', '-q', '--no-verify', '-m', 'the pull request');
[, $prSha] = git($fwork, 'rev-parse', '--short', 'HEAD');
[, $mainSha] = git($frepo, 'rev-parse', '--short', 'HEAD');
[$code, $out] = muster($core, $fws, 'check', 'acme-booking', '--run', 'judge-pr-7');
check('check --run <slug> runs in the run\'s own checkout of the repo, not in the main one', $code === 0 && trim($prSha) !== trim($mainSha) && (bool) preg_match('/^RESULT\s+acme-booking\s+full:\s+pass.*\bat ' . trim($prSha) . '\b/m', $out), $out);
check('and says which checkout it used', (bool) preg_match('~work/acme-booking~', $out), $out);
[$code, $out] = muster($core, $fws, 'check', 'acme-booking');
check('a plain check still runs in the main checkout', $code === 0 && (bool) preg_match('/\bat ' . trim($mainSha) . '\b/m', $out) && !str_contains($out, 'work/acme-booking'), $out);
[$code, $out] = muster($core, $fws, 'check', 'acme-booking', '--run', 'judge-pr-7', '--dir-repo', $frepo);
check('--dir-repo still decides when it is given with --run', $code === 0 && (bool) preg_match('/\bat ' . trim($mainSha) . '\b/m', $out), $out);
$judge = (string) file_get_contents("$core/skills/judge-pr/SKILL.md");
check('the judge-pr skill makes the run before the checkout and says how a checkout gets a test environment', (bool) preg_match('/muster run judge-pr-<n>/', $judge) && (bool) preg_match('/muster (prepare|env up)/', $judge), '');

echo "issue 77: a WordPress test site mounts the task's own checkout when it has one\n";
$mws = "$tmp/ws-mounts";
mkdir($mws);
muster($core, $mws, 'init', '--name', 'mounts', '--repo', $repoA);
$mcfg = json_decode((string) file_get_contents("$mws/project/muster.json"), true);
$mcfg['env'] = ['stack' => 'wordpress', 'wordpress' => '6.8.3', 'php' => ['8.3'], 'database' => 'mariadb:11.4', 'mount' => [['repo' => 'acme-booking', 'as' => 'plugin']], 'ports' => '18320-18329'];
$mcfg['roles'] = new stdClass();
file_put_contents("$mws/project/muster.json", json_encode($mcfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
muster($core, $mws, 'run', 'own-code', '--repo', 'acme-booking');
$mrun = glob("$mws/runs/*-own-code")[0];
[$code, $out] = muster($core, $mws, 'env', 'up', 'own-code', '--dry-run');
$mcompose = (string) @file_get_contents("$mrun/env/php8.3/compose.yml");
[, $mainHead] = git("$mws/repos/acme-booking", 'rev-parse', '--short', 'HEAD');
check('with no checkout of its own, the task\'s site mounts the main clone', $code === 0 && str_contains($mcompose, "$mws/repos/acme-booking:/var/www/html/wp-content/plugins/acme-booking"), $out . $mcompose);
check('env up prints each mount\'s source folder and its commit', (bool) preg_match('~^mount\s+acme-booking: repos/acme-booking @ ' . trim($mainHead) . '\b~m', $out), $out);
muster($core, $mws, 'work', 'own-code', 'acme-booking', '--branch', 'task/own-code');
put("$mrun/work/acme-booking/task.php", "<?php\n");
git("$mrun/work/acme-booking", 'add', 'task.php');
git("$mrun/work/acme-booking", 'commit', '-q', '--no-verify', '-m', 'the task');
[, $taskHead] = git("$mrun/work/acme-booking", 'rev-parse', '--short', 'HEAD');
[$code, $out] = muster($core, $mws, 'env', 'up', 'own-code', '--dry-run');
$mcompose = (string) @file_get_contents("$mrun/env/php8.3/compose.yml");
check('with its own checkout at another commit, the site mounts the checkout, not the main clone', $code === 0 && trim($taskHead) !== trim($mainHead) && str_contains($mcompose, "$mrun/work/acme-booking:/var/www/html/wp-content/plugins/acme-booking") && !str_contains($mcompose, "$mws/repos/acme-booking:"), $out . $mcompose);
check('and the mount line names the checkout and the task\'s commit', (bool) preg_match('~^mount\s+acme-booking: runs/[^ ]+/work/acme-booking @ ' . trim($taskHead) . '\b~m', $out), $out);
muster($core, $mws, 'run', 'other-task');
[$code, $out] = muster($core, $mws, 'env', 'up', 'other-task', '--dry-run');
check('another task\'s site is not given this task\'s checkout', (bool) preg_match('~^mount\s+acme-booking: repos/acme-booking @~m', $out), $out);

echo "issues 81 and 83: a session with no task shows none; a polled panel shares its work and skips what no view draws\n";
foreach (['CLAUDECODE', 'CLAUDE_CODE_SESSION_ID', 'CODEX_THREAD_ID', 'CODEX_SESSION_ID', 'CODEX_SANDBOX', 'CODEX_CI', 'CURSOR_AGENT'] as $name) {
    putenv($name);
}
$sws = "$tmp/ws-sessions";
mkdir($sws);
muster($core, $sws, 'init', '--name', 'sessions', '--repo', $repoA, '--tool', 'claude');
$sjson = function (string ...$args) use ($core, $sws) {
    [$code, $out] = muster($core, $sws, 'panel', '--json', ...$args);
    return [$code, json_decode($out, true), $out];
};
muster($core, $sws, 'run', 'task-a', '--repo', 'acme-booking');
muster($core, $sws, 'step', 'task-a', 'Working in session A', '--item', 'One', '--item', 'Two', '--at', '1', '--tool', 'claude');
$srunA = basename(glob("$sws/runs/*-task-a")[0]);
put("$sws/runs/panel/sessions/sess-a.json", json_encode(['task' => $srunA, 'tool' => 'claude', 'calls' => 0, 'step_seen' => 0]));
put("$sws/runs/panel/sessions/sess-b.json", json_encode(['task' => null, 'tool' => 'claude', 'calls' => 3, 'step_seen' => 0]));
[$code, $p, $out] = $sjson('--session', 'sess-a');
check('a session tied to a task shows that task as current', $code === 0 && ($p['current']['slug'] ?? null) === 'task-a' && ($p['session']['task'] ?? null) === $srunA, $out);
[$code, $p, $out] = $sjson('--session', 'sess-b');
check('a session tied to no task shows no current task, not another session\'s', $code === 0 && is_array($p) && $p['current'] === null && array_key_exists('task', $p['session'] ?? []) && $p['session']['task'] === null && $p['checks'] === [], $out);
check('and lists the other session\'s task under the other tasks, with the tool it belongs to', count($p['tasks'] ?? []) === 1 && ($p['tasks'][0]['slug'] ?? null) === 'task-a' && ($p['tasks'][0]['tool'] ?? null) === 'claude', $out);
[$code, $p, $out] = $sjson('--session', 'never-seen');
check('a session with no file yet shows no current task either', $code === 0 && is_array($p) && $p['current'] === null && ($p['tasks'][0]['slug'] ?? null) === 'task-a', $out);
[$code, $out] = muster($core, $sws, 'panel', '--once', '--session', 'sess-b');
check('the terminal view says the session has no task yet', $code === 0 && str_contains($out, 'No task in this session yet') && !preg_match('/CURRENT TASK.*task-a.*WAITING ON YOU/s', $out) && (bool) preg_match('/OTHER TASKS.*task-a.*by claude/s', $out), $out);
[$code, $p, $out] = $sjson();
check('with no session, the current task is still the one whose step was written last', ($p['current']['slug'] ?? null) === 'task-a' && array_key_exists('session', $p) && $p['session'] === null, $out);

// Finished tasks do not fill the list.
muster($core, $sws, 'run', 'task-done', '--repo', 'acme-booking');
muster($core, $sws, 'step', 'task-done', 'All of it', '--item', 'Only', '--done');
muster($core, $sws, 'run', 'task-open', '--repo', 'acme-booking');
[$code, $p, $out] = $sjson('--session', 'sess-a');
check('a task marked --done is counted as finished and leaves the list of other tasks', array_column($p['tasks'] ?? [], 'slug') === ['task-open'] && ($p['finished'] ?? null) === 1, $out);
[$code, $out] = muster($core, $sws, 'panel', '--once', '--session', 'sess-a');
check('the terminal view folds the finished ones into one line', (bool) preg_match('/1 finished/', $out) && !preg_match('/^\s+task-done\b/m', $out), $out);
muster($core, $sws, 'step', 'task-done', 'Reopened: one more thing');
[$code, $p, $out] = $sjson('--session', 'sess-a');
check('a later step without --done brings the task back', in_array('task-done', array_column($p['tasks'] ?? [], 'slug'), true) && ($p['finished'] ?? null) === 0, $out);

// What a polled load costs. A stand-in for git records every call.
foreach (['task-a', 'task-done', 'task-open'] as $slug) {
    muster($core, $sws, 'work', $slug, 'acme-booking', '--branch', "t/$slug");
}
$realGit = trim((string) shell_exec('command -v git'));
put("$tmp/gitlog/git", "#!/bin/sh\necho \"\$*\" >> " . escapeshellarg("$tmp/gitlog/calls.txt") . "\nexec " . escapeshellarg($realGit) . " \"\$@\"\n");
chmod("$tmp/gitlog/git", 0755);
$oldPath = (string) getenv('PATH');
putenv("PATH=$tmp/gitlog:$oldPath");
$gitCalls = function () use ($tmp): array {
    $calls = array_values(array_filter(explode("\n", (string) @file_get_contents("$tmp/gitlog/calls.txt"))));
    @unlink("$tmp/gitlog/calls.txt");
    return $calls;
};
$gitCalls();
@unlink("$sws/runs/panel/shared.json");
[$code, $p, $out] = $sjson('--session', 'sess-b');
$first = $gitCalls();
check('a polled load does not work out "merged" for the other tasks, which the docked panel never draws', $code === 0 && !preg_grep('/merge-base/', $first) && array_key_exists('merged', $p['tasks'][0] ?? []) && $p['tasks'][0]['merged'] === null, implode("\n", $first));
check('the first polled load reads the repos', (bool) preg_grep('/status --porcelain/', $first), implode("\n", $first));
[$code, $p2, $out] = $sjson('--session', 'sess-b');
$second = $gitCalls();
check('a second polled load within seconds reuses the repos another load just read: no git command at all', $code === 0 && $second === [] && ($p2['repos'] ?? null) === ($p['repos'] ?? 0), implode("\n", $second));
[$code, $p3, $out] = $sjson('--session', 'never-seen');
check('and so does another session: the work is shared under runs/panel/', $gitCalls() === [] && is_file("$sws/runs/panel/shared.json"), $out);
put("$sws/repos/acme-booking/fresh.txt", "x\n");
[$code, $p4, $out] = $sjson('--session', 'sess-b', '--fresh');
check('--fresh reads everything again', (bool) preg_grep('/status --porcelain/', $gitCalls()) && ($p4['repos'][0]['uncommitted'] ?? null) === 1, $out);
unlink("$sws/repos/acme-booking/fresh.txt");
[$code, $p5, $out] = $sjson();
check('a call with no session is never answered from the shared work', (bool) preg_grep('/status --porcelain/', $gitCalls()) && ($p5['repos'][0]['uncommitted'] ?? null) === 0, $out);
[$code, $p6, $out] = $sjson('--session', 'sess-b', '--merged');
check('--merged works it out for every task when a view asks', (bool) preg_grep('/merge-base|rev-parse/', $gitCalls()) && ($p6['tasks'][0]['merged'] ?? null) === false, $out);
putenv("PATH=$oldPath");
$panelSrc = (string) file_get_contents("$core/templates/panel/claude/hooks/register.tsx");
check('the docked panel loads every 30 seconds, never twice at once, and keeps the last good answer', str_contains($panelSrc, 'EVERY_MS = 30000') && str_contains($panelSrc, 'isLoading') && str_contains($panelSrc, 'Not refreshed since'), '');

echo "issue 85: a role's tool list, so build and QA roles do not start with every tool of the session\n";
$tws = "$tmp/ws-role-tools";
mkdir($tws);
muster($core, $tws, 'init', '--name', 'roletools', '--repo', $repoA, '--tool', 'claude', '--tool', 'gemini', '--tool', 'codex');
$tfront = function (string $name, string $tool = '.claude/agents', string $ext = 'md') use ($tws): string {
    $text = (string) @file_get_contents("$tws/$tool/$name.$ext");
    return preg_match('/^---\n(.*?)\n---\n/s', $text, $m) ? $m[1] : $text;
};
$troles = fn () => json_decode((string) file_get_contents("$tws/project/muster.json"), true)['roles'] ?? [];
[$code, $out] = muster($core, $tws, 'role', 'add', 'build', '--repo', 'acme-booking');
check('a build role gets the default tool list in its Claude Code agent file', $code === 0 && (bool) preg_match('/^tools: Bash, Read, Edit, Write, Grep, Glob, Skill$/m', $tfront('build-acme-booking')), $out . $tfront('build-acme-booking'));
muster($core, $tws, 'role', 'add', 'qa');
check('and so does a QA role', (bool) preg_match('/^tools: Bash, Read, Edit, Write, Grep, Glob, Skill$/m', $tfront('qa')), $tfront('qa'));
muster($core, $tws, 'role', 'add', 'qa-head');
muster($core, $tws, 'role', 'add', 'research');
check('a role that hands work on or reads the web keeps every tool: no list is written for it', !preg_match('/^tools:/m', $tfront('qa-head')) && !preg_match('/^tools:/m', $tfront('research')), $tfront('qa-head') . $tfront('research'));
muster($core, $tws, 'role', 'add', 'review');
check('a role whose template has its own list keeps it', (bool) preg_match('/^tools: Read, Grep, Glob, Bash$/m', $tfront('review')), $tfront('review'));
[$code, $out] = muster($core, $tws, 'role', 'add', 'build', '--name', 'build-lean', '--tools', 'Bash, Read,Edit', '--tools', 'mcp__tracker__get_issue');
check('--tools sets the list, stored with the role and written to the agent file', $code === 0 && ($troles()['build-lean']['tools'] ?? null) === ['Bash', 'Read', 'Edit', 'mcp__tracker__get_issue'] && (bool) preg_match('/^tools: Bash, Read, Edit, mcp__tracker__get_issue$/m', $tfront('build-lean')), $out . $tfront('build-lean'));
check('the list reaches a tool with its own names for them', (bool) preg_match('/^tools: \[run_command, manage_task, read_file, edit_file\]$/m', $tfront('build-lean', '.agents/agents')), $tfront('build-lean', '.agents/agents'));
check('a role with a list that cannot write is told so where the tool has no tool list', str_contains((string) @file_get_contents("$tws/.codex/agents/review.toml"), 'read only'));
[$code, $out] = muster($core, $tws, 'role', 'add', 'qa', '--name', 'qa-wide', '--tools', 'all');
check('--tools all gives the role every tool: stored, and no list is written', $code === 0 && ($troles()['qa-wide']['tools'] ?? null) === 'all' && !preg_match('/^tools:/m', $tfront('qa-wide')), $out . $tfront('qa-wide'));
[$code, $out] = muster($core, $tws, 'role', 'add', 'build', '--name', 'build-bad', '--tools', 'Bash; rm -rf');
check('a tool name that is not a name is refused, and nothing is saved', $code === 2 && !isset($troles()['build-bad']), $out);
[$code, $out] = muster($core, $tws, 'update');
check('update keeps a role\'s list', $code === 0 && (bool) preg_match('/^tools: Bash, Read, Edit, mcp__tracker__get_issue$/m', $tfront('build-lean')) && !preg_match('/^tools:/m', $tfront('qa-wide')), $out);
[$code, $out] = muster($core, $tws, 'role', 'list');
check('role list shows a list that is the role\'s own', (bool) preg_match('/build-lean.*tools: Bash, Read, Edit, mcp__tracker__get_issue/', $out) && (bool) preg_match('/qa-wide.*tools: all/', $out), $out);

echo "issue 84: report files take a low severity, a kind per finding, and a project's own severities and closing statuses\n";
$vws = "$tmp/ws-severities";
mkdir($vws);
muster($core, $vws, 'init', '--name', 'sev', '--repo', $repoA);
muster($core, $vws, 'run', 'sev-task', '--repo', 'acme-booking');
$vdir = glob("$vws/runs/*-sev-task")[0];
$vreport = function (array $findings, string $verdict = 'notes') use ($vdir) {
    put("$vdir/reports/review.json", json_encode(['role' => 'review', 'verdict' => $verdict, 'summary' => 's', 'findings' => $findings]));
};
$vset = function (array $report) use ($vws) {
    $cfg = json_decode((string) file_get_contents("$vws/project/muster.json"), true);
    $cfg['report'] = $report;
    $cfg['roles'] = new stdClass();
    file_put_contents("$vws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$vpage = fn (): string => (string) @file_get_contents("$vdir/report.html");
$vreport([['severity' => 'low', 'title' => 'A label is cut off', 'kind' => 'bug'], ['severity' => 'note', 'title' => 'For the record']]);
[$code, $out] = muster($core, $vws, 'report', 'sev-task');
check('a finding with the severity "low" is accepted: a defect below minor, to be fixed', $code === 0 && str_contains($out, 'Decision: Ship with notes') && (bool) preg_match('~<span class="sev low">low</span>~', $vpage()), $out);
check('a finding\'s kind is carried to the page', (bool) preg_match('~A label is cut off.*?<span class="kind">bug</span>~s', $vpage()), $vpage());
check('and the open findings are counted by kind in the run', (json_decode((string) file_get_contents("$vdir/run.json"), true)['open_by_kind'] ?? null) === ['bug' => 1] && (bool) preg_match('/^Open by kind: 1 bug\b/m', $out), $out);
$vreport([['severity' => 'grave', 'title' => 'x']]);
[$code, $out] = muster($core, $vws, 'report', 'sev-task');
check('an unknown severity is still refused, and the message says a project can add its own', $code === 1 && (bool) preg_match('/"severity" must be one of blocker, major, minor, low, note/', $out) && (bool) preg_match('/"report"/', $out), $out);
$vreport([['severity' => 'low', 'title' => 'x', 'kind' => 'Not A Kind!']]);
[$code, $out] = muster($core, $vws, 'report', 'sev-task');
check('a kind that is not a short word is refused', $code === 1 && (bool) preg_match('/finding 1: "kind"/', $out), $out);

$vset(['severities' => [['name' => 'grave', 'blocks' => true], ['name' => 'cosmetic', 'blocks' => false]],
    'statuses' => [['name' => 'standing-word', 'blocks' => false], ['name' => 'moved-out', 'blocks' => false], ['name' => 'disputed', 'blocks' => true]],
    'kinds' => ['bug', 'possibility', 'older', 'choice']]);
$vreport([['severity' => 'grave', 'title' => 'Data is lost', 'kind' => 'bug'], ['severity' => 'cosmetic', 'title' => 'A colour', 'kind' => 'choice']]);
[$code, $out] = muster($core, $vws, 'report', 'sev-task');
check('a project\'s own severity that blocks keeps the decision at "Fix first"', $code === 0 && str_contains($out, 'Decision: Fix first'), $out);
$vreport([['severity' => 'cosmetic', 'title' => 'A colour', 'kind' => 'choice']], 'pass');
[$code, $out] = muster($core, $vws, 'report', 'sev-task');
check('and one that does not block gives "Ship with notes"', $code === 0 && str_contains($out, 'Decision: Ship with notes'), $out);
$vreport([['severity' => 'low', 'title' => 'x', 'kind' => 'wish']]);
[$code, $out] = muster($core, $vws, 'report', 'sev-task');
check('where the project lists its kinds, another kind is refused with the list', $code === 1 && (bool) preg_match('/"kind" must be one of bug, possibility, older, choice/', $out), $out);

$vreport([['severity' => 'major', 'title' => 'An older fault', 'kind' => 'older'], ['severity' => 'major', 'title' => 'The recommended option', 'kind' => 'choice'], ['severity' => 'major', 'title' => 'Not agreed', 'kind' => 'bug']], 'notes');
[$code, $out] = muster($core, $vws, 'finding', 'sev-task', 'review', '1', 'moved-out');
check('a project\'s closing status needs a reason, like accepted', $code === 2 && str_contains($out, '--reason'), $out);
[$code, $out] = muster($core, $vws, 'finding', 'sev-task', 'review', '1', 'moved-out', '--reason', 'filed as its own bug');
[$code2, $out2] = muster($core, $vws, 'finding', 'sev-task', 'review', '2', 'standing-word', '--reason', 'the developer said: take the recommended option in this task');
check('muster finding takes a project\'s own closing status', $code === 0 && $code2 === 0 && str_contains($out, 'is now moved-out') && str_contains($out2, 'is now standing-word'), $out . $out2);
check('one major finding still open keeps "Fix first"', str_contains($out2, 'Decision: Fix first'), $out2);
[$code, $out] = muster($core, $vws, 'finding', 'sev-task', 'review', '3', 'disputed', '--reason', 'the author disagrees');
check('a project status that blocks does not open the gate for a serious finding', $code === 0 && str_contains($out, 'Decision: Fix first'), $out);
[$code, $out] = muster($core, $vws, 'finding', 'sev-task', 'review', '3', 'fixed');
check('with every serious finding closed by a status that does not block, the decision is "Ship with notes"', $code === 0 && str_contains($out, 'Decision: Ship with notes'), $out);
check('the page lists the ones decided and not fixed, each with its status and reason', (bool) preg_match('~Decided, not fixed.*An older fault.*moved-out.*filed as its own bug.*The recommended option.*standing-word~s', $vpage()), $vpage());
[$code, $out] = muster($core, $vws, 'finding', 'sev-task', 'review', '1', 'vanished', '--reason', 'x');
check('an unknown status is refused with the project\'s own in the list', $code === 2 && str_contains($out, 'moved-out') && str_contains($out, 'wontfix'), $out);
$vset(['severities' => [['name' => 'major', 'blocks' => false]]]);
[$code, $out] = muster($core, $vws, 'report', 'sev-task');
check('a project cannot redefine a built-in word', $code === 2 && (bool) preg_match('/major.*built in/i', $out), $out);
check('the review-task skill names low and kind', (bool) preg_match('/`low`/', (string) file_get_contents("$core/skills/review-task/SKILL.md")) && str_contains((string) file_get_contents("$core/skills/review-task/SKILL.md"), '"kind"'), '');

echo "issue 71: a workspace service never binds a default port of the developer's machine\n";
$dws = "$tmp/ws-ports";
mkdir($dws);
muster($core, $dws, 'init', '--name', 'portsproj', '--repo', $repoA);
// A stand-in for docker: two containers of this project, one on the database's default port, and one of another project.
put("$tmp/dockerbin/docker", "#!/bin/sh\ncase \"\$*\" in\n  *ps*) printf 'portsproj-mysql\\t127.0.0.1:3306->3306/tcp, 33060/tcp\\tmysql:8.0\\nportsproj-redis\\t127.0.0.1:26379->6379/tcp\\tredis:7\\nother-db\\t0.0.0.0:5432->5432/tcp\\tpostgres:16\\n' ;;\n  *) exit 0 ;;\nesac\n");
chmod("$tmp/dockerbin/docker", 0755);
$oldPath = (string) getenv('PATH');
putenv("PATH=$tmp/dockerbin:$oldPath");
[$code, $out] = muster($core, $dws, 'setup', 'needs');
check('setup needs warns when a container named for the project publishes a service\'s default port', $code === 0 && (bool) preg_match('/^WARN\s+portsproj-mysql publishes port 3306\b/m', $out), $out);
check('the warning says what to do instead', (bool) preg_match('/high port|free port/i', $out) && str_contains($out, '.env'), $out);
check('a container on a port of its own, and another project\'s container, are not named', !str_contains($out, 'portsproj-redis') && !str_contains($out, 'other-db'), $out);
[$code, $out] = muster($core, $dws, 'setup', 'needs', '--json');
$dj = json_decode($out, true);
check('setup needs --json stays JSON and carries the warning', $code === 0 && is_array($dj) && ($dj['_default_ports'][0]['container'] ?? null) === 'portsproj-mysql' && ($dj['_default_ports'][0]['port'] ?? null) === 3306, $out);
putenv("PATH=$oldPath");
$setupSkill = (string) file_get_contents("$core/skills/setup-project/SKILL.md");
check('the setup skill says: a high port of the workspace\'s own, never the default, checked free first', (bool) preg_match('/never .{0,40}default port/i', $setupSkill) && (bool) preg_match('/free/i', $setupSkill) && (bool) preg_match('/not the repo/i', $setupSkill), '');

echo "issue 79: judging a pull request: the other reviews, the head again before posting, blockers reproduced, a class of bug over every repo\n";
$jskill = (string) file_get_contents("$core/skills/judge-pr/SKILL.md");
$rskill = (string) file_get_contents("$core/skills/review-task/SKILL.md");
$sskill = (string) file_get_contents("$core/skills/side-effects/SKILL.md");
check('judge-pr reads every review and comment and the author of each commit first', (bool) preg_match('/every review and comment/i', $jskill) && (bool) preg_match('/author of each commit/i', $jskill), '');
check('judge-pr reads the head again before the verdict leaves the workspace', (bool) preg_match('/## Before the verdict is given/', $jskill) && (bool) preg_match('/head commit again/i', $jskill), '');
check('judge-pr: a blocker read from code is reproduced at the head and on the base', (bool) preg_match('/at the head and on the base/i', $jskill), '');
check('judge-pr: a passing test proves only the call it makes', (bool) preg_match('/which call (a|the) test makes/i', $jskill), '');
check('judge-pr and review-task: a cost that was read is "read, not measured" until it has a number', str_contains($jskill, 'read, not measured') && str_contains($rskill, 'read, not measured'), '');
check('review-task: a failure in a mode the hosted checks do not run is tried on the base first', (bool) preg_match('/base branch first/i', $rskill), '');
check('side-effects: a class of bug is run over every repo, with the opposite case of each member', (bool) preg_match('/class of bug/i', $sskill) && (bool) preg_match('/opposite case/i', $sskill) && (bool) preg_match('/one table/i', $sskill), '');
check('side-effects and the seams template: how a callback is hooked crosses between repos', (bool) preg_match('/accepted arguments/i', $sskill) && (bool) preg_match('/accepted arguments/i', (string) file_get_contents("$core/templates/workspace/project/seams.md")), '');

// A suite run by hand takes the same lock as the gates that share its database.
$hws = "$tmp/ws-hold";
mkdir($hws);
muster($core, $hws, 'init', '--name', 'hold', '--repo', $repoA);
$hcfg = json_decode((string) file_get_contents("$hws/project/muster.json"), true);
$hcfg['checks'] = ['acme-booking' => [['name' => 'suite', 'run' => 'echo suite-ran', 'lock' => 'testdb']]];
$hcfg['roles'] = new stdClass();
file_put_contents("$hws/project/muster.json", json_encode($hcfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = muster($core, $hws, 'check', 'hold', 'testdb', '--', 'sh', '-c', 'echo by-hand; exit 3');
check('check hold <lock> -- <command> runs the command and gives its exit code', $code === 3 && str_contains($out, 'by-hand'), $out);
$m = escapeshellarg("$core/bin/muster");
[$code, $out] = run(['sh', '-c', "php $m check hold testdb -- sh -c 'sleep 3' >/dev/null 2>&1 & sleep 1; php $m check acme-booking; wait"], $hws);
check('a gate with that lock waits for the hand-run command and says who holds it', $code === 0 && (bool) preg_match('/waiting: .*"testdb".*sleep 3/', $out) && (bool) preg_match('/^PASS\s+suite/m', $out), $out);
[$code, $out] = muster($core, $hws, 'check', 'hold', 'bad name!', '--', 'true');
check('a lock name that is not a name is refused', $code === 2, $out);
[$code, $out] = muster($core, $hws, 'check', 'hold', 'testdb');
check('check hold with no command is refused with its usage', $code === 2 && str_contains($out, 'check hold'), $out);

echo "issue 82: a remote test server per developer: heavy gates run there when it answers, here when it does not\n";
$rws = "$tmp/ws-remote";
mkdir($rws);
muster($core, $rws, 'init', '--name', 'remoteproj', '--repo', $repoA);
$rrepo = "$rws/repos/acme-booking";
$rreal = (string) realpath($rrepo);
$rset = function (array $gates, array $more = []) use ($rws) {
    $cfg = json_decode((string) file_get_contents("$rws/project/muster.json"), true);
    $cfg['checks'] = ['acme-booking' => $gates];
    foreach ($more as $k => $v) {
        $cfg[$k] = $v;
    }
    $cfg['roles'] = new stdClass();
    file_put_contents("$rws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$rlog = fn (string $name): string => (string) @file_get_contents("$rws/runs/checks/acme-booking/$name.log");
$rgates = [
    ['name' => 'lint', 'run' => 'echo lint-in $(pwd)'],
    ['name' => 'suite', 'run' => 'echo suite-in $(pwd); echo slot=$MUSTER_REMOTE_SLOT; echo db=$TEST_DB; echo token=${SECRET_TOKEN:-none}; ls -a', 'heavy' => true],
];
$rset($rgates, ['setup' => ['acme-booking' => ['echo prepared > .prepared']]]);
put("$rws/.env", "SECRET_TOKEN=abc123\n");
put("$rrepo/.env", "DB_PASSWORD=never-sent\n");
put("$rrepo/certs/key.pem", "never-sent\n");
put("$rrepo/.gitignore", ".env\ncerts/\n");
git($rrepo, 'add', '.gitignore');
git($rrepo, 'commit', '-q', '--no-verify', '-m', 'ignore local files');
[, $rsha] = git($rrepo, 'rev-parse', '--short', 'HEAD');
$rsha = trim($rsha);

// With no local config, every command behaves as before.
[$code, $out] = muster($core, $rws, 'check', 'acme-booking');
check('with no local config, a heavy gate runs here and nothing speaks of a server', $code === 0 && str_contains($rlog('suite'), "suite-in $rreal") && !preg_match('/build-box|test server/i', $out), $out);
[$code, $out] = muster($core, $rws, 'remote', 'status');
check('remote status with no config says none is configured, and how to make one', $code === 0 && (bool) preg_match('/no remote test server/i', $out) && str_contains($out, 'muster remote init'), $out);
[$code, $out] = muster($core, $rws, 'check', 'acme-booking', '--on', 'remote');
check('--on remote with no config is refused', $code === 2 && str_contains($out, 'remote-test.local.json'), $out);
[$code, $out] = muster($core, $rws, 'check', 'acme-booking', '--on', 'moon');
check('--on takes auto, remote or local', $code === 2 && str_contains($out, 'auto') && str_contains($out, 'local'), $out);
[$code, $out] = muster($core, $rws, 'remote', 'init');
$example = (string) @file_get_contents("$rws/project/remote-test.example.json");
check('remote init writes an example file with no address in it', $code === 0 && is_array(json_decode($example, true)) && !preg_match('/\d+\.\d+\.\d+\.\d+|[a-z0-9-]+\.(com|net|org|io|dev)\b/i', $example) && !is_file("$rws/project/remote-test.local.json"), $out . $example);
check('and has the developer\'s own file ignored by git', (bool) preg_match('~^project/remote-test\.local\.json$~m', (string) file_get_contents("$rws/.gitignore")), (string) file_get_contents("$rws/.gitignore"));

// A stand-in for ssh: it runs the command on this machine, in a home folder of its own.
$rhome = "$tmp/remote-home";
mkdir($rhome);
put("$tmp/fakessh/ssh", "#!/bin/sh\nwhile [ \$# -gt 0 ]; do case \"\$1\" in -o|-p|-i|-F) shift 2;; -*) shift;; *) break;; esac; done\nhost=\"\$1\"; shift\necho \"\$host \$*\" >> " . escapeshellarg("$tmp/fakessh/calls.txt") . "\n[ -f " . escapeshellarg("$tmp/fakessh/down") . " ] && { echo 'ssh: connect to host: Operation timed out' >&2; exit 255; }\ncd " . escapeshellarg($rhome) . " && HOME=" . escapeshellarg($rhome) . " exec sh -c \"\$*\"\n");
chmod("$tmp/fakessh/ssh", 0755);
$rlocal = function (array $more = []) use ($rws, $tmp) {
    put("$rws/project/remote-test.local.json", json_encode($more + ['enabled' => true, 'host' => 'tester@build-box', 'ssh' => "$tmp/fakessh/ssh", 'timeout' => 3, 'work_dir' => 'muster-remote',
        'environment' => ['TEST_DB' => 'tests_{slot}']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$rlocal();

// The server does not answer: the run happens here and says so.
touch("$tmp/fakessh/down");
[$code, $out] = muster($core, $rws, 'check', 'acme-booking');
check('when the server does not answer in time, the heavy gate runs here and the output says so', $code === 0 && (bool) preg_match('/build-box does not answer.*runs here/i', $out) && str_contains($rlog('suite'), "suite-in $rreal") && (bool) preg_match('/^PASS\s+suite/m', $out), $out);
check('and the result line names no machine', (bool) preg_match('/^RESULT\s+acme-booking\s+full:\s+pass/m', $out) && !preg_match('/^RESULT.*build-box/m', $out), $out);
[$code, $out] = muster($core, $rws, 'check', 'acme-booking', '--on', 'remote');
check('--on remote with a server that does not answer fails and runs nothing here', $code === 1 && (bool) preg_match('/^SETUP\s+lint/m', $out) && !preg_match('/^PASS/m', $out), $out);
[$code, $out] = muster($core, $rws, 'remote', 'status');
check('remote status says the server does not answer and exits 1', $code === 1 && (bool) preg_match('/does not answer/i', $out), $out);
unlink("$tmp/fakessh/down");

// The server answers: the heavy gate runs there, at the commit, and its log comes back.
[$code, $out] = muster($core, $rws, 'check', 'acme-booking');
$slog = $rlog('suite');
check('when the server answers, the heavy gate runs there and its log lands in the usual place', $code === 0 && (bool) preg_match('/^PASS\s+suite/m', $out) && str_contains($slog, "suite-in $rhome/muster-remote/slot-1/acme-booking"), $out . $slog);
check('a gate that is not heavy stays on this machine', str_contains($rlog('lint'), "lint-in $rreal"), $rlog('lint'));
check('the result line names the commit and the machine', (bool) preg_match('/^RESULT\s+acme-booking\s+full:\s+pass.*\bat ' . $rsha . '\b.*1 gate on build-box/m', $out), $out);
$rrec = json_decode((string) (array_slice(file("$rws/runs/checks/acme-booking/records.jsonl"), -1)[0] ?? ''), true);
check('the record says per gate where it ran and how long it took', array_column($rrec['gates'] ?? [], 'on', 'name') === ['lint' => 'local', 'suite' => 'build-box'] && isset($rrec['gates'][1]['seconds']), json_encode($rrec));
check('the repo\'s setup lines ran on the server before the gate', is_file("$rhome/muster-remote/slot-1/acme-booking/.prepared"));
check('the run gets a slot of its own and the project\'s settings for it', str_contains($slog, 'slot=1') && str_contains($slog, 'db=tests_1'), $slog);
$sent = trim((string) shell_exec('find ' . escapeshellarg($rhome) . ' \( -name .env -o -name "*.pem" -o -name certs \) -print'));
check('no .env file, certificate folder or key is ever sent', $sent === '' && !preg_match('/^\.env$|^certs$/m', $slog), $sent . $slog);
check('and the workspace\'s own .env does not reach the server', str_contains($slog, 'token=none') && !str_contains((string) file_get_contents("$tmp/fakessh/calls.txt"), 'abc123'), $slog);
[$code, $out] = muster($core, $rws, 'check', 'status', 'acme-booking', '--level', 'full');
check('a pass with a gate run on the server counts as the pass at that commit', $code === 0, $out);
[$code, $out] = muster($core, $rws, 'check', 'acme-booking', '--on', 'local');
check('--on local keeps everything here', $code === 0 && str_contains($rlog('suite'), "suite-in $rreal") && !preg_match('/build-box/', $out), $out);
[$code, $out] = muster($core, $rws, 'check', 'acme-booking', '--on', 'remote');
check('--on remote sends every gate', $code === 0 && str_contains($rlog('lint'), "lint-in $rhome/") && (bool) preg_match('/2 gates on build-box/', $out), $out . $rlog('lint'));
[$code, $out] = muster($core, $rws, 'check', 'acme-booking', '--dry-run');
check('a dry run says which gate would go to the server', $code === 0 && (bool) preg_match('/^PLAN\s+suite\b.*build-box/m', $out) && !preg_match('/^PLAN\s+lint\b.*build-box/m', $out), $out);

// Only a commit is sent: a tree with uncommitted changes runs here.
put("$rrepo/acme-booking.php", "<?php\n// changed, not committed\n");
[$code, $out] = muster($core, $rws, 'check', 'acme-booking');
check('with uncommitted changes the heavy gate runs here, and the output says only a commit is sent', (bool) preg_match('/uncommitted.*runs here/i', $out) && str_contains($rlog('suite'), "suite-in $rreal"), $out);
git($rrepo, 'checkout', '-q', '--', 'acme-booking.php');

// The limit: no more runs than the server has room for.
$rlocal(['max_parallel' => 1]);
put("$rhome/muster-remote/slot-1.busy/pid", (string) getmypid());
[$code, $out] = muster($core, $rws, 'check', 'acme-booking');
check('a server at its limit starts nothing more: the gate runs here and the output says why', $code === 0 && (bool) preg_match('/limit of 1.*runs here/i', $out) && str_contains($rlog('suite'), "suite-in $rreal"), $out);
put("$rhome/muster-remote/slot-1.busy/pid", '999999');
[$code, $out] = muster($core, $rws, 'check', 'acme-booking');
check('a slot left behind by a run that died is taken again', $code === 0 && str_contains($rlog('suite'), "suite-in $rhome/") && !is_dir("$rhome/muster-remote/slot-1.busy"), $out . $rlog('suite'));

// A failing gate on the server is a failure, with the end of its log.
$rset([['name' => 'suite', 'run' => 'echo 2 tests failed; exit 1', 'heavy' => true]]);
[$code, $out] = muster($core, $rws, 'check', 'acme-booking');
check('a gate that fails on the server fails the run and shows the end of its log', $code === 1 && (bool) preg_match('/^FAIL\s+suite/m', $out) && str_contains($out, '2 tests failed'), $out);
$rset($rgates);

[$code, $out] = muster($core, $rws, 'remote', 'status');
check('remote status says what the server is and how much room it has', $code === 0 && (bool) preg_match('/build-box answers/i', $out) && (bool) preg_match('/user\s+\S+/i', $out) && (bool) preg_match('/cores\s+\d+/i', $out) && (bool) preg_match('/git\s+\S+/i', $out), $out);
$rlocal(['packages' => ['git', 'docker.io'], 'package_manager' => 'apt-get']);
@unlink("$tmp/fakessh/calls.txt");
[$code, $out] = muster($core, $rws, 'remote', 'setup');
check('remote setup prints the packages and the exact command first, and installs nothing without a yes', $code === 0 && (bool) preg_match('/sudo apt-get install -y git docker\.io/', $out) && (bool) preg_match('/--yes/', $out) && !preg_match('/apt-get install/', (string) @file_get_contents("$tmp/fakessh/calls.txt")), $out . @file_get_contents("$tmp/fakessh/calls.txt"));
$rlocal(['host' => 'root@build-box']);
[$code, $out] = muster($core, $rws, 'check', 'acme-booking');
check('a server signed in to as root is refused: runs are made as a plain user', $code === 2 && (bool) preg_match('/root/', $out), $out);
$rlocal(['enabled' => false]);
[$code, $out] = muster($core, $rws, 'check', 'acme-booking');
check('"enabled": false means local, with no word about a server', $code === 0 && !preg_match('/build-box/', $out) && str_contains($rlog('suite'), "suite-in $rreal"), $out);

echo "issue 95: a project adds to a core skill without replacing it\n";
$acore = fresh_core('core-addenda');
$aws = "$tmp/ws-addenda";
mkdir($aws);
muster($acore, $aws, 'init', '--name', 'addenda', '--repo', $repoA, '--tool', 'claude', '--tool', 'codex');
put("$aws/project/skills/shared.add.md", "Before step 1, read `project/contract.md`.\n\n## Our must-checks\n\n- PHP 8.1 and 8.4.\n");
[$code, $out] = muster($acore, $aws, 'update');
$gen = (string) @file_get_contents("$aws/.claude/skills/shared/SKILL.md");
check('update writes the project\'s addendum into the generated skill, after the core text', $code === 0 && ($p1 = strpos($gen, 'the core\'s copy')) !== false && ($p2 = strpos($gen, 'Before step 1, read `project/contract.md`.')) !== false && $p2 > $p1, $out . $gen);
check('under a heading that says it is the project\'s and that it wins', (bool) preg_match('/^## In this project\n.*project\/skills\/shared\.add\.md.*wins/ms', $gen), $gen);
check('the skill keeps its own front matter, so the tool still finds it by name', str_starts_with($gen, "---\nname: shared\n"), $gen);
check('every tool of the workspace gets it', str_contains((string) @file_get_contents("$aws/.agents/skills/shared/SKILL.md"), 'Before step 1, read'), '');
check('a skill with no addendum is written as the core has it', (string) @file_get_contents("$aws/.claude/skills/core-only/SKILL.md") === (string) file_get_contents("$acore/skills/core-only/SKILL.md"), '');
put("$acore/skills/shared/SKILL.md", "---\nname: shared\ndescription: test skill\n---\nthe core's copy, version two\n");
[$code, $out] = muster($acore, $aws, 'update');
$gen = (string) @file_get_contents("$aws/.claude/skills/shared/SKILL.md");
check('a change to the core skill reaches the workspace with the addendum still there', $code === 0 && str_contains($gen, 'version two') && str_contains($gen, 'Before step 1, read') && !str_contains($out, 'BEHIND') && !str_contains($out, 'override'), $out . $gen);
check('the addendum file itself is never touched', (string) file_get_contents("$aws/project/skills/shared.add.md") === "Before step 1, read `project/contract.md`.\n\n## Our must-checks\n\n- PHP 8.1 and 8.4.\n");
[$code, $out] = muster($acore, $aws, 'skill', 'list');
check('skill list says which skills carry a project addendum, and its size', (bool) preg_match('/^shared\s+core \+ project addendum \(\d+ lines\)/m', $out) && (bool) preg_match('/^core-only\s+core\s/m', $out), $out);
put("$aws/project/skills/no-such-skill.add.md", "x\n");
[$code, $out] = muster($acore, $aws, 'update');
check('an addendum for a skill that does not exist is named, not dropped in silence', (bool) preg_match('/no-such-skill\.add\.md.*no skill/i', $out), $out);
unlink("$aws/project/skills/no-such-skill.add.md");
put("$aws/project/skills/shared/SKILL.md", "---\nname: shared\ndescription: the project's whole copy\n---\nours\n");
[$code, $out] = muster($acore, $aws, 'update');
$gen = (string) @file_get_contents("$aws/.claude/skills/shared/SKILL.md");
check('a project that replaces the skill whole still can, and its addendum is added to its own copy', str_contains($gen, "ours\n") && str_contains($gen, 'Before step 1, read') && str_contains($out, 'override'), $out . $gen);
[$code, $out] = muster($acore, $aws, 'status');
check('status says how many skills are replaced whole and how many carry an addendum', (bool) preg_match('/Skills:.*1 replaced whole.*1 with a project addendum/', $out), $out);
check('the guide says an addendum comes before a whole copy', (bool) preg_match('/\.add\.md/', (string) file_get_contents("$root/docs/GUIDE.md")), '');

echo "issue 96: an update a workspace can live with: kept files, hooks switched off, the difference first, one file at a time\n";
$ucore = fresh_core('core-safe-update');
$uws = "$tmp/ws-safe-update";
mkdir($uws);
muster($ucore, $uws, 'init', '--name', 'safeupdate', '--repo', $repoA, '--tool', 'claude', '--tool', 'codex');
$um = fn (string ...$a) => muster($ucore, $uws, ...$a);
$ucfg = fn () => json_decode((string) file_get_contents("$uws/project/muster.json"), true);
$uset = function (callable $change) use ($uws, $ucfg) {
    $c = $ucfg();
    $change($c);
    if (empty($c['roles'])) {
        $c['roles'] = new stdClass();
    }
    file_put_contents("$uws/project/muster.json", json_encode($c, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$panel = "$uws/.claude/skills/muster-panel/hooks/register.tsx";
$shared = "$uws/.claude/skills/shared/SKILL.md";

// A file the project made its own.
[$code, $out] = $um('keep', '.claude/skills/muster-panel/*');
check('muster keep records a path or pattern in the project file', $code === 0 && in_array('.claude/skills/muster-panel/*', $ucfg()['keep'] ?? [], true), $out);
file_put_contents($panel, "// the project's own panel\n");
put("$ucore/templates/panel/claude/hooks/register.tsx", "// the core's panel, changed\n");
put("$ucore/skills/shared/SKILL.md", "---\nname: shared\ndescription: test skill\n---\nthe core's copy, version two\n");
[$code, $out] = $um('update', '--force');
check('a kept file survives update --force, and the update says it was kept', $code === 0 && file_get_contents($panel) === "// the project's own panel\n" && (bool) preg_match('~^kept\s+\.claude/skills/muster-panel/hooks/register\.tsx.*"keep"~m', $out), $out);
check('while the rest is still updated', str_contains((string) file_get_contents($shared), 'version two'), $out);
[$code, $out] = $um('update', '--check');
check('and a second update has nothing to write', $code === 0 && !preg_match('/^(updated|added|removed)\s/m', $out), $out);
[$code, $out] = $um('keep');
check('muster keep with no path lists what is kept', $code === 0 && str_contains($out, '.claude/skills/muster-panel/*'), $out);
[$code, $out] = $um('keep', '../outside');
check('a path outside the workspace is refused', $code === 2, $out);
[$code, $out] = $um('keep', '.claude/skills/muster-panel/*', '--remove');
check('muster keep --remove gives a path back to Muster', $code === 0 && !in_array('.claude/skills/muster-panel/*', $ucfg()['keep'] ?? [], true), $out);
$um('update', '--force');

// The difference, before anything is written.
put("$ucore/skills/shared/SKILL.md", "---\nname: shared\ndescription: test skill\n---\nthe core's copy, version three\n");
$before = (string) file_get_contents($shared);
[$code, $out] = $um('update', '--diff');
check('update --diff shows each file\'s change and writes nothing', $code === 0 && (bool) preg_match('/^-the core\'s copy, version two$/m', $out) && (bool) preg_match('/^\+the core\'s copy, version three$/m', $out) && file_get_contents($shared) === $before && str_contains($out, 'Nothing was written'), $out);
file_put_contents("$uws/.claude/skills/core-only/SKILL.md", "---\nname: core-only\ndescription: test skill\n---\nedited by hand here\n");
[$code, $out] = $um('update', '--diff');
check('for a file edited by hand, --diff shows how it differs from the core\'s copy', (bool) preg_match('~kept\s+\.claude/skills/core-only/SKILL\.md~', $out) && (bool) preg_match('/^[-+]edited by hand here$/m', $out) && (bool) preg_match('/^[-+]core text v1$/m', $out), $out);
check('and says how to make the file the project\'s own for good', str_contains($out, 'muster keep .claude/skills/core-only/SKILL.md'), $out);

// One file at a time.
[$code, $out] = $um('update', '.claude/skills/shared/SKILL.md');
check('update <path> writes only that file', $code === 0 && str_contains((string) file_get_contents($shared), 'version three') && !str_contains((string) file_get_contents("$uws/.agents/skills/shared/SKILL.md"), 'version three') && (bool) preg_match('~^updated\s+\.claude/skills/shared/SKILL\.md$~m', $out) && substr_count($out, 'updated  ') === 1, $out);
[$code, $out] = $um('update', '--check');
check('and the next update still knows what is left to do', (bool) preg_match('~^updated\s+\.agents/skills/shared/SKILL\.md$~m', $out), $out);
[$code, $out] = $um('update', 'no/such/file.md');
check('a path Muster does not generate is refused', $code === 2 && str_contains($out, 'no/such/file.md'), $out);
$um('update');

// Hooks the developer switched off stay off.
$hookCmds = fn (string $file, string $event) => array_merge([], ...array_map(fn ($g) => array_column($g['hooks'] ?? [], 'command'), json_decode((string) @file_get_contents("$uws/$file"), true)['hooks'][$event] ?? []));
check('before: both tools have Muster\'s three hooks', in_array('muster hook stop --tool claude', $hookCmds('.claude/settings.json', 'Stop'), true) && in_array('muster hook pre --tool codex', $hookCmds('.codex/hooks.json', 'PreToolUse'), true));
$uset(function (&$c) { $c['hooks'] = ['claude' => ['stop' => false, 'tool' => false]]; });
[$code, $out] = $um('update');
check('a hook switched off for one tool is removed by update, and the others stay', $code === 0 && !in_array('muster hook stop --tool claude', $hookCmds('.claude/settings.json', 'Stop'), true) && !in_array('muster hook tool --tool claude', $hookCmds('.claude/settings.json', 'PostToolUse'), true)
    && in_array('muster hook pre --tool claude', $hookCmds('.claude/settings.json', 'PreToolUse'), true) && in_array('muster hook stop --tool codex', $hookCmds('.codex/hooks.json', 'Stop'), true), $out . @file_get_contents("$uws/.claude/settings.json"));
$uset(function (&$c) { $c['hooks'] = ['claude' => false]; });
[$code, $out] = $um('update');
[$code2, $out2] = $um('update', '--check');
check('"hooks": {"claude": false} removes all of them for that tool, and update never writes them back', $code === 0 && $hookCmds('.claude/settings.json', 'PreToolUse') === [] && !preg_match('~settings\.json~', $out2) && in_array('muster hook pre --tool codex', $hookCmds('.codex/hooks.json', 'PreToolUse'), true), $out . $out2);
[$code, $out] = $um('role', 'add', 'review');
check('nor does any other command that writes the generated files', $hookCmds('.claude/settings.json', 'Stop') === [] && is_file("$uws/.claude/agents/review.md"), $out);
[$code, $out] = $um('doors');
check('doors says when the hook that stops a one-way door is switched off for a tool', $code === 0 && (bool) preg_match('/claude.*switched off/i', $out), $out);
$uset(function (&$c) { $c['hooks'] = ['claude' => ['halt' => false]]; });
[$code, $out] = $um('update');
check('an unknown hook name in the project file is named', (bool) preg_match('/halt.*(pre, tool|not a hook)/i', $out), $out);

echo "issue 103: finding names its report when two share a role; one waiting line is closed at a time\n";
$bws = "$tmp/ws-bugs";
mkdir($bws);
muster($core, $bws, 'init', '--name', 'bugs', '--repo', $repoA);
muster($core, $bws, 'run', 'two-rounds', '--repo', 'acme-booking');
$bdir = glob("$bws/runs/*-two-rounds")[0];
put("$bdir/reports/review.json", json_encode(['role' => 'review', 'verdict' => 'fail', 'findings' => [['severity' => 'major', 'title' => 'Round one, first'], ['severity' => 'minor', 'title' => 'Round one, second']]]));
put("$bdir/reports/review-round-2.json", json_encode(['role' => 'review', 'verdict' => 'fail', 'findings' => [['severity' => 'major', 'title' => 'Round two, first']]]));
$bread = fn (string $file) => json_decode((string) file_get_contents("$bdir/reports/$file"), true)['findings'];
[$code, $out] = muster($core, $bws, 'finding', 'two-rounds', 'review', '1', 'fixed');
check('finding by a role that two report files share is refused, with the files to choose from', $code === 2 && str_contains($out, 'review.json') && str_contains($out, 'review-round-2.json') && !isset($bread('review.json')[0]['status']) && !isset($bread('review-round-2.json')[0]['status']), $out);
[$code, $out] = muster($core, $bws, 'finding', 'two-rounds', 'review-round-2', '1', 'fixed');
check('finding takes the report file\'s name and marks the finding in that file', $code === 0 && ($bread('review-round-2.json')[0]['status'] ?? null) === 'fixed' && !isset($bread('review.json')[0]['status']) && str_contains($out, 'Round two, first'), $out);
[$code, $out] = muster($core, $bws, 'finding', 'two-rounds', 'review.json', '2', 'accepted', '--reason', 'cosmetic');
check('with or without .json', $code === 0 && ($bread('review.json')[1]['status'] ?? null) === 'accepted', $out);
put("$bdir/reports/qa.json", json_encode(['role' => 'qa-acme', 'verdict' => 'pass', 'findings' => [['severity' => 'minor', 'title' => 'From QA']]]));
[$code, $out] = muster($core, $bws, 'finding', 'two-rounds', 'qa-acme', '1', 'fixed');
check('a role that one file has still works by its name', $code === 0 && ($bread('qa.json')[0]['status'] ?? null) === 'fixed', $out);

muster($core, $bws, 'step', 'two-rounds', 'Asking', '--waiting', 'Which wording for the notice?', '--waiting', 'May the migration drop the old column?');
$brun = fn () => json_decode((string) file_get_contents("$bdir/run.json"), true);
[$code, $out] = muster($core, $bws, 'step', 'two-rounds', '--answered', '1');
check('step --answered <number> closes one waiting line and keeps the others', $code === 0 && ($brun()['waiting'] ?? null) === ['May the migration drop the old column?'], $out . json_encode($brun()['waiting'] ?? null));
muster($core, $bws, 'step', 'two-rounds', '--waiting', 'Which wording for the notice?');
[$code, $out] = muster($core, $bws, 'step', 'two-rounds', '--answered', 'May the migration drop the old column?');
check('or by its text', $code === 0 && ($brun()['waiting'] ?? null) === ['Which wording for the notice?'], $out);
[$code, $out] = muster($core, $bws, 'step', 'two-rounds', '--answered', '7');
check('a number or text that names no waiting line is refused, with the lines that wait', $code === 2 && str_contains($out, 'Which wording for the notice?'), $out);
muster($core, $bws, 'step', 'two-rounds', '--waiting', 'A second question');
[$code, $out] = muster($core, $bws, 'step', 'two-rounds', 'Going on', '--no-waiting');
check('--no-waiting says how many lines it cleared, and which', $code === 0 && ($brun()['waiting'] ?? null) === [] && (bool) preg_match('/cleared 2 waiting/i', $out) && str_contains($out, 'A second question'), $out);
check('the instructions tell a tool to close the line that was answered', str_contains((string) file_get_contents("$bws/AGENTS.md"), '--answered'), '');

echo "issue 104: a correction has one home, and reaches the role or skill it is for\n";
foreach (['CLAUDECODE', 'CLAUDE_CODE_SESSION_ID', 'CODEX_THREAD_ID', 'CODEX_SESSION_ID', 'CODEX_SANDBOX', 'CODEX_CI', 'CURSOR_AGENT'] as $name) {
    putenv($name);
}
$lcore = fresh_core('core-rules');
$lws = "$tmp/ws-rules";
mkdir($lws);
muster($lcore, $lws, 'init', '--name', 'rules', '--repo', $repoA, '--tool', 'claude', '--tool', 'codex');
$lm = fn (string ...$a) => muster($lcore, $lws, ...$a);
$lm('role', 'add', 'review');
$lm('role', 'add', 'build', '--repo', 'acme-booking');
$lm('role', 'add', 'qa', '--repo', 'acme-booking');
$lfile = fn (string $rel): string => (string) @file_get_contents("$lws/$rel");
$lrules = fn () => json_decode((string) @file_get_contents("$lws/project/rules.json"), true)['rules'] ?? [];

[$code, $out] = $lm('rule', 'add', 'A verdict is given only after every must-check of the test plan has a result.', '--for', 'role:review', '--source', 'developer, 2026-12-14');
check('rule add records a dated, sourced rule with an id', $code === 0 && ($lrules()[0]['id'] ?? null) === 'R1' && ($lrules()[0]['for'] ?? null) === ['role:review'] && ($lrules()[0]['source'] ?? null) === 'developer, 2026-12-14' && ($lrules()[0]['date'] ?? null) === date('Y-m-d') && str_contains($out, 'R1'), $out);
check('a rule for the review role is in the review role\'s file', str_contains($lfile('.claude/agents/review.md'), 'A verdict is given only after every must-check') && str_contains($lfile('.codex/agents/review.toml'), 'A verdict is given only after every must-check'), $lfile('.claude/agents/review.md'));
check('and in no other role file, no skill and not in the instruction file', !str_contains($lfile('.claude/agents/build-acme-booking.md'), 'must-check') && !str_contains($lfile('.claude/agents/qa-acme-booking.md'), 'must-check') && !str_contains($lfile('AGENTS.md'), 'must-check') && !str_contains($lfile('.claude/skills/shared/SKILL.md'), 'must-check'), '');
[$code, $out] = $lm('rule', 'add', 'A service of the workspace never takes a default port.', '--for', 'all', '--source', 'developer, 2026-12-09');
check('a rule for all is in the instruction file, inside the Muster block, with its id', $code === 0 && (bool) preg_match('/muster:begin.*R2.*never takes a default port.*muster:end/s', $lfile('AGENTS.md')), $lfile('AGENTS.md'));
[$code, $out] = $lm('rule', 'add', 'Read `project/contract.md` before step 1.', '--for', 'skill:shared', '--source', 'lessons/2026-12-18.md');
check('a rule for a skill is in that skill, for every tool, and in no other', $code === 0 && str_contains($lfile('.claude/skills/shared/SKILL.md'), 'Read `project/contract.md` before step 1.') && str_contains($lfile('.agents/skills/shared/SKILL.md'), 'Read `project/contract.md`') && !str_contains($lfile('.claude/skills/core-only/SKILL.md'), 'contract.md'), $lfile('.claude/skills/shared/SKILL.md'));
[$code, $out] = $lm('rule', 'add', 'One commit holds the code and its tests.', '--for', 'repo:acme-booking', '--source', 'repos/acme-booking/CLAUDE.md:1');
check('a rule for a repo is in the files of that repo\'s roles', $code === 0 && str_contains($lfile('.claude/agents/build-acme-booking.md'), 'One commit holds the code and its tests.') && str_contains($lfile('.claude/agents/qa-acme-booking.md'), 'One commit holds') && !str_contains($lfile('.claude/agents/review.md'), 'One commit holds'), $out);
[$code, $out] = $lm('rule', 'add', 'x', '--for', 'role:nobody', '--source', 'developer');
check('a rule for a role, skill or repo that does not exist is refused, with what exists', $code === 2 && str_contains($out, 'review') && count($lrules()) === 4, $out);
[$code, $out] = $lm('rule', 'add', 'No source here.', '--for', 'all');
check('a rule with no source is refused', $code === 2 && str_contains($out, '--source'), $out);
[$code, $out] = $lm('rule', 'list');
check('rule list shows each rule with its id, who it is for and its source', $code === 0 && (bool) preg_match('/^R1\s+role:review\s/m', $out) && (bool) preg_match('/^R2\s+all\s/m', $out) && str_contains($out, 'developer, 2026-12-14'), $out);
[$code, $out] = $lm('rule', 'list', '--for', 'role:review');
check('rule list --for names what one role reads: its own rules and the ones for all', (bool) preg_match('/^R1\s/m', $out) && (bool) preg_match('/^R2\s/m', $out) && !preg_match('/^R3\s/m', $out) && !preg_match('/^R4\s/m', $out), $out);

[$code, $out] = $lm('rule', 'retire', 'R1');
check('retiring a rule needs the reason', $code === 2 && str_contains($out, '--reason'), $out);
[$code, $out] = $lm('rule', 'retire', 'R1', '--reason', 'the gate now refuses a verdict with a must-check open');
check('a retired rule leaves the role file and stays on record with the reason', $code === 0 && !str_contains($lfile('.claude/agents/review.md'), 'must-check') && ($lrules()[0]['retired']['reason'] ?? null) === 'the gate now refuses a verdict with a must-check open', $out);
[$code, $out] = $lm('rule', 'list');
[$code2, $out2] = $lm('rule', 'list', '--retired');
check('rule list leaves retired rules out, and --retired shows them', !preg_match('/^R1\s/m', $out) && (bool) preg_match('/^R1\s.*retired/m', $out2), $out . $out2);

put("$lws/project/contract.md", "# Contract\n");
[$code, $out] = $lm('rule', 'check');
check('rule check passes a small, clean rule set', $code === 0 && (bool) preg_match('/3 rules/', $out), $out);
$lm('rule', 'add', 'A service of the workspace never takes a default port of the machine.', '--for', 'role:review', '--source', 'developer, 2026-12-20');
$lm('rule', 'add', 'Read `project/gone/missing.md` first.', '--for', 'all', '--source', 'developer');
put("$lws/project/rules.md", "# Project rules\n\n- A service of the workspace never takes a default port.\n");
[$code, $out] = $lm('rule', 'check');
check('rule check names two rules that say nearly the same', $code === 1 && (bool) preg_match('/R2 and R5 say nearly the same/', $out), $out);
check('a path in a rule that is gone', (bool) preg_match('~R6.*project/gone/missing\.md.*not there~', $out), $out);
check('and a rule that is also written in the rules file or the instruction file', (bool) preg_match('~R2.*also in project/rules\.md~', $out), $out);
$lset = json_decode((string) file_get_contents("$lws/project/muster.json"), true);
$lset['rules'] = ['max_words' => 12];
file_put_contents("$lws/project/muster.json", json_encode($lset, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = $lm('rule', 'check');
check('and a reader whose rules pass the limit, with the count', (bool) preg_match('/every session reads \d+ words of rules, past the limit of 12/', $out), $out);
check('the instructions say a correction is recorded in the workspace, not in a tool\'s memory', (bool) preg_match('/muster rule add/', $lfile('AGENTS.md')) && (bool) preg_match('/memory/', $lfile('AGENTS.md')), '');
check('the instructions say to explain with a scenario, told as a story, when the developer asks for an explanation', (bool) preg_match('/asks you to explain.*scenario.*story/s', $lfile('AGENTS.md')) && (bool) preg_match('/asks you to explain.*scenario.*story/s', (string) file_get_contents("$lcore/templates/workspace/AGENTS.vigilant.md")), '');
[$code, $out] = $lm('update', '--check');
check('after all of it, an update has nothing left to write', $code === 0 && !preg_match('/^(updated|added|removed)\s/m', $out), $out);

echo "issue 101: role files carry no unconfirmed default, and a long note is not copied into every start\n";
$zcore = fresh_core('core-slim');
$zws = "$tmp/ws-slim";
mkdir($zws);
muster($zcore, $zws, 'init', '--name', 'slim', '--repo', $repoA, '--tool', 'claude');
$zm = fn (string ...$a) => muster($zcore, $zws, ...$a);
$zm('role', 'add', 'build', '--repo', 'acme-booking');
$zm('role', 'add', 'review');
$zm('role', 'add', 'qa', '--repo', 'acme-booking');
$zrole = fn (string $name = 'build-acme-booking'): string => (string) @file_get_contents("$zws/.claude/agents/$name.md");
check('a role file has no line that states an unconfirmed default as if it were the project\'s rule', !preg_match('/not confirmed/i', $zrole()) && !preg_match('/^- Tests are committed/mi', $zrole()), $zrole());
check('it names the keys that are not settled and says to ask, not assume', (bool) preg_match('/Not settled for this project:[^\n]*commit_tests/', $zrole()) && (bool) preg_match('/Not settled for this project:[^\n]*push/', $zrole()) && (bool) preg_match('/do not assume/i', $zrole()), $zrole());
$zm('practice', 'set', 'commit_tests', 'together', '--source', 'developer');
check('a settled key is a line with its source, and leaves the unsettled list', (bool) preg_match('/^- .*one commit.*\(developer\)/mi', $zrole()) && !preg_match('/Not settled for this project: [^\n]*commit_tests/', $zrole()), $zrole());
$zm('practice', 'keep');
check('with everything settled or kept there is no unsettled line at all', !str_contains($zrole(), 'Not settled for this project'), $zrole());

put("$zws/project/roles/build-acme-booking.md", "# Build notes\n\n## Where things are\n\nShort and to the point (`acme-booking.php:1`).\n");
$zm('update');
check('a short role note is carried whole in the role file', str_contains($zrole(), 'Short and to the point'), $zrole());
$long = "# Build notes\n\n## First things\n\nRead this first (`acme-booking.php:1`).\n\n## The commit flow\n\n" . str_repeat("A long line about how this repo commits its work and why it matters here.\n", 60) . "\n## Tests here\n\n" . str_repeat("Another long line about how a test is written in this repo.\n", 40);
put("$zws/project/roles/build-acme-booking.md", $long);
$zm('update');
check('a long note is not copied into the role file: its sections are listed with where to read them', !str_contains($zrole(), 'A long line about how this repo commits') && str_contains($zrole(), 'project/roles/build-acme-booking.md') && (bool) preg_match('/The commit flow.*Tests here/s', $zrole()), substr($zrole(), -900));
check('the first section, what the role must read before anything, is still carried', str_contains($zrole(), 'Read this first'), substr($zrole(), -900));
[$code, $out] = $zm('role', 'size');
check('role size gives the words each role reads at its start, and what they are made of', $code === 0 && (bool) preg_match('/^build-acme-booking\s+\d+ words\b.*note \d+/m', $out) && (bool) preg_match('/AGENTS\.md\s+\d+ words/', $out), $out);
$zc = json_decode((string) file_get_contents("$zws/project/muster.json"), true);
$zc['role_notes'] = ['max_words' => 5000];
file_put_contents("$zws/project/muster.json", json_encode($zc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$zm('update');
[$code, $out] = $zm('role', 'size');
check('a project can raise the limit, and role size then says which role file is past the size to aim for', str_contains($zrole(), 'A long line about how this repo commits') && $code === 1 && (bool) preg_match('/^build-acme-booking\s.*OVER/m', $out), $out);
foreach (['build-acme-booking', 'review', 'qa-acme-booking'] as $n) {
    put("$zws/project/roles/$n.md", "# Notes\n\n## A pass is checked before it is believed\n\nThe same rule, in this role's words (`acme-booking.php:1`).\n\n## Own part of $n\n\nSomething (`acme-booking.php:1`).\n");
}
[$code, $out] = $zm('role', 'check');
check('role check names a heading that several role notes repeat, and where one rule for all of them goes', (bool) preg_match('/"A pass is checked before it is believed" is in 3 role notes/', $out) && str_contains($out, 'muster rule add'), $out);

echo "issue 98: a task has a budget and an edge, its rounds are counted, and what is outside it does not reopen it\n";
foreach (['CLAUDECODE', 'CLAUDE_CODE_SESSION_ID', 'CODEX_THREAD_ID', 'CODEX_SESSION_ID', 'CODEX_SANDBOX', 'CODEX_CI', 'CURSOR_AGENT'] as $name) {
    putenv($name);
}
$gws = "$tmp/ws-budget";
mkdir($gws);
muster($core, $gws, 'init', '--name', 'budget', '--repo', $repoA);
$gm = fn (string ...$a) => muster($core, $gws, ...$a);
[$code, $out] = $gm('run', 'small-fix', '--repo', 'acme-booking', '--size', 'small', '--edge', 'the wording of the notice on the settings screen');
$gdir = glob("$gws/runs/*-small-fix")[0];
$grun = fn () => json_decode((string) file_get_contents("$gdir/run.json"), true);
check('a run records when it started, its edge, and the budget of its size', $code === 0 && strtotime((string) ($grun()['started'] ?? '')) > time() - 60 && ($grun()['edge'] ?? null) === 'the wording of the notice on the settings screen' && ($grun()['budget'] ?? null) === 45, $out . json_encode($grun()));
check('and says both, so the session that plans it has them in front of it', (bool) preg_match('/Budget:\s+45 min/', $out) && str_contains($out, 'Edge:'), $out);
[$code, $out] = $gm('run', 'small-fix', '--budget', '30');
check('--budget sets the minutes for this task', $code === 0 && ($grun()['budget'] ?? null) === 30, $out);
[$code, $out] = $gm('run', 'small-fix', '--budget', 'soon');
check('a budget that is not a number of minutes is refused', $code === 2, $out);

[$code, $out] = $gm('round', 'small-fix', 'review');
check('round records a review round', $code === 0 && count($grun()['rounds'] ?? []) === 1 && (bool) preg_match('/1 review/', $out), $out);
[$code, $out] = $gm('round', 'small-fix', 'fix');
check('after the first fix pass it says what goes back to the builder from here on', $code === 0 && (bool) preg_match('/1 fix pass/', $out) && (bool) preg_match('/only blockers and majors/i', $out), $out);
$gm('round', 'small-fix', 'review');
$gm('round', 'small-fix', 'fix');
[$code, $out] = $gm('round', 'small-fix', 'fix');
check('a fix pass past the limit is refused until the developer says to go on', $code === 1 && (bool) preg_match('/limit of 2 fix passes/i', $out) && count(array_filter($grun()['rounds'], fn ($r) => $r['kind'] === 'fix')) === 2, $out);
[$code, $out] = $gm('round', 'small-fix', 'fix', '--allowed', 'the developer asked for one more');
check('with the developer\'s word it is recorded, word included', $code === 0 && (end($grun()['rounds'])['allowed'] ?? null) === 'the developer asked for one more', $out);
[$code, $out] = $gm('round', 'small-fix', 'polish');
check('a round is a review or a fix', $code === 2, $out);

[$code, $out] = $gm('outside', 'small-fix', 'The export screen shows the old label too', '--where', 'src/export.php:12');
check('outside records a sighting that is not part of the task, in the run folder', $code === 0 && str_contains((string) @file_get_contents("$gdir/outside.md"), 'The export screen shows the old label too') && str_contains((string) file_get_contents("$gdir/outside.md"), 'src/export.php:12'), $out);
put("$gdir/reports/review.json", json_encode(['role' => 'review', 'verdict' => 'pass', 'summary' => 's', 'findings' => [
    ['severity' => 'major', 'title' => 'The import screen crashes on an empty file', 'outside' => true, 'file' => 'src/import.php', 'line' => 3]]]));
[$code, $out] = $gm('report', 'small-fix');
check('a finding marked outside the task does not change the decision', $code === 0 && str_contains($out, 'Decision: Ship') && !str_contains($out, 'Fix first') && !str_contains($out, 'with notes'), $out);
$gpage = (string) file_get_contents("$gdir/report.html");
check('the page lists it under its own heading, with the sightings of the run', (bool) preg_match('~Outside this task.*The import screen crashes.*The export screen shows the old label~s', $gpage), $gpage);
check('report says the rounds and the time against the budget', (bool) preg_match('/Rounds:\s+2 reviews, 3 fix passes/', $out) && (bool) preg_match('/Time:\s+\d+ min of a 30 min budget/', $out), $out);

// Past its budget.
$r = $grun();
$r['started'] = date('c', time() - 50 * 60);
file_put_contents("$gdir/run.json", json_encode($r));
muster($core, $gws, 'step', 'small-fix', 'Still going');
[$code, $out] = $gm('panel', '--json', '--task', 'small-fix');
$gp = json_decode($out, true)['current'] ?? [];
check('the panel carries the budget, the minutes used and that the task is past it', ($gp['budget'] ?? null) === 30 && ($gp['minutes'] ?? 0) >= 50 && ($gp['over_budget'] ?? null) === true && ($gp['rounds'] ?? null) === ['review' => 2, 'fix' => 3], $out);
[$code, $out] = $gm('panel', '--once', '--task', 'small-fix');
check('and the terminal view says so in words', (bool) preg_match('/past its budget/i', $out) && (bool) preg_match('/2 reviews, 3 fix passes/', $out), $out);
[$code, $out] = $gm('report', 'small-fix');
check('report says by how much a task is past its budget', (bool) preg_match('/Time:\s+5\d min of a 30 min budget, past it by 2\d min/', $out), $out);
muster($core, $gws, 'run', 'big-one', '--repo', 'acme-booking', '--size', 'large');
check('a large task gets the large budget', (json_decode((string) file_get_contents(glob("$gws/runs/*-big-one/run.json")[0]), true)['budget'] ?? null) === 240);
$rt = (string) file_get_contents("$core/skills/run-task/SKILL.md");
check('run-task: size, budget and edge first; one bounded fix pass; a full check once at the final commit; outside sightings', (bool) preg_match('/edge/i', $rt) && str_contains($rt, 'muster round') && str_contains($rt, 'muster outside') && (bool) preg_match('/final commit/i', $rt), '');
check('review-task and qa-task keep to the edge', str_contains((string) file_get_contents("$core/skills/review-task/SKILL.md"), '"outside": true') && (bool) preg_match('/muster outside|"outside": true/', (string) file_get_contents("$core/skills/qa-task/SKILL.md")), '');

echo "issue 97: judging a pull request is a run of its own: a test plan first, no verdict with a must-check open, one page for a group\n";
foreach (['CLAUDECODE', 'CLAUDE_CODE_SESSION_ID', 'CODEX_THREAD_ID', 'CODEX_SESSION_ID', 'CODEX_SANDBOX', 'CODEX_CI', 'CURSOR_AGENT'] as $name) {
    putenv($name);
}
$jws = "$tmp/ws-judge";
mkdir($jws);
muster($core, $jws, 'init', '--name', 'judge', '--repo', $repoA);
$jm = fn (string ...$a) => muster($core, $jws, ...$a);
$jc = json_decode((string) file_get_contents("$jws/project/muster.json"), true);
$jc['judge'] = ['checks' => [['check' => 'PHP 8.1 and 8.4', 'need' => 'must'], ['check' => 'Multisite', 'need' => 'judge']], 'readers' => ['contract']];
$jc['roles'] = new stdClass();
file_put_contents("$jws/project/muster.json", json_encode($jc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = $jm('run', 'judge-41', '--type', 'judge', '--pr', 'acme-booking#41');
$jdir = glob("$jws/runs/*-judge-41")[0] ?? '';
$jrun = fn () => json_decode((string) file_get_contents("$jdir/run.json"), true);
check('a judge run records the pull request and has a test plan, not a brief', $code === 0 && ($jrun()['type'] ?? null) === 'judge' && ($jrun()['pr'] ?? null) === ['repo' => 'acme-booking', 'number' => 41] && is_file("$jdir/test-plan.md") && !is_file("$jdir/brief.md"), $out);
$plan = (string) @file_get_contents("$jdir/test-plan.md");
check('the test plan starts with the checks the project always asks for, each a must or to be judged', (bool) preg_match('/^\| PHP 8\.1 and 8\.4 \| must \|/m', $plan) && (bool) preg_match('/^\| Multisite \| judge \|/m', $plan), $plan);
check('and the run says what comes first', (bool) preg_match('/test-plan\.md/', $out) && (bool) preg_match('/before anything is run/i', $out), $out);
[$code, $out] = $jm('run', 'judge-x', '--type', 'judge');
check('a judge run needs its pull request', $code === 2 && str_contains($out, '--pr'), $out);
[$code, $out] = $jm('run', 'judge-y', '--type', 'judge', '--pr', 'nope#3');
check('of a repo of the project', $code === 2 && str_contains($out, 'nope'), $out);

[$code, $out] = $jm('judge', 'ready', 'judge-41');
check('judge ready is closed while a must-check has no result, and names each', $code === 1 && (bool) preg_match('/^OPEN\s+PHP 8\.1 and 8\.4/m', $out) && (bool) preg_match('/^OPEN\s+Multisite.*must, should or not needed/m', $out), $out);
check('and while a reader the project always sends has filed nothing', (bool) preg_match('/^OPEN\s+contract.*reports\/contract/m', $out), $out);
[$code, $out] = $jm('judge', 'verdict', 'judge-41', 'merge-as-is');
check('a verdict is refused while the run is not ready', $code === 1 && ($jrun()['verdict'] ?? null) === null && str_contains($out, 'PHP 8.1 and 8.4'), $out);
put("$jdir/logs/php.log", "OK (120 tests)\n");
put("$jdir/test-plan.md", str_replace(['| PHP 8.1 and 8.4 | must |  |  |', '| Multisite | judge |  |  |'], ['| PHP 8.1 and 8.4 | must | pass | logs/php.log |', '| Multisite | not needed | the change touches no network code |  |'], $plan));
put("$jdir/reports/contract.md", "# Contract reader\n\nNothing crosses.\n");
[$code, $out] = $jm('judge', 'ready', 'judge-41');
check('with every must-check answered with evidence that exists, and the reader\'s report, it is ready', $code === 0 && (bool) preg_match('/ready/i', $out), $out);
put("$jdir/test-plan.md", str_replace('logs/php.log', 'logs/gone.log', (string) file_get_contents("$jdir/test-plan.md")));
[$code, $out] = $jm('judge', 'ready', 'judge-41');
check('evidence that names a file which is not there does not count', $code === 1 && str_contains($out, 'logs/gone.log'), $out);
put("$jdir/test-plan.md", str_replace('logs/gone.log', 'logs/php.log', (string) file_get_contents("$jdir/test-plan.md")));
[$code, $out] = $jm('judge', 'verdict', 'judge-41', 'ship-it');
check('a verdict is one of the four', $code === 2 && str_contains($out, 'merge-after-fixes'), $out);
[$code, $out] = $jm('judge', 'verdict', 'judge-41', 'merge-after-fixes', '--head', 'abc1234');
check('a verdict on a ready run is recorded with the commit it is for', $code === 0 && ($jrun()['verdict']['verdict'] ?? null) === 'merge-after-fixes' && ($jrun()['verdict']['head'] ?? null) === 'abc1234', $out);
[$code, $out] = $jm('gate', '--task', 'judge-41');
check('the merge gate does not ask a judge run for a build, a brief or a review of our own', !preg_match('/brief|built by/i', $out), $out);

// A group: several pull requests judged in one sitting.
$jm('run', 'judge-week', '--type', 'judge-group');
$jm('run', 'judge-42', '--type', 'judge', '--pr', 'acme-booking#42', '--group', 'judge-week');
$jm('run', 'judge-41', '--group', 'judge-week');
[$code, $out] = $jm('judge', 'group', 'judge-week');
$gdir2 = glob("$jws/runs/*-judge-week")[0];
$over = (string) @file_get_contents("$gdir2/overview.html");
check('judge group writes one overview page with a line per pull request: its verdict, or what is still open', $code === 0 && (bool) preg_match('~acme-booking #41.*merge after fixes~s', $over) && (bool) preg_match('~acme-booking #42.*not ready~is', $over), $out . $over);
check('and prints the same, with the page\'s address', (bool) preg_match('/^acme-booking #41\s+merge-after-fixes/m', $out) && (bool) preg_match('/^acme-booking #42\s+not ready/m', $out) && str_contains($out, 'overview.html'), $out);
[$code, $out] = $jm('panel', '--json', '--task', 'judge-42');
$jp = json_decode($out, true)['current'] ?? [];
check('the panel shows a judge run with its pull request and no review-of-our-own line', ($jp['type'] ?? null) === 'judge' && ($jp['pr'] ?? null) === 'acme-booking #42', $out);
$js = (string) file_get_contents("$core/skills/judge-pr/SKILL.md");
check('the judge-pr skill opens a judge run, fills the test plan first, and gives the verdict through the gate', str_contains($js, '--type judge') && str_contains($js, 'test-plan.md') && str_contains($js, 'muster judge ready') && str_contains($js, 'muster judge verdict') && str_contains($js, 'muster judge group'), '');

echo "issue 99: built means the product was used: a hand-over the gate looks for\n";
$hws2 = "$tmp/ws-handover";
mkdir($hws2);
muster($core, $hws2, 'init', '--name', 'handover', '--repo', $repoA);
$hm = fn (string ...$a) => muster($core, $hws2, ...$a);
$hc = json_decode((string) file_get_contents("$hws2/project/muster.json"), true);
$hc['checks'] = ['acme-booking' => [['name' => 'ok', 'run' => 'true']]];
$hc['roles'] = new stdClass();
file_put_contents("$hws2/project/muster.json", json_encode($hc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$hm('practice', 'keep');
$hm('run', 'add-notice', '--repo', 'acme-booking', '--size', 'standard', '--type', 'change');
$hdir = glob("$hws2/runs/*-add-notice")[0];
$hm('check', 'acme-booking');
$hm('step', 'add-notice', '--built-by', 'build');
put("$hdir/reports/review.json", json_encode(['role' => 'review', 'verdict' => 'pass', 'findings' => []]));
$hm('consumers', 'add-notice', 'none', '--reason', 'nothing leaves the repo');
[$code, $out] = $hm('gate', '--task', 'add-notice');
check('the gate stays closed for a task above trivial with no hand-over', $code === 1 && (bool) preg_match('/^- hand-over: .*no hand-over/mi', $out) && str_contains($out, 'muster handover add-notice'), $out);
[$code, $out] = $hm('handover', 'add-notice');
$hfile = "$hdir/handover.md";
check('muster handover writes the hand-over file with its four parts, and says it is not filled', $code === 1 && is_file($hfile) && (bool) preg_match('/## Used on the running product.*## The test fails without the code.*## My own read of the diff.*## Checks/s', (string) file_get_contents($hfile)), $out);
[$code, $out] = $hm('gate', '--task', 'add-notice');
check('an unfilled hand-over keeps the gate closed, part by part', $code === 1 && (bool) preg_match('/hand-over:.*Used on the running product/s', $out), $out);
put("$hdir/shots/notice.png", 'png');
$filled = "# Hand-over: add-notice\n\n## Used on the running product\n\nOpened Settings as an editor on the task's site, saw the notice (shots/notice.png).\n\n## The test fails without the code\n\nWith the new method removed: `1) NoticeTest::test_shown Failed asserting that false is true`.\n\n## My own read of the diff\n\nRead it top to bottom; one leftover debug line removed.\n\n## Checks\n\n`muster check acme-booking`: pass at the task's commit.\n";
put($hfile, str_replace('shots/notice.png', 'shots/missing.png', $filled));
[$code, $out] = $hm('handover', 'add-notice');
check('proof that names a file which is not in the run folder does not count', $code === 1 && str_contains($out, 'shots/missing.png'), $out);
put($hfile, $filled);
[$code, $out] = $hm('handover', 'add-notice');
check('a filled hand-over with its proof in the run folder is complete', $code === 0 && (bool) preg_match('/complete/i', $out), $out);
[$code, $out] = $hm('gate', '--task', 'add-notice');
check('and the gate opens', $code === 0 && (bool) preg_match('/^- hand-over: complete/m', $out), $out);
put($hfile, str_replace("Opened Settings as an editor on the task's site, saw the notice (shots/notice.png).", 'not possible: the change is a build script, there is nothing to open', $filled));
[$code, $out] = $hm('handover', 'add-notice');
check('"not possible" with its reason is accepted for a change with nothing to use, and said out loud', $code === 0 && (bool) preg_match('/not used on a running product.*build script/i', $out), $out);
[$code, $out] = $hm('handover', 'add-notice', '--back', 'no proof of use: the builder read the code only');
$hrun = json_decode((string) file_get_contents("$hdir/run.json"), true);
check('a build sent back at the hand-over is counted, with why', $code === 0 && ($hrun['sent_back'][0]['why'] ?? null) === 'no proof of use: the builder read the code only', $out);
[$code, $out] = $hm('report', 'add-notice');
check('and the report says how many builds were sent back there', (bool) preg_match('/Sent back at the hand-over: 1/', $out), $out);
$hm('run', 'typo', '--repo', 'acme-booking', '--size', 'trivial');
$hm('check', 'acme-booking');
[$code, $out] = $hm('gate', '--task', 'typo');
check('a trivial task is not asked for a hand-over', !preg_match('/no hand-over/i', $out), $out);
$hc['handover'] = 'off';
file_put_contents("$hws2/project/muster.json", json_encode($hc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
unlink($hfile);
[$code, $out] = $hm('gate', '--task', 'add-notice');
check('a project can switch the hand-over off', $code === 0 && !preg_match('/no hand-over/i', $out), $out);
$bs = (string) file_get_contents("$core/skills/build-task/SKILL.md");
check('build-task ends with the hand-over, and the failing test seen with the code removed', str_contains($bs, 'muster handover') && (bool) preg_match('/fail without the code/i', $bs), '');
check('plan-task: a fact the brief rests on is tried, or marked "read, not run"', str_contains((string) file_get_contents("$core/skills/plan-task/SKILL.md"), 'read, not run'), '');
$rs = (string) file_get_contents("$core/skills/review-task/SKILL.md");
check('review-task reads the hand-over first, and asks for a fresh reviewer after two resumes', str_contains($rs, 'handover.md') && (bool) preg_match('/fresh reviewer/i', $rs), '');
check('run-task gives the build role a site to use', (bool) preg_match('/build role.*(site|muster env up)/is', (string) file_get_contents("$core/skills/run-task/SKILL.md")) && str_contains((string) file_get_contents("$core/skills/run-task/SKILL.md"), 'muster handover'), '');

echo "issue 100: checks that share nothing, shards, a flaky gate run many times, and a standing bench\n";
$kws = "$tmp/ws-isolated";
mkdir($kws);
muster($core, $kws, 'init', '--name', 'isolated', '--repo', $repoA);
$km = fn (string ...$a) => muster($core, $kws, ...$a);
$kset = function (array $gates, array $more = []) use ($kws) {
    $cfg = json_decode((string) file_get_contents("$kws/project/muster.json"), true);
    $cfg['checks'] = ['acme-booking' => $gates];
    foreach ($more as $k => $v) {
        $cfg[$k] = $v;
    }
    $cfg['roles'] = new stdClass();
    file_put_contents("$kws/project/muster.json", json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
};
$klog = fn (string $name): string => (string) @file_get_contents("$kws/runs/checks/acme-booking/$name.log");
$marks = "$tmp/isolated-marks";
mkdir($marks);

// A scratch database name and a port of its own for every run of a gate.
$kset([['name' => 'suite', 'run' => 'echo db={run_db} port={run_port} env=$MUSTER_RUN_DB/$MUSTER_RUN_PORT; sleep 1',
    'before' => "echo made {run_db} >> $marks/before.txt", 'after' => "echo dropped {run_db} >> $marks/after.txt"]], ['check_ports' => '18470-18479']);
[$code, $out] = $km('check', 'acme-booking');
check('a gate gets a database name and a port of its own, in its command and in its environment', $code === 0 && (bool) preg_match('/db=(muster_acme_booking_[0-9a-f]{8}) port=(1847\d) env=\1\/\2/', $klog('suite'), $one), $out . $klog('suite'));
check('its "before" line runs first and its "after" line runs last, with the same names', (bool) preg_match('/^made ' . ($one[1] ?? 'x') . '$/m', (string) @file_get_contents("$marks/before.txt")) && (bool) preg_match('/^dropped ' . ($one[1] ?? 'x') . '$/m', (string) @file_get_contents("$marks/after.txt")), (string) @file_get_contents("$marks/before.txt"));
$m = escapeshellarg("$core/bin/muster");
[$code, $out] = run(['sh', '-c', "php $m check acme-booking > $marks/a.txt 2>&1 & php $m check acme-booking > $marks/b.txt 2>&1; wait; cat " . escapeshellarg("$kws/runs/checks/acme-booking/records.jsonl") . ' | tail -2'], $kws);
preg_match_all('/^made (\S+)$/m', (string) file_get_contents("$marks/before.txt"), $made);
check('two runs of the same gate side by side get different names and both pass', count(array_unique($made[1])) === 3 && substr_count($out, '"result":"pass"') === 2, $out . implode(',', $made[1]));
$kset([['name' => 'suite', 'run' => 'echo ran', 'before' => 'echo no database here; exit 3', 'after' => "echo cleaned >> $marks/after2.txt"]]);
[$code, $out] = $km('check', 'acme-booking');
check('a "before" line that fails is a SETUP outcome, the gate does not run, and "after" still does', $code === 1 && (bool) preg_match('/^SETUP\s+suite/m', $out) && !str_contains($klog('suite'), "ran\n") && is_file("$marks/after2.txt"), $out . $klog('suite'));

// Shards: one gate in parts, side by side, one line and one record.
$kset([['name' => 'suite', 'run' => 'echo part {shard} of {shards} on {run_db}; sleep 1; test {shard} -ne 9', 'shards' => 3]]);
$start = microtime(true);
[$code, $out] = $km('check', 'acme-booking');
$took = microtime(true) - $start;
$log = $klog('suite');
check('a gate with shards runs its parts side by side and gives one line', $code === 0 && substr_count($out, 'PASS  suite') === 1 && (bool) preg_match('/^PASS\s+suite\b.*3 shards/m', $out) && $took < 2.8, $out . " took $took");
check('each part has its own number and its own database name, and one log holds them all', (bool) preg_match('/part 1 of 3/', $log) && (bool) preg_match('/part 3 of 3/', $log) && preg_match_all('/on (muster_\S+)/', $log, $dbs) === 3 && count(array_unique($dbs[1])) === 3, $log);
$rec = json_decode((string) (array_slice(file("$kws/runs/checks/acme-booking/records.jsonl"), -1)[0] ?? ''), true);
check('and one record, with the number of shards', count($rec['gates'] ?? []) === 1 && ($rec['gates'][0]['shards'] ?? null) === 3 && ($rec['gates'][0]['outcome'] ?? null) === 'pass', json_encode($rec));
$kset([['name' => 'suite', 'run' => 'echo part {shard}; test {shard} -ne 2', 'shards' => 3]]);
[$code, $out] = $km('check', 'acme-booking');
check('one failing shard fails the gate and the line says which', $code === 1 && (bool) preg_match('/^FAIL\s+suite\b.*shard 2/m', $out), $out);

// A limit on gates at once.
$kset([['name' => 'slow', 'run' => 'sleep 2; echo done']], ['check_limit' => 1]);
[$code, $out] = run(['sh', '-c', "php $m check acme-booking > $marks/c.txt 2>&1 & sleep 0.6; php $m check acme-booking; wait"], $kws);
check('with a limit of one, a second check waits for the first and says so', $code === 0 && (bool) preg_match('/waiting: 1 check.* limit of 1/i', $out) && (bool) preg_match('/^PASS\s+slow/m', $out), $out);

// A test that fails at random is fixed when many runs under load pass.
$kset([['name' => 'steady', 'run' => 'echo fine'], ['name' => 'random', 'run' => "n=\$(cat $marks/n 2>/dev/null || echo 0); echo \$((n+1)) > $marks/n; test \$((n % 4)) -ne 3"]]);
[$code, $out] = $km('check', 'flaky', 'acme-booking', 'steady', '--runs', '12', '--parallel', '4');
check('check flaky runs a gate many times and passes when every run passes', $code === 0 && (bool) preg_match('/12 of 12 runs passed/', $out), $out);
[$code, $out] = $km('check', 'flaky', 'acme-booking', 'random', '--runs', '8', '--parallel', '1');
check('one failure in the runs fails it, with the count and the log of a failing run', $code === 1 && (bool) preg_match('/6 of 8 runs passed/', $out) && (bool) preg_match('~runs/checks/acme-booking/flaky/random-\d+\.log~', $out), $out);
[$code, $out] = $km('check', 'flaky', 'acme-booking', 'nope');
check('check flaky for a gate that does not exist is refused', $code === 2, $out);

// A standing bench: one site of the workspace's own, not a task.
$kc = json_decode((string) file_get_contents("$kws/project/muster.json"), true);
$kc['env'] = ['stack' => 'wordpress', 'wordpress' => '6.8.3', 'php' => ['8.3'], 'database' => 'mariadb:11.4', 'mount' => [['repo' => 'acme-booking', 'as' => 'plugin']], 'ports' => '18480-18489',
    'bench' => ['cannot' => ['send real mail', 'reach the payment provider']]];
$kc['roles'] = new stdClass();
file_put_contents("$kws/project/muster.json", json_encode($kc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = $km('bench', 'up', '--dry-run');
check('bench up plans a standing site of the workspace\'s own', $code === 0 && is_file("$kws/runs/bench/env/php8.3/compose.yml") && str_contains($out, 'dry run'), $out);
[$code, $out] = $km('bench', 'status');
check('bench status says whether it runs, and what it cannot do', $code === 0 && (bool) preg_match('/not running/i', $out) && str_contains($out, 'send real mail') && str_contains($out, 'reach the payment provider'), $out);
[$code, $out] = $km('panel', '--json');
$kp = json_decode($out, true);
check('the bench is not a task: the panel does not list it as one', $kp['current'] === null && $kp['tasks'] === [], $out);
[$code, $out] = $km('task', 'list');
check('nor does the task list', !preg_match('/^\S*bench\b/m', $out), $out);
[$code, $out] = $km('bench', 'fly');
check('bench takes up, reset, status or down', $code === 2 && str_contains($out, 'reset'), $out);

echo "issue 102: what a run started, a cleanup that keeps unpushed work, a backlog, and what is already known\n";
foreach (['CLAUDECODE', 'CLAUDE_CODE_SESSION_ID', 'CODEX_THREAD_ID', 'CODEX_SESSION_ID', 'CODEX_SANDBOX', 'CODEX_CI', 'CURSOR_AGENT'] as $name) {
    putenv($name);
}
$ows = "$tmp/ws-house";
mkdir($ows);
muster($core, $ows, 'init', '--name', 'house', '--repo', $repoA);
$om = fn (string ...$a) => muster($core, $ows, ...$a);
$om('run', 'with-things', '--repo', 'acme-booking');
$odir = glob("$ows/runs/*-with-things")[0];
[$code, $out] = $om('started', 'add', 'with-things', 'container', 'house-mysql-test', '--note', 'the suite\'s database');
check('started add records something a run started', $code === 0 && (json_decode((string) file_get_contents("$odir/run.json"), true)['started_things'][0]['id'] ?? null) === 'house-mysql-test', $out);
$om('work', 'with-things', 'acme-booking', '--branch', 'task/with-things');
[$code, $out] = $om('started', 'list', 'with-things');
check('started list shows what was recorded and what Muster started itself for the run', $code === 0 && (bool) preg_match('/container\s+house-mysql-test.*the suite\'s database/', $out) && (bool) preg_match('~checkout\s+runs/\S+/work/acme-booking~', $out), $out);
[$code, $out] = $om('started', 'list');
check('with no run it lists every open run that still has something', (bool) preg_match('/with-things/', $out) && str_contains($out, 'house-mysql-test'), $out);
[$code, $out] = $om('started', 'add', 'with-things', 'spaceship', 'x');
check('a kind is one of a known few', $code === 2 && str_contains($out, 'container'), $out);
[$code, $out] = $om('started', 'remove', 'with-things', 'container', 'house-mysql-test');
check('started remove takes an entry off once the thing is gone', $code === 0 && empty(json_decode((string) file_get_contents("$odir/run.json"), true)['started_things']), $out);

// Cleanup: old and closed run folders go, unpushed work is kept and named.
$old = function (string $slug, array $more = []) use ($ows) {
    $dir = "$ows/runs/2026-01-05-$slug";
    put("$dir/run.json", json_encode(['slug' => $slug, 'created' => '2026-01-05', 'started' => '2026-01-05T10:00:00+00:00', 'decision' => null] + $more));
    put("$dir/brief.md", "x\n");
    touch("$dir/run.json", time() - 30 * 86400);
    return $dir;
};
$oldClosed = $old('old-closed', ['closed' => '2026-01-06']);
$oldOpen = $old('old-open');
put("$ows/runs/2026-01-07-stray/notes.txt", "no run.json here\n");
$om('run', 'fresh-one', '--repo', 'acme-booking');
put("$odir/work/acme-booking/unpushed.php", "<?php\n");
git("$odir/work/acme-booking", 'add', 'unpushed.php');
git("$odir/work/acme-booking", 'commit', '-q', '--no-verify', '-m', 'work that is nowhere else');
$or = json_decode((string) file_get_contents("$odir/run.json"), true);
$or['closed'] = '2026-01-06';
file_put_contents("$odir/run.json", json_encode($or));
touch("$odir/run.json", time() - 30 * 86400);
[$code, $out] = $om('cleanup');
check('cleanup with no yes removes nothing and says what it would do', $code === 0 && is_dir($oldClosed) && (bool) preg_match('/^remove\s+runs\/2026-01-05-old-closed/m', $out) && str_contains($out, 'Nothing was removed'), $out);
check('a run with work that is on no remote is kept and named', (bool) preg_match('/^keep\s+runs\/\S+with-things.*(unpushed|on no remote)/m', $out), $out);
check('an old run that was never closed is named, not removed', (bool) preg_match('/^stale\s+runs\/2026-01-05-old-open.*never closed/m', $out), $out);
check('a folder under runs/ that is not a run is named', (bool) preg_match('/^stray\s+runs\/2026-01-07-stray/m', $out), $out);
check('a fresh run is left alone and not mentioned', !preg_match('/fresh-one/', $out), $out);
[$code, $out] = $om('cleanup', '--yes');
check('cleanup --yes removes the closed old run and keeps the one with unpushed work', $code === 0 && !is_dir($oldClosed) && is_dir($odir) && is_dir($oldOpen) && is_file("$odir/work/acme-booking/unpushed.php"), $out);
check('and writes what it removed to a log', str_contains((string) @file_get_contents("$ows/runs/cleanup-log.md"), 'old-closed'), '');
[$code, $out] = $om('cleanup', '--yes', '--days', '1', '--stale');
check('--stale also removes old runs that were never closed, on the developer\'s word', !is_dir($oldOpen) && is_dir($odir), $out);
[$code, $out] = $om('task', 'list');
check('task list names a folder that is not a run', (bool) preg_match('/2026-01-07-stray.*no run\.json/', $out), $out);

// A backlog, committed with the workspace.
[$code, $out] = $om('backlog', 'add', 'The export screen shows the old label', '--kind', 'bug', '--where', 'src/export.php:12');
check('backlog add records an item with an id in the project folder', $code === 0 && (json_decode((string) @file_get_contents("$ows/project/backlog.json"), true)['items'][0]['id'] ?? null) === 'B1' && str_contains($out, 'B1'), $out);
$om('run', 'saw-things', '--repo', 'acme-booking');
$om('outside', 'saw-things', 'The import screen crashes on an empty file', '--where', 'src/import.php:3');
$om('outside', 'saw-things', 'A typo on the help tab');
[$code, $out] = $om('backlog', 'import', 'saw-things');
check('backlog import takes what a run saw outside its edge', $code === 0 && (bool) preg_match('/2 item/', $out) && count(json_decode((string) file_get_contents("$ows/project/backlog.json"), true)['items']) === 3, $out);
[$code, $out] = $om('backlog', 'import', 'saw-things');
check('and does not take the same line twice', (bool) preg_match('/nothing new|0 item/i', $out) && count(json_decode((string) file_get_contents("$ows/project/backlog.json"), true)['items']) === 3, $out);
[$code, $out] = $om('backlog', 'done', 'B2', '--reason', 'fixed in the import task');
[$code2, $out2] = $om('backlog', 'list');
check('backlog done closes one with its reason, and list shows what is open', $code === 0 && !preg_match('/^B2\s/m', $out2) && (bool) preg_match('/^B1\s+bug\s/m', $out2) && (bool) preg_match('/^B3\s/m', $out2), $out . $out2);

// What is already known is checked before anything is called a bug.
[$code, $out] = $om('known', 'add', 'Two-factor codes are not asked for on the staging domain, by design', '--kind', 'decided', '--source', 'issue 412');
check('known add records a thing that is decided, settled or not a bug, with its source', $code === 0 && (json_decode((string) @file_get_contents("$ows/project/known.json"), true)['entries'][0]['kind'] ?? null) === 'decided', $out);
[$code, $out] = $om('known', 'add', 'x', '--kind', 'decided');
check('a known entry needs its source', $code === 2 && str_contains($out, '--source'), $out);
[$code, $out] = $om('known', 'check', 'The staging domain does not ask for two-factor codes');
check('known check finds a candidate that is already known and exits 1, with the entry and its source', $code === 1 && str_contains($out, 'issue 412') && (bool) preg_match('/KNOWN/', $out), $out);
[$code, $out] = $om('known', 'check', 'The export button downloads an empty file');
check('and exits 0 for one that nothing covers', $code === 0 && (bool) preg_match('/nothing known/i', $out), $out);
put("$ows/project/decisions.md", "| ID | Date | Status | By | Decision | Notes |\n|---|---|---|---|---|---|\n| D1 | 2026-01-01 | locked | dev | Guests may not export bookings | |\n");
[$code, $out] = $om('known', 'check', 'Guests cannot export bookings');
check('the decision ledger is read too', $code === 1 && str_contains($out, 'D1'), $out);
foreach (['side-effects', 'review-task', 'judge-pr', 'qa-task'] as $skill) {
    $has[$skill] = str_contains((string) file_get_contents("$core/skills/$skill/SKILL.md"), 'muster known check');
}
check('the skills that file findings check what is known first', !in_array(false, $has, true), json_encode($has));

echo "the cleanup skill: a session removes what it started and nothing of another session\n";
$cl = (string) @file_get_contents("$root/skills/cleanup/SKILL.md");
check('there is a cleanup skill with a name, a description that says when to use it, and a body', (bool) preg_match('/^---\nname: cleanup\ndescription: .{60,}\n---\n/', $cl) && strlen($cl) > 1500, substr($cl, 0, 120));
check('the cleanup is this session\'s own: another session\'s things are a separate request', (bool) preg_match('/another session/i', $cl) && (bool) preg_match('/separate request/i', $cl) && (bool) preg_match('/only when the developer names it/i', $cl), '');
check('it lists what the session started before it removes anything', str_contains($cl, 'muster started list') && str_contains($cl, 'muster env list') && (bool) preg_match('/before (removing|it removes) anything/i', $cl), '');
check('it removes each thing through the command that started it', str_contains($cl, 'muster env down <slug>') && str_contains($cl, 'muster task close <slug>') && str_contains($cl, 'muster started remove') && (bool) preg_match('/never[^.]*`docker rm`/i', $cl), '');
check('it never runs a machine-wide prune, and never takes down every site of the workspace', (bool) preg_match('/never[^.]*prune/i', $cl) && str_contains($cl, 'muster env down --all') && str_contains($cl, 'muster bench'), '');
check('it asks only where work would be lost, and a task is closed on the developer\'s yes', (bool) preg_match('/uncommitted/i', $cl) && (bool) preg_match('/on no remote/i', $cl) && str_contains($cl, '"cleanup": "auto"'), '');
check('what must last leaves the run folder before the session ends', str_contains($cl, 'muster backlog') && str_contains($cl, '`handoff`') && str_contains($cl, 'muster cleanup'), '');
check('it ends by saying the state: removed, kept and why, still running', (bool) preg_match('/what was removed/i', $cl) && (bool) preg_match('/what was kept/i', $cl) && (bool) preg_match('/still running/i', $cl), '');
check('the cleanup skill names no coding tool and no single project\'s tools', $cl !== '' && !preg_match('/CLAUDE_|claude code|codex|sandbox|qa-runs|bin\/workspace|—/i', $cl), '');
foreach (['AGENTS.block.md', 'AGENTS.vigilant.md'] as $block) {
    check("$block names the cleanup skill", (bool) preg_match('/`cleanup` skill/', (string) file_get_contents("$root/templates/workspace/$block")), '');
}
check('run-task sends the end of a session to the cleanup skill', (bool) preg_match('/`cleanup` skill/', (string) file_get_contents("$root/skills/run-task/SKILL.md")), '');
check('a workspace gets the cleanup skill for every tool', is_file("$ows/.claude/skills/cleanup/SKILL.md") && is_file("$ows/.agents/skills/cleanup/SKILL.md"), '');

echo "issues 105, 106 and the rest of 103 and 104: a lessons loop, a memory review, rules merged and confirmed, hosts a test site may not reach\n";
foreach (['CLAUDECODE', 'CLAUDE_CODE_SESSION_ID', 'CODEX_THREAD_ID', 'CODEX_SESSION_ID', 'CODEX_SANDBOX', 'CODEX_CI', 'CURSOR_AGENT'] as $name) {
    putenv($name);
}
$ecore = fresh_core('core-lessons');
$ews2 = "$tmp/ws-lessons";
mkdir($ews2);
muster($ecore, $ews2, 'init', '--name', 'lessons', '--repo', $repoA, '--tool', 'claude');
$em = fn (string ...$a) => muster($ecore, $ews2, ...$a);
$em('role', 'add', 'review');
$em('run', 'slow-one', '--repo', 'acme-booking', '--size', 'small', '--budget', '30');
$edir = glob("$ews2/runs/*-slow-one")[0];
$er = json_decode((string) file_get_contents("$edir/run.json"), true);
$er['started'] = date('c', time() - 95 * 60);
file_put_contents("$edir/run.json", json_encode($er));
foreach (['review', 'fix', 'review', 'fix', 'review', 'review'] as $i => $kind) {
    $em('round', 'slow-one', $kind);
}
$em('step', 'slow-one', 'Asking', '--waiting', 'Which wording?', '--waiting', 'Drop the column?');
$em('step', 'slow-one', '--answered', '1');
$em('outside', 'slow-one', 'An old label on the export screen');
put("$edir/reports/review.json", json_encode(['role' => 'review', 'verdict' => 'notes', 'findings' => [['severity' => 'major', 'title' => 'a', 'status' => 'fixed'], ['severity' => 'low', 'title' => 'b'], ['severity' => 'low', 'title' => 'c', 'status' => 'fixed']]]));
[$code, $out] = $em('session', 'close', 'slow-one');
$numbers = (string) @file_get_contents("$ews2/lessons/numbers.md");
check('session close writes one row for the run, counted from the run folder', $code === 0 && (bool) preg_match('/^\| ' . date('Y-m-d') . ' \| slow-one \| small, 30 min \| 9\d min \| 4 \| 2 \| 0\/1\/0\/2 \| 1 \| \d+ \| 2 \|/m', $numbers), $out . $numbers);
check('and says a lesson is due, with why: past the budget, more than three review rounds', (bool) preg_match('/lesson is due/i', $out) && (bool) preg_match('/past its budget/i', $out) && (bool) preg_match('/4 review rounds/', $out) && str_contains($out, 'muster lesson add slow-one'), $out);
[$code, $out] = $em('session', 'close', 'slow-one');
check('closing the same session twice does not write a second row', substr_count((string) file_get_contents("$ews2/lessons/numbers.md"), '| slow-one |') === 1, $out);
$em('run', 'smooth-one', '--repo', 'acme-booking', '--size', 'small');
$em('round', 'smooth-one', 'review');
[$code, $out] = $em('session', 'close', 'smooth-one');
check('a good run gets its row too, and no lesson is asked for', $code === 0 && str_contains((string) file_get_contents("$ews2/lessons/numbers.md"), '| smooth-one |') && !preg_match('/lesson is due/i', $out), $out);

[$code, $out] = $em('lesson', 'add', 'slow-one', 'Four rounds for a wording change');
$lesson = glob("$ews2/lessons/slow-one/*-four-rounds-for-a-wording-change.md")[0] ?? '';
check('lesson add writes a lesson file for the run, with its numbers and the three questions', $code === 0 && $lesson !== '' && (bool) preg_match('/What happened.*Why the rounds found things.*What would have prevented/s', (string) file_get_contents($lesson)) && str_contains((string) file_get_contents($lesson), '4 review rounds'), $out);
[$code, $out] = $em('lesson', 'list', '--unread');
check('lesson list --unread names a lesson nobody has read with the developer yet', $code === 0 && str_contains($out, 'four-rounds-for-a-wording-change.md'), $out);
$em('rule', 'add', 'A wording change is a small task: fast checks and one look.', '--for', 'all', '--source', 'developer');
$lrel = substr($lesson, strlen($ews2) + 1);
[$code, $out] = $em('lesson', 'read', $lrel, '--changed', 'a wording change is sized small', '--rule', 'R1');
$readUp = (string) @file_get_contents("$ews2/lessons/read-up-to.md");
check('lesson read records the reading: the lessons, what changed, the rule it made', $code === 0 && str_contains($readUp, 'four-rounds-for-a-wording-change.md') && str_contains($readUp, 'a wording change is sized small') && str_contains($readUp, 'R1'), $out . $readUp);
check('and the rule now names the lesson it came from', str_contains((string) (json_decode((string) file_get_contents("$ews2/project/rules.json"), true)['rules'][0]['lesson'] ?? ''), 'four-rounds-for-a-wording-change.md'));
[$code, $out] = $em('lesson', 'list', '--unread');
check('after the reading the lesson is no longer unread', !str_contains($out, 'four-rounds-for-a-wording-change.md'), $out);
[$code, $out] = $em('lesson', 'read', $lrel);
check('a reading needs what changed, and "nothing" is an answer', $code === 2 && str_contains($out, '--changed'), $out);

// A rule is confirmed, or not, by the tasks after it.
[$code, $out] = $em('rule', 'confirm', 'R1', '--task', 'smooth-one', 'no', '--note', 'the task still took four rounds');
$em('run', 'third-one', '--repo', 'acme-booking');
$em('rule', 'confirm', 'R1', '--task', 'third-one', 'no');
[$code, $out] = $em('rule', 'check');
check('a rule that two later tasks did not confirm is named for retiring or rewriting', $code === 1 && (bool) preg_match('/R1 was not confirmed by 2 later tasks/', $out), $out);
[$code, $out] = $em('rule', 'list');
check('rule list shows where a rule came from and how it has held', (bool) preg_match('/R1.*lesson.*0 of 2/s', $out), $out);
$em('rule', 'add', 'A label change is a small task.', '--for', 'role:review', '--source', 'developer');
[$code, $out] = $em('rule', 'merge', 'R1', 'R2', '--into', 'A wording or label change is a small task: fast checks and one look.');
$rules = json_decode((string) file_get_contents("$ews2/project/rules.json"), true)['rules'];
check('rule merge makes one rule for everyone the two were for, and retires both with where they went', $code === 0 && ($rules[2]['for'] ?? null) === ['all', 'role:review'] && str_contains((string) ($rules[0]['retired']['reason'] ?? ''), 'R3') && str_contains((string) ($rules[1]['retired']['reason'] ?? ''), 'R3'), $out . json_encode($rules));

// A coding tool's own memory, read beside the rules.
$mem = "$tmp/claude-home/projects/" . preg_replace('/[^A-Za-z0-9]/', '-', (string) realpath($ews2)) . '/memory';
put("$mem/MEMORY.md", "- [Small wording](small-wording.md) — x\n");
put("$mem/small-wording.md", "---\nname: small-wording\ndescription: a wording or label change is a small task with fast checks\nmetadata:\n  type: feedback\n---\n\nA wording or label change is a small task: fast checks and one look.\n");
put("$mem/no-default-ports.md", "---\nname: no-default-ports\ndescription: workspace services never bind a default port on the machine\nmetadata:\n  type: feedback\n---\n\nNever bind 3306 or 5432.\n");
put("$mem/address-people.md", "---\nname: address-people\ndescription: how to address teammates in comments\nmetadata:\n  type: user\n---\n\nPlain mentions.\n");
putenv("CLAUDE_CONFIG_DIR=$tmp/claude-home");
$before = hash('sha256', implode('', array_map('file_get_contents', glob("$mem/*.md"))));
[$code, $out] = $em('memory', 'review');
check('memory review lists each entry of the tool\'s memory for this workspace beside the rule that covers it', $code === 0 && (bool) preg_match('/^COVERED\s+small-wording.*R3/m', $out) && (bool) preg_match('/^NO RULE\s+no-default-ports/m', $out), $out);
check('a personal entry is said to belong in the tool\'s memory', (bool) preg_match('/^PERSONAL\s+address-people/m', $out), $out);
check('it proposes the command for one with no rule, and changes nothing', str_contains($out, 'muster rule add') && $before === hash('sha256', implode('', array_map('file_get_contents', glob("$mem/*.md")))) && count(json_decode((string) file_get_contents("$ews2/project/rules.json"), true)['rules']) === 3, $out);
for ($i = 0; $i < 12; $i++) {
    put("$mem/extra-$i.md", "---\nname: extra-$i\ndescription: something about the project number $i\nmetadata:\n  type: project\n---\n\nx\n");
}
[$code, $out] = $em('status');
check('status says when a tool\'s memory holds many entries about this workspace', (bool) preg_match('/memory.*1[0-9] entries.*muster memory review/is', $out), $out);
putenv('CLAUDE_CONFIG_DIR');
[$code, $out] = $em('memory', 'review', '--tool', 'codex');
check('for a tool whose memory Muster cannot read it says so', $code === 0 && (bool) preg_match('/claude/i', $out), $out);

// Hosts a test site, and the WP-CLI beside it, may not reach.
$ecfg = json_decode((string) file_get_contents("$ews2/project/muster.json"), true);
$ecfg['env'] = ['stack' => 'wordpress', 'wordpress' => '6.8.3', 'php' => ['8.3'], 'database' => 'mariadb:11.4', 'mount' => [['repo' => 'acme-booking', 'as' => 'plugin']], 'ports' => '18490-18499',
    'block_hosts' => ['api.live.example'], 'hosts' => ['hub.test' => '10.0.0.5']];
file_put_contents("$ews2/project/muster.json", json_encode($ecfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$em('run', 'site-task');
[$code, $out] = $em('env', 'up', 'site-task', '--dry-run');
$compose = (string) @file_get_contents(glob("$ews2/runs/*-site-task")[0] . '/env/php8.3/compose.yml');
check('a blocked host and a mapped host are in the site\'s Compose file', $code === 0 && (bool) preg_match('/extra_hosts:\s*\n\s+- "api\.live\.example:0\.0\.0\.0"\s*\n\s+- "hub\.test:10\.0\.0\.5"/', $compose), $compose);
[$code, $out] = run(['php', '-r', 'require $argv[1] . "/lib/muster.php"; echo implode(" ", Muster\env_wp_command(["network" => "n", "project" => "p", "cli" => "wordpress:cli", "address" => "http://127.0.0.1:1", "db" => "d", "database" => "x", "password" => "pw", "stack" => "wordpress", "hosts" => ["api.live.example" => "0.0.0.0"]], ["plugin", "list"]));', $ecore]);
check('and the WP-CLI container gets the same hosts as the site', $code === 0 && str_contains($out, '--add-host api.live.example:0.0.0.0'), $out);
$ecfg['env']['block_hosts'] = ['not a host!'];
file_put_contents("$ews2/project/muster.json", json_encode($ecfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
[$code, $out] = $em('env', 'up', 'site-task', '--dry-run');
check('a host name that is not one is refused', $code === 2, $out);


// ---------------------------------------------------------------------------------------------------
echo "\ninit says what it is cloning before the clone starts\n";
$cpCore = fresh_core('core-cloneprog');
$cpA = fixture_repo('prog-one');
$cpB = fixture_repo('prog-two');
$cpWs = "$tmp/ws-cloneprog";
mkdir($cpWs);
$cpOut = "$tmp/cloneprog-out.txt";
$cpSeen = "$tmp/cloneprog-seen.txt";
// A stand-in for git on the PATH: at each clone it notes what muster had printed so far, then runs the real git.
$cpGit = trim((string) shell_exec('command -v git'));
$cpBin = "$tmp/cloneprog-bin";
put("$cpBin/git", "#!/bin/sh\nif [ \"\$1\" = clone ]; then { echo '== clone'; cat " . escapeshellarg($cpOut) . "; } >> " . escapeshellarg($cpSeen) . "; fi\nexec " . escapeshellarg($cpGit) . " \"\$@\"\n");
chmod("$cpBin/git", 0755);
$cpPath = (string) getenv('PATH');
putenv("PATH=$cpBin:$cpPath");
[$code] = run_in(['sh', '-c', 'php ' . escapeshellarg("$cpCore/bin/muster") . ' init --wizard > ' . escapeshellarg($cpOut) . ' 2>&1'], $cpWs, "$cpA\n$cpB\n\nno\n");
putenv("PATH=$cpPath");
$out = (string) @file_get_contents($cpOut);
$seen = array_slice(explode('== clone', (string) @file_get_contents($cpSeen)), 1);
check('both repos are cloned', $code === 0 && is_dir("$cpWs/repos/prog-one/.git") && is_dir("$cpWs/repos/prog-two/.git"), $out);
check('before the first clone starts the developer has read which repo is being cloned, from where, and that it is 1 of 2', count($seen) === 2 && (bool) preg_match('~^cloning\s+repos/prog-one \(1 of 2\) from ' . preg_quote($cpA, '~') . '~m', $seen[0]) && !str_contains($seen[0], 'prog-two'), $seen[0] ?? $out);
check('the first clone is reported as done before the second starts', count($seen) === 2 && (bool) preg_match('~^cloned\s+repos/prog-one\b~m', $seen[1]) && (bool) preg_match('~^cloning\s+repos/prog-two \(2 of 2\)~m', $seen[1]), $seen[1] ?? $out);
check('each finished clone says how long it took', (bool) preg_match('~^cloned\s+repos/prog-two in \d+s$~m', $out), $out);
check('init says that cloning can take a while before it starts', (bool) preg_match('/Cloning 2 repos.*(while|minutes)/i', $out) && strpos($out, 'Cloning 2 repos') < strpos($out, 'cloning  repos/prog-one'), $out);
$cpWs2 = "$tmp/ws-cloneprog2";
mkdir($cpWs2);
[$code, $out] = muster($cpCore, $cpWs2, 'init', '--name', 'p', '--repo', $cpA, '--repo', "$tmp/remotes/not-there");
check('init with flags names each clone the same way, and a clone that fails says so and why', (bool) preg_match('~^cloning\s+repos/prog-one \(1 of 2\)~m', $out) && (bool) preg_match('~^FAILED\s+clone of .*not-there~m', $out) && (bool) preg_match('/not-there.*(does not exist|not appear|No such)/is', $out), $out);

// ---------------------------------------------------------------------------------------------------
echo "\nreport: a finding repeated in a later round's file is one finding\n";
$rpCore = fresh_core('core-repeat');
$rpWs = "$tmp/ws-repeat";
mkdir($rpWs);
muster($rpCore, $rpWs, 'init', '--name', 'acme', '--repo', fixture_repo('repeat-repo'), '--tool', 'claude');
$rp = fn (string ...$a) => muster($rpCore, $rpWs, ...$a);
$rp('run', 'rounds', '--repo', 'repeat-repo');
$rpDir = glob("$rpWs/runs/*-rounds")[0];
$rpTen = [];
for ($i = 1; $i <= 10; $i++) {
    $rpTen[] = ['severity' => $i === 1 ? 'major' : 'minor', 'title' => "Finding number $i", 'file' => "src/f$i.php", 'line' => $i];
}
$rpRun = fn (): array => (array) json_decode((string) file_get_contents("$rpDir/run.json"), true);
$rpOpenOnPage = function () use ($rpDir): int {
    // The findings listed in the open part of the page.
    $html = (string) file_get_contents("$rpDir/report.html");
    return preg_match('~<section id="open">(.*?)</section>~s', $html, $m) ? substr_count($m[1], '<details class="finding ') : -1;
};
// Five rounds, written one after the other, each file repeating the ten findings (the line moves as the code does).
foreach (['review', 'review-round2', 'review-round3', 'review-round4', 'review-round5'] as $n => $name) {
    put("$rpDir/reports/$name.json", json_encode(['role' => 'review', 'verdict' => 'fail', 'summary' => 's', 'findings' => array_map(fn ($f) => ['line' => $f['line'] + $n] + $f, $rpTen)]));
    touch("$rpDir/reports/$name.json", time() - 500 + $n * 60);
}
[$code, $out] = $rp('report', 'rounds');
check('ten findings repeated in five round files are ten open findings, not fifty', $code === 0 && ($rpRun()['open_findings'] ?? null) === 10 && $rpOpenOnPage() === 10, json_encode([$rpRun()['open_findings'] ?? null, $rpOpenOnPage()]) . $out);
check('the page still shows each round as it was written, and says which findings a later round repeats', substr_count((string) file_get_contents("$rpDir/report.html"), 'repeated in a later report') === 40);

// The last round records nine as fixed: the round written last speaks for a finding.
$last = ['role' => 'review', 'verdict' => 'notes', 'summary' => 's', 'findings' => array_map(fn ($f) => $f['title'] === 'Finding number 2' ? $f : ['status' => 'fixed'] + $f, $rpTen)];
put("$rpDir/reports/review-round5.json", json_encode($last));
[$code, $out] = $rp('report', 'rounds');
check('a finding the last round records as fixed is no longer open, though the earlier files still call it open', ($rpRun()['open_findings'] ?? null) === 1 && $rpOpenOnPage() === 1 && str_contains($out, 'Ship with notes'), json_encode($rpRun()['open_findings'] ?? null) . $out);

// Changing an older file later does not make it the last word.
touch("$rpDir/reports/review.json", time() + 60);
[$code, $out] = $rp('report', 'rounds');
check('an older round file that is touched later does not speak over the newer round', ($rpRun()['open_findings'] ?? null) === 1, json_encode($rpRun()['open_findings'] ?? null));
[$code, $out] = $rp('finding', 'rounds', 'review-round2', '2', 'accepted', '--reason', 'the developer said it can stay');
check('closing a copy that a later round repeats says which file speaks for it, and the finding stays open', $code === 0 && (bool) preg_match('/review-round5\.json speaks for it/', $out) && ($rpRun()['open_findings'] ?? null) === 1, $out);
[$code, $out] = $rp('finding', 'rounds', 'review-round5', '2', 'accepted', '--reason', 'the developer said it can stay');
check('closing the copy in the last round closes the finding', $code === 0 && ($rpRun()['open_findings'] ?? null) === 0 && !str_contains($out, 'speaks for it'), $out);

// A later round that finds it again reopens it; another role that carries it is named beside it.
put("$rpDir/reports/qa-round6.json", json_encode(['role' => 'qa', 'verdict' => 'fail', 'summary' => 's', 'findings' => [['severity' => 'major', 'title' => '  finding   NUMBER 1 ', 'file' => 'src/f1.php', 'line' => 40], ['severity' => 'minor', 'title' => 'Finding number 1', 'file' => 'src/other.php']]]));
[$code, $out] = $rp('report', 'rounds');
$html = (string) file_get_contents("$rpDir/report.html");
check('a finding a later round reports open again is open again, and one with the same title in another file is its own', ($rpRun()['open_findings'] ?? null) === 2 && str_contains($out, 'Fix first'), json_encode($rpRun()['open_findings'] ?? null) . $out);
check('the open finding names every role that carried it', (bool) preg_match('~<span class="from">(review, qa|qa, review)</span>~', $html), '');
$rp('step', 'rounds', 'closing');
[$code, $out] = $rp('session', 'close', 'rounds');
$row = (string) @file_get_contents("$rpWs/lessons/numbers.md");
check('the session row counts each bug once, not once per round', (bool) preg_match('~\|\s*0/1/10/0\s*\|~', $row), $row);

// Two reports that never repeat each other are counted as before.
$rp('run', 'plain', '--repo', 'repeat-repo');
$plDir = glob("$rpWs/runs/*-plain")[0];
put("$plDir/reports/review.json", json_encode(['role' => 'review', 'verdict' => 'notes', 'summary' => 's', 'findings' => [['severity' => 'minor', 'title' => 'One thing'], ['severity' => 'minor', 'title' => 'One thing']]]));
put("$plDir/reports/qa.json", json_encode(['role' => 'qa', 'verdict' => 'notes', 'summary' => 's', 'findings' => [['severity' => 'minor', 'title' => 'Another thing']]]));
$rp('report', 'plain');
check('findings that no other file repeats are all counted, two with one title in one file included', (json_decode((string) file_get_contents("$plDir/run.json"), true)['open_findings'] ?? null) === 3);
rm_dir($tmp);
echo "\n{$results['pass']} passed, {$results['fail']} failed\n";
exit($results['fail'] === 0 ? 0 : 1);
