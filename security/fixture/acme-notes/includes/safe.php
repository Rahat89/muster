<?php

defined('ABSPATH') || exit;

function acme_notes_safe_list($owner)
{
    global $wpdb;
    return $wpdb->get_results($wpdb->prepare("SELECT * FROM {$wpdb->prefix}acme_notes WHERE owner = %d", (int) $owner));
}

function acme_notes_safe_banner()
{
    if (isset($_GET['msg'])) {
        echo '<p class="acme-msg">' . esc_html(sanitize_text_field(wp_unslash($_GET['msg']))) . '</p>';
    }
}

function acme_notes_safe_redirect()
{
    wp_safe_redirect(admin_url('admin.php?page=acme-notes'));
    exit;
}

add_action('rest_api_init', function () {
    register_rest_route('acme-notes/v1', '/settings', [
        'methods' => 'POST',
        'callback' => 'acme_notes_safe_settings',
        'permission_callback' => function () {
            return current_user_can('manage_options');
        },
    ]);
});

function acme_notes_safe_settings(WP_REST_Request $request)
{
    update_option('acme_notes_title', sanitize_text_field($request['title']));
    return new WP_REST_Response(['saved' => true]);
}
