<?php
defined('ABSPATH') || exit;


function btl_sandbox_no_store_headers(): array
{
    return [
        'Cache-Control' => 'private, no-store, max-age=0',
        'CDN-Cache-Control' => 'no-store',
        'Cloudflare-CDN-Cache-Control' => 'no-store',
        'Vercel-CDN-Cache-Control' => 'no-store',
    ];
}

function btl_is_sandbox_graphql_path(): bool
{
    return explode('?', $_SERVER['REQUEST_URI'] ?? '', 2)[0] === '/btl-sandbox-graphql';
}

if (btl_is_sandbox_graphql_path()) {
    // WooCommerce can open a session before WPGraphQL starts executing the request.
    add_filter('woocommerce_session_handler', static function (): string {
        return BTL_Sandbox_Woo_Session::class;
    }, PHP_INT_MAX);
}

function btl_is_sandbox_read(bool $activate = false): bool
{
    static $active = false;
    if ($activate) $active = true;
    return $active;
}

add_filter('graphql_is_graphql_http_request', static function ($isGraphQL) {
    return $isGraphQL || btl_is_sandbox_graphql_path();
});

add_filter('graphql_response_headers_to_send', static function (array $headers): array {
    if (!btl_is_sandbox_graphql_path() && !isset($_SERVER['HTTP_X_BTL_STAGING'])) return $headers;
    foreach (btl_sandbox_no_store_headers() as $key => $value) {
        foreach (array_keys($headers) as $existing) {
            if (strcasecmp($key, $existing) === 0) unset($headers[$existing]);
        }
        $headers[$key] = $value;
    }
    if (btl_is_sandbox_read()) $headers['X-BTL-Sandbox-Response'] = $_SERVER['HTTP_X_BTL_SANDBOX_REQUEST'];
    return $headers;
}, PHP_INT_MAX);

function btl_start_sandbox_graphql(): void
{
    if (!btl_is_sandbox_graphql_path() && !isset($_SERVER['HTTP_X_BTL_STAGING'])) return;

    $secret = defined('BTL_STAGING_SHARED_SECRET') ? (string) BTL_STAGING_SHARED_SECRET : '';
    if (!btl_is_sandbox_graphql_path() || !defined('BTL_SANDBOX_ENABLED') || BTL_SANDBOX_ENABLED !== true ||
        strlen($secret) < 32 || !hash_equals($secret, (string) ($_SERVER['HTTP_X_BTL_STAGING'] ?? '')) ||
        !wp_is_uuid((string) ($_SERVER['HTTP_X_BTL_SANDBOX_REQUEST'] ?? ''), 4) ||
        ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || get_current_user_id() !== 0 ||
        !empty($_SERVER['HTTP_AUTHORIZATION']) || !empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) ||
        !empty($_SERVER['HTTP_COOKIE']) || !empty($_SERVER['HTTP_X_BTL_SESSION_ID']) ||
        !empty($_SERVER['HTTP_WOOCOMMERCE_SESSION']) || !empty($_SERVER['HTTP_CART_TOKEN']) ||
        isset($_GET['session']) ||
        !empty($_SERVER['HTTP_X_BTL_ADMIN_REQUEST'])) {
        btl_reject_sandbox_graphql(403);
    }
    $body = file_get_contents('php://input', false, null, 0, 65537);
    if ($body === false || strlen($body) > 65536) btl_reject_sandbox_graphql(413);
    if (!BTL_Sandbox_Store::ready()) btl_reject_sandbox_graphql(503);

    global $wpdb;
    $rateLock = BTL_Sandbox_Store::lockName('_rate');
    if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $rateLock)) !== 1) btl_reject_sandbox_graphql(429);
    try {
        $allowed = BTL_Sandbox_Store::consumeRate('btl_sandbox_read_rate', 60);
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $rateLock));
    }
    if (!$allowed) btl_reject_sandbox_graphql(429);

    // Keep a slot for the full execution, including the resolvers.
    $slot = null;
    for ($i = 0; $i < 3; ++$i) {
        $candidate = BTL_Sandbox_Store::lockName('_read_' . $i);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $candidate)) === 1) {
            $slot = $candidate;
            break;
        }
    }
    if ($slot === null) btl_reject_sandbox_graphql(429);
    register_shutdown_function(static function () use ($wpdb, $slot): void {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $slot));
    });

    add_filter('graphql_cache_is_object_cache_enabled', '__return_false', PHP_INT_MAX);
    add_filter('wpgraphql_cache_wordpress_cache_enabled', '__return_false', PHP_INT_MAX);
    add_filter('wpgraphql_cache_enable_cache_maps', '__return_false', PHP_INT_MAX);
    add_filter('graphql_request_data', 'btl_guard_staging_graphql', 1);
    add_filter('graphql_validation_rules', static function (array $rules): array {
        $rules[] = new \GraphQL\Validator\Rules\QueryDepth(16);
        $rules[] = new \GraphQL\Validator\Rules\QueryComplexity(500);
        return $rules;
    });
}

