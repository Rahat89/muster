<?php
/**
 * `muster scan`: facts about each cloned repo that a program can read without judging anything.
 * Every fact names the file it came from, so a card built on it can be checked.
 */
declare(strict_types=1);

namespace Muster;

function first_existing(string $repo, array $names): array
{
    return array_values(array_filter($names, fn ($n) => file_exists("$repo/$n")));
}

function glob_names(string $repo, string $pattern): array
{
    $found = glob("$repo/$pattern", GLOB_BRACE) ?: [];
    sort($found);
    return array_map(fn ($p) => substr($p, strlen($repo) + 1), $found);
}

function dir_size(string $path): int
{
    if (is_file($path)) {
        return (int) filesize($path);
    }
    $total = 0;
    foreach (files_in($path) as $abs) {
        $total += (int) filesize($abs);
    }
    return $total;
}

/** The header of a WordPress plugin or theme file: "Key: value" lines in the first 8 KB. */
function wp_header(string $file, array $keys): array
{
    $head = (string) file_get_contents($file, false, null, 0, 8192);
    $found = [];
    foreach ($keys as $key => $label) {
        if (preg_match('/^[ \t\/*#@]*' . preg_quote($label, '/') . ':[ \t]*(.+)$/mi', $head, $m)) {
            $found[$key] = trim(preg_replace('/\s*(?:\*\/|\?>).*/', '', $m[1]));
        }
    }
    return $found;
}

function scan_repo(string $repo): array
{
    $facts = ['stacks' => []];

    [$c1, $branch] = run(['git', 'rev-parse', '--abbrev-ref', 'HEAD'], $repo);
    [$c2, $commit] = run(['git', 'rev-parse', '--short', 'HEAD'], $repo);
    [, $remote] = run(['git', 'branch', '-r', '--format=%(refname:short)'], $repo);
    $facts['git'] = [
        'branch' => $c1 === 0 ? $branch : null,
        'commit' => $c2 === 0 ? $commit : null,
        'remote_branches' => count(array_filter(explode("\n", $remote), fn ($b) => $b !== '' && !str_ends_with($b, '/HEAD'))),
        'has_dev_branch' => (bool) preg_match('#^origin/dev$#m', $remote),
    ];

    $facts['instructions'] = [];
    foreach (['CLAUDE.md', 'AGENTS.md', 'GEMINI.md', '.claude', '.agents', '.codex', '.cursor', '.github/copilot-instructions.md'] as $name) {
        if (file_exists("$repo/$name")) {
            $facts['instructions'][$name] = dir_size("$repo/$name");
        }
    }

    if (is_file("$repo/composer.json")) {
        $c = read_json("$repo/composer.json");
        $require = ($c['require'] ?? []) + ($c['require-dev'] ?? []);
        $facts['composer'] = [
            'name' => $c['name'] ?? null,
            'type' => $c['type'] ?? null,
            'php' => $c['require']['php'] ?? null,
            'scripts' => array_keys($c['scripts'] ?? []),
            'packages' => count($require),
        ];
        $facts['stacks']['php'] = 'composer.json';
        if (isset($require['laravel/framework'])) {
            $facts['stacks']['laravel'] = 'composer.json requires laravel/framework ' . $require['laravel/framework'];
        }
        foreach (['pestphp/pest' => 'pest', 'phpunit/phpunit' => 'phpunit', 'phpstan/phpstan' => 'phpstan', 'squizlabs/php_codesniffer' => 'phpcs', 'wp-coding-standards/wpcs' => 'wpcs', 'laravel/pint' => 'pint'] as $package => $tool) {
            if (isset($require[$package])) {
                $facts['composer']['tools'][$tool] = $require[$package];
            }
        }
    }

    if (is_file("$repo/package.json")) {
        $p = read_json("$repo/package.json");
        $deps = ($p['dependencies'] ?? []) + ($p['devDependencies'] ?? []);
        $manager = null;
        foreach (['pnpm-lock.yaml' => 'pnpm', 'yarn.lock' => 'yarn', 'bun.lockb' => 'bun', 'bun.lock' => 'bun', 'package-lock.json' => 'npm'] as $file => $name) {
            if ($manager === null && is_file("$repo/$file")) {
                $manager = $name;
            }
        }
        $facts['package'] = [
            'name' => $p['name'] ?? null,
            'manager' => $manager,
            'node' => $p['engines']['node'] ?? (is_file("$repo/.nvmrc") ? trim((string) file_get_contents("$repo/.nvmrc")) : null),
            'scripts' => array_keys($p['scripts'] ?? []),
            'packages' => count($deps),
        ];
        $facts['stacks']['js'] = 'package.json';
        foreach (['typescript' => 'typescript', 'react' => 'react', 'vue' => 'vue', 'astro' => 'astro', 'next' => 'next', 'svelte' => 'svelte', '@wordpress/scripts' => 'wp-scripts', 'express' => 'node-service', 'fastify' => 'node-service', '@nestjs/core' => 'node-service'] as $package => $stack) {
            if (isset($deps[$package])) {
                $facts['stacks'][$stack] = "package.json has $package {$deps[$package]}";
            }
        }
    }

    foreach (glob_names($repo, '*.php') as $file) {
        $header = wp_header("$repo/$file", ['name' => 'Plugin Name', 'version' => 'Version', 'requires_php' => 'Requires PHP', 'requires_wp' => 'Requires at least', 'text_domain' => 'Text Domain', 'requires_plugins' => 'Requires Plugins']);
        if (isset($header['name'])) {
            $facts['wordpress']['plugin'] = $header + ['file' => $file];
            $facts['stacks']['wordpress-plugin'] = "$file has a Plugin Name header";
            $facts['stacks'] += ['php' => $file];
            break;
        }
    }
    if (is_file("$repo/style.css")) {
        $header = wp_header("$repo/style.css", ['name' => 'Theme Name', 'version' => 'Version']);
        if (isset($header['name'])) {
            $facts['wordpress']['theme'] = $header + ['file' => 'style.css'];
            $facts['stacks']['wordpress-theme'] = 'style.css has a Theme Name header';
        }
    }
    if (is_file("$repo/readme.txt")) {
        $header = wp_header("$repo/readme.txt", ['stable_tag' => 'Stable tag', 'tested' => 'Tested up to']);
        if ($header) {
            $facts['wordpress']['readme'] = $header + ['file' => 'readme.txt'];
        }
    }
    if (is_file("$repo/artisan")) {
        $facts['stacks'] += ['laravel' => 'artisan'];
    }
    foreach (['go.mod' => 'go', 'pyproject.toml' => 'python', 'requirements.txt' => 'python', 'Cargo.toml' => 'rust', 'Gemfile' => 'ruby'] as $file => $stack) {
        if (is_file("$repo/$file")) {
            $facts['stacks'] += [$stack => $file];
        }
    }
    ksort($facts['stacks']);

    $facts['tests'] = array_merge(
        first_existing($repo, ['phpunit.xml', 'phpunit.xml.dist', 'tests/Pest.php']),
        glob_names($repo, '{jest,vitest,playwright,cypress}.config.{js,cjs,mjs,ts}')
    );
    $facts['lint'] = array_merge(
        first_existing($repo, ['.phpcs.xml', '.phpcs.xml.dist', 'phpcs.xml', 'phpcs.xml.dist', 'phpstan.neon', 'phpstan.neon.dist', 'psalm.xml', 'pint.json', '.editorconfig', '.prettierrc', 'tsconfig.json', 'biome.json']),
        glob_names($repo, '{eslint.config.{js,cjs,mjs,ts},.eslintrc*,.prettierrc.*,.stylelintrc*}')
    );
    $facts['ci'] = glob_names($repo, '.github/workflows/*.{yml,yaml}');
    $facts['hooks'] = first_existing($repo, ['.husky', '.pre-commit-config.yaml', 'lefthook.yml', 'captainhook.json']);
    $facts['docs'] = first_existing($repo, ['README.md', 'readme.txt', 'CHANGELOG.md', 'changelog.txt', 'CONTRIBUTING.md', 'docs']);
    $facts['env_example'] = first_existing($repo, ['.env.example', '.env.sample', '.env.dist']);

    // Whether a build is repeatable: a lock file that is committed pins versions, one that is ignored does not.
    $facts['locks'] = ['committed' => [], 'ignored' => []];
    foreach (['composer.lock', 'package-lock.json', 'pnpm-lock.yaml', 'yarn.lock', 'bun.lock', 'bun.lockb'] as $lock) {
        [$tracked] = run(['git', 'ls-files', '--error-unmatch', $lock], $repo);
        [$ignored] = run(['git', 'check-ignore', '-q', $lock], $repo);
        if ($tracked === 0) {
            $facts['locks']['committed'][] = $lock;
        } elseif ($ignored === 0) {
            $facts['locks']['ignored'][] = $lock;
        }
    }

    return $facts;
}

