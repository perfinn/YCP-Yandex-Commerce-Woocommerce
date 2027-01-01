<?php
defined('ABSPATH') || exit;

final class YCP_Setup
{
    const SLUG = 'ycp-yandex';
    const FIELDS = ['title', 'address', 'phone', 'description', 'self_pickup'];

    public static function init(string $plugin): void
    {
        require_once __DIR__ . '/ReleaseNotice.php';
        \YCPYandex\ReleaseNotice::init();
        add_action('admin_menu', static function () {
            $hook = add_management_page('YCP Яндекс', 'YCP Яндекс', 'manage_options', self::SLUG, [self::class, 'render']);
            add_action('load-' . $hook, static function () {
                delete_option('ycpy_welcome');
                wp_enqueue_style('ycpy-setup', plugins_url('setup.css', __FILE__), [], YCP_Yandex_Commerce_Woo::VERSION);
                wp_enqueue_script('ycpy-setup', plugins_url('setup.js', __FILE__), [], YCP_Yandex_Commerce_Woo::VERSION, true);
            });
        });
        add_filter('plugin_action_links_' . plugin_basename($plugin), static function ($links) {
            if (current_user_can('manage_options')) {
                $links[] = '<a target="_blank" rel="noopener noreferrer" href="https://t.me/NikitaWebTeamLead">Поддержка</a>';
                array_unshift($links, '<a href="' . esc_url(self::url()) . '">Настроить YCP</a>');
            }
            return $links;
        });
        add_action('admin_notices', static function () {
            if (!current_user_can('manage_options') || !get_option('ycpy_welcome')) return;
            echo '<div class="notice notice-info"><p><b>YCP Яндекс</b> · Подключите магазин к Яндексу за пять шагов. <a href="' .
                esc_url(self::url(1)) . '">Открыть мастер настройки</a> &nbsp; <a href="' .
                esc_url(wp_nonce_url(self::url() . '&later=1', 'ycpy_later')) . '">Позже</a></p></div>';
        });
        add_action('admin_init', static function () {
            if (($_GET['page'] ?? '') === self::SLUG && isset($_GET['later']) && current_user_can('manage_options')
                && check_admin_referer('ycpy_later')) {
                delete_option('ycpy_welcome');
                wp_safe_redirect(admin_url('plugins.php'));
                exit;
            }
        });
        add_action('admin_post_ycpy_setup', [self::class, 'save']);
    }

    private static function url(int $step = 0): string
    {
        return admin_url('tools.php?page=' . self::SLUG . ($step ? '&step=' . $step : ''));
    }

    private static function form(string $task): void
    {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="ycpy_setup"><input type="hidden" name="task" value="' . esc_attr($task) . '">';
        wp_nonce_field('ycpy_' . $task);
    }

    private static function back(int $step, string $message, string $status = 'success'): void
    {
        set_transient('ycpy_flash_' . get_current_user_id(), compact('message', 'status'), 90);
        wp_safe_redirect(self::url($step));
        exit;
    }

    private static function field(string $name): string
    {
        $raw = $_POST[$name] ?? '';
        return is_string($raw) ? sanitize_text_field(wp_unslash($raw)) : '';
    }

    private static function reset_checks(): void
    {
        foreach (['warehouse_seen', 'last_created', 'last_placed', 'verified'] as $name) {
            delete_option('ycpy_' . $name);
        }
    }

    public static function save(): void
    {
        if (!current_user_can('manage_options')) wp_die('Недостаточно прав.');
        $task = self::field('task');
        check_admin_referer('ycpy_' . $task);
        switch ($task) {
            case 'warehouse':
                $values = [];
                foreach (self::FIELDS as $name) $values[$name] = self::field($name);
                $values['self_pickup'] = isset($_POST['self_pickup']) ? '1' : '0';
                if ($values['title'] === '' || $values['address'] === '' || !self::phone_ok($values['phone'])) {
                    set_transient('ycpy_draft_' . get_current_user_id(), $values, 300);
                    self::back(2, 'Укажите название, адрес и телефон склада с кодом города или страны (10–15 цифр).', 'error');
                }
                $changed = false;
                foreach ($values as $name => $value) {
                    if (update_option('ycpy_wh_' . $name, $value)) $changed = true;
                }
                if ($changed) self::reset_checks();
                self::back(3, 'Данные склада сохранены.');
                break;
            case 'key':
                $old = (string)get_option('ycpy_token', '');
                $key = self::field('key');
                if ($old !== '' && !isset($_POST['confirm'])) {
                    self::back(3, 'Подтвердите замену действующего токена.', 'error');
                }
                if ($key === '') {
                    $key = bin2hex(random_bytes(32));
                } elseif (!preg_match('/^[a-zA-Z0-9._~+\/=-]{16,256}$/D', $key) || strpos($key, 'yakit_') === 0) {
                    self::back(3, 'Нужен токен магазина. Оставьте поле пустым для автоматической генерации.', 'error');
                }
                if ($key !== $old) {
                    if (!update_option('ycpy_token', $key, false)) self::back(3, 'Не удалось сохранить токен.', 'error');
                    self::reset_checks();
                }
                self::back(4, 'Токен сохранён. Теперь перенесите его в кабинет Яндекса.');
                break;
            case 'test':
                $result = YCP_Yandex_Commerce_Woo::run_self_test();
                self::back(4, $result['title'] . '. ' . $result['text'], $result['status']);
                break;
            case 'verify':
                $id = (int)get_option('ycpy_last_placed');
                $order = $id && function_exists('wc_get_order') ? wc_get_order($id) : false;
                if (!$order || $id !== (int)self::field('order') || !$order->get_meta('_ycp_order_id') ||
                    !$order->has_status(['processing', 'completed']) || !isset($_POST['checked'])) {
                    self::back(5, 'Проверьте последний оформленный заказ и подтвердите сверку.', 'error');
                }
                update_option('ycpy_verified', $id, false);
                self::back(5, 'Заказ №' . $id . ' проверен.');
                break;
            default:
                wp_die('Неизвестное действие.');
        }
    }

