<?php
defined('ABSPATH') || exit;

final class BTL_Pricing_Tick
{
    private const HEARTBEAT_OPTION = 'btl_tick_heartbeat';
    private const LOCK_OPTION = 'btl_tick_lock';
    private const LOCK_TTL = 90;
    private const BUDGET_SECONDS = 20;
    private const STALE_SECONDS = 180;
    private const SWEEP_INTERVAL = 300;
    private const CLEANUP_INTERVAL = DAY_IN_SECONDS;

    public static function boot(): void
    {
        add_action('rest_api_init', [self::class, 'registerRoutes']);
        add_action('action_scheduler_begin_execution', [self::class, 'onActionSchedulerRun']);
        add_filter('action_scheduler_retention_period', [self::class, 'retentionPeriod']);
        add_filter('action_scheduler_default_cleaner_statuses', [self::class, 'cleanerStatuses']);
    }

    public static function retentionPeriod($period): int
    {
        return DAY_IN_SECONDS;
    }

    public static function cleanerStatuses($statuses): array
    {
        $statuses = is_array($statuses) ? $statuses : [];
        if (!in_array('failed', $statuses, true)) {
            $statuses[] = 'failed';
        }
        return $statuses;
    }

    public static function registerRoutes(): void
    {
        register_rest_route('btl/v1', '/tick', [
            'methods' => ['GET', 'POST'],
            'callback' => [self::class, 'handle'],
            'permission_callback' => [self::class, 'authorize'],
        ]);
    }

    public static function authorize(WP_REST_Request $request)
    {
        $expected = defined('BTL_CRON_SECRET') ? trim((string) BTL_CRON_SECRET) : '';
        if (strlen($expected) < 24) {
            return new WP_Error('btl_tick_disabled', 'BTL_CRON_SECRET تعریف نشده یا کوتاه است.', ['status' => 403]);
        }

        $provided = trim((string) $request->get_header('x-btl-cron-secret'));
        if ($provided === '' || !hash_equals($expected, $provided)) {
            return new WP_Error('btl_tick_forbidden', 'دسترسی غیرمجاز.', ['status' => 403]);
        }

        return true;
    }

    public static function handle(WP_REST_Request $request): WP_REST_Response
    {
        nocache_headers();
        $result = self::run(self::BUDGET_SECONDS);
        return new WP_REST_Response($result, !empty($result['busy']) ? 202 : 200);
    }

    public static function onActionSchedulerRun(): void
    {
        self::beat('as');
    }

    public static function beat(string $source): void
    {
        $current = get_option(self::HEARTBEAT_OPTION, []);
        $current = is_array($current) ? $current : [];

        if ((time() - (int) ($current[$source] ?? 0)) < 20) {
            return;
        }

        $current[$source] = time();
        update_option(self::HEARTBEAT_OPTION, $current, false);
    }

    public static function runnerStatus(): array
    {
        $beats = get_option(self::HEARTBEAT_OPTION, []);
        $beats = is_array($beats) ? $beats : [];
        $now = time();
        $tick = (int) ($beats['tick'] ?? 0);
        $as = (int) ($beats['as'] ?? 0);
        $latest = max($tick, $as);
        $secret = defined('BTL_CRON_SECRET') ? trim((string) BTL_CRON_SECRET) : '';

        return [
            'tickAge' => $tick > 0 ? $now - $tick : null,
            'asAge' => $as > 0 ? $now - $as : null,
            'latestAge' => $latest > 0 ? $now - $latest : null,
            'fresh' => $latest > 0 && ($now - $latest) <= self::STALE_SECONDS,
            'secretConfigured' => strlen($secret) >= 24,
            'endpoint' => rest_url('btl/v1/tick'),
        ];
    }

