<?php
defined('ABSPATH') || exit;

final class BTL_Sandbox_Store
{
    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'btl_sandbox_orders';
    }

    public static function inventoryTable(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'btl_sandbox_inventory';
    }

    public static function defaultStock(): int
    {
        return max(0, min(100000, (int) get_option('btl_sandbox_default_stock', 100)));
    }

    public static function availableBatch(array $ids): array
    {
        global $wpdb;
        static $memo = [];
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        $missing = array_diff($ids, array_keys($memo));
        $table = self::inventoryTable();
        foreach (array_chunk($missing, 400) as $chunk) {
            $slots = implode(',', array_fill(0, count($chunk), '%d'));
            $rows = $wpdb->get_results($wpdb->prepare("SELECT product_id, available FROM {$table} WHERE product_id IN ({$slots})", $chunk), ARRAY_A);
            if ($wpdb->last_error) throw new RuntimeException('Sandbox inventory unavailable.');
            foreach ($chunk as $id) $memo[$id] = self::defaultStock();
            foreach ($rows ?: [] as $row) $memo[(int)$row['product_id']] = (int)$row['available'];
        }
        return array_intersect_key($memo, array_flip($ids));
    }

    public static function stock(int $productId): array
    {
        global $wpdb;
        $table = self::inventoryTable();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE product_id = %d", $productId), ARRAY_A);
        if ($wpdb->last_error) throw new RuntimeException('Sandbox inventory unavailable.');
        return $row ?: ['product_id' => $productId, 'available' => self::defaultStock(), 'reserved' => 0, 'sold' => 0];
    }

    public static function setStock(int $productId, int $available): void
    {
        global $wpdb;
        $product = wc_get_product($productId);
        if (!$product || !in_array($product->get_type(), ['simple', 'variation'], true) || $available < 0 || $available > 100000) {
            throw new InvalidArgumentException('Invalid sandbox inventory.');
        }
        $table = self::inventoryTable();
        if ($wpdb->query($wpdb->prepare("INSERT INTO {$table} (product_id,available) VALUES (%d,%d) ON DUPLICATE KEY UPDATE available = VALUES(available)", $productId, $available)) === false) {
            throw new RuntimeException('Sandbox inventory update failed.');
        }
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
        ) ENGINE=InnoDB {$charset};");
        $inventory = self::inventoryTable();
        dbDelta("CREATE TABLE {$inventory} (
            product_id bigint unsigned NOT NULL,
            available int unsigned NOT NULL,
            reserved int unsigned NOT NULL DEFAULT 0,
            sold int unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (product_id)
        ) ENGINE=InnoDB {$charset};");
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
        $inventory = self::inventoryTable();
        if ($wpdb->query("START TRANSACTION") === false) throw new RuntimeException("Sandbox transaction failed.");
        try {
        if ($wpdb->query($wpdb->prepare("INSERT IGNORE INTO {$inventory} (product_id,available) VALUES (%d,%d)", $productId, self::defaultStock())) === false ||
            $wpdb->query($wpdb->prepare("UPDATE {$inventory} SET available = available - %d, reserved = reserved + %d WHERE product_id = %d AND available >= %d", $quantity, $quantity, $productId, $quantity)) !== 1) {
            throw new RuntimeException("Insufficient sandbox stock.");
        }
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
        if ($wpdb->query("COMMIT") === false) throw new RuntimeException("Sandbox commit failed.");
        return $id;
        } catch (Throwable $e) {
            $wpdb->query("ROLLBACK");
            throw $e;
        }
    }

    // Per-order quantity cap; actual availability is reserved atomically.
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

    public static function expirePending(): void
    {
        global $wpdb;
        $table = self::table();
        $lock = 'btl_sandbox_' . md5(DB_NAME . $wpdb->prefix);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) return;
        try {
        $ids = $wpdb->get_col($wpdb->prepare("SELECT id FROM {$table} WHERE status = 'pending' AND created_at <= %s ORDER BY created_at LIMIT 100", gmdate('Y-m-d H:i:s', time() - 1800)));
        foreach ($ids ?: [] as $id) self::simulatePayment($id, false, true);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    // Atomic transition: no WooCommerce order, stock, key or notification hooks.
    public static function simulatePayment(string $id, bool $success, bool $expire = false): bool
    {
        global $wpdb;
        $table = self::table();
        if ($wpdb->query("START TRANSACTION") === false) return false;
        try {
        $row = $wpdb->get_row($wpdb->prepare("SELECT product_id, quantity, created_at FROM {$table} WHERE id = %s AND status = 'pending' FOR UPDATE", $id), ARRAY_A);
        $quantity = (int) ($row["quantity"] ?? 0);
        if ($quantity < 1 || $quantity > 10) {
            throw new RuntimeException("Invalid sandbox order.");
        }
        $expired = strtotime($row["created_at"] . " UTC") <= time() - 1800;
        if ($expire && !$expired) throw new RuntimeException("Reservation still active.");
        if ($expired) { $success = false; $expire = true; }
        $keys = [];
        if ($success) {
            for ($i = 0; $i < $quantity; ++$i) {
                $keys[] = 'SANDBOX-NOT-REDEEMABLE-' . strtoupper(bin2hex(random_bytes(12)));
            }
        }
        $updated = $wpdb->update($table, [
            'status' => $expire ? 'expired' : ($success ? 'completed' : 'failed'),
            'simulated_keys' => wp_json_encode($keys),
            'simulated_events' => wp_json_encode($success ? [
                ['channel' => 'sms', 'status' => 'suppressed'],
                ['channel' => 'email', 'status' => 'suppressed'],
                ['channel' => 'admin', 'status' => 'simulated'],
                ['channel' => 'revalidation', 'status' => 'suppressed'],
            ] : []),
            'updated_at' => current_time('mysql', true),
        ], ['id' => $id, 'status' => 'pending'], ['%s','%s','%s','%s'], ['%s','%s']);
        $inventory = self::inventoryTable();
        $column = $success ? 'sold' : 'available';
        if ($updated !== 1 || $wpdb->query($wpdb->prepare("UPDATE {$inventory} SET reserved = reserved - %d, {$column} = {$column} + %d WHERE product_id = %d AND reserved >= %d", $quantity, $quantity, (int) $row['product_id'], $quantity)) !== 1) throw new RuntimeException('Sandbox settlement failed.');
        if ($wpdb->query('COMMIT') === false) throw new RuntimeException('Sandbox commit failed.');
        return !$expire;
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK');
            return false;
        }
    }
}
