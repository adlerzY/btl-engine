<?php

defined('ABSPATH') || exit;

final class BTL_Scheduler
{
    private const GROUP = 'btl';

    private const LOCK_OPTION = 'btl_batch_lock_v2';
    private const LOCK_TTL = 900; // 15 minutes; refreshed by every worker step.

    private const STATE_PREFIX = 'btl_batch_ids_';
    private const CHUNK_SUFFIX = '_c';
    private const IDS_PER_ROW = 500;
    private const BATCH_TAGS_PREFIX = 'btl_batch_tags_';

    private const PENDING_KEY = 'btl_batch_pending_request';
    private const PENDING_OPTION = 'btl_batch_pending_request_v2';
    private const DEFAULT_BATCH_SIZE = 5;
    private const MAX_BATCH_SIZE = 10;

    private const WATCHDOG_IDLE = 300; // 10 minutes without progress = stalled.
    private const STEP_LEASE = 120;
    private const MAX_RESUMES = 8;

    private static array $acfChanges = [];
    private static bool $driven = false;

    public static function boot(): void
    {
        add_action('btl_batch_step', [self::class, 'process_step'], 10, 2);
        add_action('btl_batch_watchdog', [self::class, 'watchdog'], 10, 1);
        add_action('btl_batch_job', [self::class, 'legacy_forwarder'], 10, 2);
        add_action('btl_product_chunk_job', [self::class, 'legacy_chunk_forwarder'], 10, 1);
        add_action('btl_cleanup_job', [self::class, 'legacy_cleanup'], 10);
    }

    public static function get_batch_size(): int
    {
        $size = (int) apply_filters('btl_price_sync_batch_size', self::DEFAULT_BATCH_SIZE);

        return max(1, min($size, self::MAX_BATCH_SIZE));
    }

    public static function on_pricing_settings_updated($old_value, $new_value): void
    {
        if (class_exists('BTL_Price_Engine')) {
            BTL_Price_Engine::clearMemoryRates();
        }
        wp_cache_delete('rates', 'btl');

        $old = is_array($old_value) ? $old_value : [];
        $new = is_array($new_value) ? $new_value : [];
        $fullRepriceKeys = [
            'global_commission_percent',
            'global_game_discount_percent',
            'global_game_discount_end_date',
            'global_commission_discount_percent',
            'global_commission_discount_end_date',
        ];

        foreach ($fullRepriceKeys as $key) {
            if ((string)($old[$key] ?? '') !== (string)($new[$key] ?? '')) {
                // A new global discount window must not inherit the previous
                // window's expired-sweep marker.
                delete_option('btl_discount_sweep_global_done');
                self::schedule([]);
                if (class_exists('BTL_Price_Engine')) {
                    BTL_Price_Engine::scheduleGlobalDiscountBoundary();
                }
                return;
            }
        }

        $fields = [
            'usd_manual_fallback_rate' => 'USD',
            'eur_manual_fallback_rate' => 'EUR',
            'uah_manual_fallback_rate' => 'UAH',
        ];
        $changed = [];
        foreach ($fields as $field => $currency) {
            if (BTL_Helpers::money($old[$field] ?? 0) !== BTL_Helpers::money($new[$field] ?? 0)) {
                $changed[] = $currency;
            }
        }
        if ($changed) {
            self::schedule($changed);
        }

        if (class_exists('BTL_Price_Engine')) {
            BTL_Price_Engine::scheduleGlobalDiscountBoundary();
        }
    }

    public static function trigger_mass_update($post_id = null): void
    {
        if ($post_id === null || $post_id === 'options') {
            return;
        }

        if (is_numeric($post_id) && get_post_type((int)$post_id) === 'product') {
            $product_id = (int)$post_id;
            if (self::should_reprice_product($product_id)) {
                BTL_Price_Engine::calculate($product_id, true);
            }
        }
    }

    public static function capture_acf_change($value, $post_id, $field, $original = null): void
    {
        if (!is_numeric($post_id) || get_post_type((int)$post_id) !== 'product') {
            return;
        }

        $field_name = is_array($field) ? (string) ($field['name'] ?? '') : '';
        if ($field_name === '') {
            return;
        }

        self::$acfChanges[(int) $post_id][] = $field_name;
    }

