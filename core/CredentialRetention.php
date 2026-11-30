<?php
defined('ABSPATH') || exit;

final class BTL_Credential_Retention
{
    public const HOOK = 'btl_wipe_item_credentials';
    public const SWEEP_HOOK = 'btl_credential_sweep';
    public const WINDOW = DAY_IN_SECONDS;
    public const META_COMPLETED_AT = '_btl_fulfillment_completed_at';
    public const META_WIPED_AT = '_btl_credentials_wiped_at';
    public const META_CUSTOMER_MESSAGE = '_btl_customer_message';
    private const GROUP = 'btl';

    public static function apply(WC_Order_Item_Product $item, int $orderId, string $previous, string $next): void
    {
        $itemId = (int) $item->get_id();
        if ($next === 'completed' && $previous !== 'completed') {
            $at = time();
            $item->update_meta_data(self::META_COMPLETED_AT, (string) $at);
            self::schedule($orderId, $itemId, $at + self::WINDOW);
            self::ensureSweep();
        } elseif ($previous === 'completed' && $next !== 'completed') {
            $item->delete_meta_data(self::META_COMPLETED_AT);
            self::unschedule($orderId, $itemId);
        }
    }

    public static function state(WC_Order_Item $item): array
    {
        $completedAt = (int) $item->get_meta(self::META_COMPLETED_AT);
        $wiped = (int) $item->get_meta(self::META_WIPED_AT) > 0;
        $deadline = $completedAt + self::WINDOW;
        return [
            'wiped' => $wiped,
            'wipeAt' => $completedAt > 0 && !$wiped ? gmdate('c', $deadline) : null,
            'expired' => $completedAt > 0 && !$wiped && time() >= $deadline,
        ];
    }

    public static function wipe($orderId = 0, $itemId = 0, $item = null): void
    {
        $orderId = (int) $orderId;
        $itemId = (int) $itemId;
        if ($orderId < 1 || $itemId < 1) return;

        if (!$item instanceof WC_Order_Item_Product) {
            $item = WC_Order_Factory::get_order_item($itemId);
        }
        if (!$item instanceof WC_Order_Item_Product || (int) $item->get_order_id() !== $orderId) return;

        $completedAt = (int) $item->get_meta(self::META_COMPLETED_AT);
        if ($completedAt < 1 || (int) $item->get_meta(self::META_WIPED_AT) > 0) return;

        if (sanitize_key((string) $item->get_meta('_fulfillment_status')) !== 'completed') {
            $item->delete_meta_data(self::META_COMPLETED_AT);
            $item->save_meta_data();
            return;
        }

        if (time() < $completedAt + self::WINDOW) {
            self::schedule($orderId, $itemId, $completedAt + self::WINDOW);
            return;
        }

        BTL_Secure_Fields::wipeCredentialsByItem($orderId, $itemId);
        $item->update_meta_data(self::META_WIPED_AT, (string) time());
        $item->save_meta_data();

        $order = wc_get_order($orderId);
        if ($order) {
            $order->add_order_note('اطلاعات ورود آیتم #' . $itemId . ' پس از ۲۴ ساعت از تکمیل حذف شد.');
        }
    }

    public static function sweep(): void
    {
        global $wpdb;
        $meta = $wpdb->prefix . 'woocommerce_order_itemmeta';
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT c.order_item_id FROM {$meta} c
             LEFT JOIN {$meta} w ON w.order_item_id = c.order_item_id AND w.meta_key = %s
             WHERE c.meta_key = %s AND w.meta_id IS NULL AND CAST(c.meta_value AS UNSIGNED) < %d
             LIMIT 50",
            self::META_WIPED_AT,
            self::META_COMPLETED_AT,
            time() - self::WINDOW
        ));

        foreach ($ids ?: [] as $itemId) {
            $item = WC_Order_Factory::get_order_item((int) $itemId);
            if ($item instanceof WC_Order_Item_Product) {
                self::wipe((int) $item->get_order_id(), (int) $itemId, $item);
            }
        }
    }

    private static function ensureSweep(): void
    {
        if (!function_exists('as_has_scheduled_action') || !function_exists('as_schedule_recurring_action')) return;
        if (as_has_scheduled_action(self::SWEEP_HOOK, [], self::GROUP)) return;
        as_schedule_recurring_action(time() + HOUR_IN_SECONDS, HOUR_IN_SECONDS, self::SWEEP_HOOK, [], self::GROUP);
    }

    private static function schedule(int $orderId, int $itemId, int $when): void
    {
        self::unschedule($orderId, $itemId);
        $args = [$orderId, $itemId];
        if (function_exists('as_schedule_single_action') && as_schedule_single_action($when, self::HOOK, $args, self::GROUP)) return;
        wp_schedule_single_event($when, self::HOOK, $args);
    }

    private static function unschedule(int $orderId, int $itemId): void
    {
        $args = [$orderId, $itemId];
        if (function_exists('as_unschedule_all_actions')) as_unschedule_all_actions(self::HOOK, $args, self::GROUP);
        wp_clear_scheduled_hook(self::HOOK, $args);
    }
}