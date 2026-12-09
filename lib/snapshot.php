<?php
/**
 * Snapshots of a WordPress test site: a site that is ready to test, brought back in seconds.
 *
 * A fresh site is clean, not ready: users, sign-in factors and the state under test take minutes to set
 * up, and when that is expensive a tester fakes it. A snapshot holds the database, the uploads and the
 * access file of a site, with the commit of each repo it was made at. They live in runs/env/snapshots of
 * the workspace, for every run to use.
 */
declare(strict_types=1);

namespace Muster;

function snapshot_dir(string $ws, string $name): string
{
    return "$ws/runs/env/snapshots/$name";
}

function check_snapshot_name(string $name): string
{
    return preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name) ? $name
        : stop(($name === '' ? 'which snapshot?' : "\"$name\" is not a snapshot name.") . ' A name is lower-case words and dashes, for example network-ready.', 2);
}

function snapshot_names(string $ws): array
{
    return array_map(fn ($f) => basename(dirname($f)), glob("$ws/runs/env/snapshots/*/meta.json") ?: []);
}

/** The sites the project file defines under "env": {"prepared": {<name>: {setup, roles, script, multisite}}}. */
function prepared_sites(array $env): array
{
    $sites = [];
    foreach ((array) ($env['prepared'] ?? []) as $name => $def) {
        check_snapshot_name((string) $name);
        foreach (['setup', 'roles'] as $list) {
            if (isset($def[$list]) && (!is_array($def[$list]) || array_filter($def[$list], fn ($l) => !is_string($l)))) {
                stop("\"$list\" of the prepared site $name in \"env\" is a list of lines, like \"after_install\"", 2);
            }
        }
        $kind = $def['multisite'] ?? null;
        $kind = $kind === true ? 'subdirectory' : $kind;
        if (!in_array($kind, [null, false, 'subdirectory', 'subdomain'], true)) {
            stop("\"multisite\" of the prepared site $name is false, \"subdirectory\" or \"subdomain\"", 2);
        }
        $sites[(string) $name] = ['setup' => array_values((array) ($def['setup'] ?? [])), 'roles' => array_values((array) ($def['roles'] ?? [])),
            'script' => isset($def['script']) ? (string) $def['script'] : null, 'multisite' => $kind];
    }
    return $sites;
}

/** The commit each repo of the project is at, as this run sees it (its own checkout, else the clone). */
function repo_heads(string $ws, array $config, string $runDir): array
{
    $run = read_json("$runDir/run.json");
    $heads = [];
    foreach ($config['repos'] ?? [] as $entry) {
        $dir = task_checkout($ws, $config, (string) $entry['name'], $run);
        [$code, $sha] = is_dir($dir) ? run(['git', 'rev-parse', 'HEAD'], $dir) : [1, ''];
        if ($code === 0) {
            $heads[$entry['name']] = $sha;
        }
    }
    return $heads;
}

/** The repos whose commit is no longer the one a snapshot was made at. */
function snapshot_moved(array $meta, array $heads): array
{
    return array_keys(array_filter((array) ($meta['commits'] ?? []), fn ($sha, $repo) => isset($heads[$repo]) && $heads[$repo] !== $sha, ARRAY_FILTER_USE_BOTH));
}

/** Run a shell line in the shared database's container with the password in the environment, never on the line. */
function db_shell(array $site, string $line, array $args = []): array
{
    return run(array_merge(['docker', 'exec', '-e', 'MYSQL_PWD=' . $site['password'], $site['db'], 'sh', '-c', $line, 'sh'], $args), null, 900);
}

function env_snapshot(string $ws, array $config, array $site, array $settings, string $runDir, string $name): array
{
    $dir = snapshot_dir($ws, $name);
    @mkdir($dir, 0777, true);
    [$code, $out] = db_shell($site, 'c=$(command -v mariadb-dump || command -v mysqldump) && "$c" --protocol=tcp -h127.0.0.1 -uroot --single-transaction --no-tablespaces "$1" > /tmp/muster-snapshot.sql', [$site['database']]);
    if ($code !== 0) {
        stop("the database could not be saved:\n" . substr($out, -600));
    }
    docker('cp', "{$site['db']}:/tmp/muster-snapshot.sql", "$dir/db.sql");
    db_shell($site, 'rm -f /tmp/muster-snapshot.sql');
    if (!is_file("$dir/db.sql") || filesize("$dir/db.sql") < 1000) {
        stop('the database dump came back empty, so no snapshot was made');
    }
    @unlink("$dir/uploads.tar");
    [$has] = docker('exec', $site['project'], 'test', '-d', '/var/www/html/wp-content/uploads');
    if ($has === 0) {
        docker('exec', $site['project'], 'tar', '-C', '/var/www/html/wp-content', '-cf', '/tmp/muster-uploads.tar', 'uploads');
        docker('cp', "{$site['project']}:/tmp/muster-uploads.tar", "$dir/uploads.tar");
        docker('exec', $site['project'], 'rm', '-f', '/tmp/muster-uploads.tar');
    }
    $access = is_file("$runDir/env/access.json") ? "$runDir/env/access.json" : "{$site['dir']}/access.json";
    is_file($access) ? copy($access, "$dir/access.json") : @unlink("$dir/access.json");
    write_json("$dir/meta.json", ['name' => $name, 'made' => date('c'), 'from_run' => basename($runDir), 'address' => $site['address'], 'host' => "{$site['host']}:{$site['port']}",
        'php' => $site['php'], 'wordpress' => $settings['wordpress'], 'multisite' => $settings['multisite'], 'commits' => repo_heads($ws, $config, $runDir)]);
    return ["saved    the snapshot $name: the database (" . round(filesize("$dir/db.sql") / 1048576, 1) . ' MB)' . (is_file("$dir/uploads.tar") ? ', the uploads' : '')
        . (is_file("$dir/access.json") ? ', the access file with its test users' : '') . '. It is in runs/env/snapshots, which is not committed.',
        "         Start a site from it: muster env up <slug> --from $name. Bring this one back to it: muster env restore " . basename($runDir) . " $name"];
}

