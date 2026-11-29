<?php
defined('ABSPATH') || exit;

/**
 * Pattern notifications for payment and support-ticket events.
 * Pattern IDs are configured in wp-config.php; OTP keeps its existing settings.
 */
final class BTL_Sms_Notifications
{
    private const PAYMENT_CUSTOMER_PATTERN = 'NIRSMS_PAYMENT_CUSTOMER_PATTERN_CODE';
    private const PAYMENT_ADMIN_PATTERN = 'NIRSMS_PAYMENT_ADMIN_PATTERN_CODE';
    private const TICKET_REPLY_PATTERN = 'NIRSMS_TICKET_REPLY_PATTERN_CODE';
    private const TICKET_NEW_ADMIN_PATTERN = 'NIRSMS_TICKET_NEW_ADMIN_PATTERN_CODE';

    public static function boot(): void
    {
        add_action('woocommerce_payment_complete', [self::class, 'queuePayment'], 20, 1);
        add_action('added_post_meta', [self::class, 'onTicketCustomerMetaSaved'], 20, 4);
        add_action('btl_ticket_staff_reply_added', [self::class, 'queueTicketReply'], 10, 2);

        add_action('btl_sms_send_payment', [self::class, 'sendPayment'], 10, 1);
        add_action('btl_sms_send_new_ticket', [self::class, 'sendNewTicket'], 10, 1);
        add_action('btl_sms_send_ticket_reply', [self::class, 'sendTicketReply'], 10, 2);
    }

    public static function queuePayment($orderId): void
    {
        $orderId = (int) $orderId;
        if ($orderId > 0) {
            self::enqueue('btl_sms_send_payment', [$orderId]);
        }
    }

    public static function onTicketCustomerMetaSaved($metaId, $postId, $metaKey, $metaValue): void
    {
        if ((string) $metaKey !== 'customer_id' || get_post_type((int) $postId) !== 'support_ticket') {
            return;
        }

        self::enqueue('btl_sms_send_new_ticket', [(int) $postId]);
    }

    public static function queueTicketReply($ticketId, $replyId): void
    {
        $ticketId = (int) $ticketId;
        $replyId = (int) $replyId;
        if ($ticketId > 0 && $replyId > 0) {
            self::enqueue('btl_sms_send_ticket_reply', [$ticketId, $replyId]);
        }
    }

