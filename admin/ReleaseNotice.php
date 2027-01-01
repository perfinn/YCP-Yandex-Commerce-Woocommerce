<?php
namespace YCPYandex;
defined('ABSPATH') || exit;

final class ReleaseNotice {
    private const REPO = 'perfinn/YCP-Yandex-Commerce-Woocommerce';
    private const KEY = 'ycpy_release';
    private const NAME = 'YCP Яндекс';

    public static function init(): void {
        add_action('admin_notices', static function () {
            if (get_current_screen()->id === 'plugins') self::render(false);
        });
        add_action('wp_ajax_' . self::KEY, static function () {
            check_ajax_referer(self::KEY);
            if (!current_user_can('manage_options')) wp_send_json_error(null, 403);
            wp_send_json_success(self::message(self::check(), !empty($_POST['detail'])));
        });
    }

    public static function check(): array {
        $state = get_transient(self::KEY);
        if (is_array($state) && $state['retry'] > time()) return $state;
        $response = wp_safe_remote_get('https://api.github.com/repos/' . self::REPO . '/releases/latest', [
            'timeout' => 4, 'redirection' => 0, 'limit_response_size' => 262144,
            'user-agent' => 'WordPress-Plugin-Release-Check',
            'headers' => ['Accept' => 'application/vnd.github+json'],
        ]);
        $data = wp_remote_retrieve_response_code($response) === 200
            ? json_decode(wp_remote_retrieve_body($response), true) : null;
        if (($data['draft'] ?? true) === false && ($data['prerelease'] ?? true) === false
            && is_string($data['tag_name'] ?? null)
            && preg_match('/^v?([0-9]+\.[0-9]+\.[0-9]+)$/D', $data['tag_name'], $match)) {
            $state = ['version' => $match[1], 'tag' => $match[0], 'retry' => time() + 12 * HOUR_IN_SECONDS, 'error' => false];
        } else {
            $state = ['version' => $state['version'] ?? '', 'tag' => $state['tag'] ?? '',
                      'retry' => time() + 30 * MINUTE_IN_SECONDS, 'error' => true];
        }
        set_transient(self::KEY, $state, 7 * DAY_IN_SECONDS);
        return $state;
    }

    public static function message(array $state, bool $detail): string {
        $installed = \YCP_Yandex_Commerce_Woo::VERSION;
        $base = explode('-', $installed, 2)[0];
        $custom = $installed !== $base;
        $new = $state['version'] && version_compare($state['version'], $base, '>');
        if (!$new && !$detail) return '';
        $url = 'https://github.com/' . self::REPO . '/releases';
        if ($new) {
            $url .= '/tag/' . $state['tag'];
            $text = '<strong>' . esc_html(self::NAME . ' · Доступна версия ' . $state['version']) . '</strong> '
                . 'Установлена ' . esc_html($installed) . '. '
                . ($custom ? 'Для этого магазина нужна отдельная сборка. Не устанавливайте универсальный ZIP.'
                           : 'Рекомендуем обновить плагин после резервного копирования.');
        } elseif ($state['error']) {
            $text = 'Не удалось проверить обновления. Повторим проверку через 30 минут.';
        } else {
            $text = 'Установлена версия ' . esc_html($installed) . '. Новых стабильных версий нет.';
        }
        if ($new && $state['error']) $text .= ' Показаны данные предыдущей проверки.';
        return '<div class="notice inline notice-' . ($new ? 'warning' : 'info') . '"><p>' . $text
            . ' <a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">'
            . ($new ? 'Что изменилось на GitHub' : 'Релизы на GitHub') . '</a></p></div>';
    }

    public static function render(bool $detail = true): void {
        if (!current_user_can('manage_options')) return;
        $state = get_transient(self::KEY);
        $html = is_array($state) ? self::message($state, $detail) : '';
        if (is_array($state) && $state['retry'] > time()) {
            echo $html;
            return;
        }
        wp_enqueue_script(self::KEY, plugins_url('release.js', __FILE__), [], \YCP_Yandex_Commerce_Woo::VERSION, true);
        printf('<div role="status" data-ycpy-release="%s" data-detail="%d">%s</div>',
            esc_attr(wp_create_nonce(self::KEY)), (int)$detail, $html);
    }
}
