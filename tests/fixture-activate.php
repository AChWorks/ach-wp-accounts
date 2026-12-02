<?php
/** Activate the real plugin in a disposable focused fixture, not a test suite. */
$root = getenv('ACH_TEST_WP');
if (!$root || !getenv('ACH_TEST_DIR')) throw new RuntimeException('Run isolated fixture.');
require $root.'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
if (wp_get_environment_type() !== 'local' || DB_NAME !== 'accounts_fixture' || get_option('siteurl') !== 'https://accounts.test') {
    throw new RuntimeException('Not isolated.');
}
add_filter('pre_wp_mail', '__return_true');
add_filter('pre_http_request', static fn()=>new WP_Error('fixture_no_network'), PHP_INT_MAX);
$file = match ($argv[1] ?? '') {
    'accounts' => 'ach-wp-accounts/ach-wp-accounts.php',
    'woocommerce' => 'woocommerce/woocommerce.php',
    default => throw new RuntimeException('Unknown fixture plugin'),
};
if (($argv[1] ?? '') === 'woocommerce' && get_plugin_data(WP_PLUGIN_DIR.'/'.$file, false, false)['Version'] !== getenv('ACH_TEST_WC_VERSION')) {
    throw new RuntimeException('Wrong WooCommerce fixture version');
}
$result = activate_plugin($file);
if (is_wp_error($result) || !is_plugin_active($file)) {
    throw new RuntimeException('Fixture activation failed: '.$file);
}
