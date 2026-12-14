<?php
// Only print known fields from the requested order. Never echo log lines.
if (PHP_SAPI !== 'cli' && !defined('BTL_WASM_TEST')) exit;

function btl_delivery_timeline(iterable $lines, int $orderId): array
{
    $events = [];
    $prefix = '[BTL] delivery ';
    $allowed = [
        'callback', 'verify_response', 'verified', 'reconcile_requested', 'reconcile_start',
        'complete_start', 'lock_busy', 'wc_payment_start', 'wc_payment_done', 'retry_requested',
        'item_lock_busy', 'assignment_start', 'reservation_failed', 'assignment_end',
        'fulfillment_checked', 'status_read',
    ];
    foreach ($lines as $line) {
        $at = strpos($line, $prefix);
        if ($at === false) continue;
        $event = json_decode(substr($line, $at + strlen($prefix)), true, 4);
        if (($event['order'] ?? null) !== $orderId || !is_int($event['utc_ms'] ?? null)
            || !in_array($event['event'] ?? null, $allowed, true)) continue;
        $row = ['utc_ms' => $event['utc_ms'], 'event' => $event['event']];
        foreach (['request_ms','attempt','delay_s','item','assigned','needed','reserved','ok'] as $key) {
            if (is_int($event[$key] ?? null)) $row[$key] = $event[$key];
        }
        $events[] = $row;
    }
    usort($events, static fn($a, $b) => $a['utc_ms'] <=> $b['utc_ms']);
    foreach ($events as $i => $row) {
        $events[$i]['elapsed_ms'] = $row['utc_ms'] - $events[0]['utc_ms'];
        $events[$i]['gap_ms'] = $row['utc_ms'] - ($events[$i - 1]['utc_ms'] ?? $row['utc_ms']);
    }
    return $events;
}

if (defined('BTL_WASM_TEST') || defined('BTL_TIMELINE_TEST')) return;
if ($argc !== 3 || !preg_match('/^[1-9][0-9]*$/D', $argv[1])
    || !stream_is_local($argv[2]) || !is_file($argv[2]) || !is_readable($argv[2])) {
    fwrite(STDERR, "Usage: php tools/delivery-timeline.php ORDER_ID local.log" . PHP_EOL);
    exit(2);
}
$rows = btl_delivery_timeline(new SplFileObject($argv[2]), (int)$argv[1]);
echo json_encode($rows, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
exit($rows ? 0 : 1);
