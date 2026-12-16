<?php
defined('ABSPATH') || exit;

/** Per-delivery final prices. Never overwrite the original foreign inputs. */
final class BTL_Manual_Pricing
{
    public const KEY = '_btl_manual_prices_v1';
    public const CHANNEL_KEY = '_btl_delivery_channel_v1';
    public const CHANNELS = [
        'auto' => 'خودکار طبق ویژگی تحویل و قیمت‌ها',
        'independent' => 'روش‌های مستقل طبق قیمت‌ها',
        'gift' => 'فقط گیفت',
        'code' => 'فقط کد',
    ];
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

    // Signed integer units. Percentages use basis points to avoid floating-point rounding.
    private static function signedUnits($input, int $precision): int
    {
        if (!is_string($input)) throw new InvalidArgumentException('invalid_adjustment');
        $input = str_replace('−', '-', trim($input));
        if ($input === '') return 0;
        $negative = $input[0] === '-';
        if ($negative || $input[0] === '+') $input = substr($input, 1);
        $parts = explode('.', self::decimal($input, $precision));
        $digits = $parts[0] . str_pad($parts[1] ?? '', $precision, '0');
        return ($negative ? -1 : 1) * (int)$digits;
    }

    private static function resolveOrder(array $rules): array
    {
        $ordered = [];
        foreach (array_keys(self::METHODS) as $method) {
            $path = [];
            while (isset($rules[$method]['source'])) {
                if (isset($path[$method])) throw new InvalidArgumentException('circular_price');
                $path[$method] = true;
                $method = $rules[$method]['source'];
                if (!is_string($method) || !isset(self::METHODS[$method])) throw new InvalidArgumentException('invalid_source');
            }
            foreach (array_reverse(array_keys($path)) as $dependent) $ordered[$dependent] = true;
        }
        return array_keys($ordered);
    }

    /** A foreign base may only come from automatic pricing or another foreign-base rule. */
    public static function applyBaseDependencies(array $bases, array $rules): array
    {
        // Accumulate offsets in ten-thousandths before handing the result to the existing converter.
        foreach ($bases as $method => $value) {
            try {
                $amount = self::signedUnits((string)$value, 4);
                $bases[$method] = $amount > 0 ? $amount : null;
            } catch (InvalidArgumentException $e) {
                $bases[$method] = null;
            }
        }
        foreach ($rules as $method => $rule) {
            if (!empty($rule['paused']) || (!isset($rule['baseOffset']) && ($rule['mode'] ?? 'auto') !== 'auto')) {
                $bases[$method] = null;
            }
        }
        foreach (self::resolveOrder($rules) as $method) {
            $rule = $rules[$method];
            if (!isset($rule['baseOffset']) || !empty($rule['paused'])) continue;
            $base = $bases[$rule['source']] ?? null;
            $adjusted = $base === null ? 0 : $base + $rule['baseOffset'];
            $bases[$method] = $adjusted > 0 && $adjusted <= 999999999999 * 10000 ? $adjusted : null;
        }
        return array_map(static fn (?int $base): ?float => $base === null ? null : $base / 10000, $bases);
    }

    /** Each pair holds regular and final toman. Only consume prices from this calculation. */
    public static function applyDependencies(array $prices, array $rules): array
    {
        foreach ($rules as $method => $rule) {
            if (!empty($rule['paused'])) $prices[$method] = [null, null];
        }
        foreach (self::resolveOrder($rules) as $method) {
            $rule = $rules[$method];
            if (!empty($rule['paused']) || isset($rule['baseOffset'])) continue;
            $base = $prices[$rule['source']][1] ?? null;
            $factor = 10000 + $rule['basisPoints'];
            $final = null;
            if (is_int($base) && $base > 0 && $factor > 0 && $base <= intdiv(PHP_INT_MAX - 5000, $factor)) {
                $value = intdiv($base * $factor + 5000, 10000) + $rule['offset'];
                if ($value > 0 && $value <= 999999999999) $final = $value;
            }
            $prices[$method] = [$final, $final];
        }
        return $prices;
    }

