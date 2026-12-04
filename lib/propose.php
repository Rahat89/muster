<?php
/**
 * Propose a repo's setup lines and gates from its own files: the lock file says how to install, the
 * package and Composer scripts say what the checks are. Nothing is invented: a script the repo does not
 * have is never proposed, and nothing is written without --write.
 */
declare(strict_types=1);

namespace Muster;

/** Script names that are checks, with the level each runs at. */
const GATE_SCRIPTS = [
    'lint' => 'fast', 'lint:php' => 'fast', 'lint:js' => 'fast', 'lint:css' => 'fast', 'phpcs' => 'fast', 'cs' => 'fast', 'pint' => 'fast',
    'format:check' => 'fast', 'typecheck' => 'fast', 'type-check' => 'fast', 'types' => 'fast', 'tsc' => 'fast', 'phpstan' => 'fast',
    'stan' => 'fast', 'analyse' => 'fast', 'analyze' => 'fast', 'psalm' => 'fast', 'test' => 'fast', 'test:unit' => 'fast', 'unit' => 'fast',
    'test:integration' => 'full', 'integration' => 'full', 'build' => 'full', 'build:prod' => 'full',
];
const INSTALLS = [
    'pnpm' => ['pnpm install --frozen-lockfile', 'pnpm-lock.yaml'], 'yarn' => ['yarn install --frozen-lockfile', 'yarn.lock'],
    'bun' => ['bun install --frozen-lockfile', 'bun.lock'], 'npm' => ['npm ci', 'package-lock.json'],
];

function package_manager(string $dir): ?string
{
    foreach (['pnpm-lock.yaml' => 'pnpm', 'yarn.lock' => 'yarn', 'bun.lockb' => 'bun', 'bun.lock' => 'bun', 'package-lock.json' => 'npm'] as $file => $name) {
        if (is_file("$dir/$file")) {
            return $name;
        }
    }
    return null;
}

/** ['setup' => [[command, source]], 'gates' => [[name, level, run, source]], 'left' => [[script, why]], 'notes' => [...]] */
function proposal(string $dir): array
{
    $p = ['setup' => [], 'gates' => [], 'left' => [], 'notes' => []];
    $composer = is_file("$dir/composer.json") ? read_json("$dir/composer.json") : null;
    $package = is_file("$dir/package.json") ? read_json("$dir/package.json") : null;
    $both = $composer !== null && $package !== null;
    $browser = fn (string $name, string $command): bool => (bool) preg_match('/e2e|playwright|cypress|puppeteer|browser/i', "$name $command");

    if ($composer !== null) {
        $p['setup'][] = ['composer install', is_file("$dir/composer.lock") ? 'composer.lock' : 'composer.json (no composer.lock is committed)'];
        foreach ($composer['scripts'] ?? [] as $name => $command) {
            $text = is_array($command) ? implode(' && ', $command) : (string) $command;
            if (str_starts_with((string) $name, 'pre-') || str_starts_with((string) $name, 'post-')) {
                continue;
            }
            if ($browser((string) $name, $text)) {
                $p['left'][] = ["composer $name", 'a browser suite is run by the test step, never as a gate'];
            } elseif (isset(GATE_SCRIPTS[$name])) {
                $gate = $both && isset($package['scripts'][$name]) ? "php-$name" : (string) $name;
                $p['gates'][] = [$gate, GATE_SCRIPTS[$name], "composer $name", "composer.json scripts.$name", true];
            } else {
                $p['left'][] = ["composer $name", 'its name does not say it is a check'];
            }
        }
    }
    if ($package !== null) {
        $manager = package_manager($dir);
        if ($manager === null) {
            $p['notes'][] = 'package.json has no lock file beside it, so no install command is proposed: an install without a lock file is not repeatable.';
        } else {
            $p['setup'][] = INSTALLS[$manager];
        }
        $runner = $manager ?? 'npm';
        foreach ($package['scripts'] ?? [] as $name => $command) {
            $run = $name === 'test' ? "$runner test" : ($runner === 'npm' ? "npm run $name" : "$runner $name");
            if ($browser((string) $name, (string) $command)) {
                $p['left'][] = [$run, 'a browser suite is run by the test step, never as a gate'];
            } elseif (isset(GATE_SCRIPTS[$name])) {
                $gate = $both && isset($composer['scripts'][$name]) ? "js-$name" : (string) $name;
                $p['gates'][] = [$gate, GATE_SCRIPTS[$name], $run, "package.json scripts.$name", false];
            } elseif (!in_array($name, ['start', 'dev', 'serve', 'watch', 'preview'], true)) {
                $p['left'][] = [$run, 'its name does not say it is a check'];
            }
        }
        $deps = ($package['dependencies'] ?? []) + ($package['devDependencies'] ?? []);
        if (array_intersect(array_keys($deps), ['express', 'fastify', '@nestjs/core', 'koa', 'hono'])) {
            $node = isset($package['engines']['node']) ? "{$package['engines']['node']} (package.json engines.node)"
                : (is_file("$dir/.nvmrc") ? trim((string) file_get_contents("$dir/.nvmrc")) . ' (.nvmrc)' : 'not pinned: no engines.node and no .nvmrc. Ask the developer which version runs in production.');
            $p['notes'][] = 'This is a Node service.';
            $p['notes'][] = "Node version: $node";
            $p['notes'][] = 'Start command: ' . (isset($package['scripts']['start']) ? "{$package['scripts']['start']} (package.json scripts.start)" : 'not found: package.json has no "start" script');
            $p['notes'][] = 'A test site for it comes from the project\'s own commands ("env": {"up": ..., "down": ...}); the built-in site covers WordPress and Laravel.';
        }
    }
    if ($composer === null && $package === null) {
        $p['notes'][] = 'The repo has no composer.json and no package.json, so nothing can be proposed from scripts. Read its instruction files and Makefile.';
    }
    return $p;
}

