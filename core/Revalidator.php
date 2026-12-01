<?php
defined('ABSPATH') || exit;

final class BTL_Revalidator
{
    private const GROUP = 'btl';
    private const LEGACY_CACHE_KEY = 'btl_revalidate_tags';
    private const LOCK_OPTION = 'btl_revalidate_lock_v2';
    private const FALLBACK_OPTION = 'btl_revalidate_queue_fallback_v2';
    private const FAILED_OPTION = 'btl_revalidate_failed_tags_v2';
    private const QUEUE_TTL = 3600;
    private const FAILED_TTL = 86400;
    private const BATCH_SIZE = 1000;
    private const MAX_QUEUE_SIZE = 20000;
    private const MAX_RETRIES = 3;
    private const FLUSH_DELAY = 15;
    private const NEXT_BATCH_DELAY = 5;
    private const RETRY_DELAY = 60;
    private const CLAIM_LEASE = 120;
    private const LAST_ERROR_OPTION = 'btl_revalidate_last_error';
    private const LAST_OK_OPTION = 'btl_revalidate_last_ok';

    private static bool $flushScheduledThisRequest = false;
    private static bool $tableReady = false;

    public static function boot(): void
    {
        add_action('btl_revalidate_flush', [self::class, 'flush'], 10);
    }

    private static function queue_stats(): array
    {
        $out = [
            'pending' => 0,
            'claimed' => 0,
            'failed' => 0,
            'oldest' => 0,
            'configured' => self::is_configured(),
        ];

        global $wpdb;
        $table = self::table();
        $exists = $wpdb->get_var($wpdb->prepare(
            'SHOW TABLES LIKE %s',
            $wpdb->esc_like($table)
        ));

        if ($exists !== $table) {
            $fallback = get_option(self::FALLBACK_OPTION, []);
            $legacy = get_transient(self::LEGACY_CACHE_KEY);
            $failed = get_option(self::FAILED_OPTION, []);

            $pendingTags = array_merge(
                is_array($fallback) ? self::normalize_tags($fallback) : [],
                is_array($legacy) ? self::normalize_tags($legacy) : []
            );
            $out['pending'] = count(array_unique($pendingTags));
            $out['failed'] = is_array($failed) ? count(self::normalize_tags($failed)) : 0;
            return $out;
        }
    public static function stats(): array
    {
        $out = self::queue_stats();
        $error = get_option(self::LAST_ERROR_OPTION, []);
        $out['lastError'] = is_array($error) && $error ? $error : null;
        $out['lastOkAt'] = (int) get_option(self::LAST_OK_OPTION, 0);
        return $out;
    }

        self::$tableReady = true;
        $rows = $wpdb->get_results("SELECT state, COUNT(*) AS c, MIN(created_at) AS o FROM {$table} GROUP BY state");

        foreach ($rows ?: [] as $row) {
            $state = (string) $row->state;
            if (array_key_exists($state, $out)) {
                $out[$state] = (int) $row->c;
            }
            $oldest = (int) $row->o;
            if ($oldest > 0 && ($out['oldest'] === 0 || $oldest < $out['oldest'])) {
                $out['oldest'] = $oldest;
            }
        }

        return $out;
    }

    public static function queue(array $tags): void
    {
        if (!self::enqueue($tags)) {
            return;
        }

        if (self::$flushScheduledThisRequest) {
            return;
        }

        self::$flushScheduledThisRequest = true;
        self::schedule_flush(self::FLUSH_DELAY);
    }

    /**
     * Idempotent temporary schema installation. Move this to Migrations.php later.
     */
    public static function install_queue_table(): void
    {
        if (self::$tableReady) {
            return;
        }

        global $wpdb;
        $table = self::table();

        if (!function_exists('dbDelta')) {
            require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        }

        $sql = "CREATE TABLE {$table} (
            tag varchar(191) NOT NULL,
            state varchar(12) NOT NULL DEFAULT 'pending',
            claim_token varchar(64) NULL,
            lease_until bigint unsigned NOT NULL DEFAULT 0,
            attempts smallint unsigned NOT NULL DEFAULT 0,
            available_at bigint unsigned NOT NULL DEFAULT 0,
            created_at bigint unsigned NOT NULL DEFAULT 0,
            updated_at bigint unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY  (tag),
            KEY state_available (state, available_at),
            KEY claim_lease (claim_token, lease_until)
        ) {$wpdb->get_charset_collate()} ENGINE=InnoDB;";

