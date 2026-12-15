<?php
defined('ABSPATH') || exit;

final class BTL_Legacy_Pricing_Fields
{
    private const FIELDS = [
        'base_foreign_sale_price'=>'قیمت ارزی حراج',
        'priority_foreign_sale_price'=>'قیمت ارزی حراج اولویت‌دار',
        'foreign_sale_price_dates_from'=>'شروع حراج (UTC)',
        'foreign_sale_price_dates_to'=>'پایان حراج (UTC)',
        'base_currency_type'=>'نوع ارز قبلی',
        'gift_foreign_price_diff'=>'مقدار قبلی گیفت',
        'code_foreign_price_diff'=>'مقدار قبلی کد',
    ];
    private const RATES = [
        'USD'=>'usd_to_toman_rate','EUR'=>'eur_to_toman_rate','TRY'=>'try_to_toman_rate',
        'UAH'=>'uah_to_toman_rate','USD_R'=>'usd_to_toman_rate_r','EUR_R'=>'eur_to_toman_rate_r',
    ];

    public static function archive(): void
    {
        $old = get_option('site-settings', []);
        if (!is_array($old) || !array_intersect_key($old, array_flip(self::RATES))) return;
        $locked = BTL_Catalog_Fields::externalEditor();
        if (isset($_GET['btl_archive'])) {
            $saved = $_GET['btl_archive'] === 'saved';
            echo '<div class="notice '.($saved ? 'notice-success' : 'notice-error').'"><p>';
            echo $saved ? 'نرخ‌های آرشیوی ذخیره شدند.' : 'آرشیو ذخیره نشد. نسخه و مقادیر فرم را بررسی کنید.';
            echo '</p></div>';
        }
        echo '<details><summary>نرخ‌های قبلی JetEngine · آرشیو</summary>';
        echo '<p>این اعداد روی قیمت فعال فروشگاه در موتور BTL اثر ندارند. نرخ‌های فعال را از تنظیمات موتور قیمت تغییر دهید.</p>';
        if (!$locked) {
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';
            wp_nonce_field('btl_archive_rates');
            echo '<input type="hidden" name="action" value="btl_archive_rates">';
            echo '<input type="hidden" name="version" value="'.esc_attr(BTL_Catalog_Fields::version($old)).'">';
        }
        foreach (self::RATES as $symbol=>$key) {
            $value = $old[$key] ?? '';
            if (!is_scalar($value)) continue;
            echo '<p><label>'.esc_html($symbol).' <input dir="ltr" name="rates['.esc_attr($key).']" value="'.esc_attr((string)$value).'" '.disabled($locked, true, false).'></label></p>';
        }
        if (!$locked) {
            submit_button('ذخیره فقط در آرشیو', 'secondary');
            echo '</form>';
        }
        echo '</details>';
    }

    public static function mergeRates(array $old, array $rates, string $version): array
    {
        if ($version !== BTL_Catalog_Fields::version($old)) throw new InvalidArgumentException();
        foreach (self::RATES as $key) {
            if (!array_key_exists($key, $rates)) continue;
            if (!is_string($rates[$key]) || !is_scalar($old[$key] ?? '')) throw new InvalidArgumentException();
            $value = trim($rates[$key]);
            if ($value === (string)($old[$key] ?? '')) continue;
            if (!preg_match('/^[0-9]{1,14}(?:\.[0-9]{1,8})?$/D', $value) || (float)$value <= 0) throw new InvalidArgumentException();
            $old[$key] = $value;
        }
        return $old;
    }

    public static function saveArchive(): void
    {
        if (!current_user_can('manage_woocommerce')) wp_die('Unauthorized');
        check_admin_referer('btl_archive_rates');
        $old = get_option('site-settings', []);
        $saved = false;
        if (!BTL_Catalog_Fields::externalEditor() && is_array($old) && is_array($_POST['rates'] ?? null)) {
            try {
                $next = self::mergeRates($old, wp_unslash($_POST['rates']), (string)($_POST['version'] ?? ''));
                $saved = $old === $next || update_option('site-settings', $next);
            } catch (InvalidArgumentException $e) {
                $saved = false;
            }
        }
        wp_safe_redirect(admin_url('admin.php?page=btl-pricing-engine&btl_archive='.($saved ? 'saved' : 'error')));
        exit;
    }

