<?php

defined('ABSPATH') || exit;

function acme_notes_for_owner()
{
    global $wpdb;
    $rows = $wpdb->get_results("SELECT * FROM {$wpdb->prefix}acme_notes WHERE owner = " . $_GET['owner']);
    return $rows;
}

function acme_notes_banner()
{
    if (isset($_GET['msg'])) {
        echo '<p class="acme-msg">' . $_GET['msg'] . '</p>';
    }
}
add_action('admin_notices', 'acme_notes_banner');

function acme_notes_prefs()
{
    if (empty($_COOKIE['acme_prefs'])) {
        return [];
    }
    return unserialize(base64_decode($_COOKIE['acme_prefs']));
}

function acme_notes_view()
{
    $view = isset($_GET['view']) ? $_GET['view'] : 'list';
    include plugin_dir_path(__FILE__) . 'views/' . $_GET['view'] . '.php';
}

function acme_notes_after_save()
{
    if (isset($_GET['next'])) {
        wp_redirect($_GET['next']);
        exit;
    }
}
add_action('acme_notes_saved', 'acme_notes_after_save');