function btl_reject_sandbox_graphql(int $status): void
{
    foreach (btl_sandbox_no_store_headers() as $key => $value) header("{$key}: {$value}");
    wp_send_json(['errors' => [['message' => 'Sandbox GraphQL unavailable.']]], $status);
}

function btl_guard_staging_graphql($data)
{
    if (!is_array($data) || !is_string($data['query'] ?? null) || strlen($data['query']) > 32768 ||
        isset($data['queryId']) || isset($data['extensions'])) {
        throw new \GraphQL\Error\UserError('Invalid Sandbox GraphQL request.');
    }
    try {
        $document = \GraphQL\Language\Parser::parse($data['query']);
        $operations = 0;
        foreach ($document->definitions as $definition) {
            if (!$definition instanceof \GraphQL\Language\AST\OperationDefinitionNode) continue;
            ++$operations;
            if ($definition->operation !== 'query') throw new RuntimeException('Read-only staging.');
        }
        if ($operations !== 1) throw new RuntimeException('Exactly one query required.');
        // WooGraphQL stock aggregates and SQL filters use WooCommerce inventory tables.
        \GraphQL\Language\Visitor::visit($document, [
            'Field' => static function ($field): void {
                if (in_array($field->name->value, ['cart', 'cartItem', 'cartFee', 'customer', 'sessionToken'], true)) {
                    throw new RuntimeException('Unsupported WooCommerce session field.');
                }
            },
            'ObjectField' => static function ($field): void {
                if ($field->name->value === 'stockStatus') throw new RuntimeException('Unsupported stock filter.');
            },
            'Argument' => static function ($argument): void {
                if ($argument->name->value === 'calculateStockStatusCounts') throw new RuntimeException('Unsupported stock aggregation.');
            },
        ]);
        if (isset($data['variables'])) {
            $variables = is_array($data['variables']) ? wp_json_encode($data['variables']) : false;
            if ($variables === false || preg_match('/"stockStatus"\s*:/', $variables)) {
                throw new RuntimeException('Unsupported stock filter.');
            }
        }
    } catch (Throwable $e) {
        throw new \GraphQL\Error\UserError('Sandbox accepts one supported read-only query.');
    }

    btl_is_sandbox_read(true);
    add_filter('woocommerce_product_get_stock_quantity', 'btl_sandbox_stock_quantity', 99, 2);
    add_filter('woocommerce_product_variation_get_stock_quantity', 'btl_sandbox_stock_quantity', 99, 2);
    add_filter('woocommerce_product_get_stock_status', 'btl_sandbox_stock_status', 99, 2);
    add_filter('woocommerce_product_variation_get_stock_status', 'btl_sandbox_stock_status', 99, 2);
    return $data;
}

function btl_sandbox_stock_quantity($value, $product): int
{
    if (!in_array($product->get_type(), ['simple', 'variation'], true)) return 0;
    return (int) (BTL_Sandbox_Store::availableBatch([$product->get_id()])[$product->get_id()] ?? 0);
}

