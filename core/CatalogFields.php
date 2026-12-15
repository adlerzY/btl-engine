<?php
defined('ABSPATH') || exit;

/** Existing WordPress metadata, separate from customer-supplied delivery fields. */
final class BTL_Catalog_Fields
{
    public const GROUPS = [
        'product' => [
            'short-notify'=>['نوتیف کوتاه','text'],
            'short_description_2'=>['توضیح کوتاه دوم','text'],
            'secondary_gallery'=>['آیتم‌های محصول',[
                'image'=>['عکس آیتم','media'], 'description'=>['توضیح آیتم (HTML)','html'],
            ]],
        ],
        'product_cat'=>[
            'banner_list'=>['لیست بنرها',[
                'title'=>['عنوان','text'], 'subtitle'=>['زیرعنوان','text'],
                'image'=>['تصویر','media'], 'secondimage'=>['تصویر دوم','media'], 'link'=>['پیوند','link'],
            ]],
        ],
        'category'=>['categoryimage'=>['تصویر دسته‌بندی','media']],
        'pa_region-shop'=>['flag_url'=>['پرچم ریجن','url']],
        'pa_region_shop'=>['flag_url'=>['پرچم ریجن','url']],
    ];

    public static function externalEditor(): bool
    {
        return class_exists('Jet_Engine', false) || function_exists('jet_engine');
    }

    public static function version($value): string
    {
        return hash('sha256', serialize($value));
    }

    private static function clean(string $type, $value): string
    {
        if (!is_string($value)) throw new InvalidArgumentException();
        $value = trim($value);
        if ($value === '') return '';
        if ($type === 'media') {
            if (!ctype_digit($value) || !wp_attachment_is_image((int)$value)) throw new InvalidArgumentException();
            return $value;
        }
        if ($type === 'html') return wp_kses_post($value);
        if ($type === 'link' || $type === 'url') {
            if ($type === 'link' && preg_match('~^(?:/(?![/\\\\])|#)~', $value)) return sanitize_text_field($value);
            if (!preg_match('~^https?://~i', $value) || !wp_parse_url($value, PHP_URL_HOST)) throw new InvalidArgumentException();
            return esc_url_raw($value, ['http','https']);
        }
        return sanitize_text_field($value);
    }

    /** Retain unrecognized subfields and untouched HTML exactly, including legacy item keys. */
    public static function apply($schema, $old, array $change)
    {
        if (($change['version'] ?? '') !== self::version($old)) throw new InvalidArgumentException();
        if (is_string($schema)) {
            if (!is_scalar($old)) throw new InvalidArgumentException();
            return self::clean($schema, $change['value'] ?? null);
        }
        $rows = $old === '' ? [] : $old;
        if (!is_array($rows) || !is_array($change['rows'] ?? null)) throw new InvalidArgumentException();
        $out = $seen = [];
        foreach ($change['rows'] as $entry) {
            if (!is_array($entry) || !array_key_exists('source', $entry) || !is_array($entry['changes'] ?? null)) throw new InvalidArgumentException();
            $source = $entry['source'];
            $row = [];
            if ($source !== null) {
                if (!is_string($source) || !is_array($rows[$source] ?? null) || isset($seen[$source])) throw new InvalidArgumentException();
                $seen[$source] = true;
                $row = $rows[$source];
            }
            foreach ($entry['changes'] as $key=>$value) {
                if (!isset($schema[$key]) || !is_scalar($row[$key] ?? '')) throw new InvalidArgumentException();
                $row[$key] = self::clean($schema[$key][1], $value);
            }
            if ($source === null && !array_filter($row, 'strlen')) continue;
            $out['item-'.count($out)] = $row;
        }
        return $out;
    }