    public static function parse(array $rows): array
    {
        $rules = [];
        foreach (self::METHODS as $method => $label) {
            $row = $rows[$method] ?? null;
            if (!is_array($row)) throw new InvalidArgumentException('incomplete_settings');
            $mode = $row['mode'] ?? '';
            if ($mode === 'auto') continue;
            if (is_string($mode) && str_starts_with($mode, 'base_from_')) {
                $source = substr($mode, strlen('base_from_'));
                if (!isset(self::METHODS[$source])) throw new InvalidArgumentException('invalid_source');
                $baseOffset = self::signedUnits($row['base_offset'] ?? null, 4);
                $rules[$method] = compact('mode', 'source', 'baseOffset');
                continue;
            }
            if (is_string($mode) && str_starts_with($mode, 'from_')) {
                $source = substr($mode, 5);
                if (!isset(self::METHODS[$source])) throw new InvalidArgumentException('invalid_source');
                $basisPoints = self::signedUnits($row['percent'] ?? null, 2);
                $offset = self::signedUnits($row['offset'] ?? null, 0);
                if ($basisPoints <= -10000) throw new InvalidArgumentException('invalid_percent');
                $rules[$method] = compact('mode', 'source', 'basisPoints', 'offset');
                continue;
            }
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
        foreach (array_keys(self::METHODS) as $method) {
            $availability = $rows[$method]['availability'] ?? 'enabled';
            if (!in_array($availability, ['enabled', 'paused'], true)) throw new InvalidArgumentException('invalid_availability');
            if ($availability === 'paused') {
                $rules[$method] ??= ['mode' => 'auto'];
                $rules[$method]['paused'] = true;
            }
        }
        self::resolveOrder($rules);
        return $rules;
    }

    public static function render(WC_Product $product, int $index): void
    {
        $rules = (array) $product->get_meta(self::KEY);
        $channel = $product->get_meta(self::CHANNEL_KEY) ?: 'auto';
        $salePrices = BTL_Price_Engine::productSalePrices($product);
        $modes = ['auto'=>'خودکار ریجن','fixed'=>'مبلغ ثابت تومانی','multiply'=>'مقدار × ضریب دستی'];
        foreach (self::METHODS as $key => $title) {
            $modes['from_' . $key] = 'وابسته به مبلغ نهایی ' . $title;
            $modes['base_from_' . $key] = 'وابسته به پایه ارزی ' . $title;
        }
        ?>
        <details class="form-row form-row-full" dir="rtl" <?php if ($channel !== 'auto' || !empty($rules['direct']) || !empty($rules['code']) || !empty($rules['gift'])) echo 'open'; ?>>
            <summary style="cursor:pointer">قیمت‌گذاری اختصاصی روش‌های تحویل</summary>
            <p>
                <label style="float:none;margin:0;width:auto">روش عرضه این متغیر
                    <select name="<?php echo esc_attr(self::CHANNEL_KEY . '[' . $index . ']'); ?>">
                        <?php foreach (self::CHANNELS as $value => $caption): ?>
                            <option value="<?php echo esc_attr($value); ?>" <?php selected($channel, $value); ?>><?php echo esc_html($caption); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            </p>
            <p>در حالت فقط گیفت یا فقط کد، قیمت اختصاصی همان روش اولویت دارد. در صورت خالی بودن ورودی آن، قیمت پایه استفاده می‌شود. تنظیمات سایر روش‌ها برای بازگشت حفظ می‌شوند. کد به موجودی نیاز دارد.</p>
            <p>خودکار از قیمت‌های ارزی بالا استفاده می‌کند. قیمت دستی نهایی است و کارمزد و تخفیف دیگری ندارد. برای ضریب دستی، مقدار پایه و ضریب تومانی را وارد کنید.</p>
            <p>در روش وابسته ابتدا درصد تغییر و سپس مبلغ ثابت روی قیمت نهایی روش مبنا اعمال می‌شود. برای کاهش از علامت منفی استفاده کنید. مقدار خالی یعنی صفر. اگر قیمت مبنا موجود نباشد، روش وابسته غیرفعال می‌شود.</p>
            <p>در وابستگی پایه ارزی، اختلاف در ارز همان ریجن و پیش از تبدیل اعمال می‌شود. منبع باید پایه ارزی معتبر داشته باشد.</p>
            <?php foreach (self::METHODS as $method => $label):
                $name = self::KEY . '[' . $index . '][' . $method . ']';
                $rule = $rules[$method] ?? [];
                ?>
                <fieldset class="btl-method-pricing" style="margin:12px 0">
                    <legend><?php echo esc_html($label); ?></legend>
                    <select aria-label="<?php echo esc_attr('وضعیت ' . $label); ?>" name="<?php echo esc_attr($name); ?>[availability]">
                        <option value="enabled" <?php selected(empty($rule['paused'])); ?>>فعال طبق قیمت</option>
                        <option value="paused" <?php selected(!empty($rule['paused'])); ?>>توقف فروش این روش و روش‌های وابسته</option>
                    </select>
                    <select aria-label="<?php echo esc_attr('محاسبه ' . $label); ?>" name="<?php echo esc_attr($name); ?>[mode]">
                        <?php foreach ($modes as $mode => $title): if (in_array($mode, ['from_' . $method, 'base_from_' . $method], true)) continue; ?>
                            <option value="<?php echo esc_attr($mode); ?>" <?php selected($rule['mode'] ?? 'auto', $mode); ?>><?php echo esc_html($title); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php
                    $baseOffset = $rule['baseOffset'] ?? null;
                    $values = [
                        'amount' => $rule['amount'] ?? '',
                        'factor' => ($rule['mode'] ?? '') === 'multiply' ? $rule['factor'] : '',
                        'percent' => isset($rule['basisPoints']) ? number_format($rule['basisPoints'] / 100, 2, '.', '') : '',
                        'offset' => $rule['offset'] ?? '',
                        'base_offset' => $baseOffset === null ? '' : sprintf('%s%d.%04d', $baseOffset < 0 ? '-' : '', intdiv(abs($baseOffset), 10000), abs($baseOffset) % 10000),
                    ];
                    foreach (['amount'=>'مبلغ ثابت یا مقدار پایه','factor'=>'ضریب به تومان','percent'=>'درصد تغییر','offset'=>'تغییر ثابت به تومان','base_offset'=>'اختلاف در ارز ریجن'] as $field => $title): ?>
                        <div class="btl-input-<?php echo esc_attr($field); ?>">
                            <label style="float:none;margin:0;width:auto"><?php echo esc_html($title); ?>
                                <input type="text" dir="ltr" aria-label="<?php echo esc_attr($title . ' ' . $label); ?>"
                                    name="<?php echo esc_attr($name . '[' . $field . ']'); ?>"
                                    value="<?php echo esc_attr((string)$values[$field]); ?>" />
                            </label>
                        </div>
                    <?php endforeach; ?>
                    <?php
                    $saved = BTL_Price_Engine::priceValue($salePrices[$method][0]);
                    echo esc_html($saved === null ? 'قیمت فعلی ندارد' : 'قیمت فعلی ' . number_format($saved) . ' تومان');
                    ?>
                </fieldset>
            <?php endforeach; ?>
        </details>
        <?php
    }
}
