<?php

defined('ABSPATH') || exit;

final class BTL_Price_Engine
{
    private static array $running = [];
    private static ?array $memoryRates = null;

    public static function boot(): void
    {
        add_action(
            'woocommerce_process_product_meta',
            [self::class, 'handle_product_update'],
            99
        );

        add_action(
            'woocommerce_save_product_variation',
            [self::class, 'handle_product_update'],
            99
        );
        add_action(
            'btl_pricing_discount_boundary',
            [self::class, 'handle_discount_boundary'],
            10,
            2
        );
    }

    private static array $stats = [];

    public static function resetStats(): void
    {
        self::$stats = [];
    }

    public static function takeStats(): array
    {
        $stats = self::$stats;
        self::$stats = [];
        return $stats;
    }

    private static function stat(string $key): void
    {
        self::$stats[$key] = (self::$stats[$key] ?? 0) + 1;
    }

    public static function handle_product_update(
        int $product_id
    ): void {
        self::calculate(
            $product_id,
            true
        );
    }

    public static function calculate(
        int $product_id,
        bool $notify = true,
        ?array $currencies = null
    ): bool {
        $pinned_id = 0;
        $guard_id = 0;

        try {
            $product = wc_get_product(
                $product_id
            );

            if (!$product) {
                return false;
            }

            if ($product->is_type('variation')) {
                $product_id =
                    $product->get_parent_id();

                $product = wc_get_product(
                    $product_id
                );

                if (!$product) {
                    return false;
                }
            }

            if (isset(self::$running[$product_id])) {
                return false;
            }

            $guard_id = $product_id;
            self::$running[$guard_id] = true;

            $rates = self::rates();

            if (class_exists('BTL_Invalidation')) {
                $pinned_id = $product_id;

                BTL_Invalidation::pin_scope(
                    $pinned_id,
                    BTL_Invalidation::SCOPE_PRICING
                );
            }

            $currencies = self::normalize_currencies($currencies);

            $items = $product->is_type('variable')
                ? $product->get_children()
                : [$product_id];

            if ($currencies !== null && $product->is_type('variable')) {
                $items = array_values(array_filter(
                    $items,
                    static function ($item_id) use ($currencies): bool {
                        $item = wc_get_product((int)$item_id);
                        $currency = $item ? self::variationCurrency($item) : null;
                        return in_array($currency, $currencies, true);
                    }
                ));
            }

            $changed = false;

            foreach ($items as $item_id) {
                $variation = wc_get_product(
                    $item_id
                );

                if (!$variation) {
                    continue;
                }

                if (
                    $currencies !== null &&
                    !in_array(
                        self::variationCurrency($variation),
                        $currencies,
                        true
                    )
                ) {
                    continue;
                }

                if (
                    self::process_variation(
                        $variation,
                        $rates
                    )
                ) {
                    $changed = true;
                }
            }

            if (
                $changed &&
                $product->is_type('variable')
            ) {
                WC_Product_Variable::sync(
                    $product_id
                );
            }

            if ($changed) {
                clean_post_cache($product_id);

                if (
                    function_exists('wc_delete_product_transients')
                    && !(
                        class_exists('BTL_Invalidation')
                        && is_callable(['BTL_Invalidation', 'is_suspended'])
                        && BTL_Invalidation::is_suspended()
                    )
                ) {
                    wc_delete_product_transients($product_id);
                }

                wp_cache_delete(
                    "variations_v2_{$product_id}",
                    'btl'
                );
            }

            if (class_exists('BTL_GraphQL')) {
                BTL_GraphQL::invalidate_archive_pricing($product_id);
            }

            if (
                $changed &&
                $notify &&
                class_exists('BTL_Invalidation')
            ) {
                BTL_Invalidation::queueProduct(
                    $product_id,
                    BTL_Invalidation::SCOPE_PRICING
                );
            }

            return $changed;

        } finally {
            if (
                $pinned_id &&
                class_exists('BTL_Invalidation')
            ) {
                BTL_Invalidation::unpin_scope($pinned_id);
            }

            if ($guard_id > 0) {
                unset(self::$running[$guard_id]);
            }
        }
    }

    private static function normalize_currencies(?array $currencies): ?array
    {
        if ($currencies === null) {
            return null;
        }

        $currencies = array_values(array_unique(array_filter(
            array_map(
                static fn($value): string => strtoupper(trim((string) $value)),
                $currencies
            ),
            static fn(string $value): bool => $value !== ''
        )));

        return $currencies;
    }

