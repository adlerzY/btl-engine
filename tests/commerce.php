<?php
// Run with php tests/commerce.php. No WP installation or database required.
if (PHP_SAPI !== 'cli' && !defined('BTL_WASM_TEST')) exit;
define('ABSPATH', __DIR__ . '/');
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);

foreach (['ManualPricing', 'PriceEngine', 'RegionRegistry', 'Helpers', 'CdKeyStock', 'PaymentGateway', 'Revalidator'] as $module) {
    require_once __DIR__ . '/../core/' . $module . '.php';
}

function check(bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
    echo "PASS $test\n";
}
function get_option($key, $default = null) {
    return $key === 'btl_pricing_settings' ? ['global_commission_percent'=>10,'usd_manual_fallback_rate'=>100000] : $default;
}
function sanitize_title($text) { return strtolower($text); }
function current_time($key, $utc) { return '2026-01-01 00:00:00'; }
class WC_Product {
    public array $meta = ['base_foreign_price'=>'10', '_btl_code_price'=>'15', '_btl_gift_price'=>'20',
        '_btl_game_discount'=>'20', '_btl_commission_discount'=>'50'];
    public function is_type($type) { return $type === 'variation'; }
    public function get_variation_attributes() { return ['attribute_pa_region'=>'us']; }
    public function get_meta($key) { return $this->meta[$key] ?? ''; }
    public function update_meta_data($key, $value) { $this->meta[$key] = $value; }
    public function set_price($value) { $this->meta['price'] = $value; }
    public function get_price() { return $this->get_meta('price'); }
    public function set_regular_price($value) { $this->meta['regular'] = $value; }
    public function get_regular_price() { return $this->get_meta('regular'); }
    public function set_sale_price($value) { $this->meta['sale'] = $value; }
    public function get_sale_price() { return $this->get_meta('sale'); }
    public function save() {}
}
$rows = ['direct'=>['mode'=>'auto'], 'gift'=>['mode'=>'multiply','amount'=>'۱۵','factor'=>'۹۷٬۵۰۰'],
    'code'=>['mode'=>'fixed','amount'=>'۱٬۴۹۹٬۰۰۰']];
$rules = BTL_Manual_Pricing::parse($rows);
check($rules['gift']['final'] === 1462500 && $rules['code']['final'] === 1499000, 'manual inputs');
$rows['gift']['amount'] = '١٢٫٥';
$rows['gift']['factor'] = '1';
check(BTL_Manual_Pricing::parse($rows)['gift']['final'] === 13, 'decimal rounds once');
foreach (['0','-1','1,2','1e9','1.2.3','1.12345',''] as $bad) {
    $rows['gift']['amount'] = $bad;
    try {
        BTL_Manual_Pricing::parse($rows);
        throw new RuntimeException('invalid amount accepted');
    } catch (InvalidArgumentException $expected) {}
}
check(true, 'malformed manual inputs rejected');
$product = new WC_Product();
$calculate = new ReflectionMethod(BTL_Price_Engine::class, 'process_variation');
$calculate->invoke(null, $product, ['USD'=>100000]);
check($product->get_regular_price() === '1100000' && $product->get_price() === '850000', 'legacy discount and commission');
$product->meta[BTL_Manual_Pricing::KEY] = $rules;
foreach ([100000,120000] as $rate) {
    $calculate->invoke(null, $product, ['USD'=>$rate]);
    check((int)$product->get_price() === (int)(8.5 * $rate)
        && BTL_Price_Engine::resolveDeliveryPrice($product,'gift') === 1462500.0
        && BTL_Price_Engine::resolveDeliveryPrice($product,'code') === 1499000.0, "mixed prices at $rate");
}
unset($product->meta[BTL_Manual_Pricing::KEY]);
$calculate->invoke(null, $product, []);
check(BTL_Price_Engine::resolveDeliveryPrice($product, 'code') === null, 'no stale manual price without rate');
$calculate->invoke(null, $product, ['USD'=>100000]);
check(BTL_Price_Engine::resolveDeliveryPrice($product, 'code') === 1275000.0, 'restore foreign inputs');

