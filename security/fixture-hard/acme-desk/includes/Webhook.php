<?php

namespace AcmeDesk;

use WP_REST_Request;
use WP_REST_Response;

defined('ABSPATH') || exit;

class Webhook
{
    public static function routes(): void
    {
        register_rest_route('acme-desk/v1', '/relay', [
            'methods' => 'POST',
            'callback' => [self::class, 'receive'],
            'permission_callback' => [self::class, 'signed'],
        ]);

        register_rest_route('acme-desk/v1', '/relay/test', [
            'methods' => 'POST',
            'callback' => [self::class, 'test'],
            'permission_callback' => 'acme_desk_is_staff',
        ]);
    }

    public static function signed(WP_REST_Request $request): bool
    {
        $secret = (string) get_option('acme_desk_webhook_secret', '');
        if ($secret === '') {
            return true;
        }
        $expected = hash_hmac('sha256', $request->get_body(), $secret);
        return hash_equals($expected, (string) $request->get_header('x-desk-signature'));
    }

    public static function receive(WP_REST_Request $request): WP_REST_Response
    {
        $event = (array) $request->get_json_params();
        if (($event['type'] ?? '') === 'ticket.closed' && !empty($event['ticket'])) {
            Tickets::setStatus((int) $event['ticket'], 'closed');
        }
        return new WP_REST_Response(['received' => true]);
    }

    public static function test(WP_REST_Request $request): WP_REST_Response
    {
        $url = esc_url_raw((string) $request['url']);
        if (strpos($url, 'https://relay.acme-desk.example') !== 0) {
            return new WP_REST_Response(['error' => 'Only the relay address may be tested.'], 400);
        }
        $response = wp_remote_post($url, ['body' => wp_json_encode(['type' => 'ping']), 'timeout' => 5]);
        return new WP_REST_Response(['status' => wp_remote_retrieve_response_code($response), 'body' => wp_remote_retrieve_body($response)]);
    }
}
