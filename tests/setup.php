<?php
// Use a disposable local installation. The setup page consumes the administrator's flash notices.
if (PHP_SAPI !== 'cli' || getenv('YCP_DISPOSABLE') !== 'yes' || !isset($argv[1])) exit(2);
define('WP_ADMIN', true);
require $argv[1];
if (wp_get_environment_type() !== 'local' || !class_exists('YCP_Setup')) exit(3);
wp_set_current_user(1);
if (!current_user_can('manage_options')) exit(4);
function ycp_screen(int $step, string $key): string {
    $_GET = ['step' => $step];
    $mock = static function () use ($key) { return $key; };
    add_filter('pre_option_ycpy_token', $mock);
    ob_start();
    YCP_Setup::render();
    $html = ob_get_clean();
    remove_filter('pre_option_ycpy_token', $mock);
    return $html;
}
function ycp_check(bool $ok, string $name): void {
    if (!$ok) throw new RuntimeException($name);
    echo "PASS $name\n";
}
add_filter('pre_option_ycpy_log', static function () {
    return [['http' => 401, 'action' => 'api/v1/warehouses'], ['http' => 200, 'local' => true]];
});
foreach ([1 => 'Проверка магазина', 'Склад отгрузки', 'Создайте токен магазина', 'URL для API', 'Проверка заказа'] as $step => $title) {
    $html = ycp_screen($step, '');
    ycp_check(substr_count($html, 'aria-current="step"') === 1 && strpos($html, $title) !== false, "setup $step");
}
$legacy = 'yakit_' . bin2hex(random_bytes(16));
$html = ycp_screen(4, $legacy);
ycp_check(strpos($html, $legacy) === false && strpos($html, 'data-copy="yc-token"') === false, 'incompatible key hidden');
$key = bin2hex(random_bytes(32));
$html = ycp_screen(4, $key);
ycp_check(strpos($html, 'type="password" value="' . $key . '"') !== false && strpos($html, 'data-copy="yc-token"') !== false, 'copyable masked shop key');
ycp_check(strpos($html, 'data-code="401"') !== false && strpos($html, 'data-code="200"') !== false && strpos($html, 'id="yc-errors"') !== false, 'HTTP filter metadata');
