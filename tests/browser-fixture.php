<?php
/** Disposable loopback fixture, never shipped or usable on an installed site. */
$root=getenv('ACH_TEST_WP');
$dir=getenv('ACH_TEST_DIR');
$url=getenv('ACH_BROWSER_URL');
if (!$root || !$dir || !preg_match('~^https://127\.0\.0\.1:[0-9]+$~D',(string)$url)) {
    throw new RuntimeException('Run via ACH_BROWSER_ONLY fixture.');
}
require $root.'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
if (DB_NAME!=='accounts_fixture' || wp_get_environment_type()!=='local' || get_option('siteurl')!==$url) {
    throw new RuntimeException('Not an isolated browser fixture.');
}
$mode=$argv[1] ?? 'setup';
if ($mode==='routes') {
    echo wp_json_encode(['account'=>wc_get_page_permalink('myaccount'),
        'orders'=>wc_get_account_endpoint_url('orders'),'downloads'=>wc_get_account_endpoint_url('downloads'),
        'editAccount'=>wc_get_account_endpoint_url('edit-account'),'lostPassword'=>wc_lostpassword_url()]);
    exit;
}
if (in_array($mode,['classic','blocks'],true)) {
    update_option('woocommerce_checkout_page_id',(int)get_option('fixture_'.$mode));
    exit;
}
if ($mode==='experience-policy') {
    $enabled=($argv[2]??'')==='on';
    $settings=\ACh\WPAccounts\Settings::current();
    $settings['allow_password_login']=$enabled;
    $settings['allow_email_registration']=$enabled;
    $settings['allow_mobile_password_reset']=$enabled;
    $settings['registration_fields']=['first_name'=>$enabled?'required':'off','last_name'=>$enabled?'optional':'off'];
    update_option(\ACh\WPAccounts\Settings::OPTION,$settings,false);
    exit;
}
if ($mode==='native-checkout-customer') {
    $kind=$argv[2]??'';$state=$argv[3]??'';
    $phones=['classic'=>['unbound'=>'09125557901','imported'=>'09125557902'],
        'blocks'=>['unbound'=>'09125557903','imported'=>'09125557904']];
    if (!isset($phones[$kind][$state])) throw new RuntimeException('Invalid isolated customer fixture');
    $login='fixture_native_'.$kind.'_'.$state;
    $email=$login.'@example.invalid';$mobile=$phones[$kind][$state];
    $id=wp_insert_user(['user_login'=>$login,'user_email'=>$email,
        'user_pass'=>'fixture-only-legacy-password-123','role'=>'customer']);
    if (!is_int($id)||$id<=0) throw new RuntimeException('Synthetic customer fixture failed');
    if ($state==='imported') \ACh\WPAccounts\Identity::importReviewedMapping($id,$mobile,hash('sha256',$login));
    echo wp_json_encode(compact('id','login','email','mobile'));exit;
}
if ($mode==='reset-fixture') {
    $login='fixture_browser_reset';
    $password='fixture-reset-old-password-123';
    $id=wp_insert_user(['user_login'=>$login,'user_email'=>'reset-fixture@example.invalid','user_pass'=>$password,'role'=>'customer']);
    if (is_wp_error($id)) throw new RuntimeException($id->get_error_message());
    $mobile='09125557789';
    \ACh\WPAccounts\Identity::bind($id,'+98'.substr($mobile,1),'absent');
    echo wp_json_encode(compact('login','password','mobile'));exit;
}
if ($mode==='email-policy') {
    $s=\ACh\WPAccounts\Settings::current();$s['allow_email_login']=($argv[2]??'')==='on';
    update_option(\ACh\WPAccounts\Settings::OPTION,$s,false);exit;
}
if ($mode==='auth-restriction') {
    update_option('fixture_native_restriction',($argv[2]??'')==='on');exit;
}
if ($mode==='concurrent-admin') {
    wp_set_current_user(get_user_by('login','fixture_admin')->ID);
    $s=\ACh\WPAccounts\Settings::current();
    $result=\ACh\WPAccounts\Settings::update(['verification'=>['cooldown'=>7,'codeLifetime'=>240]],$s['revision']);
    echo wp_json_encode(['revision'=>$result['revision']]);exit;
}
if ($mode==='security-policy') {
    $policy=$argv[2]??'off';$vendor=$argv[3]??'ok';$method=$argv[4]??'turnstile';$question=($argv[5]??'question')==='question';
    if (!in_array($policy,['off','adaptive','emergency'],true)||!in_array($vendor,['ok','offline'],true)||!in_array($method,['local','turnstile'],true)) {
        throw new RuntimeException('Invalid synthetic security fixture.');
    }
    $s=\ACh\WPAccounts\Settings::current();
    $s['security']=array_replace(\ACh\WPAccounts\Security::defaults(),[
        'mode'=>$policy,'challengeProvider'=>$method,'localHumanCheck'=>$question
    ],$method==='turnstile' && $policy!=='off'?['siteKey'=>'fixture-site','secret'=>'fixture-turnstile-secret']:[]);
    update_option(\ACh\WPAccounts\Settings::OPTION,$s,false);
    update_option('fixture_turnstile_state',$vendor,false);
    exit;
}
if ($mode==='manual-fixture') {
    $action=$argv[2]??'';
    if ($action==='setup') {
        $settings=\ACh\WPAccounts\Settings::current();
        $settings['auth_enabled']=true;
        $settings['allow_registration']=true;
        $settings['registration_fields']=['first_name'=>'off','last_name'=>'off'];
        $settings['security']['mode']='off';
        $settings['security']['manualVerification']=false;
        $settings['verification']['codeLifetime']=300;
        update_option(\ACh\WPAccounts\Settings::OPTION,$settings,false);
        update_option('woocommerce_enable_myaccount_registration','yes');
        update_option('fixture_ux_sms_state','accepted',false);
        exit;
    }
    if($action==='sms' && in_array($argv[3]??'',['accepted','failed','uncertain'],true)){
        update_option('fixture_ux_sms_state',$argv[3],false);exit;
    }
    if($action==='lookup'){
        global $wpdb;
        $mobile=\ACh\WPAccounts\Mobile::normalize($argv[3]??'');
        if(!in_array($mobile,['+989352345691','+989352345692'],true))throw new RuntimeException('Unexpected fixture number');
        $table=\ACh\WPAccounts\Schema::table('challenges');
        $row=$wpdb->get_row($wpdb->prepare("SELECT id,send_state,attempts,expires_at,verified_at,consumed_at FROM $table WHERE mobile=%s ORDER BY created_at DESC LIMIT 1",$mobile),ARRAY_A);
        $identity=\ACh\WPAccounts\Identity::byMobile($mobile);
        echo wp_json_encode(['row'=>$row,'verified'=>$identity && (int)$identity->verified_at>0,
            'usage'=>array_intersect_key((new \ACh\WPAccounts\Verification())->usageSnapshot(),array_flip(['last_hour','last_24_hours','last_30_days']))]);
        exit;
    }
    throw new RuntimeException('Invalid manual fixture action');
}
if ($mode==='settings-state') {
    $s=\ACh\WPAccounts\Settings::current();
    echo wp_json_encode(['revision'=>$s['revision'],'verification'=>$s['verification'],'appearance'=>$s['appearance'],
        'securitySiteKey'=>$s['security']['siteKey'],'securityConfigured'=>$s['security']['secret']!=='',
        'template'=>$s['providers']['kavenegar']['default']['template'],
        'credentialPreserved'=>$s['providers']['kavenegar']['credentials']['api_key']==='fixture-only-key']);exit;
}
if ($mode==='appearance-media') {
    $uploads=wp_upload_dir();
    if ($uploads['error']) throw new RuntimeException($uploads['error']);
    $media=static function($name,$mime,$bytes)use($uploads){
        $file=$uploads['path'].'/'.$name;
        file_put_contents($file,$bytes);
        $id=wp_insert_attachment(['post_title'=>$name,'post_mime_type'=>$mime,'post_status'=>'inherit'],$file);
        if (!is_int($id)||$id<=0)throw new RuntimeException('Attachment fixture failed');
        update_attached_file($id,$file);return $id;
    };
    $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jL6QAAAAASUVORK5CYII=');
    $logo=$media('fixture-custom-logo.png','image/png',$png);
    $inherited=$media('fixture-inherited-logo.png','image/png',$png);
    set_theme_mod('custom_logo',$inherited);
    $fonts=glob(WP_CONTENT_DIR.'/themes/*/assets/fonts/*/*.woff2');
    if (!$fonts)throw new RuntimeException('Local fixture font missing');
    $font=$media('fixture-local-font.woff2','font/woff2',file_get_contents($fonts[0]));
    echo wp_json_encode(compact('logo','font','inherited'));exit;
}
if ($mode==='default-checkout-policy') {
    $settings=\ACh\WPAccounts\Settings::current();
    $settings['checkout_reverify']=false;
    update_option(\ACh\WPAccounts\Settings::OPTION,$settings,false);
    exit;
}
if ($mode==='layout-cooldown') {
    $state=$argv[2]??'';
    if (!in_array($state,['long','normal'],true)) throw new RuntimeException('Invalid layout fixture state');
    $settings=\ACh\WPAccounts\Settings::current();
    $settings['verification']['cooldown']=$state==='long'?8:1;
    update_option(\ACh\WPAccounts\Settings::OPTION,$settings,false);
    exit;
}
if (in_array($mode,['persian','english'],true)) {
    update_option('WPLANG',$mode==='persian'?'fa_IR':'');
    exit;
}
if (in_array($mode,['email-confirm-enabled','email-confirm-disabled'],true)) {
    $enabled=$mode==='email-confirm-enabled';
    $settings=\ACh\WPAccounts\Settings::current();
    $settings['allow_password_login']=$enabled;
    update_option(\ACh\WPAccounts\Settings::OPTION,$settings,false);
    $name=$enabled?'fixture_email_enabled':'fixture_email_disabled';
    $mobile=$enabled?'09125557775':'09125557776';
    $password='fixture-only-confirm-password-123';
    $id=wp_insert_user(['user_login'=>$name,'user_email'=>$name.'@example.invalid','user_pass'=>$password,'role'=>'customer']);
    if (is_wp_error($id)) { throw new RuntimeException($id->get_error_message()); }
    \ACh\WPAccounts\Identity::bind($id,'+98'.substr($mobile,1),'absent');
    $link='';
    add_action('woocommerce_customer_verify_email_notification',static function($userId,$url) use (&$link,$id) {
        if ($userId===$id) { $link=$url; }
    },10,2);
    wc_get_container()->get(\Automattic\WooCommerce\Internal\CustomerEmailVerification\VerificationController::class)->send_verification_email($id);
    if (!$link) { throw new RuntimeException('Native synthetic confirmation link missing'); }
    echo wp_json_encode(['url'=>$link,'id'=>$id,'mobile'=>$mobile,'password'=>$password]);
    exit;
}
if ($mode==='email-confirm-state') {
    $service=wc_get_container()->get(\Automattic\WooCommerce\Internal\CustomerEmailVerification\EmailVerificationService::class);
    echo wp_json_encode($service->is_verified((int)($argv[2] ?? 0)));
    exit;
}
if ($mode==='token-fixture') {
    update_option('fixture_token_enabled',true);
    $owner=\ACh\WPAccounts\Identity::byMobile('+989125557771');
    if (!$owner) { throw new RuntimeException('Classic fixture owner missing'); }
    $ids=[];
    foreach (['1111','2222'] as $last4) {
        $token=new WC_Payment_Token_CC();
        $token->set_token('fixture-token-'.$last4);
        $token->set_gateway_id('fixture_token');
        $token->set_user_id((int)$owner->user_id);
        $token->set_card_type('visa');
        $token->set_last4($last4);
        $token->set_expiry_month('12');
        $token->set_expiry_year('2035');
        $token->set_default($last4==='1111');
        $ids[]=$token->save();
    }
    echo wp_json_encode($ids);
    exit;
}
if ($mode==='token-remove') {
    $token=WC_Payment_Tokens::get((int)($argv[2] ?? 0));
    if (!$token || $token->get_gateway_id()!=='fixture_token') { throw new RuntimeException('Not a fixture token'); }
    $token->delete(true);
    exit;
}
if ($mode==='token-disable') {
    delete_option('fixture_token_enabled');
    exit;
}
if ($mode==='strict-checkout-policy') {
    $settings=\ACh\WPAccounts\Settings::current();
    $settings['checkout_reverify']=true;
    update_option(\ACh\WPAccounts\Settings::OPTION,$settings,false);
    $owner=\ACh\WPAccounts\Identity::byMobile('+989125557771');
    global $wpdb;
    $wpdb->delete(\ACh\WPAccounts\Schema::table('session_proofs'),['user_id'=>$owner->user_id],['%d']);
    exit;
}
if (in_array($mode,['order-pay','order-pay-strict','order-pay-token'],true)) {
    $settings=\ACh\WPAccounts\Settings::current();
    $settings['checkout_reverify']=$mode!=='order-pay';
    update_option(\ACh\WPAccounts\Settings::OPTION,$settings,false);
    global $wpdb;
    $owner=\ACh\WPAccounts\Identity::byMobile('+989125557771');
    if (!$owner) { throw new RuntimeException('Classic fixture owner missing'); }
    $wpdb->delete(\ACh\WPAccounts\Schema::table('session_proofs'),['user_id'=>$owner->user_id],['%d']);
    $order=wc_create_order(['customer_id'=>$owner->user_id]);
    $order->add_product(wc_get_product((int)json_decode(file_get_contents($dir.'/browser-fixture.json'),true)['product']),1);
    $order->set_billing_first_name('Fixture');
    $order->set_billing_last_name('Customer');
    $order->set_billing_email('historical@example.invalid');
    $order->set_billing_phone('09129999999');
    $order->set_payment_method($mode==='order-pay-token'?'fixture_token':'bacs');
    $order->calculate_totals();
    $order->save();
    echo wp_json_encode(['url'=>$order->get_checkout_payment_url(),'id'=>$order->get_id()]);
    exit;
}
if ($mode==='state') {
    global $wpdb;
    $orders=wc_get_orders(['limit'=>-1,'type'=>'shop_order','status'=>['on-hold','processing','completed','pending','failed','checkout-draft']]);
    echo wp_json_encode(array_map(static fn($o)=>[
        'id'=>$o->get_id(),'customer'=>$o->get_customer_id(),'status'=>$o->get_status(),
        'total'=>$o->get_total(),'items'=>count($o->get_items()),'gateway'=>$o->get_payment_method(),
        'phone'=>$o->get_billing_phone(),'email'=>$o->get_billing_email(),'notes'=>$o->get_customer_note(),
        'token'=>$o->get_meta('_fixture_token'),'save'=>(bool)$o->get_meta('_fixture_save'),'calls'=>(int)$o->get_meta('_fixture_payment_calls'),
    ],$orders));
    exit;
}
if (($theme=getenv('ACH_TEST_THEME'))!==false && $theme!=='') {
    if (!wp_get_theme($theme)->exists()) throw new RuntimeException('Fixture theme not installed');
    switch_theme($theme);
}
foreach (['ach-wp-accounts/ach-wp-accounts.php','woocommerce/woocommerce.php'] as $plugin) {
    $result=activate_plugin($plugin);
    if (is_wp_error($result)) { throw new RuntimeException($result->get_error_message()); }
}
\WC_Install::create_pages();
$blocks=(int)wc_get_page_id('checkout');
$classic=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Classic checkout','post_name'=>'checkout-classic','post_content'=>'[woocommerce_checkout]']);
update_option('fixture_blocks',$blocks);
update_option('fixture_classic',$classic);
update_option('woocommerce_checkout_page_id',$classic);
update_option('permalink_structure','/%postname%/');
update_option('woocommerce_coming_soon','no');
update_option('woocommerce_store_pages_only','no');
update_option('woocommerce_default_country','US:CA');
update_option('woocommerce_currency','USD');
update_option('woocommerce_enable_guest_checkout','no');
update_option('woocommerce_enable_signup_and_login_from_checkout','yes');
update_option('woocommerce_enable_myaccount_registration','yes');
update_option('woocommerce_enable_checkout_login_reminder','yes');
update_option('users_can_register',true);
update_option('woocommerce_bacs_settings',['enabled'=>'yes','title'=>'Fixture bank transfer','description'=>'Fixture only']);
update_option('woocommerce_enable_coupons','yes');
$product=new WC_Product_Simple();
$product->set_name('Fixture virtual product');
$product->set_status('publish');
$product->set_virtual(true);
$product->set_regular_price('25');
$productId=$product->save();
$coupon=new WC_Coupon();
$coupon->set_code('fixture5');
$coupon->set_discount_type('fixed_cart');
$coupon->set_amount('5');
$coupon->save();
$settings=\ACh\WPAccounts\Settings::defaults();
$settings['auth_enabled']=true;
$settings['allow_registration']=true;
$settings['checkout_required']=true;
$settings['allow_email_registration']=false;
$settings['allow_password_login']=false;
$settings['selected_provider']='kavenegar';
$settings['providers']['kavenegar']=['credentials'=>['api_key'=>'fixture-only-key'],
    'default'=>['mode'=>'pattern','template'=>'fixture-template','tokens'=>[]],'purposes'=>[]];
// This disposable suite deliberately re-verifies one synthetic account
// across several independent payment scenarios. Rate limits themselves
// are covered separately by the native concurrency/verification suite.
$settings['verification']['cooldown']=1;
$settings['verification']['mobileHourly']=20;
// Broad payment scenarios intentionally repeat one browser. Exercise actual
// default and challenge escalation in the dedicated security suite.
$settings['security']['mode']='off';
update_option(\ACh\WPAccounts\Settings::OPTION,$settings,false);
\ACh\WPAccounts\Settings::sender();
$legacy=wp_insert_user(['user_login'=>'fixture_browser_legacy','user_email'=>'legacy@example.invalid',
    'user_pass'=>'fixture-only-legacy-password-123','role'=>'customer']);
$legacyAdmin=get_user_by('login','fixture_admin');
wp_set_password('fixture-only-admin-password-123',$legacyAdmin->ID);
flush_rewrite_rules(false);
file_put_contents($dir.'/browser-fixture.json',wp_json_encode([
    'product'=>$productId,'account'=>wc_get_page_permalink('myaccount'),
    'classic'=>get_permalink($classic),'blocks'=>get_permalink($blocks),'legacy'=>$legacy,
]));