    public static function boot(): void
    {
        add_action('add_meta_boxes_product', static function () {
            add_meta_box('btl-catalog', 'محتوای فروشگاه · BTL', static function ($post) {
                self::render('product', (int)$post->ID);
            }, 'product', 'normal');
        });
        add_action('woocommerce_process_product_meta', static function ($id) {
            self::save('product', (int)$id);
        }, 8);
        foreach (array_keys(self::GROUPS) as $tax) {
            if ($tax === 'product') continue;
            add_action($tax.'_edit_form_fields', static function ($term) use ($tax) {
                echo '<tr class="form-field"><th>محتوای فروشگاه · BTL</th><td>';
                self::render($tax, (int)$term->term_id);
                echo '</td></tr>';
            });
            add_action('edited_'.$tax, static function ($id) use ($tax) {
                self::save($tax, (int)$id);
            });
        }
    }

    private static function render(string $scope, int $id): void
    {
        $locked = self::externalEditor();
        if ($locked) echo '<p>پیش‌نمایش سازگاری با JetEngine فعال است. ویرایش با BTL پس از غیرفعال شدن JetEngine در دسترس است.</p>';
        else {
            wp_enqueue_media();
            wp_nonce_field("btl_catalog_{$scope}_{$id}", 'btl_catalog_nonce', false);
        }
        wp_enqueue_script('btl-catalog', plugins_url('catalog-fields.js', __FILE__), [], (string)filemtime(__DIR__.'/catalog-fields.js'), true);
        $kind = $scope === 'product' ? 'post' : 'term';
        foreach (self::GROUPS[$scope] as $key=>[$label,$schema]) {
            $raw = get_metadata($kind, $id, $key, true);
            $value = is_array($schema) && $raw === '' ? [] : $raw;
            echo '<h4>'.esc_html($label).'</h4>';
            if (is_array($schema) ? (!is_array($value) || array_filter($value, static fn($r)=>!is_array($r))) : !is_scalar($value)) {
                echo '<p>ساختار متفاوت است. مقدار قبلی حفظ می‌شود.</p>';
                continue;
            }
            $data = ['schema'=>$schema,'value'=>$value,'version'=>self::version($raw),'locked'=>$locked];
            echo '<div class="btl-catalog-group" data-config="'.esc_attr(wp_json_encode($data)).'">';
            if (!$locked) echo '<input type="hidden" name="btl_catalog['.esc_attr($key).']" value="">';
            echo '</div>';
        }
    }

    private static function save(string $scope, int $id): void
    {
        if (self::externalEditor() || empty($_POST['btl_catalog'])
            || !current_user_can($scope === 'product' ? 'edit_post' : 'edit_term', $id)
            || !wp_verify_nonce((string)($_POST['btl_catalog_nonce'] ?? ''), "btl_catalog_{$scope}_{$id}")) return;
        $kind = $scope === 'product' ? 'post' : 'term';
        $updates = [];
        try {
            foreach (self::GROUPS[$scope] as $key=>[, $schema]) {
                $input = $_POST['btl_catalog'][$key] ?? '';
                if ($input === '') continue;
                $change = is_string($input) ? json_decode(wp_unslash($input), true, 12, JSON_THROW_ON_ERROR) : null;
                if (!is_array($change)) throw new InvalidArgumentException();
                $old = get_metadata($kind, $id, $key, true);
                $new = self::apply($schema, $old, $change);
                if ($new !== $old) $updates[$key] = $new;
            }
        } catch (InvalidArgumentException | JsonException $err) {
            $message = 'محتوای BTL ذخیره نشد. تصویر، پیوند یا نسخه فرم معتبر نیست. صفحه را بازخوانی کنید.';
            if ($kind === 'post') WC_Admin_Meta_Boxes::add_error($message);
            else wp_die(esc_html($message), '', ['back_link'=>true]);
            return;
        }
        foreach ($updates as $key=>$new) update_metadata($kind, $id, $key, wp_slash($new));
        if (!$updates) return;
        if ($kind === 'post') {
            BTL_Invalidation::queueProduct($id, BTL_Invalidation::SCOPE_CONTENT);
        } else {
            BTL_Cache::delete("category_banners_{$id}");
            BTL_Cache::delete("region_flag_{$id}", 'btl_media');
        }
    }
}