function cmd_scan(array $opts): int
{
    $ws = workspace_dir($opts);
    $config = read_json("$ws/project/muster.json");
    $newest = 0;
    $newestRepo = '';
    foreach ($config['repos'] ?? [] as $repo) {
        $path = "$ws/{$repo['path']}";
        if (!is_dir($path)) {
            out("skipped  {$repo['name']}: not cloned at {$repo['path']}");
            continue;
        }
        $facts = ['repo' => $repo['name'], 'scanned' => date('c')] + scan_repo($path);
        write_json("$ws/project/scan/{$repo['name']}.json", $facts);
        out("scanned  {$repo['name']}: " . (implode(', ', array_keys($facts['stacks'])) ?: 'no known stack found') . " -> project/scan/{$repo['name']}.json");
        [$code, $stamp] = run(['git', 'log', '-1', '--format=%ct'], $path);
        if ($code === 0 && (int) $stamp > $newest) {
            $newest = (int) $stamp;
            $newestRepo = $repo['name'];
        }
    }
    foreach (verify_gates($ws, $config) as $problem) {
        out("warning  $problem");
    }
    foreach (habit_warnings($ws, $config) as $warning) {
        out("warning  $warning");
    }
    if (mode_of($config) === 'vigilant') {
        foreach (is_file("$ws/project/workflow.md") ? workflow_state($ws) : ['project/workflow.md' => 'missing'] as $section => $state) {
            if (in_array($state, ['unfilled', 'no source', 'missing'], true)) {
                out("warning  workflow profile: \"$section\" is $state (muster workflow)");
            }
        }
    }
    $handoff = "$ws/project/handoff.md";
    $allowed = (int) ($config['handoff_stale_days'] ?? 3);
    if (is_file($handoff) && $newest > 0) {
        $days = intdiv($newest - (int) filemtime($handoff), 86400);
        if ($days > $allowed) {
            out("warning  project/handoff.md is $days days older than the newest commit (in $newestRepo). A stale handoff is a defect: update it, or the next session starts from an old state.");
        }
    }
    return 0;
}
