<?php
defined('ABSPATH') || exit;

final class BTL_Sandbox_Store
{
    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'btl_sandbox_orders';
    }

    // Explicit installation only; never run from a storefront request.
    public static function install(): void
    {
        if (!defined('WP_CLI') || !WP_CLI) {
            throw new RuntimeException('Sandbox schema requires WP-CLI.');
        }
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        $charset = $wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$table} (
            id char(36) NOT NULL,
            product_id bigint unsigned NOT NULL,
            quantity int unsigned NOT NULL,
            unit_price decimal(24,8) NOT NULL,
            currency varchar(12) NOT NULL,
            status varchar(20) NOT NULL,
            simulated_keys longtext NULL,
            simulated_events longtext NULL,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY status_created (status,created_at)
        ) {$charset};");
    }

    // Internal storage primitive. Not exposed to GraphQL or REST.
    public static function create(int $productId, int $quantity): string
    {
        if ($quantity < 1 || $quantity > self::simulatedAvailability()) {
            throw new InvalidArgumentException('Invalid sandbox quantity.');
        }
        $product = wc_get_product($productId);
        if (!$product || $product->get_status() !== 'publish'
            || !in_array($product->get_type(), ['simple', 'variation'], true)
            || $product->get_price() === '' || !is_numeric($product->get_price())
            || (float) $product->get_price() < 0) {
            throw new InvalidArgumentException('Invalid sandbox product.');
        }
        global $wpdb;
        $id = wp_generate_uuid4();
        $now = current_time('mysql', true);
        $result = $wpdb->insert(self::table(), [
            'id' => $id,
            'product_id' => $productId,
            'quantity' => $quantity,
            'unit_price' => wc_format_decimal($product->get_price(), 8),
            'currency' => get_woocommerce_currency(),
            'status' => 'pending',
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%s','%d','%d','%s','%s','%s','%s','%s']);
        if ($result !== 1) {
            throw new RuntimeException('Sandbox order could not be stored.');
        }
        return $id;
    }

    // Virtual stock is intentionally unlimited per product, capped per order.
    // No production inventory or reservation tables are accessed.
    public static function simulatedAvailability(): int
    {
        return 10;
    }

    public static function find(string $id): ?array
    {
        if (!wp_is_uuid($id, 4)) {
            return null;
        }
        global $wpdb;
        $table = self::table();
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE id = %s", $id
        ), ARRAY_A);
        if (!$row) {
            return null;
        }
        foreach (['simulated_keys', 'simulated_events'] as $field) {
            $row[$field] = json_decode($row[$field] ?? '[]', true) ?: [];
        }
        return $row;
    }

    // Atomic transition: no WooCommerce order, stock, key or notification hooks.
    public static function simulatePayment(string $id, bool $success): bool
    {
        global $wpdb;
        $table = self::table();
        $quantity = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT quantity FROM {$table} WHERE id = %s AND status = 'pending'", $id
        ));
        if ($quantity < 1 || $quantity > 10) {
            return false;
        }
        $keys = [];
        if ($success) {
            for ($i = 0; $i < $quantity; ++$i) {
                $keys[] = 'SANDBOX-NOT-REDEEMABLE-' . strtoupper(bin2hex(random_bytes(12)));
            }
        }
        return $wpdb->update($table, [
            'status' => $success ? 'completed' : 'failed',
            'simulated_keys' => wp_json_encode($keys),
            'simulated_events' => wp_json_encode($success ? [
                ['channel' => 'sms', 'status' => 'suppressed'],
                ['channel' => 'email', 'status' => 'suppressed'],
                ['channel' => 'admin', 'status' => 'simulated'],
                ['channel' => 'revalidation', 'status' => 'suppressed'],
            ] : []),
            'updated_at' => current_time('mysql', true),
        ], ['id' => $id, 'status' => 'pending'], ['%s','%s','%s','%s'], ['%s','%s']) === 1;
    }
}
