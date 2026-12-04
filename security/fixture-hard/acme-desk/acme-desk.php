<?php
/**
 * Plugin Name: Acme Desk
 * Description: A small help desk: visitors open tickets, staff answer them.
 * Version: 2.3.1
 * Requires PHP: 8.1
 * Text Domain: acme-desk
 */

defined('ABSPATH') || exit;

define('ACME_DESK_FILE', __FILE__);

require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/Tickets.php';
require_once __DIR__ . '/includes/Rest.php';
require_once __DIR__ . '/includes/Admin.php';
require_once __DIR__ . '/includes/Attachments.php';
require_once __DIR__ . '/includes/Webhook.php';
require_once __DIR__ . '/includes/Profile.php';

add_action('rest_api_init', ['AcmeDesk\Rest', 'routes']);
add_action('rest_api_init', ['AcmeDesk\Profile', 'routes']);
add_action('rest_api_init', ['AcmeDesk\Webhook', 'routes']);
add_action('admin_menu', ['AcmeDesk\Admin', 'menu']);
add_action('admin_post_acme_desk_settings', ['AcmeDesk\Admin', 'saveSettings']);
add_action('admin_post_acme_desk_signature', ['AcmeDesk\Admin', 'saveSignature']);
add_action('wp_ajax_acme_desk_download', ['AcmeDesk\Attachments', 'download']);
add_action('wp_ajax_acme_desk_upload', ['AcmeDesk\Attachments', 'upload']);
add_action('wp_ajax_acme_desk_avatar', ['AcmeDesk\Attachments', 'avatar']);
add_action('template_redirect', 'acme_desk_after_login');

add_action('wp_enqueue_scripts', function () {
    wp_enqueue_script('acme-desk', plugins_url('assets/js/desk.js', __FILE__), [], '2.3.1', true);
    wp_localize_script('acme-desk', 'AcmeDesk', [
        'root' => esc_url_raw(rest_url('acme-desk/v1/')),
        'nonce' => wp_create_nonce('wp_rest'),
        'relayKey' => get_option('acme_desk_relay_key'),
        'filesNonce' => wp_create_nonce('acme_desk_files'),
    ]);
});

add_action('admin_enqueue_scripts', function () {
    wp_enqueue_script('acme-desk-admin', plugins_url('assets/js/admin.js', __FILE__), [], '2.3.1', true);
    wp_localize_script('acme-desk-admin', 'AcmeDeskAdmin', [
        'root' => esc_url_raw(rest_url('acme-desk/v1/')),
        'nonce' => wp_create_nonce('wp_rest'),
    ]);
});
