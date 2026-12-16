<?php

defined('ABSPATH') || exit;

final class BTL_Admin
{
    public static function boot(): void
    {
        BTL_Field_Editor::boot();
        BTL_Catalog_Fields::boot();
        add_action('admin_post_btl_archive_rates', [BTL_Legacy_Pricing_Fields::class, 'saveArchive']);
        add_action('admin_head-post.php', [self::class, 'pricingStyles']);
        add_action('admin_head-post-new.php', [self::class, 'pricingStyles']);
        add_action('admin_menu', [self::class, 'registerSettingsPage']);
        add_action('admin_post_btl_save_pricing_settings', [self::class, 'saveSettings']);
        add_action('admin_post_btl_test_rate_api', [self::class, 'testRateApi']);
        add_action('wp_ajax_btl_pricing_drive', [self::class, 'ajaxDrive']);
        add_action('wp_ajax_btl_pricing_start', [self::class, 'ajaxStart']);
        add_action('wp_ajax_btl_pricing_ping', [self::class, 'ajaxPing']);
        add_action('wp_ajax_btl_pricing_retry_publish', [self::class, 'ajaxRetryPublish']);
        add_action(
            'woocommerce_variation_options_pricing',
            [self::class, 'fields'],
            10,
            3
        );

        add_action(
            'woocommerce_save_product_variation',
            [self::class, 'save'],
            10,
            1
        );
    }

    public static function pricingStyles(): void
    {
        if (get_current_screen()->post_type !== 'product') return;
        ?>
        <style>
            .btl-method-pricing > div { clear: both; padding: 5px 0; }
            .btl-method-pricing > div input { float: none !important; }
            .btl-method-pricing:has(option[value="auto"]:checked) > div,
            .btl-method-pricing:has(option[value="fixed"]:checked) > div:not(.btl-input-amount),
            .btl-method-pricing:has(option[value="multiply"]:checked) > :is(.btl-input-percent, .btl-input-offset, .btl-input-base_offset),
            .btl-method-pricing:has(option[value^="from_"]:checked) > :is(.btl-input-amount, .btl-input-factor, .btl-input-base_offset),
            .btl-method-pricing:has(option[value^="base_from_"]:checked) > div:not(.btl-input-base_offset) { display:none; }
        </style>
        <?php
    }

    public static function fields($loop, $variation_data, $variation): void
    {
        if ($variation instanceof WP_Post) {
            $variation = wc_get_product($variation->ID);
        }

        if (!$variation instanceof WC_Product_Variation) {
            return;
        }

        try {
            $region = BTL_Region_Registry::fromVariation($variation);
            $currency = $region['currency'] ?? 'Region currency';
            $symbol = $region['symbol'] ?? '';
            $rateSource = BTL_Price_Engine::rateSource((string)($region['currency'] ?? ''));

            self::render_text_field([
                'id' => "base_foreign_price[$loop]",
                'label' => sprintf('Base Foreign Price (%s %s)', $currency, $symbol),
                'value' => (string) get_post_meta($variation->get_id(), 'base_foreign_price', true),
                'wrapper_class' => 'form-row form-row-full',
                'description' => sprintf('Direct rate source: %s', $rateSource),
                'desc_tip' => true,
            ]);

            self::render_text_field([
                'id' => "_btl_gift_price[$loop]",
                'label' => sprintf('Gift Price (%s %s)', $currency, $symbol),
                'value' => (string) get_post_meta($variation->get_id(), '_btl_gift_price', true),
                'wrapper_class' => 'form-row form-row-first',
            ]);

            self::render_text_field([
                'id' => "_btl_code_price[$loop]",
                'label' => sprintf('Code Price (%s %s)', $currency, $symbol),
                'value' => (string) get_post_meta($variation->get_id(), '_btl_code_price', true),
                'wrapper_class' => 'form-row form-row-last',
            ]);

            BTL_Manual_Pricing::render($variation, (int) $loop);
            BTL_Legacy_Pricing_Fields::render($variation, (int)$loop);

            self::render_text_field([
                'id' => "_btl_game_discount[$loop]",
                'label' => 'Game Discount (%)',
                'value' => (string) get_post_meta($variation->get_id(), '_btl_game_discount', true),
                'wrapper_class' => 'form-row form-row-first',
            ]);

            self::render_date_field([
                'id' => "_btl_game_discount_end_date[$loop]",
                'label' => 'Game Discount End Date',
                'value' => BTL_Pricing_Settings::variationDate($variation->get_id(), '_btl_game_discount_end_at'),
                'wrapper_class' => 'form-row form-row-last',
            ]);

            self::render_text_field([
                'id' => "_btl_commission_discount[$loop]",
                'label' => 'Commission Discount (%)',
                'value' => (string) get_post_meta($variation->get_id(), '_btl_commission_discount', true),
                'wrapper_class' => 'form-row form-row-first',
                'description' => 'Discounts only the store commission.',
                'desc_tip' => true,
            ]);

            self::render_date_field([
                'id' => "_btl_commission_discount_end_date[$loop]",
                'label' => 'Commission Discount End Date',
                'value' => BTL_Pricing_Settings::variationDate($variation->get_id(), '_btl_commission_discount_end_at'),
                'wrapper_class' => 'form-row form-row-last',
            ]);
        } catch (Throwable $e) {
            BTL_Helpers::logger('Admin::fields failed for variation ' . $variation->get_id() . ': ' . $e->getMessage());
        }
    }

