<?php
/** Disposable loopback fixture, never shipped or usable on an installed site. */
$root=getenv('ACH_TEST_WP');
$dir=getenv('ACH_TEST_DIR');
$url=getenv('ACH_BROWSER_URL');
if (!$root || !$dir || !preg_match('~^https://127\.0\.0\.1:[0-9]+$~D',(string)$url)) {
    throw new RuntimeException('Run via ACH_BROWSER_ONLY fixture.');
}
require $root.'/wp-load.php';
if (DB_NAME!=='accounts_fixture' || wp_get_environment_type()!=='local' || get_option('siteurl')!==$url || DB_HOST!=='localhost:'.$dir.'/db.sock' || !defined('WC_VERSION')) {
    throw new RuntimeException('Not an isolated browser fixture.');
}
add_filter('pre_wp_mail','__return_true');
add_filter('pre_http_request',static fn()=>new WP_Error('fixture_no_network'),PHP_INT_MAX);
$admin=get_user_by('login','fixture_admin');
wp_set_current_user($admin->ID);
foreach (['09125557871','09125557872'] as $mobile) {
    $id=wp_insert_user(['user_login'=>'fixture_directory_'.$mobile,
        'user_email'=>'fixture-directory-'.$mobile.'@example.invalid',
        'user_pass'=>wp_generate_password(32),'role'=>'customer']);
    if (!is_int($id)) throw new RuntimeException('Native directory user fixture failed');
    \ACh\WPAccounts\Identity::bind($id,$mobile,'absent');
    \Automattic\WooCommerce\Admin\API\Reports\Customers\DataStore::update_registered_customer($id);
}
