<?php
defined('ABSPATH') || exit;

final class BTL_Delivery_Fields
{
    public const DRAFT = '_btl_delivery_fields_draft_v1';
    public const LIBRARY = 'btl_delivery_field_templates_v1';

    private static function clean($value, int $limit, bool $required = false): string
    {
        if (!is_string($value) || preg_match('/[<>\x00-\x1f]/u', $value)
            || !preg_match('/^.{0,' . $limit . '}$/uD', $value) || ($required && trim($value) === '')) {
            throw new InvalidArgumentException('عنوان، راهنما یا گزینه‌های فیلد معتبر نیست.');
        }
        return trim($value);
    }

    public static function parse(array $rows, array $children): array
    {
        if (count($rows) > 80) throw new InvalidArgumentException('حداکثر ۸۰ تعریف در هر محصول مجاز است.');
        $fields = $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null)
                || !preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $row['id'])
                || !in_array($row['method'] ?? null, ['direct', 'gift'], true)
                || !is_int($row['variation'] ?? null)
                || ($row['variation'] !== 0 && !in_array($row['variation'], $children, true))
                || !in_array($row['type'] ?? null, ['text','digits','select'], true)
                || !is_bool($row['required'] ?? null)) {
                throw new InvalidArgumentException('روش، شناسه، نوع یا متغیر فیلد معتبر نیست.');
            }
            $key = $row['method'].'/'.$row['variation'].'/'.$row['id'];
            if (isset($seen[$key])) throw new InvalidArgumentException('فیلد تکراری در یک روش و متغیر مجاز نیست.');
            $seen[$key] = true;
            $options = [];
            if ($row['type'] === 'select') {
                $values = $row['options'] ?? null;
                if (!is_array($values) || !$values || count($values) > 40) {
                    throw new InvalidArgumentException('برای فهرست بین یک تا ۴۰ گزینه وارد کنید.');
                }
                foreach ($values as $value) {
                    $option = self::clean($value, 60, true);
                    if (in_array($option, $options, true)) throw new InvalidArgumentException('گزینه تکراری است.');
                    $options[] = $option;
                }
            }
            $min = $row['min'] ?? 1;
            $max = $row['max'] ?? 64;
            if (!is_int($min) || !is_int($max) || $min < 1 || $max > 128 || $min > $max) {
                throw new InvalidArgumentException('بازه طول فیلد باید بین ۱ تا ۱۲۸ باشد.');
            }
            $fields[] = [
                'id'=>$row['id'], 'method'=>$row['method'], 'variation'=>$row['variation'],
                'type'=>$row['type'], 'label'=>self::clean($row['label'] ?? '', 60, true),
                'hint'=>self::clean($row['hint'] ?? '', 180), 'required'=>$row['required'],
                'min'=>$min, 'max'=>$max, 'options'=>$options,
            ];
        }
        return $fields;
    }

    public static function resolve(array $fields, string $method, int $variation): array
    {
        $result = [];
        foreach (array_unique([0, $variation]) as $scope) {
            foreach ($fields as $field) {
                if ($field['method'] === $method && $field['variation'] === $scope) {
                    $result[$field['id']] = $field;
                }
            }
        }
        return array_values($result);
    }

    public static function validateValues(array $fields, array $values): array
    {
        $result = [];
        foreach ($fields as $field) {
            $id = $field['id'];
            $value = array_key_exists($id, $values) ? $values[$id] : '';
            unset($values[$id]);
            if ($value === '' && !$field['required']) continue;
            $value = self::clean($value, 128, true);
            if ($field['type'] === 'digits') {
                $value = strtr($value, array_combine(preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY), str_split('01234567890123456789')));
            }
            if ($field['type'] === 'select'
                ? !in_array($value, $field['options'], true)
                : !preg_match('/^'.($field['type'] === 'digits' ? '[0-9]' : '.').'{'.$field['min'].','.$field['max'].'}$/uD', $value)) {
                throw new InvalidArgumentException('مقدار فیلد معتبر نیست.');
            }
            $result[$id] = $value;
        }
        if ($values) throw new InvalidArgumentException('فیلد ناشناخته است.');
        return $result;
    }
}
