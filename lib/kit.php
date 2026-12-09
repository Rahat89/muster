<?php
/**
 * The browser kit: a headless browser a QA role does not have to write each time.
 *
 * `muster shot` signs in to a run's test site with the user `muster env login` made, opens pages at the
 * widths asked for, and saves a screenshot of each with its HTTP status, title and console errors.
 * `muster walk` opens every screen under one admin menu and every tab on it. Both drive a browser the
 * script starts and closes itself; neither ever touches the developer's own browser, and neither submits
 * a form other than the sign-in.
 *
 * The scripts need one Node package, playwright-core, which `muster kit install` puts in runs/kit of the
 * workspace: nothing is added to a repo.
 */
declare(strict_types=1);

namespace Muster;

function kit_dir(string $ws): string
{
    return "$ws/runs/kit";
}

function kit_installed(string $ws): bool
{
    return is_file(kit_dir($ws) . '/node_modules/playwright-core/package.json');
}

/** True for an address that is this machine. A test never signs in anywhere else. */
function is_local_address(string $address): bool
{
    $host = strtolower((string) parse_url($address, PHP_URL_HOST));
    return in_array($host, ['127.0.0.1', 'localhost', '[::1]', '::1'], true) || str_ends_with($host, '.localhost');
}

function cmd_kit(array $opts): int
{
    $ws = workspace_dir($opts);
    $action = $opts['_'][0] ?? 'status';
    $dir = kit_dir($ws);
    if ($action === 'install') {
        if (installed_version(['npm', '--version']) === null) {
            stop('npm was not found. The browser kit needs Node: install it, then run muster kit install again.');
        }
        @mkdir($dir, 0777, true);
        if (!is_file("$dir/package.json")) {
            write_json("$dir/package.json", ['name' => 'muster-browser-kit', 'private' => true]);
        }
        out('Installing playwright-core into runs/kit (no browser is downloaded).');
        [$code, $output] = run(['npm', 'install', '--prefix', $dir, '--no-audit', '--no-fund', 'playwright-core'], $ws, 600);
        if ($code !== 0) {
            stop("npm could not install playwright-core:\n" . substr($output, -800));
        }
    } elseif ($action !== 'status') {
        stop("unknown action: kit $action. Use install, or nothing to see the state.", 2);
    }
    $node = installed_version(['node', '--version']);
    out('Node:     ' . ($node ?? 'not found'));
    out('Kit:      ' . (kit_installed($ws) ? 'installed in runs/kit' : 'not installed. Install it with: muster kit install'));
    [$state, $note] = find_browser();
    out("Browser:  $note");
    return $node !== null && kit_installed($ws) && $state === 'ok' ? 0 : 1;
}