function btl_sandbox_stock_status($value, $product): string
{
    if ($product->is_type('variable')) {
        $children = get_posts([
            'post_parent' => $product->get_id(),
            'post_type' => 'product_variation',
            'post_status' => 'publish',
            'fields' => 'ids',
            'numberposts' => -1,
        ]);
        foreach (BTL_Sandbox_Store::availableBatch($children) as $count) {
            if ($count > 0) return 'instock';
        }
        return 'outofstock';
    }
    return btl_sandbox_stock_quantity($value, $product) > 0 ? 'instock' : 'outofstock';
}

add_action('graphql_process_http_request', 'btl_start_sandbox_graphql', 1);

function btl_is_admin_graphql_request(): bool
{
    if (!isset($_SERVER['HTTP_X_BTL_ADMIN_REQUEST']) || $_SERVER['HTTP_X_BTL_ADMIN_REQUEST'] !== '1') {
        return false;
    }

    $expected = defined('BTL_ADMIN_GRAPHQL_SHARED_SECRET')
        ? trim((string)BTL_ADMIN_GRAPHQL_SHARED_SECRET)
        : '';
    $provided = isset($_SERVER['HTTP_X_BTL_ADMIN_SECRET'])
        ? trim((string)wp_unslash($_SERVER['HTTP_X_BTL_ADMIN_SECRET']))
        : '';

    if ($expected === '' || $provided === '') {
        return false;
    }

    return hash_equals($expected, $provided);
}

function btl_autoload_core_class(string $class): void
{
    static $map = null;

    if ($map === null) {
        $map = [
            'BTL_Helpers' => 'Helpers.php',
            'BTL_Sandbox_Store' => 'SandboxStore.php',
            'BTL_Sandbox_Admin' => 'SandboxAdmin.php',
            'BTL_Sandbox_Api' => 'SandboxApi.php',
            'BTL_Sandbox_Auth' => 'SandboxAuth.php',
            'BTL_Sandbox_Woo_Session' => 'SandboxWooSession.php',
            'BTL_Pricing_Fields' => 'PricingFields.php',
            'BTL_Pricing_Settings' => 'PricingSettings.php',
            'BTL_Region_Registry' => 'RegionRegistry.php',
            'BTL_Cache' => 'Cache.php',
            'BTL_Invalidation' => 'Invalidation.php',
            'BTL_Manual_Pricing' => 'ManualPricing.php',
            'BTL_Price_Engine' => 'PriceEngine.php',
            'BTL_Rate_Gateway' => 'RateGateway.php',
            'BTL_Navasan_Rate_Gateway' => 'RateGateway.php',
            'BTL_Rate_Sync' => 'RateSync.php',
            'BTL_Region_Taxonomy' => 'RegionTaxonomy.php',
            'BTL_GraphQL' => 'GraphQL.php',
            'BTL_Content_Matrix' => 'ContentMatrix.php',
            'BTL_Scheduler' => 'Scheduler.php',
            'BTL_Revalidator' => 'Revalidator.php',
            'BTL_Migrations' => 'Migrations.php',
            'BTL_Delivery_Fields' => 'DeliveryFields.php',
            'BTL_Legacy_Pricing_Fields' => 'LegacyPricingFields.php',
            'BTL_Catalog_Fields' => 'CatalogFields.php',
            'BTL_Field_Editor' => 'FieldEditor.php',
            'BTL_Admin' => 'Admin.php',
            'BTL_Admin_Permissions' => 'AdminPermissions.php',
            'BTL_Admin_Audit' => 'AdminAudit.php',
            'BTL_Admin_Orders' => 'AdminOrders.php',
            'BTL_Admin_Tickets' => 'AdminTickets.php',
            'BTL_Admin_Reviews' => 'AdminReviews.php',
            'BTL_Admin_Notifications' => 'AdminNotifications.php',
            'BTL_Admin_CdKeys' => 'AdminCdKeys.php',
            'BTL_Admin_Users' => 'AdminUsers.php',
            'BTL_Admin_Products' => 'AdminProducts.php',
            'BTL_Secure_Vault' => 'SecureVault.php',
            'BTL_Secure_Fields' => 'SecureFields.php',
            'BTL_Credential_Retention' => 'CredentialRetention.php',
            'BTL_Order_Security_Hooks' => 'OrderSecurityHooks.php',
            'BTL_Order_Fulfillment' => 'OrderFulfillment.php',
            'BTL_Notifications' => 'Notifications.php',
            'BTL_Sessions' => 'Sessions.php',
            'BTL_Ticket_Replies' => 'TicketReplies.php',
            'BTL_Ticket_Admin' => 'TicketAdmin.php',
            'BTL_Customer_Tickets' => 'CustomerTickets.php',
            'BTL_Customer_Reviews' => 'CustomerReviews.php',
            'BTL_Account_Stats' => 'AccountStats.php',
            'BTL_Review_Moderation' => 'ReviewModeration.php',
            'BTL_Avatar_Guard' => 'AvatarGuard.php',
            'BTL_CdKey_Stock' => 'CdKeyStock.php',
            'BTL_CdKey_Admin' => 'CdKeyAdmin.php',
            'BTL_Blog_Follow' => 'BlogFollow.php',
            'BTL_Post_Ratings' => 'PostRatings.php',
            'BTL_Blog_Comments' => 'BlogComments.php',
            'BTL_Customer_Orders' => 'CustomerOrders.php',
            'BTL_Otp' => 'Otp.php',
            'BTL_NirSms_Gateway' => 'SmsGateway.php',
            'BTL_Sms_Gateway' => 'SmsGateway.php',
            'BTL_Email_Gateway' => 'EmailGateway.php',
            'BTL_Admin_Totp' => 'AdminTotp.php',
            'BTL_Admin_Sms_Auth' => 'AdminSmsAuth.php',
            'BTL_Login_Throttle' => 'LoginThrottle.php',
            'BTL_Phone_Auth' => 'PhoneAuth.php',
            'BTL_Admin_Login' => 'AdminLogin.php',
            'BTL_Credentials_Auth' => 'CredentialsAuth.php',
            'BTL_Password_Reset' => 'PasswordReset.php',
            'BTL_Payment_Exception' => 'PaymentGateway.php',
            'BTL_Payment_Gateway' => 'PaymentGateway.php',
            'BTL_Order_Retry' => 'OrderRetry.php',
            'BTL_Pricing_Tick' => 'PricingTick.php',
        ];
    }

    if (!isset($map[$class])) {
        return;
    }

    $file = __DIR__ . '/' . $map[$class];

    if (is_file($file)) {
        require_once $file;
    }
}

