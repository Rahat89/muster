<?php
/**
 * The built-in test environment (docs/ENV.md): a light WordPress site per task from official images.
 *
 *   one container per site      wordpress:<wp>-php<php>-apache
 *   one shared database         the image named in the config, one database per site
 *   WP-CLI                      wordpress:cli-<version>-php<php>, started for one command
 *
 * Everything started carries the labels muster.workspace and muster.run, so it can be found and removed
 * without a state file. Ports are bound to 127.0.0.1 only. Nothing here loads real data.
 */
declare(strict_types=1);

namespace Muster;

const MIN_PHP = '8.1';
const ENV_STACKS = ['wordpress', 'laravel'];
const ENV_PLACEHOLDERS = ['{db_host}', '{db_name}', '{db_user}', '{db_password}', '{address}'];
const MAIL_IMAGE = 'axllent/mailpit:v1.34.0';
const WP_UID = '33:33'; // www-data in the official Apache image; the CLI image must write as the same user

/** The workspace's id for Docker names and its database password, made once and kept under runs/. */
function env_secret(string $ws): array
{
    $file = "$ws/runs/env/secret.json";
    $secret = read_json($file);
    if (empty($secret['db_password']) || empty($secret['workspace_id'])) {
        $secret = ['workspace_id' => substr(hash('sha256', $ws), 0, 10), 'db_password' => bin2hex(random_bytes(16))];
        write_json($file, $secret);
    }
    return $secret;
}

function check_php_version(string $version): string
{
    if (!preg_match('/^\d+\.\d+$/', $version)) {
        stop("a PHP version is written as two numbers, for example 8.3; got \"$version\"", 2);
    }
    if (version_compare($version, MIN_PHP, '<')) {
        stop("PHP $version is below " . MIN_PHP . ', the lowest version Muster tests', 2);
    }
    return $version;
}

/**
 * The project's "env" block, checked and filled in. Stops with exit code 2 on anything unclear. With $run
 * (a task's run.json), a repo is mounted from the task's own checkout when the task has one.
 */
function env_settings(string $ws, array $config, ?array $run = null): array
{
    $env = $config['env'] ?? [];
    $stack = $env['stack'] ?? null;
    if (!in_array($stack, ENV_STACKS, true)) {
        stop('unknown stack in "env": ' . json_encode($stack) . '. Known stacks: ' . implode(', ', ENV_STACKS), 2);
    }
    $isWordPress = $stack === 'wordpress';
    $wp = (string) ($env['wordpress'] ?? '');
    if ($isWordPress && !preg_match('/^\d+\.\d+(\.\d+)?$/', $wp)) {
        stop('the WordPress version in "env" must be written out as an exact version (for example 6.8.3), not "' . $wp . '"', 2);
    }
    $php = array_values(array_map(fn ($v) => check_php_version((string) $v), (array) ($env['php'] ?? [])));
    if (!$php) {
        stop('"env" needs "php": one version or a list, ' . MIN_PHP . ' or newer', 2);
    }
    $database = (string) ($env['database'] ?? '');
    if (!preg_match('/^(mariadb|mysql):\d+(\.\d+)*$/', $database)) {
        stop('the database image in "env" must be written out with its version (for example mariadb:11.4), not "' . $database . '"', 2);
    }
    $multisite = $env['multisite'] ?? false;
    $multisite = $multisite === true ? 'subdirectory' : $multisite;
    if (!in_array($multisite, [false, 'subdirectory', 'subdomain'], true)) {
        stop('"multisite" in "env" is false, "subdirectory" or "subdomain"', 2);
    }
    $mounts = [];
    $folders = ['plugin' => 'plugins', 'theme' => 'themes', 'mu-plugin' => 'mu-plugins'];
    foreach ($env['mount'] ?? [] as $mount) {
        $repo = repo_entry($config, (string) ($mount['repo'] ?? ''));
        if ($repo === null) {
            stop('"mount" in "env" names ' . json_encode($mount['repo'] ?? null) . ', which is not a repo of this project. Repos: ' . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
        }
        $as = $mount['as'] ?? 'plugin';
        if (!isset($folders[$as])) {
            stop('a mount is "as": plugin, theme or mu-plugin', 2);
        }
        $slug = (string) ($mount['slug'] ?? $repo['name']);
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $slug)) {
            stop("a mount's slug may hold letters, digits, dot, dash and underscore; got \"$slug\"", 2);
        }
        $mounts[] = ['repo' => $repo['name'], 'from' => task_checkout($ws, $config, (string) $repo['name'], $run), 'to' => "/var/www/html/wp-content/{$folders[$as]}/$slug"];
    }
    if (!$isWordPress) {
        // A Laravel app is one repo, mounted as the app itself.
        $app = repo_entry($config, (string) ($env['app'] ?? ''));
        if ($app === null) {
            stop('"app" in "env" names ' . json_encode($env['app'] ?? null) . ', which is not a repo of this project. Repos: ' . implode(', ', array_column($config['repos'] ?? [], 'name')), 2);
        }
        $mounts = [['repo' => $app['name'], 'from' => task_checkout($ws, $config, (string) $app['name'], $run), 'to' => '/app']];
    }
    $dockerfile = null;
    if (isset($env['dockerfile'])) {
        $dockerfile = "$ws/" . ltrim((string) $env['dockerfile'], '/');
        if (!is_file($dockerfile)) {
            stop("the Dockerfile named in \"env\" does not exist: {$env['dockerfile']}", 2);
        }
        if (!preg_match('/^\s*FROM\s+\$\{?BASE_IMAGE\}?/m', (string) file_get_contents($dockerfile))) {
            stop("{$env['dockerfile']} must build on the official image Muster names: it needs the lines `ARG BASE_IMAGE` and `FROM \${BASE_IMAGE}`, so the versions in \"env\" still decide what runs.", 2);
        }
    }
    if (!preg_match('/^(\d+)-(\d+)$/', (string) ($env['ports'] ?? '8300-8399'), $m) || (int) $m[1] > (int) $m[2]) {
        stop('"ports" in "env" is a range such as 8300-8399', 2);
    }
    // A project's own settings for its app, for the names its config reads. Values may use placeholders.
    $extra = [];
    foreach ((array) ($env['environment'] ?? []) as $key => $value) {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $key)) {
            stop('a name in "environment" in "env" must be a variable name; got ' . json_encode((string) $key), 2);
        }
        if (preg_match_all('/\{([a-z_]+)\}/', (string) $value, $found) && array_diff($found[1], array_map(fn ($p) => trim($p, '{}'), ENV_PLACEHOLDERS))) {
            stop("unknown placeholder in \"environment\" for $key. The ones that exist: " . implode(', ', ENV_PLACEHOLDERS), 2);
        }
        $extra[(string) $key] = (string) $value;
    }
    // Hosts the site, and the WP-CLI beside it, see differently: a name mapped to an address ("hosts"), or a
    // live host a test must never reach ("block_hosts"), which goes nowhere.
    $hosts = [];
    foreach ((array) ($env['block_hosts'] ?? []) as $name) {
        $hosts[(string) $name] = '0.0.0.0';
    }
    foreach ((array) ($env['hosts'] ?? []) as $name => $address) {
        $hosts[(string) $name] = (string) $address;
    }
    foreach ($hosts as $name => $address) {
        if (!preg_match('/^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?$/', (string) $name) || filter_var($address, FILTER_VALIDATE_IP) === false) {
            stop('"hosts" in "env" maps a host name to an address, and "block_hosts" lists host names; got ' . json_encode([$name => $address]), 2);
        }
    }
    $wpcli = (string) ($env['wpcli'] ?? '2.12.0');
    if (!preg_match('/^\d+\.\d+\.\d+$/', $wpcli)) {
        stop('the WP-CLI version in "env" must be written out (for example 2.12.0)', 2);
    }
    return [
        'wordpress' => $wp, 'php' => $php, 'database' => $database, 'multisite' => $multisite, 'mounts' => $mounts,
        'plugins' => array_values((array) ($env['plugins'] ?? [])), 'after_install' => array_values((array) ($env['after_install'] ?? [])),
        'after_restore' => array_values((array) ($env['after_restore'] ?? [])), 'prepared' => prepared_sites($env),
        'ports' => [(int) $m[1], (int) $m[2]], 'max_sites' => max(1, (int) ($env['max_sites'] ?? 3)), 'wpcli' => $wpcli,
        'name' => (string) ($config['name'] ?? 'site'), 'stack' => $stack, 'dockerfile' => $dockerfile, 'mail' => !empty($env['mail']),
        'environment' => $extra, 'hosts' => $hosts,
        'serve' => (string) ($env['serve'] ?? 'php artisan serve --host=0.0.0.0 --port=8000'),
    ];
}