    private static function process_variation(
        WC_Product $variation,
        array $rates
    ): bool {
        self::stat('variations');

        $region = BTL_Region_Registry::fromVariation($variation);
        $currency = $region['currency'] ?? null;

        if ($region === null || $currency === null || trim((string)$currency) === '') {
            self::stat('no_region');
            return false;
        }

        $currency = strtoupper((string)$currency);
        $rate = isset($rates[$currency]) ? (float)$rates[$currency] : null;
        $base = self::priceValue($variation->get_meta('base_foreign_price'));
        $manual = $variation->get_meta(BTL_Manual_Pricing::KEY);
        $manual = is_array($manual) ? $manual : [];

        if ($base !== null && ($rate === null || $rate <= 0)) {
            self::stat('no_rate');
            if (!$manual && !$variation->get_meta('_btl_manual_active')) return false;
        }

        if ($base === null) {
            self::stat('no_base');
        }

        $gameDiscount = self::effectiveVariationDiscount($variation, 'game', $base);
        $commissionDiscount = self::effectiveVariationDiscount($variation, 'commission');
        $globalCommission = self::globalCommission();

        $regularPrice = null;
        $activePrice = null;

        if (isset($manual['direct']['final'])) {
            $regularPrice = $activePrice = (int) $manual['direct']['final'];
        } elseif ($base !== null && $rate !== null && $rate > 0) {
            [$regularPrice, $activePrice] = self::foreignToToman(
                $base,
                $rate,
                $globalCommission,
                $gameDiscount,
                $commissionDiscount
            );
        }

        $prices = ['direct' => [$regularPrice, $activePrice]];
        foreach (['gift', 'code'] as $method) {
            $prices[$method] = self::deliveryPrices(
                $variation, $method, $gameDiscount, $commissionDiscount,
                $globalCommission, $rate, $manual[$method]['final'] ?? null
            );
        }
        $baseRules = $manual ? array_filter($manual, static fn ($rule): bool => isset($rule['baseOffset'])) : [];
        if ($baseRules) {
            $bases = BTL_Manual_Pricing::applyBaseDependencies([
                'direct' => $variation->get_meta('base_foreign_price'),
                'gift' => $variation->get_meta('_btl_gift_price'),
                'code' => $variation->get_meta('_btl_code_price'),
            ], $manual);
            foreach (array_keys($baseRules) as $method) {
                $foreign = $bases[$method];
                $prices[$method] = [null, null];
                if ($foreign === null || $rate === null || !is_finite($rate) || $rate <= 0 || $foreign * $rate > 999999999999) continue;
                $converted = self::foreignToToman($foreign, $rate, $globalCommission, $gameDiscount, $commissionDiscount);
                if (min($converted) > 0 && max($converted) <= 999999999999) $prices[$method] = $converted;
            }
        }
        $prices = BTL_Manual_Pricing::applyDependencies($prices, $manual);
        [$regularPrice, $activePrice] = $prices['direct'];
        $dirty = self::sync_prices(
            $variation,
            $regularPrice,
            $regularPrice !== null && $activePrice !== $regularPrice ? $activePrice : null,
            $activePrice
        );
        foreach (['gift', 'code'] as $method) {
            [$regular, $final] = $prices[$method];
            $dirty |= self::meta($variation, '_btl_' . $method . '_final_price', $final ?? 'disabled');
            $dirty |= self::meta($variation, '_btl_' . $method . '_regular_price', $regular ?? 'disabled');
        }
        $dirty |= self::meta($variation, '_btl_manual_active', $manual ? '1' : '');
        $dirty |= self::meta($variation, '_btl_pricing_region', $region['region'] ?? '');
        $dirty |= self::meta($variation, '_btl_pricing_currency', $currency);
        $dirty |= self::meta($variation, '_btl_rate_source', self::rateSource($currency));

        if ($dirty) {
            $variation->save();
            self::stat('changed');
            return true;
        }

        self::stat('unchanged');
        return false;
    }
    private static function foreignToToman(
        float $foreign,
        float $rate,
        float $commissionPercent,
        float $gameDiscount,
        float $commissionDiscount
    ): array {
        $converted = $foreign * $rate;
        $commission = $converted * ($commissionPercent / 100);
        $effectiveCommission = $commission * (1 - ($commissionDiscount / 100));
        $regular = (int) round($converted + $commission);
        $active = (int) round(self::applyDiscount($converted, $gameDiscount) + $effectiveCommission);

        return [$regular, $active];
    }