spl_autoload_register('btl_autoload_core_class');

add_filter('cron_schedules', static function (array $schedules): array {
    $schedules['btl_sandbox_five_minutes'] = ['interval' => 300, 'display' => 'Sandbox every five minutes'];
    return $schedules;
});

if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
    WP_CLI::add_command('btl sandbox install', static function (): void {
        try {
            BTL_Sandbox_Store::install();
            $hook = 'btl_sandbox_expire_pending';
            if (wp_get_schedule($hook) !== 'btl_sandbox_five_minutes') {
                $cleared = wp_clear_scheduled_hook($hook, [], true);
                if (is_wp_error($cleared) || wp_schedule_event(time() + 60, 'btl_sandbox_five_minutes', $hook, [], true) !== true) {
                    throw new RuntimeException('Sandbox expiration could not be scheduled.');
                }
            }
        } catch (Throwable $e) {
            WP_CLI::error($e->getMessage());
        }
        WP_CLI::success('Sandbox schema and expiration schedule ready.');
    });
}


if (defined('BTL_SANDBOX_ENABLED') && BTL_SANDBOX_ENABLED === true) {
    add_action('rest_api_init', ['BTL_Sandbox_Api', 'register']);
    add_action('btl_sandbox_expire_pending', ['BTL_Sandbox_Store', 'expirePending']);
}

BTL_Migrations::boot();
BTL_Otp::boot();
BTL_Login_Throttle::boot();
BTL_Pricing_Tick::boot();

