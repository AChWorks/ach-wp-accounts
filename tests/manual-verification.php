<?php
use ACh\WPAccounts\{AccountFlow,Admin,AdminView,Diagnostics,Identity,Lifecycle,MobileCodeDelivery,Schema,Security,SendResult,SessionProof,Settings,SettingsError,Verification,VerificationError,VerificationPolicy};

ob_start();
$root=getenv('ACH_TEST_WP');
$_SERVER['REQUEST_METHOD']='POST';
if(!$root){throw new RuntimeException('Run isolated fixture.');}
require $root.'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
require_once ABSPATH.'wp-admin/includes/template.php';
if(DB_NAME!=='accounts_fixture'||wp_get_environment_type()!=='local'||get_option('siteurl')!=='https://accounts.test'){
    throw new RuntimeException('Not isolated.');
}
if(!is_plugin_active('ach-wp-accounts/ach-wp-accounts.php')){
    $result=activate_plugin('ach-wp-accounts/ach-wp-accounts.php');
    if(is_wp_error($result)){throw new RuntimeException('Activation failed');}
}
function manualCheck(bool $ok,string $message):void{if(!$ok){throw new RuntimeException($message);}}
function manualError(callable $fn,string $code):void{
    try{$fn();}catch(VerificationError|SettingsError $error){
        manualCheck($error->getMessage()===$code,'Expected '.$code.' got '.$error->getMessage());return;
    }
    throw new RuntimeException('Expected '.$code);
}
final class ManualFixtureSender implements MobileCodeDelivery{
    public int $calls=0;
    public string $code='';
    public function __construct(private string $state='accepted'){}
    public function id():string{return 'fixture';}
    public function send(string $mobile,string $code,string $purpose):SendResult{
        ++$this->calls;$this->code=$code;
        return new SendResult($this->state,'fixture','923456');
    }
}
function manualGuest():void{
    wp_set_current_user(0);unset($_COOKIE[LOGGED_IN_COOKIE]);
}
function manualPolicy(bool $on):void{
    Admin::process('security',['ach_action'=>'manual_policy','manualVerification'=>$on?'1':'0',
        'revision'=>Settings::read()['revision'],'_ach_nonce'=>wp_create_nonce('ach_accounts_admin_manual_policy')]);
}
function manualForm(string $id,string $mobile,string $version):array{
    return ['ach_action'=>'manual_issue','request_id'=>$id,'manual_mobile'=>$mobile,'manual_version'=>$version,
        'confirm_ownership'=>'1','_ach_nonce'=>wp_create_nonce('ach_accounts_admin_manual_issue:'.$id)];
}
function manualRender(array $result=[],bool $fragment=false):string{
    ob_start();try{AdminView::render('diagnostics',Settings::read(),$result,$fragment);return (string)ob_get_contents();}
    finally{ob_end_clean();}
}
global $wpdb;
$_SERVER['HTTPS']='on';
$admin=get_user_by('login','fixture_admin');
$original=Settings::current();
$settings=Settings::defaults();$settings['allow_registration']=true;
$settings['security']['mode']='off';
update_option(Settings::OPTION,$settings,false);
$oldRegistration=get_option('users_can_register');
update_option('users_can_register',true);
$challenges=Schema::table('challenges');$events=Schema::table('events');
foreach(['challenges','events','limits'] as $table){$wpdb->query('TRUNCATE TABLE '.Schema::table($table));}
$service=new Verification(new VerificationPolicy(cooldown:1,siteHourly:50));
$sender=new ManualFixtureSender();
$epoch=Lifecycle::epoch();$legacyUntil=Lifecycle::legacyLimitsUntil();
$oldId=bin2hex(random_bytes(16));$oldFlow=bin2hex(random_bytes(32));
$service->issue($oldId,'09352345671','login',$oldFlow,'192.0.2.1',$sender);
$oldUsage=$service->usageSnapshot();
$oldHash=$wpdb->get_var($wpdb->prepare("SELECT code_hash FROM $challenges WHERE id=%s",$oldId));
// Actual old layout, not merely a changed schema marker.
manualCheck($wpdb->query("ALTER TABLE $challenges DROP COLUMN manual_actor,DROP COLUMN manual_revision")!==false,'Remove fixture v3 column failed');
manualCheck($wpdb->query("ALTER TABLE $events DROP INDEX request_id,DROP COLUMN actor_id,DROP COLUMN request_id")!==false,'Remove fixture audit columns failed');
get_role('administrator')->remove_cap(Verification::MANUAL_CAPABILITY);
update_option(Lifecycle::VERSION_OPTION,2,false);
Lifecycle::install();
manualCheck(Lifecycle::ready()&&Schema::VERSION===3&&Lifecycle::epoch()===$epoch&&Lifecycle::legacyLimitsUntil()===$legacyUntil,'v2 transition changed lifecycle');
manualCheck($wpdb->get_var($wpdb->prepare("SELECT code_hash FROM $challenges WHERE id=%s",$oldId))===$oldHash,'Old live OTP changed');
manualCheck($service->usageSnapshot()['last_hour']===$oldUsage['last_hour'],'Migration reset SMS usage');
manualCheck(get_role('administrator')->has_cap(Verification::MANUAL_CAPABILITY),'New administrator capability missing');
$oldProof=$service->verify($oldId,'login',$oldFlow,$sender->code);
manualCheck($service->consume($oldId,'login',$oldFlow,$oldProof)==='+989352345671','Pre-upgrade OTP unusable');
get_role('administrator')->remove_cap(Verification::MANUAL_CAPABILITY);
Lifecycle::install(true);
manualCheck(!get_role('administrator')->has_cap(Verification::MANUAL_CAPABILITY),'Routine install restored revoked permission');
get_role('administrator')->add_cap(Verification::MANUAL_CAPABILITY);
echo "PASS: real v2 layout upgrade, live SMS proof, spend and independent capability lifecycle\n";

