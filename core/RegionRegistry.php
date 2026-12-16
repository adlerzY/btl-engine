<?php

defined('ABSPATH') || exit;

final class BTL_Region_Registry
{
    private const REGIONS = [
        'eu' => ['label' => 'Europe', 'currency' => 'EUR', 'symbol' => '€', 'aliases' => ['eu', 'eu-global', 'اروپا', 'europe']],
        'us' => ['label' => 'US', 'currency' => 'USD', 'symbol' => '$', 'aliases' => ['us', 'امریکا', 'آمریکا', 'america', 'usa']],
        'ua' => ['label' => 'Ukraine', 'currency' => 'UAH', 'symbol' => '₴', 'aliases' => ['ua', 'اوکراین', 'ukraine']],
    ];

    private static ?array $lookup = null;
    private static array $expanded = [];

    public static function all(): array { return self::REGIONS; }

    public static function canonical(string $value): ?string
    {
        $needle = self::lower(trim($value));
        if ($needle === '') return null;
        $map = self::lookup();
        if (isset($map[$needle])) return $map[$needle];
        $decoded = self::lower(rawurldecode($needle));
        return $map[$decoded] ?? null;
    }

    public static function aliases(string $value): array
    {
        $region = self::canonical($value);
        return $region !== null ? self::expand($region) : [$value];
    }

    public static function config(string $value): ?array
    {
        $region = self::canonical($value);
        return $region !== null ? ['region' => $region] + self::REGIONS[$region] : null;
    }

    public static function currency(string $value): ?string
    {
        $config = self::config($value);
        return $config['currency'] ?? null;
    }

    public static function fromVariation(WC_Product $variation): ?array
    {
        if (!$variation->is_type('variation')) return null;
        foreach ((array) $variation->get_variation_attributes() as $key => $value) {
            $taxonomy = str_replace('attribute_', '', (string) $key);
            if (stripos($taxonomy, 'region') === false && strpos($taxonomy, 'ریجن') === false) continue;
            return self::config((string) $value);
        }
        return null;
    }

    public static function matches(string $left, string $right): bool
    {
        $a = self::canonical($left);
        $b = self::canonical($right);
        return $a !== null && $a === $b;
    }

    private static function lookup(): array
    {
        if (self::$lookup !== null) return self::$lookup;
        $map = [];
        foreach (self::REGIONS as $region => $config) {
            foreach ($config['aliases'] as $alias) {
                $map[self::lower($alias)] = $region;
                $map[self::lower(rawurlencode($alias))] = $region;
                $map[self::lower(sanitize_title($alias))] = $region;
            }
        }
        return self::$lookup = $map;
    }

    private static function expand(string $region): array
    {
        if (isset(self::$expanded[$region])) return self::$expanded[$region];
        $out = [];
        foreach (self::REGIONS[$region]['aliases'] as $alias) {
            $out[] = $alias;
            $out[] = sanitize_title($alias);
            $out[] = strtolower(rawurlencode($alias));
        }
        return self::$expanded[$region] = array_values(array_unique(array_filter($out)));
    }

    private static function lower(string $value): string
    {
        $value = strtr($value, ['ي'=>'ی', 'ك'=>'ک']);
        return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
    }
}
