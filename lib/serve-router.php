<?php
/**
 * Router for `muster serve`. It serves pages and images under runs/ and project/ of one workspace, to
 * this machine only, and nothing else: no listing, no dot files, no JSON, and never runs/env/, which
 * holds sign-in details and the database password.
 */
declare(strict_types=1);

$root = (string) getenv('MUSTER_SERVE_ROOT');
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
$types = ['html' => 'text/html; charset=utf-8', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'svg' => 'image/svg+xml', 'webp' => 'image/webp', 'css' => 'text/css; charset=utf-8'];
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
header('Content-Type: ' . $types[$extension]);
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'");
readfile($real);
return true;