/** Names and values for one site: one run on one PHP version. */
function env_site(string $ws, string $runDir, array $settings, string $php, int $port): array
{
    $secret = env_secret($ws);
    $run = basename($runDir);
    $short = trim((string) preg_replace('/^\d{4}-\d{2}-\d{2}-/', '', $run), '-');
    $tag = 'php' . str_replace('.', '', $php);
    $host = $settings['multisite'] === 'subdomain' ? substr((string) preg_replace('/[^a-z0-9-]+/', '-', strtolower($short)), 0, 40) . '.localhost' : '127.0.0.1';
    return [
        'ws' => $ws, 'run' => $run, 'php' => $php, 'port' => $port, 'id' => $secret['workspace_id'], 'password' => $secret['db_password'],
        'project' => 'muster-' . $secret['workspace_id'] . '-' . substr((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($short)), 0, 30) . "-$tag",
        'database' => substr('wp_' . preg_replace('/[^a-z0-9]+/', '_', strtolower($short)), 0, 50) . "_$tag",
        'network' => 'muster-' . $secret['workspace_id'], 'db' => 'muster-' . $secret['workspace_id'] . '-db',
        'address' => "http://$host:$port", 'host' => $host, 'dir' => "$runDir/env/php$php",
        'base' => "wordpress:{$settings['wordpress']}-php$php-apache", 'cli' => "wordpress:cli-{$settings['wpcli']}-php$php",
        'image' => $settings['stack'] === 'laravel' ? "muster-{$secret['workspace_id']}-laravel:$tag"
            : ($settings['dockerfile'] !== null ? "muster-{$secret['workspace_id']}-site:$tag" : "wordpress:{$settings['wordpress']}-php$php-apache"),
        'stack' => $settings['stack'], 'mail' => 'muster-' . $secret['workspace_id'] . '-mail', 'hosts' => $settings['hosts'] ?? [],
    ];
}

function env_environment(array $site, array $extra = []): array
{
    if ($extra) {
        $fill = array_combine(ENV_PLACEHOLDERS, [$site['db'], $site['database'], 'root', $site['password'], $site['address']]);
        return array_map(fn ($v) => strtr($v, $fill), $extra) + env_environment($site);
    }
    if ($site['stack'] === 'laravel') {
        // Production settings on purpose: a check that passes only with debug on proves little.
        return [
            'APP_ENV' => 'production', 'APP_DEBUG' => 'false', 'APP_URL' => $site['address'],
            'APP_KEY' => 'base64:' . base64_encode(hash('sha256', 'app-key' . $site['password'], true)),
            'DB_CONNECTION' => 'mysql', 'DB_HOST' => $site['db'], 'DB_PORT' => '3306', 'DB_DATABASE' => $site['database'],
            'DB_USERNAME' => 'root', 'DB_PASSWORD' => $site['password'],
        ];
    }
    return [
        'WORDPRESS_DB_HOST' => $site['db'], 'WORDPRESS_DB_NAME' => $site['database'], 'WORDPRESS_DB_USER' => 'root',
        'WORDPRESS_DB_PASSWORD' => $site['password'], 'WORDPRESS_DEBUG' => '1',
        'WORDPRESS_CONFIG_EXTRA' => "define('WP_DEBUG_LOG', true); define('WP_DEBUG_DISPLAY', false); @ini_set('display_errors', '0');",
    ];
}