        try {
            dbDelta($sql);
            $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
            if ($exists !== $table) {
                throw new RuntimeException('queue table was not created');
            }
            self::$tableReady = true;

            $legacy = get_transient(self::LEGACY_CACHE_KEY);
            if (is_array($legacy) && $legacy && self::enqueue($legacy)) {
                delete_transient(self::LEGACY_CACHE_KEY);
            }

            $fallback = get_option(self::FALLBACK_OPTION, []);
            if (is_array($fallback) && $fallback && self::enqueue($fallback)) {
                self::compare_option_array(self::FALLBACK_OPTION, $fallback, []);
            }
        } catch (Throwable $e) {
            BTL_Helpers::logger('Revalidator: queue table installation failed — ' . $e->getMessage());
        }
    }

    private static function table(): string
    {
        global $wpdb;
        return $wpdb->prefix . 'btl_revalidate_queue';
    }

    private static function ensure_table(): bool
    {
        if (!self::$tableReady) {
            self::install_queue_table();
        }

        return self::$tableReady;
    }

    private static function normalize_tags(array $tags): array
    {
        return array_values(array_unique(array_filter(
            array_map(static fn($tag): string => trim((string) $tag), $tags),
            static fn(string $tag): bool => $tag !== ''
        )));
    }

    private static function enqueue(array $tags, bool $prepend = false): bool
    {
        $tags = self::normalize_tags($tags);
        if (!$tags) {
            return false;
        }

        if (!self::ensure_table()) {
            // Options are the durable emergency fallback if the temporary table
            // cannot be installed. The CAS loop prevents lost concurrent writes.
            return self::enqueue_fallback($tags, $prepend);
        }

        global $wpdb;
        $now = time();
        $wpdb->query('START TRANSACTION');

        try {
            foreach ($tags as $tag) {
                if ($wpdb->query($wpdb->prepare(
                    "INSERT INTO " . self::table() . "
                        (tag, state, claim_token, lease_until, attempts, available_at, created_at, updated_at)
                     VALUES (%s, 'pending', NULL, 0, 0, %d, %d, %d)
                     ON DUPLICATE KEY UPDATE
                        attempts = IF(state='failed', 0, attempts),
                        claim_token = IF(state IN ('failed','claimed'), NULL, claim_token),
                        lease_until = IF(state IN ('failed','claimed'), 0, lease_until),
                        state = IF(state IN ('failed','claimed'), 'pending', state),
                        updated_at = VALUES(updated_at),
                        available_at = LEAST(available_at, VALUES(available_at))",
                    $tag,
                    $now,
                    $now,
                    $now
                )) === false) {
                    throw new RuntimeException('queue insert failed');
                }
            }

            $count = (int) $wpdb->get_var(
                "SELECT COUNT(*) FROM " . self::table() . " WHERE state IN ('pending','claimed')"
            );

            if ($count > self::MAX_QUEUE_SIZE) {
                BTL_Helpers::logger(sprintf(
                    'Revalidator: queue overflow (%d), collapsing pending tags to controlled catalog tags.',
                    $count
                ));
                if ($wpdb->query("DELETE FROM " . self::table() . " WHERE state='pending'") === false) {
                    throw new RuntimeException('queue collapse failed');
                }
                foreach (['products', 'home-featured', 'home-latest'] as $tag) {
                    if ($wpdb->query($wpdb->prepare(
                        "INSERT INTO " . self::table() . "
                            (tag,state,claim_token,lease_until,attempts,available_at,created_at,updated_at)
                         VALUES (%s,'pending',NULL,0,0,%d,%d,%d)
                         ON DUPLICATE KEY UPDATE state='pending',claim_token=NULL,lease_until=0,attempts=0,available_at=VALUES(available_at),updated_at=VALUES(updated_at)",
                        $tag, $now, $now, $now
                    )) === false) {
                        throw new RuntimeException('queue collapse insert failed');
                    }
                }
            }

            $wpdb->query('COMMIT');
            return true;
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK');
            BTL_Helpers::logger('Revalidator: queue insert failed — ' . $e->getMessage());
            return false;
        }
    }

    private static function enqueue_fallback(array $tags, bool $prepend = false): bool
    {
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $current = get_option(self::FALLBACK_OPTION, []);
            $current = is_array($current) ? self::normalize_tags($current) : [];
            $next = $prepend
                ? array_values(array_unique(array_merge($tags, $current)))
                : array_values(array_unique(array_merge($current, $tags)));
            if (count($next) > self::MAX_QUEUE_SIZE) {
                $next = ['products', 'home-featured', 'home-latest'];
            }

            if (self::compare_option_array(self::FALLBACK_OPTION, $current, $next)) {
                return true;
            }
        }

        BTL_Helpers::logger('Revalidator: durable fallback queue CAS retries exhausted.');
        return false;
    }

    private static function fallback_batch(): array
    {
        $queued = get_option(self::FALLBACK_OPTION, []);
        return is_array($queued) ? array_slice(self::normalize_tags($queued), 0, self::BATCH_SIZE) : [];
    }

    private static function remove_fallback(array $batch): void
    {
        for ($attempt = 0; $attempt < 8; $attempt++) {
            $current = get_option(self::FALLBACK_OPTION, []);
            $current = is_array($current) ? self::normalize_tags($current) : [];
            $next = array_values(array_diff($current, $batch));
            if (self::compare_option_array(self::FALLBACK_OPTION, $current, $next)) {
                return;
            }
        }
    }

    private static function compare_option_array(string $name, array $old, array $new): bool
    {
        global $wpdb;
        $oldRaw = maybe_serialize($old);
        $newRaw = maybe_serialize($new);
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->options} SET option_value=%s
              WHERE option_name=%s AND option_value=%s",
            $newRaw,
            $name,
            $oldRaw
        ));

        if ($updated === 1) {
            wp_cache_delete($name, 'options');
            return true;
        }

        if ($old === [] && add_option($name, $new, '', 'no')) {
            return true;
        }

        return false;
    }

    private static function schedule_flush(int $delay, bool $force = false): void
    {
        if (!function_exists('as_schedule_single_action')) {
            $timestamp = wp_next_scheduled('btl_revalidate_flush');
            if ($force || !$timestamp) {
                if ($timestamp && $force) wp_unschedule_event($timestamp, 'btl_revalidate_flush');
                wp_schedule_single_event(time() + max(1, $delay), 'btl_revalidate_flush');
            }
            return;
        }

        if (
            !$force &&
            function_exists('as_has_scheduled_action') &&
            as_has_scheduled_action('btl_revalidate_flush', [], self::GROUP)
        ) {
            return;
        }

        as_schedule_single_action(
            time() + max(1, $delay),
            'btl_revalidate_flush',
            [],
            self::GROUP
        );
    }

    public static function flush(): void
    {
        $token = self::acquire_lock();
        if ($token === null) {
            // A live owner may die after this action starts. Leave a durable retry
            // action rather than assuming its finally block will run.
            self::schedule_flush(30);
            return;
        }

        $reschedule_in = 0;

        try {
            if (!self::is_configured()) {
                $reschedule_in = self::has_pending() ? 300 : 0;
                BTL_Helpers::logger(
                    'Revalidator: NEXTJS_API_URL or REVALIDATION_SECRET is not configured; tags remain queued.'
                );
                return;
            }

            $table_available = self::ensure_table();
            $batch = $table_available
                ? self::claim_batch($token)
                : self::fallback_batch();
            if (!$batch) {
                $reschedule_in = self::has_pending() ? self::RETRY_DELAY : 0;
                return;
            }

            $result = self::send($batch);
            if (!$table_available) {
                if ($result['ok']) {
                    self::remove_fallback($batch);
                    $reschedule_in = self::has_pending() ? self::NEXT_BATCH_DELAY : 0;
                } else {
                    $reschedule_in = self::RETRY_DELAY;
                }
                return;
            }
            $failed = self::normalize_tags((array) ($result['failed'] ?? []));
            $failed = array_values(array_intersect($batch, $failed));

            if ($result['ok']) {
                self::delete_claimed($token);
                $reschedule_in = self::has_pending() ? self::NEXT_BATCH_DELAY : 0;
                return;
            }

            if ((int) ($result['code'] ?? 0) === 429) {
                self::release_claimed($token, self::RETRY_DELAY, false, $batch);
                $reschedule_in = max(
                    self::RETRY_DELAY,
                    min(600, (int) ($result['retry_after'] ?? 0))
                );
                BTL_Helpers::logger(sprintf(
                    'Revalidator: frontend rate limit; retrying in %d seconds.',
                    $reschedule_in
                ));
                return;
            }

            self::release_claimed($token, self::RETRY_DELAY, true, $failed);
            if ($failed) {
                self::remember_failed_tags($failed);
                $reschedule_in = self::RETRY_DELAY;
            } else {
                $reschedule_in = self::has_pending() ? self::NEXT_BATCH_DELAY : 0;
            }
        } finally {
            self::release_lock($token);
            self::$flushScheduledThisRequest = false;

            if ($reschedule_in > 0) {
                self::schedule_flush($reschedule_in, true);
            }
        }
    }

    private static function claim_batch(string $token): array
    {
        if (!self::ensure_table()) {
            return [];
        }

        global $wpdb;
        $now = time();
        $lease = $now + self::CLAIM_LEASE;
        $table = self::table();

        $wpdb->query('START TRANSACTION');
        try {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT tag FROM {$table}
                 WHERE available_at <= %d
                   AND (state = 'pending' OR state = 'failed' OR (state = 'claimed' AND lease_until < %d))
                 ORDER BY created_at ASC, tag ASC
                 LIMIT %d
                 FOR UPDATE",
                $now,
                $now,
                self::BATCH_SIZE
            ));

            if (!$rows) {
                $wpdb->query('COMMIT');
                return [];
            }

            $tags = array_values(array_filter(array_map(
                static fn($row): string => (string) ($row->tag ?? ''),
                $rows
            )));
            $placeholders = implode(',', array_fill(0, count($tags), '%s'));
            $args = array_merge([$token, $lease, $now], $tags);

            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE {$table}
                    SET state='claimed', attempts=IF(state='failed', 0, attempts),
                        claim_token=%s, lease_until=%d, updated_at=%d
                  WHERE tag IN ({$placeholders})
                    AND (state = 'pending' OR state = 'failed' OR (state = 'claimed' AND lease_until < %d))",
                array_merge($args, [$now])
            ));

            if ($updated !== count($tags)) {
                $wpdb->query('ROLLBACK');
                return [];
            }

            $wpdb->query('COMMIT');
            return $tags;
        } catch (Throwable $e) {
            $wpdb->query('ROLLBACK');
            BTL_Helpers::logger('Revalidator: claim failed — ' . $e->getMessage());
            return [];
        }
    }

    private static function delete_claimed(string $token): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "DELETE FROM " . self::table() . " WHERE state='claimed' AND claim_token=%s",
            $token
        ));
    }

    private static function release_claimed(string $token, int $delay, bool $countAttempt, array $failedTags = []): void
    {
        global $wpdb;
        $now = time();
        $table = self::table();

        if (!$countAttempt) {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$table}
                    SET state='pending', claim_token=NULL, lease_until=0,
                        available_at=%d, updated_at=%d
                  WHERE state='claimed' AND claim_token=%s",
                $now + max(1, $delay),
                $now,
                $token
            ));
            return;
        }

        $failedTags = self::normalize_tags($failedTags);

        if (!$failedTags) {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$table}
                    SET state=IF(attempts+1 >= %d, 'failed', 'pending'),
                        available_at=IF(attempts+1 >= %d, %d, %d),
                        claim_token=NULL, lease_until=0, updated_at=%d,
                        attempts=attempts+1
                  WHERE state='claimed' AND claim_token=%s",
                self::MAX_RETRIES,
                self::MAX_RETRIES,
                $now + HOUR_IN_SECONDS,
                $now + max(1, $delay),
                $now,
                $token
            ));
            return;
        }

        $placeholders = implode(',', array_fill(0, count($failedTags), '%s'));

        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$table}
              WHERE state='claimed' AND claim_token=%s AND tag NOT IN ({$placeholders})",
            array_merge([$token], $failedTags)
        ));

        $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
                SET state=IF(attempts+1 >= %d, 'failed', 'pending'),
                    available_at=IF(attempts+1 >= %d, %d, %d),
                    claim_token=NULL, lease_until=0, updated_at=%d,
                    attempts=attempts+1
              WHERE state='claimed' AND claim_token=%s AND tag IN ({$placeholders})",
            array_merge([
                self::MAX_RETRIES,
                self::MAX_RETRIES,
                $now + HOUR_IN_SECONDS,
                $now + max(1, $delay),
                $now,
                $token,
            ], $failedTags)
        ));
    }

    private static function has_pending(): bool
    {
        if (!self::ensure_table()) {
            $fallback = get_option(self::FALLBACK_OPTION, []);
            return is_array($fallback) && (bool) $fallback;
        }

        global $wpdb;
        $now = time();
        return (bool) $wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM " . self::table() . "
             WHERE available_at <= %d
               AND (state='pending' OR state='failed' OR (state='claimed' AND lease_until < %d))
             LIMIT 1",
            $now,
            $now
        ));
    }

    private static function acquire_lock(): ?string
    {
        global $wpdb;
        $token = wp_generate_password(48, false, false);
        $raw = wp_json_encode(['token' => $token, 'expires_at' => time() + 300]);

        if (add_option(self::LOCK_OPTION, $raw, '', 'no')) {
            return $token;
        }

        $existingRaw = get_option(self::LOCK_OPTION, null);
        $existing = is_string($existingRaw) ? json_decode($existingRaw, true) : null;
        if (is_array($existing) && (int) ($existing['expires_at'] ?? 0) > time()) {
            return null;
        }

        if (is_string($existingRaw) && $existingRaw !== '') {
            $deleted = $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name=%s AND option_value=%s",
                self::LOCK_OPTION,
                $existingRaw
            ));
            if (!$deleted) {
                return null;
            }
            wp_cache_delete(self::LOCK_OPTION, 'options');
        }

        return add_option(self::LOCK_OPTION, $raw, '', 'no') ? $token : null;
    }

    private static function release_lock(string $token): void
    {
        global $wpdb;
        $raw = get_option(self::LOCK_OPTION, null);
        $lock = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($lock) || ($lock['token'] ?? '') !== $token) {
            return;
        }

        $deleted = $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name=%s AND option_value=%s",
            self::LOCK_OPTION,
            $raw
        ));
        if ($deleted) {
            wp_cache_delete(self::LOCK_OPTION, 'options');
        }
    }

    private static function remember_failed_tags(array $tags): void
    {
        $tags = self::normalize_tags($tags);
        if (!$tags) {
            return;
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $old = get_option(self::FAILED_OPTION, null);
            $oldTags = is_array($old) ? self::normalize_tags($old) : [];
            $newTags = array_values(array_unique(array_merge($oldTags, $tags)));

            if ($old === null) {
                if (add_option(self::FAILED_OPTION, $newTags, '', 'no')) {
                    return;
                }
                continue;
            }

            global $wpdb;
            $updated = $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET option_value=%s
                  WHERE option_name=%s AND option_value=%s",
                maybe_serialize($newTags),
                self::FAILED_OPTION,
                maybe_serialize($old)
            ));
            if ($updated === 1) {
                return;
            }
        }
    }

    private static function is_configured(): bool
    {
        return defined('NEXTJS_API_URL')
            && NEXTJS_API_URL !== ''
            && self::get_secret() !== '';
    }

    private static function get_secret(): string
    {
        if (defined('REVALIDATION_SECRET') && REVALIDATION_SECRET !== '') {
            return (string) REVALIDATION_SECRET;
        }
        if (defined('NEXTJS_REVALIDATE_SECRET') && NEXTJS_REVALIDATE_SECRET !== '') {
            return (string) NEXTJS_REVALIDATE_SECRET;
        }
        return '';
    }

    /** @return array{ok:bool,failed:array<int,string>,code:int,retry_after:int} */
    private static function send(array $tags): array
    {
        if (!$tags) {
            return ['ok' => true, 'failed' => [], 'code' => 0, 'retry_after' => 0];
        }

        if (!self::is_configured()) {
            self::record_error(-1, 'NEXTJS_API_URL یا REVALIDATION_SECRET در wp-config.php تنظیم نشده است.');
            return ['ok' => false, 'failed' => $tags, 'code' => 0, 'retry_after' => 0];
        }

        $response = wp_remote_post(NEXTJS_API_URL, [
            'timeout' => 15,
            'blocking' => true,
            'headers' => [
                'Content-Type' => 'application/json',
                'x-revalidate-secret' => self::get_secret(),
            ],
            'body' => wp_json_encode(['tag' => array_values($tags)]),
        ]);

        if (is_wp_error($response)) {
            self::record_error(0, $response->get_error_message());
            BTL_Helpers::logger('Revalidator: transport error — ' . $response->get_error_message());
            return ['ok' => false, 'failed' => $tags, 'code' => 0, 'retry_after' => 0];
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        if ($code < 200 || $code >= 300) {
            self::record_error($code, (string) $body);
            $decoded = json_decode($body, true);
            $failed = is_array($decoded['failed'] ?? null)
                ? self::normalize_tags($decoded['failed'])
                : $tags;

            BTL_Helpers::logger(sprintf('Revalidator: HTTP %d — %s', $code, mb_substr((string) $body, 0, 300)));
            return [
                'ok' => false,
                'failed' => $failed,
                'code' => $code,
                'retry_after' => (int) wp_remote_retrieve_header($response, 'retry-after'),
            ];
        }

        update_option(self::LAST_OK_OPTION, time(), false);
        delete_option(self::LAST_ERROR_OPTION);

        return ['ok' => true, 'failed' => [], 'code' => $code, 'retry_after' => 0];
    }

    private static function record_error(int $code, string $detail): void
    {
        $detail = mb_substr(trim(wp_strip_all_tags($detail)), 0, 200);
        update_option(self::LAST_ERROR_OPTION, [
            'at' => time(),
            'code' => $code,
            'message' => self::explain($code, $detail),
            'detail' => $detail,
        ], false);
    }

    private static function explain(int $code, string $detail): string
    {
        if ($code < 0) {
            return $detail;
        }
        if ($code === 0) {
            return 'ارتباط با سایت برقرار نشد' . ($detail !== '' ? ' (' . $detail . ')' : '') . ' — آدرس NEXTJS_API_URL و دسترسی شبکه سرور را بررسی کن.';
        }
        if ($code === 401) {
            return 'کلید رد شد (۴۰۱): REVALIDATION_SECRET در wp-config.php با مقدار همان متغیر در env سایت Next یکی نیست.';
        }
        if ($code === 403) {
            return 'درخواست توسط فایروال یا Cloudflare رد شد (۴۰۳): برای مسیر /api/revalidate قانون Allow بساز یا IP سرور وردپرس را مجاز کن.';
        }
        if ($code === 404) {
            return 'آدرس اشتباه است (۴۰۴): NEXTJS_API_URL باید دقیقاً آدرس کامل /api/revalidate باشد.';
        }
        if ($code === 405 || ($code >= 300 && $code < 400)) {
            return 'آدرس ریدایرکت می‌شود (کد ' . $code . '): آدرس نهایی را با https و دامنه درست و بدون ریدایرکت در NEXTJS_API_URL بگذار.';
        }
        if ($code === 413) {
            return 'تعداد تگ‌ها در یک درخواست زیاد بود (۴۱۳).';
        }
        if ($code === 429) {
            return 'سایت درخواست‌ها را موقتاً محدود کرد (۴۲۹)؛ خودکار دوباره تلاش می‌شود.';
        }
        if ($code >= 500) {
            return 'خطای داخلی سایت Next (کد ' . $code . '): لاگ سرور Next را ببین.';
        }

        return 'پاسخ نامعتبر از سایت (کد ' . $code . ').';
    }

    public static function ping(): array
    {
        if (!self::is_configured()) {
            return ['ok' => false, 'message' => 'NEXTJS_API_URL یا REVALIDATION_SECRET در wp-config.php تنظیم نشده است.'];
        }

        $result = self::send(['btl-connection-test']);
        if (!empty($result['ok'])) {
            return ['ok' => true, 'message' => 'اتصال به سایت برقرار است و کلید معتبر است.'];
        }

        $error = get_option(self::LAST_ERROR_OPTION, []);
        return [
            'ok' => false,
            'message' => is_array($error) && !empty($error['message']) ? (string) $error['message'] : 'اتصال برقرار نشد.',
        ];
    }

    public static function due_work(): bool
    {
        return self::is_configured() && self::has_pending();
    }

    public static function retry_failed(): int
    {
        global $wpdb;

        if (!self::ensure_table()) {
            return 0;
        }

        $now = time();
        $count = (int) $wpdb->query($wpdb->prepare(
            "UPDATE " . self::table() . "
                SET state='pending', attempts=0, claim_token=NULL, lease_until=0, available_at=%d, updated_at=%d
              WHERE state='failed'",
            $now,
            $now
        ));

        if ($count > 0) {
            self::schedule_flush(5, true);
        }

        return $count;
    }

    public static function purge_failed(int $olderThanSeconds = 21600): int
    {
        global $wpdb;

        if (!self::ensure_table()) {
            return 0;
        }

        return (int) $wpdb->query($wpdb->prepare(
            "DELETE FROM " . self::table() . " WHERE state='failed' AND updated_at < %d",
            time() - max(60, $olderThanSeconds)
        ));
    }
function btl_queue_revalidation(array $tags): void
{
    BTL_Revalidator::queue($tags);
}
