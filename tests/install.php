<?php
// This installer is intentionally fixture-only; it is not distributed in the plugin.
$root = getenv('ACH_TEST_WP');
if (!$root || !getenv('ACH_TEST_DIR') || !is_file($root . '/wp-config.php')) {
    throw new RuntimeException('Run through scripts/test-integration.sh.');
}
define('WP_INSTALLING', true);
require $root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
add_filter('pre_wp_mail', '__return_true');
wp_install('Accounts test fixture', 'fixture_admin', 'admin@example.invalid', false, '', wp_generate_password(32));
if (get_bloginfo('version') !== getenv('ACH_TEST_WP_VERSION')) throw new RuntimeException('Wrong WordPress fixture version');
if (($expected=getenv('ACH_TEST_WC_VERSION'))!==false && $expected!=='') {
    require_once ABSPATH.'wp-admin/includes/plugin.php';
    $file=WP_PLUGIN_DIR.'/woocommerce/woocommerce.php';
    if (!is_file($file) || get_plugin_data($file,false,false)['Version']!==$expected) {
        throw new RuntimeException('Wrong WooCommerce fixture version');
    }
}
echo "Installed WordPress " . get_bloginfo('version') . " / PHP " . PHP_VERSION . PHP_EOL;