function env_compose(array $site, array $settings): string
{
    $q = fn (string $v): string => '"' . addcslashes($v, "\\\"") . '"';
    $labels = fn (string $pad, array $extra = []): string => implode("\n", array_map(
        fn ($k, $v) => "$pad$k: " . $q((string) $v),
        array_keys(['muster.workspace' => $site['id'], 'muster.run' => $site['run']] + $extra),
        array_values(['muster.workspace' => $site['id'], 'muster.run' => $site['run']] + $extra)
    ));
    $vars = env_environment($site, $settings['environment'] ?? []);
    $environment = implode("\n", array_map(fn ($k, $v) => "      $k: " . $q($v), array_keys($vars), $vars));
    $siteLabels = $labels('      ', ['muster.kind' => 'site', 'muster.php' => $site['php'], 'muster.address' => $site['address']]);
    if ($site['stack'] === 'laravel') {
        $context = core_dir() . '/templates/env';
        return "# Generated by `muster env up` for a Laravel app. The image is built on this machine from\n# $context/laravel.Dockerfile.\n"
            . "name: {$site['project']}\n"
            . "services:\n  app:\n    image: {$site['image']}\n    build:\n      context: $context\n      dockerfile: $context/laravel.Dockerfile\n      args:\n        PHP_VERSION: " . $q($site['php']) . "\n"
            . "    container_name: {$site['project']}\n    restart: \"no\"\n    working_dir: /app\n    command: [\"sh\", \"-c\", " . $q($settings['serve']) . "]\n"
            . "    ports:\n      - \"127.0.0.1:{$site['port']}:8000\"\n"
            . "    environment:\n$environment\n"
            . "    volumes:\n" . implode('', array_map(fn ($m) => "      - {$m['from']}:{$m['to']}\n", $settings['mounts']))
            . "    labels:\n$siteLabels\n"
            . "    networks:\n      - muster\n"
            . "networks:\n  muster:\n    external: true\n    name: {$site['network']}\n";
    }
    $image = "    image: {$site['image']}\n";
    if ($settings['dockerfile'] !== null) {
        $image .= "    build:\n      context: " . dirname($settings['dockerfile']) . "\n      dockerfile: {$settings['dockerfile']}\n      args:\n        BASE_IMAGE: " . $q($site['base']) . "\n";
    }
    $volumes = "      - html:/var/www/html\n" . implode('', array_map(fn ($m) => "      - {$m['from']}:{$m['to']}\n", $settings['mounts']));
    return "# Generated by `muster env up`. It can be started by hand: docker compose -f <this file> up -d\n"
        . "# The shared database ({$site['db']}) and the network ({$site['network']}) must exist first.\n"
        . "name: {$site['project']}\n"
        . "services:\n  wp:\n$image    container_name: {$site['project']}\n    restart: \"no\"\n"
        . "    ports:\n      - \"127.0.0.1:{$site['port']}:80\"\n"
        . "    environment:\n$environment\n"
        . "    volumes:\n$volumes"
        . (!empty($site['hosts']) ? "    extra_hosts:\n" . implode('', array_map(fn ($name, $address) => "      - \"$name:$address\"\n", array_keys($site['hosts']), $site['hosts'])) : '')
        . "    labels:\n$siteLabels\n"
        . "    networks:\n      - muster\n"
        . "volumes:\n  html:\n    labels:\n" . $labels('      ') . "\n"
        . "networks:\n  muster:\n    external: true\n    name: {$site['network']}\n";
}

function port_is_free(int $port): bool
{
    $socket = @stream_socket_server("tcp://127.0.0.1:$port", $errno, $error);
    if ($socket === false) {
        return false;
    }
    fclose($socket);
    return true;
}

function docker(string ...$args): array
{
    return run(array_merge(['docker'], $args));
}

function need_docker(): void
{
    [$code] = docker('info', '--format', '{{.ServerVersion}}');
    if ($code !== 0) {
        stop('Docker is not running. The built-in test environment needs it; start Docker and try again, or report the check as not tested.');
    }
}

/** The running sites of this workspace: [['name', 'run', 'php', 'address'], ...]. */
function env_running(string $id, ?string $run = null): array
{
    $filters = ['--filter', "label=muster.workspace=$id", '--filter', 'label=muster.kind=site'];
    if ($run !== null) {
        $filters[] = '--filter';
        $filters[] = "label=muster.run=$run";
    }
    [, $out] = run(array_merge(['docker', 'ps', '-a'], $filters, ['--format', '{{.Names}}|{{.Label "muster.run"}}|{{.Label "muster.php"}}|{{.Label "muster.address"}}|{{.State}}']));
    $sites = [];
    foreach (array_filter(explode("\n", $out)) as $line) {
        [$name, $r, $php, $address, $state] = explode('|', $line) + ['', '', '', '', ''];
        $sites[] = ['name' => $name, 'run' => $r, 'php' => $php, 'address' => $address, 'state' => $state];
    }
    return $sites;
}

/** The command that runs WP-CLI beside a site. It sees the same hosts as the site, so it cannot reach a host the site is kept from. */
function env_wp_command(array $site, array $args): array
{
    $cmd = ['docker', 'run', '--rm', '--network', $site['network'], '--volumes-from', $site['project'], '--user', WP_UID, '-e', 'HOME=/tmp'];
    foreach ((array) ($site['hosts'] ?? []) as $name => $address) {
        $cmd[] = '--add-host';
        $cmd[] = "$name:$address";
    }
    foreach (env_environment($site) as $k => $v) {
        $cmd[] = '-e';
        $cmd[] = "$k=$v";
    }
    return array_merge($cmd, [$site['cli'], 'wp', '--path=/var/www/html', "--url={$site['address']}"], $args);
}

