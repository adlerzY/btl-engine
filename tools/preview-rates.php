<?php
// php tools/preview-rates.php fields.json page.html
if (PHP_SAPI !== 'cli') exit;
define('ABSPATH', __DIR__ . '/');
require_once __DIR__ . '/../core/RatePreview.php';
try {
    if ($argc !== 3 || !stream_is_local($argv[1]) || !stream_is_local($argv[2]) ||
        !is_file($argv[1]) || !is_file($argv[2])) {
        throw new InvalidArgumentException('Usage: php tools/preview-rates.php fields.json page.html');
    }
    $fields = json_decode(file_get_contents($argv[1], false, null, 0, 65537), true, 16, JSON_THROW_ON_ERROR);
    $results = BTL_Rate_Preview::extract(file_get_contents($argv[2], false, null, 0, 2097153), $fields);
    echo json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
    exit(array_column($results, 'error') ? 1 : 0);
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(2);
}