    public static function run(int $budget = self::BUDGET_SECONDS): array
    {
        if (function_exists('ignore_user_abort')) {
            ignore_user_abort(true);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(60);
        }

        $lock = self::acquire();
        if ($lock === null) {
            return ['busy' => true];
        }

        $started = microtime(true);

        try {
            self::beat('tick');

            if (class_exists('BTL_Rate_Sync') && self::due('btl_tick_last_rate_run', self::rateInterval())) {
                try {
                    BTL_Rate_Sync::run();
                } catch (Throwable $e) {
                    BTL_Helpers::logger('Tick: rate sync failed — ' . $e->getMessage());
                }
            }

            if (self::due('btl_tick_last_sweep', self::SWEEP_INTERVAL)) {
                try {
                    BTL_Scheduler::sweep_expired_discounts();
                } catch (Throwable $e) {
                    BTL_Helpers::logger('Tick: discount sweep failed — ' . $e->getMessage());
                }
            }

            $remaining = max(1, (int) floor($budget - (microtime(true) - $started)));
            $status = BTL_Scheduler::drive($remaining);

            if (self::due('btl_tick_last_cleanup', self::CLEANUP_INTERVAL)) {
                try {
                    self::cleanup();
                } catch (Throwable $e) {
                    BTL_Helpers::logger('Tick: cleanup failed — ' . $e->getMessage());
                }
            }

            return [
                'busy' => false,
                'state' => (string) ($status['state'] ?? 'idle'),
                'phase' => (string) ($status['phase'] ?? 'idle'),
                'percent' => (int) ($status['percent'] ?? 0),
            ];
        } finally {
            self::release($lock);
        }
    }

    public static function cleanup(): array
    {
        global $wpdb;

        $report = ['batchOptions' => 0, 'failedPurged' => 0];
        $active = class_exists('BTL_Scheduler') ? BTL_Scheduler::activeToken() : '';

        foreach (['btl_batch_ids_', 'btl_batch_tags_'] as $prefix) {
            $names = $wpdb->get_col($wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like($prefix) . '%'
            ));

            foreach ((array) $names as $name) {
                if ($active !== '' && strpos((string) $name, $active) !== false) {
                    continue;
                }
                delete_option((string) $name);
                $report['batchOptions']++;
            }
        }

        if (class_exists('BTL_Revalidator')) {
            $report['failedPurged'] = BTL_Revalidator::purge_failed(6 * HOUR_IN_SECONDS);
        }
        delete_option('btl_revalidate_failed_tags_v2');

        if (function_exists('delete_expired_transients')) {
            delete_expired_transients(true);
        }

        if (class_exists('BTL_Otp')) {
            BTL_Otp::cleanupExpired();
        }
        if (class_exists('BTL_Login_Throttle')) {
            BTL_Login_Throttle::cleanupExpired();
        }

        if (class_exists('ActionScheduler') && is_callable(['ActionScheduler', 'cleaner'])) {
            $cleaner = ActionScheduler::cleaner();
            if (is_object($cleaner) && method_exists($cleaner, 'delete_old_actions')) {
                $cleaner->delete_old_actions();
            }
        }

        $settings = get_option('btl_pricing_settings', []);
        if (is_array($settings) && array_key_exists('try_manual_fallback_rate', $settings)) {
            unset($settings['try_manual_fallback_rate']);
            update_option('btl_pricing_settings', $settings, false);
        }

        return $report;
    }

    private static function rateInterval(): int
    {
        $settings = BTL_Pricing_Settings::get();
        return max(1, (int) ($settings['rate_sync_interval_hours'] ?? 6)) * HOUR_IN_SECONDS;
    }

    private static function due(string $option, int $interval): bool
    {
        $last = (int) get_option($option, 0);
        if ($last > 0 && (time() - $last) < $interval) {
            return false;
        }

        update_option($option, time(), false);
        return true;
    }

    private static function acquire(): ?string
    {
        global $wpdb;

        $value = wp_generate_password(24, false, false) . ':' . (time() + self::LOCK_TTL);

        if (add_option(self::LOCK_OPTION, $value, '', 'no')) {
            return $value;
        }

        $existing = (string) $wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
            self::LOCK_OPTION
        ));
        if ($existing === '') {
            return null;
        }

        $parts = explode(':', $existing, 2);
        if ((int) ($parts[1] ?? 0) > time()) {
            return null;
        }

        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
            self::LOCK_OPTION,
            $existing
        ));
        if ((int) $deleted !== 1) {
            return null;
        }

        wp_cache_delete(self::LOCK_OPTION, 'options');
        wp_cache_delete('notoptions', 'options');

        return add_option(self::LOCK_OPTION, $value, '', 'no') ? $value : null;
    }

    private static function release(string $value): void
    {
        global $wpdb;

        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s",
            self::LOCK_OPTION,
            $value
        ));

        if ((int) $deleted === 1) {
            wp_cache_delete(self::LOCK_OPTION, 'options');
            wp_cache_delete('notoptions', 'options');
        }
    }
}