function env_wp(array $site, array $args): array
{
    return run(env_wp_command($site, $args), null, 600);
}

function wait_until(callable $ready, int $seconds): bool
{
    $until = microtime(true) + $seconds;
    while (microtime(true) < $until) {
        if ($ready()) {
            return true;
        }
        usleep(700000);
    }
    return false;
}

function http_status(string $url): int
{
    $context = stream_context_create(['http' => ['timeout' => 10, 'ignore_errors' => true, 'follow_location' => 0]]);
    @file_get_contents($url, false, $context);
    return isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m) ? (int) $m[1] : 0;
}

function env_db_query(array $site, string $sql): array
{
    // Over TCP on purpose: while the image sets itself up for the first time it runs a temporary server
    // that answers on its socket only, and a database made then can be lost when the real server starts.
    // A MariaDB image has the client `mariadb`, a MySQL image has `mysql`: use the one that is there.
    return run(['docker', 'exec', $site['db'], 'sh', '-c', 'c=$(command -v mariadb || command -v mysql) && exec "$c" "$@"', 'sh', '--protocol=tcp', '-h127.0.0.1', '-uroot', '-p' . $site['password'], '-e', $sql], null, 60);
}

/** Install WordPress in a site whose database is empty. $fresh is false on a reset: the config file is already written. */
function env_install(array $site, array $settings, bool $fresh): void
{
    $base = ["--title={$settings['name']}", '--admin_user=muster_admin', '--admin_password=' . bin2hex(random_bytes(12)), '--admin_email=admin@example.test', '--skip-email'];
    if ($settings['multisite'] === false) {
        $steps = [array_merge(['core', 'install'], $base)];
    } else {
        $steps = [array_merge(['core', 'multisite-install'], $base, $settings['multisite'] === 'subdomain' ? ['--subdomains'] : [], $fresh ? [] : ['--skip-config'])];
    }
    foreach ($settings['plugins'] as $plugin) {
        [$slug, $version] = explode('@', (string) $plugin) + [1 => null];
        $steps[] = array_merge(['plugin', 'install', $slug, '--activate'], $version ? ["--version=$version"] : []);
    }
    foreach ($settings['after_install'] as $line) {
        $steps[] = str_getcsv((string) $line, ' ', '"', '\\');
    }
    foreach ($steps as $step) {
        [$code, $out] = env_wp($site, $step);
        if ($code !== 0) {
            stop('WP-CLI failed in the new site: wp ' . implode(' ', array_slice($step, 0, 2)) . "\n" . substr($out, -1200));
        }
    }
    if ($settings['multisite'] !== false && $fresh) {
        $sub = $settings['multisite'] === 'subdomain';
        $rules = "RewriteEngine On\nRewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\nRewriteBase /\nRewriteRule ^index\\.php$ - [L]\n"
            . ($sub ? "RewriteRule ^wp-admin$ wp-admin/ [R=301,L]\n" : "RewriteRule ^([_0-9a-zA-Z-]+/)?wp-admin$ $1wp-admin/ [R=301,L]\n")
            . "RewriteCond %{REQUEST_FILENAME} -f [OR]\nRewriteCond %{REQUEST_FILENAME} -d\nRewriteRule ^ - [L]\n"
            . ($sub ? "RewriteRule ^(wp-(content|admin|includes).*) $1 [L]\nRewriteRule ^(.*\\.php)$ $1 [L]\n" : "RewriteRule ^([_0-9a-zA-Z-]+/)?(wp-(content|admin|includes).*) $2 [L]\nRewriteRule ^([_0-9a-zA-Z-]+/)?(.*\\.php)$ $2 [L]\n")
            . "RewriteRule . index.php [L]\n";
        write_file("{$site['dir']}/htaccess", $rules);
        docker('cp', "{$site['dir']}/htaccess", "{$site['project']}:/var/www/html/.htaccess");
        docker('exec', $site['project'], 'chown', WP_UID, '/var/www/html/.htaccess');
    }
}

/**
 * The workspace's own Docker network. Docker hands out address ranges from a fixed pool, and a machine
 * with many networks runs out of them; then Muster asks for a small range of its own.
 */
function env_network(array $site): void
{
    [$has] = docker('network', 'inspect', $site['network']);
    if ($has === 0) {
        return;
    }
    $label = ['--label', 'muster.workspace=' . $site['id']];
    [$code, $out] = docker('network', 'create', ...$label, ...[$site['network']]);
    if ($code === 0) {
        return;
    }
    $start = hexdec(substr($site['id'], 0, 4)) % 200;
    for ($i = 0; $i < 40; $i++) {
        $subnet = '10.213.' . (($start + $i) % 256) . '.0/27';
        [$code] = docker('network', 'create', ...$label, ...['--subnet', $subnet, $site['network']]);
        if ($code === 0) {
            return;
        }
    }
    stop("Docker could not make a network for the test sites:\n" . substr($out, -400) . "\nUnused networks can be removed with `docker network prune`.");
}

