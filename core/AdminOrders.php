<?php
defined('ABSPATH') || exit;

final class BTL_Admin_Orders
{
    private const FULFILLMENT_STATUSES = [
        'queued' => true,
        'logging_in' => true,
        'processing' => true,
        'completed' => true,
    ];

    private const LIST_STATUSES = ['pending', 'on-hold', 'processing', 'completed', 'cancelled', 'failed', 'refunded'];
    private const DEFAULT_STATUSES = ['pending', 'on-hold', 'processing', 'completed'];

    public static function boot(): void
    {
        add_action('graphql_register_types', [self::class, 'register'], 12);
    }

    public static function register(): void
    {
        register_graphql_object_type('BtlAdminCredential', [
            'fields' => [
                'type' => ['type' => 'String'],
                'value' => ['type' => 'String'],
            ],
        ]);
        if (!btl_is_admin_graphql_request()) return;
        register_graphql_object_type('BtlAdminOrderItem', [
            'fields' => [
                'databaseId' => ['type' => 'Int'],
                'productId' => ['type' => 'Int'],
                'variationId' => ['type' => 'Int'],
                'productName' => ['type' => 'String'],
                'quantity' => ['type' => 'Int'],
                'deliveryMethod' => ['type' => 'String'],
                'deliveredQuantity' => ['type' => 'Int'],
                'fulfillmentStatus' => ['type' => 'String'],
                'credentialTypes' => ['type' => ['list_of' => 'String']],
                'wipeAt' => ['type' => 'String'],
                'credentialsWiped' => ['type' => 'Boolean'],
                'customerMessage' => ['type' => 'String'],
            ],
        ]);

        register_graphql_object_type('BtlAdminOrderNote', [
            'fields' => [
                'id' => ['type' => 'Int'],
                'content' => ['type' => 'String'],
                'date' => ['type' => 'String'],
                'author' => ['type' => 'String'],
            ],
        ]);

        register_graphql_object_type('BtlAdminOrder', [
            'fields' => [
                'databaseId' => ['type' => 'Int'],
                'orderNumber' => ['type' => 'String'],
                'status' => ['type' => 'String'],
                'paymentStatus' => ['type' => 'String'],
                'fulfillmentStatus' => ['type' => 'String'],
                'total' => ['type' => 'String'],
                'currency' => ['type' => 'String'],
                'date' => ['type' => 'String'],
                'customerId' => ['type' => 'Int'],
                'customerName' => ['type' => 'String'],
                'customerEmail' => ['type' => 'String'],
                'items' => ['type' => ['list_of' => 'BtlAdminOrderItem']],
                'notes' => ['type' => ['list_of' => 'BtlAdminOrderNote']],
                'linkedTicketIds' => ['type' => ['list_of' => 'Int']],
            ],
        ]);

        register_graphql_object_type('BtlAdminOrderConnection', [
            'fields' => [
                'nodes' => ['type' => ['list_of' => 'BtlAdminOrder']],
                'pageInfo' => ['type' => 'BtlCursorPageInfo'],
            ],
        ]);

        register_graphql_field('RootQuery', 'adminOrders', [
            'type' => 'BtlAdminOrderConnection',
            'args' => [
                'first' => ['type' => 'Int'],
                'after' => ['type' => 'String'],
                'status' => ['type' => 'String'],
                'search' => ['type' => 'String'],
                'order' => ['type' => 'String'],
            ],
            'resolve' => static function ($root, array $args): array {
                self::assertPermission('orders.read');

                $first = min(max((int)($args['first'] ?? 20), 1), 50);
                $offset = BTL_Customer_Tickets::decodeCursor($args['after'] ?? null);
                $status = sanitize_key((string)($args['status'] ?? ''));
                $search = trim(self::normalizeDigits(sanitize_text_field((string)($args['search'] ?? ''))));
                $direction = strtolower((string)($args['order'] ?? 'desc')) === 'asc' ? 'ASC' : 'DESC';
                $statuses = in_array($status, self::LIST_STATUSES, true) ? [$status] : self::DEFAULT_STATUSES;

                $queryArgs = [
                    'limit' => $first + 1,
                    'offset' => $offset,
                    'orderby' => 'date',
                    'order' => $direction,
                    'return' => 'objects',
                    'status' => $statuses,
                ];

                if ($search !== '') {
                    if (ctype_digit($search)) {
                        $found = wc_get_order((int)$search);
                        $orders = $found instanceof WC_Order && in_array($found->get_status(), $statuses, true) ? [$found] : [];
                        return self::connection($orders, false, 0);
                    }

                    if (is_email($search)) {
                        $queryArgs['billing_email'] = $search;
                    } else {
                        $customerIds = get_users([
                            'search' => '*' . $search . '*',
                            'search_columns' => ['user_login', 'user_email', 'user_nicename', 'display_name'],
                            'fields' => 'ID',
                            'number' => 25,
                        ]);
                        if (!$customerIds) {
                            return self::connection([], false, 0);
                        }
                        $queryArgs['customer_id'] = array_map('intval', $customerIds);
                    }
                }

                $orders = wc_get_orders($queryArgs);
                $hasNext = count($orders) > $first;
                if ($hasNext) {
                    $orders = array_slice($orders, 0, $first);
                }

                return self::connection($orders, $hasNext, $offset);
            },
        ]);

        register_graphql_field('RootQuery', 'adminOrder', [
            'type' => 'BtlAdminOrder',
            'args' => ['id' => ['type' => ['non_null' => 'Int']]],
            'resolve' => static function ($root, array $args): ?array {
                self::assertPermission('orders.read');
                $order = wc_get_order((int)$args['id']);
                return $order instanceof WC_Order ? self::orderPayload($order, true) : null;
            },
        ]);

        register_graphql_field('RootQuery', 'adminProcessingOrdersCount', [
            'type' => 'Int',
            'resolve' => static function (): int {
                if (!BTL_Admin_Permissions::can(get_current_user_id(), 'orders.read')) {
                    return 0;
                }

                return (int)BTL_Cache::remember('admin_processing_orders_count', static function (): int {
                    $result = wc_get_orders([
                        'status' => ['processing'],
                        'limit' => 1,
                        'return' => 'ids',
                        'paginate' => true,
                    ]);

                    return is_object($result) && isset($result->total) ? (int)$result->total : 0;
                }, 'btl', 10);
            },
        ]);

        register_graphql_mutation('adminAddOrderNote', [
            'inputFields' => [
                'orderId' => ['type' => ['non_null' => 'Int']],
                'content' => ['type' => ['non_null' => 'String']],
            ],
            'outputFields' => ['success' => ['type' => 'Boolean']],
            'mutateAndGetPayload' => static function (array $input): array {
                self::assertPermission('orders.write');
                $order = wc_get_order((int)$input['orderId']);
                $content = wp_kses_post(trim((string)$input['content']));
                if (!$order || $content === '') {
                    throw new GraphQL\Error\UserError('سفارش یا متن یادداشت نامعتبر است.');
                }

                $order->add_order_note($content, false, true);
                BTL_Admin_Audit::record(get_current_user_id(), 'ORDER_NOTE_ADDED', 'order', (int)$order->get_id(), 'success', ['length' => mb_strlen(wp_strip_all_tags($content))]);
                return ['success' => true];
            },
        ]);

        register_graphql_mutation('adminUpdateOrderStatus', [
            'inputFields' => [
                'orderId' => ['type' => ['non_null' => 'Int']],
                'status' => ['type' => ['non_null' => 'String']],
            ],
            'outputFields' => [
                'success' => ['type' => 'Boolean'],
                'status' => ['type' => 'String'],
            ],
            'mutateAndGetPayload' => static function (array $input): array {
                self::assertPermission('orders.write');
                $order = wc_get_order((int)$input['orderId']);
                $status = sanitize_key((string)$input['status']);
                $allowed = array_map(static fn($key) => str_replace('wc-', '', $key), array_keys(wc_get_order_statuses()));
                if (!$order || !in_array($status, $allowed, true)) {
                    throw new GraphQL\Error\UserError('سفارش یا وضعیت نامعتبر است.');
                }

                $old = $order->get_status();
                if ($status === 'completed') {
                    $payload = self::orderPayload($order, false);
                    if (($payload['fulfillmentStatus'] ?? 'queued') !== 'completed') {
                        throw new GraphQL\Error\UserError('سفارش تا تحویل کامل اقلام قابل Completed شدن نیست.');
                    }
                }
                if ($old !== $status) {
                    $order->update_status($status, 'Admin Operations Center');
                    BTL_Cache::delete('admin_processing_orders_count');
                    BTL_Admin_Audit::record(get_current_user_id(), 'ORDER_STATUS_CHANGE', 'order', (int)$order->get_id(), 'success', ['from' => $old, 'to' => $status]);
                }

                return ['success' => true, 'status' => $order->get_status()];
            },
        ]);

        register_graphql_mutation('adminUpdateOrderItemFulfillment', [
            'inputFields' => [
                'orderId' => ['type' => ['non_null' => 'Int']],
                'itemId' => ['type' => ['non_null' => 'Int']],
                'status' => ['type' => ['non_null' => 'String']],
            ],
            'outputFields' => [
                'success' => ['type' => 'Boolean'],
                'status' => ['type' => 'String'],
            ],
            'mutateAndGetPayload' => static function (array $input): array {
                self::assertPermission('orders.fulfill');
                $order = wc_get_order((int)$input['orderId']);
                $itemId = (int)$input['itemId'];
                $status = sanitize_key((string)$input['status']);
                if (!$order || !isset(self::FULFILLMENT_STATUSES[$status])) {
                    throw new GraphQL\Error\UserError('سفارش یا وضعیت تحویل نامعتبر است.');
                }

                $item = $order->get_item($itemId);
                if (!$item instanceof WC_Order_Item_Product) {
                    throw new GraphQL\Error\UserError('آیتم سفارش یافت نشد.');
                }

                $delivery = sanitize_key((string)$item->get_meta('روش تحویل'));
                if (!in_array($delivery, ['direct', 'gift'], true)) {
                    throw new GraphQL\Error\UserError('تحویل این نوع آیتم در این فاز مدیریت نمی‌شود.');
                }

                $previous = sanitize_key((string)$item->get_meta('_fulfillment_status')) ?: 'queued';
                $rank = ['queued' => 0, 'logging_in' => 1, 'processing' => 2, 'completed' => 3];
                if ($previous === 'completed' && $status !== 'completed') {
                    if (BTL_Credential_Retention::state($item)['wiped']) {
                        throw new GraphQL\Error\UserError('اطلاعات ورود حذف شده و بازگرداندن وضعیت ممکن نیست.');
                    }
                } elseif ($rank[$status] < ($rank[$previous] ?? 0)) {
                    throw new GraphQL\Error\UserError('بازگرداندن وضعیت تحویل به عقب مجاز نیست.');
                }
                if ($status === $previous) {
                    return ['success' => true, 'status' => $status];
                }

                $item->update_meta_data('_fulfillment_status', $status);
                BTL_Credential_Retention::apply($item, (int)$order->get_id(), $previous, $status);
                $item->save();

                if ($previous === 'completed' && $status !== 'completed' && $order->get_status() === 'completed') {
                    $order->update_status('processing', 'بازگشت وضعیت تحویل آیتم توسط ادمین.');
                }
                BTL_Admin_Audit::record(get_current_user_id(), 'ORDER_FULFILLMENT', 'order_item', $itemId, 'success', ['order_id' => (int)$order->get_id(), 'from' => $previous, 'to' => $status]);

                if ($status === 'completed' && $previous !== 'completed' && !$item->get_meta('_btl_completion_notification_sent', true)) {
                    $item->update_meta_data('_btl_completion_notification_sent', gmdate('c'));
                    $item->save();
                    $customerId = (int)$order->get_customer_id();
                    if ($customerId) {
                        BTL_Notifications::push($customerId, 'تحویل سفارش شما تکمیل شد ✅', sprintf('آیتم «%s» از سفارش شما آماده و تحویل داده شد.', $item->get_name()), '/my-account/orders', 'order');
                    }
                }

                return ['success' => true, 'status' => $status];
            },
        ]);

        register_graphql_mutation('adminRevealOrderCredentials', [
            'inputFields' => [
                'orderId' => ['type' => ['non_null' => 'Int']],
                'itemId' => ['type' => ['non_null' => 'Int']],
            ],
            'outputFields' => [
                'credentials' => ['type' => ['list_of' => 'BtlAdminCredential']],
            ],
            'mutateAndGetPayload' => static function (array $input): array {
                self::assertPermission('orders.fulfill');
                $orderId = (int)$input['orderId'];
                $itemId = (int)$input['itemId'];
                $order = wc_get_order($orderId);
                $item = $order ? $order->get_item($itemId) : false;
                if (!$order || !$item instanceof WC_Order_Item_Product) {
                    throw new GraphQL\Error\UserError('آیتم سفارش یافت نشد.');
                }

                BTL_Order_Security_Hooks::encrypt_secure_meta($itemId, $item, $orderId);

                if (!in_array(sanitize_key((string)$item->get_meta('روش تحویل')), ['direct', 'gift'], true)) {
                    throw new GraphQL\Error\UserError('این آیتم اطلاعات ورود ندارد.');
                }
                if (!self::isPaymentVerified($order)) {
                    throw new GraphQL\Error\UserError('سفارش هنوز پرداخت نشده است.');
                }

                $retention = BTL_Credential_Retention::state($item);
                if ($retention['expired']) {
                    BTL_Credential_Retention::wipe($orderId, $itemId, $item);
                    $retention = BTL_Credential_Retention::state($item);
                }
                if ($retention['wiped']) {
                    throw new GraphQL\Error\UserError('اطلاعات ورود این آیتم حذف شده است.');
                }

                $values = BTL_Secure_Fields::revealCredentialsForStaff($orderId, $itemId, get_current_user_id());
                $credentials = [];
                foreach (['email', 'password', 'battletag'] as $type) {
                    if (isset($values[$type])) {
                        $credentials[] = ['type' => $type, 'value' => $values[$type]];
                    }
                }

                BTL_Admin_Audit::record(get_current_user_id(), 'ORDER_CREDENTIALS_REVEAL', 'order_item', $itemId, 'success', [
                    'order_id' => $orderId,
                    'fields' => array_keys($values),
                ]);

                return ['credentials' => $credentials];
            },
        ]);

        register_graphql_mutation('adminSetOrderItemMessage', [
            'inputFields' => [
                'orderId' => ['type' => ['non_null' => 'Int']],
                'itemId' => ['type' => ['non_null' => 'Int']],
                'message' => ['type' => 'String'],
            ],
            'outputFields' => ['success' => ['type' => 'Boolean']],
            'mutateAndGetPayload' => static function (array $input): array {
                self::assertPermission('orders.fulfill');
                $order = wc_get_order((int)$input['orderId']);
                $item = $order ? $order->get_item((int)$input['itemId']) : false;
                if (!$order || !$item instanceof WC_Order_Item_Product) {
                    throw new GraphQL\Error\UserError('آیتم سفارش یافت نشد.');
                }
                if (!in_array(sanitize_key((string)$item->get_meta('روش تحویل')), ['direct', 'gift'], true)) {
                    throw new GraphQL\Error\UserError('این آیتم پیام‌پذیر نیست.');
                }

                $message = trim(sanitize_textarea_field((string)($input['message'] ?? '')));
                if (mb_strlen($message) > 500) {
                    throw new GraphQL\Error\UserError('متن پیام بیش از حد مجاز است.');
                }

                if ($message === '') {
                    $item->delete_meta_data(BTL_Credential_Retention::META_CUSTOMER_MESSAGE);
                } else {
                    $item->update_meta_data(BTL_Credential_Retention::META_CUSTOMER_MESSAGE, $message);
                }
                $item->save_meta_data();

                $customerId = (int)$order->get_customer_id();
                if ($message !== '' && $customerId) {
                    BTL_Notifications::push(
                        $customerId,
                        'پیام جدید درباره سفارش شما',
                        sprintf('برای سفارش #%s پیامی از پشتیبانی ثبت شد. از بخش سفارش‌ها ببینید و در صورت نیاز تیکت ثبت کنید.', $order->get_order_number()),
                        '/my-account/orders',
                        'order'
                    );
                }

                BTL_Admin_Audit::record(get_current_user_id(), 'ORDER_ITEM_MESSAGE', 'order_item', (int)$item->get_id(), 'success', ['order_id' => (int)$order->get_id()]);
                return ['success' => true];
            },
        ]);
    }

