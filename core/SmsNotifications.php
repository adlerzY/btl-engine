<?php
defined('ABSPATH') || exit;

final class BTL_Sms_Notifications
{
    private const PAYMENT_CUSTOMER_PATTERN = 'NIRSMS_PAYMENT_CUSTOMER_PATTERN_CODE';
    private const PAYMENT_ADMIN_PATTERN = 'NIRSMS_PAYMENT_ADMIN_PATTERN_CODE';
    private const TICKET_REPLY_PATTERN = 'NIRSMS_TICKET_REPLY_PATTERN_CODE';
    private const TICKET_NEW_ADMIN_PATTERN = 'NIRSMS_TICKET_NEW_ADMIN_PATTERN_CODE';
    private const PAYMENT_RETRY_DELAYS = [60, 300, 900];

    private static array $immediate = [];
    private static bool $shutdownRegistered = false;

    public static function boot(): void
    {
        add_action('woocommerce_payment_complete', [self::class, 'queuePayment'], 20, 1);
        add_action('btl_payment_complete', [self::class, 'queuePayment'], 100, 1);
        add_action('added_post_meta', [self::class, 'onTicketCustomerMetaSaved'], 20, 4);
        add_action('btl_ticket_staff_reply_added', [self::class, 'queueTicketReply'], 10, 2);

        add_action('btl_sms_send_payment', [self::class, 'dispatchPayment'], 10, 2);
        add_action('btl_sms_send_new_ticket', [self::class, 'dispatchNewTicket'], 10, 1);
        add_action('btl_sms_send_ticket_reply', [self::class, 'dispatchTicketReply'], 10, 2);
    }

    public static function queuePayment($orderId): void
    {
        $orderId = (int)$orderId;
        if ($orderId > 0) {
            self::enqueue('btl_sms_send_payment', [$orderId, 0]);
        }
    }

    public static function onTicketCustomerMetaSaved($metaId, $postId, $metaKey, $metaValue): void
    {
        if ((string)$metaKey !== 'customer_id' || get_post_type((int)$postId) !== 'support_ticket') {
            return;
        }

        self::enqueue('btl_sms_send_new_ticket', [(int)$postId]);
    }

    public static function queueTicketReply($ticketId, $replyId): void
    {
        $ticketId = (int)$ticketId;
        $replyId = (int)$replyId;
        if ($ticketId > 0 && $replyId > 0) {
            self::enqueue('btl_sms_send_ticket_reply', [$ticketId, $replyId]);
        }
    }

    private static function dispatchOnce(string $identity, callable $callback): void
    {
        global $wpdb;

        $lockName = 'btl_sms_dispatch_' . md5($identity);
        $lockValue = wp_generate_uuid4() . ':' . (time() + 180);

        if (!add_option($lockName, $lockValue, '', 'no')) {
            $existing = (string)$wpdb->get_var($wpdb->prepare(
                "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s LIMIT 1",
                $lockName
            ));

            $parts = explode(':', $existing, 2);
            $expires = isset($parts[1]) ? (int)$parts[1] : 0;
            if ($existing === '' || $expires > time()) {
                return;
            }

            $deleted = $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name=%s AND option_value=%s",
                $lockName,
                $existing
            ));

            if ((int)$deleted !== 1) {
                return;
            }

            wp_cache_delete($lockName, 'options');
            wp_cache_delete('notoptions', 'options');

