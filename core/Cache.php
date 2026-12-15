<?php

defined('ABSPATH') || exit;

final class BTL_Cache
{
    private static array $sandbox = [];

    public static function get(
        string $key,
        string $group = 'btl'
    ) {
        if (function_exists('btl_is_sandbox_read') && btl_is_sandbox_read()) return self::$sandbox[$group][$key] ?? false;
        return wp_cache_get(
            $key,
            $group
        );
    }

    public static function set(
        string $key,
        $value,
        string $group = 'btl',
        int $ttl = 3600
    ): bool {

        if (function_exists('btl_is_sandbox_read') && btl_is_sandbox_read()) {
            self::$sandbox[$group][$key] = $value;
            return true;
        }

        return wp_cache_set(
            $key,
            $value,
            $group,
            $ttl
        );
    }

    public static function delete(
        string $key,
        string $group = 'btl'
    ): bool {

        if (function_exists('btl_is_sandbox_read') && btl_is_sandbox_read()) {
            unset(self::$sandbox[$group][$key]);
            return true;
        }
        return wp_cache_delete(
            $key,
            $group
        );
    }

    public static function remember(
        string $key,
        callable $callback,
        string $group = 'btl',
        int $ttl = 3600
    ) {
        $cached = self::get(
            $key,
            $group
        );

        if ($cached !== false) {
            return $cached;
        }

        $value = $callback();

        self::set(
            $key,
            $value,
            $group,
            $ttl
        );

        return $value;
    }

    public static function forgetMany(
        array $keys,
        string $group = 'btl'
    ): void {

        foreach (
            $keys as $key
        ) {

            self::delete(
                $key,
                $group
            );
        }
    }

    public static function flushGroup(
        string $group
    ): void {

        if (function_exists('btl_is_sandbox_read') && btl_is_sandbox_read()) {
            unset(self::$sandbox[$group]);
            return;
        }

        if (
            function_exists(
                'wp_cache_flush_group'
            )
        ) {

            wp_cache_flush_group(
                $group
            );
        }
    }
}