/** `muster shot` and `muster walk`: check everything that can be checked here, then hand over to the script. */
function cmd_shot(array $opts, bool $walk = false): int
{
    $ws = workspace_dir($opts);
    $args = $opts['_'] ?? [];
    $word = $walk ? 'walk' : 'shot';
    $slug = (string) ($args[0] ?? stop($walk ? 'which run? muster walk <slug> --menu <page under wp-admin> [--role <role>]' : 'which run? muster shot <slug> [--role <role>] [--width <n>]... [--signed-out] <name>=<path>...', 2));
    $dir = find_run($ws, $slug) ?? stop("no run called $slug under runs/. Create it with: muster run $slug", 2);
    $accessFile = "$dir/env/access.json";
    $access = read_json($accessFile);
    $address = rtrim((string) ($opts['address'] ?? $access['address'] ?? read_json("$dir/run.json")['env']['address'] ?? ''), '/');
    if ($address === '') {
        stop("the run has no test site to look at. Start one: muster env up $slug, then muster env login $slug" . ' (or name a site on this machine with --address).');
    }
    if (!is_local_address($address)) {
        stop("$address is not on this machine. The kit signs in only to a test site here (127.0.0.1, localhost or a .localhost name).", 2);
    }
    $plain = !empty($opts['signed-out']);
    $role = (string) ($opts['role'] ?? 'administrator');
    if (!$plain && empty($access['users'][$role]['user'])) {
        stop("there is no test user for the role $role on this run's site. Make one: muster env login $slug --role $role (or --signed-out for a page that needs no sign-in).");
    }
    $url = function (string $path) use ($address, $plain): string {
        // A path from the site's root starts with a slash; anything else is a page of the admin.
        return str_starts_with($path, '/') ? $address . $path : ($plain ? "$address/$path" : "$address/wp-admin/$path");
    };
    $job = ['run' => $dir, 'kit' => kit_dir($ws), 'address' => $address, 'access' => $accessFile, 'role' => $plain ? 'signed out' : $role,
        'sign_in' => !$plain, 'wait' => max(0, (int) ($opts['wait'] ?? 0))];
    if ($walk) {
        $menu = (string) ($opts['menu'] ?? stop("which menu? muster walk $slug --menu <page under wp-admin, for example admin.php?page=my-plugin>", 2));
        $job += ['menu' => $url($menu), 'widths' => [1440], 'max' => max(1, (int) ($opts['max'] ?? 150))];
    } else {
        $pages = [];
        foreach (array_slice($args, 1) as $pair) {
            [$name, $path] = explode('=', (string) $pair, 2) + [1 => null];
            if ($path === null || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $name)) {
                stop("\"$pair\" is not <name>=<path>. The name is lower-case letters, digits and dashes; it names the screenshot.", 2);
            }
            $pages[] = ['name' => $name, 'url' => $url($path)];
        }
        if (!$pages) {
            stop("which pages? muster shot $slug <name>=<path>... A path is under wp-admin unless it starts with a slash: dash=index.php front=/", 2);
        }
        $widths = array_map('intval', (array) ($opts['width'] ?? [1440]));
        if (array_filter($widths, fn ($w) => $w < 200 || $w > 4000)) {
            stop('a width is a number of pixels between 200 and 4000', 2);
        }
        $job += ['pages' => $pages, 'widths' => $widths];
    }
    if (!kit_installed($ws)) {
        stop('the browser kit is not installed in this workspace. Install it once: muster kit install');
    }
    $node = getenv('MUSTER_KIT_NODE') ?: 'node';
    @mkdir("$dir/shots", 0777, true);
    $p = proc_open([$node, core_dir() . "/templates/kit/$word.mjs"], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $ws,
        array_merge(getenv(), ['MUSTER_KIT_JOB' => (string) json_encode($job, JSON_UNESCAPED_SLASHES)]));
    if (!is_resource($p)) {
        stop('node could not be started. The browser kit needs Node on the path.');
    }
    $rows = [];
    while (($line = fgets($pipes[1])) !== false) {
        $row = json_decode($line, true);
        if (is_array($row)) {
            $rows[] = $row;
        }
        out(rtrim($line));
    }
    $errors = trim((string) stream_get_contents($pipes[2]));
    $code = proc_close($p);
    if ($code !== 0 && $errors !== '') {
        fwrite(STDERR, substr($errors, -1200) . "\n");
    }
    // The screenshots as the report files want them, so nobody copies a path by hand.
    $file = "$dir/shots/shots.json";
    $entries = [];
    foreach (read_json($file) as $entry) {
        $entries[(string) ($entry['file'] ?? '')] = $entry;
    }
    foreach ($rows as $row) {
        if (!empty($row['file']) && is_file("$dir/{$row['file']}")) {
            $entries[$row['file']] = ['file' => $row['file'], 'caption' => "{$row['width']} px, {$row['role']}: " . trim((string) ($row['title'] ?? '')) . (isset($row['state']) ? " ({$row['state']})" : '')
                . (($row['status'] ?? 200) >= 400 ? ", HTTP {$row['status']}" : '')];
        }
    }
    if ($entries) {
        write_json($file, array_values($entries));
    }
    $bad = array_filter($rows, fn ($r) => (int) ($r['status'] ?? 0) >= 400 || !empty($r['error']));
    $shots = count(array_filter($rows, fn ($r) => !empty($r['file'])));
    $rel = substr($dir, strlen($ws) + 1);
    out("$shots screenshot" . ($shots === 1 ? '' : 's') . " in $rel/shots. Their report entries (file and caption) are in $rel/shots/shots.json: copy the ones a finding or a pass rests on into the report's \"shots\".");
    if ($bad) {
        out(count($bad) . ' answered with an error or a status of 400 or more.');
    }
    return $code !== 0 || $bad ? 1 : 0;
}
