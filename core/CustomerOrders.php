<?php
defined('ABSPATH') || exit;

final class BTL_Customer_Orders
{
    private const MAX_CART_QUANTITY = 10;
    public const UNPAID_ORDER_TTL = 2 * HOUR_IN_SECONDS;

    private const READY_OPTION = 'btl_checkout_requests_table_ready';
    public static function boot(): void
    {
        add_action('btl_checkout_recovery', [self::class, 'recoverStaleRequests']);
        add_action('graphql_register_types', [self::class, 'register'], 10);
    }
    public static function maybe_install(): void { BTL_Helpers::ensureTable(self::READY_OPTION, [self::class, 'install']); }

    public static function scheduleRecovery(): void
    {
        if (function_exists('as_next_scheduled_action') && function_exists('as_schedule_recurring_action')) {
            if (!as_next_scheduled_action('btl_checkout_recovery', [], 'btl')) {
                as_schedule_recurring_action(time() + 300, 300, 'btl_checkout_recovery', [], 'btl');
            }
            return;
        }

        if (!wp_next_scheduled('btl_checkout_recovery')) {
            wp_schedule_event(time() + 600, 'hourly', 'btl_checkout_recovery');
        }
    }
    private static function table(): string { global $wpdb; return $wpdb->prefix . 'btl_checkout_requests'; }
    public static function install(): void
    {
        global $wpdb;
        $sql = "CREATE TABLE " . self::table() . " (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            customer_id BIGINT UNSIGNED NOT NULL,
            idempotency_key VARCHAR(100) NOT NULL,
            payload_hash CHAR(64) NOT NULL,
            state VARCHAR(16) NOT NULL DEFAULT 'processing',
            order_id BIGINT UNSIGNED NULL,
            reservation_token VARCHAR(64) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY customer_request (customer_id, idempotency_key),
            KEY state_updated (state, updated_at)
        ) " . $wpdb->get_charset_collate() . ' ENGINE=InnoDB;';
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        dbDelta($sql);
    }

    public static function register(): void
    {
        register_graphql_input_type('BtlOrderLineItemMetaInput', ['fields'=>['key'=>['type'=>['non_null'=>'String']], 'value'=>['type'=>['non_null'=>'String']]]]);
        register_graphql_input_type('BtlOrderLineItemInput', ['fields'=>['productId'=>['type'=>['non_null'=>'Int']], 'variationId'=>['type'=>'Int'], 'quantity'=>['type'=>'Int'], 'clientPrice'=>['type'=>'Float'], 'metaData'=>['type'=>['list_of'=>'BtlOrderLineItemMetaInput']]]]);
        register_graphql_object_type('BtlCustomerOrderResult', ['fields'=>['databaseId'=>['type'=>'Int'],'orderKey'=>['type'=>'String'],'orderNumber'=>['type'=>'String'],'total'=>['type'=>'String'],'status'=>['type'=>'String'],'paymentUrl'=>['type'=>'String']]]);
        register_graphql_mutation('submitCustomerOrder', [
            'inputFields'=>[
                'lineItems'=>['type'=>['non_null'=>['list_of'=>'BtlOrderLineItemInput']]],
                'customerNote'=>['type'=>'String'],
                'idempotencyKey'=>['type'=>'String'],
            ],
            'outputFields'=>['order'=>['type'=>'BtlCustomerOrderResult']],
            'mutateAndGetPayload'=>static fn($input) => self::submit((array)$input),
        ]);

        register_graphql_object_type('BtlCartRevalidationItem', [
            'fields'=>[
                'index'=>['type'=>'Int'],
                'productId'=>['type'=>'Int'],
                'variationId'=>['type'=>'Int'],
                'quantity'=>['type'=>'Int'],
                'deliveryMethod'=>['type'=>'String'],
                'unitPrice'=>['type'=>'Float'],
                'regularPrice'=>['type'=>'Float'],
                'availableQuantity'=>['type'=>'Int'],
                'status'=>['type'=>'String'],
                'message'=>['type'=>'String'],
            ],
        ]);
        register_graphql_object_type('BtlCartRevalidationResult', [
            'fields'=>[
                'valid'=>['type'=>'Boolean'],
                'changed'=>['type'=>'Boolean'],
                'code'=>['type'=>'String'],
                'message'=>['type'=>'String'],
                'items'=>['type'=>['list_of'=>'BtlCartRevalidationItem']],
            ],
        ]);
        register_graphql_mutation('revalidateCustomerCart', [
            'inputFields'=>[
                'lineItems'=>['type'=>['non_null'=>['list_of'=>'BtlOrderLineItemInput']]],
            ],
            'outputFields'=>['result'=>['type'=>'BtlCartRevalidationResult']],
            'mutateAndGetPayload'=>static fn($input) => ['result'=>self::revalidateCart((array)$input)],
        ]);

        register_graphql_object_type('BtlMyOrderMeta', ['fields' => [
            'key' => ['type' => 'String'],
            'value' => ['type' => 'String'],
        ]]);
        register_graphql_object_type('BtlMyOrderProduct', ['fields' => [
            'databaseId' => ['type' => 'Int'],
            'name' => ['type' => 'String'],
        ]]);
        register_graphql_object_type('BtlMyOrderProductEdge', ['fields' => [
            'node' => ['type' => 'BtlMyOrderProduct'],
        ]]);
        register_graphql_object_type('BtlMyOrderItem', ['fields' => [
            'id' => ['type' => 'ID'],
            'databaseId' => ['type' => 'Int'],
            'quantity' => ['type' => 'Int'],
            'total' => ['type' => 'String'],
            'fulfillmentStatus' => ['type' => 'String'],
            'cdkeyReady' => ['type' => 'Boolean'],
            'btlProductId' => ['type' => 'Int'],
            'btlVariationId' => ['type' => 'Int'],
            'btlUnitPrice' => ['type' => 'Float'],
            'customerMessage' => ['type' => 'String'],
            'product' => ['type' => 'BtlMyOrderProductEdge'],
            'metaData' => ['type' => ['list_of' => 'BtlMyOrderMeta']],
        ]]);
        register_graphql_object_type('BtlMyOrderItems', ['fields' => [
            'nodes' => ['type' => ['list_of' => 'BtlMyOrderItem']],
        ]]);
        register_graphql_object_type('BtlMyOrder', ['fields' => [
            'id' => ['type' => 'ID'],
            'databaseId' => ['type' => 'Int'],
            'orderNumber' => ['type' => 'String'],
            'status' => ['type' => 'String'],
            'date' => ['type' => 'String'],
            'cancelledAt' => ['type' => 'String'],
            'total' => ['type' => 'String'],
            'paymentState' => ['type' => 'String'],
            'fulfillmentSummary' => ['type' => 'String'],
            'retryMode' => ['type' => 'String'],
            'payDeadline' => ['type' => 'String'],
            'lineItems' => ['type' => 'BtlMyOrderItems'],
        ]]);
        register_graphql_object_type('BtlMyOrderConnection', ['fields' => [
            'nodes' => ['type' => ['list_of' => 'BtlMyOrder']],
            'pageInfo' => ['type' => 'BtlCursorPageInfo'],
        ]]);
        register_graphql_field('RootQuery', 'myOrderStatus', [
            'type' => 'BtlMyOrder',
            'args' => ['orderId' => ['type' => ['non_null' => 'Int']]],
            'resolve' => static function ($root, $args): ?array {
                $userId = (int) get_current_user_id();
                $id = (int) ($args['orderId'] ?? 0);
                if ($userId < 1 || $id < 1) return null;
                $order = wc_get_order($id);
                if (!$order instanceof WC_Order || (int) $order->get_customer_id() !== $userId) return null;
                $counts = BTL_Secure_Fields::countsByOrder($id, 'cdkey');
                BTL_Helpers::deliveryEvent($id, 'status_read', ['assigned' => array_sum($counts)]);
                return self::myOrderPayload($order, $counts);
            },
        ]);
        register_graphql_field('RootQuery', 'myOrders', [
            'type' => 'BtlMyOrderConnection',
            'args' => [
                'first' => ['type' => 'Int'],
                'after' => ['type' => 'String'],
                'statuses' => ['type' => ['list_of' => 'String']],
                'search' => ['type' => 'String'],
            ],
            'resolve' => static fn($root, $args) => self::myOrders((array)$args),
        ]);
    }

    private static function submit(array $input): array
    {
        if (!is_user_logged_in()) throw new GraphQL\Error\UserError('برای ثبت سفارش باید وارد حساب کاربری شوید.');
        $lineItems = $input['lineItems'] ?? [];
        if (!is_array($lineItems) || !$lineItems || count($lineItems) > self::MAX_CART_QUANTITY) throw new GraphQL\Error\UserError('سبد خرید شما نامعتبر است.');
        $validated = [];
        $totalQuantity = 0;
        foreach ($lineItems as $li) {
            $line = self::validateLine((array)$li);
            if ($line['clientPrice'] !== null && abs($line['clientPrice'] - $line['unitPrice']) > 0.5) {
                throw new GraphQL\Error\UserError('قیمت محصول تغییر کرده است. سبد خرید را دوباره بررسی کنید.');
            }
            $totalQuantity += (int)$line['quantity'];
            if ($totalQuantity > self::MAX_CART_QUANTITY) {
                throw new GraphQL\Error\UserError('سقف خرید ' . self::MAX_CART_QUANTITY . ' عدد می‌باشد.');
            }
            $validated[] = $line;
        }

        $userId = get_current_user_id();
        $customerNote = trim((string)($input['customerNote'] ?? ''));
        if (strlen($customerNote) > 2000) throw new GraphQL\Error\UserError('یادداشت سفارش بیش از حد مجاز است.');
        $idemKey = self::idempotencyKey($input);
        $payloadHash = self::payloadHash($validated, $customerNote);
        $reservationToken = wp_generate_password(40, false, false);
        $claim = self::claimRequest($userId, $idemKey, $payloadHash, $reservationToken);
        if (isset($claim['order'])) {
            $existingOrder = $claim['order'];
            if ($existingOrder instanceof WC_Order && !$existingOrder->is_paid()) {
                try {
                    BTL_Payment_Gateway::ensurePayment($existingOrder);
                } catch (BTL_Payment_Exception $e) {
                    BTL_Helpers::logger('CustomerOrders: payment initialization failed for existing order ' . (int)$existingOrder->get_id());
                    throw new GraphQL\Error\UserError('درگاه پرداخت موقتاً در دسترس نیست. لطفاً دوباره تلاش کنید.');
                }
            }
            return ['order'=>self::orderPayload($existingOrder)];
        }
        $requestId = (int)$claim['id'];

        $order = null;
        $orderId = 0;
        try {
            self::assertCheckoutAllowed($userId);
            $order = wc_create_order(['customer_id'=>$userId, 'created_via'=>'btl_graphql']);
            if (is_wp_error($order) || !$order instanceof WC_Order) throw new RuntimeException('order_create_failed');
            $orderId = (int)$order->get_id();
            self::applyBilling($order, $userId);
            if ($requestId) self::attachOrder($requestId, $orderId, $reservationToken);
            $requirements = [];
            foreach ($validated as $line) {
                $lineTotal = wc_format_decimal($line['unitPrice'] * $line['quantity'], wc_get_price_decimals());
                $itemId = $order->add_product($line['product'], $line['quantity'], ['subtotal'=>$lineTotal,'total'=>$lineTotal]);
                if (!$itemId) throw new RuntimeException('add_product_failed');
                $item = $order->get_item($itemId);
                $item->add_meta_data('روش تحویل', $line['deliveryMethod'], true);
                if ($line['region'] !== '') $item->add_meta_data('ریجن', $line['region'], true);
                foreach ($line['publicMeta'] as $key=>$value) $item->add_meta_data($key, $value, true);
                $item->save();
                foreach ($line['credentials'] as $type=>$value) {
                    if (!BTL_Secure_Fields::store($orderId, (int)$itemId, $type, $value, 'checkout:' . $type)) throw new RuntimeException('credential_store_failed');
                }
                if ($line['deliveryMethod'] === 'code') $requirements[] = ['product_id'=>$line['productId'],'variation_id'=>$line['variationId'],'item_id'=>(int)$itemId,'quantity'=>$line['quantity']];
            }
            if ($requirements && !BTL_CdKey_Stock::reserveForOrder($orderId, $requirements, $reservationToken)) throw new GraphQL\Error\UserError('موجودی کد سی‌دی‌کی کافی نیست. لطفاً دوباره تلاش کنید.');
            if ($customerNote !== '') $order->set_customer_note(sanitize_textarea_field($customerNote));
            $order->calculate_totals();
            $order->update_meta_data('_btl_checkout_committed', 'yes');
            $order->update_meta_data('_btl_reservation_token', $reservationToken);
            $order->save();

            try {
                $paymentUrl = BTL_Payment_Gateway::ensurePayment($order);
            } catch (BTL_Payment_Exception $e) {
                BTL_Helpers::logger('CustomerOrders: payment initialization failed for order ' . $orderId . ': ' . $e->getMessage());
                throw new GraphQL\Error\UserError('درگاه پرداخت موقتاً در دسترس نیست. لطفاً دوباره تلاش کنید.');
            }

            if ($requestId && !self::completeRequest($requestId, $orderId, $reservationToken)) {
                BTL_Helpers::logger("CustomerOrders: committed order {$orderId} lost idempotency completion claim");
            }
            return ['order'=>self::orderPayload($order, $paymentUrl)];
        } catch (Throwable $e) {
            if ($orderId > 0) {
                BTL_CdKey_Stock::releaseReservedForOrder($orderId, $reservationToken);
                BTL_Secure_Fields::deleteByOrder($orderId);
                if ($order instanceof WC_Order) {
                    try { $order->delete(true); } catch (Throwable $ignored) {}
                }
            }
            if ($requestId) self::failRequest($requestId, $reservationToken);
            if ($e instanceof GraphQL\Error\UserError) throw $e;
            BTL_Helpers::logger("CustomerOrders: checkout failed for order {$orderId}");
            throw new GraphQL\Error\UserError('ثبت سفارش کامل نشد. لطفاً دوباره تلاش کنید.');
        }
    }
        private static function applyBilling(WC_Order $order, int $userId): void
    {
        $user = get_userdata($userId);
        if (!$user instanceof WP_User) return;

        $name = trim((string)$user->display_name);
        $email = trim((string)$user->user_email);
        $phone = trim((string)get_user_meta($userId, 'btl_phone', true));

        if ($name !== '') $order->set_billing_first_name($name);
        if ($email !== '' && !str_ends_with(strtolower($email), '@phone.arena2battle.local')) $order->set_billing_email($email);
        if ($phone !== '') $order->set_billing_phone($phone);
    }
    private static function assertCheckoutAllowed(int $userId): void
    {
        $open = wc_get_orders([
            'customer_id' => $userId,
            'status' => ['pending', 'checkout-draft'],
            'created_via' => 'btl_graphql',
            'limit' => 5,
            'return' => 'ids',
        ]);
        if (count($open) >= 3) {
            throw new GraphQL\Error\UserError('شما چند سفارش پرداخت‌نشده دارید. ابتدا آن‌ها را از بخش سفارش‌های من پرداخت یا لغو کنید.');
        }

        $recent = wc_get_orders([
            'customer_id' => $userId,
            'created_via' => 'btl_graphql',
            'date_created' => '>' . (time() - HOUR_IN_SECONDS),
            'limit' => 15,
            'return' => 'ids',
        ]);
        if (count($recent) >= 10) {
            throw new GraphQL\Error\UserError('تعداد سفارش‌های ثبت‌شده در یک ساعت گذشته بیش از حد مجاز است. کمی بعد دوباره تلاش کنید.');
        }
    }
    private static function validateLine(array $li): array
    {
        $productId = absint($li['productId'] ?? 0); $variationId = absint($li['variationId'] ?? 0); $quantity = (int)($li['quantity'] ?? 1);
        if ($productId < 1 || $quantity < 1 || $quantity > 99) throw new GraphQL\Error\UserError('محصول یا تعداد نامعتبر است.');
        $product = wc_get_product($variationId ?: $productId);
        if (!$product || !$product->exists()) throw new GraphQL\Error\UserError('محصول انتخاب‌شده برای خرید در دسترس نیست.');
        if ($variationId > 0) {
            if (!$product instanceof WC_Product_Variation || (int)$product->get_parent_id() !== $productId) throw new GraphQL\Error\UserError('تنوع انتخاب‌شده متعلق به این محصول نیست.');
            if (get_post_status($variationId) !== 'publish') throw new GraphQL\Error\UserError('تنوع انتخاب‌شده برای خرید در دسترس نیست.');
        } elseif ($product->is_type('variation') || $product->is_type('variable')) throw new GraphQL\Error\UserError('تنوع محصول نامعتبر است.');
        if (get_post_status($variationId ? $product->get_parent_id() : $productId) !== 'publish') throw new GraphQL\Error\UserError('محصول انتخاب‌شده منتشر نشده است.');

        $delivery = ''; $region = ''; $credentials = []; $publicMeta = [];
        $metaData = $li['metaData'] ?? [];
        if (!is_array($metaData) || count($metaData) > 8) throw new GraphQL\Error\UserError('اطلاعات آیتم سبد خرید نامعتبر است.');
        foreach ($metaData as $meta) {
            $key = trim((string)($meta['key'] ?? '')); $value = (string)($meta['value'] ?? '');
            if ($key !== '' && strlen($key) > 100) throw new GraphQL\Error\UserError('اطلاعات آیتم سبد خرید نامعتبر است.');
            if (strlen($value) > 2048) throw new GraphQL\Error\UserError('اطلاعات آیتم سبد خرید بیش از حد مجاز است.');
            if ($key === 'روش تحویل') $delivery = sanitize_key($value);
            elseif ($key === 'ریجن') $region = sanitize_text_field($value);
            elseif (in_array($key, ['_secure_email','_secure_password','_secure_battletag'], true)) {
                $type = substr($key, 8); $credentials[$type] = self::credential($type, $value);
            } elseif ($key !== '' && !str_starts_with($key, '_')) $publicMeta[sanitize_text_field($key)] = sanitize_text_field($value);
        }
        if (!in_array($delivery, ['code','direct','gift'], true)) throw new GraphQL\Error\UserError('روش تحویل نامعتبر است.');
        $actual = self::variationRegionValue($product);
        if ($region === '' && $actual !== null) {
            $region = BTL_Region_Registry::canonical($actual) ?? '';
        }
        if ($region !== '') {
            if ($actual !== null && !BTL_Region_Registry::matches($actual, $region)) throw new GraphQL\Error\UserError('ریجن انتخاب‌شده برای این محصول معتبر نیست.');
            $region = BTL_Region_Registry::canonical($region) ?? $region;
        }
        if ($delivery === 'direct') {
            foreach (['email', 'password'] as $required) {
                if (empty($credentials[$required])) throw new GraphQL\Error\UserError('اطلاعات ورود ناقص است.');
            }
        } elseif ($delivery === 'gift') {
            if (empty($credentials['battletag'])) throw new GraphQL\Error\UserError('اطلاعات بتل‌تگ ناقص است.');
        } else {
            $credentials = [];
        }
        $unitPrice = BTL_Price_Engine::resolveDeliveryPrice($product, $delivery);
        if ($unitPrice === null || !is_numeric($unitPrice) || (float)$unitPrice < 0) throw new GraphQL\Error\UserError('قیمت این روش تحویل در دسترس نیست.');
        if ($delivery === 'direct' && !$product->is_purchasable()) throw new GraphQL\Error\UserError('خرید مستقیم این محصول در دسترس نیست.');
        $clientPrice = isset($li['clientPrice']) && is_numeric($li['clientPrice']) ? (float)$li['clientPrice'] : null;
        return compact('product','productId','variationId','quantity','delivery','region','credentials','publicMeta','clientPrice') + ['deliveryMethod'=>$delivery,'unitPrice'=>(float)$unitPrice];
    }

    private static function revalidateCart(array $input): array
    {
        if (!is_user_logged_in()) {
            throw new GraphQL\Error\UserError('برای بررسی سبد خرید باید وارد حساب کاربری شوید.');
        }

        $lineItems = $input['lineItems'] ?? [];
        if (!is_array($lineItems) || !$lineItems || count($lineItems) > self::MAX_CART_QUANTITY) {
            throw new GraphQL\Error\UserError('سبد خرید شما نامعتبر است.');
        }

        $items = [];
        $valid = true;
        $changed = false;
        $firstCode = 'CART_VALID';
        $firstMessage = 'قیمت و موجودی سبد خرید به‌روز است.';

        foreach ($lineItems as $index => $li) {
            $productId = absint($li['productId'] ?? 0);
            $variationId = absint($li['variationId'] ?? 0);
            $quantity = (int)($li['quantity'] ?? 1);
            $status = 'ok';
            $message = '';
            $unitPrice = null;
            $regularPrice = null;
            $availableQuantity = null;
            $deliveryMethod = '';

            try {
                $line = self::validateLine((array)$li);
                $unitPrice = (float)$line['unitPrice'];
                $deliveryMethod = (string)$line['deliveryMethod'];
                $product = $line['product'];

                $regularPrice = $deliveryMethod === 'gift'
                    ? BTL_Price_Engine::priceValue($product->get_meta('_btl_gift_regular_price'))
                    : ($deliveryMethod === 'code'
                        ? BTL_Price_Engine::priceValue($product->get_meta('_btl_code_regular_price'))
                        : BTL_Price_Engine::priceValue($product->get_regular_price()));
                if ($regularPrice === null) $regularPrice = $unitPrice;

                if ($deliveryMethod === 'code') {
                    $availableQuantity = BTL_CdKey_Stock::availableCount((int)$line['productId'], (int)$line['variationId']);
                } elseif ($product->managing_stock()) {
                    $stockQty = $product->get_stock_quantity();
                    $availableQuantity = $stockQty === null ? null : max(0, (int)$stockQty);
                }

                if ($availableQuantity !== null && $availableQuantity < (int)$line['quantity']) {
                    $status = 'out_of_stock';
                    $message = $deliveryMethod === 'code'
                        ? 'موجودی CD Key کافی نیست.'
                        : 'موجودی این محصول کافی نیست.';
                    $valid = false;
                    $firstCode = 'OUT_OF_STOCK';
                    $firstMessage = $message;
                } elseif ($line['clientPrice'] !== null && abs((float)$line['clientPrice'] - $unitPrice) > 0.5) {
                    $status = 'price_changed';
                    $message = 'قیمت این آیتم به‌روزرسانی شده است.';
                    $changed = true;
                    $valid = false;
                    if ($firstCode === 'CART_VALID') {
                        $firstCode = 'PRICE_CHANGED';
                        $firstMessage = 'قیمت یک یا چند آیتم در سبد به‌روزرسانی شده است.';
                    }
                }
            } catch (GraphQL\Error\UserError $e) {
                $status = 'unavailable';
                $message = $e->getMessage();
                $valid = false;
                if ($firstCode === 'CART_VALID') {
                    $firstCode = 'PRODUCT_UNAVAILABLE';
                    $firstMessage = $message;
                }
            } catch (Throwable $e) {
                $status = 'unavailable';
                $message = 'بررسی این آیتم با خطا مواجه شد.';
                $valid = false;
                if ($firstCode === 'CART_VALID') {
                    $firstCode = 'INTERNAL_ERROR';
                    $firstMessage = $message;
                }
                BTL_Helpers::logger('CustomerOrders cart revalidation: ' . $e->getMessage());
            }

            $items[] = [
                'index' => (int)$index,
                'productId' => $productId,
                'variationId' => $variationId,
                'quantity' => $quantity,
                'deliveryMethod' => $deliveryMethod,
                'unitPrice' => $unitPrice,
                'regularPrice' => $regularPrice,
                'availableQuantity' => $availableQuantity,
                'status' => $status,
                'message' => $message,
            ];
        }

        return [
            'valid' => $valid,
            'changed' => $changed,
            'code' => $firstCode,
            'message' => $firstMessage,
            'items' => $items,
        ];
    }

    private static function credential(string $type, string $value): string
    {
        $clean = $type === 'password' ? $value : trim($value);
        if (trim($clean) === '' || strlen($clean) > 512 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $clean)) return '';
        if ($type === 'email' && !is_email($clean)) return '';
        return $clean;
    }
    private static function idempotencyKey(array $input): string
    {
        $key = trim((string)($input['idempotencyKey'] ?? ''));
        if ($key === '' && isset($_SERVER['HTTP_X_IDEMPOTENCY_KEY'])) $key = trim((string)wp_unslash($_SERVER['HTTP_X_IDEMPOTENCY_KEY']));
        if (!preg_match('/^[A-Za-z0-9._:-]{8,100}$/', $key)) {
            throw new GraphQL\Error\UserError('شناسه یکتای سفارش الزامی و نامعتبر است.');
        }
        return $key;
    }
    private static function payloadHash(array $validated, string $note): string
    {
        $payload = ['note'=>$note,'items'=>[]];
        foreach ($validated as $v) $payload['items'][] = ['p'=>$v['productId'],'v'=>$v['variationId'],'q'=>$v['quantity'],'d'=>$v['deliveryMethod'],'r'=>$v['region'],'m'=>$v['publicMeta'],'c'=>array_map(static fn($x)=>hash('sha256',$x),$v['credentials'])];
        return hash('sha256', wp_json_encode($payload));
    }
    private static function claimRequest(int $userId, string $key, string $hash, string $attemptToken): array
    {
        global $wpdb;
        $table = self::table();
        $now = current_time('mysql', true);

        $inserted = (int) $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$table} (customer_id,idempotency_key,payload_hash,state,reservation_token,created_at,updated_at) VALUES (%d,%s,%s,'processing',%s,%s,%s)",
            $userId, $key, $hash, $attemptToken, $now, $now
        ));

        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE customer_id=%d AND idempotency_key=%s",
            $userId, $key
        ));
        if (!$row) {
            throw new GraphQL\Error\UserError('امکان ثبت درخواست وجود ندارد.');
        }

        if ($inserted === 1) {
            return ['id' => (int) $row->id];
        }

        if (!hash_equals((string) $row->payload_hash, $hash)) {
            throw new GraphQL\Error\UserError('کلید تکرار برای درخواست متفاوت استفاده شده است.');
        }

        if ((string) $row->state === 'completed' && $row->order_id) {
            $order = wc_get_order((int) $row->order_id);
            if ($order) return ['order' => $order];
        }

        if ((string) $row->state === 'processing') {
            $cutoff = gmdate('Y-m-d H:i:s', time() - 600);
            $oldOrder = $row->order_id ? wc_get_order((int) $row->order_id) : false;

            if ($oldOrder && $oldOrder->get_meta('_btl_checkout_committed') === 'yes' && BTL_Payment_Gateway::storedPaymentUrl($oldOrder) !== '') {
                self::completeRequest((int) $row->id, (int) $row->order_id, (string) $row->reservation_token);
                return ['order' => $oldOrder];
            }
            if (strtotime((string) $row->updated_at) > time() - 600) {
                throw new GraphQL\Error\UserError('این سفارش در حال ثبت است.');
            }
            if ($oldOrder && $oldOrder->get_meta('_btl_checkout_committed') === 'yes') {
                self::completeRequest((int) $row->id, (int) $row->order_id, (string) $row->reservation_token);
                return ['order' => $oldOrder];
            }
            if ($oldOrder && !in_array($oldOrder->get_status(), ['pending', 'checkout-draft'], true)) {
                throw new GraphQL\Error\UserError('سفارش قبلی نیازمند بررسی پشتیبانی است.');
            }

            $oldReservationToken = (string) $row->reservation_token;
            $claimed = $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET state='processing',order_id=NULL,reservation_token=%s,updated_at=%s
                 WHERE id=%d AND state='processing' AND updated_at<%s",
                $attemptToken, $now, (int) $row->id, $cutoff
            ));
            if ((int) $claimed !== 1) {
                throw new GraphQL\Error\UserError('این سفارش در حال ثبت است.');
            }
            if ($row->order_id) {
                BTL_CdKey_Stock::releaseReservedForOrder((int) $row->order_id, $oldReservationToken);
                BTL_Secure_Fields::deleteByOrder((int) $row->order_id);
                if ($oldOrder) {
                    try { $oldOrder->delete(true); } catch (Throwable $ignored) {}
                }
            }
            return ['id' => (int) $row->id];
        }

        $claimed = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET state='processing',order_id=NULL,reservation_token=%s,updated_at=%s WHERE id=%d AND state='failed'",
            $attemptToken,
            $now,
            (int) $row->id
        ));
        if ((int) $claimed !== 1) {
            throw new GraphQL\Error\UserError('این سفارش هم‌زمان در حال ثبت یا پردازش است.');
        }
        return ['id' => (int) $row->id];
    }
    public static function recoverStaleRequests(): void
    {
        if (get_transient('btl_checkout_recovery_running')) return;
        set_transient('btl_checkout_recovery_running', '1', 300);
        global $wpdb; $table=self::table();
        $rows=$wpdb->get_results($wpdb->prepare("SELECT id,order_id,reservation_token FROM {$table} WHERE state='processing' AND updated_at<%s ORDER BY id ASC LIMIT 20",gmdate('Y-m-d H:i:s',time()-600)));
        foreach($rows?:[] as $row){
            $recoveryToken = wp_generate_password(40, false, false);
            $oldReservationToken=(string)$row->reservation_token;
            $claimed = (int)$wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET reservation_token=%s,updated_at=%s WHERE id=%d AND state='processing' AND updated_at<%s",
                $recoveryToken, current_time('mysql', true), (int)$row->id, gmdate('Y-m-d H:i:s', time()-600)
            ));
            if ($claimed !== 1) continue;
            $orderId=(int)$row->order_id;
            $order=$orderId>0?wc_get_order($orderId):false;
            if($order && $order->get_meta('_btl_checkout_committed')==='yes'){
                if(in_array($order->get_status(),['processing','completed'],true))BTL_CdKey_Stock::maybe_assign_on_status_change($orderId,$order->get_status(),$order->get_status(),$order);
                self::completeRequest((int)$row->id,$orderId,$recoveryToken);
                continue;
            }
            if($orderId>0){
                BTL_CdKey_Stock::releaseReservedForOrder($orderId,$oldReservationToken);
                BTL_Secure_Fields::deleteByOrder($orderId);
                if($order && in_array($order->get_status(),['pending','checkout-draft'],true)){try{$order->delete(true);}catch(Throwable $ignored){}}
            }
            self::failRequest((int)$row->id,$recoveryToken);
        }
        $orphans=wc_get_orders(['status'=>['pending','checkout-draft'],'limit'=>20,'date_created'=>'<'.(time()-600),'orderby'=>'date','order'=>'ASC']);
        foreach($orphans as $orphan){
            if($orphan instanceof WC_Order && $orphan->get_created_via()==='btl_graphql' && $orphan->get_meta('_btl_checkout_committed')!=='yes'){
                $oid=(int)$orphan->get_id();
                BTL_CdKey_Stock::releaseReservedForOrder($oid);
                BTL_Secure_Fields::deleteByOrder($oid);
                try{$orphan->delete(true);}catch(Throwable $ignored){}
            }
        }

        $unpaid = wc_get_orders([
            'status' => ['pending', 'checkout-draft', 'failed'],
            'limit' => 50,
            'date_created' => '<' . (time() - self::UNPAID_ORDER_TTL),
            'orderby' => 'date',
            'order' => 'ASC',
            'return' => 'objects',
        ]);
        foreach ($unpaid as $order) {
            if (!$order instanceof WC_Order || $order->is_paid()) continue;
            if (trim((string) $order->get_meta('_btl_pay_verified_trace')) !== '') continue;
            if ($order->get_created_via() !== 'btl_graphql') continue;
            $orderId = (int)$order->get_id();
            BTL_CdKey_Stock::releaseReservedForOrder($orderId);
            $order->update_meta_data('_btl_auto_cancelled_at', gmdate('c'));
            $order->save();
            $order->update_status('cancelled', 'لغو خودکار سفارش پرداخت‌نشده پس از دو ساعت.');
                        $customerId = (int) $order->get_customer_id();
            if ($customerId > 0) {
                BTL_Notifications::push(
                    $customerId,
                    'سفارش پرداخت‌نشده لغو شد',
                    'سفارش #' . $order->get_order_number() . ' به دلیل عدم پرداخت لغو شد. از بخش «سفارش‌های من» می‌توانید دوباره پرداخت یا ثبت کنید.',
                    '/my-account/orders',
                    'order'
                );
            }
        }
    }
    private static function attachOrder(int $id,int $orderId,string $token): void
    {
        global $wpdb;
        $updated=$wpdb->query($wpdb->prepare(
            "UPDATE " . self::table() . " SET order_id=%d,updated_at=%s WHERE id=%d AND state='processing' AND reservation_token=%s AND order_id IS NULL",
            $orderId, current_time('mysql',true), $id, $token
        ));
        if ((int)$updated !== 1) throw new RuntimeException('checkout_claim_lost');
    }
    private static function completeRequest(int $id,int $orderId,string $token): bool
    {
        global $wpdb;
        $updated=$wpdb->query($wpdb->prepare(
            "UPDATE " . self::table() . " SET state='completed',order_id=%d,updated_at=%s WHERE id=%d AND state='processing' AND reservation_token=%s",
            $orderId, current_time('mysql',true), $id, $token
        ));
        return (int)$updated === 1;
    }
    private static function failRequest(int $id,string $token): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE " . self::table() . " SET state='failed',updated_at=%s WHERE id=%d AND state='processing' AND reservation_token=%s",
            current_time('mysql',true), $id, $token
        ));
    }
    private static function orderPayload(WC_Order $order, ?string $paymentUrl = null): array
    {
        if ($paymentUrl === null) {
            $paymentUrl = BTL_Payment_Gateway::storedPaymentUrl($order);
            if ($paymentUrl === '' && !$order->is_paid()) {
                $paymentUrl = $order->get_checkout_payment_url();
            }
        }

        return [
            'databaseId' => $order->get_id(),
            'orderKey' => $order->get_order_key(),
            'orderNumber' => $order->get_order_number(),
            'total' => $order->get_total(),
            'status' => strtoupper($order->get_status()),
            'paymentUrl' => $paymentUrl,
        ];
    }
    private static function myOrders(array $args): array
    {
        if (!is_user_logged_in()) {
            throw new GraphQL\Error\UserError('باید وارد حساب کاربری شوید.');
        }

        $userId = get_current_user_id();
        $first = min(max((int)($args['first'] ?? 10), 1), 30);
        $offset = BTL_Customer_Tickets::decodeCursor($args['after'] ?? null);

        $default = array_map(static fn($key): string => str_replace('wc-', '', (string)$key), array_keys(wc_get_order_statuses()));
        $allowed = array_merge($default, ['checkout-draft']);
        $requested = array_map(static fn($value): string => str_replace('_', '-', strtolower((string)$value)), (array)($args['statuses'] ?? []));
        $statuses = array_values(array_intersect($requested, $allowed));
        if (!$statuses) {
            $statuses = $default;
        }

        $search = strtr((string)($args['search'] ?? ''), [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        $search = (string) preg_replace('/\D/', '', $search);

        $base = [
            'customer_id' => $userId,
            'status' => $statuses,
            'orderby' => 'date',
            'order' => 'DESC',
            'return' => 'objects',
        ];

        if ($search !== '') {
            $all = wc_get_orders($base + ['limit' => 200]);
            $matched = array_values(array_filter(
                $all,
                static fn($order): bool => $order instanceof WC_Order && str_contains((string)$order->get_order_number(), $search)
            ));
            $orders = array_slice($matched, $offset, $first + 1);
        } else {
            $orders = wc_get_orders($base + ['limit' => $first + 1, 'offset' => $offset]);
        }

        $hasNext = count($orders) > $first;
        $orders = array_slice($orders, 0, $first);

        $orderIds = array_map(static fn(WC_Order $order): int => (int)$order->get_id(), $orders);
        $cdCounts = $orderIds ? BTL_Secure_Fields::countsByOrders($orderIds, 'cdkey') : [];

        return [
            'nodes' => array_map(
                static fn(WC_Order $order): array => self::myOrderPayload($order, $cdCounts[(int)$order->get_id()] ?? []),
                $orders
            ),
            'pageInfo' => [
                'hasNextPage' => $hasNext,
                'endCursor' => BTL_Customer_Tickets::encodeCursor($offset + count($orders)),
            ],
        ];
    }

    private static function myOrderPayload(WC_Order $order, array $cdCounts): array
    {
        $summary = BTL_Order_Retry::summaryFor($order);
        $status = $order->get_status();

        $cancelledAt = null;
        if (in_array($status, ['cancelled', 'failed'], true)) {
            $explicit = (string)$order->get_meta('_btl_user_cancelled_at');
            if ($explicit === '') {
                $explicit = (string)$order->get_meta('_btl_auto_cancelled_at');
            }
            $modified = $order->get_date_modified();
            $cancelledAt = $explicit !== '' ? $explicit : ($modified ? $modified->date('c') : null);
        }

        $items = [];
        foreach ($order->get_items('line_item') as $itemId => $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }

            $quantity = max(1, (int)$item->get_quantity());
            $delivery = sanitize_key((string)$item->get_meta('روش تحویل'));

            $metaData = [];
            foreach (['روش تحویل', 'ریجن', 'ویژگی'] as $key) {
                $value = $item->get_meta($key);
                if (is_scalar($value) && (string)$value !== '') {
                    $metaData[] = ['key' => $key, 'value' => (string)$value];
                }
            }
                $message = in_array($delivery, ['direct', 'gift'], true)
                ? trim((string)$item->get_meta(BTL_Credential_Retention::META_CUSTOMER_MESSAGE))
                : '';

            $items[] = [
                'id' => 'item_' . (int)$itemId,
                'databaseId' => (int)$itemId,
                'quantity' => $quantity,
                'total' => (string)$item->get_total(),
                'fulfillmentStatus' => sanitize_key((string)$item->get_meta('_fulfillment_status')) ?: 'queued',
                'cdkeyReady' => $delivery === 'code' && (int)($cdCounts[(int)$itemId] ?? 0) >= $quantity,
                'btlProductId' => (int)$item->get_product_id(),
                'btlVariationId' => (int)$item->get_variation_id(),
                'btlUnitPrice' => round((float)$item->get_total() / $quantity, 2),
                'customerMessage' => $message !== '' ? $message : null,
                'product' => ['node' => ['databaseId' => (int)$item->get_product_id(), 'name' => $item->get_name()]],
                'metaData' => $metaData,
            ];
        }

        $created = $order->get_date_created();

        return [
            'id' => 'order_' . (int)$order->get_id(),
            'databaseId' => (int)$order->get_id(),
            'orderNumber' => (string)$order->get_order_number(),
            'status' => strtoupper(str_replace('-', '_', $status)),
            'date' => $created ? $created->date('c') : null,
            'cancelledAt' => $cancelledAt,
            'total' => (string)$order->get_total(),
            'paymentState' => $summary['paymentState'],
            'fulfillmentSummary' => $summary['fulfillmentSummary'],
            'retryMode' => $summary['retryMode'],
            'payDeadline' => $summary['payDeadline'],
            'lineItems' => ['nodes' => $items],
        ];
    }

    private static function variationRegionValue(WC_Product $product): ?string
    {
        if (!$product->is_type('variation')) return null;
        foreach ($product->get_variation_attributes() as $key=>$value) { $taxonomy=str_replace('attribute_','',$key); if(stripos($taxonomy,'region')!==false || strpos($taxonomy,'ریجن')!==false)return (string)$value; }
        return null;
    }
}
