<?php
// Run with a disposable local WordPress installation, passing the path to wp-load.php.
if (PHP_SAPI !== 'cli' || empty($argv[1])) exit(2);
define('WP_ADMIN', true);
require $argv[1];
if (wp_get_environment_type() !== 'local') exit(3);
wp_set_current_user(1);
$class = 'YCPYandex\ReleaseNotice';
$key = 'ycpy_release';
function verifyRelease($condition, $case) {
    if (!$condition) throw new RuntimeException($case);
    echo "PASS $case\n";
}
$calls = 0;
$reply = ['tag_name'=>'v10.0.0','draft'=>false,'prerelease'=>false];
add_filter('pre_http_request', static function ($pre, $args, $url) use (&$calls, &$reply) {
    if ($url !== 'https://api.github.com/repos/perfinn/YCP-Yandex-Commerce-Woocommerce/releases/latest') return $pre;
    ++$calls;
    return $reply === null ? new WP_Error('timeout') :
        ['response'=>['code'=>200], 'body'=>wp_json_encode($reply)];
}, 10, 3);
delete_transient($key);
ob_start();
$class::render();
$panel = ob_get_clean();
verifyRelease(strpos($panel,'data-ycpy-release') !== false && !$calls, 'nonblocking panel');
$state = $class::check();
$html = $class::message($state, false);
verifyRelease(strpos($html,'/releases/tag/v10.0.0') !== false, 'new stable release');
verifyRelease($class::check() === $state && $calls === 1, 'cached');
$state['retry'] = 0;
set_transient($key,$state);
$reply = null;
$error = $class::check();
verifyRelease($error['error'] && $error['version'] === '10.0.0' && $calls === 2, 'timeout preserves last result');
foreach ([['tag_name'=>'v999.1.1','prerelease'=>true],['tag_name'=>'v999.1.1','draft'=>true],['tag_name'=>'1.2.3-beta'],['tag_name'=>'<script>']] as $bad) {
    delete_transient($key);
    $reply = $bad + ['prerelease'=>false,'draft'=>false];
    verifyRelease($class::message($class::check(),false)==='', 'ignore invalid or unstable release');
}
foreach (['0.1.0','1.0.8'] as $v) {
    delete_transient($key);
    $reply = ['tag_name'=>$v, 'draft'=>false, 'prerelease'=>false];
    verifyRelease($class::message($class::check(),false)==='', 'no upgrade '.$v);
}
delete_transient($key);
wp_set_current_user(0);
ob_start();
$class::render();
verifyRelease(ob_get_clean()==='', 'no visitor output');