            if (!add_option($lockName, $lockValue, '', 'no')) {
                return;
            }
        }

        try {
            $callback();
        } finally {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name=%s AND option_value=%s",
                $lockName,
                $lockValue
            ));
            wp_cache_delete($lockName, 'options');
            wp_cache_delete('notoptions', 'options');
        }
    }

    public static function dispatchPayment($orderId, $attempt = 0): void
    {
        $orderId = (int)$orderId;
        $attempt = max(0, (int)$attempt);
        if ($orderId < 1) return;

        self::dispatchOnce('payment:' . $orderId, static function () use ($orderId, $attempt): void {
            self::sendPayment($orderId, $attempt);
        });
    }

    public static function dispatchNewTicket($ticketId): void
    {
        $ticketId = (int)$ticketId;
        if ($ticketId < 1) return;

        self::dispatchOnce('ticket-new:' . $ticketId, static function () use ($ticketId): void {
            self::sendNewTicket($ticketId);
        });
    }

    public static function dispatchTicketReply($ticketId, $replyId): void
    {
        $ticketId = (int)$ticketId;
        $replyId = (int)$replyId;
        if ($ticketId < 1 || $replyId < 1) return;

        self::dispatchOnce('ticket-reply:' . $ticketId . ':' . $replyId, static function () use ($ticketId, $replyId): void {
            self::sendTicketReply($ticketId, $replyId);
        });
    }

    public static function sendPayment($orderId, $attempt = 0): void
    {
        $orderId = (int)$orderId;
        $attempt = max(0, (int)$attempt);
        $order = wc_get_order($orderId);

        if (!$order instanceof WC_Order || !$order->is_paid()) {
            return;
        }

        if (!$order->get_meta('_btl_pay_verified_at')) {
            return;
        }

        $orderNumber = self::textValue($order->get_order_number());
        $amount = (string)max(0, (int)round((float)$order->get_total()));
        $customerId = (int)$order->get_customer_id();
        $customerName = self::textValue($order->get_formatted_billing_full_name());

        if ($customerName === '' && $customerId > 0) {
            $user = get_userdata($customerId);
            $customerName = self::textValue($user ? $user->display_name : '');
        }

        $customerPhone = self::customerPhone($customerId, (string)$order->get_billing_phone());
        $retryNeeded = false;

        if (!$order->get_meta('_btl_sms_payment_customer_sent')) {
            if ($customerPhone === '') {
                BTL_Helpers::logger('NirSMS: شماره مشتری برای رسید سفارش ' . $orderId . ' پیدا نشد.');
            } else {
                $patternCode = self::patternCode(self::PAYMENT_CUSTOMER_PATTERN);
                if ($patternCode !== '') {
                    $sent = self::gateway()->sendPattern($customerPhone, $patternCode, [
                        'order_id' => $orderNumber,
                        'amount' => $amount,
                    ]);

                    if ($sent) {
                        $order->update_meta_data('_btl_sms_payment_customer_sent', gmdate('c'));
                        $order->save();
                    } else {
                        $retryNeeded = true;
                    }
                }
            }
        }

        $sentAdminPhones = $order->get_meta('_btl_sms_payment_admin_sent', true);
        if (!is_array($sentAdminPhones)) {
            $sentAdminPhones = [];
        }

        $adminRetryNeeded = self::sendToStaff(
            self::PAYMENT_ADMIN_PATTERN,
            [
                'order_id' => $orderNumber,
                'customer' => $customerName !== '' ? $customerName : 'مشتری',
                'phone' => $customerPhone !== '' ? $customerPhone : 'ثبت نشده',
                'amount' => $amount,
            ],
            $sentAdminPhones,
            static function (array $sent) use ($order): void {
                $order->update_meta_data('_btl_sms_payment_admin_sent', $sent);
                $order->save();
            }
        );

        if ($retryNeeded || $adminRetryNeeded) {
            self::schedulePaymentRetry($orderId, $attempt + 1);
        }
    }

    public static function sendNewTicket($ticketId): void
    {
        $ticketId = (int)$ticketId;
        if ($ticketId < 1 || get_post_type($ticketId) !== 'support_ticket') {
            return;
        }

        $customerId = (int)get_post_meta($ticketId, 'customer_id', true);
        $customer = $customerId > 0 ? get_userdata($customerId) : false;
        $customerName = self::textValue($customer ? $customer->display_name : 'مشتری');
        $customerPhone = self::customerPhone($customerId, '', $ticketId);

        $sentAdminPhones = get_post_meta($ticketId, '_btl_sms_ticket_new_admin_sent', true);
        if (!is_array($sentAdminPhones)) {
            $sentAdminPhones = [];
        }

        self::sendToStaff(
            self::TICKET_NEW_ADMIN_PATTERN,
            [
                'ticket_id' => (string)$ticketId,
                'subject' => self::textValue(get_the_title($ticketId)),
                'customer' => $customerName !== '' ? $customerName : 'مشتری',
                'phone' => $customerPhone !== '' ? $customerPhone : 'ثبت نشده',
            ],
            $sentAdminPhones,
            static function (array $sent) use ($ticketId): void {
                update_post_meta($ticketId, '_btl_sms_ticket_new_admin_sent', $sent);
            }
        );
    }

    public static function sendTicketReply($ticketId, $replyId): void
    {
        $ticketId = (int)$ticketId;
        $replyId = (int)$replyId;
        if ($ticketId < 1 || $replyId < 1 || get_post_type($ticketId) !== 'support_ticket') {
            return;
        }

        $sentMetaKey = '_btl_sms_ticket_reply_customer_sent_' . $replyId;
        if (get_post_meta($ticketId, $sentMetaKey, true)) {
            return;
        }

        $customerId = (int)get_post_meta($ticketId, 'customer_id', true);
        $phone = self::customerPhone($customerId, '', $ticketId);
        if ($phone === '') {
            BTL_Helpers::logger('NirSMS: شماره مشتری برای پاسخ تیکت ' . $ticketId . ' پیدا نشد.');
            return;
        }

        $sent = self::gateway()->sendPattern($phone, self::patternCode(self::TICKET_REPLY_PATTERN), [
            'ticket_id' => (string)$ticketId,
            'subject' => self::textValue(get_the_title($ticketId)),
        ]);

        if ($sent) {
            update_post_meta($ticketId, $sentMetaKey, gmdate('c'));
        }
    }

    private static function sendToStaff(
        string $patternConstant,
        array $params,
        array $alreadySent,
        callable $saveSent
    ): bool {
        $patternCode = self::patternCode($patternConstant);
        if ($patternCode === '') {
            return false;
        }

        $alreadySent = array_values(array_filter(array_map('strval', $alreadySent)));
        $gateway = self::gateway();
        $staffPhones = self::staffPhones();

        if (!$staffPhones) {
            BTL_Helpers::logger('NirSMS: هیچ شماره موبایل معتبری برای مدیران/پشتیبانی ثبت نشده است.');
            return false;
        }

        $retryNeeded = false;
        foreach ($staffPhones as $phone) {
            $phoneHash = hash('sha256', $phone);
            if (in_array($phoneHash, $alreadySent, true)) {
                continue;
            }

            if ($gateway->sendPattern($phone, $patternCode, $params)) {
                $alreadySent[] = $phoneHash;
                $saveSent($alreadySent);
            } else {
                $retryNeeded = true;
            }
        }

        return $retryNeeded;
    }

    private static function staffPhones(): array
    {
        $phones = [];

        if (defined('NIRSMS_ADMIN_RECIPIENTS')) {
            $configured = constant('NIRSMS_ADMIN_RECIPIENTS');
            $configuredPhones = is_array($configured)
                ? $configured
                : (is_scalar($configured) ? preg_split('/[,;\r\n]+/', (string)$configured) : []);

            foreach ($configuredPhones ?: [] as $rawPhone) {
                if (!is_scalar($rawPhone)) continue;
                $phone = self::normalizePhone((string)$rawPhone);
                if ($phone !== '') $phones[$phone] = $phone;
            }
        }

        if (class_exists('BTL_Admin_Permissions')) {
            foreach (BTL_Admin_Permissions::staffUserIds() as $userId) {
                $rawPhone = (string)get_user_meta((int)$userId, 'btl_phone', true);
                if ($rawPhone === '') {
                    $rawPhone = (string)get_user_meta((int)$userId, 'billing_phone', true);
                }

                $phone = self::normalizePhone($rawPhone);
                if ($phone !== '') $phones[$phone] = $phone;
            }
        }

        return array_values($phones);
    }

    private static function customerPhone(int $userId, string $fallback = '', int $ticketId = 0): string
    {
        $phone = self::normalizePhone($fallback);
        if ($phone !== '') {
            return $phone;
        }

        if ($userId > 0) {
            $phone = self::normalizePhone((string)get_user_meta($userId, 'btl_phone', true));
            if ($phone !== '') {
                return $phone;
            }
        }

        if ($ticketId > 0) {
            $linkedOrderId = (int)get_post_meta($ticketId, 'linked_order_id', true);
            if ($linkedOrderId > 0) {
                $order = wc_get_order($linkedOrderId);
                if ($order instanceof WC_Order) {
                    return self::normalizePhone((string)$order->get_billing_phone());
                }
            }
        }

        return '';
    }

    private static function normalizePhone(string $phone): string
    {
        $phone = trim($phone);
        if ($phone === '') return '';

        if (class_exists('BTL_Phone_Auth')) {
            $normalized = BTL_Phone_Auth::normalizePhone($phone);
            return is_string($normalized) ? $normalized : '';
        }

        $digits = preg_replace('/\D/', '', $phone) ?? '';
        if (str_starts_with($digits, '0098')) {
            $digits = substr($digits, 4);
        } elseif (str_starts_with($digits, '98')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 10 && str_starts_with($digits, '9')) {
            $digits = '0' . $digits;
        }

        return preg_match('/^09\d{9}$/', $digits) ? $digits : '';
    }

    private static function patternCode(string $constant): string
    {
        $code = defined($constant) ? trim((string)constant($constant)) : '';
        if ($code === '') {
            BTL_Helpers::logger('NirSMS: ثابت ' . $constant . ' در wp-config.php تعریف نشده است.');
        }
        return $code;
    }

    private static function textValue($value, int $maxLength = 40): string
    {
        $value = trim(sanitize_text_field(wp_strip_all_tags((string)$value)));
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $maxLength, 'UTF-8');
        }
        return substr($value, 0, $maxLength);
    }

    private static function gateway(): BTL_NirSms_Gateway
    {
        return new BTL_NirSms_Gateway();
    }

    private static function enqueue(string $hook, array $args): void
    {
        if (function_exists('as_enqueue_async_action')) {
            as_enqueue_async_action($hook, $args, 'btl', true);
        } elseif (!wp_next_scheduled($hook, $args)) {
            wp_schedule_single_event(time() + 5, $hook, $args);
        }

        self::$immediate[] = [$hook, $args];

        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            add_action('shutdown', [self::class, 'flushImmediate'], 99);
        }
    }

    public static function flushImmediate(): void
    {
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        $queue = self::$immediate;
        self::$immediate = [];

        foreach ($queue as [$hook, $args]) {
            try {
                do_action($hook, ...$args);
            } catch (Throwable $e) {
                BTL_Helpers::logger('SmsNotifications immediate dispatch failed: ' . $e->getMessage());
            }
        }
    }

    private static function schedulePaymentRetry(int $orderId, int $attempt): void
    {
        if ($orderId < 1) return;

        if (!isset(self::PAYMENT_RETRY_DELAYS[$attempt - 1])) {
            BTL_Helpers::logger('NirSMS: retry limit reached for payment order ' . $orderId . '.');
            return;
        }

        $args = [$orderId, $attempt];
        if (function_exists('as_has_scheduled_action') && as_has_scheduled_action('btl_sms_send_payment', $args, 'btl')) {
            return;
        }
        if (wp_next_scheduled('btl_sms_send_payment', $args)) {
            return;
        }

        $when = time() + self::PAYMENT_RETRY_DELAYS[$attempt - 1];
        if (function_exists('as_schedule_single_action')) {
            $actionId = as_schedule_single_action($when, 'btl_sms_send_payment', $args, 'btl', true);
            if ($actionId) return;
        }

        if (!wp_next_scheduled('btl_sms_send_payment', $args)) {
            wp_schedule_single_event($when, 'btl_sms_send_payment', $args);
        }
    }
}