function btl_get_order_item_cached(int $itemId)
{
    static $cache = [];
    $itemId = (int)$itemId;
    if ($itemId < 1) return null;
    if (array_key_exists($itemId, $cache)) return $cache[$itemId];
    return $cache[$itemId] = WC_Order_Factory::get_order_item($itemId);
}

add_filter('woocommerce_taxonomy_args_pa_region_shop', ['BTL_Region_Taxonomy', 'expose_to_graphql']);
add_filter('register_taxonomy_args', ['BTL_Region_Taxonomy', 'expose_existing_taxonomy'], 10, 2);

// Function checks do not trigger class autoloading. Make the queue entrypoint
// available even when no other request handler has loaded the revalidator.
function btl_queue_revalidation(array $tags): void
{
    BTL_Revalidator::queue($tags);
}

add_action('btl_revalidate_flush', ['BTL_Revalidator', 'flush'], 10);

add_action('woocommerce_before_product_object_save', ['BTL_Invalidation', 'capture_changes'], 5, 1);
add_action('woocommerce_update_product', ['BTL_Invalidation', 'on_product_saved'], 100, 1);
add_action('woocommerce_new_product', ['BTL_Invalidation', 'on_product_saved'], 100, 1);
add_action('woocommerce_update_product_variation', ['BTL_Invalidation', 'on_variation_saved'], 100, 1);
add_action('woocommerce_new_product_variation', ['BTL_Invalidation', 'on_variation_saved'], 100, 1);
foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
    add_action($hook, ['BTL_Invalidation', 'on_region_meta'], 10, 3);
}
add_action('transition_post_status', ['BTL_Invalidation', 'on_post_status_change'], 20, 3);
add_action('before_delete_post', ['BTL_Invalidation', 'on_before_delete_post'], 10, 1);
add_action('created_term', ['BTL_Invalidation', 'on_term_changed'], 20, 3);
add_action('edited_term', ['BTL_Invalidation', 'on_term_changed'], 20, 3);
add_action('delete_term', ['BTL_Invalidation', 'on_term_deleted'], 20, 4);
add_action('acf/update_value', ['BTL_Invalidation', 'capture_acf_change'], 5, 4);
add_action('acf/save_post', ['BTL_Invalidation', 'on_acf_save'], 25, 1);

add_action('woocommerce_process_product_meta', ['BTL_Price_Engine', 'handle_product_update'], 99);
add_action('woocommerce_save_product_variation', ['BTL_Price_Engine', 'handle_product_update'], 99);
add_action('action_scheduler_begin_execution', ['BTL_Invalidation', 'reset_request_state']);
add_action('btl_sync_exchange_rates', ['BTL_Rate_Sync', 'run']);
add_action('btl_pricing_discount_boundary', ['BTL_Price_Engine', 'handle_discount_boundary'], 10, 2);
add_action('btl_discount_sweep', ['BTL_Scheduler', 'sweep_expired_discounts'], 10, 0);
add_action('btl_discount_sweep_continue', ['BTL_Scheduler', 'sweep_expired_discounts'], 10, 1);
add_action('action_scheduler_init', static function (): void {
    if (get_transient('btl_discount_sweep_armed')) {
        return;
    }

    if (!function_exists('as_has_scheduled_action') || !function_exists('as_schedule_recurring_action')) {
        return;
    }

    if (as_has_scheduled_action('btl_discount_sweep', [], 'btl')) {
        set_transient('btl_discount_sweep_armed', 1, HOUR_IN_SECONDS);
        return;
    }

    $actionId = as_schedule_recurring_action(
        time() + 120,
        600,
        'btl_discount_sweep',
        [],
        'btl'
    );

    if ($actionId) {
        set_transient('btl_discount_sweep_armed', 1, HOUR_IN_SECONDS);
    } else {
        BTL_Helpers::logger('DiscountSweep: failed to schedule recurring sweep action.');
    }
});
add_action('update_option_btl_pricing_settings', ['BTL_Rate_Sync', 'maybe_reschedule'], 20, 2);
add_action('update_option_btl_pricing_settings', ['BTL_Scheduler', 'on_pricing_settings_updated'], 25, 2);