    public static function save(int $variation_id): void
    {
        $product = wc_get_product($variation_id);

        if (!$product) {
            return;
        }

        $index = isset($_POST['variable_post_id'])
            ? array_search($variation_id, array_map('intval', (array) $_POST['variable_post_id']), true)
            : false;

        if ($index === false) {
            return;
        }

        // Quick edits and truncated WooCommerce submissions must not clear existing prices.
        foreach (['base_foreign_price','_btl_gift_price','_btl_code_price','_btl_game_discount',
                  '_btl_game_discount_end_date','_btl_commission_discount','_btl_commission_discount_end_date'] as $field) {
            if (!is_string($_POST[$field][$index] ?? null)) return;
        }

        $channelKey = BTL_Manual_Pricing::CHANNEL_KEY;
        $channel = $_POST[$channelKey][$index] ?? null;
        if ($channel !== null && (!is_string($channel) || !isset(BTL_Manual_Pricing::CHANNELS[$channel]))) {
            WC_Admin_Meta_Boxes::add_error('روش عرضه نامعتبر است.');
            return;
        }
        $manualChanged = false;
        $key = BTL_Manual_Pricing::KEY;
        if (isset($_POST[$key][$index])) {
            try {
                $rules = BTL_Manual_Pricing::parse((array) wp_unslash($_POST[$key][$index]));
            } catch (InvalidArgumentException $e) {
                WC_Admin_Meta_Boxes::add_error($e->getMessage() === 'circular_price'
                    ? 'وابستگی قیمت در متغیر ' . $variation_id . ' حلقه‌ای است. یکی از روش‌ها باید مبنای مستقل داشته باشد.'
                    : 'مقادیر قیمت متغیر ' . $variation_id . ' نامعتبر است. قیمت‌های اختصاصی ذخیره نشدند.');
                return;
            }
            $old = $product->get_meta($key);
            $manualChanged = $rules !== (is_array($old) ? $old : []);
            if ($manualChanged) {
                if ($rules) $product->update_meta_data($key, $rules);
                else $product->delete_meta_data($key);
            }
        }

        if ($channel !== null && $channel !== ($product->get_meta($channelKey) ?: 'auto')) {
            if ($channel === 'auto') $product->delete_meta_data($channelKey);
            else $product->update_meta_data($channelKey, $channel);
            $manualChanged = true;
        }

        if (!BTL_Catalog_Fields::externalEditor() && isset($_POST['btl_legacy'][$index])) {
            try {
                $legacy = BTL_Legacy_Pricing_Fields::changes($product, (array)wp_unslash($_POST['btl_legacy'][$index]));
            } catch (InvalidArgumentException $e) {
                WC_Admin_Meta_Boxes::add_error('مقادیر قبلی حراج یا تاریخ متغیر ' . $variation_id . ' معتبر نیست. قیمت‌ها ذخیره نشدند.');
                return;
            }
            foreach ($legacy as $legacyKey=>$value) $product->update_meta_data($legacyKey, $value);
            if ($legacy) $manualChanged = true;
        }

        $gift = self::sanitize($_POST['_btl_gift_price'][$index] ?? '');
        $code = self::sanitize($_POST['_btl_code_price'][$index] ?? '');
        $base = self::sanitize($_POST['base_foreign_price'][$index] ?? '');
        $gameDiscount = self::sanitizePercentage($_POST['_btl_game_discount'][$index] ?? '');
        $gameDiscountEndDate = self::sanitizeDate($_POST['_btl_game_discount_end_date'][$index] ?? '');
        $gameDiscountEndAt = BTL_Pricing_Settings::parseDateEnd($gameDiscountEndDate);
        $commissionDiscount = self::sanitizePercentage($_POST['_btl_commission_discount'][$index] ?? '');
        $commissionDiscountEndDate = self::sanitizeDate($_POST['_btl_commission_discount_end_date'][$index] ?? '');
        $commissionDiscountEndAt = BTL_Pricing_Settings::parseDateEnd($commissionDiscountEndDate);

        $oldGift = (string) $product->get_meta('_btl_gift_price');
        $oldCode = (string) $product->get_meta('_btl_code_price');
        $oldBase = (string) $product->get_meta('base_foreign_price');
        $oldGameDiscount = (string) $product->get_meta('_btl_game_discount');
        $oldGameDiscountEndAt = (int) $product->get_meta('_btl_game_discount_end_at');
        $oldCommissionDiscount = (string) $product->get_meta('_btl_commission_discount');
        $oldCommissionDiscountEndAt = (int) $product->get_meta('_btl_commission_discount_end_at');

        $legacyPending = $product->get_meta('_btl_pricing_legacy_pending');
        $legacyPending = is_array($legacyPending)
            ? array_values(array_intersect(['gift', 'code'], $legacyPending))
            : array_values(array_intersect(['gift', 'code'], array_filter(array_map('trim', explode(',', (string)$legacyPending)))));

        if (!$manualChanged && $oldGift === $gift && $oldCode === $code && $oldBase === $base
            && $oldGameDiscount === $gameDiscount && $oldGameDiscountEndAt === (int)($gameDiscountEndAt ?? 0)
            && $oldCommissionDiscount === $commissionDiscount && $oldCommissionDiscountEndAt === (int)($commissionDiscountEndAt ?? 0)
        ) {
            BTL_Price_Engine::scheduleVariationDiscountBoundary($variation_id);
            return;
        }

        $product->update_meta_data('_btl_gift_price', $gift);
        $product->update_meta_data('_btl_code_price', $code);
        $product->update_meta_data('base_foreign_price', $base);
        $product->update_meta_data('_btl_game_discount', $gameDiscount);
        $product->update_meta_data('_btl_game_discount_end_at', $gameDiscountEndAt ? (string)$gameDiscountEndAt : '');
        $product->update_meta_data('_btl_commission_discount', $commissionDiscount);
        $product->update_meta_data('_btl_commission_discount_end_at', $commissionDiscountEndAt ? (string)$commissionDiscountEndAt : '');

        // Editing one delivery rule must not discard a sibling's unmigrated price.
        $remaining = array_filter($legacyPending, static fn($method) =>
            $method === 'gift' ? $gift === '' : $code === ''
        );
        $product->update_meta_data('_btl_pricing_legacy_pending', implode(',', $remaining));
        $product->save_meta_data();
        BTL_Price_Engine::scheduleVariationDiscountBoundary($variation_id);

        $parentId = (int) wp_get_post_parent_id($variation_id);

        if ($parentId && class_exists('BTL_Invalidation')) {
            BTL_Invalidation::queueProduct(
                $parentId,
                BTL_Invalidation::SCOPE_PRICING
            );
        }
    }

