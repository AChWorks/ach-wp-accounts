<?php
use ACh\WPAccounts\Identity;
use ACh\WPAccounts\Settings;
use ACh\WPAccounts\NativeAccess;

$root=getenv('ACH_TEST_WP');
if (!$root) { throw new RuntimeException('Run through isolated fixture.'); }
$_SERVER['HTTPS']='on';
$_SERVER['REQUEST_METHOD']='POST';
$_SERVER['HTTP_ORIGIN']='https://accounts.test';
require $root.'/wp-load.php';
if (wp_get_environment_type()!=='local' || DB_NAME!=='accounts_fixture' || get_option('siteurl')!=='https://accounts.test') {
    throw new RuntimeException('Not isolated.');
}
function aliasCheck(bool $ok,string $message):void { if (!$ok) { throw new RuntimeException($message); } }
add_filter('pre_wp_mail','__return_true');
add_filter('pre_http_request',static fn()=>new WP_Error('fixture_no_network'));
$original=Settings::current();
$settings=$original;
$settings['auth_enabled']=true;
$settings['allow_password_login']=true;
$settings['allow_email_login']=false;
update_option(Settings::OPTION,$settings,false);
wp_set_current_user(0);
$password=wp_generate_password(32);
$id=wp_insert_user(['user_login'=>'fixture_alias','user_email'=>'alias@example.invalid','user_pass'=>$password,'role'=>'customer']);
aliasCheck(is_int($id),'Alias fixture not created');
$mobile='+989151234567';
Identity::importReviewedMapping($id,$mobile,str_repeat('a',64));
function aliasSignon(string $identifier,string $password,string $route='wp',bool $valid=true):mixed {
    if ($route==='wp') {
        $_GET=[];
        $_POST=['ach_accounts_native_form'=>'password','log'=>$identifier,'pwd'=>$password,
            '_ach_nonce'=>$valid?wp_create_nonce('ach_accounts_public_password'):'invalid'];
    } else {
        $_GET=['ach_accounts_method'=>'password'];
        $_POST=['login'=>'1','username'=>$identifier,'password'=>$password,
            'woocommerce-login-nonce'=>$valid?wp_create_nonce('woocommerce-login'):'invalid'];
    }
    $_REQUEST=array_merge($_GET,$_POST);
    return wp_signon(['user_login'=>$identifier,'user_password'=>$password,'remember'=>false],true);
}
foreach (['wp','account'] as $route) {
    foreach (['09151234567','+989151234567','۰۹۱۵۱۲۳۴۵۶۷'] as $identifier) {
        $u=aliasSignon($identifier,$password,$route);
        aliasCheck($u instanceof WP_User && $u->ID===$id,'Native mobile alias did not authenticate exact account');
    }
    aliasCheck(is_wp_error(aliasSignon($mobile,'wrong',$route)),'Wrong password accepted');
    aliasCheck(is_wp_error(aliasSignon($mobile,$password,$route,false)),'Unrecognized form used alias');
}
aliasCheck((int)Identity::byUser($id)->verified_at===0,'Native password claimed mobile possession');
aliasCheck(is_wp_error(aliasSignon('alias@example.invalid',$password)),'Mobile alias bypassed disabled email identifier');
$u=aliasSignon('fixture_alias',$password);
aliasCheck($u instanceof WP_User && $u->ID===$id,'Native username lost');
$deny=static fn($user)=>new WP_Error('fixture_native_denial','Native denial');
add_filter('wp_authenticate_user',$deny,99);
aliasCheck(is_wp_error(aliasSignon($mobile,$password)),'Alias bypassed native auth hook');
remove_filter('wp_authenticate_user',$deny,99);
$other=wp_insert_user(['user_login'=>'09151234567','user_pass'=>$password,'role'=>'customer']);
aliasCheck(is_int($other),'Collision fixture not created');
aliasCheck(is_wp_error(aliasSignon('09151234567',$password)),'Ambiguous numeric username authenticated');
$user=get_userdata($id);
$user->add_cap('edit_posts');
aliasCheck(is_wp_error(aliasSignon($mobile,$password)),'Elevated account used mobile alias');
$user->remove_cap('edit_posts');
$settings['allow_password_login']=false;
update_option(Settings::OPTION,$settings,false);
aliasCheck(is_wp_error(aliasSignon($mobile,$password)),'Disabled password login bypassed');
$settings['allow_password_login']=true;
update_option(Settings::OPTION,$settings,false);
$_POST=[];$_GET=[];$_REQUEST=[];
aliasCheck(is_wp_error(NativeAccess::reauthenticate($mobile,$password)),'Alias expanded credential recovery scope');
update_user_meta($other,'billing_phone','09151234568');
aliasCheck(is_wp_error(aliasSignon('09151234568',$password)),'Billing metadata authenticated an account');
update_option(Settings::OPTION,$original,false);
echo "PASS: native browser mobile password alias, normalized imported binding, generic ambiguity denial, native hooks, policy and no possession claim\n";
