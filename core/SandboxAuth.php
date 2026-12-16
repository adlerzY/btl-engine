<?php
defined('ABSPATH') || exit;

final class BTL_Sandbox_Auth
{
    private const TTL = 14400;

    private static function config(string $role): ?array
    {
        if (!in_array($role, ['customer', 'admin'], true)) return null;
        $prefix = 'BTL_SANDBOX_' . strtoupper($role);
        $user = defined($prefix . '_USER') ? (string) constant($prefix . '_USER') : '';
        $hash = defined($prefix . '_PASSWORD_HASH') ? (string) constant($prefix . '_PASSWORD_HASH') : '';
        $seed = $role === 'admin' && defined('BTL_SANDBOX_ADMIN_TOTP_SEED') ? (string) BTL_SANDBOX_ADMIN_TOTP_SEED : '';
        if ($user === '' || !password_get_info($hash)['algo'] ||
            ($role === 'admin' && !preg_match('/\A[A-Z2-7]{32}\z/', $seed))) return null;

        return [$user, $hash, $seed, hash_hmac('sha256', serialize([$role, $user, $hash, $seed]), BTL_STAGING_SHARED_SECRET)];
    }

    private static function key(string $role): string
    {
        return 'btl_sandbox_auth_' . $role;
    }

    // All callers hold the Sandbox write lock. One active session per role.
    public static function login(string $role, array $data)
    {
        if (!BTL_Sandbox_Store::consumeRate('btl_sandbox_login_' . $role, 5)) {
            return new WP_Error('sandbox_login_limited', 'Try again later', ['status' => 429]);
        }
        $config = self::config($role);
        $user = $data['username'] ?? null;
        $password = $data['password'] ?? null;
        $code = $data['code'] ?? '';
        if (!$config || !is_string($user) || !is_string($password) || strlen($password) > 256 ||
            !is_string($code) || !password_verify($password, $config[1]) || !hash_equals($config[0], $user)) {
            return self::denied();
        }

        $key = self::key($role);
        $state = get_option($key, []);
        $step = $role === 'admin' ? BTL_Admin_Totp::matchingTimeSlice($config[2], $code) : null;
        if ($role === 'admin' && ($step === null || $step <= ($state['step'] ?? -1))) return self::denied();

        $token = bin2hex(random_bytes(32));
        $state = [
            'digest' => hash('sha256', $token),
            'until' => time() + self::TTL,
            'config' => $config[3],
            'step' => $step,
        ];
        if (!update_option($key, $state, false)) {
            return new WP_Error('sandbox_session_unavailable', 'Sandbox unavailable', ['status' => 503]);
        }
        return ['token' => $token, 'maxAge' => self::TTL];
    }

    public static function valid(string $role, string $token): bool
    {
        $config = self::config($role);
        if (!$config || !preg_match('/\A[0-9a-f]{64}\z/', $token)) return false;
        $state = get_option(self::key($role), []);
        return ($state['until'] ?? 0) > time() &&
            hash_equals($config[3], $state['config'] ?? '') &&
            hash_equals($state['digest'] ?? '', hash('sha256', $token));
    }

    public static function logout(string $role): bool
    {
        $key = self::key($role);
        $state = get_option($key, []);
        unset($state['digest'], $state['until']);
        return update_option($key, $state, false);
    }

    public static function denied(): WP_Error
    {
        return new WP_Error('sandbox_sign_in_required', 'Sandbox sign-in required', ['status' => 401]);
    }
}