    private static function render_date_field(array $args): void
    {
        $id = (string) ($args['id'] ?? '');
        $label = (string) ($args['label'] ?? '');
        $value = (string) ($args['value'] ?? '');
        $wrapperClass = trim((string) ($args['wrapper_class'] ?? ''));

        if ($id === '') {
            return;
        }

        $fieldId = preg_replace('/[^A-Za-z0-9_:\-\[\]]+/', '', $id);
        $fieldId = $fieldId !== '' ? $fieldId : 'btl_date_field';
        ?>
        <p class="form-field <?php echo esc_attr($fieldId); ?>_field <?php echo esc_attr($wrapperClass); ?>">
            <label for="<?php echo esc_attr($fieldId); ?>"><?php echo esc_html($label); ?></label>
            <input type="date" class="short" name="<?php echo esc_attr($id); ?>" id="<?php echo esc_attr($fieldId); ?>" value="<?php echo esc_attr($value); ?>" />
        </p>
        <?php
    }

    private static function render_text_field(array $args): void
    {
        $id = (string) ($args['id'] ?? '');
        $label = (string) ($args['label'] ?? '');
        $value = (string) ($args['value'] ?? '');
        $wrapperClass = trim((string) ($args['wrapper_class'] ?? ''));
        $description = (string) ($args['description'] ?? '');
        $descTip = !empty($args['desc_tip']);

        if ($id === '') {
            return;
        }

        $fieldId = preg_replace('/[^A-Za-z0-9_:\-\[\]]+/', '', $id);
        $fieldId = $fieldId !== '' ? $fieldId : 'btl_field';
        $classes = trim('short ' . (string) ($args['class'] ?? ''));
        ?>
        <p class="form-field <?php echo esc_attr($fieldId); ?>_field <?php echo esc_attr($wrapperClass); ?>">
            <label for="<?php echo esc_attr($fieldId); ?>"><?php echo esc_html($label); ?></label>
            <input
                type="text"
                class="<?php echo esc_attr($classes); ?>"
                name="<?php echo esc_attr($id); ?>"
                id="<?php echo esc_attr($fieldId); ?>"
                value="<?php echo esc_attr($value); ?>"
            />
            <?php if ($description !== ''): ?>
                <span class="description"<?php echo $descTip ? ' style="display:block; margin-top:4px;"' : ''; ?>><?php echo esc_html($description); ?></span>
            <?php endif; ?>
        </p>
        <?php
    }

    private static function sanitize($value): string
    {
        $value = trim(str_replace([',', '،', ' '], '', (string) $value));

        if (strtolower($value) === 'disabled') {
            return 'disabled';
        }

        if (!is_numeric($value)) {
            return '';
        }

        $value = (float) $value;

        if ($value < 0) {
            return '';
        }

        if ($value > 999999999999) {
            return '';
        }

        return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
    }

    private static function sanitizePercentage($value): string
    {
        $value = self::sanitize($value);
        if ($value === '' || $value === 'disabled') return '';
        return (string) min(100, (float)$value);
    }

