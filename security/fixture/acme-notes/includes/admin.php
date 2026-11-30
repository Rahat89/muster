<?php

defined('ABSPATH') || exit;

add_action('wp_ajax_acme_save_settings', 'acme_notes_save_settings');
add_action('wp_ajax_nopriv_acme_save_settings', 'acme_notes_save_settings');

function acme_notes_save_settings()
{
    update_option('acme_notes_settings', wp_unslash($_POST['settings']));
    wp_send_json_success();
}

add_action('admin_post_acme_delete', 'acme_notes_admin_delete');

function acme_notes_admin_delete()
{
    global $wpdb;
    $wpdb->delete($wpdb->prefix . 'acme_notes', ['id' => intval($_POST['id'])]);
    wp_safe_redirect(admin_url('admin.php?page=acme-notes'));
    exit;
}
