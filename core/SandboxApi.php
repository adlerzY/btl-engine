<?php
defined('ABSPATH') || exit;

final class BTL_Sandbox_Api
{
    public static function register(): void
    {
        register_rest_route('btl-sandbox/v1', '/order', [
            'methods' => 'POST',
            'permission_callback' => [self::class, 'authorize'],
            'callback' => [self::class, 'handle'],
        ]);
    }

    public static function authorize(WP_REST_Request $request)
    {
        $secret = defined('BTL_STAGING_SHARED_SECRET') ? (string) BTL_STAGING_SHARED_SECRET : '';
        if (!defined('BTL_SANDBOX_ENABLED') || BTL_SANDBOX_ENABLED !== true || strlen($secret) < 32 ||
            !hash_equals($secret, (string) $request->get_header('x-btl-staging')) ||
            get_current_user_id() || !empty($_SERVER['HTTP_COOKIE']) || !empty($_SERVER['HTTP_AUTHORIZATION'])) {
            return new WP_Error('sandbox_denied', 'Forbidden', ['status' => 403]);
        }
        if (strlen($request->get_body()) > 4096) return new WP_Error('sandbox_size', 'Request too large', ['status' => 413]);
        return true;
    }

    public static function handle(WP_REST_Request $request)
    {
        nocache_headers();
        global $wpdb;
        $lock = 'btl_sandbox_' . md5(DB_NAME . $wpdb->prefix);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== 1) {
            return new WP_Error('sandbox_busy', 'Sandbox busy', ['status' => 429]);
        }
        try {
            $window = (int) floor(time() / 60);
            $rate = get_option('btl_sandbox_api_rate', []);
            $count = (int) (($rate['window'] ?? 0) === $window ? ($rate['count'] ?? 0) : 0);
            if ($count >= 30) return new WP_Error('sandbox_rate', 'Sandbox rate limit', ['status' => 429]);
            if (!update_option('btl_sandbox_api_rate', ['window' => $window, 'count' => $count + 1], false)) {
                return new WP_Error('sandbox_rate_unavailable', 'Sandbox unavailable', ['status' => 503]);
            }
            $data = $request->get_json_params();
            if (!is_array($data)) return new WP_Error('sandbox_input', 'Invalid input', ['status' => 400]);
            $action = $data['action'] ?? '';
            if ($action === 'create') {
                if (!is_int($data['productId'] ?? null) || !is_int($data['quantity'] ?? null)) return new WP_Error('sandbox_input', 'Invalid input', ['status' => 400]);
                $id = BTL_Sandbox_Store::create($data['productId'], $data['quantity']);
            } else {
                $id = $data['id'] ?? '';
                if (!is_string($id) || !wp_is_uuid($id, 4)) return new WP_Error('sandbox_input', 'Invalid order', ['status' => 400]);
                if ($action === 'pay') {
                    if (!is_bool($data['success'] ?? null)) return new WP_Error('sandbox_input', 'Invalid payment', ['status' => 400]);
                    BTL_Sandbox_Store::simulatePayment($id, $data['success']);
                } elseif ($action !== 'status') return new WP_Error('sandbox_input', 'Invalid action', ['status' => 400]);
            }
            $order = BTL_Sandbox_Store::find($id);
            if (!$order) return new WP_Error('sandbox_missing', 'Order not found', ['status' => 404]);
            return new WP_REST_Response($order, 200, ['Cache-Control' => 'private, no-store']);
        } catch (Throwable $e) {
            return new WP_Error('sandbox_failed', 'Sandbox operation failed', ['status' => 409]);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }
}