    private static function should_reprice_product(int $product_id): bool
    {
        if (!array_key_exists($product_id, self::$acfChanges)) {
            return true;
        }

        $pricing_fields = BTL_Pricing_Fields::acfPricingFields();
        $fields = array_values(array_unique(self::$acfChanges[$product_id]));
        if (!$fields) {
            return true;
        }

        $known_content_fields = BTL_Pricing_Fields::acfContentFields();
        foreach ($fields as $field) {
            if (in_array($field, $pricing_fields, true)) {
                return true;
            }
            if (!in_array($field, $known_content_fields, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Schedule a batch. An empty currency list means a full catalog scan.
     * While another batch is running, requests are merged into a pending rerun.
     */
    public static function schedule(array $changedCurrencies = []): void
    {
        if (!function_exists('as_schedule_single_action')) {
            BTL_Helpers::logger('Scheduler: Action Scheduler is unavailable.');
            return;
        }

        $changedCurrencies = self::normalize_currencies($changedCurrencies);

        $lock = self::read_lock();
        if ($lock !== null) {
            if (self::lock_is_active($lock)) {
                self::queue_pending_request($changedCurrencies);
                return;
            }

            // Recover a stale lock and clean its orphaned state before retrying.
            $stale_token = (string) ($lock['token'] ?? '');
            if ($stale_token !== '' && self::delete_lock_if_owned($lock)) {
                // The stale batch may already have changed prices. Preserve its
                // accumulated cache tags before deleting its recovery state.
                self::queue_batch_revalidation($stale_token);
                self::cleanup_storage($stale_token);
            } else {
                self::queue_pending_request($changedCurrencies);
                return;
            }
        }

        $pending = self::take_pending_request();
        if ($pending !== null) {
            $changedCurrencies = !empty($pending['full'])
                ? []
                : self::normalize_currencies(array_merge(
                    $changedCurrencies,
                    (array) ($pending['currencies'] ?? [])
                ));
        }

        $affected_ids = self::get_affected_product_ids($changedCurrencies);
        if (!$affected_ids) {
            return;
        }

        $token = wp_generate_password(24, false, false);
        $lock_value = wp_json_encode([
            'token' => $token,
            'expires_at' => time() + self::LOCK_TTL,
            'touched' => time(),
            'started' => time(),
            'offset' => 0,
            'resumes' => 0,
            'skipped' => 0,
            'resume_offset' => -1,
        ]);

        // add_option() is atomic on the unique option_name key.
        if (!add_option(self::LOCK_OPTION, $lock_value, '', 'no')) {
            $existing = self::read_lock();
            if ($existing !== null && self::lock_is_active($existing)) {
                self::queue_pending_request($changedCurrencies);
                return;
            }

            if (!self::delete_lock_if_owned($existing ?? [])) {
                self::queue_pending_request($changedCurrencies);
                return;
            }
            self::cleanup_storage((string) ($existing['token'] ?? ''));
            if (!add_option(self::LOCK_OPTION, $lock_value, '', 'no')) {
                self::queue_pending_request($changedCurrencies);
                return;
            }
        }

        self::write_state($token, $affected_ids, $changedCurrencies);

        // Arm recovery before scheduling the first step. A crash or process kill
        // between state creation and the first Action Scheduler insert must not
        // leave an active lock with no watchdog.
        self::arm_watchdog($token);

        $action_id = as_schedule_single_action(
            time(),
            'btl_batch_step',
            [
                'token' => $token,
                'offset' => 0,
            ],
            self::GROUP
        );

        if (!$action_id) {
            self::clear_watchdog($token);
            self::cleanup_storage($token);
            self::delete_lock_if_owned($token);
            self::queue_pending_request($changedCurrencies);
            BTL_Helpers::logger('Scheduler: failed to schedule first batch step.');
            return;
        }

        self::arm_watchdog($token);
    }

    /**
     * Process consecutive chunks for up to roughly 15 seconds per action.
     * If work remains, a new Action Scheduler step is queued at the next offset.
     */
    public static function process_step($token = '', $offset = 0, int $maxSeconds = 5): void
    {
        $token = (string) $token;
        $offset = max(0, (int) $offset);

        if ($token === '') {
            return;
        }

        $deadline = microtime(true) + max(1, min(25, $maxSeconds));
        $pause = max(0, (int) apply_filters('btl_price_sync_pause_us', 100000));
        $canFlushRuntime = function_exists('wp_cache_flush_runtime')
            && function_exists('wp_cache_supports')
            && wp_cache_supports('flush_runtime');

        while (true) {
            $lock = self::read_lock();

            if ($lock === null || ($lock['token'] ?? '') !== $token) {
                self::cleanup_storage($token);
                return;
            }

            $state = self::read_state($token);

            if ($state === null) {
                self::finalize($token);
                return;
            }

            $total = (int) ($state['count'] ?? 0);

            if ($total <= 0 || $offset >= $total) {
                self::finalize($token);
                return;
            }

            if (!self::claim_step($token, $offset)) {
                return;
            }

            $currencies = array_values(array_filter(array_map(
                'strval',
                (array) ($state['currencies'] ?? [])
            )));
            $currencies = $currencies ? $currencies : null;

            $chunk = self::read_ids($token, $state, $offset, self::get_batch_size());

            if (!$chunk) {
                if (self::complete_step($token, $offset, $total)) {
                    self::finalize($token);
                }
                return;
            }

            $chunk_errors = 0;
            $changed = self::process_chunk($chunk, $currencies, $chunk_errors, $token);

            if ($changed > 0) {
                self::bump_changed($token, $changed);
            }
            if ($chunk_errors > 0) {
                self::bump_errors($token, $chunk_errors);
            }

            $next_offset = $offset + count($chunk);

            if (!self::complete_step($token, $offset, $next_offset)) {
                return;
            }

            if ($next_offset >= $total) {
                self::finalize($token);
                return;
            }

            if (microtime(true) >= $deadline) {
                self::queue_step($token, $next_offset);
                return;
            }

            if ($pause > 0) {
                usleep($pause);
            }
            if ($canFlushRuntime) {
                wp_cache_flush_runtime();
            }

            $offset = $next_offset;
        }
    }

    /**
     * @return int Number of products whose price data actually changed.
     */
    public static function process_chunk(
        array $products,
        ?array $currencies = null,
        ?int &$errorCount = null,
        ?string $batchToken = null
    ): int {
        if ($errorCount !== null) {
            $errorCount = 0;
        }

        $products = array_values(array_filter(array_map('intval', $products)));
        if (!$products) {
            return 0;
        }

        $has_invalidation = class_exists('BTL_Invalidation');
        if ($has_invalidation) {
            BTL_Invalidation::suspend();
        }

        BTL_Price_Engine::resetStats();
        $changed_ids = [];
        $samples = [];

        try {
            foreach ($products as $product_id) {
                try {
                    if (BTL_Price_Engine::calculate($product_id, false, $currencies)) {
                        $changed_ids[$product_id] = true;
                    }
                } catch (Throwable $e) {
                    if ($errorCount !== null) {
                        $errorCount++;
                    }
                    $samples[] = '#' . $product_id . ': ' . mb_substr($e->getMessage(), 0, 160);
                    BTL_Helpers::logger(sprintf(
                        'Scheduler: product %d failed: %s',
                        $product_id,
                        $e->getMessage()
                    ));
                }
            }
        } finally {
            if ($has_invalidation) {
                foreach (BTL_Invalidation::resume() as $deferred_id) {
                    $changed_ids[(int) $deferred_id] = true;
                }
            }
        }

        $stats = BTL_Price_Engine::takeStats();
        if ($batchToken !== null && $batchToken !== '') {
            self::bump_diag($batchToken, $stats, $samples);
        }

        if (!$changed_ids) {
            return 0;
        }

        if (function_exists('wc_delete_product_transients')) {
            foreach (array_keys($changed_ids) as $changed_id) {
                wc_delete_product_transients((int) $changed_id);
            }
        }

        if ($has_invalidation) {
            foreach (array_keys($changed_ids) as $changed_id) {
                BTL_Invalidation::bustPricingCache((int) $changed_id);
            }
        }

        if (!function_exists('btl_queue_revalidation') || !$has_invalidation) {
            return count($changed_ids);
        }

        $tags = [];
        foreach (array_keys($changed_ids) as $product_id) {
            foreach (BTL_Invalidation::tagsForProduct(
                (int) $product_id,
                BTL_Invalidation::SCOPE_PRICING
            ) as $tag) {
                $tags[$tag] = true;
            }
        }

        if ($tags) {
            if ($batchToken !== null && $batchToken !== '') {
                self::append_batch_tags($batchToken, array_keys($tags));
            } else {
                btl_queue_revalidation(array_keys($tags));
            }
        }

        return count($changed_ids);
    }

    private static function bump_diag(string $token, array $stats, array $samples): void
    {
        if (!$stats && !$samples) {
            return;
        }

        $key = self::state_key($token);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $state = get_option($key, null);
            if (!is_array($state)) {
                return;
            }

            $next = $state;
            $merged = (array) ($state['stats'] ?? []);
            foreach ($stats as $name => $count) {
                $merged[$name] = (int) ($merged[$name] ?? 0) + (int) $count;
            }
            $next['stats'] = $merged;

            if ($samples) {
                $next['samples'] = array_slice(
                    array_merge((array) ($state['samples'] ?? []), $samples),
                    -5
                );
            }

            if (self::compare_and_swap_option($key, $state, $next)) {
                return;
            }
        }
    }

    public static function activeToken(): string
    {
        $lock = self::read_lock();
        return $lock !== null ? (string) ($lock['token'] ?? '') : '';
    }

    /**
     * Finds every published variable-product parent that has a published/private
     * variation. Currency filtering is intentionally left to Price_Engine::calculate().
     */
    public static function get_affected_product_ids(array $currencies = []): array
    {
        global $wpdb;

        $currencies = self::normalize_currencies($currencies);
        $join = '';
        $where = '';
        $params = [];

        if ($currencies) {
            $placeholders = implode(',', array_fill(0, count($currencies), '%s'));
            $join = "LEFT JOIN {$wpdb->postmeta} cur ON cur.post_id = v.ID AND cur.meta_key = '_btl_pricing_currency'";
            $where = "AND (cur.meta_value IS NULL OR cur.meta_value = '' OR cur.meta_value IN ({$placeholders}))";
            $params = $currencies;
        }

        $sql = "SELECT DISTINCT v.post_parent
                FROM {$wpdb->posts} v
                INNER JOIN {$wpdb->posts} parent
                    ON parent.ID = v.post_parent
                {$join}
                WHERE v.post_type = 'product_variation'
                  AND v.post_status IN ('publish', 'private')
                  AND v.post_parent > 0
                  AND parent.post_type = 'product'
                  AND parent.post_status = 'publish'
                  {$where}
                ORDER BY v.post_parent ASC";

        $raw = $params ? $wpdb->get_col($wpdb->prepare($sql, $params)) : $wpdb->get_col($sql);
        if (!$raw) {
            return [];
        }

        $ids = array_values(array_unique(array_filter(
            array_map('intval', (array) $raw),
            static fn(int $id): bool => $id > 0
        )));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /**
     * Backfill for variation discount-boundary actions that were never scheduled
     * or were lost. Work is grouped by parent and currency, and markers are only
     * written after a successful calculate() call.
     */
    public static function sweep_expired_discounts($afterVariationId = 0): void
    {
        $afterVariationId = max(0, (int) $afterVariationId);
        $sweepLimit = 20;
        if (!function_exists('wc_get_product')) {
            return;
        }

        global $wpdb;
        $now = time();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT
                variation.ID AS variation_id,
                variation.post_parent AS product_id,
                MAX(CAST(discount.meta_value AS UNSIGNED)) AS end_at,
                COALESCE(MAX(CAST(swept.meta_value AS UNSIGNED)), 0) AS swept_at
             FROM {$wpdb->posts} variation
             INNER JOIN {$wpdb->posts} parent
                ON parent.ID = variation.post_parent
               AND parent.post_type = 'product'
               AND parent.post_status = 'publish'
             INNER JOIN {$wpdb->postmeta} discount
                ON discount.post_id = variation.ID
               AND discount.meta_key IN ('_btl_game_discount_end_at', '_btl_commission_discount_end_at')
             LEFT JOIN {$wpdb->postmeta} swept
                ON swept.post_id = variation.ID
               AND swept.meta_key = '_btl_discount_swept'
             WHERE variation.ID > %d
               AND variation.post_type = 'product_variation'
               AND variation.post_status IN ('publish', 'private')
               AND variation.post_parent > 0
               AND CAST(discount.meta_value AS UNSIGNED) BETWEEN 1 AND %d
             GROUP BY variation.ID, variation.post_parent
             HAVING end_at > swept_at
             ORDER BY variation.ID ASC
             LIMIT {$sweepLimit}",
            $afterVariationId,
            $now
        ));

        $groups = [];
        $rates = BTL_Price_Engine::rates();

        foreach ((array) $rows as $row) {
            $variationId = (int) ($row->variation_id ?? 0);
            $productId = (int) ($row->product_id ?? 0);
            $endAt = (int) ($row->end_at ?? 0);

            if ($variationId < 1 || $productId < 1 || $endAt < 1) {
                continue;
            }

            $variation = wc_get_product($variationId);
            if (!$variation instanceof WC_Product_Variation) {
                continue;
            }

            $region = BTL_Region_Registry::fromVariation($variation);
            $currency = strtoupper((string) ($region['currency'] ?? ''));
            if ($currency === '') {
                BTL_Helpers::logger(sprintf(
                    'DiscountSweep: variation %d has an unsupported region; leaving it for a later sweep.',
                    $variationId
                ));
                continue;
            }

            $rate = isset($rates[$currency]) ? (float) $rates[$currency] : 0.0;
            if ($rate <= 0) {
                BTL_Helpers::logger(sprintf(
                    'DiscountSweep: rate for %s is unavailable; variation %d remains pending.',
                    $currency,
                    $variationId
                ));
                continue;
            }

            $basePrice = BTL_Price_Engine::priceValue($variation->get_meta('base_foreign_price'));
            if ($basePrice === null) {
                // No source price exists to recalculate. Marking this prevents an
                // endless sweep; normal product/variation saves will still run the engine.
                update_post_meta($variationId, '_btl_discount_swept', (string) $endAt);
                continue;
            }

            $groups[$productId][$currency][] = [
                'variation_id' => $variationId,
                'end_at' => $endAt,
            ];
        }

        $revalidationTags = [];

        foreach ($groups as $productId => $currencies) {
            $product = wc_get_product((int) $productId);
            if (!$product instanceof WC_Product_Variable) {
                continue;
            }

            foreach ($currencies as $currency => $variationRows) {
                $hasInvalidation = class_exists('BTL_Invalidation');
                $changed = false;
                $calculationSucceeded = false;
                $deferredIds = [];

                if ($hasInvalidation) {
                    BTL_Invalidation::suspend();
                }

                try {
                    $changed = BTL_Price_Engine::calculate(
                        (int) $productId,
                        false,
                        [(string) $currency]
                    );
                    $calculationSucceeded = true;
                } catch (Throwable $e) {
                    BTL_Helpers::logger(sprintf(
                        'DiscountSweep: product %d (%s) failed: %s',
                        (int) $productId,
                        (string) $currency,
                        $e->getMessage()
                    ));
                } finally {
                    if ($hasInvalidation) {
                        $deferredIds = BTL_Invalidation::resume();
                    }
                }

                $affectedIds = $deferredIds;
                if ($changed) {
                    $affectedIds[] = (int) $productId;
                }
                $affectedIds = array_values(array_unique(array_filter(array_map('intval', $affectedIds))));

                foreach ($affectedIds as $affectedId) {
                    if (function_exists('wc_delete_product_transients')) {
                        wc_delete_product_transients($affectedId);
                    }
                    if ($hasInvalidation) {
                        BTL_Invalidation::bustPricingCache($affectedId);
                        foreach (BTL_Invalidation::tagsForProduct(
                            $affectedId,
                            BTL_Invalidation::SCOPE_PRICING
                        ) as $tag) {
                            $revalidationTags[$tag] = true;
                        }
                    }
                }

                // A thrown error may follow a partial save. Keep its markers unset
                // so the next sweep retries the full parent/currency calculation.
                if (!$calculationSucceeded) {
                    continue;
                }

                foreach ($variationRows as $variationRow) {
                    update_post_meta(
                        (int) $variationRow['variation_id'],
                        '_btl_discount_swept',
                        (string) (int) $variationRow['end_at']
                    );
                }
            }
        }

        if ($revalidationTags && function_exists('btl_queue_revalidation')) {
            btl_queue_revalidation(array_keys($revalidationTags));
        }

        // Never process an unbounded expiry backlog in one PHP request. Continue
        // with the next variation-ID window as a separate Action Scheduler job.
        if (count((array) $rows) >= $sweepLimit && function_exists('as_schedule_single_action')) {
            $lastRow = end($rows);
            $lastVariationId = (int) ($lastRow->variation_id ?? 0);
            if ($lastVariationId > $afterVariationId) {
                $args = [$lastVariationId];
                if (!function_exists('as_has_scheduled_action') || !as_has_scheduled_action(
                    'btl_discount_sweep_continue',
                    $args,
                    self::GROUP
                )) {
                    as_schedule_single_action(
                        time() + 30,
                        'btl_discount_sweep_continue',
                        $args,
                        self::GROUP
                    );
                }
            }
        }

        $expiredGlobalEnds = [];
        foreach (['game', 'commission'] as $type) {
            $discount = BTL_Pricing_Settings::globalDiscount($type);
            $end = (int) ($discount['end'] ?? 0);
            if (!empty($discount['configured']) && $end > 0 && $end <= $now) {
                $expiredGlobalEnds[] = $end;
            }
        }

        if ($expiredGlobalEnds && function_exists('as_schedule_single_action')) {
            $latestEnd = max($expiredGlobalEnds);
            $alreadySwept = (int) get_option('btl_discount_sweep_global_done', 0);
            if ($latestEnd > $alreadySwept) {
                self::schedule([]);
                update_option('btl_discount_sweep_global_done', $latestEnd, false);
            }
        }
    }

    // ---------------------------------------------------------------------
    // Batch state. The ID list is stored in fixed-size option rows so a worker
    // only unserializes the window it needs instead of the whole catalog on
    // every single step.
    // ---------------------------------------------------------------------

    private static function state_key(string $token): string
    {
        return self::STATE_PREFIX . $token;
    }

    private static function chunk_key(string $token, int $row): string
    {
        return self::STATE_PREFIX . $token . self::CHUNK_SUFFIX . $row;
    }

    private static function batch_tags_key(string $token): string
    {
        return self::BATCH_TAGS_PREFIX . $token;
    }

    private static function write_state(string $token, array $ids, array $currencies): void
    {
        $rows = array_chunk($ids, self::IDS_PER_ROW);

        foreach ($rows as $index => $row_ids) {
            $key = self::chunk_key($token, (int) $index);
            delete_option($key);
            add_option($key, $row_ids, '', 'no');
        }

        delete_option(self::state_key($token));
        add_option(self::state_key($token), [
            'count' => count($ids),
            'rows' => count($rows),
            'per_row' => self::IDS_PER_ROW,
            'currencies' => $currencies,
            'changed' => 0,
            'errors' => 0,
        ], '', 'no');

        delete_option(self::batch_tags_key($token));
        add_option(self::batch_tags_key($token), [], '', 'no');
    }

    private static function append_batch_tags(string $token, array $tags): void
    {
        $tags = array_values(array_unique(array_filter(array_map('strval', $tags))));
        if ($token === '' || !$tags) {
            return;
        }

        $key = self::batch_tags_key($token);
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $current = get_option($key, null);
            $current = is_array($current) ? $current : [];
            $next = array_values(array_unique(array_merge($current, $tags)));

            if ($current === $next) {
                return;
            }

            if (self::compare_and_swap_option($key, $current, $next)) {
                return;
            }
        }

        BTL_Helpers::logger(sprintf(
            'Scheduler: unable to persist revalidation tags for batch %s.',
            $token
        ));
    }

    private static function read_state(string $token): ?array
    {
        $state = get_option(self::state_key($token), null);

        return (is_array($state) && isset($state['count'])) ? $state : null;
    }

    private static function read_ids(string $token, array $state, int $offset, int $length): array
    {
        $per_row = max(1, (int) ($state['per_row'] ?? self::IDS_PER_ROW));
        $rows = (int) ($state['rows'] ?? 0);
        $length = max(1, $length);

        $ids = [];

        for ($row = intdiv($offset, $per_row); $row < $rows; $row++) {
            $values = get_option(self::chunk_key($token, $row), []);

            if (!is_array($values) || !$values) {
                continue;
            }

            $row_start = $row * $per_row;
            $skip = max(0, $offset - $row_start);

            foreach (array_slice($values, $skip, $length - count($ids)) as $id) {
                $ids[] = (int) $id;
            }

            if (count($ids) >= $length) {
                break;
            }
        }

        return $ids;
    }

    private static function bump_changed(string $token, int $count): void
    {
        if ($count <= 0) {
            return;
        }

        $key = self::state_key($token);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $state = get_option($key, null);
            if (!is_array($state)) {
                return;
            }

            $next = $state;
            $next['changed'] = (int) ($state['changed'] ?? 0) + $count;
            if (self::compare_and_swap_option($key, $state, $next)) {
                return;
            }
        }
    }