function env_restore(string $ws, array $config, array $site, array $settings, string $runDir, string $name): array
{
    $dir = snapshot_dir($ws, $name);
    $meta = read_json("$dir/meta.json");
    if (($meta['multisite'] ?? false) !== $settings['multisite']) {
        $word = fn ($k): string => $k === false ? 'a single site' : "a $k network";
        stop("the snapshot $name is of " . $word($meta['multisite'] ?? false) . ', and this run\'s site is ' . $word($settings['multisite']) . '. Take the site down and start it from the snapshot: muster env up ' . basename($runDir) . " --from $name", 2);
    }
    $lines = [];
    docker('cp', "$dir/db.sql", "{$site['db']}:/tmp/muster-restore.sql");
    env_db_query($site, "DROP DATABASE IF EXISTS `{$site['database']}`");
    env_db_query($site, "CREATE DATABASE `{$site['database']}`");
    [$code, $out] = db_shell($site, 'c=$(command -v mariadb || command -v mysql) && "$c" --protocol=tcp -h127.0.0.1 -uroot "$1" < /tmp/muster-restore.sql; s=$?; rm -f /tmp/muster-restore.sql; exit $s', [$site['database']]);
    if ($code !== 0) {
        stop("the snapshot's database could not be loaded:\n" . substr($out, -600));
    }
    if (is_file("$dir/uploads.tar")) {
        docker('cp', "$dir/uploads.tar", "{$site['project']}:/tmp/muster-uploads.tar");
        docker('exec', $site['project'], 'sh', '-c', 'cd /var/www/html/wp-content && rm -rf uploads && tar -xf /tmp/muster-uploads.tar && chown -R ' . WP_UID . ' uploads; rm -f /tmp/muster-uploads.tar');
    }
    // The snapshot was made at another address: the stored one is replaced, read through the old address so
    // WordPress finds the site it is about to rename.
    $old = (string) ($meta['address'] ?? '');
    if ($old !== '' && $old !== $site['address']) {
        foreach ([[$old, $site['address']], [(string) ($meta['host'] ?? ''), "{$site['host']}:{$site['port']}"]] as $i => [$from, $to]) {
            if ($from === '' || $from === $to) {
                continue;
            }
            [$code, $out] = env_wp(['address' => $i === 0 ? $old : $site['address']] + $site, ['search-replace', $from, $to, '--all-tables', '--skip-plugins', '--skip-themes', '--report-changed-only']);
            if ($code !== 0) {
                stop("the snapshot was loaded, but its address could not be changed from $from to $to:\n" . substr($out, -600));
            }
        }
    }
    env_wp($site, ['cache', 'flush']);
    foreach ($settings['after_restore'] as $line) {
        [$code, $out] = env_wp($site, str_getcsv((string) $line, ' ', '"', '\\'));
        if ($code !== 0) {
            stop("the snapshot was loaded, but an \"after_restore\" line failed: wp $line\n" . substr($out, -600));
        }
    }
    if (is_file("$dir/access.json")) {
        $access = read_json("$dir/access.json");
        $access['address'] = $site['address'];
        $access['php'] = $site['php'];
        $access['from_snapshot'] = $name;
        write_json("{$site['dir']}/access.json", $access);
        write_json("$runDir/env/access.json", $access);
    }
    $lines[] = "restored PHP {$site['php']}  {$site['address']}  is the snapshot $name, made " . substr((string) ($meta['made'] ?? ''), 0, 10)
        . (is_file("$dir/access.json") ? '. Its test users are in ' . substr($runDir, strlen($ws) + 1) . '/env/access.json' : '');
    $moved = snapshot_moved($meta, repo_heads($ws, $config, $runDir));
    foreach ($moved as $repo) {
        $lines[] = "         $repo moved since the snapshot was made (" . substr((string) $meta['commits'][$repo], 0, 7) . '): stored data may be older than the code expects.'
            . ($settings['after_restore'] ? ' The "after_restore" lines were run.' : ' Name the migration under "after_restore" in "env", or make the snapshot again.');
    }
    return $lines;
}

