<?php

defined('ABSPATH') || exit;

final class BTL_Admin
{
    public static function boot(): void
    {
        add_action('admin_menu', [self::class, 'registerSettingsPage']);
        add_action('admin_post_btl_save_pricing_settings', [self::class, 'saveSettings']);
        add_action('admin_post_btl_test_rate_api', [self::class, 'testRateApi']);
        add_action('wp_ajax_btl_pricing_drive', [self::class, 'ajaxDrive']);
        add_action('wp_ajax_btl_pricing_start', [self::class, 'ajaxStart']);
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

        if ($oldGift === $gift && $oldCode === $code && $oldBase === $base
            && $oldGameDiscount === $gameDiscount && $oldGameDiscountEndAt === (int)($gameDiscountEndAt ?? 0)
            && $oldCommissionDiscount === $commissionDiscount && $oldCommissionDiscountEndAt === (int)($commissionDiscountEndAt ?? 0)
            && !$legacyPending) {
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

        $product->update_meta_data('_btl_pricing_legacy_pending', '');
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
        wp_send_json_success(BTL_Scheduler::drive(12));
    }

    public static function ajaxStart(): void
    {
        self::ajaxGuard();
        BTL_Scheduler::schedule([]);
        wp_send_json_success(BTL_Scheduler::status());
    }

    public static function renderSettingsPage(): void
    {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized');

        $snapshot = BTL_Pricing_Settings::adminSnapshot();
        $status = BTL_Rate_Sync::status();
        $nonce = wp_create_nonce('btl_pricing_status');
        $val = static fn($value): string => $value === null ? '' : (string) $value;
        ?>
        <div class="wrap">
            <h1>BTL Pricing Engine</h1>
            <?php if (isset($_GET['btl_notice'])): ?>
                <div class="notice notice-info"><p><?php echo esc_html(sanitize_text_field(wp_unslash($_GET['btl_notice']))); ?></p></div>
            <?php endif; ?>

            <div id="btl-pricing-status" data-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>" data-nonce="<?php echo esc_attr($nonce); ?>" style="max-width:1100px;margin:16px 0;padding:12px 16px;background:#fff;border:1px solid #ccd0d4">
                <h2 style="margin-top:0">وضعیت اعمال قیمت‌ها</h2>
                <div><strong class="btl-st-state">در حال دریافت...</strong></div>
                <div style="background:#e5e5e5;height:10px;margin:8px 0"><div class="btl-st-bar" style="height:10px;width:0;background:#2271b1;transition:width .4s"></div></div>
                <div class="btl-st-detail" style="line-height:2"></div>
                <p><button type="button" class="button btl-st-start">اعمال مجدد روی همه محصولات</button></p>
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
            var busy = false;
            var pollTimer = null;

            function dur(sec) {
                if (sec === null || sec === undefined) return '—';
                sec = Math.max(0, Math.round(sec));
                return Math.floor(sec / 60) + ':' + ('0' + (sec % 60)).slice(-2);
            }

            function when(ts) {
                return ts ? new Date(ts * 1000).toLocaleString('fa-IR') : '—';
            }

            function stopPoll() {
                if (pollTimer !== null) {
                    window.clearTimeout(pollTimer);
                    pollTimer = null;
                }
            }

            function schedulePoll(delay) {
                stopPoll();
                pollTimer = window.setTimeout(poll, delay === undefined ? 5000 : delay);
            }

            function render(s) {
                var labels = {
                    idle: 'کاری در جریان نیست؛ همه چیز اعمال شده',
                    running: 'در حال اعمال قیمت‌ها',
                    stale: 'اجرای قبلی متوقف شده؛ در حال بازیابی'
                };
                var lines = [];
                box.find('.btl-st-state').text(labels[s.state] || s.state);
                box.find('.btl-st-bar').css('width', (s.state === 'idle' ? 100 : s.percent) + '%');

                if (s.state !== 'idle') {
                    lines.push('پیشرفت: ' + s.offset + ' از ' + s.total + ' محصول (' + s.percent + '٪)');
                    lines.push('زمان سپری‌شده: ' + dur(s.elapsed) + ' | زمان باقی‌مانده تقریبی: ' + dur(s.eta));
                    lines.push('محصولات تغییرکرده تا اینجا: ' + s.changed);
                    if (s.errors > 0) lines.push('محصولات دارای خطای پردازش: ' + s.errors);
                    if (s.resumes > 0 || s.skipped > 0) lines.push('ازسرگیری‌ها: ' + s.resumes + ' | پنجره‌های ردشده: ' + s.skipped);
                    if (s.idle > 120) lines.push('صف سرور بیش از ' + s.idle + ' ثانیه حرکت نکرده؛ تا وقتی این صفحه باز است خودکار جلو برده می‌شود.');
                }
                if (s.pending) lines.push('یک درخواست جدید در صف است و بعد از این اجرا شروع می‌شود.');
                if (s.cronDisabled) lines.push('WP-Cron غیرفعال است؛ اجرای Action Scheduler به cron سیستم‌عامل وابسته است.');

                var r = s.revalidation || {};
                if (r.configured === false) {
                    lines.push('هشدار: NEXTJS_API_URL یا REVALIDATION_SECRET تنظیم نشده و کش سایت به‌صورت خودکار پاک نمی‌شود.');
                } else if (r.configured) {
                    lines.push('کش سایت: در صف ' + (r.pending || 0) + ' | در حال ارسال ' + (r.claimed || 0) + ' | ناموفق ' + (r.failed || 0));
                }

                var l = s.last || {};
                if (l.finished_at) {
                    lines.push('آخرین اجرا: ' + when(l.finished_at) + ' | مدت: ' + dur(l.duration) + ' | کل: ' + l.total + ' | تغییرکرده: ' + l.changed + ' | خطا: ' + (l.errors || 0) + ' | ردشده: ' + (l.skipped || 0) + (l.incomplete ? ' | ناقص! دوباره اعمال کن' : ''));
                }

                var el = box.find('.btl-st-detail').empty();
                $.each(lines, function (_, line) { el.append($('<div>').text(line)); });
            }

            function poll() {
                pollTimer = null;
                if (busy) {
                    schedulePoll(1000);
                    return;
                }
                busy = true;
                $.post(ajaxUrl, { action: 'btl_pricing_drive', nonce: nonce })
                    .done(function (res) {
                        if (res && res.success) {
                            render(res.data);
                            if (res.data.state === 'idle') stopPoll();
                            else schedulePoll(5000);
                        } else {
                            schedulePoll(10000);
                        }
                    })
                    .fail(function () { schedulePoll(10000); })
                    .always(function () { busy = false; });
            }

            box.on('click', '.btl-st-start', function () {
                if (!window.confirm('قیمت همه محصولات دوباره محاسبه شود؟')) return;
                stopPoll();
                $.post(ajaxUrl, { action: 'btl_pricing_start', nonce: nonce })
                    .done(function (res) {
                        if (res && res.success) {
                            render(res.data);
                            if (res.data.state !== 'idle') schedulePoll(0);
                            else stopPoll();
                        }
                    })
                    .fail(function () { schedulePoll(10000); });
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
            'TRY' => $_POST['try_manual_fallback_rate'] ?? '',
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
