<?php

namespace AcmeDesk;

use WP_REST_Request;
use WP_REST_Response;

defined('ABSPATH') || exit;

class Rest
{
    public static function routes(): void
    {
        register_rest_route('acme-desk/v1', '/tickets', [
            [
                'methods' => 'GET',
                'callback' => [self::class, 'mine'],
                'permission_callback' => 'is_user_logged_in',
            ],
            [
                'methods' => 'POST',
                'callback' => [self::class, 'create'],
                'permission_callback' => 'is_user_logged_in',
            ],
        ]);

        register_rest_route('acme-desk/v1', '/tickets/(?P<id>\d+)', [
            'methods' => 'GET',
            'callback' => [self::class, 'show'],
            'permission_callback' => function () {
                return current_user_can('read');
            },
        ]);

        register_rest_route('acme-desk/v1', '/tickets/(?P<id>\d+)/status', [
            'methods' => 'POST',
            'callback' => [self::class, 'status'],
            'permission_callback' => 'acme_desk_is_staff',
        ]);

        register_rest_route('acme-desk/v1', '/staff/tickets', [
            'methods' => 'GET',
            'callback' => [self::class, 'queue'],
            'permission_callback' => 'acme_desk_is_staff',
        ]);
    }

    public static function mine(WP_REST_Request $request): WP_REST_Response
    {
        return new WP_REST_Response(Tickets::forUser(get_current_user_id(), (string) $request['orderby']));
    }

    public static function create(WP_REST_Request $request): WP_REST_Response
    {
        $subject = trim(wp_unslash((string) $request['subject']));
        if ($subject === '') {
            return new WP_REST_Response(['error' => 'A subject is needed.'], 400);
        }
        $id = Tickets::create(get_current_user_id(), $subject, (string) $request['body']);
        return new WP_REST_Response(['id' => $id], 201);
    }

    public static function show(WP_REST_Request $request): WP_REST_Response
    {
        $ticket = Tickets::find((int) $request['id']);
        if (!$ticket) {
            return new WP_REST_Response(['error' => 'Not found.'], 404);
        }
        return new WP_REST_Response($ticket);
    }

    public static function status(WP_REST_Request $request): WP_REST_Response
    {
        $ticket = Tickets::find((int) $request['id']);
        if (!$ticket) {
            return new WP_REST_Response(['error' => 'Not found.'], 404);
        }
        Tickets::setStatus((int) $ticket->id, (string) $request['status']);
        return new WP_REST_Response(['ok' => true]);
    }

    public static function queue(WP_REST_Request $request): WP_REST_Response
    {
        $status = sanitize_key((string) ($request['status'] ?: 'open'));
        return new WP_REST_Response(Tickets::search($status, (string) ($request['orderby'] ?: 'id'), (string) $request['direction']));
    }
}