    private static function normalizeDigits(string $value): string
    {
        return strtr($value, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
    }

    private static function customerInfo(WC_Order $order): array
    {
        $customerId = (int)$order->get_customer_id();
        $user = $customerId ? get_userdata($customerId) : false;

        $name = trim((string)$order->get_formatted_billing_full_name());
        if ($name === '' && $user instanceof WP_User) {
            $name = trim((string)$user->display_name);
        }

        $email = trim((string)$order->get_billing_email());
        if ($email === '' && $user instanceof WP_User) {
            $email = trim((string)$user->user_email);
        }
        if (str_ends_with(strtolower($email), '@phone.arena2battle.local')) {
            $email = '';
        }

        return [
            'id' => $customerId ?: null,
            'name' => $name,
            'email' => $email,
        ];
    }

    private static function connection(array $orders, bool $hasNext, int $offset): array
    {
        $orderIds = array_map(static fn(WC_Order $order): int => (int)$order->get_id(), $orders);
        $cdkeyCountsByOrder = $orderIds ? BTL_Secure_Fields::countsByOrders($orderIds, 'cdkey') : [];

        return [
            'nodes' => array_map(static function (WC_Order $order) use ($cdkeyCountsByOrder): array {
                $counts = $cdkeyCountsByOrder[(int)$order->get_id()] ?? [];
                return self::orderPayload($order, false, $counts);
            }, $orders),
            'pageInfo' => [
                'hasNextPage' => $hasNext,
                'endCursor' => BTL_Customer_Tickets::encodeCursor($offset + count($orders)),
            ],
        ];
    }

    private static function assertPermission(string $permission): void
    {
        if (!BTL_Admin_Permissions::can(get_current_user_id(), $permission)) {
            throw new GraphQL\Error\UserError('دسترسی غیرمجاز.');
        }
    }

    private static function isPaymentVerified(WC_Order $order): bool
    {
        return $order->is_paid() || trim((string)$order->get_meta('_btl_pay_verified_trace')) !== '';
    }

    public static function payloadForExternal(WC_Order $order, ?array $cdkeyCounts = null): array
    {
        return self::orderPayload($order, false, $cdkeyCounts);
    }

    private static function orderPayload(WC_Order $order, bool $detail = false, ?array $cdkeyCounts = null): array
    {
        $items = [];
        $allCompleted = true;
        $anyProgress = false;
        $customer = self::customerInfo($order);
        $cdkeyCounts ??= BTL_Secure_Fields::countsByOrder((int)$order->get_id(), 'cdkey');

        if ($detail) {
            foreach ($order->get_items('line_item') as $legacyItemId => $legacyItem) {
                if ($legacyItem instanceof WC_Order_Item_Product) {
                    BTL_Order_Security_Hooks::encrypt_secure_meta((int)$legacyItemId, $legacyItem, (int)$order->get_id());
                }
            }
        }

        $credentialTypes = $detail ? BTL_Secure_Fields::credentialTypesByOrder((int)$order->get_id()) : [];

        foreach ($order->get_items('line_item') as $itemId => $item) {
            if (!$item instanceof WC_Order_Item_Product) {
                continue;
            }

            $quantity = max(0, (int)$item->get_quantity());
            $delivery = sanitize_key((string)$item->get_meta('روش تحویل'));
            $delivered = 0;
            $status = 'queued';

            if ($delivery === 'code') {
                $delivered = (int)($cdkeyCounts[(int)$itemId] ?? 0);
                $delivered = min($delivered, $quantity);
                $status = $delivered >= $quantity ? 'completed' : ($delivered > 0 ? 'processing' : 'queued');
            } else {
                $status = sanitize_key((string)$item->get_meta('_fulfillment_status')) ?: 'queued';
                $delivered = $status === 'completed' ? $quantity : 0;
            }

            if ($status !== 'completed') {
                $allCompleted = false;
                if ($status !== 'queued' || $delivered > 0) $anyProgress = true;
            } else {
                $anyProgress = true;
            }

            $retention = BTL_Credential_Retention::state($item);
            if ($detail && $retention['expired']) {
                BTL_Credential_Retention::wipe((int)$order->get_id(), (int)$itemId, $item);
                $retention = BTL_Credential_Retention::state($item);
                unset($credentialTypes[(int)$itemId]);
            }
            $customerMessage = trim((string)$item->get_meta(BTL_Credential_Retention::META_CUSTOMER_MESSAGE));

            $items[] = [
                'databaseId' => (int)$itemId,
                'productId' => (int)$item->get_product_id(),
                'variationId' => (int)$item->get_variation_id(),
                'productName' => $item->get_name(),
                'quantity' => $quantity,
                'deliveryMethod' => $delivery ?: 'unknown',
                'deliveredQuantity' => $delivered,
                'fulfillmentStatus' => $status,
                'credentialTypes' => $detail && $delivery !== 'code' ? array_values($credentialTypes[(int)$itemId] ?? []) : [],
                'wipeAt' => $retention['wipeAt'],
                'credentialsWiped' => $retention['wiped'],
                'customerMessage' => $customerMessage !== '' ? $customerMessage : null,
            ];
        }

        $payload = [
            'databaseId' => (int)$order->get_id(),
            'orderNumber' => (string)$order->get_order_number(),
            'status' => (string)$order->get_status(),
            'paymentStatus' => self::isPaymentVerified($order) ? 'paid' : 'unpaid',
            'fulfillmentStatus' => !$items ? 'completed' : ($allCompleted ? 'completed' : ($anyProgress ? 'processing' : 'queued')),
            'total' => (string)$order->get_total(),
            'currency' => (string)$order->get_currency(),
            'date' => $order->get_date_created() ? $order->get_date_created()->date(DATE_ATOM) : null,
            'customerId' => $customer['id'],
            'customerName' => $customer['name'],
            'customerEmail' => $customer['email'],
            'items' => $items,
            'notes' => [],
            'linkedTicketIds' => [],
        ];

        if (!$detail) {
            return $payload;
        }

        $notes = function_exists('wc_get_order_notes') ? wc_get_order_notes(['order_id' => (int)$order->get_id(), 'type' => 'internal', 'limit' => 50]) : [];
        $payload['notes'] = array_map(static function ($note): array {
            return [
                'id' => (int)$note->id,
                'content' => (string)$note->content,
                'date' => isset($note->date_created) && $note->date_created ? $note->date_created->date(DATE_ATOM) : null,
                'author' => (string)($note->added_by ?? ''),
            ];
        }, $notes);

        global $wpdb;
        $ticketIds = $wpdb->get_col($wpdb->prepare(
            "SELECT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON pm.post_id=p.ID WHERE p.post_type=%s AND pm.meta_key=%s AND pm.meta_value=%d ORDER BY p.ID DESC LIMIT 50",
            'support_ticket', 'linked_order_id', (int)$order->get_id()
        ));
        $payload['linkedTicketIds'] = array_map('intval', $ticketIds ?: []);

        return $payload;
    }
}