manualGuest();
$flow=new AccountFlow($service);
$browser=bin2hex(random_bytes(32));
$mobile='09352345672';
$ticket=$flow->start($browser,$mobile,'login','wp');
$sender=new ManualFixtureSender('uncertain');
$state=$flow->issue($browser,$ticket,'192.0.2.2',$sender);
$id=$state['id'];
$wpAdmin=$admin->ID;
wp_set_current_user($wpAdmin);
manualCheck(!Verification::manualEnabled()&&!$service->manualCandidates([$id]),'Manual policy not off by default');
manualError(fn()=>$service->issueManual($id,$mobile,str_repeat('a',64),true),'forbidden');
manualPolicy(true);
manualCheck(Verification::manualAllowed(),'Authorized administrator not enabled');
$version=$service->manualCandidates([$id])[$id]['version'];
$post=manualForm($id,$mobile,$version);
$_GET=['tab'=>'diagnostics','correlation_id'=>$id];
$beforeHtml=manualRender();
manualCheck(str_contains($beforeHtml,'data-ach-manual-form')&&!str_contains($beforeHtml,'data-ach-manual-code')&&!str_contains($beforeHtml,$mobile),'Manual action exposed a secret or full mobile');
manualError(fn()=>Admin::process('diagnostics',array_replace($post,['_ach_nonce'=>'invalid'])),'invalid_nonce');
manualError(fn()=>Admin::process('diagnostics',array_replace($post,['confirm_ownership'=>'0'])),'confirmation_required');
manualError(fn()=>Admin::process('diagnostics',array_replace($post,['manual_mobile'=>'09352345679'])),'manual_unavailable');
manualError(fn()=>Admin::process('diagnostics',array_replace($post,['manual_mobile'=>'invalid'])),'invalid_mobile');
$limited=wp_insert_user(['user_login'=>'fixture_manual_limited','user_pass'=>wp_generate_password(32),'role'=>'subscriber']);
$limitedUser=get_userdata($limited);$limitedUser->add_cap('manage_options');
wp_set_current_user($limited);
manualCheck(!$service->manualCandidates([$id])&&!str_contains(manualRender(),'data-ach-manual-form'),'Settings-only user can see manual action');
manualError(fn()=>Admin::process('diagnostics',manualForm($id,$mobile,$version)),'forbidden');
wp_set_current_user($wpAdmin);
unset($_SERVER['HTTPS']);
manualError(fn()=>Admin::process('diagnostics',$post),'forbidden');
$_SERVER['HTTPS']='on';
manualGuest();
manualError(fn()=>$flow->complete($browser,$ticket,$sender->code==='000000'?'111111':'000000'),'invalid_proof');
wp_set_current_user($wpAdmin);
$initial=$wpdb->get_row($wpdb->prepare("SELECT * FROM $challenges WHERE id=%s",$id));
$result=Admin::process('diagnostics',$post);
$manual=$result['manual_code'];
manualCheck(preg_match('/\A[0-9]{6}\z/D',$manual['code'])===1&&$manual['expires_at']===(int)$initial->expires_at,'Manual result invalid');
manualCheck(str_contains(manualRender($result),'data-ach-manual-code')&&!str_contains(manualRender($result,true),'data-ach-manual-code')&&!str_contains(manualRender(),'data-ach-manual-code'),'Code visible outside immediate native response');
manualError(fn()=>Admin::process('diagnostics',$post),'manual_unavailable');
$version2=$service->manualCandidates([$id])[$id]['version'];
$replacement=Admin::process('diagnostics',manualForm($id,'۰۹۳۵۲۳۴۵۶۷۲',$version2))['manual_code'];
manualCheck($replacement['code']!==$manual['code'],'Reissue reused old manual code');
$after=$wpdb->get_row($wpdb->prepare("SELECT * FROM $challenges WHERE id=%s",$id));
manualCheck($after->manual_actor==$wpAdmin&&$after->code_hash!==$initial->code_hash&&$after->manual_revision!==$initial->manual_revision&&
    $after->attempts===$initial->attempts&&$after->expires_at===$initial->expires_at&&$after->send_state==='uncertain'&&$sender->calls===1,'Manual issuance changed existing accounting/expiry/attempts/result');