function env_up_one(array $site, array $settings): void
{
    $id = $site['id'];
    env_network($site);
    [, $dbState] = docker('ps', '-a', '--filter', "name=^{$site['db']}$", '--format', '{{.State}}');
    $firstStart = $dbState === '';
    if ($dbState === '') {
        docker('volume', 'create', '--label', "muster.workspace=$id", $site['db']);
        [$code, $out] = docker('run', '-d', '--name', $site['db'], '--network', $site['network'], '--label', "muster.workspace=$id", '--label', 'muster.kind=db',
            '-e', 'MARIADB_ROOT_PASSWORD=' . $site['password'], '-e', 'MYSQL_ROOT_PASSWORD=' . $site['password'], '-v', "{$site['db']}:/var/lib/mysql", $settings['database']);
        if ($code !== 0) {
            stop("the shared database could not be started:\n" . substr($out, -800));
        }
    } elseif ($dbState !== 'running') {
        docker('start', $site['db']);
    }
    // A first start sets the database's files up, which a MySQL image was measured to take three minutes
    // for; a later start does not. A container that has exited will never answer, so the wait ends there.
    $limit = $firstStart ? 420 : 120;
    $exited = fn (): bool => trim(docker('ps', '-a', '--filter', "name=^{$site['db']}$", '--format', '{{.State}}')[1]) === 'exited';
    $ready = wait_until(fn () => env_db_query($site, 'SELECT 1')[0] === 0 || $exited(), $limit);
    if ($exited()) {
        [, $log] = docker('logs', '--tail', '6', $site['db']);
        stop("the shared database stopped while starting. Its last lines:\n" . substr($log, -600) . "\nRemove it and try again: muster env down --all");
    }
    if (!$ready) {
        stop("the shared database did not become ready in $limit seconds. See: docker logs {$site['db']}");
    }
    $made = fn (): bool => env_db_query($site, "CREATE DATABASE IF NOT EXISTS `{$site['database']}`")[0] === 0
        && str_contains(env_db_query($site, "SHOW DATABASES LIKE '{$site['database']}'")[1], $site['database']);
    if (!wait_until($made, 60)) {
        stop("the site's database could not be created in the shared database. See: docker logs {$site['db']}");
    }

    if ($settings['mail']) {
        env_mail($site, $settings, $site['ws']);
    }
    [$code, $out] = run(['docker', 'compose', '-f', "{$site['dir']}/compose.yml", 'up', '-d'], null, 1200);
    if ($code !== 0) {
        stop("the site could not be started:\n" . substr($out, -1200));
    }
    if ($site['stack'] === 'laravel') {
        env_app_setup($site, $settings);
        if (!wait_until(fn () => ($status = http_status($site['address'] . '/')) >= 200 && $status < 500, 120)) {
            stop("the app started but does not answer at {$site['address']}/. See: muster env logs");
        }
        return;
    }
    if (!wait_until(fn () => docker('exec', $site['project'], 'test', '-f', '/var/www/html/wp-config.php')[0] === 0, 180)) {
        stop("WordPress did not finish unpacking in 180 seconds. See: docker logs {$site['project']}");
    }
    if ($settings['mail']) {
        // WordPress sends through PHP's mail() by default, which the image cannot do. This must-use plugin
        // hands every message to the mail catcher instead.
        $plugin = "<?php\n// Generated by muster env: every message goes to the test mail catcher.\n"
            . "add_action('phpmailer_init', function (\$mailer) {\n    \$mailer->isSMTP();\n    \$mailer->Host = '{$site['mail']}';\n    \$mailer->Port = 1025;\n    \$mailer->SMTPAuth = false;\n    \$mailer->SMTPAutoTLS = false;\n});\n"
            . "add_filter('wp_mail_from', fn () => 'site@example.test');\n";
        write_file("{$site['dir']}/muster-mail.php", $plugin);
        docker('exec', '--user', WP_UID, $site['project'], 'mkdir', '-p', '/var/www/html/wp-content/mu-plugins');
        docker('cp', "{$site['dir']}/muster-mail.php", "{$site['project']}:/var/www/html/wp-content/mu-plugins/muster-mail.php");
    }
    env_install($site, $settings, true);
    if (!wait_until(fn () => http_status($site['address'] . '/wp-login.php') === 200, 60)) {
        stop("the site started but does not answer at {$site['address']}/wp-login.php. See: muster env logs");
    }
}

/** Run the project's setup lines inside a Laravel app's container. */
function env_app_setup(array $site, array $settings): void
{
    if (!wait_until(fn () => docker('exec', $site['project'], 'true')[0] === 0, 60)) {
        stop("the app's container did not start. See: docker logs {$site['project']}");
    }
    foreach ($settings['after_install'] as $line) {
        [$code, $out] = run(['docker', 'exec', $site['project'], 'sh', '-c', (string) $line], null, 900);
        if ($code !== 0) {
            stop("a setup line failed in the app: $line\n" . substr($out, -1200));
        }
    }
}

/** The shared mail catcher, started with the first site of a project that asks for it. */
function env_mail(array $site, array $settings, string $ws): void
{
    [, $state] = docker('ps', '-a', '--filter', "name=^{$site['mail']}$", '--format', '{{.State}}');
    if ($state === 'running') {
        return;
    }
    if ($state !== '') {
        docker('start', $site['mail']);
        return;
    }
    $port = null;
    for ($p = $settings['ports'][1]; $p >= $settings['ports'][0]; $p--) {
        if (port_is_free($p)) {
            $port = $p;
            break;
        }
    }
    [$code, $out] = docker('run', '-d', '--name', $site['mail'], '--network', $site['network'], '--label', "muster.workspace={$site['id']}", '--label', 'muster.kind=mail',
        '-p', "127.0.0.1:$port:8025", MAIL_IMAGE);
    if ($code !== 0) {
        stop("the mail catcher could not be started:\n" . substr($out, -600));
    }
    write_json("$ws/runs/env/mail.json", ['port' => $port, 'address' => "http://127.0.0.1:$port"]);
}

/**
 * One line per mount: the folder a site runs a repo from, and the commit it is at. With $compose (the
 * file a running site was started from), a mount whose folder is not in it is called out: the site still
 * runs the folder it was started with.
 */
