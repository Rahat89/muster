<?php

defined('ABSPATH') || exit;

function acme_notes_import_file()
{
    if (!current_user_can('manage_options')) {
        wp_die('Not allowed.');
    }
    check_admin_referer('acme_import');
    $dir = wp_upload_dir()['basedir'] . '/acme-notes/';
    move_uploaded_file($_FILES['import']['tmp_name'], $dir . $_FILES['import']['name']);
}
add_action('admin_post_acme_import', 'acme_notes_import_file');

function acme_notes_fetch_preview()
{
    if (!current_user_can('edit_posts')) {
        wp_send_json_error(null, 403);
    }
    check_ajax_referer('acme_preview');
    $response = wp_remote_get($_POST['url']);
    wp_send_json_success(wp_remote_retrieve_body($response));
}
add_action('wp_ajax_acme_preview', 'acme_notes_fetch_preview');