manualPolicy(false);
manualGuest();
manualError(fn()=>$flow->complete($browser,$ticket,$replacement['code']),'invalid_proof');
wp_set_current_user($wpAdmin);manualPolicy(true);manualGuest();
manualError(fn()=>$flow->complete(bin2hex(random_bytes(32)),$ticket,$replacement['code']),'invalid_context');
manualError(fn()=>$flow->complete($browser,$ticket,$manual['code']),'invalid_proof');
add_action('set_logged_in_cookie',static function($cookie):void{$_COOKIE[LOGGED_IN_COOKIE]=$cookie;});
$outcome=$flow->complete($browser,$ticket,$replacement['code']);
$identity=Identity::byMobile($mobile);
manualCheck($outcome['outcome']==='authenticated'&&$outcome['created']&&$identity&&(int)$identity->verified_at>0&&
    get_current_user_id()===(int)$identity->user_id&&SessionProof::qualifies(),'Manual code did not grant normal Verified identity');
manualCheck($sender->calls===1,'Manual flow sent another SMS');
manualGuest();manualError(fn()=>$flow->complete($browser,$ticket,$replacement['code']),'identity_changed');
wp_set_current_user($wpAdmin);
manualCheck(!$service->manualCandidates([$id]),'Consumed manual challenge remained issuable');
$records=Diagnostics::query(['correlation_id'=>$id]);
$manualRows=array_values(array_filter($records['items'],static fn($r)=>$r['category']==='manual'));
manualCheck(count($manualRows)===3&&count(array_filter($manualRows,static fn($r)=>$r['code']==='manual_code_verified'))===1,'Manual audit missing');
foreach($manualRows as $row){
    manualCheck($row['actor_id']===$wpAdmin&&$row['request_id']===$id&&$row['timestamp']>0&&$row['reference']==='','Manual audit attribution wrong');
}
manualCheck(count(array_filter($records['items'],static fn($r)=>$r['category']==='sms'&&$r['state']==='uncertain'))===1,'Original provider result lost');
if(function_exists('wp_get_ability')){
    $result=wp_get_ability('ach-wp-accounts/diagnostics-query')->execute(['correlation_id'=>$id]);
    manualCheck(is_array($result)&&count($result['items'])===4&&!str_contains(json_encode($result),'manual_version'),'Diagnostic ability schema invalid');
}
echo "PASS: opt-in, independent permission, TLS, nonce, exact number, native one-response code, stale form, reissue, disabled policy, browser binding and actual Verified registration with audit\n";