function env_mount_lines(string $ws, array $settings, string $slug, ?string $compose = null): array
{
    $lines = [];
    foreach ($settings['mounts'] as $mount) {
        $rel = str_starts_with($mount['from'], "$ws/") ? substr($mount['from'], strlen($ws) + 1) : $mount['from'];
        $head = is_dir($mount['from']) ? head_state($mount['from']) : null;
        $lines[] = "mount    {$mount['repo']}: $rel" . ($head === null ? ' (the folder is not there)' : " @ {$head['short']}" . ($head['dirty'] ? ', with uncommitted changes' : ''));
        if ($compose !== null && !str_contains($compose, "- {$mount['from']}:{$mount['to']}\n")) {
            $lines[] = "         NOT what the running site uses: it was started from another folder, before this task had its own checkout of {$mount['repo']}. A result from this site says nothing about the task's change. Start it again: muster env down $slug, then muster env up $slug";
        }
    }
    return $lines;
}

function env_sites_of_run(string $ws, string $runDir, array $settings, ?string $onlyPhp): array
{
    $recorded = read_json("$runDir/run.json")['env']['sites'] ?? [];
    $sites = [];
    foreach ($recorded as $php => $info) {
        if ($onlyPhp === null || $onlyPhp === (string) $php) {
            $sites[(string) $php] = env_site($ws, $runDir, $settings, (string) $php, (int) $info['port']);
        }
    }
    return $sites;
}

/** The one site a command acts on: the PHP version asked for, or the first one this run has. */
function env_pick(string $ws, string $runDir, array $settings, array $opts): array
{
    $php = isset($opts['php']) ? check_php_version((string) $opts['php']) : null;
    $sites = env_sites_of_run($ws, $runDir, $settings, $php);
    if (!$sites) {
        stop('no site is running for this run' . ($php ? " on PHP $php" : '') . '. Start it with: muster env up ' . basename($runDir) . ($php ? " --php $php" : ''));
    }
    foreach ($settings['php'] as $version) {
        if (isset($sites[$version])) {
            return $sites[$version];
        }
    }
    return reset($sites);
}

