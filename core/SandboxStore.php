<?php
defined('ABSPATH') || exit;

final class BTL_Sandbox_Store
{
    private const SCHEMA_VERSION = 2;
    private const MAX_QUANTITY = 10;
    private const RESERVATION_SECONDS = 1800;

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

    public static function ready(): bool
    {
        return (int) get_option('btl_sandbox_schema_version', 0) === self::SCHEMA_VERSION;
    }

    public static function lockName(string $scope): string
    {
        global $wpdb;
        return 'btl_sandbox_' . md5(DB_NAME . $wpdb->prefix) . $scope;
    }

    public static function acquireWriteLock(): bool
    {
        global $wpdb;
        return (int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', self::lockName(''))) === 1;
    }

    public static function releaseWriteLock(): void
    {
        global $wpdb;
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::lockName('')));
    }

    // Only call under the matching write or GraphQL rate lock.
    public static function consumeRate(string $option, int $limit): bool
    {
        $window = (int) floor(time() / 60);
        $rate = get_option($option, []);
        $count = (int) (($rate['window'] ?? 0) === $window ? ($rate['count'] ?? 0) : 0);
        return $count < $limit && update_option($option, ['window' => $window, 'count' => $count + 1], false);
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
        $default = self::defaultStock();
        foreach (array_chunk($missing, 400) as $chunk) {
            $slots = implode(',', array_fill(0, count($chunk), '%d'));
            $rows = $wpdb->get_results($wpdb->prepare("SELECT product_id, available FROM {$table} WHERE product_id IN ({$slots})", $chunk), ARRAY_A);
            if ($wpdb->last_error) throw new RuntimeException('Sandbox inventory unavailable.');
            foreach ($chunk as $id) $memo[$id] = $default;
            foreach ($rows ?: [] as $row) $memo[(int) $row['product_id']] = (int) $row['available'];
        }
        return array_intersect_key($memo, array_flip($ids));
    }

    public static function setStock(int $productId, int $available): void
    {
        global $wpdb;
        $product = wc_get_product($productId);
        if (!$product || !in_array($product->get_type(), ['simple', 'variation'], true) || $available < 0 || $available > 100000) {
            throw new InvalidArgumentException('Invalid sandbox inventory.');
        }
        $table = self::inventoryTable();
        $sql = "INSERT INTO {$table} (product_id,available) SELECT %d,%d WHERE " . self::ownsWriteLockSql()
            . ' ON DUPLICATE KEY UPDATE available = VALUES(available)';
        if ($wpdb->query($wpdb->prepare($sql, $productId, $available)) === false || !self::ownsWriteLock()) {
            throw new RuntimeException('Sandbox inventory update failed.');
        }
    }

    public static function reset(bool $purgeOnly): void
    {
        global $wpdb;
        $orders = self::table();
        $inventory = self::inventoryTable();
        self::transaction(static function () use ($wpdb, $orders, $inventory, $purgeOnly): void {
            $guard = self::ownsWriteLockSql();
            $where = $purgeOnly ? " AND status IN ('completed','failed','expired')" : '';
            if ($wpdb->query("DELETE FROM {$orders} WHERE {$guard}{$where}") === false ||
                (!$purgeOnly && $wpdb->query("DELETE FROM {$inventory} WHERE {$guard}") === false)) {
                throw new RuntimeException('Sandbox cleanup failed.');
            }
        });
    }

    // Explicit installation and upgrade only.
    public static function install(): void
    {
        if (!defined('WP_CLI') || !WP_CLI) throw new RuntimeException('Sandbox schema requires WP-CLI.');
        if (!self::acquireWriteLock()) throw new RuntimeException('Sandbox busy.');
        global $wpdb;
        try {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
            $table = self::table();
            $inventory = self::inventoryTable();
            $charset = $wpdb->get_charset_collate();
            dbDelta("CREATE TABLE {$table} (
                id char(36) NOT NULL,
                product_id bigint unsigned NOT NULL,
                quantity int unsigned NOT NULL,
                unit_price decimal(24,8) NOT NULL,
                currency varchar(12) NOT NULL,
                status varchar(20) NOT NULL,
                owner_hash char(64) NULL,
                request_hash char(64) NULL,
                line_items longtext NULL,
                simulated_keys longtext NULL,
                simulated_events longtext NULL,
                created_at datetime NOT NULL,
                updated_at datetime NOT NULL,
                PRIMARY KEY  (id),
                KEY status_created (status,created_at)
            ) ENGINE=InnoDB {$charset};");
            dbDelta("CREATE TABLE {$inventory} (
                product_id bigint unsigned NOT NULL,
                available int unsigned NOT NULL,
                reserved int unsigned NOT NULL DEFAULT 0,
                sold int unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (product_id)
            ) ENGINE=InnoDB {$charset};");
            $wpdb->query("SELECT owner_hash, request_hash, line_items FROM {$table} LIMIT 0");
            if ($wpdb->last_error || (int) $wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN (%s,%s) AND ENGINE = %s',
                $table, $inventory, 'InnoDB'
            )) !== 2) {
                throw new RuntimeException('Sandbox schema upgrade failed.');
            }
            update_option('btl_sandbox_schema_version', self::SCHEMA_VERSION, false);
            if (!self::ready()) throw new RuntimeException('Sandbox schema version could not be saved.');
        } finally {
            self::releaseWriteLock();
        }
    }

    private static function ownsWriteLockSql(): string
    {
        global $wpdb;
        // wpdb can reconnect and retry a statement on a new session. Writes there must affect zero rows.
        return $wpdb->prepare('IS_USED_LOCK(%s) = CONNECTION_ID()', self::lockName(''));
    }

    private static function ownsWriteLock(): bool
    {
        global $wpdb;
        return (int) $wpdb->get_var('SELECT ' . self::ownsWriteLockSql()) === 1;
    }

    private static function transaction(callable $work): void
    {
        global $wpdb;
        if (!self::ownsWriteLock() || $wpdb->query('START TRANSACTION') === false) {
            throw new RuntimeException('Sandbox transaction unavailable.');
        }
        try {
            $work();
            if (!self::ownsWriteLock() || $wpdb->query('COMMIT') === false || !self::ownsWriteLock()) {
                throw new RuntimeException('Sandbox commit unavailable.');
            }
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK');
            throw $e;
        }
    }

    private static function normalizeItems(array $items): array
    {
        if (array_values($items) !== $items || !$items || count($items) > self::MAX_QUANTITY) {
            throw new InvalidArgumentException('Invalid cart.');
        }
        $lines = [];
        $total = 0;
        foreach ($items as $item) {
            if (!is_array($item)) throw new InvalidArgumentException('Invalid cart item.');
            $productId = $item['productId'] ?? null;
            $variationId = $item['variationId'] ?? 0;
            $quantity = $item['quantity'] ?? null;
            $method = $item['deliveryMethod'] ?? null;
            $region = $item['region'] ?? '';
            if (!is_int($productId) || $productId < 1 || !is_int($variationId) || $variationId < 0 ||
                !is_int($quantity) || $quantity < 1 || $quantity > self::MAX_QUANTITY ||
                !in_array($method, ['direct', 'gift', 'code'], true) || !is_string($region) || strlen($region) > 80) {
                throw new InvalidArgumentException('Invalid cart item.');
            }
            $total += $quantity;
            $lines[] = compact('productId', 'variationId', 'quantity', 'method', 'region');
        }
        if ($total > self::MAX_QUANTITY) throw new InvalidArgumentException('Invalid cart quantity.');
        return $lines;
    }

    private static function priceItem(array $line): array
    {
        $product = wc_get_product($line['variationId'] ?: $line['productId']);
        if (!$product || get_post_status($line['productId']) !== 'publish' || $product->get_status() !== 'publish' ||
            ($line['variationId']
                ? (!$product->is_type('variation') || (int) $product->get_parent_id() !== $line['productId'])
                : !$product->is_type('simple'))) {
            throw new InvalidArgumentException('Invalid sandbox product.');
        }
        $region = BTL_Region_Registry::fromVariation($product)['region'] ?? null;
        if ($region && $line['region'] !== '' && !BTL_Region_Registry::matches($region, $line['region'])) {
            throw new InvalidArgumentException('Invalid product region.');
        }
        $price = BTL_Price_Engine::resolveDeliveryPrice($product, $line['method']);
        if ($price === null || !is_finite($price) || $price < 0 ||
            ($line['method'] === 'direct' && !$product->is_purchasable())) {
            throw new InvalidArgumentException('Unavailable delivery method.');
        }
        $line['region'] = $region ?? $line['region'];
        return $line + ['name' => $product->get_name(), 'unitPrice' => wc_format_decimal($price, wc_get_price_decimals())];
    }

    private static function stockQuantities(array $lines): array
    {
        $quantities = [];
        foreach ($lines as $line) {
            $id = $line['variationId'] ?: $line['productId'];
            $quantities[$id] = ($quantities[$id] ?? 0) + $line['quantity'];
        }
        ksort($quantities, SORT_NUMERIC);
        return $quantities;
    }

    public static function create(string $id, string $owner, array $items): ?array
    {
        global $wpdb;
        $lines = self::normalizeItems($items);
        $requestHash = hash('sha256', serialize($lines));
        $existing = self::row($id);
        if ($existing) {
            if (!self::isOwner($existing, $owner)) return null;
            if (!hash_equals((string) $existing['request_hash'], $requestHash)) throw new DomainException('Request conflict.');
            if ($existing['status'] === 'pending' && self::isExpired($existing)) {
                self::settle($id, $owner, false);
                return self::find($id, $owner);
            }
            return self::present($existing);
        }

        $orders = self::table();
        $pending = $wpdb->get_col("SELECT id FROM {$orders} WHERE status = 'pending' ORDER BY created_at LIMIT 100");
        if ($wpdb->last_error) throw new RuntimeException('Sandbox queue unavailable.');
        if (count($pending) >= 100) throw new DomainException('Sandbox queue is full.');

        $lines = array_map([self::class, 'priceItem'], $lines);
        $quantities = self::stockQuantities($lines);
        $serialized = wp_json_encode($lines);
        if ($serialized === false) throw new RuntimeException('Sandbox serialization failed.');
        $inventory = self::inventoryTable();
        $default = self::defaultStock();
        $now = current_time('mysql', true);
        $currency = get_woocommerce_currency();
        self::transaction(static function () use ($wpdb, $inventory, $orders, $id, $owner, $requestHash, $serialized, $lines, $quantities, $default, $now, $currency): void {
            $guard = self::ownsWriteLockSql();
            foreach ($quantities as $product => $quantity) {
                if ($wpdb->query($wpdb->prepare("INSERT INTO {$inventory} (product_id,available) SELECT %d,%d WHERE {$guard} ON DUPLICATE KEY UPDATE product_id = product_id", $product, $default)) === false) {
                    throw new RuntimeException('Sandbox stock unavailable.');
                }
                $updated = $wpdb->query($wpdb->prepare("UPDATE {$inventory} SET available = available - %d, reserved = reserved + %d WHERE product_id = %d AND available >= %d AND {$guard}", $quantity, $quantity, $product, $quantity));
                if ($updated === false || !self::ownsWriteLock()) throw new RuntimeException('Sandbox stock unavailable.');
                if ($updated !== 1) throw new DomainException('Insufficient sandbox stock.');
            }
            if ($wpdb->query($wpdb->prepare(
                "INSERT INTO {$orders} (id,product_id,quantity,unit_price,currency,status,owner_hash,request_hash,line_items,created_at,updated_at)
                 SELECT %s,%d,%d,%s,%s,'pending',%s,%s,%s,%s,%s WHERE {$guard}",
                $id, array_key_first($quantities), array_sum($quantities), $lines[0]['unitPrice'], $currency, $owner, $requestHash, $serialized, $now, $now
            )) !== 1) {
                throw new RuntimeException('Sandbox order could not be stored.');
            }
        });
        return self::find($id, $owner);
    }

    private static function row(string $id): ?array
    {
        global $wpdb;
        $table = self::table();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %s", $id), ARRAY_A);
        if ($wpdb->last_error) throw new RuntimeException('Sandbox order unavailable.');
        return $row;
    }

    private static function isOwner(array $row, string $owner): bool
    {
        return hash_equals((string) $row['owner_hash'], $owner);
    }

    private static function present(array $row): array
    {
        return [
            'id' => $row['id'],
            'status' => $row['status'],
            'currency' => $row['currency'],
            'created_at' => $row['created_at'],
            'items' => json_decode($row['line_items'], true, 16, JSON_THROW_ON_ERROR),
            'simulated_keys' => json_decode($row['simulated_keys'] ?? '[]', true, 4, JSON_THROW_ON_ERROR),
        ];
    }

    public static function find(string $id, string $owner): ?array
    {
        $row = self::row($id);
        return $row && self::isOwner($row, $owner) ? self::present($row) : null;
    }

    public static function customerOrders(string $owner): array
    {
        global $wpdb;
        $table = self::table();
        // One configured customer. Return summaries only, with keys fetched by owned status.
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT id,status,created_at FROM {$table} WHERE owner_hash = %s ORDER BY created_at DESC LIMIT 20",
            $owner
        ), ARRAY_A);
        if ($wpdb->last_error) throw new RuntimeException('Orders unavailable.');
        return ['orders' => $rows ?: []];
    }

    public static function adminSnapshot(): array
    {
        global $wpdb;
        $inventory = self::inventoryTable();
        $orders = self::table();
        $stock = $wpdb->get_results("SELECT product_id,available,reserved,sold FROM {$inventory} ORDER BY product_id DESC LIMIT 100", ARRAY_A);
        if ($wpdb->last_error) throw new RuntimeException('Inventory unavailable.');
        $recent = $wpdb->get_results("SELECT id,status,created_at FROM {$orders} ORDER BY created_at DESC LIMIT 20", ARRAY_A);
        if ($wpdb->last_error) throw new RuntimeException('Orders unavailable.');
        return ['stock' => $stock ?: [], 'orders' => $recent ?: []];
    }

    public static function isExpired(array $row): bool
    {
        return $row['created_at'] <= gmdate('Y-m-d H:i:s', time() - self::RESERVATION_SECONDS);
    }

    public static function expirePending(): void
    {
        if (!self::ready() || !self::acquireWriteLock()) return;
        global $wpdb;
        $table = self::table();
        try {
            $ids = $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM {$table} WHERE status = 'pending' AND created_at <= %s ORDER BY created_at LIMIT 20",
                gmdate('Y-m-d H:i:s', time() - self::RESERVATION_SECONDS)
            ));
            foreach ($ids ?: [] as $id) {
                try {
                    self::settle($id, null, false);
                } catch (Throwable $e) {
                    error_log('BTL Sandbox reservation cleanup failed.');
                }
            }
        } finally {
            self::releaseWriteLock();
        }
    }

    // A null owner is reserved for Cron and permits expiration only, including legacy rows.
    public static function settle(string $id, ?string $owner, bool $success): void
    {
        global $wpdb;
        $table = self::table();
        $inventory = self::inventoryTable();
        self::transaction(static function () use ($wpdb, $id, $owner, $success, $table, $inventory): void {
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %s FOR UPDATE", $id), ARRAY_A);
            if ($wpdb->last_error) throw new RuntimeException('Sandbox order unavailable.');
            if (!$row || $row['status'] !== 'pending' || ($owner !== null && !self::isOwner($row, $owner))) return;
            $expired = self::isExpired($row);
            if ($owner === null && !$expired) return;
            $paid = !$expired && $success;
            $lines = $row['line_items'] === null
                ? [['productId' => (int) $row['product_id'], 'variationId' => 0, 'quantity' => (int) $row['quantity'], 'method' => 'code']]
                : json_decode($row['line_items'], true, 16, JSON_THROW_ON_ERROR);
            $keys = [];
            $guard = self::ownsWriteLockSql();
            $column = $paid ? 'sold' : 'available';
            foreach (self::stockQuantities($lines) as $product => $quantity) {
                if ($quantity < 1 || $quantity > self::MAX_QUANTITY ||
                    $wpdb->query($wpdb->prepare("UPDATE {$inventory} SET reserved = reserved - %d, {$column} = {$column} + %d WHERE product_id = %d AND reserved >= %d AND {$guard}", $quantity, $quantity, $product, $quantity)) !== 1) {
                    throw new RuntimeException('Sandbox settlement failed.');
                }
            }
            if ($paid) {
                foreach ($lines as $line) {
                    if ($line['method'] !== 'code') continue;
                    for ($i = 0; $i < $line['quantity']; ++$i) {
                        $keys[] = 'SANDBOX-NOT-REDEEMABLE-' . strtoupper(bin2hex(random_bytes(12)));
                    }
                }
            }
            $events = $paid ? [
                ['channel' => 'sms', 'status' => 'suppressed'],
                ['channel' => 'email', 'status' => 'suppressed'],
                ['channel' => 'admin', 'status' => 'simulated'],
                ['channel' => 'revalidation', 'status' => 'suppressed'],
            ] : [];
            if ($wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET status = %s, simulated_keys = %s, simulated_events = %s, updated_at = %s WHERE id = %s AND status = 'pending' AND {$guard}",
                $expired ? 'expired' : ($paid ? 'completed' : 'failed'), wp_json_encode($keys), wp_json_encode($events), current_time('mysql', true), $id
            )) !== 1) {
                throw new RuntimeException('Sandbox settlement failed.');
            }
        });
    }
}