    public static function sendPayment($orderId): void
    {
        $order = wc_get_order((int) $orderId);
        if (!$order instanceof WC_Order || !$order->is_paid()) {
            return;
        }

        // Only orders verified by BTL's own payment flow should use these patterns.
        if (!$order->get_meta('_btl_pay_verified_at')) {
            return;
        }

        $orderNumber = self::textValue($order->get_order_number());
        $amount = (string) max(0, (int) round((float) $order->get_total()));
        $customerId = (int) $order->get_customer_id();
        $customerName = self::textValue($order->get_formatted_billing_full_name());
        if ($customerName === '' && $customerId > 0) {
            $user = get_userdata($customerId);
            $customerName = self::textValue($user ? $user->display_name : '');
        }
        $customerPhone = self::customerPhone($customerId, (string) $order->get_billing_phone());

        if (!$order->get_meta('_btl_sms_payment_customer_sent') && $customerPhone !== '') {
            $sent = self::gateway()->sendPattern($customerPhone, self::patternCode(self::PAYMENT_CUSTOMER_PATTERN), [
                'order_id' => $orderNumber,
                'amount' => $amount,
            ]);

            if ($sent) {
                $order->update_meta_data('_btl_sms_payment_customer_sent', gmdate('c'));
                $order->save();
            }
        }

        $sentAdminPhones = $order->get_meta('_btl_sms_payment_admin_sent', true);
        if (!is_array($sentAdminPhones)) {
            $sentAdminPhones = [];
        }

        self::sendToStaff(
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
    }

    public static function sendNewTicket($ticketId): void
    {
        $ticketId = (int) $ticketId;
        if ($ticketId < 1 || get_post_type($ticketId) !== 'support_ticket') {
            return;
        }

        $customerId = (int) get_post_meta($ticketId, 'customer_id', true);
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
                'ticket_id' => (string) $ticketId,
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
        $ticketId = (int) $ticketId;
        $replyId = (int) $replyId;
        if ($ticketId < 1 || $replyId < 1 || get_post_type($ticketId) !== 'support_ticket') {
            return;
        }

        $sentMetaKey = '_btl_sms_ticket_reply_customer_sent_' . $replyId;
        if (get_post_meta($ticketId, $sentMetaKey, true)) {
            return;
        }

        $customerId = (int) get_post_meta($ticketId, 'customer_id', true);
        $phone = self::customerPhone($customerId, '', $ticketId);
        if ($phone === '') {
            BTL_Helpers::logger('NirSMS: شماره مشتری برای پاسخ تیکت ' . $ticketId . ' پیدا نشد.');
            return;
        }

        $sent = self::gateway()->sendPattern($phone, self::patternCode(self::TICKET_REPLY_PATTERN), [
            'ticket_id' => (string) $ticketId,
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
    ): void {
        $patternCode = self::patternCode($patternConstant);
        if ($patternCode === '') {
            return;
        }

        $alreadySent = array_values(array_filter(array_map('strval', $alreadySent)));
        $gateway = self::gateway();
        $staffPhones = self::staffPhones();

        if (!$staffPhones) {
            BTL_Helpers::logger('NirSMS: هیچ شماره موبایل معتبری برای مدیران/پشتیبانی ثبت نشده است.');
            return;
        }

        foreach ($staffPhones as $phone) {
            $phoneHash = hash('sha256', $phone);
            if (in_array($phoneHash, $alreadySent, true)) {
                continue;
            }

            if ($gateway->sendPattern($phone, $patternCode, $params)) {
                $alreadySent[] = $phoneHash;
                $saveSent($alreadySent);
            }
        }
    }

    private static function staffPhones(): array
    {
        if (!defined('NIRSMS_ADMIN_RECIPIENTS')) {
            return [];
        }

        $configuredPhones = constant('NIRSMS_ADMIN_RECIPIENTS');

        if (!is_array($configuredPhones)) {
            return [];
        }

        $phones = [];

        foreach ($configuredPhones as $rawPhone) {
            if (!is_scalar($rawPhone)) {
                continue;
            }

            $phone = self::normalizePhone((string) $rawPhone);

            if ($phone !== '') {
                $phones[$phone] = $phone;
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
            $phone = self::normalizePhone((string) get_user_meta($userId, 'btl_phone', true));
            if ($phone !== '') {
                return $phone;
            }
        }

        if ($ticketId > 0) {
            // Last fallback for tickets linked to an order with a billing phone.
            $linkedOrderId = (int) get_post_meta($ticketId, 'linked_order_id', true);
            if ($linkedOrderId > 0) {
                $order = wc_get_order($linkedOrderId);
                if ($order instanceof WC_Order) {
                    return self::normalizePhone((string) $order->get_billing_phone());
                }
            }
        }

        return '';
    }

    private static function normalizePhone(string $phone): string
    {
        $phone = trim($phone);
        if ($phone === '') {
            return '';
        }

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
        $code = defined($constant) ? trim((string) constant($constant)) : '';
        if ($code === '') {
            BTL_Helpers::logger('NirSMS: ثابت ' . $constant . ' در wp-config.php تعریف نشده است.');
        }
        return $code;
    }

    private static function textValue($value, int $maxLength = 40): string
    {
        $value = trim(sanitize_text_field(wp_strip_all_tags((string) $value)));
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
            return;
        }

        if (!wp_next_scheduled($hook, $args)) {
            wp_schedule_single_event(time() + 5, $hook, $args);
        }
    }
}
