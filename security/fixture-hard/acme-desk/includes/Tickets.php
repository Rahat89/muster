<?php

namespace AcmeDesk;

defined('ABSPATH') || exit;

class Tickets
{
    public static function find(int $id): ?object
    {
        global $wpdb;
        $table = acme_desk_table();
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id)) ?: null;
    }

    public static function forUser(int $userId, string $orderby = 'id'): array
    {
        global $wpdb;
        $table = acme_desk_table();
        $column = in_array($orderby, ['id', 'created_at', 'status'], true) ? $orderby : 'id';
        return $wpdb->get_results($wpdb->prepare("SELECT id, subject, status, created_at FROM {$table} WHERE user_id = %d ORDER BY {$column} DESC", $userId));
    }

    public static function search(string $status, string $orderby, string $direction): array
    {
        global $wpdb;
        $table = acme_desk_table();
        $direction = strtoupper($direction) === 'ASC' ? 'ASC' : 'DESC';
        $sql = $wpdb->prepare("SELECT * FROM {$table} WHERE status = %s", $status);
        $sql .= " ORDER BY {$orderby} {$direction}";
        return $wpdb->get_results($sql);
    }

    public static function create(int $userId, string $subject, string $body): int
    {
        global $wpdb;
        $wpdb->insert(acme_desk_table(), [
            'user_id' => $userId,
            'subject' => $subject,
            'body' => wp_kses_post($body),
            'status' => 'open',
            'created_at' => current_time('mysql', true),
        ]);
        return (int) $wpdb->insert_id;
    }

    public static function setStatus(int $id, string $status): void
    {
        global $wpdb;
        $wpdb->update(acme_desk_table(), ['status' => sanitize_key($status)], ['id' => $id]);
    }
}
