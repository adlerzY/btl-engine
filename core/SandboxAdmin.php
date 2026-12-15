<?php
defined('ABSPATH') || exit;

final class BTL_Sandbox_Admin
{
    public static function boot(): void
    {
        add_action('admin_menu', static function (): void {
            add_menu_page('Sandbox Manager', 'Sandbox Manager', 'manage_options', 'btl-sandbox', [self::class, 'render'], 'dashicons-hammer');
        });
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) wp_die('Forbidden', '', ['response' => 403]);
        global $wpdb;
        $inventory = BTL_Sandbox_Store::inventoryTable();
        $orders = $wpdb->prefix . 'btl_sandbox_orders';
        foreach ([$inventory, $orders] as $table) {
            if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
                echo '<div class="wrap"><h1>Sandbox Manager</h1><p>Run wp btl sandbox install first.</p></div>';
                return;
            }
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            check_admin_referer('btl_sandbox_manage');
            $action = sanitize_key($_POST['sandbox_action'] ?? '');
            $lock = 'btl_sandbox_' . md5(DB_NAME . $wpdb->prefix);
            if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
                wp_die('Sandbox busy. Retry shortly.', '', ['response' => 429]);
            }
            try {
                if ($action === 'default') {
                    update_option('btl_sandbox_default_stock', max(0, min(100000, (int) ($_POST['stock'] ?? 100))), false);
                } elseif ($action === 'stock') {
                    BTL_Sandbox_Store::setStock((int) ($_POST['product_id'] ?? 0), (int) ($_POST['stock'] ?? -1));
                } elseif ($action === 'reset') {
                    if ($wpdb->query('START TRANSACTION') === false) throw new RuntimeException('Transaction failed.');
                    try {
                        if ($wpdb->query("DELETE FROM {$orders}") === false || $wpdb->query("DELETE FROM {$inventory}") === false || $wpdb->query('COMMIT') === false) throw new RuntimeException('Reset failed.');
                    } catch (Throwable $e) {
                        $wpdb->query('ROLLBACK');
                        throw $e;
                    }
                } elseif ($action === 'purge') {
                    if ($wpdb->query("DELETE FROM {$orders} WHERE status IN ('completed','failed','expired')") === false) throw new RuntimeException('Purge failed.');
                }
                echo '<div class="notice notice-success"><p>Sandbox updated.</p></div>';
            } catch (Throwable $e) {
                echo '<div class="notice notice-error"><p>Sandbox operation failed.</p></div>';
            } finally {
                $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
        echo '<div class="wrap"><h1>Sandbox Manager</h1><p>Test data only. Production stock and WooCommerce orders are not modified.</p>';
        echo '<h2>Default virtual stock</h2><form method="post">';
        wp_nonce_field('btl_sandbox_manage');
        echo '<input type="hidden" name="sandbox_action" value="default"><input type="number" min="0" max="100000" name="stock" value="' . esc_attr(BTL_Sandbox_Store::defaultStock()) . '">';
        submit_button('Save default');
        echo '</form><h2>Product / variation stock</h2><form method="post">';
        wp_nonce_field('btl_sandbox_manage');
        echo '<input type="hidden" name="sandbox_action" value="stock"><label>Product or variation ID <input type="number" min="1" required name="product_id"></label> <label>Available <input type="number" min="0" max="100000" required name="stock"></label>';
        submit_button('Update virtual stock');
        echo '</form><h2>Inventory (latest 100 by product ID)</h2><table class="widefat striped"><thead><tr><th>ID</th><th>Available</th><th>Reserved</th><th>Sold</th></tr></thead><tbody>';
        foreach ($wpdb->get_results("SELECT * FROM {$inventory} ORDER BY product_id DESC LIMIT 100", ARRAY_A) ?: [] as $row) {
            echo '<tr>';
            foreach (['product_id','available','reserved','sold'] as $key) echo '<td>' . esc_html($row[$key]) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table><h2>Latest 100 sandbox orders</h2><table class="widefat striped"><thead><tr><th>ID</th><th>Product</th><th>Quantity</th><th>Status</th><th>Created</th></tr></thead><tbody>';
        foreach ($wpdb->get_results("SELECT id,product_id,quantity,status,created_at FROM {$orders} ORDER BY created_at DESC LIMIT 100", ARRAY_A) ?: [] as $row) {
            echo '<tr>';
            foreach ($row as $value) echo '<td>' . esc_html($value) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table><h2>Cleanup</h2><form method="post">';
        wp_nonce_field('btl_sandbox_manage');
        echo '<button class="button" name="sandbox_action" value="purge">Delete completed / failed test orders</button> <button class="button" name="sandbox_action" value="reset" onclick="return confirm(\'Delete all sandbox orders and reset virtual inventory?\')">Reset all sandbox data</button></form></div>';
    }
}