    private static function display(string $key, string $value): string
    {
        return str_starts_with($key, 'foreign_sale_price_dates_') && ctype_digit($value)
            ? ((int)$value > 0 ? gmdate('Y-m-d\TH:i:s', (int)$value) : '') : $value;
    }

    public static function render(WC_Product $product, int $index): void
    {
        $locked = BTL_Catalog_Fields::externalEditor();
        echo '<details style="clear:both;padding:10px"><summary>حراج و فیلدهای قبلی JetEngine'.($locked ? ' · فقط مشاهده' : '').'</summary>';
        echo '<p>حراج قدیمی در نبود تخفیف بازی متغیر یا سراسری اعمال می‌شود. قیمت پایه در بخش قیمت ارزی بالاست.</p>';
        foreach (self::FIELDS as $key=>$label) {
            $raw = $product->get_meta($key);
            if (!is_scalar($raw)) continue;
            $value = self::display($key, (string)$raw);
            $date = str_starts_with($key, 'foreign_sale_price_dates_');
            $name = $locked ? 'disabled' : 'name="btl_legacy['.$index.']['.$key.']"';
            if ($key === 'base_currency_type') {
                echo '<p>سه مقدار زیر برای سازگاری حفظ می‌شوند. ارز فعال از ریجن می‌آید. برای تغییر مبلغ فروش از قیمت‌های گیفت و کد در بخش اصلی استفاده کنید.</p>';
            }
            echo '<p class="form-row form-row-full"><label>'.esc_html($label).'</label>';
            if ($key === 'base_currency_type') {
                echo '<select '.$name.'>';
                foreach (array_unique(array_merge([''], array_keys(self::RATES), [$value])) as $currency) {
                    echo '<option value="'.esc_attr($currency).'" '.selected($value,$currency,false).'>'.esc_html($currency ?: '—').'</option>';
                }
                echo '</select>';
            } else {
                $type = $date && ($value === '' || is_numeric($raw)) ? 'type="datetime-local" step="1"' : 'type="text"';
                echo '<input '.$type.' '.$name.' dir="ltr" value="'.esc_attr($value).'">';
            }
            echo '</p>';
        }
        echo '</details>';
    }

    public static function changes(WC_Product $product, array $input): array
    {
        $changes = [];
        foreach (self::FIELDS as $key=>$_) {
            if (!array_key_exists($key, $input)) continue;
            $old = $product->get_meta($key);
            if (!is_string($input[$key]) || !is_scalar($old)) throw new InvalidArgumentException();
            $value = trim($input[$key]);
            if (self::display($key, (string)$old) === $value) continue;
            if ($value !== '') {
                if (str_starts_with($key, 'foreign_sale_price_dates_')) {
                    if (strlen($value) === 16) $value .= ':00';
                    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $value, new DateTimeZone('UTC'));
                    if (!$date || $date->format('Y-m-d\TH:i:s') !== $value || $date->getTimestamp() <= 0) throw new InvalidArgumentException();
                    $value = (string)$date->getTimestamp();
                } elseif ($key === 'base_currency_type') {
                    if (!isset(self::RATES[$value])) throw new InvalidArgumentException();
                } elseif (!preg_match('/^(?:[0-9]{1,14}(?:\.[0-9]{1,8})?|disabled)$/Di', $value)) {
                    throw new InvalidArgumentException();
                }
            }
            if ($value !== (string)$old) $changes[$key] = $value;
        }
        $from = 'foreign_sale_price_dates_from';
        $to = 'foreign_sale_price_dates_to';
        if (isset($changes[$from]) || isset($changes[$to])) {
            $start = (int)($changes[$from] ?? $product->get_meta($from));
            $end = (int)($changes[$to] ?? $product->get_meta($to));
            if ($end > 0 && $start > $end) throw new InvalidArgumentException();
        }
        return $changes;
    }
}
