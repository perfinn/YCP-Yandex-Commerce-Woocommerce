<?php
/**
 * Plugin Name: Perfinn YCP Checkout для Яндекса
 * Plugin URI:  https://github.com/perfinn/YCP-Yandex-Commerce-Woocommerce
 * Description: Неофициальная интеграция магазина с Яндекс Чекаутом по протоколу YCP. API v1, автосоздание заказов, лог запросов. Плагин не связан с компанией Yandex.
 * Version:     1.0.4
 * Author:      Perfinn
 * Author URI:  https://perfinn.ru
 * Support:     info@perfinn.ru
 * License:     GPL-2.0+
 * License URI: https://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain: perfinn-ycp-checkout
 * Requires at least: 5.8
 * Requires PHP: 7.4
 * WC requires at least: 6.0
 * WC tested up to: 10.6
 */

if (!defined('ABSPATH')) exit;

class YCP_Yandex_Commerce_Woo
{
    private static $unlock;
    private static $request = [];
    const OPT_TOKEN = 'ycpy_token';
    const OPT_LOG   = 'ycpy_log';
    const ENDPOINT  = 'ycp';

    public static function init(): void
    {
        add_action('plugins_loaded', [__CLASS__, 'load_textdomain']);
        add_action('admin_menu',     [__CLASS__, 'menu']);
        add_action('admin_init',     [__CLASS__, 'register_settings']);
        add_action('init',           [__CLASS__, 'register_endpoint']);
        add_action('parse_request',  [__CLASS__, 'handle_request'], 1);

        // Декларация совместимости с HPOS (High-Performance Order Storage) —
        // убирает предупреждение WooCommerce о несовместимости плагина.
        add_action('before_woocommerce_init', function () {
            if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
                \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
            }
        });

