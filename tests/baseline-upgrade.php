<?php
/** Exact published stable-to-candidate native upgrade, only in disposable fixture. */
use ACh\WPAccounts\{Identity,Settings,Schema,Lifecycle,Verification,MobileCodeDelivery,SendResult,Security};
$root=getenv('ACH_TEST_WP');$dir=getenv('ACH_TEST_DIR');
if (!$root||!$dir||getenv('ACH_BASELINE_UPGRADE')!=='1') throw new RuntimeException('Run exact baseline fixture');
// Exercise actual silent-update lifecycle bootstrap in a fresh process.
if (($argv[1]??'')==='verify') define('DOING_CRON',true);
require $root.'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
if (wp_get_environment_type()!=='local'||DB_NAME!=='accounts_fixture'||get_option('siteurl')!=='https://accounts.test') throw new RuntimeException('Not isolated');
function baselineCheck(bool $ok,string $message):void {if (!$ok) throw new RuntimeException($message);}
add_filter('pre_wp_mail','__return_true');
add_filter('pre_http_request',static fn()=>new WP_Error('fixture_no_network'),PHP_INT_MAX);
$file='ach-wp-accounts/ach-wp-accounts.php';
$version=get_plugin_data(WP_PLUGIN_DIR.'/'.$file,false,false)['Version'];
if (($argv[1]??'')==='prepare') {
    baselineCheck($version===getenv('ACH_BASELINE_VERSION'),'Wrong stable baseline');
    foreach ([$file,'woocommerce/woocommerce.php'] as $plugin) {
        $result=activate_plugin($plugin);
        baselineCheck(!is_wp_error($result),'Native activation failed');
    }
    wp_set_current_user(get_user_by('login','fixture_admin')->ID);
    $id=wp_insert_user(['user_login'=>'upgrade_fixture_customer','user_email'=>'upgrade-fixture@example.invalid','user_pass'=>'fixture-upgrade-password-123','role'=>'customer']);
    baselineCheck(is_int($id),'Native user fixture failed');
    $identity=Identity::bind($id,'+989121234567','absent');
    $order=wc_create_order(['customer_id'=>$id]);
    $order->set_billing_phone('09129999999');$order->set_billing_email('historical@example.invalid');$order->save();
    Settings::update([
        'providers'=>['kavenegar'=>['credentials'=>['api_key'=>'fixture-update-secret'],'default'=>['mode'=>'pattern','template'=>'fixture-update-template'],'purposes'=>[]]],
        'selected_provider'=>'kavenegar','auth_enabled'=>true,'checkout_required'=>true,'checkout_reverify'=>true,
        'allow_password_login'=>false,'allow_email_registration'=>false,
    ],Settings::read()['revision'],true);
    $challenge=bin2hex(random_bytes(16));$flow=bin2hex(random_bytes(32));
    $sender=new class implements MobileCodeDelivery {
        public string $code='';
        public function id():string{return 'fixture';}
        public function send(string $mobile,string $code,string $purpose):SendResult {
            $this->code=$code;return new SendResult('accepted','fixture','1');
        }
    };
    $verification=new Verification();
    $verification->issue($challenge,'09121119999','login',$flow,'192.0.2.1',$sender);
    $proof=$verification->verify($challenge,'login',$flow,$sender->code);
    $state=['id'=>$id,'order'=>$order->get_id(),'identity'=>get_object_vars($identity),
        'schema'=>(int)get_option(Lifecycle::VERSION_OPTION),'epoch'=>Lifecycle::epoch(),
        'cleanup'=>wp_next_scheduled('ach_wp_accounts_cleanup'),'settings'=>Settings::current(),
        'challenge'=>$challenge,'flow'=>$flow,'proof'=>$proof];
    file_put_contents($dir.'/baseline-state.json',wp_json_encode($state),LOCK_EX);
    chmod($dir.'/baseline-state.json',0600);
    echo "Prepared exact $version native user, verified identity, order, settings and unconsumed proof.\n";
    exit;
}
$manifest=json_decode(file_get_contents($dir.'/release-fixture/ach-wp-accounts-release.json'),true,512,JSON_THROW_ON_ERROR);
baselineCheck(($argv[1]??'')==='verify'&&$version===$manifest['version'] &&
    version_compare($version,getenv('ACH_BASELINE_VERSION'),'>'),'Wrong candidate');
$before=json_decode(file_get_contents($dir.'/baseline-state.json'),true,512,JSON_THROW_ON_ERROR);
$user=get_userdata($before['id']);
$order=wc_get_order($before['order']);
$identity=Identity::byUser($before['id']);
// The runtime supplies nested security defaults via Security::config().
$s=Settings::current();
$s['security']=Security::config();
baselineCheck($user instanceof WP_User && $user->user_email==='upgrade-fixture@example.invalid' && wp_check_password('fixture-upgrade-password-123',$user->user_pass,$user->ID),'Native account changed');
baselineCheck($identity && array_intersect_key(get_object_vars($identity),$before['identity'])===$before['identity'],'Identity changed');
baselineCheck($order && $order->get_customer_id()===$user->ID && $order->get_billing_phone()==='09129999999'&&$order->get_billing_email()==='historical@example.invalid','Native order changed');
// Preserve every prior setting and require conservative defaults for newly
// introduced keys; nested defaults (for example security) are checked too.
function baselineSettings(array $previous,array $current,array $defaults,string $prefix=''):void {
    foreach ($previous as $key=>$value) {
        baselineCheck(array_key_exists($key,$current),'Lost setting '.$prefix.$key);
        if (is_array($value) && is_array($current[$key])) {
            baselineSettings($value,$current[$key],is_array($defaults[$key]??null)?$defaults[$key]:[],$prefix.$key.'.');
        } else {
            baselineCheck($current[$key]===$value,'Changed setting '.$prefix.$key);
        }
    }
    foreach (array_diff_key($defaults,$previous) as $key=>$value) {
        baselineCheck(array_key_exists($key,$current)&&$current[$key]===$value,'Non-default new setting '.$prefix.$key);
    }
}
baselineSettings($before['settings'],$s,Settings::defaults());
baselineCheck(is_plugin_active($file) && Lifecycle::ready() &&
    (int)get_option(Lifecycle::VERSION_OPTION)===Schema::VERSION && Schema::VERSION>=$before['schema'] &&
    Lifecycle::epoch()===$before['epoch'] && wp_next_scheduled('ach_wp_accounts_cleanup')===$before['cleanup'],
    'Lifecycle, schema or authority epoch changed unexpectedly');
baselineCheck((new Verification())->consume($before['challenge'],'login',$before['flow'],$before['proof'])==='+989121119999',
    'Existing unconsumed proof did not survive native update');
echo "PASS: exact ".getenv('ACH_BASELINE_VERSION')." -> $version native ZIP update; preserved native account, password, order, identity, settings, proof and lifecycle.\n";