    private static function bump_errors(string $token, int $count): void
    {
        if ($count <= 0) {
            return;
        }

        $key = self::state_key($token);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $state = get_option($key, null);
            if (!is_array($state)) {
                return;
            }

            $next = $state;
            $next['errors'] = (int) ($state['errors'] ?? 0) + $count;
            if (self::compare_and_swap_option($key, $state, $next)) {
                return;
            }
        }
    }

    private static function claim_step(string $token, int $offset): bool
    {
        $lock = self::read_lock();
        if ($lock === null || ($lock['token'] ?? '') !== $token) {
            return false;
        }

        if ($offset < (int) ($lock['offset'] ?? 0)) {
            return false;
        }

        $now = time();
        if (!empty($lock['step_running']) && (int) ($lock['step_lease'] ?? 0) > $now) {
            return false;
        }

        $before = $lock;
        $lock['step_running'] = true;
        $lock['step_offset'] = $offset;
        $lock['step_lease'] = $now + self::STEP_LEASE;
        $lock['expires_at'] = $now + self::LOCK_TTL;
        $lock['touched'] = $now;

        return self::replace_lock_if_owned($token, $before, $lock);
    }

    private static function complete_step(string $token, int $offset, int $next_offset): bool
    {
        $lock = self::read_lock();
        if (
            $lock === null ||
            ($lock['token'] ?? '') !== $token ||
            empty($lock['step_running']) ||
            (int) ($lock['step_offset'] ?? -1) !== $offset
        ) {
            return false;
        }

        $before = $lock;
        $lock['step_running'] = false;
        $lock['step_lease'] = 0;
        $lock['offset'] = max((int) ($lock['offset'] ?? 0), $next_offset);
        $lock['expires_at'] = time() + self::LOCK_TTL;
        $lock['touched'] = time();

        return self::replace_lock_if_owned($token, $before, $lock);
    }

    private static function queue_step(string $token, int $offset): void
    {
        if (self::$driven) {
            return;
        }
        if (!function_exists('as_schedule_single_action')) {
            return;
        }

        if (function_exists('as_has_scheduled_action') && as_has_scheduled_action(
            'btl_batch_step',
            ['token' => $token, 'offset' => $offset],
            self::GROUP
        )) {
            return;
        }

        $action_id = as_schedule_single_action(
            time() + 5,
            'btl_batch_step',
            [
                'token' => $token,
                'offset' => $offset,
            ],
            self::GROUP
        );

        if ($action_id) {
            return;
        }

        BTL_Helpers::logger(sprintf(
            'Scheduler: failed to schedule next batch step for token %s at offset %d; retrying.',
            $token,
            $offset
        ));

        $action_id = as_schedule_single_action(
            time() + 30,
            'btl_batch_step',
            [
                'token' => $token,
                'offset' => $offset,
            ],
            self::GROUP
        );

        if (!$action_id) {
            BTL_Helpers::logger(
                'Scheduler: batch step could not be scheduled at all — the watchdog will resume it.'
            );
        }
    }

    /**
     * A fatal error inside a worker (OOM, timeout) leaves the chain dead: Action
     * Scheduler marks the action failed and nothing reschedules it, so the rest of
     * the catalog silently keeps stale prices. The watchdog resumes from the last
     * offset the lock recorded.
     */
    private static function arm_watchdog(string $token): void
    {
        if (!function_exists('as_schedule_single_action')) {
            return;
        }

        if (function_exists('as_has_scheduled_action') && as_has_scheduled_action(
            'btl_batch_watchdog',
            ['token' => $token],
            self::GROUP
        )) {
            return;
        }

        as_schedule_single_action(
            time() + self::WATCHDOG_IDLE,
            'btl_batch_watchdog',
            ['token' => $token],
            self::GROUP
        );
    }

    private static function clear_watchdog(string $token): void
    {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('btl_batch_watchdog', ['token' => $token], self::GROUP);
        }
    }

    public static function watchdog($token = ''): void
    {
        $token = (string) $token;

        if ($token === '') {
            return;
        }

        $lock = self::read_lock();

        if ($lock === null || ($lock['token'] ?? '') !== $token) {
            return;
        }

        $touched = (int) ($lock['touched'] ?? 0);
        $resume_from = max(0, (int) ($lock['offset'] ?? 0));

        if ($touched > 0 && (time() - $touched) < self::WATCHDOG_IDLE) {
            self::arm_watchdog($token);
            return;
        }

        if (!empty($lock['step_running']) && (int) ($lock['step_lease'] ?? 0) > time()) {
            self::arm_watchdog($token);
            return;
        }

        if (
            function_exists('as_has_scheduled_action') &&
            as_has_scheduled_action('btl_batch_step', ['token' => $token, 'offset' => $resume_from], self::GROUP)
        ) {
            self::arm_watchdog($token);
            return;
        }

        $resumes = (int) ($lock['resumes'] ?? 0);
        $lock_before = $lock;

        if ($resumes >= self::MAX_RESUMES) {
            BTL_Helpers::logger(sprintf('Scheduler: abandoning batch %s after %d resume attempts (last offset %d).', $token, $resumes, $resume_from));
            self::finalize($token, true);
            return;
        }

        if ((int) ($lock['resume_offset'] ?? -1) === $resume_from) {
            $skip_to = $resume_from + self::get_batch_size();
            BTL_Helpers::logger(sprintf('Scheduler: batch %s stalled twice at offset %d — skipping to %d.', $token, $resume_from, $skip_to));
            $resume_from = $skip_to;
            $lock['skipped'] = (int) ($lock['skipped'] ?? 0) + 1;
        }

        $lock['expires_at'] = time() + self::LOCK_TTL;
        $lock['touched'] = time();
        $lock['offset'] = $resume_from;
        $lock['resumes'] = $resumes + 1;
        $lock['resume_offset'] = $resume_from;

        if (!self::replace_lock_if_owned($token, $lock_before, $lock)) {
            return;
        }

        BTL_Helpers::logger(sprintf('Scheduler: watchdog resuming stalled batch %s at offset %d.', $token, $resume_from));

        self::arm_watchdog($token);
        self::queue_step($token, $resume_from);
    }

    private static function queue_batch_revalidation(string $token): void
    {
        if ($token === '' || !function_exists('btl_queue_revalidation')) {
            return;
        }

        $state = self::read_state($token);
        $changed = (int) ($state['changed'] ?? 0);
        $tags = get_option(self::batch_tags_key($token), []);
        $tags = is_array($tags) ? $tags : [];

        if ($changed > 0) {
            $tags[] = 'products-pricing';
        }

        $tags = array_values(array_unique(array_filter(array_map('strval', $tags))));
        if ($tags) {
            btl_queue_revalidation($tags);
        }
    }

    private static function finalize(string $token, bool $abandoned = false): void
    {
        $lock = self::read_lock();
        if ($lock === null || ($lock['token'] ?? '') !== $token) {
            return;
        }

        $state = self::read_state($token);
        $changed = $state !== null ? (int) ($state['changed'] ?? 0) : 0;
        $errors = $state !== null ? (int) ($state['errors'] ?? 0) : 0;
        $total = $state !== null ? (int) ($state['count'] ?? 0) : 0;
        $stats = $state !== null ? (array) ($state['stats'] ?? []) : [];
        $samples = $state !== null ? array_values((array) ($state['samples'] ?? [])) : [];
        $skipped = (int) ($lock['skipped'] ?? 0);
        $started = (int) ($lock['started'] ?? 0);

        self::queue_batch_revalidation($token);

        self::cleanup_storage($token);
        self::delete_lock_if_owned($token);
        self::clear_watchdog($token);

        update_option('btl_pricing_last_batch', [
            'finished_at' => time(),
            'started_at' => $started,
            'duration' => $started > 0 ? time() - $started : 0,
            'total' => $total,
            'changed' => $changed,
            'errors' => $errors,
            'skipped' => $skipped,
            'stats' => $stats,
            'samples' => $samples,
            'abandoned' => $abandoned,
            'incomplete' => $abandoned || $skipped > 0 || $errors > 0,
        ], false);

        $pending = self::take_pending_request();
        if ($pending !== null) {
            self::schedule($pending['currencies'] ?? []);
        }
    }

    public static function status(): array
    {
        $now = time();
        $last = get_option('btl_pricing_last_batch', []);
        $revalidation = class_exists('BTL_Revalidator') ? BTL_Revalidator::stats() : [];

        $out = [
            'state' => 'idle',
            'phase' => 'idle',
            'total' => 0,
            'offset' => 0,
            'percent' => 0,
            'elapsed' => 0,
            'eta' => null,
            'idle' => 0,
            'changed' => 0,
            'errors' => 0,
            'resumes' => 0,
            'skipped' => 0,
            'stats' => [],
            'samples' => [],
            'pending' => self::read_pending_request() !== null,
            'cronDisabled' => defined('DISABLE_WP_CRON') && DISABLE_WP_CRON,
            'last' => is_array($last) ? $last : [],
            'revalidation' => $revalidation,
            'runner' => class_exists('BTL_Pricing_Tick') ? BTL_Pricing_Tick::runnerStatus() : [],
        ];

        $lock = self::read_lock();
        if ($lock === null || empty($lock['token'])) {
            $queued = (int) ($revalidation['pending'] ?? 0) + (int) ($revalidation['claimed'] ?? 0);
            if (!empty($revalidation['configured']) && $queued > 0) {
                $out['phase'] = 'publishing';
            }
            return $out;
        }

        $state = self::read_state((string) $lock['token']);
        $total = (int) ($state['count'] ?? 0);
        $offset = min($total, max(0, (int) ($lock['offset'] ?? 0)));
        $started = (int) ($lock['started'] ?? 0);
        $elapsed = $started > 0 ? max(0, $now - $started) : 0;

        $out['state'] = self::lock_is_active($lock) ? 'running' : 'stale';
        $out['phase'] = 'pricing';
        $out['total'] = $total;
        $out['offset'] = $offset;
        $out['percent'] = $total > 0 ? (int) floor(($offset / $total) * 100) : 0;
        $out['elapsed'] = $elapsed;
        $out['eta'] = ($offset > 0 && $elapsed > 0 && $total > $offset)
            ? (int) ceil(($elapsed / $offset) * ($total - $offset))
            : null;
        $out['idle'] = max(0, $now - (int) ($lock['touched'] ?? $now));
        $out['changed'] = (int) ($state['changed'] ?? 0);
        $out['errors'] = (int) ($state['errors'] ?? 0);
        $out['resumes'] = (int) ($lock['resumes'] ?? 0);
        $out['skipped'] = (int) ($lock['skipped'] ?? 0);
        $out['stats'] = (array) ($state['stats'] ?? []);
        $out['samples'] = array_values((array) ($state['samples'] ?? []));

        return $out;
    }

    public static function drive(int $seconds = 3): array
    {
        $seconds = max(1, min(25, $seconds));
        $deadline = microtime(true) + $seconds;
        $recovered = false;
        self::$driven = true;

        try {
            while (microtime(true) < $deadline) {
                $lock = self::read_lock();

                if ($lock === null || empty($lock['token'])) {
                    break;
                }

                if (!self::lock_is_active($lock)) {
                    if ($recovered) {
                        break;
                    }
                    $recovered = true;
                    self::schedule([]);
                    continue;
                }

                $remaining = max(1, (int) floor($deadline - microtime(true)));
                self::process_step(
                    (string) $lock['token'],
                    (int) ($lock['offset'] ?? 0),
                    $remaining
                );
                break;
            }
        } finally {
            self::$driven = false;
        }

        if (self::read_lock() === null && class_exists('BTL_Revalidator') && BTL_Revalidator::due_work()) {
            BTL_Revalidator::flush();
        }

        return self::status();
    }

    private static function normalize_currencies(array $currencies): array
    {
        $currencies = array_map(
            static fn($value): string => strtoupper(trim((string) $value)),
            $currencies
        );

        $currencies = array_values(array_unique(array_filter(
            $currencies,
            static fn(string $value): bool => $value !== ''
        )));

        return $currencies;
    }

    private static function queue_pending_request(array $currencies): void
    {
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $option_current = get_option(self::PENDING_OPTION, null);
            $legacy_current = $option_current === null ? get_transient(self::PENDING_KEY) : null;
            $current = is_array($option_current)
                ? $option_current
                : (is_array($legacy_current) ? $legacy_current : null);
            $next = $current ?? [
                'full' => empty($currencies),
                'currencies' => $currencies,
            ];

            if ($current !== null && !empty($current['full'])) {
                return;
            }
            if ($current !== null && empty($currencies)) {
                $next['full'] = true;
                $next['currencies'] = [];
            } elseif ($current !== null) {
                $next['currencies'] = self::normalize_currencies(array_merge(
                    (array) ($current['currencies'] ?? []),
                    $currencies
                ));
            }

            $saved = $option_current === null
                ? add_option(self::PENDING_OPTION, $next, '', 'no')
                : self::compare_and_swap_option(self::PENDING_OPTION, $current, $next);
            if ($saved) {
                if ($legacy_current !== null) {
                    delete_transient(self::PENDING_KEY);
                }
                return;
            }
        }

        BTL_Helpers::logger('Scheduler: pending request CAS retries exhausted.');
    }

    private static function read_pending_request(): ?array
    {
        $pending = get_option(self::PENDING_OPTION, null);
        if (is_array($pending)) {
            return $pending;
        }

        // Read legacy transient state during the compatibility window.
        $pending = get_transient(self::PENDING_KEY);
        return is_array($pending) ? $pending : null;
    }

    private static function take_pending_request(): ?array
    {
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $pending = get_option(self::PENDING_OPTION, null);
            if (is_array($pending)) {
                if (self::compare_and_swap_option(self::PENDING_OPTION, $pending, null)) {
                    delete_transient(self::PENDING_KEY);
                    return $pending;
                }
                continue;
            }

            $legacy = get_transient(self::PENDING_KEY);
            if (is_array($legacy)) {
                delete_transient(self::PENDING_KEY);
                return $legacy;
            }
            return null;
        }

        return null;
    }

    private static function clear_pending_request(): void
    {
        delete_option(self::PENDING_OPTION);
        delete_transient(self::PENDING_KEY);
    }

    private static function read_lock(): ?array
    {
        $raw = get_option(self::LOCK_OPTION, null);

        if (is_array($raw)) {
            return $raw;
        }

        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }

    private static function lock_is_active(array $lock): bool
    {
        return !empty($lock['token'])
            && max((int) ($lock['expires_at'] ?? 0), (int) ($lock['step_lease'] ?? 0)) > time();
    }

    private static function compare_and_swap_option(string $name, $old, $new): bool
    {
        if ($old === null) {
            if ($new === null) {
                return get_option($name, null) === null;
            }
            return add_option($name, $new, '', 'no');
        }

        global $wpdb;
        if ($new === null) {
            $deleted = $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name=%s AND option_value=%s",
                $name,
                maybe_serialize($old)
            ));
            if ($deleted) {
                wp_cache_delete($name, 'options');
            }
            return (bool) $deleted;
        }
        $old_serialized = maybe_serialize($old);
        $new_serialized = maybe_serialize($new);
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value=%s
              WHERE option_name=%s AND option_value=%s",
            $new_serialized,
            $name,
            $old_serialized
        ));

        if ($updated === 1) {
            wp_cache_delete($name, 'options');
            return true;
        }

        return false;
    }

    private static function replace_lock_if_owned(string $token, array $before, array $after): bool
    {
        if (($before['token'] ?? '') !== $token || ($after['token'] ?? '') !== $token) {
            return false;
        }

        return self::compare_and_swap_option(
            self::LOCK_OPTION,
            wp_json_encode($before),
            wp_json_encode($after)
        );
    }

    private static function delete_lock_if_owned($owner): bool
    {
        $token = is_array($owner) ? (string) ($owner['token'] ?? '') : (string) $owner;
        if ($token === '') {
            return false;
        }

        global $wpdb;
        $raw = get_option(self::LOCK_OPTION, null);
        $lock = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($lock) || ($lock['token'] ?? '') !== $token || !is_string($raw)) {
            return false;
        }

        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name=%s AND option_value=%s",
            self::LOCK_OPTION,
            $raw
        ));
        if ($deleted) {
            wp_cache_delete(self::LOCK_OPTION, 'options');
        }
        return (bool) $deleted;
    }

    private static function cleanup_storage(string $token): void
    {
        if ($token === '') {
            return;
        }

        $state = get_option(self::state_key($token), null);
        $rows = is_array($state) ? (int) ($state['rows'] ?? 0) : 0;

        for ($row = 0; $row < $rows; $row++) {
            delete_option(self::chunk_key($token, $row));
        }

        if ($rows === 0) {
            // Orphaned rows (state row lost, chunks left behind).
            global $wpdb;

            $like = $wpdb->esc_like(self::STATE_PREFIX . $token . self::CHUNK_SUFFIX) . '%';
            $names = $wpdb->get_col($wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $like
            ));

            foreach ((array) $names as $name) {
                delete_option($name);
            }
        }

        delete_option(self::state_key($token));
        delete_option(self::batch_tags_key($token));
    }

    /** @deprecated Legacy compatibility for already scheduled actions. */
    public static function legacy_forwarder($offset = 0, $iteration = 0): void
    {
    }

    /** @deprecated Legacy compatibility for already scheduled actions. */
    public static function legacy_chunk_forwarder($products = []): void
    {
        self::process_chunk(is_array($products) ? $products : []);
    }

    /** @deprecated Legacy compatibility for already scheduled actions. */
    public static function legacy_cleanup(): void
    {
        $lock = self::read_lock();
        if ($lock !== null && !self::lock_is_active($lock)) {
            $token = (string) ($lock['token'] ?? '');
            self::queue_batch_revalidation($token);
            self::cleanup_storage($token);
            self::delete_lock_if_owned($lock);
        }
    }
}