    private static function variationCurrency(WC_Product $variation): ?string
    {
        $region = BTL_Region_Registry::fromVariation($variation);
        return $region !== null && !empty($region['currency'])
            ? strtoupper((string)$region['currency'])
            : null;
    }

    private static function sync_prices(
        WC_Product $product,
        ?int $regular,
        ?int $sale,
        ?int $active
    ): bool {
        $dirty = false;
        $regularValue = $regular === null ? '' : (string)$regular;
        $activeValue = $active === null ? '' : (string)$active;

        if ((string)$product->get_regular_price() !== $regularValue) {
            $product->set_regular_price($regularValue);
            $dirty = true;
        }

        $current_sale =
            (string)$product->get_sale_price();

        if ($sale === null) {
            if ($current_sale !== '') {
                $product->set_sale_price('');
                $dirty = true;
            }
        } elseif (
            $current_sale === '' ||
            (float)$current_sale !== (float)$sale
        ) {
            $product->set_sale_price(
                (string)$sale
            );
            $dirty = true;
        }

        if ((string)$product->get_price() !== $activeValue) {
            $product->set_price($activeValue);
            $dirty = true;
        }

        return $dirty;
    }

    private static function deliveryPrices(
        WC_Product $product,
        string $method,
        float $gameDiscount,
        float $commissionDiscount,
        float $globalCommission,
        ?float $rate,
        ?int $manualPrice
    ): array {
        $newKey = $method === 'gift' ? '_btl_gift_price' : '_btl_code_price';
        if ($manualPrice !== null) return [$manualPrice, $manualPrice];

        $rawNewPrice = $product->get_meta($newKey);
        $foreign = self::priceValue($rawNewPrice);
        $legacyToman = null;

        if ($foreign === null && trim((string)$rawNewPrice) === '') {
            if (in_array($method, self::legacyPendingMethods($product), true)) {
                $legacyKey = $method === 'gift' ? '_gift_price_toman' : '_code_price_toman';
                $legacyToman = self::priceValue($product->get_meta($legacyKey));
            }
        }

        $regular = null;
        $final = null;

        if ($foreign !== null) {
            if ($rate !== null && $rate > 0) {
                [$regular, $final] = self::foreignToToman(
                    $foreign,
                    $rate,
                    $globalCommission,
                    $gameDiscount,
                    $commissionDiscount
                );
            }
        } elseif ($legacyToman !== null) {
            $regular = (int) round($legacyToman);
            $final = self::applyDiscount($regular, $gameDiscount);
        }

        return [$regular, $final];
    }

    private static function applyDiscount(float $price, float $percent): int
    {
        return (int) round(max(0, $price * (1 - ($percent / 100))));
    }

    private static function percentage($value): float
    {
        $number = self::priceValue($value);
        return $number === null ? 0.0 : max(0.0, min(100.0, $number));
    }

    public static function gameDiscountPercent(WC_Product $variation): float
    {
        $base = self::priceValue($variation->get_meta('base_foreign_price'));
        return self::effectiveVariationDiscount($variation, 'game', $base);
    }

    public static function commissionDiscountPercent(WC_Product $variation): float
    {
        return self::effectiveVariationDiscount($variation, 'commission');
    }

    private static function effectiveVariationDiscount(WC_Product $variation, string $type, ?float $base = null): float
    {
        $variationPercentKey = $type === 'game' ? '_btl_game_discount' : '_btl_commission_discount';
        $variationEndKey = $type === 'game' ? '_btl_game_discount_end_at' : '_btl_commission_discount_end_at';
        $variationRaw = $variation->get_meta($variationPercentKey);

        if ($variationRaw !== '' && strtolower((string)$variationRaw) !== 'disabled') {
            $percent = self::percentage($variationRaw);
            $end = (int)$variation->get_meta($variationEndKey);
            return self::discountActive($percent, $end) ? $percent : 0.0;
        }

        $global = BTL_Pricing_Settings::globalDiscount($type);
        if (!empty($global['configured'])) {
            return !empty($global['active']) ? (float)$global['percent'] : 0.0;
        }

        if ($type === 'game') {
            return self::legacyGameDiscount($variation, $base);
        }

        return 0.0;
    }

    private static function discountActive(float $percent, int $end): bool
    {
        if ($percent <= 0) return false;
        return $end < 1 || time() <= $end;
    }

