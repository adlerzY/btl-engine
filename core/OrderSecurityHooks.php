<?php
defined('ABSPATH') || exit;

final class BTL_Order_Security_Hooks
{
    public static function boot(): void
    {
        add_action('woocommerce_new_order_item', [self::class, 'encrypt_secure_meta'], 20, 3);
        add_action('woocommerce_update_order_item', [self::class, 'encrypt_secure_meta'], 20, 3);
        add_action('woocommerce_order_status_changed', [self::class, 'wipe_on_terminal_status'], 10, 4);
        add_action('before_delete_post', [self::class, 'wipe_on_delete'], 10);
        add_action('woocommerce_before_delete_order', [self::class, 'wipe_on_delete'], 10);
    }

    public static function encrypt_secure_meta($item_id, $item, $order_id): void
    {
        if (!$item instanceof WC_Order_Item) return;

        $changed = false;
        foreach ($item->get_meta_data() as $entry) {
            $data = $entry->get_data();
            $key = (string)($data['key'] ?? '');
            if (strpos($key, '_secure_') !== 0) continue;

            $value = (string)($data['value'] ?? '');
            $fieldType = str_replace('_secure_', '', $key);
            $allowed = ['email', 'password', 'battletag', 'cdkey'];
            $migrated = false;

            if (in_array($fieldType, $allowed, true) && $value !== '') {
                $source = $fieldType === 'cdkey' ? 'legacy:' . hash('sha256', $value) : 'legacy:' . $fieldType;
                $migrated = $fieldType === 'cdkey'
                    ? BTL_CdKey_Stock::storeManualAssignment((int)$order_id, (int)$item_id, $value, true)
                    : BTL_Secure_Fields::store((int)$order_id, (int)$item_id, $fieldType, $value, $source);
            }

            if (!$migrated) {
                if ($value !== '') {
                    BTL_Helpers::logger("OrderSecurityHooks: secure migration failed for order {$order_id}, item {$item_id}");
                }
                continue;
            }

            $item->delete_meta_data($key);
            $item->add_meta_data('🔒 ' . self::secureLabel($fieldType), 'رمزنگاری‌شده', true);
            $changed = true;
        }

        if ($changed) $item->save_meta_data();
    }

    public static function wipe_on_terminal_status($orderId, $oldStatus, $newStatus, $order): void
    {
        $terminalStatuses = ['cancelled', 'failed', 'refunded', 'expired', 'trash'];
        if (!in_array($newStatus, $terminalStatuses, true)) return;

        $order = $order instanceof WC_Order ? $order : wc_get_order((int)$orderId);
        $verifiedTrace = $order instanceof WC_Order
            ? trim((string)$order->get_meta('_btl_pay_verified_trace'))
            : '';

        if ($verifiedTrace !== '' && !in_array($newStatus, ['refunded', 'expired', 'trash'], true)) {
            return;
        }

        $deleted = BTL_Secure_Fields::wipeCredentialsByOrder((int)$orderId);
        if ($deleted > 0) {
            BTL_Helpers::logger("Order #{$orderId}: {$deleted} credential field(s) wiped after status → {$newStatus}");
        }
    }

    public static function wipe_on_delete($orderId): void
    {
        $orderId = (int)$orderId;
        if ($orderId < 1) return;

        if (get_post_type($orderId) === 'shop_order' || wc_get_order($orderId)) {
            BTL_Secure_Fields::deleteByOrder($orderId);
        }
    }

    private static function secureLabel(string $type): string
    {
        return match ($type) {
            'email' => 'ایمیل اکانت',
            'password' => 'پسورد اکانت',
            'battletag' => 'بتل‌تگ',
            'cdkey' => 'کد سی‌دی‌کی',
            default => $type,
        };
    }
}