function cmd_env_snapshots(string $ws, array $config, array $settings): int
{
    $names = snapshot_names($ws);
    out($names ? 'Snapshots (runs/env/snapshots):' : 'No snapshots yet. Save a ready site: muster env snapshot <slug> <name>');
    $heads = [];
    foreach ($config['repos'] ?? [] as $entry) {
        [$code, $sha] = is_dir("$ws/{$entry['path']}") ? run(['git', 'rev-parse', 'HEAD'], "$ws/{$entry['path']}") : [1, ''];
        if ($code === 0) {
            $heads[$entry['name']] = $sha;
        }
    }
    foreach ($names as $name) {
        $meta = read_json(snapshot_dir($ws, $name) . '/meta.json');
        $moved = snapshot_moved($meta, $heads);
        out(sprintf('  %-22s %s  %-22s %s', $name, substr((string) ($meta['made'] ?? ''), 0, 10), ($meta['multisite'] ?? false) === false ? 'single site' : $meta['multisite'] . ' network',
            $moved ? implode(', ', array_map(fn ($r) => "$r moved", $moved)) : 'the repos are where it was made'));
    }
    foreach ($settings['prepared'] as $name => $def) {
        if (!in_array($name, $names, true)) {
            out("  $name is defined in the project file and not built yet: muster env prepare $name");
        }
    }
    return 0;
}

/** Build a prepared site once: a throwaway site, the project's setup lines, its test users, a snapshot. */
function cmd_env_prepare(string $ws, array $config, array $settings, string $name): int
{
    $def = $settings['prepared'][$name] ?? stop(($name === '' ? 'which prepared site?' : "the project file defines no prepared site called $name.") . ' Defined under "env": {"prepared"}: ' . (implode(', ', array_keys($settings['prepared'])) ?: 'none'), 2);
    $slug = "prepare-$name";
    $dir = "$ws/runs/" . date('Y-m-d') . "-$slug";
    if (find_run($ws, $slug) !== null) {
        stop("a run called $slug already exists from an earlier attempt: look at it, take its site down (muster env down $slug) and remove its folder, then try again");
    }
    write_json("$dir/run.json", ['slug' => $slug, 'created' => date('c'), 'prepared' => true, 'repos' => []] + ($def['multisite'] !== null ? ['env_multisite' => $def['multisite']] : []));
    $muster = fn (string ...$args): array => run(array_merge([PHP_BINARY, core_dir() . '/bin/muster'], $args, ['--dir', $ws]), $ws, 1800);
    $fail = function (string $what, string $output) use ($muster, $slug, $dir): never {
        $muster('env', 'down', $slug);
        stop("the prepared site was not built: $what\n" . substr($output, -800) . "\nIts folder was kept for you to look at: " . basename($dir));
    };
    out("Building the prepared site $name: a site is started, set up, saved and stopped.");
    [$code, $out] = $muster('env', 'up', $slug);
    if ($code !== 0) {
        $fail('the site did not start', $out);
    }
    foreach ($def['setup'] as $line) {
        [$code, $out] = run(array_merge([PHP_BINARY, core_dir() . '/bin/muster', 'env', 'wp', $slug, '--dir', $ws, '--'], str_getcsv((string) $line, ' ', '"', '\\')), $ws, 900);
        if ($code !== 0) {
            $fail("a setup line failed: wp $line", $out);
        }
    }
    foreach ($def['roles'] as $role) {
        [$code, $out] = $muster('env', 'login', $slug, '--role', (string) $role);
        if ($code !== 0) {
            $fail("the test user for the role $role could not be made", $out);
        }
    }
    if ($def['script'] !== null) {
        // The project's own script: what no WP-CLI line can do, such as enrolling a sign-in factor through the
        // browser. It may add keys to the access file; the snapshot keeps them.
        $address = read_json("$dir/run.json")['env']['sites'] ?? [];
        $address = $address ? reset($address)['address'] : '';
        $code = run_logged($def['script'], $ws, "$dir/prepare.log", 1800, false, array_merge(getenv(), ['MUSTER_RUN' => $dir, 'MUSTER_SLUG' => $slug, 'MUSTER_ADDRESS' => $address, 'MUSTER_ACCESS' => "$dir/env/access.json"]));
        if ($code !== 0) {
            $fail("the project's script ended with exit $code", (string) @file_get_contents("$dir/prepare.log"));
        }
    }
    [$code, $out] = $muster('env', 'snapshot', $slug, $name);
    if ($code !== 0) {
        $fail('the snapshot could not be made', $out);
    }
    out(trim($out));
    [$code] = $muster('env', 'down', $slug);
    if ($code === 0 && !empty(read_json("$dir/run.json")['prepared'])) {
        foreach (files_in($dir) as $abs) {
            @unlink($abs);
        }
        foreach (array_reverse(glob("$dir/{,*/,*/*/,*/*/*/}", GLOB_BRACE | GLOB_ONLYDIR) ?: []) as $sub) {
            @rmdir($sub);
        }
        @rmdir($dir);
    }
    return 0;
}