function cmd_env_builtin(string $ws, array $config, string $action, array $opts): int
{
    // One run can be a network while the project's default is a single site: the run keeps its own kind.
    $ownRun = in_array($action, ['snapshots', 'prepare', 'doctor', 'list'], true) || !isset($opts['_'][1]) ? null : find_run($ws, (string) $opts['_'][1]);
    if ($ownRun !== null) {
        $kind = read_json("$ownRun/run.json")['env_multisite'] ?? null;
        if ($action === 'up' && isset($opts['multisite'])) {
            $kind = ['off' => false, 'subdirectory' => 'subdirectory', 'subdomain' => 'subdomain'][(string) $opts['multisite']] ?? stop('--multisite takes off, subdirectory or subdomain', 2);
        } elseif ($action === 'up' && isset($opts['from']) && $kind === null && is_file(snapshot_dir($ws, (string) $opts['from']) . '/meta.json')) {
            $kind = read_json(snapshot_dir($ws, (string) $opts['from']) . '/meta.json')['multisite'] ?? null;
        }
        if ($kind !== null) {
            $config['env']['multisite'] = $kind;
            $runData = read_json("$ownRun/run.json");
            if (($runData['env_multisite'] ?? null) !== $kind && $action === 'up') {
                $runData['env_multisite'] = $kind;
                write_json("$ownRun/run.json", $runData);
            }
        }
    }
    $settings = env_settings($ws, $config, $ownRun !== null ? read_json("$ownRun/run.json") : null);
    if ($action === 'snapshots') {
        return cmd_env_snapshots($ws, $config, $settings);
    }
    if ($action === 'prepare') {
        return cmd_env_prepare($ws, $config, $settings, (string) ($opts['_'][1] ?? ''));
    }
    if (in_array($action, ['snapshot', 'restore'], true) || ($action === 'up' && isset($opts['from']))) {
        if ($settings['stack'] !== 'wordpress') {
            stop('snapshots are built for the WordPress test site. For another stack, use the project\'s own way to save and load its data.', 2);
        }
        $snapName = check_snapshot_name((string) ($action === 'up' ? $opts['from'] : ($opts['_'][2] ?? '')));
        if ($action !== 'snapshot' && !is_file(snapshot_dir($ws, $snapName) . '/meta.json')) {
            $have = snapshot_names($ws);
            stop("no snapshot called $snapName. " . ($have ? 'Snapshots: ' . implode(', ', $have) : 'There are none yet: muster env snapshot <slug> <name>, or muster env prepare <name>'), 2);
        }
    }
    $secret = env_secret($ws);
    $id = $secret['workspace_id'];
    $slug = $opts['_'][1] ?? null;
    $rel = fn (string $path): string => substr($path, strlen($ws) + 1);

    if ($action === 'doctor') {
        [$dockerCode, $dockerVersion] = docker('info', '--format', '{{.ServerVersion}}');
        out('Docker:            ' . ($dockerCode === 0 ? "running, version $dockerVersion" : 'not running. Start it before `muster env up`.'));
        [$composeCode, $compose] = docker('compose', 'version', '--short');
        out('Docker Compose:    ' . ($composeCode === 0 ? $compose : 'not found'));
        [$lo, $hi] = $settings['ports'];
        $free = count(array_filter(range($lo, $hi), fn ($p) => port_is_free($p)));
        out("Ports $lo-$hi:  $free of " . ($hi - $lo + 1) . ' free');
        out('.localhost names:  ' . (gethostbyname('muster-check.localhost') === '127.0.0.1' ? 'resolve to this machine, so subdomain multisite can work' : 'do not resolve here, so subdomain multisite will not work'));
        $images = $settings['stack'] === 'wordpress' ? array_map(fn ($v) => "wordpress:{$settings['wordpress']}-php$v-apache", $settings['php']) : array_map(fn ($v) => "php:$v-cli", $settings['php']);
        foreach (array_merge([$settings['database']], $images, $settings['mail'] ? [MAIL_IMAGE] : []) as $image) {
            [$has] = $dockerCode === 0 ? docker('image', 'inspect', $image) : [1];
            out(str_pad("Image $image:", 19) . ' ' . ($has === 0 ? 'on this machine' : 'will be downloaded on first use'));
        }
        return $dockerCode === 0 && $composeCode === 0 ? 0 : 1;
    }

    if ($action === 'list') {
        need_docker();
        [, $out] = docker('ps', '-a', '--filter', 'label=muster.kind=site', '--format', '{{.Label "muster.run"}}|{{.Label "muster.php"}}|{{.Label "muster.address"}}|{{.State}}|{{.RunningFor}}|{{.Label "muster.workspace"}}');
        $rows = array_filter(explode("\n", $out));
        if (!$rows) {
            out('No test sites are running.');
        }
        foreach ($rows as $row) {
            [$run, $php, $address, $state, $age, $owner] = explode('|', $row) + ['', '', '', '', '', ''];
            out(sprintf('%-34s PHP %-4s %-30s %-9s %s%s', $run, $php, $address, $state, $age, $owner === $id ? '' : '  (another workspace)'));
        }
        return 0;
    }

    if ($action === 'down' && !empty($opts['all'])) {
        need_docker();
        foreach (['container' => ['ps', '-a', '-q'], 'volume' => ['volume', 'ls', '-q'], 'network' => ['network', 'ls', '-q']] as $kind => $list) {
            [, $ids] = run(array_merge(['docker'], $list, ['--filter', "label=muster.workspace=$id"]));
            foreach (array_filter(explode("\n", $ids)) as $one) {
                $kind === 'container' ? docker('rm', '-f', '-v', $one) : docker($kind, 'rm', $one);
            }
        }
        foreach (glob("$ws/runs/*/run.json") ?: [] as $file) {
            $run = read_json($file);
            if (isset($run['env'])) {
                unset($run['env']);
                write_json($file, $run);
            }
        }
        out('Removed every test site of this workspace, the shared database, their volumes and the network. Downloaded images are kept.');
        return 0;
    }

    if ($slug === null) {
        stop("which run? muster env $action <slug>", 2);
    }
    $runDir = find_run($ws, (string) $slug) ?? stop("no run called $slug under runs/. Create it with: muster run $slug", 2);
    $runFile = "$runDir/run.json";

    if ($action === 'up') {
        $wanted = !empty($opts['all-php']) ? $settings['php'] : [isset($opts['php']) ? check_php_version((string) $opts['php']) : $settings['php'][0]];
        foreach ($wanted as $php) {
            if (!in_array($php, $settings['php'], true)) {
                stop("PHP $php is not in this project's \"env\". Listed: " . implode(', ', $settings['php']), 2);
            }
        }
        $dry = !empty($opts['dry-run']);
        if (!$dry) {
            need_docker();
        }
        $recorded = read_json($runFile)['env']['sites'] ?? [];
        $taken = [];
        $plan = [];
        foreach ($wanted as $php) {
            $existing = $dry ? [] : array_filter(env_running($id, basename($runDir)), fn ($s) => $s['php'] === $php);
            if ($existing && isset($recorded[$php])) {
                $site = env_site($ws, $runDir, $settings, $php, (int) $recorded[$php]['port']);
                docker('start', $site['project']);
                out("PHP $php  {$site['address']}  (already running)");
                foreach (env_mount_lines($ws, $settings, (string) $slug, (string) @file_get_contents("{$site['dir']}/compose.yml")) as $line) {
                    out($line);
                }
                continue;
            }
            $port = null;
            for ($p = $settings['ports'][0]; $p <= $settings['ports'][1]; $p++) {
                if (!in_array($p, $taken, true) && port_is_free($p)) {
                    $port = $p;
                    break;
                }
            }
            if ($port === null) {
                stop("no free port in {$settings['ports'][0]}-{$settings['ports'][1]}. Stop a site with `muster env down <slug>`, or widen \"ports\".");
            }
            $taken[] = $port;
            $plan[$php] = env_site($ws, $runDir, $settings, $php, $port);
        }
        if (!$dry && $plan) {
            $running = array_filter(env_running($id), fn ($s) => $s['state'] === 'running');
            if (count($running) + count($plan) > $settings['max_sites']) {
                fwrite(STDERR, 'muster: this would run ' . (count($running) + count($plan)) . " sites, and max_sites is {$settings['max_sites']}. Running now:\n");
                foreach ($running as $s) {
                    fwrite(STDERR, "  {$s['run']}  PHP {$s['php']}  {$s['address']}\n");
                }
                fwrite(STDERR, "Stop one with `muster env down <slug>`, or raise \"max_sites\" in project/muster.json.\n");
                return 1;
            }
        }
        foreach ($plan as $php => $site) {
            write_file("{$site['dir']}/compose.yml", env_compose($site, $settings));
            if ($dry) {
                out("PHP $php  {$site['address']}  " . $rel("{$site['dir']}/compose.yml"));
                foreach (env_mount_lines($ws, $settings, (string) $slug) as $line) {
                    out($line);
                }
                continue;
            }
            env_up_one($site, $settings);
            $run = read_json($runFile);
            $run['env']['sites'][$php] = ['port' => $site['port'], 'address' => $site['address'], 'started' => date('c')];
            write_json($runFile, $run);
            out("PHP $php  {$site['address']}");
            foreach (env_mount_lines($ws, $settings, (string) $slug) as $line) {
                out($line);
            }
            if (isset($snapName)) {
                foreach (env_restore($ws, $config, $site, $settings, $runDir, $snapName) as $line) {
                    out($line);
                }
            }
        }
        if ($settings['mail']) {
            out('Mail catcher: ' . MAIL_IMAGE . ($dry ? ' (would be started with the first site)' : ', read it with `muster env mail ' . basename($runDir) . '`'));
        }
        if ($dry) {
            out('This was a dry run: the Compose files were written and nothing was started.');
        }
        return 0;
    }

    need_docker();

    if ($action === 'down') {
        $only = isset($opts['php']) ? check_php_version((string) $opts['php']) : null;
        $run = read_json($runFile);
        foreach (env_running($id, basename($runDir)) as $s) {
            if ($only !== null && $s['php'] !== $only) {
                continue;
            }
            $site = env_site($ws, $runDir, $settings, $s['php'], (int) ($run['env']['sites'][$s['php']]['port'] ?? 0));
            docker('rm', '-f', '-v', $s['name']);
            docker('volume', 'rm', "{$site['project']}_html");
            env_db_query($site, "DROP DATABASE IF EXISTS `{$site['database']}`");
            unset($run['env']['sites'][$s['php']]);
            out("removed  PHP {$s['php']}  {$s['address']}");
        }
        if (empty($run['env']['sites'])) {
            unset($run['env']);
        }
        write_json($runFile, $run);
        out('The shared database keeps running for the other sites. `muster env down --all` removes everything.');
        return 0;
    }

    $site = env_pick($ws, $runDir, $settings, $opts);

    if ($action === 'snapshot') {
        foreach (env_snapshot($ws, $config, $site, $settings, $runDir, $snapName) as $line) {
            out($line);
        }
        return 0;
    }
    if ($action === 'restore') {
        foreach (env_restore($ws, $config, $site, $settings, $runDir, $snapName) as $line) {
            out($line);
        }
        return 0;
    }
    if ($action === 'exec') {
        [$code, $output] = run(array_merge(['docker', 'exec', $site['project']], $opts['--'] ?? []), null, 900);
        out($output);
        return $code;
    }
    if ($action === 'mail') {
        $mail = read_json("$ws/runs/env/mail.json");
        if (!$settings['mail'] || empty($mail['address'])) {
            stop('this project\'s "env" does not have "mail": true, so no mail is caught.');
        }
        $data = json_decode((string) @file_get_contents($mail['address'] . '/api/v1/messages'), true);
        if (!is_array($data)) {
            stop("the mail catcher does not answer at {$mail['address']}");
        }
        foreach ($data['messages'] ?? [] as $message) {
            out(sprintf('%s  %s -> %s  %s', substr((string) ($message['Created'] ?? ''), 0, 19), $message['From']['Address'] ?? '?',
                implode(', ', array_column($message['To'] ?? [], 'Address')), $message['Subject'] ?? ''));
        }
        out(count($data['messages'] ?? []) . ' message(s) caught, for every site of this workspace. Web view: ' . $mail['address']);
        return 0;
    }
    if (in_array($action, ['wp', 'login'], true) && $settings['stack'] !== 'wordpress') {
        stop("env $action is for a WordPress site. This project's stack is {$settings['stack']}: use `muster env exec <slug> -- <command>`.", 2);
    }
    if ($action === 'wp') {
        [$code, $output] = env_wp($site, $opts['--'] ?? []);
        out($output);
        return $code;
    }
    if ($action === 'reset') {
        env_db_query($site, "DROP DATABASE IF EXISTS `{$site['database']}`");
        env_db_query($site, "CREATE DATABASE `{$site['database']}`");
        if ($settings['stack'] === 'laravel') {
            env_app_setup($site, $settings);
            out("PHP {$site['php']}  {$site['address']}  has an empty database again, and the setup lines were run.");
            return 0;
        }
        env_install($site, $settings, false);
        out("PHP {$site['php']}  {$site['address']}  is back to its state right after `env up`. Uploaded files are not removed.");
        return 0;
    }
    if ($action === 'logs') {
        [, $log] = docker('logs', '--tail', '60', $site['project']);
        out($log);
        [$has, $debug] = docker('exec', $site['project'], 'tail', '-n', '40', '/var/www/html/wp-content/debug.log');
        if ($has === 0 && $debug !== '') {
            out("--- wp-content/debug.log\n$debug");
        }
        return 0;
    }
    if ($action === 'login') {
        $role = (string) ($opts['role'] ?? 'administrator');
        if (!preg_match('/^[a-z_]+$/', $role)) {
            stop('a role is written in lower-case letters and underscores, for example editor', 2);
        }
        $user = "muster_$role";
        $password = bin2hex(random_bytes(12));
        [$exists] = env_wp($site, ['user', 'get', $user, '--field=ID']);
        [$code, $output] = $exists === 0
            ? env_wp($site, ['user', 'update', $user, "--user_pass=$password", '--skip-email'])
            : env_wp($site, ['user', 'create', $user, "$user@example.test", "--role=$role", "--user_pass=$password"]);
        if ($code !== 0) {
            stop("the user could not be made ready:\n" . substr(str_replace($password, '(hidden)', $output), -600));
        }
        $files = ["{$site['dir']}/access.json"];
        if ($site['php'] === $settings['php'][0]) {
            $files[] = "$runDir/env/access.json";
        }
        // The user goes under the role's key, where the kit looks. A key that holds another user (a prepared
        // site's own, with what its setup added) is never written over: this one then goes under its login name.
        $key = $role;
        $kept = null;
        foreach ($files as $file) {
            $access = read_json($file);
            $held = $access['users'][$role]['user'] ?? null;
            $key = $held === null || $held === $user ? $role : $user;
            $kept = $key === $role ? null : (string) $held;
            $access['address'] = $site['address'];
            $access['php'] = $site['php'];
            $access['users'][$key] = ['user' => $user, 'password' => $password, 'role' => $role] + (array) ($access['users'][$key] ?? []);
            write_json($file, $access);
        }
        out("User $user ($role) is ready on {$site['address']}. Its sign-in details are in " . $rel($files[count($files) - 1]) . " under users.$key, which is not committed."
            . ($kept !== null ? "\nusers.$role holds another user ($kept) and was left as it is. To sign in as $user, name its key: --role $key" : ''));
        return 0;
    }
    stop("unknown action: env $action. Use up, down, wp, exec, login, mail, reset, snapshot, restore, snapshots, prepare, logs, list or doctor.", 2);
}
