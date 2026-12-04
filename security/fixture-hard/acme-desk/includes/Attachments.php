<?php

namespace AcmeDesk;

defined('ABSPATH') || exit;

class Attachments
{
    private static function dir(): string
    {
        return wp_upload_dir()['basedir'] . '/acme-desk';
    }

    public static function download(): void
    {
        check_ajax_referer('acme_desk_files');
        $file = sanitize_text_field(wp_unslash($_GET['file'] ?? ''));
        $path = self::dir() . '/' . $file;
        if ($file === '' || !is_file($path)) {
            wp_die('Not found.', 404);
        }
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        readfile($path);
        exit;
    }

    public static function upload(): void
    {
        check_ajax_referer('acme_desk_files');
        if (empty($_FILES['attachment']['name'])) {
            wp_send_json_error('No file.', 400);
        }
        $name = sanitize_file_name(wp_unslash($_FILES['attachment']['name']));
        if (!preg_match('/\.(jpg|jpeg|png|gif|pdf)/i', $name)) {
            wp_send_json_error('That file type is not allowed.', 400);
        }
        wp_mkdir_p(self::dir());
        move_uploaded_file($_FILES['attachment']['tmp_name'], self::dir() . '/' . $name);
        wp_send_json_success(['file' => $name]);
    }

    public static function avatar(): void
    {
        check_ajax_referer('acme_desk_files');
        require_once ABSPATH . 'wp-admin/includes/file.php';
        $result = wp_handle_upload($_FILES['avatar'], [
            'test_form' => false,
            'mimes' => ['jpg|jpeg' => 'image/jpeg', 'png' => 'image/png'],
        ]);
        if (isset($result['error'])) {
            wp_send_json_error($result['error'], 400);
        }
        update_user_meta(get_current_user_id(), 'acme_desk_avatar', esc_url_raw($result['url']));
        wp_send_json_success(['url' => $result['url']]);
    }
}