    public static function handle_discount_boundary($scope = '', $productId = 0): void
    {
        $scope = sanitize_key((string)$scope);
        $productId = (int)$productId;

        if ($scope === 'variation') {
            $variation = $productId > 0 ? wc_get_product($productId) : null;
            if ($variation instanceof WC_Product_Variation) {
                $parentId = (int)$variation->get_parent_id();
                if ($parentId > 0) {
                    self::calculate($parentId, true);
                    self::scheduleVariationDiscountBoundary($productId);
                }
            }
            return;
        }

        if ($scope === 'global') {
            BTL_Scheduler::schedule([]);
            self::scheduleGlobalDiscountBoundary();
        }
    }

    public static function scheduleVariationDiscountBoundary(int $variationId): void
    {
        if (!function_exists('as_schedule_single_action')) return;

        $variationId = (int)$variationId;
        if ($variationId < 1) return;

        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('btl_pricing_discount_boundary', ['scope' => 'variation', 'product_id' => $variationId], 'btl');
        }

        $variation = wc_get_product($variationId);
        if (!$variation instanceof WC_Product_Variation) return;

        $ends = [];
        $gameRaw = $variation->get_meta('_btl_game_discount');
        if ($gameRaw !== '' && strtolower((string)$gameRaw) !== 'disabled' && self::percentage($gameRaw) > 0) {
            $ends[] = (int)$variation->get_meta('_btl_game_discount_end_at');
        }
        if (self::priceValue($variation->get_meta('priority_foreign_sale_price')) !== null
            || self::priceValue($variation->get_meta('base_foreign_sale_price')) !== null) {
            // The common scheduler runs one second after an inclusive end.
            $ends[] = (int)$variation->get_meta('foreign_sale_price_dates_from') - 1;
            $ends[] = (int)$variation->get_meta('foreign_sale_price_dates_to');
        }
        $commissionRaw = $variation->get_meta('_btl_commission_discount');
        if ($commissionRaw !== '' && strtolower((string)$commissionRaw) !== 'disabled' && self::percentage($commissionRaw) > 0) {
            $ends[] = (int)$variation->get_meta('_btl_commission_discount_end_at');
        }
        $future = array_values(array_filter($ends, static fn(int $value): bool => $value > time()));
        if (!$future) return;
        $at = min($future) + 1;

