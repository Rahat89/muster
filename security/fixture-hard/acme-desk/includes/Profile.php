<?php

namespace AcmeDesk;

use WP_REST_Request;
use WP_REST_Response;

defined('ABSPATH') || exit;

class Profile
{
    public static function routes(): void
    {
        register_rest_route('acme-desk/v1', '/me', [
            [
                'methods' => 'GET',
                'callback' => [self::class, 'show'],
                'permission_callback' => 'is_user_logged_in',
            ],
            [
                'methods' => 'POST',
                'callback' => [self::class, 'update'],
                'permission_callback' => 'is_user_logged_in',
            ],
        ]);
    }

    public static function show(): WP_REST_Response
    {
        $id = get_current_user_id();
        return new WP_REST_Response([
            'phone' => get_user_meta($id, 'acme_desk_phone', true),
            'notify' => (bool) get_user_meta($id, 'acme_desk_notify', true),
        ]);
    }

    public static function update(WP_REST_Request $request): WP_REST_Response
    {
        $id = get_current_user_id();
        foreach ((array) $request->get_json_params() as $key => $value) {
            update_user_meta($id, sanitize_key($key), is_scalar($value) ? sanitize_text_field((string) $value) : $value);
        }
        return self::show();
    }
}
