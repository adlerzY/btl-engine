<?php
defined('ABSPATH') || exit;

final class BTL_Field_Editor
{
    public static function boot(): void
    {
        add_action('add_meta_boxes_product', static function () {
            add_meta_box('btl-fields', 'طراحی فرم تحویل · پیش‌نویس', [self::class,'render'], 'product', 'normal');
        });
        add_action('woocommerce_process_product_meta', [self::class,'save'], 35);
    }

    private static function children(int $id): array
    {
        $product = wc_get_product($id);
        return $product && $product->is_type('variable') ? array_map('intval', $product->get_children()) : [];
    }

    public static function render(WP_Post $post): void
    {
        $id = (int)$post->ID;
        $draft = get_post_meta($id, BTL_Delivery_Fields::DRAFT, true);
        $fields = is_array($draft) ? $draft : [];
        $data = [
            'fields'=>$fields, 'children'=>self::children($id),
            'version'=>BTL_Catalog_Fields::version($draft),
            'library'=>array_values(get_option(BTL_Delivery_Fields::LIBRARY, [])),
            'canShare'=>current_user_can('manage_woocommerce'),
        ];
        wp_enqueue_script('btl-field-editor', plugins_url('field-editor.js', __FILE__), [], (string)filemtime(__DIR__.'/field-editor.js'), true);
        wp_nonce_field('btl_fields_'.$id, 'btl_fields_nonce', false);
        ?>
        <p>این فرم فقط برای طراحی و پیش‌نمایش است و هنوز در خرید نمایش داده نمی‌شود. اطلاعات واقعی مشتری یا رمز را وارد نکنید.</p>
        <p>برای هر روش، فیلدهای عمومی به همه متغیرها می‌رسند. برای تغییر یک فیلد، متغیر را انتخاب و «شخصی‌سازی» را بزنید. ذخیره با به‌روزرسانی محصول انجام می‌شود.</p>
        <input type="hidden" name="btl_fields_payload" id="btl-fields-payload" value="">
        <div id="btl-fields-editor" data-config="<?php echo esc_attr(wp_json_encode($data)); ?>"></div>
        <?php
    }

    public static function save(int $id): void
    {
        $raw = $_POST['btl_fields_payload'] ?? '';
        if (!$raw || !is_string($raw) || !current_user_can('edit_post', $id)
            || !wp_verify_nonce((string)($_POST['btl_fields_nonce'] ?? ''), 'btl_fields_'.$id)) return;
        try {
            $data = json_decode(wp_unslash($raw), true, 10, JSON_THROW_ON_ERROR);
            if (!is_array($data['fields'] ?? null) || !is_array($data['share'] ?? null)) {
                throw new InvalidArgumentException('فرم ناقص است.');
            }
            $draft = get_post_meta($id, BTL_Delivery_Fields::DRAFT, true);
            if (($data['version'] ?? '') !== BTL_Catalog_Fields::version($draft)) {
                throw new InvalidArgumentException('پیش‌نویس تغییر کرده است. صفحه را دوباره بارگذاری کنید.');
            }
            $fields = BTL_Delivery_Fields::parse($data['fields'], self::children($id));
            $library = get_option(BTL_Delivery_Fields::LIBRARY, []);
            if ($data['share'] && current_user_can('manage_woocommerce')) {
                foreach ($fields as $index => $field) {
                    if (!in_array($index, $data['share'], true)) continue;
                    unset($field['variation'], $field['method']);
                    $library[hash('sha256', wp_json_encode($field))] = $field;
                }
                if (count($library) > 200) throw new InvalidArgumentException('ظرفیت کتابخانه به ۲۰۰ فیلد رسیده است.');
                update_option(BTL_Delivery_Fields::LIBRARY, $library, false);
            }
            update_post_meta($id, BTL_Delivery_Fields::DRAFT, wp_slash($fields));
        } catch (InvalidArgumentException | JsonException $e) {
            WC_Admin_Meta_Boxes::add_error('پیش‌نویس فرم تحویل ذخیره نشد. ' . $e->getMessage());
        }
    }
}
