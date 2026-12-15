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
        add_filter('rest_post_dispatch', [self::class, 'responseHeaders'], PHP_INT_MAX, 3);
    }

    public static function responseHeaders($response, $server, WP_REST_Request $request)
    {
        if ($request->get_route() === '/btl-sandbox/v1/order') {
            foreach (btl_sandbox_no_store_headers() as $key => $value) $response->header($key, $value);
        }
        return $response;
    }

    public static function authorize(WP_REST_Request $request)
    {
        $secret = defined('BTL_STAGING_SHARED_SECRET') ? (string) BTL_STAGING_SHARED_SECRET : '';
        if (!defined('BTL_SANDBOX_ENABLED') || BTL_SANDBOX_ENABLED !== true || strlen($secret) < 32 ||
            !hash_equals($secret, (string) $request->get_header('x-btl-staging')) ||
            !preg_match('/\A[0-9a-f]{64}\z/', (string) $request->get_header('x-btl-sandbox-owner')) ||
            !wp_is_uuid((string) $request->get_header('x-btl-sandbox-request'), 4) ||
            get_current_user_id() || !empty($_SERVER['HTTP_COOKIE']) || !empty($_SERVER['HTTP_AUTHORIZATION']) ||
            !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) || $request->get_header('x-btl-session-id')) {
            return new WP_Error('sandbox_denied', 'Forbidden', ['status' => 403]);
        }
        if (strlen($request->get_body()) > 4096) return new WP_Error('sandbox_size', 'Request too large', ['status' => 413]);
        return true;
    }

    public static function handle(WP_REST_Request $request)
    {
        $data = $request->get_json_params();
        $id = $data['id'] ?? '';
        $action = $data['action'] ?? '';
        if (!is_string($id) || !wp_is_uuid($id, 4) || !in_array($action, ['create', 'pay', 'status'], true) ||
            ($action === 'create' && !is_array($data['items'] ?? null)) ||
            ($action === 'pay' && !is_bool($data['success'] ?? null))) {
            return new WP_Error('sandbox_input', 'Invalid input', ['status' => 400]);
        }

        $id = strtolower($id);
        $owner = hash('sha256', $request->get_header('x-btl-sandbox-owner'));
        if (!BTL_Sandbox_Store::ready()) return new WP_Error('sandbox_unavailable', 'Sandbox unavailable', ['status' => 503]);
        if (!BTL_Sandbox_Store::acquireWriteLock()) return new WP_Error('sandbox_busy', 'Sandbox busy', ['status' => 429]);
        try {
            if (!BTL_Sandbox_Store::consumeRate('btl_sandbox_api_rate', 30)) {
                return new WP_Error('sandbox_rate', 'Sandbox rate limit', ['status' => 429]);
            }
            if ($action === 'create') {
                $order = BTL_Sandbox_Store::create($id, $owner, $data['items']);
            } else {
                $order = BTL_Sandbox_Store::find($id, $owner);
                if ($order && $order['status'] === 'pending') {
                    if ($action === 'pay' || BTL_Sandbox_Store::isExpired($order)) {
                        BTL_Sandbox_Store::settle($id, $owner, $action === 'pay' && $data['success']);
                        $order = BTL_Sandbox_Store::find($id, $owner);
                    }
                }
            }

            return $order
                ? new WP_REST_Response($order, 200, ['X-BTL-Sandbox-Response' => $request->get_header('x-btl-sandbox-request')])
                : new WP_Error('sandbox_missing', 'Order not found', ['status' => 404]);
        } catch (InvalidArgumentException $e) {
            return new WP_Error('sandbox_input', 'Invalid cart', ['status' => 422]);
        } catch (DomainException $e) {
            return new WP_Error('sandbox_conflict', 'Sandbox cart or request conflict', ['status' => 409]);
        } catch (Throwable $e) {
            return new WP_Error('sandbox_failed', 'Sandbox unavailable', ['status' => 503]);
        } finally {
            BTL_Sandbox_Store::releaseWriteLock();
        }
    }
}
