<?php
defined('ABSPATH') || exit;

/** Offline dry run only. Does not fetch, schedule or publish rates. */
final class BTL_Rate_Preview
{
    public static function extract(string $html, array $fields): array
    {
        if ($html === '' || strlen($html) > 2097152 || !preg_match('//u', $html) || !$fields || count($fields) > 50) {
            throw new InvalidArgumentException('invalid_input');
        }

        $doc = new DOMDocument();
        if (!$doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new InvalidArgumentException('invalid_html');
        }
        $xpath = new DOMXPath($doc);
        $results = [];
        foreach ($fields as $id => $config) {
            try {
                $results[$id] = self::read($xpath, (array)$config);
            } catch (InvalidArgumentException $e) {
                $results[$id] = ['error' => $e->getMessage()];
            }
        }
        return $results;
    }

    private static function read(DOMXPath $xpath, array $config): array
    {
        $unit = $config['unit'] ?? '';
        if (!in_array($unit, ['ریال', 'تومان'], true)) throw new InvalidArgumentException('invalid_unit');
        $paths = $config['paths'] ?? [];
        if (!is_array($paths) || !$paths || count($paths) > 4) throw new InvalidArgumentException('invalid_paths');
        foreach (array_values($paths) as $index => $path) {
            if (!is_string($path) || strlen($path) > 512 || !str_starts_with($path, '//')) {
                throw new InvalidArgumentException('invalid_xpath');
            }
            $nodes = @$xpath->query($path);
            if ($nodes === false) throw new InvalidArgumentException('invalid_xpath');
            if (!$nodes->length) continue;
            if ($nodes->length !== 1) throw new InvalidArgumentException('ambiguous');
            $node = $nodes->item(0);
            if (!$node instanceof DOMElement) throw new InvalidArgumentException('invalid_element');
            $raw = trim($node->textContent);
            $number = strtr($raw, [
                '۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9',
                '٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9',
                '٬'=>',','٫'=>'.','،'=>',',
            ]);
            if (!preg_match('/^([0-9]+|[0-9]{1,3}(?:,[0-9]{3})+)([.][0-9]{1,4})?\s*(ریال|تومان)$/uD', $number, $parts)) {
                throw new InvalidArgumentException('invalid_value');
            }
            if ($parts[3] !== $unit) throw new InvalidArgumentException('unit_mismatch');
            $value = (float)(str_replace(',', '', $parts[1]) . ($parts[2] ?? ''));
            $toman = $unit === 'ریال' ? $value / 10 : $value;
            if (!is_finite($toman) || $toman <= 0 || $toman > 999999999999) throw new InvalidArgumentException('out_of_range');
            $previous = $config['previousToman'] ?? null;
            $limit = $config['maxChangePercent'] ?? null;
            if ($previous !== null || $limit !== null) {
                if (!is_numeric($previous) || !is_finite((float)$previous) || $previous <= 0 ||
                    !is_numeric($limit) || !is_finite((float)$limit) || $limit < 0 ||
                    abs($toman - $previous) * 100 > $previous * $limit) {
                    throw new InvalidArgumentException('check_change');
                }
            }
            return ['raw' => $raw, 'toman' => $toman, 'pathIndex' => $index];
        }
        throw new InvalidArgumentException('not_found');
    }
}
