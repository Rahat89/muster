<?php
/**
 * Security commands.
 *
 *   secrets status|guard|scan   an existing, pinned scanner (gitleaks) does the detecting
 *   audit leads|score|deps      pattern leads for a reviewer to prove or dismiss, and dependency audits
 *
 * Tools detect, models judge: nothing here decides that something is a vulnerability. A lead is a place
 * to look. A secret is never printed: the scanner is always run with its output redacted.
 */
declare(strict_types=1);

namespace Muster;

const GUARD_MARK = 'muster-secrets-guard';
const GUARD_LINE = 'gitleaks git --pre-commit --staged --redact --no-banner --verbose';
const LEAK_EXIT = 3;

function scanner_pin(): array
{
    return read_json(core_dir() . '/security/scanner.json');
}

/** The installed scanner's version, or null when it is not on the path. */
function scanner_version(): ?string
{
    [$code, $out] = run(['gitleaks', 'version']);
    return $code === 0 ? trim($out) : null;
}

function need_scanner(): string
{
    $version = scanner_version();
    if ($version === null) {
        $pin = scanner_pin();
        stop("the secret scanner is not installed. Muster uses {$pin['tool']} {$pin['version']}: {$pin['install']}");
    }
    return $version;
}

/** The folders to guard and scan: each cloned repo, and the workspace itself unless one repo was named. */
function security_targets(string $ws, array $config, ?string $only): array
{
    if ($only !== null && repo_entry($config, $only) === null) {
        stop("$only is not a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
    }
    $targets = [];
    foreach ($config['repos'] ?? [] as $repo) {
        if ($only !== null && $repo['name'] !== $only) {
            continue;
        }
        $targets[$repo['name']] = "$ws/{$repo['path']}";
    }
    if ($only === null) {
        $targets['workspace'] = $ws;
    }
    return $targets;
}

/** Where a repo stands with the commit guard. */
function guard_state(string $path): array
{
    if (!is_dir($path)) {
        return ['state' => 'missing'];
    }
    [$code, $gitDir] = run(['git', 'rev-parse', '--git-common-dir'], $path);
    if ($code !== 0) {
        return ['state' => 'not-git'];
    }
    $gitDir = str_starts_with($gitDir, '/') ? $gitDir : "$path/$gitDir";
    $hook = "$gitDir/hooks/pre-commit";
    [, $hooksPath] = run(['git', 'config', '--get', 'core.hooksPath'], $path);
    if ($hooksPath !== '') {
        $own = (str_starts_with($hooksPath, '/') ? $hooksPath : "$path/$hooksPath") . '/pre-commit';
        $covered = is_file($own) && str_contains((string) file_get_contents($own), 'gitleaks');
        return ['state' => 'hookspath', 'hooksPath' => $hooksPath, 'covered' => $covered, 'hook' => $hook];
    }
    if (!is_file($hook)) {
        return ['state' => 'none', 'hook' => $hook];
    }
    return ['state' => str_contains((string) file_get_contents($hook), GUARD_MARK) ? 'installed' : 'other', 'hook' => $hook];
}

function guard_script(): string
{
    $pin = scanner_pin();
    return "#!/bin/sh\n"
        . '# ' . GUARD_MARK . " v1: refuses a commit that adds a secret.\n"
        . "# It needs only gitleaks ({$pin['source']}). Delete this file to remove the guard.\n"
        . "if ! command -v gitleaks >/dev/null 2>&1; then\n"
        . "  echo \"commit refused: the secrets guard needs gitleaks, and it is not installed.\" >&2\n"
        . "  echo \"Install it ({$pin['source']}), or delete .git/hooks/pre-commit to remove the guard.\" >&2\n"
        . "  exit 1\n"
        . "fi\n"
        . GUARD_LINE . "\n"
        . "if [ \$? -ne 0 ]; then\n"
        . "  echo \"commit refused: a secret was found in the staged changes (shown above, redacted).\" >&2\n"
        . "  echo \"Take it out of the commit. If it was ever real, replace it at its source: removing it from the file is not enough.\" >&2\n"
        . "  exit 1\n"
        . "fi\n";
}

function cmd_secrets(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $args = $opts['_'] ?? [];
    $action = $args[0] ?? 'status';
    $only = $args[1] ?? null;
    $pin = scanner_pin();

    if ($action === 'status') {
        $version = scanner_version();
        out($version === null
            ? "Scanner:  {$pin['tool']} is not installed (pinned {$pin['version']}). {$pin['install']}"
            : "Scanner:  {$pin['tool']} $version found; pinned {$pin['version']}" . ($version === $pin['version'] ? '' : ' (the installed version differs)'));
        foreach (security_targets($ws, $config, $only) as $name => $path) {
            $g = guard_state($path);
            $text = match ($g['state']) {
                'installed' => 'guard installed',
                'none' => 'guard not installed',
                'other' => 'guard not installed (another pre-commit hook is there)',
                'hookspath' => "guard not active: core.hooksPath is set to {$g['hooksPath']}" . ($g['covered'] ? ', and that folder\'s pre-commit runs gitleaks' : ', and its pre-commit does not run gitleaks'),
                'missing' => 'not cloned',
                default => 'not a git repo',
            };
            out(str_pad($name, 24) . $text);
        }
        return $version === null ? 1 : 0;
    }

    $addedFile = "$ws/project/local-additions.json";
    if ($action === 'unguard') {
        $added = array_values(read_json($addedFile));
        foreach (security_targets($ws, $config, $only) as $name => $path) {
            $g = guard_state($path);
            if ($g['state'] === 'installed') {
                unlink($g['hook']);
                out(sprintf('%-10s%-24s%s', 'removed', $name, '.git/hooks/pre-commit'));
            } else {
                out(sprintf('%-10s%-24s%s', 'nothing', $name, 'no guard of Muster\'s is there'));
            }
            $added = array_values(array_filter($added, fn ($a) => ($a['repo'] ?? null) !== $name || ($a['what'] ?? null) !== 'secrets guard'));
        }
        if (is_file($addedFile)) {
            write_json($addedFile, $added);
        }
        return 0;
    }

    if ($action === 'guard') {
        need_scanner();
        if (mode_of($config) === 'vigilant' && empty($opts['yes'])) {
            foreach (security_targets($ws, $config, $only) as $name => $path) {
                out(sprintf('%-10s%-24s%s', 'offer', $name, 'an untracked pre-commit hook at .git/hooks/pre-commit that runs: ' . GUARD_LINE));
            }
            out('Nothing was installed. The hook changes no tracked file, but it changes the developer\'s checkout: it stops a commit');
            out('that holds a secret. In vigilant mode that needs the developer\'s yes: muster secrets guard --yes');
            out('It is recorded in project/local-additions.json, and `muster secrets unguard` removes it.');
            return 0;
        }
        foreach (security_targets($ws, $config, $only) as $name => $path) {
            $g = guard_state($path);
            switch ($g['state']) {
                case 'installed':
                    out(sprintf('%-10s%-24s%s', 'ok', $name, 'the guard is already in .git/hooks/pre-commit'));
                    break;
                case 'none':
                    write_file($g['hook'], guard_script());
                    chmod($g['hook'], 0755);
                    out(sprintf('%-10s%-24s%s', 'installed', $name, '.git/hooks/pre-commit'));
                    write_json($addedFile, array_merge(array_values(read_json($addedFile)), [['repo' => $name, 'what' => 'secrets guard', 'path' => '.git/hooks/pre-commit', 'date' => date('Y-m-d')]]));
                    break;
                case 'other':
                    out(sprintf('%-10s%-24s%s', 'skipped', $name, 'an existing hook that is not Muster\'s is at .git/hooks/pre-commit. Add this line to it: ' . GUARD_LINE));
                    break;
                case 'hookspath':
                    out(sprintf('%-10s%-24s%s', 'skipped', $name, $g['covered']
                        ? "core.hooksPath is set to {$g['hooksPath']}, and its pre-commit already runs gitleaks"
                        : "core.hooksPath is set to {$g['hooksPath']}, so git ignores .git/hooks. Add this line to that folder's pre-commit: " . GUARD_LINE));
                    break;
                default:
                    out(sprintf('%-10s%-24s%s', 'skipped', $name, $g['state'] === 'missing' ? 'not cloned' : 'not a git repo'));
            }
        }
        out('The guard lives in each repo\'s own .git folder: it is not committed, and it works without Muster.');
        return 0;
    }

    if ($action === 'scan') {
        need_scanner();
        $leaks = 0;
        $errors = 0;
        foreach (security_targets($ws, $config, $only) as $name => $path) {
            if (!is_dir($path)) {
                out(sprintf('%-6s%-24s%s', 'SKIP', $name, 'not cloned'));
                continue;
            }
            [$hasCommit] = run(['git', 'rev-parse', '--verify', '-q', 'HEAD'], $path);
            if ($hasCommit !== 0) {
                out(sprintf('%-6s%-24s%s', 'EMPTY', $name, 'no commits yet'));
                continue;
            }
            $report = "$ws/runs/security/secrets-$name.json";
            if (!is_dir(dirname($report))) {
                mkdir(dirname($report), 0777, true);
            }
            @unlink($report);
            [$code, $output] = run(['gitleaks', 'git', $path, '--redact', '--no-banner', '--log-level', 'error', '--report-format', 'json', '--report-path', $report, '--exit-code', (string) LEAK_EXIT]);
            if ($code === 0) {
                out(sprintf('%-6s%-24s%s', 'CLEAN', $name, 'full history'));
                continue;
            }
            if ($code !== LEAK_EXIT) {
                $errors++;
                out(sprintf('%-6s%-24s%s', 'ERROR', $name, "the scanner stopped with code $code: " . substr($output, 0, 300)));
                continue;
            }
            $found = read_json($report);
            $leaks += count($found);
            out(sprintf('%-6s%-24s%d finding%s  %s', 'LEAK', $name, count($found), count($found) === 1 ? '' : 's', substr($report, strlen($ws) + 1)));
            foreach ($found as $f) {
                out(sprintf('      %-28s %s:%s  commit %s  %s', $f['RuleID'] ?? '?', $f['File'] ?? '?', $f['StartLine'] ?? '?', substr((string) ($f['Commit'] ?? ''), 0, 8), $f['Date'] ?? ''));
            }
        }
        if ($leaks > 0) {
            out("$leaks match" . ($leaks === 1 ? '' : 'es') . ' from the scanner in git history. A match is not yet a confirmed secret: a test value or an example in a doc can match.');
            out('Check each one without copying its value anywhere. A real one stays in history after the file is deleted, so replace it at its source first.');
            out('A false alarm goes in that repo\'s .gitleaksignore by its fingerprint (in the report file), so it is not reported again.');
        }
        return $leaks > 0 || $errors > 0 ? 1 : 0;
    }

    stop("unknown action: secrets $action. Use status, guard, unguard or scan.", 2);
}

// ---------------------------------------------------------------- audit

function audit_rules(): array
{
    return read_json(core_dir() . '/security/rules.json')['rules'] ?? [];
}

/** The source files of a folder, relative paths, without third-party code and build output. */
function source_files(string $dir): array
{
    [$code, $listed] = run(['git', 'ls-files', '--cached', '--others', '--exclude-standard'], $dir);
    $files = $code === 0 && $listed !== '' ? explode("\n", $listed) : array_keys(files_in($dir));
    return array_values(array_filter($files, fn ($f) => !preg_match('~(^|/)(vendor|node_modules|build|dist|\.git)/|\.min\.(js|css)$~', $f)));
}

/** Places a reviewer should look: one entry per line that matches a rule. */
function find_leads(string $dir): array
{
    $rules = audit_rules();
    $leads = [];
    foreach (source_files($dir) as $file) {
        $path = "$dir/$file";
        $matching = array_filter($rules, fn ($r) => (bool) preg_match('~\.(' . implode('|', $r['ext']) . ')$~i', $file));
        if (!$matching || !is_file($path) || filesize($path) > 1048576) {
            continue;
        }
        // Tests, examples, docs and developer scripts are not shipped: their leads are kept, but apart.
        $area = preg_match('~(^|/)(tests?|specs?|__tests__|e2e|fixtures?|examples?|docs?|scripts)/|\.(test|spec)\.[a-z]+$~i', $file) ? 'test' : 'product';
        foreach (explode("\n", (string) file_get_contents($path)) as $n => $line) {
            foreach ($matching as $rule) {
                if (preg_match('~' . $rule['pattern'] . '~i', $line) && !(isset($rule['unless']) && preg_match('~' . $rule['unless'] . '~i', $line))) {
                    $leads[] = ['rule' => $rule['id'], 'area' => $area, 'file' => $file, 'line' => $n + 1, 'text' => mb_substr(trim($line), 0, 200), 'title' => $rule['title'], 'check' => $rule['check']];
                }
            }
        }
    }
    return $leads;
}

function cmd_audit(array $opts): int
{
    $args = $opts['_'] ?? [];
    $action = $args[0] ?? stop('which audit? Use: audit leads <repo>, audit deps <repo>, audit score', 2);

    if ($action === 'score') {
        $bad = false;
        foreach (['fixture' => 'acme-notes', 'fixture-hard' => 'acme-desk'] as $folder => $name) {
            $fixture = core_dir() . "/security/$folder";
            $expected = read_json("$fixture/expected.json");
            if (!$expected) {
                continue;
            }
            $leads = find_leads("$fixture/$name");
            $has = fn (array $p): bool => (bool) array_filter($leads, fn ($l) => $l['file'] === $p['file'] && $l['line'] === $p['line'] && $l['rule'] === ($p['rule'] ?? null));
            $forRules = array_values(array_filter($expected['planted'], fn ($p) => $p['found_by'] === 'rules'));
            $missed = array_values(array_filter($forRules, fn ($p) => !$has($p)));
            $found = count($forRules) - count($missed);
            $plantedAt = array_map(fn ($p) => "{$p['file']}:{$p['line']}", $expected['planted']);
            $onSafe = count(array_filter($leads, fn ($l) => in_array($l['file'], $expected['safe_files'], true)));
            $other = count(array_filter($leads, fn ($l) => !in_array("{$l['file']}:{$l['line']}", $plantedAt, true) && !in_array($l['file'], $expected['safe_files'], true)));
            $total = count($expected['planted']);
            out("Fixture security/$folder/$name: $total planted vulnerabilities.");
            out("  Pattern rules: $found of " . count($forRules) . ' planted items they are meant to find.');
            foreach ($missed as $p) {
                out("    missed  {$p['id']}  {$p['file']}:{$p['line']}  rule {$p['rule']}");
            }
            out("  Leads on the safe files: $onSafe.");
            out("  Other leads, on lines that are not planted: $other.");
            out('  Left for the reviewer (the security-audit skill): ' . ($total - count($forRules)) . " of $total planted items. No pattern can find them.");
            $bad = $bad || $missed || $onSafe > 0;
        }
        return $bad ? 1 : 0;
    }

    $ws = workspace_dir($opts);
    if ($action === 'record' || $action === 'records') {
        return cmd_audit_record($ws, $args);
    }
    $config = read_json("$ws/project/muster.json");
    $repo = $args[1] ?? stop("which repo? muster audit $action <repo>", 2);
    $entry = repo_entry($config, $repo) ?? stop("$repo is not a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
    $dir = $opts['dir-repo'] ?? "$ws/{$entry['path']}";
    if (!is_dir($dir)) {
        stop("folder not found: $dir");
    }
    $outDir = "$ws/runs/security";
    if (!is_dir($outDir)) {
        mkdir($outDir, 0777, true);
    }

    if ($action === 'leads') {
        $leads = find_leads($dir);
        usort($leads, fn ($a, $b) => [$a['area'], $a['file'], $a['line']] <=> [$b['area'], $b['file'], $b['line']]);
        write_json("$outDir/leads-$repo.json", ['repo' => $repo, 'scanned' => date('c'), 'leads' => $leads]);
        $product = array_values(array_filter($leads, fn ($l) => $l['area'] === 'product'));
        $perRule = array_count_values(array_column($product, 'rule'));
        arsort($perRule);
        foreach ($perRule as $rule => $count) {
            out(sprintf('%4d  %s', $count, $rule));
        }
        out(count($leads) . ' lead' . (count($leads) === 1 ? '' : 's') . " in $repo: " . count($product) . ' in product code (counted by rule above), ' . (count($leads) - count($product)) . " in tests, docs and developer scripts -> runs/security/leads-$repo.json");
        out('Leads are places to look, not findings. The security-audit skill proves or dismisses each one.');
        return 0;
    }

    if ($action === 'deps') {
        $ran = 0;
        $audits = [];
        if (is_file("$dir/composer.lock")) {
            $audits['composer'] = ['composer', 'audit', '--locked', '--format=json', '--no-interaction'];
        }
        foreach (['pnpm-lock.yaml' => ['pnpm', 'audit', '--json'], 'package-lock.json' => ['npm', 'audit', '--json']] as $lock => $command) {
            if (is_file("$dir/$lock") && !isset($audits['js'])) {
                $audits['js'] = $command;
            }
        }
        if (!$audits) {
            out("Nothing to audit in $repo: no composer.lock, pnpm-lock.yaml or package-lock.json.");
            return 0;
        }
        foreach ($audits as $kind => $command) {
            [$has] = run(['sh', '-c', 'command -v ' . escapeshellarg($command[0])]);
            if ($has !== 0) {
                out(sprintf('%-9s not run: %s is not installed', $kind, $command[0]));
                continue;
            }
            [, $output] = run($command, $dir);
            $file = "$outDir/deps-$repo-$kind.json";
            file_put_contents($file, $output . "\n");
            $data = json_decode($output, true);
            $ran++;
            if ($kind === 'composer' && is_array($data)) {
                $count = array_sum(array_map('count', $data['advisories'] ?? []));
                out(sprintf('%-9s %d advisor%s  %s', $kind, $count, $count === 1 ? 'y' : 'ies', substr($file, strlen($ws) + 1)));
            } elseif (is_array($data) && isset($data['metadata']['vulnerabilities'])) {
                $v = $data['metadata']['vulnerabilities'];
                out(sprintf('%-9s critical %d, high %d, moderate %d, low %d  %s', $command[0], $v['critical'] ?? 0, $v['high'] ?? 0, $v['moderate'] ?? 0, $v['low'] ?? 0, substr($file, strlen($ws) + 1)));
            } else {
                out(sprintf('%-9s ran, but its output could not be read as a summary. See %s', $command[0], substr($file, strlen($ws) + 1)));
            }
        }
        out('The audit asks the package registries about the versions in the lock files. Read the files for the details.');
        return 0;
    }

    stop("unknown action: audit $action. Use leads, deps, score, record or records.", 2);
}
