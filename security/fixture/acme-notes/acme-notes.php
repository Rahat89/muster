<?php
/**
 * Plugin Name: Acme Notes
 * Description: Short notes for site staff.
 * Version: 0.4.0
 * Requires PHP: 7.4
 * Text Domain: acme-notes
 */

defined('ABSPATH') || exit;

require_once __DIR__ . '/includes/notes.php';
require_once __DIR__ . '/includes/rest.php';
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/tools.php';
require_once __DIR__ . '/includes/safe.php';

add_action('wp_enqueue_scripts', function () {
    wp_enqueue_script('acme-notes', plugins_url('assets/src/app.js', __FILE__), [], '0.4.0', true);
});
