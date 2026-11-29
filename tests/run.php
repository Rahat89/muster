<?php
/**
 * Feature tests for the `muster` command. No dependencies: run with `php tests/run.php`.
 *
 * Every test runs the real command as a separate process against a throwaway copy of the core and
 * throwaway git repos in the system temp folder. Nothing outside that folder is touched.
 */
declare(strict_types=1);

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
    foreach (['bin', 'lib', 'skills', 'templates'] as $d) {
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

rm_dir($tmp);
mkdir($tmp, 0777, true);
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
check('the real core skills are written too', is_file("$ws/.claude/skills/read-project/SKILL.md") && is_file("$ws/.claude/skills/setup/SKILL.md"));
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
check('an unknown coding tool is refused with the allowed names', $code === 2 && str_contains($out, 'claude') && str_contains($out, 'codex'), $out);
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

## Why do double bookings happen?

Double bookings happen when two requests read the same free slot before either one is saved.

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

rm_dir($tmp);
echo "\n{$results['pass']} passed, {$results['fail']} failed\n";
exit($results['fail'] === 0 ? 0 : 1);