function cmd_propose(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $repo = $opts['_'][0] ?? stop('which repo? muster propose <repo> [--write]', 2);
    $entry = repo_entry($config, (string) $repo) ?? stop("$repo is not a repo of this project. Repos: " . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
    $dir = "$ws/{$entry['path']}";
    if (!is_dir($dir)) {
        stop("$repo is not cloned at {$entry['path']}");
    }
    $p = proposal($dir);

    if (!empty($opts['write'])) {
        if (!empty($config['checks'][$repo]) || !empty($config['setup'][$repo])) {
            stop("$repo already has checks or setup lines in project/muster.json. They are yours: nothing was replaced. Edit them there.");
        }
        $config['setup'][$repo] = array_column($p['setup'], 0);
        $config['checks'][$repo] = array_map(fn ($g) => ['name' => $g[0], 'run' => $g[2], 'level' => $g[1]] + ($g[4] ? ['php' => true] : []), $p['gates']);
        save_config($ws, $config);
        out("written  project/muster.json: " . count($p['setup']) . " setup line(s) and " . count($p['gates']) . " gate(s) for $repo");
        out('Time each gate once and set its "timeout"; mark what only the hosted checks can run with "where"; then: muster check verify');
        return 0;
    }

    out("Proposed for $repo, from its own files. Nothing was written.");
    foreach ($p['notes'] as $note) {
        out($note);
    }
    out('');
    out('Setup (muster prepare):');
    foreach ($p['setup'] as [$command, $source]) {
        out(sprintf('  %-38s %s', $command, $source));
    }
    out($p['setup'] ? '' : "  nothing found\n");
    out('Gates (muster check):');
    foreach ($p['gates'] as [$name, $level, $run, $source]) {
        out(sprintf('  %-16s %-5s %-28s %s', $name, $level, $run, $source));
    }
    out($p['gates'] ? '' : "  nothing found\n");
    if ($p['left']) {
        // A large repo has dozens of scripts: one line per reason, not one per script.
        $byWhy = [];
        foreach ($p['left'] as [$run, $why]) {
            $byWhy[$why][] = $run;
        }
        foreach ($byWhy as $why => $runs) {
            out('Not proposed, ' . count($runs) . " ($why):");
            out('  ' . wordwrap(implode(', ', $runs), 110, "\n  "));
        }
        out('A script in these lists that is a check can be added by hand to "checks" in project/muster.json.');
        out('');
    }
    out("The levels are a first guess from the script names. Show this to the developer, then: muster propose $repo --write");
    return 0;
}
