<?php
// wp eval-file wp-content/plugins/btl-engine/tools/jet-compat.php
// Inspect schema names only. Do not output stored values or snippet code.
if (!defined('WP_CLI') || !WP_CLI || !defined('ABSPATH')) exit;
global $wpdb;
$known = BTL_Catalog_Fields::GROUPS;
$known['woocommerce_product_variation'] = array_fill_keys([
    'base_currency_type','base_foreign_price','base_foreign_sale_price','priority_foreign_sale_price',
    'foreign_sale_price_dates_from','foreign_sale_price_dates_to','gift_foreign_price_diff','code_foreign_price_diff',
], true);
$known['site-settings'] = array_fill_keys([
    'usd_to_toman_rate','eur_to_toman_rate','try_to_toman_rate','uah_to_toman_rate','usd_to_toman_rate_r','eur_to_toman_rate_r',
], true);
$warnings = [];
$count = 0;
$inspect = static function ($scope, $fields) use ($known, &$warnings, &$count) {
    if (!is_string($scope) || !isset($known[$scope]) || !is_array($fields)) {
        $warnings[] = 'Unknown object or schema: '.sanitize_key($scope);
        return;
    }
    foreach ($fields as $field) {
        $count++;
        $name = $field['name'] ?? '';
        if (!is_string($name) || !isset($known[$scope][$name])) {
            $warnings[] = $scope.' unrecognized field: '.sanitize_key($name);
            continue;
        }
        $definition = $known[$scope][$name];
        if (!is_array($definition)) continue;
        $type = $definition[1];
        $expected = is_array($type) ? 'repeater' : ($type === 'url' ? 'media' : $type);
        if (($field['type'] ?? '') !== $expected) $warnings[] = "$scope.$name type";
        if ($expected === 'media' && ($field['value_format'] ?? '') !== ($type === 'url' ? 'url' : 'id')) $warnings[] = "$scope.$name media format";
        if (!is_array($type)) continue;
        $children = $field['repeater-fields'] ?? [];
        if (!$children || !is_array($children)) {
            $warnings[] = "$scope.$name missing child definitions";
            continue;
        }
        foreach ($children as $child) {
            $childKey = $child['name'] ?? '';
            $childType = $type[$childKey][1] ?? '';
            $expected = ['html'=>'wysiwyg','link'=>'text'][$childType] ?? $childType;
            if (!$expected || ($child['type'] ?? '') !== $expected ||
                ($expected === 'media' && ($child['value_format'] ?? '') !== 'id')) {
                $warnings[] = "$scope.$name child: ".sanitize_key($childKey);
            }
        }
    }
};
$boxes = get_option('jet_engine_meta_boxes', []);
if (!$boxes || !is_array($boxes)) $warnings[] = 'Missing JetEngine meta box definitions';
foreach ((array)$boxes as $box) {
    $args = $box['args'] ?? [];
    $object = $args['object_type'] ?? '';
    $scopes = match ($object) {
        'taxonomy' => $args['allowed_tax'] ?? [],
        'post' => $args['allowed_post_type'] ?? [],
        default => [$object],
    };
    if (!$scopes) $warnings[] = 'Unscoped meta box';
    foreach ($scopes as $scope) $inspect($scope, $box['meta_fields'] ?? null);
}
foreach (['jet_post_types','jet_taxonomies','snippets'] as $suffix) {
    $table = $wpdb->prefix.$suffix;
    if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) !== $table) {
        if ($suffix !== 'snippets') $warnings[] = 'Missing table: '.$suffix;
        continue;
    }
    if ($suffix === 'snippets') {
        $hits = $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE active = 1 AND code REGEXP 'jet_engine|jet-engine/'");
        if ($hits === null || (int)$hits > 0) $warnings[] = 'Review active Code Snippets references';
        continue;
    }
    $rows = $wpdb->get_results("SELECT slug, status, meta_fields FROM {$table}", ARRAY_A);
    if (!$rows) $warnings[] = 'No definitions in '.$suffix;
    foreach ($rows ?: [] as $row) {
        if (!in_array($row['status'], ['built-in','page'], true)) $warnings[] = 'Check registration: '.sanitize_key($row['slug']);
        $fields = @unserialize($row['meta_fields'] ?? '', ['allowed_classes'=>false]);
        $inspect($row['slug'], $fields);
    }
}
foreach (['product','support_ticket'] as $postType) {
    if (!post_type_exists($postType)) $warnings[] = 'Unregistered post type: '.$postType;
}
if (!taxonomy_exists('pa_region-shop') && !taxonomy_exists('pa_region_shop')) $warnings[] = 'Missing region taxonomy';
WP_CLI::log('Definitions checked: '.$count.'. Legacy rates are separate from active pricing. This is not a storefront smoke test.');
foreach ($warnings as $warning) WP_CLI::warning($warning);
if ($warnings) WP_CLI::halt(1);
