<?php
// Run with php tests/commerce.php. No WP installation or database required.
if (PHP_SAPI !== 'cli' && !defined('BTL_WASM_TEST')) exit;
define('ABSPATH', __DIR__ . '/');
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);

foreach (['CatalogFields', 'LegacyPricingFields', 'DeliveryFields', 'ManualPricing', 'PriceEngine', 'RegionRegistry', 'Helpers', 'CdKeyStock', 'PaymentGateway', 'Revalidator'] as $module) {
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

$dependent = [
    'direct' => ['mode'=>'fixed', 'amount'=>'1500000'],
    'gift' => ['mode'=>'from_direct', 'percent'=>'۵', 'offset'=>'۵۰٬۰۰۰'],
    'code' => ['mode'=>'from_gift', 'percent'=>'−۲٫۵', 'offset'=>'-375'],
];
$product->meta[BTL_Manual_Pricing::KEY] = BTL_Manual_Pricing::parse($dependent);
$calculate->invoke(null, $product, []);
check(BTL_Price_Engine::resolveDeliveryPrice($product,'gift') === 1625000.0 &&
    BTL_Price_Engine::resolveDeliveryPrice($product,'code') === 1584000.0, 'chained final adjustments without extra commission');
check(!$calculate->invoke(null, $product, ['USD'=>123456]), 'fixed source chain unaffected by rate');

$foreign = [
    'direct' => ['mode'=>'auto'],
    'gift' => ['mode'=>'base_from_direct', 'base_offset'=>'۲٫۵'],
    'code' => ['mode'=>'from_gift', 'percent'=>'', 'offset'=>'100'],
];
$foreignProduct = new WC_Product();
$foreignProduct->meta[BTL_Manual_Pricing::KEY] = BTL_Manual_Pricing::parse($foreign);
foreach ([100000, 120000] as $rate) {
    $calculate->invoke(null, $foreignProduct, ['USD'=>$rate]);
    $gift = round(12.5 * $rate * 0.85);
    check(BTL_Price_Engine::resolveDeliveryPrice($foreignProduct,'gift') === $gift &&
        BTL_Price_Engine::resolveDeliveryPrice($foreignProduct,'code') === $gift + 100, 'base and final dependencies at rate ' . $rate);
}
$calculate->invoke(null, $foreignProduct, []);
check(BTL_Price_Engine::resolveDeliveryPrice($foreignProduct, 'gift') === null, 'base dependency unavailable without rate');
$foreign['direct'] = ['mode'=>'fixed', 'amount'=>'1500000'];
$foreignProduct->meta[BTL_Manual_Pricing::KEY] = BTL_Manual_Pricing::parse($foreign);
$calculate->invoke(null, $foreignProduct, ['USD'=>100000]);
check(BTL_Price_Engine::resolveDeliveryPrice($foreignProduct, 'gift') === null, 'fixed toman price has no foreign base');
$fraction = $foreign;
$fraction['direct'] = ['mode'=>'auto'];
$fraction['gift'] = ['mode'=>'base_from_direct', 'base_offset'=>'0.2'];
$fraction['code'] = ['mode'=>'base_from_gift', 'base_offset'=>'-0.3'];
$bases = BTL_Manual_Pricing::applyBaseDependencies(['direct'=>'0.1'], BTL_Manual_Pricing::parse($fraction));
check($bases['gift'] === 0.3 && $bases['code'] === null, 'foreign offsets accumulate exactly and reject zero');
$foreign['direct'] = ['mode'=>'base_from_code', 'base_offset'=>'1'];
try {
    BTL_Manual_Pricing::parse($foreign);
    throw new RuntimeException('mixed cycle accepted');
} catch (InvalidArgumentException $e) {
    check($e->getMessage() === 'circular_price', 'reject mixed dependency cycles');
}
$dependent['direct'] = ['mode'=>'from_code','percent'=>'','offset'=>''];
try {
    BTL_Manual_Pricing::parse($dependent);
    throw new RuntimeException('circular dependency accepted');
} catch (InvalidArgumentException $e) {
    check($e->getMessage() === 'circular_price', 'reject price cycles');
}
$dependent['code'] = ['mode'=>'auto'];
$product->meta[BTL_Manual_Pricing::KEY] = BTL_Manual_Pricing::parse($dependent);
$calculate->invoke(null, $product, ['USD'=>100000]);
check($product->get_price() === '1275000' && BTL_Price_Engine::resolveDeliveryPrice($product,'gift') === 1388750.0,
    'reverse method order with discounted automatic base');
$calculate->invoke(null, $product, []);
check($product->get_price() === '' && BTL_Price_Engine::resolveDeliveryPrice($product,'gift') === null,
    'missing source disables entire chain');
$dependent['code'] = ['mode'=>'fixed','amount'=>'1'];
$dependent['direct']['percent'] = '50';
$dependent['gift']['offset'] = '-10';
$product->meta[BTL_Manual_Pricing::KEY] = BTL_Manual_Pricing::parse($dependent);
$calculate->invoke(null, $product, []);
check($product->get_price() === '2' && BTL_Price_Engine::resolveDeliveryPrice($product,'gift') === null,
    'round fractional toman once and disable nonpositive result');

$dependent['gift']['offset'] = '0';
$dependent['direct']['availability'] = 'paused';
$product->meta[BTL_Manual_Pricing::KEY] = BTL_Manual_Pricing::parse($dependent);
$calculate->invoke(null, $product, ['USD'=>100000]);
check($product->get_price() === '' && BTL_Price_Engine::resolveDeliveryPrice($product,'gift') === null
    && BTL_Price_Engine::resolveDeliveryPrice($product,'code') === 1.0, 'pause affects only method and dependents');
$dependent['direct']['availability'] = 'enabled';
$product->meta[BTL_Manual_Pricing::KEY] = BTL_Manual_Pricing::parse($dependent);
$calculate->invoke(null, $product, ['USD'=>100000]);
check($product->get_price() === '2' && BTL_Price_Engine::resolveDeliveryPrice($product,'gift') === 2.0, 'resume restores formula');

class ChannelProduct extends WC_Product {
    public string $channel = 'gift';
    public function get_variation_attributes() {
        return ['attribute_pa_region'=>'us', 'attribute_pa_delivery-method'=>$this->channel];
    }
}
$legacy = new ChannelProduct();
$legacy->meta = ['price'=>'120000', 'regular'=>'135000', '_btl_gift_final_price'=>'disabled'];
foreach (['gift'=>'گیفت', 'code'=>'activation-code'] as $method => $channel) {
    $legacy->channel = $channel;
    $sale = BTL_Price_Engine::productSalePrices($legacy);
    check(BTL_Price_Engine::resolveDeliveryPrice($legacy, $method) === 120000.0
        && BTL_Price_Engine::resolveDeliveryPrice($legacy, 'direct') === null
        && $sale[$method][1] === '135000', 'legacy base belongs only to ' . $method);
}
$custom = ['attribute_pa_supply'=>'gift', '_price'=>'120000'];
check(BTL_Price_Engine::salePrices($custom)['gift'][0] === '120000', 'custom legacy gift slug');
check(BTL_Price_Engine::salePrices($custom + ['attribute_pa_delivery'=>'direct'])['direct'][0] === '120000', 'explicit delivery attribute takes precedence');
$legacy->meta['_btl_code_final_price'] = '155000';
check(BTL_Price_Engine::resolveDeliveryPrice($legacy, 'code') === 155000.0, 'explicit method price wins over native amount');
$legacy->meta['_btl_code_final_price'] = 'disabled';
$legacy->meta[BTL_Manual_Pricing::KEY] = ['code'=>['mode'=>'auto','paused'=>true]];
check(BTL_Price_Engine::resolveDeliveryPrice($legacy, 'code') === null, 'paused method cannot inherit native price');
$legacy->meta[BTL_Manual_Pricing::KEY] = [];
$legacy->meta['_btl_code_price'] = '10';
check(BTL_Price_Engine::resolveDeliveryPrice($legacy, 'code') === null, 'missing foreign rate does not fall back to native price');
$plain = BTL_Price_Engine::salePrices(['attribute_pa_edition'=>'Gift Card', '_price'=>'100']);
check($plain['direct'][0] === '100' && $plain['gift'][0] === '', 'edition label is not a delivery method');

$explicit = new ChannelProduct();
$explicit->meta = ['price'=>'120000', 'regular'=>'135000', '_btl_gift_final_price'=>'80000',
    '_btl_code_final_price'=>'90000', BTL_Manual_Pricing::CHANNEL_KEY=>'code'];
check(BTL_Price_Engine::resolveDeliveryPrice($explicit, 'direct') === null &&
    BTL_Price_Engine::resolveDeliveryPrice($explicit, 'gift') === null &&
    BTL_Price_Engine::resolveDeliveryPrice($explicit, 'code') === 90000.0, 'code-only setting overrides old gift attribute');
$explicit->meta[BTL_Manual_Pricing::CHANNEL_KEY] = 'gift';
check(BTL_Price_Engine::resolveDeliveryPrice($explicit, 'gift') === 80000.0 &&
    BTL_Price_Engine::resolveDeliveryPrice($explicit, 'code') === null, 'gift-only setting hides code without destroying inputs');
$explicit->meta[BTL_Manual_Pricing::CHANNEL_KEY] = 'independent';
check(BTL_Price_Engine::resolveDeliveryPrice($explicit, 'direct') === 120000.0 &&
    BTL_Price_Engine::resolveDeliveryPrice($explicit, 'code') === 90000.0, 'independent mode restores configured methods');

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
    public ?Closure $onFirstWrite = null;
    public function prepare($sql, ...$args) { return $sql; }
    public function query($sql) { return true; }
    public function esc_like($s) { return $s; }
    public function get_var($sql) {
        if (str_contains($sql, 'SHOW TABLES')) return 'wp_btl_revalidate_queue';
        if (str_contains($sql, 'GET_LOCK')) {
            if ($this->busy || $this->locked) return 0;
            $this->locked = true;
            return 1;
        }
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
        if ($this->onFirstWrite) {
            $overlap = $this->onFirstWrite;
            $this->onFirstWrite = null;
            $overlap();
        }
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
$overlapBlocked = false;
$wpdb->onFirstWrite = static function () use ($wpdb, $assign, $order, &$overlapBlocked) {
    $overlapBlocked = !$assign->invoke(null, $order) && $wpdb->locked && $wpdb->writes === 0;
};
check($assign->invoke(null, $order) && !$wpdb->locked && $wpdb->writes === 2, 'two reserved keys delivered');
check($overlapBlocked, 'overlapping callback cannot take or release the active item lock');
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
try {
    BTL_Rate_Preview::extract($html, []);
    throw new RuntimeException('empty rate configuration accepted');
} catch (InvalidArgumentException $e) {
    check($e->getMessage() === 'invalid_input', 'reject empty extraction config');
}
$invalidTolerance = BTL_Rate_Preview::extract($html, ['USD'=>$dollar + ['previousToman'=>1,'maxChangePercent'=>'1e999']]);
check($invalidTolerance['USD']['error'] === 'check_change', 'reject unbounded rate threshold');
check(BTL_Region_Registry::matches(rawurlencode('آمريكا'), 'us'), 'encoded Arabic and Persian region aliases agree');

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

require_once __DIR__ . '/../core/GraphQL.php';
$wpdb = new class extends TestDB {
    public string $posts = 'wp_posts';
    public string $postmeta = 'wp_postmeta';
    public int $calls = 0;
    public function get_results($sql) {
        $this->calls++;
        if (!str_contains($sql, "p.post_status='publish'")) throw new RuntimeException('unpublished included');
        return [(object)['post_parent'=>11,'meta_value'=>'us'], (object)['post_parent'=>11,'meta_value'=>'america'],
            (object)['post_parent'=>12,'meta_value'=>'اوکراین'], (object)['post_parent'=>13,'meta_value'=>'unknown']];
    }
};
$pending = new ReflectionProperty(BTL_GraphQL::class, 'offeredPending');
$pending->setValue(null, [11=>true,12=>true,13=>true]);
$offered = new ReflectionMethod(BTL_GraphQL::class, 'offeredRegions');
check($offered->invoke(null, 11) === ['us'] && $offered->invoke(null, 12) === ['ua']
    && $offered->invoke(null, 13) === [] && $wpdb->calls === 1, 'batch and normalize region index without inventory queries');

function add_filter($hook, $callback, $priority, $count) {
    $GLOBALS['filters'][$hook][$callback[1]] = $count;
}
function is_user_logged_in() { return false; }
class WP_Query {
    public function __construct(private array $values) {}
    public function get($key) { return $this->values[$key] ?? null; }
}
(new ReflectionMethod(BTL_GraphQL::class, 'registerProductFilters'))->invoke(null);
check(($filters['graphql_product_connection_query_args']['mark_product_slug_search'] ?? null) === 5 &&
    ($filters['graphql_product_connection_query_args']['apply_region_filter'] ?? null) === 5 &&
    ($filters['posts_search']['include_slug_in_product_search'] ?? null) === 2, 'WooGraphQL query and search hooks');
$wpdb = new class extends TestDB {
    public string $posts = 'wp_posts';
    public function prepare($sql, ...$args) { return str_replace('%s', $args[0], $sql); }
};
$search = " AND (wp_posts.post_title LIKE 'demo') ";
$args = ['where'=>['search'=>'Game Time']];
$query = ['s'=>'Game Time','post_type'=>['product','product_variation']];
$marked = BTL_GraphQL::mark_product_slug_search($query, null, $args, null, null);
$expanded = BTL_GraphQL::include_slug_in_product_search($search, new WP_Query($marked));
check(str_contains($expanded, '%game-time%') && str_contains($expanded, "post_type = 'product'") &&
    str_contains($expanded, "post_password = ''") && str_contains($expanded, 'post_title'), 'slug search preserves native search and guest visibility');
check(BTL_GraphQL::include_slug_in_product_search($search, new WP_Query($query)) === $search &&
    BTL_GraphQL::include_slug_in_product_search($search, new WP_Query(['post_type'=>'post'] + $marked)) === $search &&
    BTL_GraphQL::include_slug_in_product_search($search, new WP_Query(['s'=>'بازی'] + $marked)) === $search,
    'ordinary, blog and Persian queries remain unchanged');

class BTL_Pricing_Settings {
    public static function globalDiscount($type) { return []; }
}
$archive = new ReflectionMethod(BTL_GraphQL::class, 'build_archive_pricing');
$row = ['attribute_pa_region'=>'us', '_price'=>'90000', '_regular_price'=>'120000',
    '_btl_gift_final_price'=>'50000', BTL_Manual_Pricing::CHANNEL_KEY=>'code'];
$stocked = $archive->invoke(null, [8], [8=>$row], [8=>1], 'us');
$soldOut = $archive->invoke(null, [8], [8=>$row], [8=>0], 'us');
check($stocked['price'] === '90000' && $stocked['regularPrice'] === '120000' && $soldOut['price'] === null,
    'code-only archive uses inventory and never shows cheaper hidden gift price');
$row[BTL_Manual_Pricing::CHANNEL_KEY] = 'gift';
check($archive->invoke(null, [8], [8=>$row], [8=>0], 'us')['price'] === '50000', 'gift-only archive does not require code stock');

$uid = ['id'=>'uid','method'=>'direct','variation'=>0,'type'=>'digits','label'=>'UID','required'=>true,'min'=>5,'max'=>5];
$realm = ['id'=>'realm','method'=>'direct','variation'=>7,'type'=>'select','label'=>'Realm','required'=>false,'options'=>['A','B']];
$draft = BTL_Delivery_Fields::parse([$realm,array_replace($uid,['variation'=>7,'hint'=>'local']),$uid], [7,8]);
$local = BTL_Delivery_Fields::resolve($draft,'direct',7);
check(count($local) === 2 && $local[0]['hint'] === 'local', 'variation overrides product regardless of row order');
check(array_column(BTL_Delivery_Fields::resolve($draft,'direct',8),'hint') === [''], 'local hint isolated');
check(BTL_Delivery_Fields::resolve($draft,'code',7) === [] && BTL_Delivery_Fields::resolve($draft,'gift',7) === [], 'other delivery methods isolated');
check(BTL_Delivery_Fields::validateValues($local,['uid'=>'۰۰١۲۳']) === ['uid'=>'00123'], 'UID retains zeros, optional select omitted');
check(BTL_Delivery_Fields::validateValues($local,['uid'=>'00123','realm'=>'B'])['realm'] === 'B','select allowlist accepts valid option');
foreach ([[], ['uid'=>'12'], ['uid'=>'123456'], ['uid'=>'1e003'], ['uid'=>12345], ['uid'=>'12345','other'=>'x'], ['uid'=>'12345','realm'=>'C']] as $i=>$input) {
    try { BTL_Delivery_Fields::validateValues($local,$input); check(false,'invalid input'); }
    catch (InvalidArgumentException $e) { check(true,'reject delivery input '.$i); }
}
foreach ([[$uid,$uid],[$realm],[array_replace($uid,['min'=>6])],[array_replace($uid,['method'=>'code'])],[array_replace($uid,['label'=>'<script>'])]] as $i=>$rows) {
    try { BTL_Delivery_Fields::parse($rows,[8]); check(false,'invalid schema'); }
    catch (InvalidArgumentException $e) { check(true,'reject delivery definition '.$i); }
}

function sanitize_text_field($value) { return trim(strip_tags($value)); }
function wp_kses_post($value) { return strip_tags($value,'<b>'); }
function wp_attachment_is_image($id) { return $id === 52; }
function wp_parse_url($value,$part) { return parse_url($value,$part); }
function esc_url_raw($value,$protocols) { return $value; }
$catalog = BTL_Catalog_Fields::GROUPS;
$gallery = $catalog['product']['secondary_gallery'][1];
$original = ['item-0'=>['image'=>'31','description'=>'<strong>Old</strong>', 'extra'=>'untouched']];
$edit = ['version'=>BTL_Catalog_Fields::version($original),'rows'=>[['source'=>'item-0','changes'=>[]]]];
check(BTL_Catalog_Fields::apply($gallery,$original,$edit) === $original, 'JetEngine gallery exact round trip');
$edit['rows'][0]['changes'] = ['image'=>'52'];
$edit['rows'][] = ['source'=>null,'changes'=>['description'=>'<b>New</b>']];
$changed = BTL_Catalog_Fields::apply($gallery,$original,$edit);
check($changed['item-0'] === ['image'=>'52','description'=>'<strong>Old</strong>','extra'=>'untouched'] && $changed['item-1']['description']==='<b>New</b>', 'media change preserves HTML and unknown keys');
$empty = ['version'=>BTL_Catalog_Fields::version('')];
$banner = $catalog['product_cat']['banner_list'][1];
$add = $empty + ['rows'=>[['source'=>null,'changes'=>['image'=>'52','secondimage'=>'52','link'=>'/shop','subtitle'=>'Sample']]]];
check(BTL_Catalog_Fields::apply($banner,'',$add)['item-0'] === $add['rows'][0]['changes'],'original banner shape');
check(BTL_Catalog_Fields::apply('url','',$empty+['value'=>'https://example.org/a.png']) === 'https://example.org/a.png'
    && BTL_Catalog_Fields::apply('media','',$empty+['value'=>'52']) === '52','flag URL and category attachment ID');
check(BTL_Catalog_Fields::apply('text','',$empty+['value'=>'<b>Notice</b>'])==='Notice','short notice sanitized');
foreach ([['text','changed',$empty+['value'=>'new']], ['media','',$empty+['value'=>'53']], ['link','',$empty+['value'=>'javascript:void(0)']],
    [$gallery,$original,array_replace($edit,['rows'=>[['source'=>'item-5','changes'=>[]]]])],
    [$gallery,$original,array_replace($edit,['rows'=>[['source'=>'item-0','changes'=>['extra'=>'other']]]])]] as $i=>$args) {
    try { BTL_Catalog_Fields::apply(...$args); check(false,'invalid catalog patch'); }
    catch (InvalidArgumentException $e) { check(true,'reject invalid or stale catalog patch '.$i); }
}
$previous = new WC_Product();
$previous->meta = ['base_currency_type'=>'USD_R','gift_foreign_price_diff'=>'disabled','foreign_sale_price_dates_from'=>'1779580800'];
$posted = array_replace($previous->meta,['foreign_sale_price_dates_from'=>'2026-05-24T00:00']);
check(BTL_Legacy_Pricing_Fields::changes($previous,$posted)===[], 'legacy dates, special currency and disabled method round trip');
check(BTL_Legacy_Pricing_Fields::changes($previous,['base_foreign_sale_price'=>'15.5']) === ['base_foreign_sale_price'=>'15.5'],'legacy price update isolated');
foreach ([['foreign_sale_price_dates_to'=>'2026-05-19T00:00'],['foreign_sale_price_dates_to'=>'2026-02-31T00:00'],['priority_foreign_sale_price'=>'-10']] as $i=>$input) {
    try { BTL_Legacy_Pricing_Fields::changes($previous,$input); check(false,'bad legacy setting'); }
    catch (InvalidArgumentException $e) { check(true,'reject invalid legacy price or date '.$i); }
}

$blocked = ['attribute_pa_delivery'=>'gift','_price'=>'100000','gift_foreign_price_diff'=>'disabled'];
check(BTL_Price_Engine::salePrices($blocked)['gift'][0] === '', 'legacy disabled gift cannot inherit base price');
check(BTL_Price_Engine::salePrices($blocked + ['_btl_gift_final_price'=>'50000'])['gift'][0] === '50000', 'explicit current price takes precedence over archived settings');
check($archive->invoke(null, [8], [8=>$blocked + ['attribute_pa_region'=>'us']], [8=>2], 'us')['price'] === null, 'blocked legacy method has no archive offer');
require_once __DIR__.'/../core/RegionTaxonomy.php';
function taxonomy_exists($name) { return !empty($GLOBALS['region_exists']); }
check(BTL_Region_Taxonomy::expose_existing_taxonomy([], 'pa_region-shop')['graphql_plural_name'] === 'AllPaRegionShop','legacy region flag GraphQL type');
$GLOBALS['region_exists'] = true;
check(BTL_Region_Taxonomy::expose_existing_taxonomy([], 'pa_region-shop') === [],'avoid duplicate region type');

$rates = ['usd_to_toman_rate'=>'10','btl_global_commission_percent'=>'20'];
$revision = BTL_Catalog_Fields::version($rates);
$merged = BTL_Legacy_Pricing_Fields::mergeRates($rates,['usd_to_toman_rate'=>'12.5','btl_global_commission_percent'=>'30'],$revision);
check($merged === ['usd_to_toman_rate'=>'12.5','btl_global_commission_percent'=>'20'], 'archive preserves unrelated settings');
foreach ([['0',$revision], ['15','stale']] as [$input,$version]) {
    try { BTL_Legacy_Pricing_Fields::mergeRates($rates,['usd_to_toman_rate'=>$input],$version); check(false,'invalid rate'); }
    catch (InvalidArgumentException $e) { check(true,'reject invalid or stale archive rate'); }
}

// Simulate the classic product/term hooks without a database.
function add_action($name,$callback,$priority=10) { $GLOBALS['catalogHooks'][$name]=$callback; }
function current_user_can($permission,$id) { return !empty($GLOBALS['catalogAllowed']); }
function wp_verify_nonce($nonce,$action) { return $nonce === $action; }
function wp_slash($value) { return $value; }
function wp_unslash($value) { return $value; }
function get_metadata($kind,$id,$key,$single) { return $GLOBALS['catalogMeta'][$kind][$id][$key] ?? ''; }
function update_metadata($kind,$id,$key,$value) { $GLOBALS['catalogMeta'][$kind][$id][$key]=$value; return true; }
class BTL_Invalidation {
    const SCOPE_CONTENT = 'content';
    static function queueProduct($id,$scope) { $GLOBALS['catalogQueued']=$id; }
}
class BTL_Cache {
    static function delete($key,$group='btl') { $GLOBALS['catalogPurged'][$key]=$group; }
}
BTL_Catalog_Fields::boot();
$_POST = ['btl_catalog_nonce'=>'btl_catalog_product_71','btl_catalog'=>[
    'short-notify'=>json_encode($empty+['value'=>'Notice']),
    'secondary_gallery'=>json_encode($empty+['rows'=>[['source'=>null,'changes'=>['image'=>'52','description'=>'Sample']]]]),
    'unexpected'=>'ignored',
]];
$catalogHooks['woocommerce_process_product_meta'](71);
check(empty($catalogMeta), 'unauthorized catalog form ignored');
$catalogAllowed=true;
$catalogHooks['woocommerce_process_product_meta'](72);
check(empty($catalogMeta), 'catalog nonce bound to product');
$catalogHooks['woocommerce_process_product_meta'](71);
check($catalogQueued===71 && $catalogMeta['post'][71] === ['short-notify'=>'Notice','secondary_gallery'=>['item-0'=>['image'=>'52','description'=>'Sample']]],'native save uses original JetEngine product keys');
$_POST=['btl_catalog_nonce'=>'btl_catalog_product_cat_73','btl_catalog'=>['banner_list'=>json_encode($add)]];
$catalogHooks['edited_product_cat'](73);
check($catalogMeta['term'][73]['banner_list']['item-0']['image']==='52' && isset($catalogPurged['category_banners_73']), 'native banner save and cache purge');
if (!class_exists('Jet_Engine',false)) { class Jet_Engine {} }
$_POST=['btl_catalog_nonce'=>'btl_catalog_product_74','btl_catalog'=>['short-notify'=>json_encode($empty+['value'=>'Do not save'])]];
$catalogHooks['woocommerce_process_product_meta'](74);
check(BTL_Catalog_Fields::externalEditor() && !isset($catalogMeta['post'][74]), 'active JetEngine blocks native writes');
