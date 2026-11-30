<?php

defined('ABSPATH') || exit;

add_action('rest_api_init', function () {
    register_rest_route('acme-notes/v1', '/notes/(?P<id>\d+)', [
        'methods' => 'DELETE',
        'callback' => 'acme_notes_rest_delete',
        'permission_callback' => '__return_true',
    ]);

    register_rest_route('acme-notes/v1', '/notes/(?P<id>\d+)', [
        'methods' => 'GET',
        'callback' => 'acme_notes_rest_get',
        'permission_callback' => 'is_user_logged_in',
    ]);
});

function acme_notes_rest_delete(WP_REST_Request $request)
{
    global $wpdb;
    $wpdb->delete($wpdb->prefix . 'acme_notes', ['id' => (int) $request['id']]);
    return new WP_REST_Response(['deleted' => true]);
}

function acme_notes_rest_get(WP_REST_Request $request)
{
    global $wpdb;
    $note = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}acme_notes WHERE id = %d", (int) $request['id']));
    return new WP_REST_Response($note);
}
