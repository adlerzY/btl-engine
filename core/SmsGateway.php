<?php

defined('ABSPATH') || exit;

interface BTL_Sms_Gateway
{
    public function sendOtp(string $phone, string $code): bool;
}

final class BTL_NirSms_Gateway implements BTL_Sms_Gateway
{
    private const BASE_URL = 'https://edge.ippanel.com/v1/api/send';
    private const DEFAULT_PATTERN_VAR_KEY = 'code';

    public function sendOtp(string $phone, string $code): bool
    {
        if (!defined('NIRSMS_PATTERN_CODE') || NIRSMS_PATTERN_CODE === '') {
            BTL_Helpers::logger('NirSMS OTP: NIRSMS_PATTERN_CODE تعریف نشده.');
            return false;
        }

        $varKey = (defined('NIRSMS_PATTERN_VAR_KEY') && NIRSMS_PATTERN_VAR_KEY !== '')
            ? NIRSMS_PATTERN_VAR_KEY
            : self::DEFAULT_PATTERN_VAR_KEY;

        return $this->sendPatternRequest(
            $phone,
            NIRSMS_PATTERN_CODE,
            [$varKey => $code],
            'OTP'
        );
    }

    /**
     * ارسال پیامک با پترن دلخواه IPPanel.
     * کلیدهای آرایه params باید دقیقاً با متغیرهای تعریف‌شده در پترن یکی باشند.
     */
    public function sendPattern(string $phone, string $patternCode, array $params): bool
    {
        $patternCode = trim($patternCode);
        if ($patternCode === '') {
            BTL_Helpers::logger('NirSMS Pattern: شناسه پترن تعریف نشده است.');
            return false;
        }

        return $this->sendPatternRequest($phone, $patternCode, $params, 'Pattern');
    }

    private function sendPatternRequest(string $phone, string $patternCode, array $params, string $context): bool
    {
        if (!defined('NIRSMS_API_KEY') || NIRSMS_API_KEY === '') {
            BTL_Helpers::logger("NirSMS {$context}: NIRSMS_API_KEY تعریف نشده.");
            return false;
        }
        if (!defined('NIRSMS_FROM_NUMBER') || NIRSMS_FROM_NUMBER === '') {
            BTL_Helpers::logger("NirSMS {$context}: NIRSMS_FROM_NUMBER تعریف نشده.");
            return false;
        }

        $recipient = $this->toInternational($phone);
        $sender = $this->toInternational(NIRSMS_FROM_NUMBER);
        if ($recipient === '+' || $sender === '+') {
            BTL_Helpers::logger("NirSMS {$context}: شماره گیرنده یا فرستنده نامعتبر است.");
            return false;
        }

        $cleanParams = [];
        foreach ($params as $key => $value) {
            $key = (string) $key;
            if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]*$/', $key) || !is_scalar($value)) {
                BTL_Helpers::logger("NirSMS {$context}: پارامتر پترن نامعتبر است.");
                return false;
            }
            $cleanParams[$key] = (string) $value;
        }

        if (!$cleanParams) {
            BTL_Helpers::logger("NirSMS {$context}: پارامترهای پترن خالی هستند.");
            return false;
        }

        $payload = [
            'sending_type' => 'pattern',
            'from_number'  => $sender,
            'code'         => $patternCode,
            'recipients'   => [$recipient],
            'params'       => $cleanParams,
        ];

        $response = wp_remote_post(self::BASE_URL, [
            'timeout' => 8,
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => NIRSMS_API_KEY,
            ],
            'body' => wp_json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);

        if (is_wp_error($response)) {
            BTL_Helpers::logger("NirSMS {$context} request error: " . $response->get_error_message());
            return false;
        }

        $statusCode = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);

        if ($statusCode !== 200) {
            BTL_Helpers::logger("NirSMS {$context} HTTP error: {$statusCode} — " . substr((string) $body, 0, 500));
            return false;
        }

        if (!isset($data['meta']['status']) || $data['meta']['status'] !== true) {
            $message = $data['meta']['message'] ?? 'ناشناخته';
            BTL_Helpers::logger("NirSMS {$context} API Error: " . sanitize_text_field((string) $message));
            return false;
        }

        return true;
    }

    private function toInternational(string $phone): string
    {
        $clean = preg_replace('/\D/', '', $phone) ?? '';

        if (str_starts_with($clean, '0098')) {
            $clean = substr($clean, 2);
        } elseif (str_starts_with($clean, '00')) {
            $clean = substr($clean, 2);
        } elseif (str_starts_with($clean, '0')) {
            $clean = '98' . substr($clean, 1);
        }

        return '+' . $clean;
    }
}
