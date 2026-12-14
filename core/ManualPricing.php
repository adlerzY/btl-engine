<?php
defined('ABSPATH') || exit;

/** Per-delivery final prices. Never overwrite the original foreign inputs. */
final class BTL_Manual_Pricing
{
    public const KEY = '_btl_manual_prices_v1';
    public const METHODS = ['direct' => 'مستقیم', 'gift' => 'گیفت', 'code' => 'کد فعال‌سازی'];

    private static function decimal($input, int $precision): string
    {
        $raw = is_string($input) ? trim($input) : '';
        $raw = strtr($raw, [
            '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
            '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
            '٬'=>',','،'=>',','٫'=>'.',
        ]);
        if (!preg_match('/^(?:[0-9]+|[0-9]{1,3}(?:,[0-9]{3})+)(?:[.][0-9]+)?$/D', $raw)) {
            throw new InvalidArgumentException('invalid_number');
        }
        $parts = explode('.', str_replace(',', '', $raw));
        if (strlen($parts[0]) > 12 || strlen($parts[1] ?? '') > $precision) {
            throw new InvalidArgumentException('invalid_precision');
        }
        return implode('.', $parts);
    }

    public static function parse(array $rows): array
    {
        $rules = [];
        foreach (self::METHODS as $method => $label) {
            $row = $rows[$method] ?? null;
            if (!is_array($row)) throw new InvalidArgumentException('incomplete_settings');
            $mode = $row['mode'] ?? '';
            if ($mode === 'auto') continue;
            if (!in_array($mode, ['fixed', 'multiply'], true)) throw new InvalidArgumentException('invalid_mode');

            $amount = self::decimal($row['amount'] ?? null, $mode === 'fixed' ? 0 : 4);
            $factor = $mode === 'multiply' ? self::decimal($row['factor'] ?? null, 2) : '1';
            // At most six fractional digits in the product. Round once to toman.
            $scale = 1;
            foreach ([$amount, $factor] as $value) {
                $scale *= 10 ** strlen(explode('.', $value)[1] ?? '');
            }
            $left = (int) str_replace('.', '', $amount);
            $right = (int) str_replace('.', '', $factor);
            if ($right < 1 || $left > intdiv(PHP_INT_MAX - $scale, $right)) {
                throw new InvalidArgumentException('invalid_multiplier');
            }
            $final = intdiv($left * $right + intdiv($scale, 2), $scale);
            if ($final < 1 || $final > 999999999999) throw new InvalidArgumentException('invalid_total');
            $rules[$method] = compact('mode', 'amount', 'factor', 'final');
        }
        return $rules;
    }

    public static function render(WC_Product $product, int $index): void
    {
        $rules = (array) $product->get_meta(self::KEY);
        ?>
        <details class="form-row form-row-full" dir="rtl" <?php if (!empty($rules['direct']) || !empty($rules['code']) || !empty($rules['gift'])) echo 'open'; ?>>
            <summary style="cursor:pointer">قیمت‌گذاری اختصاصی روش‌های تحویل</summary>
            <p>خودکار از قیمت‌های ارزی بالا استفاده می‌کند. قیمت دستی نهایی است و کارمزد و تخفیف دیگری ندارد. برای ضریب دستی، مقدار پایه و ضریب تومانی را وارد کنید.</p>
            <?php foreach (self::METHODS as $method => $label):
                $name = self::KEY . '[' . $index . '][' . $method . ']';
                $rule = $rules[$method] ?? [];
                ?>
                <fieldset style="margin:12px 0">
                    <legend><?php echo esc_html($label); ?></legend>
                    <select aria-label="<?php echo esc_attr('محاسبه ' . $label); ?>" name="<?php echo esc_attr($name); ?>[mode]">
                        <?php foreach (['auto'=>'خودکار ریجن','fixed'=>'مبلغ ثابت تومانی','multiply'=>'مقدار × ضریب دستی'] as $mode => $title): ?>
                            <option value="<?php echo esc_attr($mode); ?>" <?php selected($rule['mode'] ?? 'auto', $mode); ?>><?php echo esc_html($title); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php foreach (['amount'=>'مبلغ ثابت یا مقدار پایه','factor'=>'ضریب به تومان'] as $field => $title): ?>
                        <input type="text" inputmode="decimal" dir="ltr" aria-label="<?php echo esc_attr($title . ' ' . $label); ?>"
                            placeholder="<?php echo esc_attr($title); ?>" name="<?php echo esc_attr($name . '[' . $field . ']'); ?>"
                            value="<?php echo esc_attr($field === 'factor' && ($rule['mode'] ?? '') === 'fixed' ? '' : ($rule[$field] ?? '')); ?>" />
                    <?php endforeach; ?>
                    <?php if (isset($rule['final'])) echo esc_html('ذخیره‌شده ' . number_format($rule['final']) . ' تومان'); ?>
                </fieldset>
            <?php endforeach; ?>
        </details>
        <?php
    }
}