class WC_Order {
    public bool $paid = true;
    public function get_status() { return 'processing'; }
    public function is_paid() { return $this->paid; }
    public function get_id() { return 7; }
    public function get_items($type) { return [5=>new TestItem('code'),6=>new TestItem('gift')]; }
}
class TestItem {
    public function __construct(private string $method) {}
    public function get_meta($key) { return $this->method; }
    public function get_product_id() { return 2; }
    public function get_variation_id() { return 3; }
    public function get_quantity() { return 2; }
}
function wc_get_order($id) { return $GLOBALS['order']; }
class BTL_Secure_Vault {
    public static function decrypt($input) { return 'fixture'; }
}
class BTL_Secure_Fields {
    public static array $keys = [];
    public static function countByOrderItem($id, $item, $type) { return count(self::$keys[$item] ?? []); }
    public static function invalidateCountCache($id, $type) {}
    public static function store($id, $item, $type, $key, $source) {
        self::$keys[$item][] = $source;
        return true;
    }
}
class TestDB {
    public string $prefix = 'wp_';
    public bool $busy = false;
    public bool $locked = false;
    public int $writes = 0;
    public function prepare($sql, ...$args) { return $sql; }
    public function query($sql) { return true; }
    public function esc_like($s) { return $s; }
    public function get_var($sql) {
        if (str_contains($sql, 'SHOW TABLES')) return 'wp_btl_revalidate_queue';
        if (str_contains($sql, 'GET_LOCK')) return (int)($this->locked = !$this->busy);
        if (str_contains($sql, 'RELEASE_LOCK')) $this->locked = false;
        return 2;
    }
    public function get_results($sql) { return [(object)['state'=>'pending','c'=>4,'o'=>123]]; }
    public function get_col($sql) { return [10,11]; }
    public function get_row($sql) {
        return (object)['order_id'=>7,'item_id'=>5,'status'=>'reserved','ciphertext'=>'test','assignment_attempts'=>0];
    }
    public function update($table,$fields,$where) {
        if (!$this->locked) throw new RuntimeException('missing lock');
        return ++$this->writes;
    }
}
$wpdb = new TestDB();
$order = new WC_Order();
$assign = new ReflectionMethod(BTL_Payment_Gateway::class,'ensureCodeKeysAssigned');
$order->paid = false;
check(!$assign->invoke(null, $order) && !$wpdb->locked && !$wpdb->writes, 'no unpaid delivery');
$order->paid = true;
$wpdb->busy = true;
check(!$assign->invoke(null, $order) && !$wpdb->writes, 'busy item is retryable');
$wpdb->busy = false;
check($assign->invoke(null, $order) && !$wpdb->locked && $wpdb->writes === 2, 'two reserved keys delivered');
check($assign->invoke(null, $order) && $wpdb->writes === 2 && !isset(BTL_Secure_Fields::$keys[6]), 'repeat and mixed order');
BTL_Secure_Fields::$keys[5] = ['manual'];
check($assign->invoke(null, $order) && $wpdb->writes === 3 && count(BTL_Secure_Fields::$keys[5]) === 2,
    'existing manual assignment counts toward purchased quantity');
check(BTL_Revalidator::stats()['pending'] === 4, 'revalidation queue stats');

require_once __DIR__ . '/../core/RatePreview.php';
$html = '<table><tr data-currency="eur"><td class="sell">١١٠٬٠٠٠٫٥ تومان</td></tr>
    <tr data-currency="usd"><td class="buy">۹۹۰٬۰۰۰ ریال</td><td class="sell">۱٬۰۰۰٬۰۰۰ ریال</td></tr></table>';
$dollar = ['paths'=>['//tr[@data-currency="usd"]/td[@class="sell"]'], 'unit'=>'ریال'];
$results = BTL_Rate_Preview::extract($html, [
    'USD'=>$dollar,
    'EUR'=>['paths'=>['//missing','//tr[@data-currency="eur"]/td[@class="sell"]'], 'unit'=>'تومان'],
    'ambiguous'=>['paths'=>['//td[@class="sell"]'],'unit'=>'ریال'],
    'wrongUnit'=>['unit'=>'تومان'] + $dollar,
    'spike'=>$dollar + ['previousToman'=>10000,'maxChangePercent'=>10],
    'missing'=>['paths'=>['//missing'],'unit'=>'تومان'],
]);
check($results['USD']['toman'] == 100000 && $results['EUR']['toman'] == 110000.5 && $results['EUR']['pathIndex'] === 1, 'one page, two rates, fallback, units');
check(array_column($results, 'error') === ['ambiguous','unit_mismatch','check_change','not_found'], 'reject ambiguous, wrong unit, spike and missing');

define('BTL_TIMELINE_TEST', true);
require_once __DIR__ . '/../tools/delivery-timeline.php';
$events = btl_delivery_timeline([
    '[BTL] delivery {"order":7,"utc_ms":601000,"event":"complete_start","attempt":1,"extra":"ignored"}',
    '[BTL] delivery {"order":8,"utc_ms":801000,"event":"status_read"}',
    'prefix [BTL] delivery {"order":7,"utc_ms":1000,"event":"retry_requested","delay_s":30}',
    '[BTL] delivery invalid',
], 7);
check(count($events) === 2 && $events[0]['delay_s'] === 30 && $events[1]['gap_ms'] === 600000
    && !isset($events[1]['extra']), 'timeline filters unrelated data and measures actual retry gap');
