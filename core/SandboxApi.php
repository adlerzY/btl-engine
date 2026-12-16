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
            !wp_is_uuid((string) $request->get_header('x-btl-sandbox-request'), 4) ||
            get_current_user_id() || !empty($_SERVER['HTTP_COOKIE']) || !empty($_SERVER['HTTP_AUTHORIZATION']) ||
            !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) || $request->get_header('x-btl-session-id')) {
            return new WP_Error('sandbox_denied', 'Forbidden', ['status' => 403]);
        }
        if (strlen($request->get_body()) > 4096) return new WP_Error('sandbox_size', 'Request too large', ['status' => 413]);
        return true;
    }

    private static function dispatch(array $data, string $token)
    {
        $action = $data['action'] ?? '';
        $role = $data['role'] ?? 'customer';
        if (!in_array($role, ['customer', 'admin'], true)) return self::invalid();
        if ($action === 'login') return BTL_Sandbox_Auth::login($role, $data);
        if (!BTL_Sandbox_Auth::valid($role, $token)) return BTL_Sandbox_Auth::denied();
        if ($action === 'session') return ['role' => $role];
        if ($action === 'logout') {
            if (!BTL_Sandbox_Auth::logout($role)) throw new RuntimeException('Session could not be revoked.');
            return ['ok' => true];
        }

        if ($role === 'admin') {
            if ($action === 'inventory') return BTL_Sandbox_Store::adminSnapshot();
            if ($action !== 'stock' || !is_int($data['productId'] ?? null) || !is_int($data['available'] ?? null)) {
                return self::invalid();
            }
            BTL_Sandbox_Store::setStock($data['productId'], $data['available']);
            return BTL_Sandbox_Store::adminSnapshot();
        }

        $owner = hash('sha256', 'btl-sandbox-customer-v1');
        if ($action === 'orders') return BTL_Sandbox_Store::customerOrders($owner);
        $id = $data['id'] ?? '';
        if (!is_string($id) || !wp_is_uuid($id, 4) || !in_array($action, ['create', 'pay', 'status'], true) ||
            ($action === 'create' && !is_array($data['items'] ?? null)) ||
            ($action === 'pay' && !is_bool($data['success'] ?? null))) return self::invalid();
        $id = strtolower($id);
        if ($action === 'create') {
            $order = BTL_Sandbox_Store::create($id, $owner, $data['items']);
        } else {
            $order = BTL_Sandbox_Store::find($id, $owner);
            if ($order && $order['status'] === 'pending' &&
                ($action === 'pay' || BTL_Sandbox_Store::isExpired($order))) {
                BTL_Sandbox_Store::settle($id, $owner, $action === 'pay' && $data['success']);
                $order = BTL_Sandbox_Store::find($id, $owner);
            }
        }
        return $order ?: new WP_Error('sandbox_missing', 'Order not found', ['status' => 404]);
    }

    private static function invalid(): WP_Error
    {
        return new WP_Error('sandbox_input', 'Invalid input', ['status' => 400]);
    }

    public static function handle(WP_REST_Request $request)
    {
        $data = $request->get_json_params();
        if (!is_array($data)) return self::invalid();
        if (!BTL_Sandbox_Store::ready()) return new WP_Error('sandbox_unavailable', 'Sandbox unavailable', ['status' => 503]);
        if (!BTL_Sandbox_Store::acquireWriteLock()) return new WP_Error('sandbox_busy', 'Sandbox busy', ['status' => 429]);
        try {
            if (!BTL_Sandbox_Store::consumeRate('btl_sandbox_api_rate', 30)) {
                return new WP_Error('sandbox_rate', 'Sandbox rate limit', ['status' => 429]);
            }
            $result = self::dispatch($data, (string) $request->get_header('x-btl-sandbox-session'));
            return is_wp_error($result) ? $result : new WP_REST_Response(
                $result, 200, ['X-BTL-Sandbox-Response' => $request->get_header('x-btl-sandbox-request')]
            );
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
