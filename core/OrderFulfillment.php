<?php
defined('ABSPATH') || exit;

final class BTL_Order_Fulfillment
{
    private const FULFILLMENT_LABELS = [
        'queued' => 'در صف انجام',
        'logging_in' => 'در حال ورود به اکانت',
        'processing' => 'در حال واریز/انجام',
        'completed' => 'تکمیل شده',
    ];

    private const CREDENTIAL_LABELS = [
        'email' => 'ایمیل اکانت',
        'password' => 'رمز عبور',
        'battletag' => 'بتل‌تگ',
    ];

    private static bool $scriptPrinted = false;

    public static function boot(): void
    {
        add_action('woocommerce_after_order_itemmeta', [self::class, 'render_admin_fields'], 10, 3);
        add_action('wp_ajax_btl_save_cdkey', [self::class, 'ajax_save_cdkey']);
        add_action('wp_ajax_btl_reveal_credential', [self::class, 'ajax_reveal_credential']);
        add_action('wp_ajax_btl_update_fulfillment_status', [self::class, 'ajax_update_fulfillment_status']);
        add_action('admin_footer', [self::class, 'inline_admin_script']);
    }

    public static function render_admin_fields($item_id, $item, $product): void
    {
        if (!current_user_can('manage_woocommerce') || !$item instanceof WC_Order_Item_Product) return;

        $item_id = (int)$item_id;
        $orderId = (int)$item->get_order_id();
        $deliveryMethod = $item->get_meta('روش تحویل');

        if ($deliveryMethod === 'code') {
            $needed = max(1, (int)$item->get_quantity());
            $assigned = BTL_Secure_Fields::countByOrderItem($orderId, $item_id, 'cdkey');
            $nonce = wp_create_nonce('btl_cdkey_' . $item_id);
            echo '<div class="btl-box" style="margin-top:8px;padding:8px;border:1px solid #ccd0d4;background:#f8f9fa;">';
            echo '<strong>کد سی‌دی‌کی:</strong> ';
            if ($assigned >= $needed) {
                echo '<span style="color:#2271b1;">✓ ' . esc_html((string)$assigned) . ' از ' . esc_html((string)$needed) . ' کد ثبت و رمزنگاری شده است.</span>';
            } else {
                echo '<span style="color:#d63638;">' . esc_html((string)$assigned) . ' از ' . esc_html((string)$needed) . ' کد تخصیص یافته.</span> ';
                echo '<input type="text" class="btl-cdkey-input" dir="ltr" style="width:220px;" placeholder="کد را وارد کنید" />';
                echo '<button type="button" class="button btl-cdkey-save" data-item="' . esc_attr($item_id) . '" data-order="' . esc_attr($orderId) . '" data-nonce="' . esc_attr($nonce) . '">افزودن کد</button>';
            }
            echo '</div>';
        }

        if (in_array($deliveryMethod, ['direct', 'gift'], true)) {
            $types = BTL_Secure_Fields::credentialTypesByOrder($orderId)[$item_id] ?? [];
            $retention = BTL_Credential_Retention::state($item);
            $nonce = wp_create_nonce('btl_reveal_' . $item_id);
            $hasFields = !$retention['wiped'] && !empty($types);

            echo '<div class="btl-box btl-reveal-box" style="margin-top:8px;padding:8px;border:1px solid #ccd0d4;background:#f8f9fa;" data-item="' . esc_attr($item_id) . '" data-order="' . esc_attr($orderId) . '" data-nonce="' . esc_attr($nonce) . '" data-has="' . ($hasFields ? '1' : '0') . '">';
            if ($retention['wiped']) {
                echo '<span style="color:#d63638;">اطلاعات ورود این آیتم ۲۴ ساعت پس از تکمیل حذف شده است.</span>';
            } elseif (!$types) {
                echo '<span style="color:#d63638;">اطلاعات ورود برای این آیتم ثبت نشده است.</span>';
            } else {
                $names = array_map(static fn($type) => self::CREDENTIAL_LABELS[$type] ?? $type, $types);
                echo '<strong>اطلاعات ثبت‌شده:</strong> ' . esc_html(implode('، ', $names)) . ' ';
                echo '<button type="button" class="button btl-reveal-btn">نمایش اطلاعات ورود</button>';
                echo '<div class="btl-reveal-result" style="margin-top:6px;font-family:monospace;direction:ltr;text-align:left;"></div>';
            }
            echo '</div>';

            $fulfillmentNonce = wp_create_nonce('btl_fulfillment_' . $item_id);
            $currentStatus = $item->get_meta('_fulfillment_status') ?: 'queued';

            echo '<div class="btl-box btl-fulfillment-box" style="margin-top:8px;padding:8px;border:1px solid #ccd0d4;background:#f8f9fa;" data-item="' . esc_attr($item_id) . '" data-order="' . esc_attr($orderId) . '" data-nonce="' . esc_attr($fulfillmentNonce) . '">';
            echo '<strong>وضعیت تحویل:</strong> ';
            echo '<select class="btl-fulfillment-select">';
            foreach (self::FULFILLMENT_LABELS as $key => $label) {
                echo '<option value="' . esc_attr($key) . '"' . selected($currentStatus, $key, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select> ';
            echo '<button type="button" class="button btl-fulfillment-save">ذخیره وضعیت</button> ';
            echo '<span class="btl-fulfillment-result"></span>';
            echo '</div>';
        }
    }

    public static function ajax_save_cdkey(): void
    {
        if (!current_user_can('manage_woocommerce')) wp_send_json_error('دسترسی غیرمجاز', 403);

        $itemId  = absint($_POST['item_id'] ?? 0);
        $orderId = absint($_POST['order_id'] ?? 0);
        $key     = sanitize_text_field($_POST['cdkey'] ?? '');

        if (!$itemId || !$orderId || $key === '') wp_send_json_error('ورودی نامعتبر', 400);
        if (!wp_verify_nonce($_POST['nonce'] ?? '', 'btl_cdkey_' . $itemId)) wp_send_json_error('نشست نامعتبر', 403);

        $item = btl_get_order_item_cached($itemId);
        if (!$item || (int)$item->get_order_id() !== $orderId) wp_send_json_error('آیتم نامعتبر', 404);

        if (!BTL_CdKey_Stock::storeManualAssignment($orderId, $itemId, $key)) {
            wp_send_json_error('کد ذخیره نشد؛ ظرفیت آیتم تکمیل است یا کد تکراری است.', 409);
        }
        wp_send_json_success(['message' => 'کد با موفقیت رمزنگاری و ذخیره شد.']);
    }

    public static function ajax_reveal_credential(): void
    {
        if (!current_user_can('manage_woocommerce')) wp_send_json_error('دسترسی غیرمجاز', 403);

        $itemId  = absint($_POST['item_id'] ?? 0);
        $orderId = absint($_POST['order_id'] ?? 0);
        if (!$itemId || !$orderId) wp_send_json_error('ورودی نامعتبر', 400);
        if (!wp_verify_nonce($_POST['nonce'] ?? '', 'btl_reveal_' . $itemId)) wp_send_json_error('نشست نامعتبر', 403);

        $item = btl_get_order_item_cached($itemId);
        if (!$item || (int)$item->get_order_id() !== $orderId) wp_send_json_error('آیتم نامعتبر', 404);

        $userId = get_current_user_id();
        $result = [];
        foreach (['email', 'password', 'battletag'] as $type) {
            $value = BTL_Secure_Fields::revealForStaff($orderId, $itemId, $type, $userId);
            if ($value !== null) $result[$type] = $value;
        }

        if (empty($result)) {
            wp_send_json_error('اطلاعاتی یافت نشد (شاید سفارش تکمیل/لغو شده و اطلاعات پاک شده باشد).', 404);
        }

        BTL_Admin_Audit::record($userId, 'ORDER_CREDENTIALS_REVEAL', 'order_item', $itemId, 'success', [
            'order_id' => $orderId,
            'fields' => array_keys($result),
            'source' => 'wp_admin',
        ]);

        wp_send_json_success($result);
    }

    public static function ajax_update_fulfillment_status(): void
    {
        if (!current_user_can('manage_woocommerce')) wp_send_json_error('دسترسی غیرمجاز', 403);

        $itemId  = absint($_POST['item_id'] ?? 0);
        $orderId = absint($_POST['order_id'] ?? 0);
        $status  = sanitize_text_field($_POST['status'] ?? '');

        if (!$itemId || !$orderId || !isset(self::FULFILLMENT_LABELS[$status])) {
            wp_send_json_error('ورودی نامعتبر', 400);
        }
        if (!wp_verify_nonce($_POST['nonce'] ?? '', 'btl_fulfillment_' . $itemId)) {
            wp_send_json_error('نشست نامعتبر', 403);
        }

        $item = btl_get_order_item_cached($itemId);
        if (!$item || (int)$item->get_order_id() !== $orderId) {
            wp_send_json_error('آیتم نامعتبر', 404);
        }
        $order = wc_get_order($orderId);
        if (!$order || in_array($order->get_status(), ['cancelled', 'failed', 'refunded', 'trash'], true)) {
            wp_send_json_error('این سفارش دیگر قابل تحویل نیست.', 409);
        }

        $previousStatus = $item->get_meta('_fulfillment_status') ?: 'queued';
        $rank = ['queued'=>0, 'logging_in'=>1, 'processing'=>2, 'completed'=>3];
        if ($previousStatus === 'completed' && $status !== 'completed') {
            if (BTL_Credential_Retention::state($item)['wiped']) {
                wp_send_json_error('اطلاعات ورود حذف شده و بازگرداندن وضعیت ممکن نیست.', 409);
            }
        } elseif ($rank[$status] < $rank[$previousStatus]) {
            wp_send_json_error('بازگرداندن وضعیت تحویل به عقب مجاز نیست.', 409);
        }
        if ($status === $previousStatus) {
            wp_send_json_success(['status' => $status]);
        }

        $item->update_meta_data('_fulfillment_status', $status);
        BTL_Credential_Retention::apply($item, $orderId, $previousStatus, $status);
        $item->save();

        if ($previousStatus === 'completed' && $status !== 'completed' && $order->get_status() === 'completed') {
            $order->update_status('processing', 'بازگشت وضعیت تحویل آیتم توسط ادمین.');
        }

        if ($status === 'completed' && $previousStatus !== 'completed') {
            if (!add_metadata('order_item', $itemId, '_btl_completion_notification_sent', 'yes', true)) {
                wp_send_json_success(['status' => $status]);
            }
            $customerId = $order ? (int)$order->get_customer_id() : 0;
            if ($customerId) {
                $sent = BTL_Notifications::push(
                    $customerId,
                    'تحویل سفارش شما تکمیل شد ✅',
                    sprintf('آیتم «%s» از سفارش شما آماده و تحویل داده شد.', $item->get_name()),
                    '/my-account/orders',
                    'order'
                );
                if (!$sent) delete_metadata('order_item', $itemId, '_btl_completion_notification_sent');
            }
        }

        wp_send_json_success(['status' => $status]);
    }

    public static function inline_admin_script(): void
    {
        if (self::$scriptPrinted || !function_exists('get_current_screen')) return;

        $screen = get_current_screen();
        if (!$screen) return;

        $allowed = ['shop_order'];
        if (function_exists('wc_get_page_screen_id')) {
            $allowed[] = wc_get_page_screen_id('shop-order');
        }
        if (!in_array($screen->id, $allowed, true)) return;

        self::$scriptPrinted = true;
        $ajaxUrl = admin_url('admin-ajax.php');
        ?>
        <script>
        jQuery(function ($) {
            var labels = { email: 'ایمیل', password: 'پسورد', battletag: 'بتل‌تگ' };

            function revealBox(box) {
                var button = box.find('.btl-reveal-btn');
                button.prop('disabled', true);
                $.post('<?php echo esc_js($ajaxUrl); ?>', {
                    action: 'btl_reveal_credential',
                    item_id: box.data('item'),
                    order_id: box.data('order'),
                    nonce: box.data('nonce')
                }, function (res) {
                    var out = box.find('.btl-reveal-result').empty();
                    button.prop('disabled', false);
                    if (!res.success) {
                        out.append($('<div>').css('color', '#d63638').text(res.data));
                        return;
                    }
                    $.each(['email', 'password', 'battletag'], function (_, key) {
                        if (res.data[key]) out.append($('<div>').text(labels[key] + ': ' + res.data[key]));
                    });
                }).fail(function () {
                    button.prop('disabled', false);
                    box.find('.btl-reveal-result').empty().append($('<div>').css('color', '#d63638').text('خطا در ارتباط با سرور'));
                });
            }

            $(document).on('click', '.btl-cdkey-save', function () {
                var btn = $(this);
                $.post('<?php echo esc_js($ajaxUrl); ?>', {
                    action: 'btl_save_cdkey',
                    item_id: btn.data('item'),
                    order_id: btn.data('order'),
                    nonce: btn.data('nonce'),
                    cdkey: btn.siblings('.btl-cdkey-input').val()
                }, function (res) {
                    if (res.success) location.reload();
                    else alert(res.data);
                });
            });

            $(document).on('click', '.btl-reveal-btn', function () {
                revealBox($(this).closest('.btl-reveal-box'));
            });

            $(document).on('click', '.btl-fulfillment-save', function () {
                var box = $(this).closest('.btl-fulfillment-box');
                var btn = $(this);
                var status = box.find('.btl-fulfillment-select').val();
                btn.prop('disabled', true);
                $.post('<?php echo esc_js($ajaxUrl); ?>', {
                    action: 'btl_update_fulfillment_status',
                    item_id: box.data('item'),
                    order_id: box.data('order'),
                    nonce: box.data('nonce'),
                    status: status
                }, function (res) {
                    btn.prop('disabled', false);
                    if (res.success) {
                        box.find('.btl-fulfillment-result').text('✓ ذخیره شد').css('color', '#2271b1');
                    } else {
                        box.find('.btl-fulfillment-result').text(res.data).css('color', '#d63638');
                    }
                });
            });

            $('.btl-reveal-box[data-has="1"]').each(function () {
                revealBox($(this));
            });
        });
        </script>
        <?php
    }
}