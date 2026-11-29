<?php
defined('ABSPATH') || exit;

final class BTL_Ticket_Replies
{
    private const READY_OPTION = 'btl_ticket_replies_table_ready';

    public static function table(): string { global $wpdb; return $wpdb->prefix . 'btl_ticket_replies'; }

    public static function boot(): void
    {
    }

    public static function maybe_install(): void
    {
        BTL_Helpers::ensureTable(self::READY_OPTION, [self::class, 'install']);
    }

    public static function install(): void
    {
        global $wpdb;
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        $sql = "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            ticket_id BIGINT UNSIGNED NOT NULL,
            author_id BIGINT UNSIGNED NOT NULL,
            author_role VARCHAR(20) NOT NULL DEFAULT 'customer',
            content TEXT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY  (id),
            KEY ticket_id (ticket_id)
        ) {$charset};";
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    public static function add(int $ticketId, int $authorId, string $role, string $content): int
    {
        global $wpdb;
        $inserted = $wpdb->insert(self::table(), [
            'ticket_id' => $ticketId,
            'author_id' => $authorId,
            'author_role' => $role,
            'content' => $content,
        ]);

        if ($inserted === false) {
            BTL_Helpers::logger('Ticket reply insert failed for ticket ' . $ticketId);
            return 0;
        }

        $replyId = (int) $wpdb->insert_id;
        if ($replyId > 0 && $role === 'staff') {
            do_action('btl_ticket_staff_reply_added', $ticketId, $replyId);
        }

        return $replyId;
    }

    public static function forTicket(int $ticketId): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM " . self::table() . " WHERE ticket_id=%d ORDER BY id ASC",
            $ticketId
        ), ARRAY_A);
    }

    public static function canonical(string $raw): string
    {
        $raw = sanitize_key($raw);
        if ($raw === '') {
            return 'open';
        }
        return $raw === 'answered' ? 'waiting_user' : $raw;
    }

    public static function bucket(string $raw): string
    {
        $status = self::canonical($raw);
        if ($status === 'waiting_user') {
            return 'answered';
        }
        if ($status === 'resolved' || $status === 'closed') {
            return 'closed';
        }
        return 'open';
    }

    public static function metaValues(string $bucket): array
    {
        return match ($bucket) {
            'open' => ['open', 'claimed', 'waiting_staff'],
            'answered' => ['waiting_user', 'answered'],
            'closed' => ['closed', 'resolved'],
            default => [sanitize_key($bucket)],
        };
    }

    public static function setStatus(int $ticketId, string $status): string
    {
        $status = self::canonical($status);
        update_post_meta($ticketId, 'ticket_status', $status);
        foreach ([10, 20, 50] as $limit) {
            BTL_Cache::delete('admin_open_tickets_' . $limit);
        }
        BTL_Cache::delete('admin_open_tickets_count');
        return $status;
    }

    public static function since(int $ticketId, int $afterId, int $limit = 50): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM " . self::table() . " WHERE ticket_id=%d AND id>%d ORDER BY id ASC LIMIT %d",
            $ticketId,
            max(0, $afterId),
            max(1, min($limit, 100))
        ), ARRAY_A) ?: [];
    }
}