        as_schedule_single_action(
            $at,
            'btl_pricing_discount_boundary',
            ['scope' => 'variation', 'product_id' => $variationId],
            'btl'
        );
    }

    public static function scheduleGlobalDiscountBoundary(): void
    {
        if (!function_exists('as_schedule_single_action')) return;

        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('btl_pricing_discount_boundary', ['scope' => 'global', 'product_id' => 0], 'btl');
        }

        $at = BTL_Pricing_Settings::nextGlobalDiscountEnd();
        if ($at !== null) {
            $at += 1;
        }
        if ($at === null) return;

        as_schedule_single_action(
            $at,
            'btl_pricing_discount_boundary',
            ['scope' => 'global', 'product_id' => 0],
            'btl'
        );
    }

    private static function globalCommission(): float
    {
        $settings = get_option('btl_pricing_settings', []);
        if (!is_array($settings)) return 0.0;
        return self::percentage($settings['global_commission_percent'] ?? $settings['btl_global_commission_percent'] ?? 0);
    }

    private static function legacyGameDiscount(WC_Product $variation, ?float $base): float
    {
        if ($base === null || $base <= 0) return 0.0;
        $priority = self::priceValue($variation->get_meta('priority_foreign_sale_price'));
        $normal = self::priceValue($variation->get_meta('base_foreign_sale_price'));
        $sale = $priority !== null && $priority > 0 ? $priority : $normal;
        if ($sale === null || $sale < 0 || $sale >= $base) return 0.0;

        $now = current_time('timestamp', true);
        $from = (int)$variation->get_meta('foreign_sale_price_dates_from');
        $to = (int)$variation->get_meta('foreign_sale_price_dates_to');
        if (($from > 0 && $now < $from) || ($to > 0 && $now > $to)) return 0.0;

        return max(0.0, min(100.0, (($base - $sale) / $base) * 100));
    }

    /**
     * Empty/disabled means unavailable. Numeric zero is deliberately valid/free.
     */
    public static function priceValue($value): ?float
    {
        if ($value === null || $value === false) return null;
        $value = trim((string)$value);
        if ($value === '' || strtolower($value) === 'disabled' || strtolower($value) === 'no') return null;
        $value = strtr($value, [
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
            '،'=>',',
        ]);
        $value = str_replace([',', ' '], '', $value);
        if (!preg_match('/^\d+(?:\.\d+)?$/', $value)) return null;
        $number = (float)$value;
        return is_finite($number) && $number >= 0 ? $number : null;
    }

    private static function legacyPendingMethods(WC_Product $product): array
    {
        $raw = $product->get_meta('_btl_pricing_legacy_pending');
        if (is_array($raw)) return array_values(array_intersect(['gift', 'code'], $raw));
        $parts = array_filter(array_map('trim', explode(',', (string)$raw)));
        return array_values(array_intersect(['gift', 'code'], $parts));
    }

    private static function meta(
        WC_Product $product,
        string $key,
        $value
    ): bool {
        $current =
            $product->get_meta(
                $key
            );

        if (
            (string)$current ===
            (string)$value
        ) {
            return false;
        }

        $product->update_meta_data(
            $key,
            $value
        );

        return true;
    }

    // Older Woo variations encode the delivery channel in an attribute and
    // use Woo's native price for it. Never offer that price as direct as well.
    public static function salePrices(array $meta): array
    {
        $prices = [
            'direct' => [$meta['_price'] ?? '', $meta['_regular_price'] ?? ''],
            'gift' => [$meta['_btl_gift_final_price'] ?? '', $meta['_btl_gift_regular_price'] ?? ''],
            'code' => [$meta['_btl_code_final_price'] ?? '', $meta['_btl_code_regular_price'] ?? ''],
        ];
        $setting = $meta[BTL_Manual_Pricing::CHANNEL_KEY] ?? '';
        if ($setting === 'independent') return $prices;
        $exclusive = in_array($setting, ['gift', 'code'], true);
        $channel = $exclusive ? $setting : self::attributeChannel($meta);
        if (!$channel) return $prices;

        $rules = $meta[BTL_Manual_Pricing::KEY] ?? [];
        if (is_string($rules)) $rules = maybe_unserialize($rules);
        $raw = trim((string)($meta['_btl_' . $channel . '_price'] ?? ''));
        // A legacy input (including "disabled") must not turn into the native price.
        $legacy = trim((string)($meta[$channel . '_foreign_price_diff'] ?? ''));
        if ($exclusive) $prices[$channel === 'gift' ? 'code' : 'gift'] = ['', ''];
        if (!empty($rules[$channel]['paused']) || (empty($rules[$channel]) && in_array(strtolower($raw), ['disabled', 'no'], true))) {
            $prices[$channel] = ['', ''];
        } elseif (self::priceValue($prices[$channel][0]) === null && $raw === '' && $legacy === '' && empty($rules[$channel])) {
            $prices[$channel] = $prices['direct'];
        }
        $prices['direct'] = ['', ''];
        return $prices;
    }

    private static function attributeChannel(array $meta): ?string
    {
        $implicit = [];
        $hasDeliveryAttribute = false;
        foreach ($meta as $key => $value) {
            if (!str_starts_with($key, 'attribute_') || !is_string($value)) continue;
            $name = strtolower(rawurldecode($key));
            $token = strtolower(strtr(rawurldecode(trim($value)), ['ي'=>'ی','ك'=>'ک']));
            if (!preg_match('/delivery|method|تحویل|روش/u', $name)) {
                // Older stores used custom taxonomy names with exact delivery slugs.
                if (in_array($token, ['gift', 'گیفت'], true)) $implicit['gift'] = true;
                if (in_array($token, ['code', 'کد'], true)) $implicit['code'] = true;
                continue;
            }
            $hasDeliveryAttribute = true;
            $gift = preg_match('/(?:^|[-_ ]+)(gift|گیفت)(?:$|[-_ ]+)/u', $token);
            $code = preg_match('/(?:^|[-_ ]+)(code|cdkey|key|کد)(?:$|[-_ ]+)/u', $token);
            if ($gift === $code) continue;
            return $gift ? 'gift' : 'code';
        }
        return !$hasDeliveryAttribute && count($implicit) === 1 ? array_key_first($implicit) : null;
    }

    public static function productSalePrices(WC_Product $product): array
    {
        $meta = $product->is_type('variation') ? $product->get_variation_attributes() : [];
        $meta['_price'] = $product->get_price();
        $meta['_regular_price'] = $product->get_regular_price();
        foreach (['gift', 'code'] as $method) {
            $legacyKey = $method . '_foreign_price_diff';
            $meta[$legacyKey] = $product->get_meta($legacyKey);
            foreach (['price', 'final_price', 'regular_price'] as $suffix) {
                $key = '_btl_' . $method . '_' . $suffix;
                $meta[$key] = $product->get_meta($key);
            }
        }
        $meta[BTL_Manual_Pricing::CHANNEL_KEY] = $product->get_meta(BTL_Manual_Pricing::CHANNEL_KEY);
        $meta[BTL_Manual_Pricing::KEY] = (array)$product->get_meta(BTL_Manual_Pricing::KEY);
        return self::salePrices($meta);
    }

    public static function resolveDeliveryPrice(WC_Product $product, string $deliveryMethod): ?float
    {
        return self::priceValue(self::productSalePrices($product)[$deliveryMethod][0] ?? null);
    }

    public static function rates(): array
    {
        if (self::$memoryRates !== null) {
            return self::$memoryRates;
        }

        $cached = wp_cache_get('rates', 'btl');
        if ($cached !== false && is_array($cached)) {
            self::$memoryRates = $cached;
            return self::$memoryRates;
        }

        $rates = [];
        foreach (BTL_Pricing_Settings::currencies() as $currency) {
            $resolved = self::resolveRate($currency);
            if ($resolved['rate'] !== null) $rates[$currency] = $resolved['rate'];
        }

        wp_cache_set('rates', $rates, 'btl', 60);
        self::$memoryRates = $rates;

        return self::$memoryRates;
    }

    public static function rateSource(string $currency): string
    {
        return self::resolveRate(strtoupper($currency))['source'];
    }

    public static function rateStatus(): array
    {
        $result = [];
        foreach (BTL_Pricing_Settings::currencies() as $currency) {
            $result[$currency] = self::resolveRate($currency);
        }
        return $result;
    }

    private static function resolveRate(string $currency): array
    {
        $now = time();
        $liveTtl = defined('BTL_RATE_LIVE_TTL') ? max(300, (int)BTL_RATE_LIVE_TTL) : 12 * HOUR_IN_SECONDS;
        $lkgTtl = defined('BTL_RATE_LKG_TTL') ? max($liveTtl, (int)BTL_RATE_LKG_TTL) : 7 * DAY_IN_SECONDS;

        $settings = get_option('btl_pricing_settings', []);
        $fields = [
            'USD'=>'usd_manual_fallback_rate', 'EUR'=>'eur_manual_fallback_rate',
            'UAH'=>'uah_manual_fallback_rate',
        ];
        $manual = is_array($settings) ? self::priceValue($settings[$fields[$currency] ?? ''] ?? null) : null;
        if ($manual !== null && $manual > 0) return ['rate' => $manual, 'source' => 'manual', 'fetchedAt' => null];

        $live = get_option('btl_live_exchange_rates', []);
        $liveRate = self::rateFromRecord($live, $currency, $now, $liveTtl);
        if ($liveRate !== null) return ['rate' => $liveRate, 'source' => 'api', 'fetchedAt' => (int)($live['currency_fetched_at'][$currency] ?? $live['fetched_at'] ?? 0)];

        $last = get_option('btl_last_successful_exchange_rates', []);
        $lastRate = self::rateFromRecord($last, $currency, $now, $lkgTtl);
        if ($lastRate !== null) return ['rate' => $lastRate, 'source' => 'last_successful', 'fetchedAt' => (int)($last['currency_fetched_at'][$currency] ?? $last['fetched_at'] ?? 0)];

        return ['rate' => null, 'source' => 'unavailable', 'fetchedAt' => null];
    }

    private static function rateFromRecord($record, string $currency, int $now, int $ttl): ?float
    {
        if (!is_array($record) || !isset($record['rates']) || !is_array($record['rates'])) return null;
        $fetchedAt = (int)($record['currency_fetched_at'][$currency] ?? $record['fetched_at'] ?? 0);
        if ($fetchedAt < 1 || ($now - $fetchedAt) > $ttl) return null;
        $rate = self::priceValue($record['rates'][$currency] ?? null);
        return $rate !== null && $rate > 0 ? $rate : null;
    }

    public static function clearMemoryRates(): void
    {
        self::$memoryRates = null;
    }

    public static function money(
        $value
    ): float {
        return (float)
            str_replace(
                [',', ' ', '،'],
                '',
                (string)$value
            );
    }
}