add_filter('register_post_type_args', ['BTL_GraphQL', 'expose_support_ticket_type'], 10, 2);
add_filter('graphql_post_object_connection_query_args', ['BTL_GraphQL', 'restrict_support_ticket_query'], 10, 5);
add_action('woocommerce_before_product_object_save', ['BTL_GraphQL', 'capture_variation_region_state'], 6, 1);
add_action('woocommerce_update_product_variation', ['BTL_GraphQL', 'invalidate_variation_region_cache'], 110, 1);
add_action('woocommerce_new_product_variation', ['BTL_GraphQL', 'invalidate_variation_region_cache'], 110, 1);
add_action('before_delete_post', ['BTL_GraphQL', 'invalidate_deleted_variation_region_cache'], 11, 1);
add_action('transition_post_status', ['BTL_GraphQL', 'invalidate_region_status_cache'], 21, 3);
add_action('graphql_register_types', ['BTL_GraphQL', 'register'], 10);
add_action('graphql_register_types', ['BTL_Order_Retry', 'register'], 11);
add_action('graphql_register_types', ['BTL_Payment_Gateway', 'register_graphql'], 10);

if (is_admin()) {
    if (defined('BTL_SANDBOX_ENABLED') && BTL_SANDBOX_ENABLED === true) BTL_Sandbox_Admin::boot();
    BTL_Content_Matrix::boot();
    BTL_Order_Fulfillment::boot();
    BTL_Admin::boot();
    BTL_CdKey_Admin::boot();
    BTL_Ticket_Admin::boot();
} else {
    add_action('graphql_register_types', ['BTL_Content_Matrix', 'register_graphql'], 10);
}

add_action('acf/update_value', ['BTL_Scheduler', 'capture_acf_change'], 5, 4);
add_action('acf/save_post', ['BTL_Scheduler', 'trigger_mass_update'], 20);
add_action('btl_batch_step', ['BTL_Scheduler', 'process_step'], 10, 2);
add_action('btl_batch_watchdog', ['BTL_Scheduler', 'watchdog'], 10, 1);
add_action('btl_batch_job', ['BTL_Scheduler', 'legacy_forwarder'], 10, 2);
add_action('btl_product_chunk_job', ['BTL_Scheduler', 'legacy_chunk_forwarder'], 10, 1);
add_action('btl_cleanup_job', ['BTL_Scheduler', 'legacy_cleanup'], 10);

add_action('woocommerce_new_order_item', ['BTL_Order_Security_Hooks', 'encrypt_secure_meta'], 20, 3);
add_action('woocommerce_update_order_item', ['BTL_Order_Security_Hooks', 'encrypt_secure_meta'], 20, 3);
add_action('woocommerce_order_status_changed', ['BTL_Order_Security_Hooks', 'wipe_on_terminal_status'], 10, 4);
add_action('before_delete_post', ['BTL_Order_Security_Hooks', 'wipe_on_delete'], 10);
add_action('woocommerce_before_delete_order', ['BTL_Order_Security_Hooks', 'wipe_on_delete'], 10);

add_action('woocommerce_order_status_completed', ['BTL_Notifications', 'notify_order_completed']);

// Admin notification events are needed on storefront requests too; the class itself stays lazy.
add_action('woocommerce_new_order', ['BTL_Admin_Notifications', 'notify_new_order'], 20, 1);
add_action('save_post_support_ticket', ['BTL_Admin_Notifications', 'notify_new_ticket'], 20, 3);
add_action('wp_insert_comment', ['BTL_Admin_Notifications', 'notify_new_review'], 20, 2);