// Definite failure retains the customer's existing code form only when opted in.
manualGuest();
$failedId=bin2hex(random_bytes(16));$failedFlow=bin2hex(random_bytes(32));
$sender=new ManualFixtureSender('failed');
$failed=$service->issue($failedId,'09352345673','login',$failedFlow,'192.0.2.3',$sender);
manualCheck($failed['state']==='failed'&&$failed['manual_available']===true,'Failed send has no assisted path');
manualError(fn()=>$service->verify($failedId,'login',$failedFlow,$sender->code),'invalid_proof');
wp_set_current_user($wpAdmin);
$manual=Admin::process('diagnostics',manualForm($failedId,'09352345673',$service->manualCandidates([$failedId])[$failedId]['version']))['manual_code'];
manualGuest();
manualError(fn()=>$service->verify($failedId,'link',$failedFlow,$manual['code']),'invalid_proof');
$proof=$service->verify($failedId,'login',$failedFlow,$manual['code']);
manualCheck($service->consume($failedId,'login',$failedFlow,$proof)==='+989352345673','Failed provider manual proof unusable');
manualError(fn()=>$service->consume($failedId,'login',$failedFlow,$proof),'invalid_proof');
wp_set_current_user($wpAdmin);
manualPolicy(false);
manualGuest();
$otherId=bin2hex(random_bytes(16));
$other=$service->issue($otherId,'09352345674','login',bin2hex(random_bytes(32)),'192.0.2.4',new ManualFixtureSender('failed'));
manualCheck(!isset($other['manual_available']),'Default failed UI changed');
wp_set_current_user($wpAdmin);manualPolicy(true);
$v=$service->manualCandidates([$otherId])[$otherId]['version'];
$wpdb->update($challenges,['expires_at'=>time()-1],['id'=>$otherId]);
manualCheck(!$service->manualCandidates([$otherId]),'Expired challenge available');
manualError(fn()=>Admin::process('diagnostics',manualForm($otherId,'09352345674',$v)),'manual_unavailable');
manualGuest();
$exhausted=bin2hex(random_bytes(16));$service->issue($exhausted,'09352345675','login',bin2hex(random_bytes(32)),'192.0.2.5',new ManualFixtureSender());
$test=bin2hex(random_bytes(16));$service->issue($test,'09352345676','test_login',bin2hex(random_bytes(32)),'192.0.2.6',new ManualFixtureSender());
wp_set_current_user($wpAdmin);
$v=$service->manualCandidates([$exhausted])[$exhausted]['version'];
$wpdb->query($wpdb->prepare("UPDATE $challenges SET attempts=max_attempts WHERE id=%s",$exhausted));
manualCheck(!$service->manualCandidates([$exhausted,$test]),'Exhausted or test challenge available');
manualError(fn()=>Admin::process('diagnostics',manualForm($exhausted,'09352345675',$v)),'manual_unavailable');
// Manual issuance must also work when the provider result is still pending,
// and must not be overwritten by a later definite failure.
manualGuest();
$pending=bin2hex(random_bytes(16));$pendingFlow=bin2hex(random_bytes(32));
$pendingSender=new class($service,$pending,$wpAdmin) implements MobileCodeDelivery{
    public string $manual='';public int $calls=0;
    public function __construct(private Verification $service,private string $id,private int $admin){}
    public function id():string{return 'fixture';}
    public function send(string $mobile,string $code,string $purpose):SendResult{
        ++$this->calls;wp_set_current_user($this->admin);
        $version=$this->service->manualCandidates([$this->id])[$this->id]['version'];
        $this->manual=$this->service->issueManual($this->id,$mobile,$version,true)['code'];
        manualGuest();
        return new SendResult('failed','fixture');
    }
};
$state=$service->issue($pending,'09352345677','login',$pendingFlow,'192.0.2.7',$pendingSender);
manualCheck($state['state']==='failed'&&$pendingSender->calls===1&&$pendingSender->manual!=='','In-flight fixture failed');
$proof=$service->verify($pending,'login',$pendingFlow,$pendingSender->manual);
manualCheck($service->consume($pending,'login',$pendingFlow,$proof)==='+989352345677','Provider completion overwrote manual code');
echo "PASS: definite failure, in-flight provider completion, purpose, single use, expiry, exhausted and test exclusion\n";
manualGuest();
$boundUser=wp_insert_user(['user_login'=>'fixture_manual_privacy','user_pass'=>wp_generate_password(32),'user_email'=>'manual-privacy@example.invalid','role'=>'subscriber']);
$bound=Identity::bind($boundUser,'09352345678','absent');
$boundId=bin2hex(random_bytes(16));$boundFlow=bin2hex(random_bytes(32));
$service->issue($boundId,$bound->mobile,'login',$boundFlow,'192.0.2.8',new ManualFixtureSender(),$bound->revision);
wp_set_current_user($wpAdmin);
$boundCode=$service->issueManual($boundId,$bound->mobile,$service->manualCandidates([$boundId])[$boundId]['version'],true)['code'];
manualGuest();
$service->verify($boundId,'login',$boundFlow,$boundCode);
$privacy=\ACh\WPAccounts\Privacy::exportUser($boundUser);
manualCheck(str_contains(wp_json_encode($privacy),'Manual code verified'),'Privacy export lost manual verification evidence');
$erased=\ACh\WPAccounts\Privacy::eraseUser($boundUser);
manualCheck($erased['items_removed']&&get_userdata($boundUser),'Privacy erased native account or failed to erase temporary evidence');
wp_set_current_user($wpAdmin);
manualCheck(!Diagnostics::query(['correlation_id'=>$boundId])['items']&&count(Diagnostics::query(['correlation_id'=>$id])['items'])===4,'Privacy erasure did not target exact manual history');
echo "PASS: exact manual evidence privacy export and erasure\n";
manualGuest();
update_option('users_can_register',$oldRegistration);
update_option(Settings::OPTION,$original,false);
