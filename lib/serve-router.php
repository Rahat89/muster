<?php
/**
 * Router for the page server (`muster serve`, and the one a report starts). It serves pages, Markdown,
 * images and films under runs/ and project/ of one workspace, to this machine only, and nothing else: no
 * listing, no dot files, no JSON, and never runs/env/, which holds sign-in details and the database password.
 */
declare(strict_types=1);

$root = (string) getenv('MUSTER_SERVE_ROOT');
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
if ($path === '/__muster') {
    // Which workspace this is, so two workspaces never hand out each other's addresses. Not the path itself.
    header('Content-Type: text/plain; charset=utf-8');
    echo 'muster ' . sha1($root) . "\n";
    return true;
}
$types = ['html' => 'text/html; charset=utf-8', 'md' => 'text/html; charset=utf-8', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif',
    'svg' => 'image/svg+xml', 'webp' => 'image/webp', 'css' => 'text/css; charset=utf-8', 'mp4' => 'video/mp4', 'webm' => 'video/webm'];
$real = realpath($root . $path);
$extension = strtolower(pathinfo((string) $real, PATHINFO_EXTENSION));
$inside = $real !== false && (str_starts_with($real, "$root/runs/") || str_starts_with($real, "$root/project/"));
$private = $real !== false && (str_starts_with($real, "$root/runs/env/") || preg_match('#/env/|/\.#', substr($real, strlen($root))));

if (!$inside || $private || !is_file($real) || !isset($types[$extension])) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not served.\n";
    return true;
}
header('X-Content-Type-Options: nosniff');
// No script runs on a served page but the two a page of Muster's carries, named by their hash.
require_once __DIR__ . '/reportpage.php';
header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; script-src " . \Muster\page_script_rule());
if ($extension === 'md') {
    if (array_key_exists('raw', $_GET)) {
        header('Content-Type: text/plain; charset=utf-8');
        readfile($real);
        return true;
    }
    require_once __DIR__ . '/work.php';
    require_once __DIR__ . '/project.php';
    header('Content-Type: text/html; charset=utf-8');
    echo \Muster\md_to_html((string) file_get_contents($real), substr($real, strlen($root) + 1));
    return true;
}
header('Content-Type: ' . $types[$extension]);
$size = filesize($real);
if (in_array($extension, ['mp4', 'webm'], true)) {
    // A browser seeks in a film by asking for a part of it.
    header('Accept-Ranges: bytes');
    if (preg_match('/^bytes=(\d*)-(\d*)$/', (string) ($_SERVER['HTTP_RANGE'] ?? ''), $m) && ($m[1] !== '' || $m[2] !== '')) {
        $start = $m[1] === '' ? max(0, $size - (int) $m[2]) : (int) $m[1];
        $end = $m[1] !== '' && $m[2] !== '' ? min((int) $m[2], $size - 1) : $size - 1;
        if ($start > $end || $start >= $size) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            return true;
        }
        http_response_code(206);
        header("Content-Range: bytes $start-$end/$size");
        header('Content-Length: ' . ($end - $start + 1));
        $handle = fopen($real, 'rb');
        fseek($handle, $start);
        $left = $end - $start + 1;
        while ($left > 0 && !feof($handle)) {
            $chunk = fread($handle, (int) min(65536, $left));
            echo $chunk;
            $left -= strlen($chunk);
        }
        fclose($handle);
        return true;
    }
}
header("Content-Length: $size");
readfile($real);
return true;