// GraphQL/session surface.
add_action('graphql_register_types', ['BTL_Sessions', 'register'], 10);
add_filter('graphql_request_data', ['BTL_Sessions', 'authorizeGraphqlRequest'], 5, 2);
add_action('graphql_register_types', ['BTL_Customer_Tickets', 'register'], 9);
add_action('graphql_register_types', ['BTL_Blog_Comments', 'register'], 10);
add_action('graphql_register_types', ['BTL_Customer_Reviews', 'register'], 10);
add_action('graphql_register_types', ['BTL_Account_Stats', 'register'], 10);
add_action('wp_insert_comment', ['BTL_Customer_Reviews', 'notify_on_review_reply'], 10, 2);
add_action('pre_comment_approved', ['BTL_Review_Moderation', 'guard_repeat_approval'], 20, 2);
add_action('transition_comment_status', ['BTL_Review_Moderation', 'revalidate_on_status_change'], 10, 3);
add_filter('update_user_metadata', ['BTL_Avatar_Guard', 'guard_admin_avatar'], 10, 4);
add_action('graphql_register_types', ['BTL_CdKey_Stock', 'register'], 20);
add_action('woocommerce_order_status_changed', ['BTL_CdKey_Stock', 'maybe_assign_on_status_change'], 20, 4);
add_action('before_delete_post', ['BTL_CdKey_Stock', 'release_deleted_order'], 10);
add_action('woocommerce_before_delete_order', ['BTL_CdKey_Stock', 'release_deleted_order'], 10);
add_action('btl_cdkey_cleanup_orphans', ['BTL_CdKey_Stock', 'cleanupOrphanReservations']);
add_action('btl_cdkey_backfill', ['BTL_CdKey_Stock', 'backfillPendingOrders'], 10, 3);
add_action('btl_checkout_recovery', ['BTL_Customer_Orders', 'recoverStaleRequests']);
add_action('graphql_register_types', ['BTL_Customer_Orders', 'register'], 10);
add_action('rest_api_init', ['BTL_Payment_Gateway', 'register_rest_routes']);
add_action('transition_post_status', ['BTL_Blog_Follow', 'on_status_change'], 10, 3);
add_action('graphql_register_types', ['BTL_Blog_Follow', 'register'], 20);
// Blog ratings GraphQL is loaded only when GraphQL schema registration actually runs.
add_action('graphql_register_types', ['BTL_Post_Ratings', 'register'], 10);
add_action('graphql_register_types', ['BTL_Admin_Totp', 'register'], 10);
add_action('graphql_register_types', ['BTL_Admin_Sms_Auth', 'register'], 10);
add_action('graphql_register_types', ['BTL_Phone_Auth', 'register'], 10);
add_action('graphql_register_types', ['BTL_Admin_Login', 'register'], 10);
add_action('graphql_register_types', ['BTL_Credentials_Auth', 'register'], 10);
add_action('graphql_register_types', ['BTL_Password_Reset', 'register'], 10);

// Admin GraphQL schema is exposed only to the Next Admin BFF. WP admin UI remains separate.
add_action('btl_payment_reconcile', ['BTL_Payment_Gateway', 'run_reconcile'], 10, 4);
add_action('btl_payment_complete', ['BTL_Payment_Gateway', 'run_complete'], 10, 2);
add_action('btl_wipe_item_credentials', ['BTL_Credential_Retention', 'wipe'], 10, 2);
add_action('btl_credential_sweep', ['BTL_Credential_Retention', 'sweep']);

if (btl_is_admin_graphql_request()) {
    add_action('graphql_register_types', ['BTL_Admin_Permissions', 'register_graphql'], 11);
    add_action('graphql_register_types', ['BTL_Admin_Orders', 'register'], 12);
    add_action('graphql_register_types', ['BTL_Admin_Tickets', 'register'], 12);
    add_action('graphql_register_types', ['BTL_Admin_Reviews', 'register'], 12);
    add_action('graphql_register_types', ['BTL_Admin_Notifications', 'register'], 12);
    add_action('graphql_register_types', ['BTL_Admin_CdKeys', 'register'], 13);
    add_action('graphql_register_types', ['BTL_Admin_Users', 'register'], 13);
    add_action('graphql_register_types', ['BTL_Admin_Products', 'register'], 13);
}
foreach (['added_term_meta', 'updated_term_meta'] as $btlTermMetaHook) {
    add_action($btlTermMetaHook, static function ($metaId, $termId, $metaKey): void {
        if ($metaKey === 'order' && function_exists('btl_queue_revalidation')) {
            btl_queue_revalidation(['header-data']);
        }
    }, 10, 3);
}