        register_activation_hook(__FILE__, function () {
            YCP_Yandex_Commerce_Woo::register_endpoint();
            flush_rewrite_rules();
        });
    }

    public static function load_textdomain(): void
    {
        load_plugin_textdomain('perfinn-ycp-checkout', false, dirname(plugin_basename(__FILE__)) . '/languages');
    }

    public static function menu(): void
    {
        add_management_page(
            'YCP Yandex',
            'YCP Yandex Commerce',
            'manage_options',
            'ycp-yandex',
            [__CLASS__, 'render_page']
        );
    }

    public static function register_settings(): void
    {
        register_setting('ycpy', self::OPT_TOKEN,        ['type' => 'string',  'sanitize_callback' => 'sanitize_text_field']);
        register_setting('ycpy', 'ycpy_wh_title',        ['type' => 'string',  'sanitize_callback' => 'sanitize_text_field']);
        register_setting('ycpy', 'ycpy_wh_address',      ['type' => 'string',  'sanitize_callback' => 'sanitize_text_field']);
        register_setting('ycpy', 'ycpy_wh_phone',        ['type' => 'string',  'sanitize_callback' => 'sanitize_text_field']);
        register_setting('ycpy', 'ycpy_wh_description',  ['type' => 'string',  'sanitize_callback' => 'sanitize_text_field']);
        register_setting('ycpy', 'ycpy_wh_self_pickup',  ['type' => 'boolean', 'sanitize_callback' => 'rest_sanitize_boolean']);
    }

    public static function register_endpoint(): void
    {
        add_rewrite_rule('^' . self::ENDPOINT . '/?$',         'index.php?ycp_yandex=1', 'top');
        add_rewrite_rule('^' . self::ENDPOINT . '/(.+?)/?$', 'index.php?ycp_yandex=1&ycp_yandex_action=$matches[1]', 'top');
        add_rewrite_tag('%ycp_yandex%',        '([0-9]+)');
        add_rewrite_tag('%ycp_yandex_action%', '([^/]+)');

        // Однократный flush после деплоя
        if (get_option('ycp_yandex_rewrite_v') !== '1.0.4') {
            flush_rewrite_rules(false);
            update_option('ycp_yandex_rewrite_v', '1.0.4');
        }
    }

    public static function handle_request(\WP $wp): void
    {
        // Совместимость: либо через rewrite (?ycp_yandex=1), либо через прямой path /ycp/*
        $is_ycp   = !empty($wp->query_vars['ycp_yandex']);
        $req_uri  = isset($_SERVER['REQUEST_URI']) ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_URI'])) : '';
        $req_path = $req_uri ? (parse_url($req_uri, PHP_URL_PATH) ?: '') : '';
        $base = rtrim((string) parse_url(home_url('/' . self::ENDPOINT), PHP_URL_PATH), '/');
        $matches_path = strpos($req_path . '/', $base . '/') === 0;
        if (!$is_ycp && !$matches_path) return;
        $token = (string) get_option(self::OPT_TOKEN, '');

        // Bearer-токен в Authorization header (или X-API-Key как fallback)
        $auth_header = '';
        if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
            $auth_header = sanitize_text_field(wp_unslash($_SERVER['HTTP_AUTHORIZATION']));
        } elseif (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $auth_header = sanitize_text_field(wp_unslash($_SERVER['REDIRECT_HTTP_AUTHORIZATION']));
        }
        // Многие shared-хостинги (Apache/CGI/FastCGI) вырезают Authorization из $_SERVER —
        // пробуем получить заголовок напрямую у веб-сервера.
        if (!$auth_header && function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $hk => $hv) {
                if (strtolower((string) $hk) === 'authorization') {
                    $auth_header = sanitize_text_field((string) $hv);
                    break;
                }
            }
        }
        $bearer = '';
        if (preg_match('/^Bearer\s+(.+)$/i', $auth_header, $m)) $bearer = trim($m[1]);
        if (!$bearer && !empty($_SERVER['HTTP_X_API_KEY'])) {
            $bearer = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_API_KEY']));
        }

        $method = isset($_SERVER['REQUEST_METHOD'])
            ? sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))
            : 'GET';
        $action = trim($matches_path ? substr($req_path, strlen($base)) : (string)($wp->query_vars['ycp_yandex_action'] ?? ''), '/');
        $valid = $token !== '' && $bearer !== '' && hash_equals($token, $bearer);
        self::$request = [
            'method' => substr($method, 0, 10),
            'action' => substr($action ?: 'ping', 0, 100),
            'auth' => $valid ? 'OK' : ($token === '' ? 'not-configured' : ($bearer === '' ? 'no-auth-header' : 'mismatch')),
        ];
        if (!$valid) {
            self::respond(401, ['error' => $bearer === '' ? 'Authorization header did not reach PHP' : 'Invalid token']);
        }

        $raw = (string) file_get_contents('php://input', false, null, 0, 100001);
        if (strlen($raw) > 100000) self::respond(413, ['error' => 'payload too large']);
        $body = trim($raw) === '' ? [] : json_decode($raw, true);
        if (!is_array($body)) self::respond(400, ['error' => 'invalid JSON']);
        // YCP передаёт параметры уведомлений в URL, JSON или обоими способами.
        foreach (['session_id', 'order_id', 'payment_method'] as $key) {
            if (isset($_GET[$key])) {
                $value = wp_unslash($_GET[$key]);
                if (!is_string($value) || (isset($body[$key]) && $body[$key] !== $value)) {
                    self::respond(400, ['error' => 'invalid or conflicting ' . $key]);
                }
                $body[$key] = $value;
            }
            if (isset($body[$key]) && (!is_string($body[$key]) || trim($body[$key]) === '')) {
                self::respond(400, ['error' => 'invalid ' . $key]);
            }
        }

        // Нормализуем action — убираем префикс api/vN/
        $norm = preg_replace('~^api/v\d+/~', '', $action);
        $method = strtoupper($method);

        $writes = ['checkout', 'checkout/placed', 'checkout/cancel', 'order/cancel', 'order/delivered'];
        if (in_array($norm, $writes, true) && $method !== 'POST') {
            self::respond(405, ['error' => 'POST required']);
        }
        if (!in_array($norm, ['', 'ping', 'healthcheck', 'warehouses', 'endpoints'], true) && !function_exists('wc_get_orders')) {
            self::respond(503, ['error' => 'WooCommerce unavailable']);
        }
        try {
            self::dispatch($norm, $body);
        } catch (\Throwable $e) {
            self::respond(500, ['error' => 'handler failed', 'type' => get_class($e)]);
        }
    }

    private static function dispatch(string $norm, array $body): void
    {
        // Маршрутизация по YCP-контракту v1
        switch ($norm) {
            case '':
            case 'ping':
            case 'healthcheck':
                self::respond(200, [
                    'status'  => 'ok',
                    'service' => parse_url(home_url(), PHP_URL_HOST) ?: '',
                    'version' => '1.0.4',
                    'time'    => current_time('c'),
                ]);

            case 'endpoints':
                self::respond(200, array_map(static function ($route) {
                    return '/api/v1/' . $route;
                }, ['warehouses', 'checkout/basket/check', 'checkout/delivery/options',
                    'checkout/delivery/pickup_points', 'checkout', 'checkout/placed',
                    'checkout/cancel', 'order', 'order/cancel', 'order/delivered', 'endpoints']));

            case 'warehouses':
                self::handle_warehouses();

            case 'checkout/basket/check':
                self::handle_basket_check($body);

            case 'checkout/delivery/options':
                self::handle_delivery_options($body);

            case 'checkout/delivery/pickup_points':
                self::handle_pickup_points();

            case 'checkout':
                self::handle_checkout_create($body);

            case 'checkout/placed':
                self::handle_checkout_placed($body);

            case 'checkout/cancel':
                self::handle_checkout_cancel($body);

            case 'order':
                self::handle_order_get();

            case 'order/cancel':
                self::handle_order_cancel($body);

            case 'order/delivered':
                self::handle_order_delivered($body);

            default:
                self::respond(404, ['error' => 'unknown action']);
        }
    }

    // ============================================================
    // GET /warehouses
    // ============================================================
    private static function handle_warehouses(): void
    {
        $wh = [[
            'id'          => 'main',
            'title'       => (string) get_option('ycpy_wh_title',   get_bloginfo('name') . ' — основной склад'),
            'address'     => (string) get_option('ycpy_wh_address', get_option('woocommerce_store_city', 'Россия')),
            'phone'       => (string) get_option('ycpy_wh_phone',   ''),
            'description' => (string) get_option('ycpy_wh_description', ''),
            'self_pickup_options' => [
                'enabled' => (bool) get_option('ycpy_wh_self_pickup', false),
            ],
        ]];
        self::respond(200, ['warehouses' => $wh, 'total_count' => 1]);
    }

    // ============================================================
    // POST /checkout/basket/check
    // ============================================================
    private static function available($product, int $qty): int
    {
        if (!$product->is_purchasable() || !$product->is_in_stock() || $product->is_type(['variable', 'grouped', 'external'])) return 0;
        $limit = $product->is_sold_individually() ? 1 : max(1, $qty);
        if (!$product->managing_stock() || $product->backorders_allowed()) return $limit;
        $held = function_exists('wc_get_held_stock_quantity') ? wc_get_held_stock_quantity($product) : 0;
        $stock = max(0, (int)$product->get_stock_quantity() - $held);
        return $product->is_sold_individually() ? min(1, $stock) : $stock;
    }

    private static function handle_basket_check($body): void
    {
        $items_in = is_array($body) && isset($body['items']) ? $body['items'] : [];
        if (!$items_in || !is_array($items_in)) self::respond(400, ['error' => 'missing items']);
        $out = ['items' => []];
        foreach ($items_in as $item) {
            if (!is_scalar($item['id'] ?? null) || !is_int($item['quantity'] ?? 1) || ($item['quantity'] ?? 1) < 1) {
                self::respond(400, ['error' => 'invalid basket item']);
            }
            $id  = (string)$item['id'];
            $qty = (int)($item['quantity'] ?? 1);
            $pid = self::resolve_product_id($id);
            $p   = $pid ? wc_get_product($pid) : null;
            if (!$p) self::respond(404, ['error' => 'unknown product']);
            $available = self::available($p, $qty);
            $regular = (float) $p->get_regular_price() ?: (float) $p->get_price();
            $final   = (float) $p->get_price();
            $img_id  = $p->get_image_id();
            $img_url = $img_id ? wp_get_attachment_image_url($img_id, 'full') : '';

            // Габариты обуви по умолчанию (коробка): 32×22×13 см, 850 г
            $w = (int) round(wc_get_dimension((float)$p->get_width(), 'mm')); if ($w <= 0) $w = 320;
            $h = (int) round(wc_get_dimension((float)$p->get_height(), 'mm')); if ($h <= 0) $h = 130;
            $d = (int) round(wc_get_dimension((float)$p->get_length(), 'mm')); if ($d <= 0) $d = 220;
            $kg = (int) round(wc_get_weight((float)$p->get_weight(), 'g')); if ($kg <= 0) $kg = 850;

            $out['items'][] = [
                'id'             => $id,
                'name'           => $p->get_name(),
                'regular_price'  => (int) round($regular),
                'final_price'    => (int) round($final),
                'warehouses'     => [['id' => 'main', 'available_quantity' => $available]],
                'decimal_regular_price' => number_format($regular, 2, '.', ''),
                'decimal_final_price' => number_format($final, 2, '.', ''),
                'img'            => $img_url ?: wc_placeholder_img_src(),
                'url'            => $p->get_permalink(),
                'dimensions'     => ['width' => $w, 'height' => $h, 'depth' => $d, 'weight' => $kg],
                'characteristics'=> [],
                'variations'     => [],
            ];
        }
        self::respond(200, $out);
    }

    // ============================================================
    // POST /checkout/delivery/options
    // ============================================================
    private static function handle_delivery_options($body): void
    {
        $method = (string)($body['delivery_target']['delivery_method'] ?? $body['delivery_method'] ?? 'courier');
        $now = time();
        $tomorrow = $now + 86400;
        $day_after = $now + 86400 * 2;

        $options = [];
        if ($method === 'pickup_point') {
            $options[] = [
                'id' => 'pickup-default',
                'cost' => 0,
                'delivery_date_interval' => [
                    'start_interval' => ['date' => gmdate('Y-m-d', $tomorrow)],
                    'end_interval' => ['date' => gmdate('Y-m-d', $day_after)],
                    'time_zone' => 3,
                ],
            ];
        } else {
            $options[] = [
                'id' => 'courier-standard',
                'cost' => 400,
                'delivery_date_interval' => [
                    'start_interval' => ['date' => gmdate('Y-m-d', $tomorrow)],
                    'end_interval' => ['date' => gmdate('Y-m-d', $day_after)],
                    'time_zone' => 3,
                ],
            ];
        }
        self::respond(200, ['delivery_options' => $options]);
    }

    // ============================================================
    // GET /checkout/delivery/pickup_points
    // ============================================================
    private static function handle_pickup_points(): void
    {
        // Своих ПВЗ нет — Яндекс использует свои.
        self::respond(200, ['pickup_points' => [], 'total_count' => 0]);
    }

    // ============================================================
    // POST /checkout — создание сессии (резерв заказа) → 201
    // ============================================================
    private static function handle_checkout_create($body): void
    {
        if (empty($body['session_id']) || empty($body['items']) || !is_array($body['items'])) {
            self::respond(400, ['error' => 'missing session_id or items']);
        }
        $session_id = $body['session_id'];
        // Не создаём два заказа при параллельных повторах одной сессии.
        global $wpdb;
        $lock = 'ycpy_lock_' . hash('sha256', $session_id);
        $lease = (time() + 120) . ':' . wp_generate_uuid4();
        // Уникальный индекс option_name исключает гонку. После сбоя запись устареет.
        $wpdb->query($wpdb->prepare(
            "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value < %s",
            $lock, (string)time()
        ));
        if (1 !== $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
            $lock, $lease
        ))) {
            self::respond(503, ['error' => 'session busy']);
        }
        $release = static function () use ($wpdb, $lock, $lease) {
            $wpdb->query($wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $lock, $lease
            ));
        };
        self::$unlock = $release;
        try {
            $number = self::create_or_find($body, $session_id);
        } finally {
            self::$unlock = null;
            $release();
        }
        self::respond(201, ['order_number' => (string)$number]);
    }

    private static function create_or_find(array $body, string $session_id)
    {
        $existing = self::find_order_by_session($session_id);
        if ($existing) {
            if (in_array($existing->get_status(), ['cancelled', 'failed', 'refunded'], true)) {
                self::respond(409, ['error' => 'closed session', 'checkout_canceled' => true]);
            }
            return $existing->get_id();
        }

        $lines = [];
        $requested = [];
        foreach ($body['items'] as $item) {
            $qty = $item['quantity'] ?? null;
            if (!is_int($qty) || $qty < 1 || !is_scalar($item['id'] ?? null)) {
                self::respond(400, ['error' => 'invalid item']);
            }
            $pid = self::resolve_product_id((string)$item['id']);
            $product = $pid ? wc_get_product($pid) : null;
            if (!$product) self::respond(409, ['error' => 'unknown product']);
            $requested[$pid] = ($requested[$pid] ?? 0) + $qty;
            if (self::available($product, $requested[$pid]) < $requested[$pid]) {
                self::respond(409, ['error' => 'insufficient stock']);
            }
            $price = $item['decimal_final_price'] ?? $item['final_price'] ?? null;
            if (!is_numeric($price) || round((float)$price, 2) !== round((float)$product->get_price(), 2)) {
                self::respond(409, ['error' => 'price changed']);
            }
            $lines[] = [$product, $qty];
        }
        $shipping = $body['delivery']['price'] ?? 0;
        if (!is_numeric($shipping) || $shipping < 0) self::respond(400, ['error' => 'invalid delivery price']);
        $wc_order = wc_create_order(['status' => 'checkout-draft', 'created_via' => 'ycp']);
        if (is_wp_error($wc_order)) self::respond(500, ['error' => 'cannot create order']);
        try {
            foreach ($lines as [$product, $qty]) {
                if (!$wc_order->add_product($product, $qty)) throw new \RuntimeException('add product');
            }
            if ($shipping > 0) {
                $line = new \WC_Order_Item_Shipping();
                $line->set_method_id('ycp');
                $line->set_method_title(sanitize_text_field($body['delivery']['service_display_name'] ?? 'YCP'));
                $line->set_total($shipping);
                $wc_order->add_item($line);
            }

            // Покупатель
            $cust = $body['customer'] ?? [];
            $name = trim((string)($cust['full_name'] ?? $cust['name'] ?? ''));
            $parts = explode(' ', $name, 2);
            $wc_order->set_shipping_first_name($parts[0] ?? '');
            $wc_order->set_shipping_last_name($parts[1] ?? '');
            $wc_order->set_billing_first_name($parts[0] ?? '');
            $wc_order->set_billing_last_name($parts[1] ?? '');
            $wc_order->set_billing_email((string)($cust['email'] ?? ''));
            $wc_order->set_billing_phone((string)($cust['phone'] ?? ''));

            // Доставка
            $delivery = $body['delivery'] ?? [];
            $addr     = $delivery['address'] ?? [];
            if ($addr) {
                $wc_order->set_billing_city((string)($addr['locality'] ?? ''));
                $wc_order->set_billing_address_1((string)($addr['address'] ?? ''));
                $wc_order->set_shipping_city((string)($addr['locality'] ?? ''));
                $wc_order->set_shipping_address_1((string)($addr['address'] ?? ''));
            }
            $wc_order->set_billing_country('RU');
            $wc_order->set_shipping_country('RU');

            $wc_order->set_payment_method('ycp');
            $wc_order->set_payment_method_title('Яндекс (YCP)');

            $wc_order->update_meta_data('_ycp_session_id', $session_id);
            $wc_order->update_meta_data('_ycp_warehouse_id', (string)($body['warehouse_id'] ?? 'main'));
            $wc_order->update_meta_data('_ycp_delivery_method', (string)($delivery['delivery_method'] ?? ''));
            $wc_order->update_meta_data('_ycp_delivery', wp_json_encode($delivery, JSON_UNESCAPED_UNICODE));

            $wc_order->calculate_totals();
            $wc_order->save();
            wc_reserve_stock_for_order($wc_order);
        } catch (\Throwable $e) {
            wc_release_stock_for_order($wc_order);
            $wc_order->delete(true);
            if ($e instanceof \Automattic\WooCommerce\Checkout\Helpers\ReserveStockException) {
                self::respond(409, ['error' => 'stock reservation failed']);
            }
            throw $e;
        }
        if (!$wc_order->update_status('pending', 'YCP: оформление заказа')) {
            throw new \RuntimeException('pending status');
        }
        return $wc_order->get_id();
    }

    // ============================================================
    // POST /checkout/placed — заказ оформлен
    // ============================================================
    private static function handle_checkout_placed($body): void
    {
        $session_id = (string)($body['session_id'] ?? '');
        $order_id   = (string)($body['order_id'] ?? '');
        $pay_method = (string)($body['payment_method'] ?? '');
        if (!$order_id || !$session_id || !in_array($pay_method, ['online', 'on_delivery'], true)) {
            self::respond(400, ['error' => 'missing or invalid placement parameters']);
        }

        $order = self::find_order_by_session($session_id);
        if (!$order) self::respond(404, ['error' => 'session not found']);

        $other = self::find_order_by_ycp_id($order_id);
        if ($other && $other->get_id() !== $order->get_id()) {
            self::respond(409, ['error' => 'order already bound']);
        }
        $bound = (string)$order->get_meta('_ycp_order_id');
        if ($bound !== '') {
            if ($bound !== $order_id || $order->get_meta('_ycp_payment_method') !== $pay_method
                || in_array($order->get_status(), ['cancelled', 'refunded'], true)) {
                self::respond(409, ['error' => 'placement conflict']);
            }
            if ($order->has_status(['processing', 'completed'])) self::respond(200, ['status' => 'ok']);
        }
        if ($order->get_meta('_ycp_session_cancelled')) self::respond(409, ['error' => 'session cancelled']);

        // Заказ мог авто-отмениться по таймауту неоплаченных, пока покупатель оплачивал
        // в Яндексе. Оплата уже принята — восстанавливаем заказ, а не отвечаем 409
        // (409 приводил к «конфликту данных» при фактически успешной оплате).
        if (in_array($order->get_status(), ['cancelled', 'failed'], true)) {
            $order->update_status('pending', 'YCP: заказ восстановлен из отменённых — Яндекс подтвердил оформление/оплату.');
        }
        // 409 оставляем только для действительно необратимого состояния
        if ($order->get_status() === 'refunded') {
            self::respond(409, ['error' => 'order refunded']);
        }

        $order->update_meta_data('_ycp_order_id', $order_id);
        if (isset($body['order_number']) && is_scalar($body['order_number'])) {
            $order->update_meta_data('_ycp_order_number', (string)$body['order_number']);
        }
        $order->update_meta_data('_ycp_payment_method', $pay_method);
        if ($pay_method === 'online') {
            if (!$order->payment_complete()) self::respond(500, ['error' => 'payment update failed']);
        } else {
            if (!$order->update_status('processing', 'YCP: оплата при получении')) {
                self::respond(500, ['error' => 'status update failed']);
            }
        }
        $order->save();

        self::respond(200, ['status' => 'ok']);
    }

    // ============================================================
    // POST /checkout/cancel
    // ============================================================
    private static function handle_checkout_cancel($body): void
    {
        $session_id = (string)($body['session_id'] ?? '');
        $order = self::find_order_by_session($session_id);
        if (!$order) self::respond(404, ['error' => 'session not found']);
        if ($order->get_meta('_ycp_order_id') || $order->is_paid() || $order->has_status('refunded')) {
            self::respond(409, ['error' => 'already placed']);
        }
        $order->update_meta_data('_ycp_session_cancelled', 'yes');
        $order->update_status('cancelled', 'YCP: сессия отменена');
        wc_release_stock_for_order($order);
        self::respond(200, ['status' => 'ok']);
    }

    // ============================================================
    // GET /order?order_id=X
    // ============================================================
    private static function handle_order_get(): void
    {
        $order_id = isset($_GET['order_id']) ? sanitize_text_field(wp_unslash($_GET['order_id'])) : '';
        $order = self::find_order_by_ycp_id($order_id);
        if (!$order) self::respond(404, ['error' => 'order not found']);

        $items = [];
        foreach ($order->get_items() as $it) {
            $p = $it->get_product();
            if (!$p) continue;
            $items[] = [
                'id'             => $p->get_sku() ?: (string)$p->get_id(),
                'quantity'       => (int) $it->get_quantity(),
                'refused_quantity' => 0,
            ];
        }

        $statuses = [['status' => 'new', 'datetime' => $order->get_date_created()->getTimestamp()]];
        $st = $order->get_status();
        if (in_array($st, ['processing','on-hold'], true)) {
            $statuses[] = ['status' => 'in_progress', 'datetime' => time()];
        } elseif ($st === 'completed') {
            $statuses[] = ['status' => 'in_progress', 'datetime' => $order->get_date_modified()->getTimestamp() - 3600];
            $statuses[] = ['status' => 'delivered',   'datetime' => $order->get_date_modified()->getTimestamp()];
        } elseif ($st === 'cancelled') {
            $statuses[] = ['status' => 'cancelled', 'datetime' => $order->get_date_modified()->getTimestamp()];
        }

        self::respond(200, [
            'items'             => $items,
            'delivery_statuses' => $statuses,
        ]);
    }

    // ============================================================
    // POST /order/cancel
    // ============================================================
    private static function handle_order_cancel($body): void
    {
        $order_id = (string)($body['order_id'] ?? '');
        $order = self::find_order_by_ycp_id($order_id);
        if (!$order) self::respond(404, ['error' => 'order not found']);
        if ($order->has_status(['refunded', 'completed'])) self::respond(409, ['error' => 'order closed']);
        $order->update_status('cancelled', 'YCP: заказ отменён Яндексом');
        self::respond(200, ['status' => 'ok']);
    }

    // ============================================================
    // POST /order/delivered
    // ============================================================
    private static function handle_order_delivered($body): void
    {
        $get_id   = isset($_GET['order_id']) ? sanitize_text_field(wp_unslash($_GET['order_id'])) : '';
        $order_id = $get_id !== '' ? $get_id : (string)($body['order_id'] ?? '');
        $order = self::find_order_by_ycp_id($order_id);
        if (!$order) self::respond(404, ['error' => 'order not found']);
        if ($order->has_status(['cancelled', 'refunded'])) {
            self::respond(409, ['error' => 'order cancelled']);
        }
        $purchased = $body['purchased_items'] ?? [];
        $order->update_meta_data('_ycp_purchased_items', wp_json_encode($purchased, JSON_UNESCAPED_UNICODE));
        $order->update_status('completed', 'YCP: доставлен покупателю');
        self::respond(200, ['status' => 'ok']);
    }

    // ============================================================
    // Утилиты
    // ============================================================

    /** Ищем WC-товар по SKU, потом по ID. */
    private static function resolve_product_id(string $id): int
    {
        if ($id === '') return 0;
        $by_sku = wc_get_product_id_by_sku($id);
        if ($by_sku) return (int) $by_sku;
        if (ctype_digit($id)) {
            $p = wc_get_product((int)$id);
            if ($p) return (int)$id;
        }
        return 0;
    }

    private static function find_order_by_session(string $session_id)
    {
        return self::find_order('_ycp_session_id', $session_id);
    }

    private static function find_order_by_ycp_id(string $id)
    {
        return self::find_order('_ycp_order_id', $id);
    }

    private static function find_order(string $key, string $value)
    {
        if ($value === '') return null;
        $args = ['limit' => 1, 'type' => 'shop_order'];
        if (is_callable([\Automattic\WooCommerce\Utilities\OrderUtil::class, 'custom_orders_table_usage_is_enabled'])
            && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()) {
            $args['meta_query'] = [['key' => $key, 'value' => $value]];
        } else {
            $args['meta_key'] = $key;
            $args['meta_value'] = $value;
        }
        $orders = wc_get_orders($args);
        $order = $orders[0] ?? null;
        return $order && (string)$order->get_meta($key) === $value ? $order : null;
    }

    /**
     * Возвращает JSON-ответ и завершает запрос.
     */
    private static function respond(int $code, array $data): void
    {
        if (self::$unlock) {
            (self::$unlock)();
            self::$unlock = null;
        }
        $log = (array)get_option(self::OPT_LOG, []);
        $log[] = self::$request + [
            'time' => current_time('Y-m-d H:i:s'),
            'http' => $code,
            'result' => $data['error'] ?? (isset($data['order_number']) ? 'WooCommerce #' . $data['order_number'] : 'OK'),
        ];
        update_option(self::OPT_LOG, array_slice($log, -100), false);
        if (!headers_sent()) {
            status_header($code);
            nocache_headers();
            header('Content-Type: application/json; charset=utf-8');
        }
        echo wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * Самодиагностика: сайт сам вызывает свой /ycp/-endpoint с сохранённым токеном
     * и переводит результат в человеческий вердикт.
     */
    private static function run_self_test(): array
    {
        $token = (string) get_option(self::OPT_TOKEN, '');
        if ($token === '') {
            return ['status' => 'error', 'title' => 'Токен не сохранён',
                'text' => 'Сгенерируйте токен магазина и сохраните настройки.'];
        }

        $url = home_url('/' . self::ENDPOINT . '/api/v1/warehouses');
        if (strpos($url, 'https://') !== 0) {
            return ['status' => 'error', 'title' => 'Нужен HTTPS', 'text' => 'Включите HTTPS для безопасной передачи токена.'];
        }
        $res = wp_remote_get($url, [
            'timeout'   => 20,
            'redirection' => 0,
            'sslverify' => true,
            'headers'   => ['Authorization' => 'Bearer ' . $token],
        ]);

        if (is_wp_error($res)) {
            return ['status' => 'warning', 'title' => 'Сайт не смог обратиться сам к себе',
                'text' => 'Loopback-запрос не прошёл: ' . esc_html($res->get_error_message())
                    . '. Это особенность хостинга и не обязательно означает проблему для Яндекса — нажмите «Проверить подключение» в кабинете Яндекса и посмотрите лог ниже.'];
        }

        $code = (int) wp_remote_retrieve_response_code($res);
        $body = (string) wp_remote_retrieve_body($res);
        $json = json_decode($body, true);

        if ($code === 200 && is_array($json) && !empty($json['warehouses'][0]['id'])) {
            return ['status' => 'success', 'title' => 'Сайт ответил на запрос складов',
                'text' => 'Проверен только локальный запрос складов. Проверьте подключение в Яндексе и оформите тестовый заказ.'];
        }

        if ($code === 401) {
            $is_stripped = (strpos($body, 'did not reach PHP') !== false) || (strpos($body, 'stripped') !== false);
            if ($is_stripped) {
                return ['status' => 'error', 'title' => 'Хостинг вырезает заголовок Authorization',
                    'text' => 'Токен не доходит до плагина. Добавьте в файл .htaccess в корне сайта строку:<br>'
                        . '<code>SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1</code><br>'
                        . 'Затем запустите самодиагностику ещё раз.'];
            }
            return ['status' => 'error', 'title' => 'Endpoint отвечает 401',
                'text' => 'Либо хостинг вырезает заголовок Authorization (добавьте в .htaccess строку <code>SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1</code>), '
                    . 'либо токен изменился. Сверьте настройки магазина и Яндекса.'];
        }

        if ($code === 404 || (is_string($body) && stripos($body, '<html') !== false)) {
            flush_rewrite_rules(false);
            return ['status' => 'warning', 'title' => 'Endpoint не найден или отвечает HTML',
                'text' => 'Похоже, не сработали правила ссылок или мешает кэширующий плагин. Я только что сбросил правила ссылок — запустите самодиагностику ещё раз. '
                    . 'Если не поможет: зайдите в Настройки → Постоянные ссылки и нажмите «Сохранить», а в плагине кэша исключите URL /' . self::ENDPOINT . '/* из кэширования.'];
        }

        return ['status' => 'warning', 'title' => 'Неожиданный ответ HTTP ' . $code,
            'text' => 'Проверьте журнал запросов и доступность API по HTTPS без перенаправлений.'];
    }

    public static function render_page(): void
    {
        if (!current_user_can('manage_options')) wp_die(esc_html__('Access denied', 'perfinn-ycp-checkout'));
        $token = (string) get_option(self::OPT_TOKEN, '');
        $endpoint_url = home_url('/' . self::ENDPOINT);
        $selftest = null;
        if (isset($_GET['selftest']) && check_admin_referer('ycpy_selftest')) {
            $selftest = self::run_self_test();
        }
        $log = (array)get_option(self::OPT_LOG, []);
        ?>
        <div class="wrap">
            <h1>YCP Yandex</h1>

            <?php if ($selftest): ?>
                <div class="notice notice-<?php echo esc_attr($selftest['status'] === 'success' ? 'success' : ($selftest['status'] === 'error' ? 'error' : 'warning')); ?>" style="padding:14px 16px;">
                    <p style="font-size:15px;margin:0 0 6px;"><strong><?php echo esc_html($selftest['title']); ?></strong></p>
                    <p style="margin:0;"><?php echo wp_kses_post($selftest['text']); ?></p>
                </div>
            <?php endif; ?>

            <p>
                <a href="<?php echo esc_url(wp_nonce_url(admin_url('tools.php?page=ycp-yandex&selftest=1'), 'ycpy_selftest')); ?>"
                   class="button button-primary">Самодиагностика подключения</a>
                <span class="description" style="margin-left:8px;">Сайт сам вызовет свой YCP-endpoint с сохранённым токеном и скажет, что не так.</span>
            </p>

            <h2>Настройка</h2>
            <form method="post" action="options.php">
                <?php settings_fields('ycpy'); ?>
                <table class="form-table">
                    <tr>
                        <th><label for="ycpy-key">Токен доступа магазина</label></th>
                        <td>
                            <input id="ycpy-key" type="password" autocomplete="new-password" name="<?php echo esc_attr(self::OPT_TOKEN); ?>"
                                value="<?php echo esc_attr($token); ?>" class="regular-text" />
                            <button type="button" class="button" id="ycpy-generate">Сгенерировать токен</button>
                            <button type="button" class="button" id="ycpy-show">Показать</button>
                            <button type="button" class="button" id="ycpy-copy">Копировать</button>
                            <p id="ycpy-message" role="status"></p>
                            <p>Сгенерируйте токен, сохраните настройки и скопируйте его в поле «Токен доступа» в Яндексе без слова Bearer.
                            При смене токена обновите его в обоих местах.</p>
                            <p>«Токены API» Яндекса нужны для исходящих запросов магазина. Этот модуль принимает входящие запросы и не использует API-токен Яндекса.</p>
                            <?php if (strpos($token, 'yakit_') === 0): ?>
                                <p style="color:#b32d2e">Похоже, здесь сохранён API-токен Яндекса. Замените его токеном магазина в обеих системах.</p>
                            <?php endif; ?>
                            <script>
                            (function () {
                                const key = document.getElementById('ycpy-key');
                                const message = document.getElementById('ycpy-message');
                                document.getElementById('ycpy-generate').onclick = function () {
                                    if (key.value && !confirm('Заменить токен? После сохранения его нужно обновить в Яндексе.')) return;
                                    key.value = Array.from(crypto.getRandomValues(new Uint8Array(32)),
                                        b => b.toString(16).padStart(2, '0')).join('');
                                    message.textContent = 'Новый токен ещё не сохранён. Нажмите «Сохранить настройки».';
                                };
                                document.getElementById('ycpy-show').onclick = function () {
                                    key.type = key.type === 'password' ? 'text' : 'password';
                                    this.textContent = key.type === 'password' ? 'Показать' : 'Скрыть';
                                };
                                document.getElementById('ycpy-copy').onclick = async function () {
                                    if (!key.value) return;
                                    try {
                                        await navigator.clipboard.writeText(key.value);
                                        message.textContent = key.value === key.defaultValue ? 'Скопировано.' : 'Скопировано. Сохраните настройки.';
                                    } catch (_) {
                                        message.textContent = 'Нажмите «Показать» и скопируйте токен вручную.';
                                    }
                                };
                            })();
                            </script>
                        </td>
                    </tr>
                    <tr>
                        <th>URL для Яндекса</th>
                        <td>
                            <code style="font-size:14px;background:#fef2f2;padding:8px 12px;display:inline-block;border-radius:4px;">
                                <?php echo esc_html($endpoint_url); ?>
                            </code>
                            <p class="description">Этот URL вставьте в поле «URL для API» в кабинете Яндекса.</p>
                        </td>
                    </tr>
                </table>

                <h2>Склад магазина</h2>
                <p class="description">Эти данные отдаются Яндексу при запросе GET /api/v1/warehouses.</p>
                <table class="form-table">
                    <tr><th>Название склада</th><td><input type="text" name="ycpy_wh_title" value="<?php echo esc_attr(get_option('ycpy_wh_title', get_bloginfo('name') . ' — основной склад')); ?>" class="regular-text" style="width:680px;"/></td></tr>
                    <tr><th>Адрес склада</th><td><input type="text" name="ycpy_wh_address" value="<?php echo esc_attr(get_option('ycpy_wh_address', '')); ?>" class="regular-text" style="width:680px;"/></td></tr>
                    <tr><th>Телефон</th><td><input type="text" name="ycpy_wh_phone" value="<?php echo esc_attr(get_option('ycpy_wh_phone', '')); ?>" class="regular-text"/></td></tr>
                    <tr><th>Описание</th><td><input type="text" name="ycpy_wh_description" value="<?php echo esc_attr(get_option('ycpy_wh_description', '')); ?>" class="regular-text" style="width:680px;"/></td></tr>
                    <tr><th>Самовывоз доступен?</th><td><label><input type="checkbox" name="ycpy_wh_self_pickup" value="1" <?php checked(get_option('ycpy_wh_self_pickup'), '1'); ?>/> Покупатель может забрать заказ из этого склада</label></td></tr>
                </table>
                <?php submit_button('Сохранить настройки'); ?>
            </form>

            <p>При тестовом оформлении ожидаются basket/check → checkout (201) → checkout/placed (200).
            Если видны только warehouses, проверьте активацию магазина и запуск оформления в Яндексе.</p>

            <h2>Частые проблемы</h2>
            <p><strong>В логе токен «no-auth-header», Яндекс пишет «не удалось подключиться».</strong><br>
            Ваш хостинг (Apache в режиме CGI/FastCGI) вырезает заголовок <code>Authorization</code>, и токен не доходит до плагина.
            Добавьте в файл <code>.htaccess</code> в корне сайта строку:</p>
            <pre style="background:#f4f4f5;padding:14px;border-radius:6px;overflow:auto;">SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1</pre>
            <p>Если сайт на nginx — убедитесь, что проксирование не режет заголовки (<code>proxy_set_header Authorization $http_authorization;</code>). После правки нажмите в Яндексе «Проверить подключение» ещё раз.</p>
            <p><strong>Ответ на запрос — HTML вместо JSON.</strong> Отключите кэширование для URL <code>/ycp/*</code> в вашем плагине кэша (WP Super Cache, W3TC, LiteSpeed и т.п.).</p>

            <h2>Поддержка</h2>
            <p>По техническим вопросам, ошибкам и доработкам пишите на <a href="mailto:info@perfinn.ru">info@perfinn.ru</a>.</p>

            <h2>Лог последних запросов</h2>
            <table class="widefat striped">
                <thead><tr><th>Время</th><th>Метод</th><th>Action</th><th>HTTP</th><th>Авторизация</th><th>Результат</th></tr></thead>
                <tbody>
                <?php foreach (array_slice(array_reverse($log), 0, 30) as $e): ?>
                    <tr>
                        <td><?php echo esc_html($e['time'] ?? '—'); ?></td>
                        <td><?php echo esc_html($e['method'] ?? '—'); ?></td>
                        <td><?php echo esc_html($e['action'] ?? '—'); ?></td>
                        <td><?php echo esc_html($e['http'] ?? '—'); ?></td>
                        <td><?php echo esc_html($e['auth'] ?? '—'); ?></td>
                        <td><?php echo esc_html($e['result'] ?? '—'); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }
}

YCP_Yandex_Commerce_Woo::init();