    private static function phone_ok(string $value): bool
    {
        return preg_match('/^[+0-9() .-]+$/D', $value) && preg_match('/^\d{10,15}$/D', preg_replace('/\D/', '', $value));
    }

    private static function render_log(array $log): void
    {
        $hints = [
            400 => 'Проверьте состав корзины и параметры запроса.',
            401 => 'Сверьте токен доступа в Яндексе и плагине.',
            404 => 'Сверьте идентификатор товара из фида с SKU или ID вариации.',
            409 => 'Сверьте остаток и цену, проверьте статус сессии.',
            500 => 'Проверьте журнал ошибок WooCommerce.',
            503 => 'Проверьте WooCommerce и повторите запрос.',
        ];
        echo '<details class="yc-log"><summary>Журнал запросов <span>' . count($log) . '</span></summary>';
        if (!$log) echo '<p>Здесь появятся обращения к магазину. Начните с проверки подключения в Яндексе.</p>';
        if ($log) {
            echo '<div class="yc-filter" hidden><label><input id="yc-errors" type="checkbox"> Только ошибки HTTP</label><span id="yc-total" role="status"></span></div>';
        }
        foreach (array_reverse($log) as $entry) {
            $code = (int)($entry['http'] ?? 0);
            $route = $entry['action'] ?? '';
            $hint = $hints[$code] ?? '';
            if ($code === 404 && strpos($route, 'basket') === false) $hint = 'Проверьте путь запроса и идентификатор заказа или сессии.';
            if ($code === 401 && ($entry['auth'] ?? '') === 'no-auth-header') $hint = 'Попросите хостинг проверить передачу заголовка Authorization в PHP.';
            echo '<div class="yc-entry" data-code="' . $code . '"><time>' . esc_html($entry['time'] ?? '') . '</time><code>' .
                esc_html(($entry['method'] ?? '') . ' ' . $route) . '</code><b class="' . ($code >= 400 ? 'bad' : ($code >= 200 && $code < 300 ? 'good' : '')) . '">' .
                esc_html($code ?: '—') . '</b><span>' . esc_html((!empty($entry['local']) ? 'Самопроверка · ' : '') .
                ($entry['result'] ?? '') . ' ' . $hint) . '</span></div>';
        }
        echo '</details>';
    }

    public static function render(): void
    {
        if (!current_user_can('manage_options')) wp_die('Недостаточно прав.');
        $wc = function_exists('wc_get_orders');
        $endpoint = home_url('/ycp');
        $https = strpos($endpoint, 'https://') === 0;
        $token = (string)get_option('ycpy_token', '');
        $legacy = strpos($token, 'yakit_') === 0;
        $wh = [];
        foreach (self::FIELDS as $field) $wh[$field] = (string)get_option('ycpy_wh_' . $field, '');
        $seen = get_option('ycpy_warehouse_seen');
        $placed = (int)get_option('ycpy_last_placed');
        $created = (int)get_option('ycpy_last_created');
        $verified = (int)get_option('ycpy_verified');
        $steps = [1 => 'Магазин', 'Склад', 'Токен', 'Подключение', 'Заказ'];
        $done = [1 => $wc && $https, $wh['title'] !== '' && $wh['address'] !== '' && self::phone_ok($wh['phone']),
            $token !== '' && !$legacy, (bool)$seen, (bool)$verified];
        $count = count(array_filter($done));
        $step = absint($_GET['step'] ?? 0);
        if (!isset($steps[$step])) {
            $step = !$done[2] && !$token ? 1 : (array_search(false, $done, true) ?: 5);
        }
        $uid = get_current_user_id();
        $flash = get_transient('ycpy_flash_' . $uid);
        delete_transient('ycpy_flash_' . $uid);
        if ($step === 2) {
            $wh = get_transient('ycpy_draft_' . $uid) ?: $wh;
            delete_transient('ycpy_draft_' . $uid);
            if ($wh['title'] === '') $wh['title'] = get_bloginfo('name') . ' — основной склад';
        }
        $log = (array)get_option('ycpy_log', []);
        require __DIR__ . '/view.php';
    }
}