    private static function sanitizeDate($value): string
    {
        $value = trim((string)$value);
        if ($value === '') return '';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, wp_timezone());
        if (!$date || $date->format('Y-m-d') !== $value) return '';
        return $value;
    }

    public static function registerSettingsPage(): void
    {
        add_submenu_page(
            'woocommerce',
            'BTL Pricing Engine',
            'Pricing Engine',
            'manage_woocommerce',
            'btl-pricing-engine',
            [self::class, 'renderSettingsPage']
        );
    }

    private static function ajaxGuard(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_send_json_error('forbidden', 403);
        }
        check_ajax_referer('btl_pricing_status', 'nonce');
    }

    public static function ajaxDrive(): void
    {
        self::ajaxGuard();
        wp_send_json_success(BTL_Scheduler::drive(3));
    }

    public static function ajaxStart(): void
    {
        self::ajaxGuard();
        BTL_Scheduler::schedule([]);
        wp_send_json_success(BTL_Scheduler::drive(2));
    }

    public static function ajaxPing(): void
    {
        self::ajaxGuard();
        wp_send_json_success(BTL_Revalidator::ping());
    }

    public static function ajaxRetryPublish(): void
    {
        self::ajaxGuard();
        $count = BTL_Revalidator::retry_failed();
        wp_send_json_success(['retried' => $count, 'status' => BTL_Scheduler::drive(2)]);
    }

    public static function renderSettingsPage(): void
    {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized');

        BTL_Legacy_Pricing_Fields::archive();
        $snapshot = BTL_Pricing_Settings::adminSnapshot();
        $status = BTL_Rate_Sync::status();
        $nonce = wp_create_nonce('btl_pricing_status');
        $tickUrl = rest_url('btl/v1/tick');
        $val = static fn($value): string => $value === null ? '' : (string) $value;
        ?>
        <style>
            #btl-pricing-status{max-width:1100px;margin:16px 0;padding:16px 18px;background:#fff;border:1px solid #ccd0d4;direction:rtl;text-align:right}
            #btl-pricing-status .btl-head{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap}
            #btl-pricing-status h2{margin:0 0 6px}
            #btl-pricing-status .btl-dot{display:inline-block;width:10px;height:10px;border-radius:50%;margin-left:8px;background:#8c8f94}
            #btl-pricing-status .btl-dot.btl-ok{background:#00a32a}
            #btl-pricing-status .btl-dot.btl-run{background:#2271b1}
            #btl-pricing-status .btl-dot.btl-warn{background:#dba617}
            #btl-pricing-status .btl-steps{display:flex;gap:8px;list-style:none;margin:14px 0 10px;padding:0;flex-wrap:wrap}
            #btl-pricing-status .btl-steps li{flex:1;min-width:150px;padding:8px 10px;background:#f0f0f1;border-bottom:3px solid #dcdcde;color:#646970;font-size:12px}
            #btl-pricing-status .btl-steps li.is-done{background:#edfaef;border-color:#00a32a;color:#1e4620}
            #btl-pricing-status .btl-steps li.is-active{background:#f0f6fc;border-color:#2271b1;color:#0a4b78;font-weight:600}
            #btl-pricing-status .btl-bar{background:#e5e5e5;height:10px;margin:8px 0;overflow:hidden}
            #btl-pricing-status .btl-st-bar{height:10px;width:0;background:#2271b1;transition:width .4s}
            #btl-pricing-status .btl-st-bar.is-pulse{animation:btlpulse 1.2s infinite}
            @keyframes btlpulse{0%{opacity:1}50%{opacity:.4}100%{opacity:1}}
            #btl-pricing-status .btl-tiles{display:flex;gap:10px;flex-wrap:wrap;margin:12px 0}
            #btl-pricing-status .btl-tile{flex:1;min-width:130px;padding:10px 12px;border:1px solid #dcdcde;background:#fafafa}
            #btl-pricing-status .btl-tile b{display:block;font-size:20px}
            #btl-pricing-status .btl-tile span{font-size:12px;color:#646970}
            #btl-pricing-status .btl-line{padding:3px 0;font-size:13px}
            #btl-pricing-status .btl-line.btl-warn{color:#8a6100}
            #btl-pricing-status .btl-line.btl-bad{color:#b32d2e}
            #btl-pricing-status .btl-line.btl-ok{color:#1e4620}
            #btl-pricing-status .btl-alert{margin-top:12px;padding:10px 12px;border-right:4px solid #72aee6;background:#f0f6fc;line-height:1.9;font-size:13px}
            #btl-pricing-status .btl-alert.btl-warn{border-color:#dba617;background:#fcf9e8}
            #btl-pricing-status .btl-alert.btl-bad{border-color:#d63638;background:#fcf0f1}
            #btl-pricing-status .btl-code{display:block;direction:ltr;text-align:left;margin:6px 0;padding:8px;background:#1d2327;color:#f0f0f1;white-space:pre-wrap;word-break:break-all}
            #btl-pricing-status .btl-btns{display:flex;gap:8px;margin-top:8px;flex-wrap:wrap}
        </style>

        <div class="wrap">
            <h1>BTL Pricing Engine</h1>
            <?php if (isset($_GET['btl_notice'])): ?>
                <div class="notice notice-info"><p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['btl_notice']))); ?></p></div>
            <?php endif; ?>

            <div id="btl-pricing-status" data-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-nonce="<?php echo esc_attr($nonce); ?>" data-tick="<?php echo esc_attr($tickUrl); ?>">
                <div class="btl-head">
                    <div>
                        <h2>وضعیت اعمال قیمت‌ها</h2>
                        <div><span class="btl-dot"></span><strong class="btl-st-state">در حال دریافت...</strong></div>
                    </div>
                    <div>
                        <button type="button" class="button button-primary btl-st-start">اعمال قیمت‌ها روی همه محصولات</button>
                    </div>
                </div>

                <ol class="btl-steps">
                    <li data-n="1">۱. آماده‌سازی صف</li>
                    <li data-n="2">۲. محاسبه و ذخیره قیمت‌ها</li>
                    <li data-n="3">۳. تازه‌سازی سایت</li>
                    <li data-n="4">۴. پایان</li>
                </ol>

                <div class="btl-bar"><div class="btl-st-bar"></div></div>
                <div class="btl-st-progress"></div>
                <div class="btl-tiles"></div>
                <div class="btl-st-detail"></div>
                <div class="btl-alerts"></div>
            </div>

            <p><strong>API status:</strong> <?php echo esc_html($status['status'] ?? 'never_tested'); ?></p>
            <p><strong>Last test:</strong> <?php echo !empty($status['checked_at']) ? esc_html(wp_date('Y-m-d H:i:s', (int)$status['checked_at'], wp_timezone())) : 'Never'; ?></p>
            <p><strong>Last successful sync:</strong> <?php echo esc_html((string)get_option('btl_last_rate_sync', 'Never')); ?></p>

            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:24px;max-width:1100px">
                <input type="hidden" name="action" value="btl_save_pricing_settings">
                <?php wp_nonce_field('btl_save_pricing_settings'); ?>
                <h2>Exchange Rates</h2>
                <p>Manual rate has priority whenever it is filled. API rate is read-only and is updated by the scheduled Navasan sync.</p>
                <table class="widefat striped">
                    <thead>
                    <tr><th>Currency</th><th>API Rate (Toman)</th><th>Manual Rate (Toman)</th><th>Effective Rate</th><th>Source</th><th>API Fetched</th></tr>
                    </thead>
                    <tbody>
                    <?php foreach ($snapshot['currencies'] as $rate):
                        $currency = (string)$rate['currency'];
                        ?>
                        <tr>
                            <td><strong><?php echo esc_html($currency); ?></strong></td>
                            <td><input type="text" readonly value="<?php echo esc_attr($rate['apiRate'] === null ? '' : (string)$rate['apiRate']); ?>" style="width:100%;max-width:180px"></td>
                            <td><input name="<?php echo esc_attr(strtolower($currency)); ?>_manual_fallback_rate" type="number" min="0.0001" step="0.0001" value="<?php echo esc_attr($rate['manualRate'] === null ? '' : (string)$rate['manualRate']); ?>" style="width:100%;max-width:180px"></td>
                            <td><?php echo $rate['effectiveRate'] === null ? 'Unavailable' : esc_html((string)$rate['effectiveRate']); ?></td>
                            <td><?php echo esc_html((string)$rate['source']); ?></td>
                            <td><?php echo empty($rate['apiFetchedAt']) ? 'N/A' : esc_html(wp_date('Y-m-d H:i:s', (int)$rate['apiFetchedAt'], wp_timezone())); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <h2>Global Pricing</h2>
                <table class="form-table">
                    <tr><th>Global Commission (%)</th><td><input name="global_commission_percent" type="number" min="0" max="100" step="0.01" value="<?php echo esc_attr((string)$snapshot['globalCommissionPercent']); ?>"></td></tr>
                    <tr><th>Global Game Discount (%)</th><td><input name="global_game_discount_percent" type="number" min="0" max="100" step="0.01" value="<?php echo esc_attr($val($snapshot['globalGameDiscountPercent'])); ?>"></td></tr>
                    <tr><th>Global Game Discount End Date</th><td><input name="global_game_discount_end_date" type="date" value="<?php echo esc_attr((string)$snapshot['globalGameDiscountEndDate']); ?>"></td></tr>
                    <tr><th>Global Commission Discount (%)</th><td><input name="global_commission_discount_percent" type="number" min="0" max="100" step="0.01" value="<?php echo esc_attr($val($snapshot['globalCommissionDiscountPercent'])); ?>"></td></tr>
                    <tr><th>Global Commission Discount End Date</th><td><input name="global_commission_discount_end_date" type="date" value="<?php echo esc_attr((string)$snapshot['globalCommissionDiscountEndDate']); ?>"></td></tr>
                    <tr><th>Rate Sync Interval (hours)</th><td><input name="rate_sync_interval_hours" type="number" min="1" max="168" step="1" value="<?php echo esc_attr((string)$snapshot['rateSyncIntervalHours']); ?>"></td></tr>
                </table>
                <p class="description">خالی = قانون قدیمی تخفیف محصولات اعمال می‌شود · ۰ = بدون تخفیف و قانون قدیمی هم غیرفعال</p>
                <?php submit_button('Save Pricing Settings'); ?>
            </form>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="btl_test_rate_api">
                <?php wp_nonce_field('btl_test_rate_api'); ?>
                <?php submit_button('Test Navasan API', 'secondary'); ?>
            </form>
            <p>Credentials are read only from server constants and are never displayed or stored here.</p>
        </div>

        <script>
        jQuery(function ($) {
            var box = $('#btl-pricing-status');
            if (!box.length) return;

            var ajaxUrl = box.data('ajax');
            var nonce = box.data('nonce');
            var tickUrl = box.data('tick');
            var busy = false;
            var pollTimer = null;
            var pingText = '';
            var pingOk = null;
            var lastFinished = 0;

            var STAT_LINES = [
                ['no_region', 'تنوع بدون ریجن معتبر (مثلاً ریجن حذف‌شده مثل TR یا ثبت‌نشده)', 'warn'],
                ['no_base', 'تنوع بدون قیمت پایه خارجی؛ قیمت خالی و غیرفعال می‌شود', 'warn'],
                ['no_rate', 'نرخ ارز در دسترس نبود؛ قیمت این تنوع‌ها دست‌نخورده ماند', 'bad']
            ];

            function faDigits(v) {
                return String(v).replace(/\d/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'.charAt(d); });
            }
            function fa(n) { return Number(n || 0).toLocaleString('fa-IR'); }
            function dur(sec) {
                if (sec === null || sec === undefined) return '—';
                sec = Math.max(0, Math.round(sec));
                var s = sec % 60;
                return faDigits(Math.floor(sec / 60) + ':' + (s < 10 ? '0' : '') + s);
            }
            function when(ts) { return ts ? new Date(ts * 1000).toLocaleString('fa-IR') : '—'; }
            function ago(sec) {
                if (sec === null || sec === undefined) return 'هرگز';
                if (sec < 90) return fa(sec) + ' ثانیه پیش';
                if (sec < 5400) return fa(Math.round(sec / 60)) + ' دقیقه پیش';
                return fa(Math.round(sec / 3600)) + ' ساعت پیش';
            }
            function line(kind, text) {
                return $('<div class="btl-line">').addClass('btl-' + kind).text(text);
            }

            function stopPoll() {
                if (pollTimer !== null) {
                    window.clearTimeout(pollTimer);
                    pollTimer = null;
                }
            }
            function schedulePoll(delay) {
                stopPoll();
                pollTimer = window.setTimeout(poll, delay === undefined ? 4000 : delay);
            }

            function renderAlerts(s) {
                var alerts = box.find('.btl-alerts').empty();
                var runner = s.runner || {};
                var rev = s.revalidation || {};

                if (!runner.fresh) {
                    var warn = $('<div class="btl-alert btl-warn">');
                    warn.append($('<div>').text('هیچ اجراکننده‌ی خودکاری در ۳ دقیقه اخیر فعال نبوده؛ تا وقتی این صفحه بسته است قیمت‌ها، تخفیف‌ها و نرخ ارز خودکار پیش نمی‌روند.'));
                    warn.append($('<div>').text(runner.secretConfigured
                        ? 'این کرون ۱ دقیقه‌ای را روی سرور بساز:'
                        : 'اول در wp-config.php ثابت BTL_CRON_SECRET (حداقل ۲۴ کاراکتر تصادفی) را تعریف کن، بعد این کرون ۱ دقیقه‌ای را بساز:'));
                    warn.append($('<code class="btl-code">').text('* * * * * curl -fsS -m 40 -H "X-BTL-Cron-Secret: SECRET" "' + (runner.endpoint || tickUrl) + '" >/dev/null 2>&1'));
                    alerts.append(warn);
                } else {
                    alerts.append($('<div class="btl-alert">').text('اجراکننده خودکار فعال است (آخرین ضربان: ' + ago(runner.latestAge) + ').'));
                }

                var failed = Number(rev.failed || 0);
                var bad = failed > 0 || !!rev.lastError;
                var revBox = $('<div class="btl-alert">').addClass(bad ? 'btl-bad' : '');
                revBox.append($('<div>').text('کش سایت: در صف ' + fa(rev.pending) + ' | در حال ارسال ' + fa(rev.claimed) + ' | ناموفق ' + fa(failed)));
                if (rev.configured === false) {
                    revBox.append($('<div>').text('NEXTJS_API_URL یا REVALIDATION_SECRET در wp-config.php تنظیم نشده است.'));
                }
                if (rev.lastOkAt) {
                    revBox.append($('<div>').text('آخرین ارسال موفق: ' + when(rev.lastOkAt)));
                }
                if (rev.lastError) {
                    revBox.append($('<div>').text('آخرین خطا: ' + rev.lastError.message));
                    if (rev.lastError.detail) {
                        revBox.append($('<code class="btl-code">').text(rev.lastError.detail));
                    }
                }
                if (bad) {
                    revBox.append($('<div>').text('قیمت‌ها در وردپرس ذخیره شده‌اند؛ حتی بدون این مرحله سایت حداکثر ظرف حدود ۱۵ دقیقه خودش به‌روز می‌شود. خرید هم همیشه با قیمت سرور محاسبه می‌شود.'));
                }
                if (pingText) {
                    revBox.append($('<div class="btl-line">').addClass(pingOk ? 'btl-ok' : 'btl-bad').text('نتیجه تست اتصال: ' + pingText));
                }
                var btns = $('<div class="btl-btns">');
                btns.append($('<button type="button" class="button btl-ping">').text('تست اتصال به سایت'));
                if (failed > 0) {
                    btns.append($('<button type="button" class="button btl-retry">').text('تلاش مجدد ناموفق‌ها'));
                }
                revBox.append(btns);
                alerts.append(revBox);
            }

            function render(s) {
                var phase = s.phase || 'idle';
                var running = s.state !== 'idle';
                var last = s.last || {};
                var finished = phase === 'idle' && !!last.finished_at;
                var title = 'هنوز اعمال قیمتی انجام نشده';
                var tone = 'idle';

                if (s.state === 'stale') { title = 'اجرای قبلی متوقف شده؛ در حال بازیابی'; tone = 'warn'; }
                else if (phase === 'pricing') { title = 'در حال محاسبه و ذخیره قیمت‌ها'; tone = 'run'; }
                else if (phase === 'publishing') { title = 'قیمت‌ها ذخیره شد؛ در حال تازه‌سازی سایت'; tone = 'run'; }
                else if (finished) {
                    title = last.incomplete ? 'آخرین اجرا انجام شد، اما بعضی موارد مشکل داشتند' : 'آخرین اجرا کامل شد؛ همه چیز اعمال شده';
                    tone = last.incomplete ? 'warn' : 'ok';
                }

                lastFinished = Number(last.finished_at || 0);
                box.find('.btl-st-state').text(title);
                box.find('.btl-dot').attr('class', 'btl-dot btl-' + tone);

                var current = phase === 'pricing' ? ((s.offset || 0) === 0 ? 1 : 2) : (phase === 'publishing' ? 3 : 0);
                box.find('.btl-steps li').each(function () {
                    var n = Number($(this).data('n'));
                    $(this).toggleClass('is-done', finished || (current > 0 && n < current));
                    $(this).toggleClass('is-active', current > 0 && n === current);
                });

                var pct = phase === 'pricing' ? (s.percent || 0) : ((phase === 'publishing' || finished) ? 100 : 0);
                box.find('.btl-st-bar').css('width', pct + '%').toggleClass('is-pulse', phase === 'publishing');

                var progress = '';
                if (phase === 'pricing') {
                    var speed = s.elapsed > 0 ? Math.round((s.offset / s.elapsed) * 60) : 0;
                    progress = fa(s.offset) + ' از ' + fa(s.total) + ' محصول (' + fa(s.percent) + '٪) · سپری‌شده ' + dur(s.elapsed) + ' · باقی‌مانده ≈ ' + dur(s.eta) + (speed > 0 ? ' · سرعت ≈ ' + fa(speed) + ' محصول در دقیقه' : '');
                } else if (phase === 'publishing') {
                    var rev = s.revalidation || {};
                    progress = 'در حال ارسال تغییرات به سایت: در صف ' + fa(rev.pending) + ' و در حال ارسال ' + fa(rev.claimed) + ' مورد';
                }
                box.find('.btl-st-progress').text(progress);

                var stats = phase === 'pricing' ? (s.stats || {}) : (last.stats || {});
                var tiles = [
                    ['محصول', phase === 'pricing' ? s.total : last.total],
                    ['تنوع تغییرکرده', stats.changed],
                    ['بدون تغییر', stats.unchanged],
                    ['محصول دارای خطا', phase === 'pricing' ? s.errors : last.errors]
                ];
                var tileBox = box.find('.btl-tiles').empty();
                $.each(tiles, function (_, t) {
                    tileBox.append($('<div class="btl-tile">').append($('<b>').text(fa(t[1])), $('<span>').text(t[0])));
                });

                var detail = box.find('.btl-st-detail').empty();
                $.each(STAT_LINES, function (_, item) {
                    if (Number(stats[item[0]] || 0) > 0) {
                        detail.append(line(item[2], fa(stats[item[0]]) + ' ' + item[1]));
                    }
                });
                var samples = phase === 'pricing' ? (s.samples || []) : (last.samples || []);
                $.each(samples, function (_, text) { detail.append(line('bad', 'خطا: ' + text)); });
                if (phase === 'pricing' && s.idle > 120) {
                    detail.append(line('warn', 'صف بیش از ' + fa(s.idle) + ' ثانیه حرکت نکرده؛ اجراکننده خودکار را بررسی کن.'));
                }
                if (phase === 'pricing' && (s.resumes > 0 || s.skipped > 0)) {
                    detail.append(line('warn', 'ازسرگیری‌ها: ' + fa(s.resumes) + ' | پنجره‌های ردشده: ' + fa(s.skipped)));
                }
                if (s.pending) {
                    detail.append(line('', 'یک درخواست جدید در صف است و بعد از اجرای فعلی شروع می‌شود.'));
                }
                if (last.finished_at) {
                    detail.append(line('', 'آخرین اجرا: ' + when(last.finished_at) + ' | مدت: ' + dur(last.duration) + (last.abandoned ? ' | رها شد!' : '')));
                }

                box.find('.btl-st-start').prop('disabled', running || phase === 'publishing').text(running ? 'در حال اجرا...' : 'اعمال قیمت‌ها روی همه محصولات');
                renderAlerts(s);
            }

            function poll() {
                pollTimer = null;
                if (busy) { schedulePoll(1000); return; }
                busy = true;
                $.post(ajaxUrl, { action: 'btl_pricing_drive', nonce: nonce })
                    .done(function (res) {
                        if (res && res.success) {
                            render(res.data);
                            if (res.data.state !== 'idle' || res.data.phase === 'publishing') schedulePoll(4000);
                            else stopPoll();
                        } else {
                            box.find('.btl-st-state').text('نشست منقضی شده؛ صفحه را رفرش کن');
                        }
                    })
                    .fail(function () { schedulePoll(10000); })
                    .always(function () { busy = false; });
            }

            box.on('click', '.btl-st-start', function () {
                if (!window.confirm('قیمت همه محصولات دوباره محاسبه شود؟')) return;
                var before = lastFinished;
                stopPoll();
                $(this).prop('disabled', true);
                $.post(ajaxUrl, { action: 'btl_pricing_start', nonce: nonce })
                    .done(function (res) {
                        if (!res || !res.success) return;
                        render(res.data);
                        var d = res.data;
                        if (d.state === 'idle' && d.phase === 'idle' && !d.pending && Number((d.last || {}).finished_at || 0) === before) {
                            box.find('.btl-st-detail').prepend(line('bad', 'اجرایی شروع نشد: محصول متغیر منتشرشده‌ای پیدا نشد یا Action Scheduler غیرفعال است.'));
                        }
                        if (d.state !== 'idle' || d.phase === 'publishing') schedulePoll(1500);
                    })
                    .fail(function () { schedulePoll(5000); });
            });

            box.on('click', '.btl-ping', function () {
                $(this).prop('disabled', true).text('در حال تست...');
                $.post(ajaxUrl, { action: 'btl_pricing_ping', nonce: nonce })
                    .done(function (res) {
                        pingOk = !!(res && res.success && res.data && res.data.ok);
                        pingText = res && res.data && res.data.message ? res.data.message : 'پاسخ نامعتبر';
                    })
                    .fail(function () { pingOk = false; pingText = 'خطا در ارتباط با وردپرس'; })
                    .always(function () { stopPoll(); poll(); });
            });

            box.on('click', '.btl-retry', function () {
                $(this).prop('disabled', true).text('در حال ارسال...');
                $.post(ajaxUrl, { action: 'btl_pricing_retry_publish', nonce: nonce })
                    .always(function () { stopPoll(); schedulePoll(0); });
            });

            poll();
        });
        </script>
        <?php
    }

    public static function saveSettings(): void
    {
        self::authorizeSettings('btl_save_pricing_settings');

        $input = [
            'globalCommissionPercent' => $_POST['global_commission_percent'] ?? '',
            'rateSyncIntervalHours' => $_POST['rate_sync_interval_hours'] ?? 6,
            'globalGameDiscountPercent' => $_POST['global_game_discount_percent'] ?? '',
            'globalGameDiscountEndDate' => $_POST['global_game_discount_end_date'] ?? '',
            'globalCommissionDiscountPercent' => $_POST['global_commission_discount_percent'] ?? '',
            'globalCommissionDiscountEndDate' => $_POST['global_commission_discount_end_date'] ?? '',
            'USD' => $_POST['usd_manual_fallback_rate'] ?? '',
            'EUR' => $_POST['eur_manual_fallback_rate'] ?? '',
            'UAH' => $_POST['uah_manual_fallback_rate'] ?? '',
        ];

        BTL_Pricing_Settings::save($input);
        wp_safe_redirect(add_query_arg('btl_notice', rawurlencode('Pricing settings saved and affected prices scheduled for recalculation.'), admin_url('admin.php?page=btl-pricing-engine')));
        exit;
    }

    public static function testRateApi(): void
    {
        self::authorizeSettings('btl_test_rate_api');
        $result = BTL_Rate_Sync::test_now();
        $notice = !empty($result['healthy']) ? 'Healthy: all required rates are valid.' : 'Failed: ' . ($result['status'] ?? 'unknown');
        wp_safe_redirect(add_query_arg('btl_notice', rawurlencode($notice), admin_url('admin.php?page=btl-pricing-engine')));
        exit;
    }

    private static function authorizeSettings(string $action): void
    {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized');
        check_admin_referer($action);
    }
}
