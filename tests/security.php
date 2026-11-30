<?php
use ACh\WPAccounts\{AccountFlow,Admin,AdminView,Diagnostics,MobileCodeDelivery,Operations,Schema,Security,SendResult,Settings,SettingsError,Verification,VerificationError,VerificationPolicy};

$root=getenv('ACH_TEST_WP');
if(!$root){throw new RuntimeException('Run isolated fixture.');}
require $root.'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
if(wp_get_environment_type()!=='local' || DB_NAME!=='accounts_fixture' || get_option('siteurl')!=='https://accounts.test'){
    throw new RuntimeException('Not isolated.');
}
if(!is_plugin_active('ach-wp-accounts/ach-wp-accounts.php')){
    $activated=activate_plugin('ach-wp-accounts/ach-wp-accounts.php');
    if(is_wp_error($activated)){throw new RuntimeException('Fixture activation failed: '.$activated->get_error_message());}
}
require_once WP_PLUGIN_DIR.'/ach-wp-accounts/ach-wp-accounts.php';
function secCheck(bool $ok,string $message):void {
    if(!$ok){throw new RuntimeException($message);}
}
function secError(callable $fn,string $code):void {
    try{$fn();}catch(SettingsError|VerificationError $error){
        secCheck($error->getMessage()===$code,'Unexpected error: '.$error->getMessage().' expected '.$code);return;
    }
    throw new RuntimeException('Expected '.$code);
}
final class SecurityFixtureSender implements MobileCodeDelivery {
    public int $calls=0;
    public string $lastCode="";
    public function id():string{return 'fixture';}
    public function send(string $mobile,string $code,string $purpose):SendResult{
        ++$this->calls;$this->lastCode=$code;return new SendResult('accepted','fixture','1');
    }
}
function secReset():void {
    global $wpdb;
    foreach(['limits','challenges','events'] as $table){
        secCheck($wpdb->query('TRUNCATE TABLE '.Schema::table($table))!==false,'Fixture reset failed');
    }
}
function secConfig(array $patch):void {
    $s=Settings::current();$s['security']=array_replace(Security::defaults(),$patch);
    update_option(Settings::OPTION,$s,false);
}
function secTicket(AccountFlow $flow,string $browser,string $mobile):string{
    return $flow->start($browser,$mobile,'login','wp');
}
$before=Settings::current();
$admin=get_user_by('login','fixture_admin');
$_SERVER['HTTPS']='on';
wp_set_current_user($admin->ID);
update_option(Settings::OPTION,Settings::defaults(),false);
secCheck(Security::config()['mode']==='adaptive' && Security::config()['challengeProvider']==='local','Default local adaptive policy missing');
secError(fn()=>Settings::update(['security'=>['mode'=>'emergency','challengeProvider'=>'turnstile']],Settings::read()['revision']),'challenge_unconfigured');
secError(fn()=>Settings::update(['security'=>['localWorkBits'=>19]],Settings::read()['revision']),'invalid_settings');
secError(fn()=>Settings::update(['security'=>['secret'=>'fixture-secret']],Settings::read()['revision']),'credential_write_forbidden');
secError(fn()=>Settings::update(['security'=>['trustedProxies'=>['0.0.0.0/0']]],Settings::read()['revision']),'invalid_settings');
$keys=['siteKey'=>'fixture-site','secret'=>'fixture-secret','challengeProvider'=>'turnstile'];
$updated=Settings::update(['security'=>$keys+['mode'=>'adaptive']],Settings::read()['revision'],true);
secCheck($updated['security']['configured'] && !str_contains(json_encode($updated),'fixture-secret'),'Secret leaked or missing configuration');
if(function_exists('wp_get_ability')){
    $read=wp_get_ability('ach-wp-accounts/settings-read')->execute();
    secCheck(is_array($read)&&$read['security']['configured']&&!str_contains(json_encode($read),'fixture-secret'),'Native security projection invalid');
}
$proxy=Security::merge(Security::defaults(),['trustedProxies'=>['192.0.2.0/24','2001:db8:1::/48']],false);
secCheck(Security::network(['REMOTE_ADDR'=>'198.51.100.2','HTTP_X_FORWARDED_FOR'=>'203.0.113.9'],$proxy)==='198.51.100.2','Untrusted header changed peer');
secCheck(Security::network(['REMOTE_ADDR'=>'192.0.2.8','HTTP_X_FORWARDED_FOR'=>'203.0.113.9, 198.51.100.3, 192.0.2.7'],$proxy)==='198.51.100.3','Nearest untrusted forwarded hop incorrect');
secCheck(Security::network(['REMOTE_ADDR'=>'::ffff:192.0.2.8','HTTP_X_FORWARDED_FOR'=>'203.0.113.9, 192.0.2.7'],$proxy)==='203.0.113.9','IPv4-mapped proxy trust incorrect');
secCheck(Security::network(['REMOTE_ADDR'=>'192.0.2.8','HTTP_X_FORWARDED_FOR'=>'invalid, 198.51.100.3'],$proxy)==='192.0.2.8','Malformed header trusted');
secCheck(Security::network(['REMOTE_ADDR'=>'2001:db8:1::8','HTTP_X_FORWARDED_FOR'=>'2001:db8:2::2, 2001:db8:1::9'],$proxy)==='2001:db8:2::2','IPv6 proxy trust incorrect');
secCheck(Security::network(['REMOTE_ADDR'=>'192.0.2.8','HTTP_X_FORWARDED_FOR'=>'192.0.2.9'],$proxy)==='192.0.2.8','Wholly trusted chain asserted client');
echo "PASS: protected security settings, credential projection and trusted proxy chain\n";

wp_set_current_user(0);
$sender=new SecurityFixtureSender();
$flow=new AccountFlow(new Verification(new VerificationPolicy(cooldown:1,siteHourly:20)));
$a=bin2hex(random_bytes(32));$b=bin2hex(random_bytes(32));
$vendorCalls=0;$vendorMode='ok';$binding='';
$mock=static function($pre,$args,$url)use(&$vendorCalls,&$vendorMode,&$binding){
    ++$vendorCalls;
    secCheck($url==='https://challenges.cloudflare.com/turnstile/v0/siteverify' &&
        $args['sslverify']===true && $args['redirection']===0,'Unexpected fixture endpoint/transport');
    $body=$args['body'];if(is_string($body)){parse_str($body,$body);}
    secCheck($body['secret']==='fixture-secret' && $body['response']==='fixture-token','Wrong vendor request');
    if($vendorMode==='offline'){return new WP_Error('fixture_offline');}
    return ['response'=>['code'=>200],'body'=>wp_json_encode([
        'success'=>$vendorMode!=='invalid','hostname'=>$vendorMode==='host'?'elsewhere.invalid':'accounts.test',
        'action'=>$vendorMode==='action'?'wrong':'ach_otp','cdata'=>$vendorMode==='binding'?'wrong':$binding,
    ])];
};
add_filter('pre_http_request',$mock,PHP_INT_MAX,3);
secReset();
secConfig($keys+['mode'=>'adaptive','browserHourly'=>1]);
$t=secTicket($flow,$a,'09123456781');
secCheck($flow->issue($a,$t,'192.0.2.1',$sender)['state']==='accepted','Ordinary first send challenged');
$t=secTicket($flow,$b,'09123456782');
secCheck($flow->issue($b,$t,'192.0.2.1',$sender)['state']==='accepted','Shared NAT alone challenged');
$t=secTicket($flow,$a,'09123456783');
$result=$flow->issue($a,$t,'192.0.2.1',$sender);
secCheck($result['state']==='challenge_required' && $result['sitekey']==='fixture-site' && $sender->calls===2 && $vendorCalls===0,'Adaptive decision sent or validated prematurely');
$binding=$result['binding'];
foreach(['invalid','host','action','binding','offline'] as $vendorMode){
    secError(fn()=>$flow->issue($a,$t,'192.0.2.1',$sender,'fixture-token'),$vendorMode==='offline'?'challenge_unavailable':'challenge_invalid');
}
secCheck($sender->calls===2,'Rejected challenge dispatched SMS');
$vendorMode='ok';
secCheck($flow->issue($a,$t,'192.0.2.1',$sender,'fixture-token')['state']==='accepted' && $sender->calls===3,'Valid challenge did not allow one send');
$calls=$vendorCalls;
secCheck($flow->issue($a,$t,'192.0.2.1',$sender,'fixture-token')['state']==='accepted' && $sender->calls===3 && $vendorCalls===$calls,'Replay revalidated or resent');
$other=secTicket($flow,$a,'09123456784');
secError(fn()=>$flow->issue($a,$other,'192.0.2.1',$sender,'fixture-token'),'challenge_invalid');
echo "PASS: adaptive challenge, ordinary/shared-NAT flow, hostname/action/ticket binding, outage, exact replay\n";

require_once __DIR__.'/local-challenge-fixture.php';
secReset();$sender=new SecurityFixtureSender();
secConfig(['mode'=>'adaptive','browserHourly'=>1,'browserRecentSeconds'=>300,'localWorkBits'=>10]);
$calls=$vendorCalls;
$t=secTicket($flow,$a,'09123456781');$flow->issue($a,$t,'192.0.2.1',$sender);
$t=secTicket($flow,$a,'09123456782');
$local=$flow->issue($a,$t,'192.0.2.1',$sender);
secCheck($local['provider']==='local' && isset($local['question']) && $sender->calls===1,'Local adaptive risk did not challenge');
$flow->issue($b,secTicket($flow,$b,'09123456783'),'192.0.2.1',$sender);
secCheck($sender->calls===2,'Local challenge blocked ordinary independent browser');
$other=secTicket($flow,$a,'09123456784');
$otherLocal=$flow->issue($a,$other,'192.0.2.1',$sender);
secCheck($local['seed']!==$otherLocal['seed'],'Work challenge not ticket-bound');
$proof=fixtureLocalProof($local,$otherLocal);
secError(fn()=>$flow->issue($a,$t,'192.0.2.1',$sender,preg_replace('/:[0-9]+$/',':99',$proof)),'challenge_invalid');
secError(fn()=>$flow->issue($a,$other,'192.0.2.1',$sender,$proof),'challenge_invalid');
secCheck($sender->calls===2,'Invalid local work dispatched SMS');
secCheck($flow->issue($a,$t,'192.0.2.1',$sender,$proof)['state']==='accepted' && $sender->calls===3,'Local proof did not dispatch');
secCheck($flow->issue($a,$t,'192.0.2.1',$sender,$proof)['state']==='accepted' && $sender->calls===3,'Local replay duplicated dispatch');
secCheck($vendorCalls===$calls,'Local protection called a vendor');
secCheck($flow->issue($a,$t,'192.0.2.1',$sender,'invalid-local-token')['state']==='accepted' && $sender->calls===3,
    'An irrelevant token prevented exact replay');
secReset();$sender=new SecurityFixtureSender();
secConfig(['mode'=>'adaptive','localWorkBits'=>10]);
$t=secTicket($flow,$a,'09123456781');
secCheck($flow->issue($a,$t,'192.0.2.1',$sender,'invalid-local-token')['state']==='accepted' && $sender->calls===1,
    'Irrelevant token challenged an otherwise ordinary request');
secReset();$sender=new SecurityFixtureSender();
secConfig(['mode'=>'adaptive','localWorkBits'=>10]);
$t=$flow->start($a,'09123456781','login','wp',honeypot:true);
$local=$flow->issue($a,$t,'192.0.2.1',$sender);
secCheck($local['provider']==='local' && $sender->calls===0,'Honeypot did not raise challenge');
secConfig(['mode'=>'adaptive','honeypot'=>false]);
secCheck($flow->issue($a,$t,'192.0.2.1',$sender)['state']==='accepted','Disabled honeypot still challenged');
secReset();$sender=new SecurityFixtureSender();
secConfig(['mode'=>'emergency','localWorkBits'=>10,'localHumanCheck'=>false]);
$t=secTicket($flow,$a,'09123456781');
$local=$flow->issue($a,$t,'192.0.2.1',$sender);
secCheck($local['provider']==='local' && !isset($local['question']) && $sender->calls===0,'Local emergency work-only mode failed');
secCheck($flow->issue($a,$t,'192.0.2.1',$sender,fixtureLocalProof($local))['state']==='accepted','Local emergency did not accept valid work');
secCheck($vendorCalls===$calls,'Local emergency contacted vendor');
echo "PASS: local adaptive and emergency challenge, optional question/honeypot, ticket binding, invalid proof, replay and no vendor calls\n";
// Exercise actual reservations and verification outcomes, aging only fixture
// rows to distinguish recent mature evidence from longer-window spend.
// Retain the same site ledger; no synthetic customer account is created.
function secMatureCohort(array $entries,int $age,SecurityFixtureSender $sender):void{
    global $wpdb;
    $service=new Verification(new VerificationPolicy(cooldown:1,mobileHourly:20,networkHourly:100,siteHourly:100,siteDaily:100));
    $limits=Schema::table('limits');$challenges=Schema::table('challenges');
    $at=time()-$age;
    foreach($entries as [$mobile,$verified]){
        $normalized=\ACh\WPAccounts\Mobile::normalize($mobile);
        // Repeated successful sends represent separate elapsed cooldowns.
        $key=hash_hmac('sha256',"cooldown\0".$normalized,wp_salt('auth'));
        secCheck($wpdb->update($limits,['next_at'=>time()-1],['bucket_key'=>$key])!==false,'Fixture cooldown aging failed');
        $id=bin2hex(random_bytes(16));$flowId=bin2hex(random_bytes(32));
        $service->issue($id,$mobile,'login',$flowId,'192.0.2.1',$sender);
        if($verified){$service->verify($id,'login',$flowId,$sender->lastCode);}
        secCheck($wpdb->update($challenges,['created_at'=>$at,'verified_at'=>$verified?$at+1:0],['id'=>$id])===1,'Fixture challenge aging failed');
    }
    // Per-second rolling entries age together with the challenge cohort.
    // Preserve the actual retention duration for each accounting scope.
    secCheck($wpdb->query($wpdb->prepare("UPDATE $limits SET retire_at=%d+(retire_at-occurred_at),occurred_at=%d,
        bucket_key=SHA2(CONCAT(bucket_key,'cohort',%d),256)
        WHERE scope_key<>'' AND occurred_at>%d",$at,$at,$age,time()-60))!==false,'Fixture ledger aging failed');
}
$healthy=[['09123456781',true],['09123456782',true]];
$unverified=[['09123456781',false],['09123456782',false]];
$older=[['09123456785',true],['09123456786',true]];
// New browsers and networks, with an hourly allowance far from pressure.
// A mature failed-verification cohort must matter when day/month is pressured.
foreach([
    ['daily',7200,8,0,$unverified,true,'192.0.2.9'],
    ['healthy shared NAT',7200,8,0,$healthy,false,'192.0.2.1'],
    ['monthly',172800,100,8,$unverified,true,'192.0.2.9'],
    ['monthly disabled',172800,100,0,$unverified,false,'192.0.2.9'],
] as [$label,$age,$daily,$monthly,$mature,$challengeExpected,$network]){
    secReset();$sender=new SecurityFixtureSender();
    secConfig(['mode'=>'adaptive','pressurePercent'=>50,'minSample'=>2,'minVerifiedPercent'=>50,'localWorkBits'=>10]);
    secMatureCohort($older,$age,$sender);secMatureCohort($mature,1200,$sender);
    $candidate=new AccountFlow(new Verification(new VerificationPolicy(networkHourly:4,siteHourly:100,siteDaily:$daily,siteThirtyDay:$monthly)));
    $beforeCalls=$sender->calls;
    $result=$candidate->issue($b,secTicket($candidate,$b,'09123456789'),$network,$sender);
    secCheck($result['state']===($challengeExpected?'challenge_required':'accepted') &&
        $sender->calls===$beforeCalls+($challengeExpected?0:1),'Incorrect long-window risk: '.$label);
}
// A heavily retried but successful recipient can mask numerous unverified
// distinct recipients in the per-dispatch ratio. Both denominators matter.
secReset();$sender=new SecurityFixtureSender();
secConfig(['mode'=>'adaptive','pressurePercent'=>50,'minSample'=>4,'minVerifiedPercent'=>50,'localWorkBits'=>10]);
$diverse=array_merge(array_fill(0,5,['09123456781',true]),[
    ['09123456782',false],['09123456783',false],['09123456784',false],
]);
secMatureCohort($diverse,1200,$sender);
$diversityFlow=new AccountFlow(new Verification(new VerificationPolicy(networkHourly:20,siteHourly:100,siteDaily:16)));
$result=$diversityFlow->issue($b,secTicket($diversityFlow,$b,'09123456789'),'192.0.2.9',$sender);
secCheck($result['state']==='challenge_required' && $sender->calls===8,'Recipient diversity masked by repeated successful sends');
// A small sample of unverified recipients is not sufficient by itself.
secReset();$sender=new SecurityFixtureSender();
secMatureCohort([['09123456781',false],['09123456782',false]],1200,$sender);
$smallSample=new AccountFlow(new Verification(new VerificationPolicy(networkHourly:20,siteHourly:100,siteDaily:4)));
secCheck($smallSample->issue($b,secTicket($smallSample,$b,'09123456789'),'192.0.2.9',$sender)['state']==='accepted',
    'Insufficient mature sample escalated by itself');
echo "PASS: daily/30-day pressure, recipient diversity, mature sample and healthy shared NAT\n";

secReset();$sender=new SecurityFixtureSender();
secConfig($keys+['mode'=>'adaptive','pressurePercent'=>50]);
$small=new AccountFlow(new Verification(new VerificationPolicy(siteHourly:4)));
for($j=1;$j<=2;$j++){
    $browser=bin2hex(random_bytes(32));
    $small->issue($browser,secTicket($small,$browser,'0912345678'.$j),'192.0.2.'.$j,$sender);
}
$browser=bin2hex(random_bytes(32));
$t=secTicket($small,$browser,'09123456783');
secCheck($small->issue($browser,$t,'192.0.2.3',$sender)['state']==='challenge_required' && $sender->calls===2,'Distributed burst not challenged');
secConfig($keys+['mode'=>'emergency']);
secCheck($flow->issue($a,secTicket($flow,$a,'09123456784'),'198.51.100.1',$sender)['state']==='challenge_required','Emergency did not challenge new browser');
secReset();$sender=new SecurityFixtureSender();
$hard=new AccountFlow(new Verification(new VerificationPolicy(siteHourly:1)));
$t=secTicket($hard,$a,'09123456781');
$binding=$hard->issue($a,$t,'192.0.2.1',$sender)['binding'];
$hard->issue($a,$t,'192.0.2.1',$sender,'fixture-token');
$calls=$vendorCalls;
secError(fn()=>$hard->issue($b,secTicket($hard,$b,'09123456782'),'192.0.2.2',$sender,'fixture-token'),'rate_limited');
secCheck($sender->calls===1 && $vendorCalls===$calls,'Challenge overrode hard quota');
remove_filter('pre_http_request',$mock,PHP_INT_MAX);
echo "PASS: distributed burst, vendor emergency, hard quota remains authoritative\n";

secReset();wp_set_current_user($admin->ID);
update_option(Settings::OPTION,Settings::defaults(),false);
Settings::update(['providers'=>['kavenegar'=>['credentials'=>['api_key'=>'fixture-provider'],
    'default'=>['mode'=>'pattern','template'=>'fixture-template']]],'selected_provider'=>'kavenegar',
    'security'=>['emailAlerts'=>true,'monitorCredit'=>true,'creditWarning'=>100,'alertPercent'=>50],
    'verification'=>['siteHourly'=>2]],Settings::read()['revision'],true);
$providerCalls=0;$mails=0;$credit='42';
$creditMock=static function($pre,$args,$url)use(&$providerCalls,&$credit){
    ++$providerCalls;secCheck(str_ends_with($url,'/account/info.json'),'Monitor attempted SMS or unrelated endpoint');
    return ['response'=>['code'=>200],'body'=>wp_json_encode(['return'=>['status'=>200],'entries'=>['remaincredit'=>$credit]])];
};
$mailMock=static function($pre,$args)use(&$mails){++$mails;secCheck(!str_contains($args['message'],'fixture-provider'),'Alert leaked credential');return true;};
add_filter('pre_http_request',$creditMock,PHP_INT_MAX,3);
add_filter('pre_wp_mail',$mailMock,PHP_INT_MAX,2);
delete_option(Security::MONITOR_OPTION);delete_option(Security::MONITOR_OPTION.'_alerts');
$service=new Verification(Settings::policy());
$service->issue(bin2hex(random_bytes(16)),'09123456781','test_login',bin2hex(random_bytes(32)),'192.0.2.1',new SecurityFixtureSender(),security:Security::config());
secCheck(wp_next_scheduled('ach_wp_accounts_security_alert')!==false,'Crossing did not schedule warning');
Security::monitor();Security::monitor();
secCheck($providerCalls===2 && $mails===1 && Security::creditStatus()['value']==='42' && !Security::creditStatus()['stale'],'Credit monitoring or alert deduplication failed');
$credit='invalid';Security::monitor();
secCheck(Security::creditStatus()['value']===null && Security::creditStatus()['stale'] && $mails===1,'Failed credit treated as current or repeated warning');
$credit='0';Operations::connection();
secCheck(Security::creditStatus()['value']==='0','Zero balance not represented');
Settings::update(['providers'=>['kavenegar'=>['credentials'=>['api_key'=>'fixture-other']]]],Settings::read()['revision'],true);
secCheck(Security::creditStatus()['value']===null && Security::creditStatus()['stale'],'Changed account reused old credit');
remove_filter('pre_http_request',$creditMock,PHP_INT_MAX);
remove_filter('pre_wp_mail',$mailMock,PHP_INT_MAX);
wp_clear_scheduled_hook('ach_wp_accounts_security_alert');
delete_option(Security::MONITOR_OPTION);delete_option(Security::MONITOR_OPTION.'_alerts');
update_option(Settings::OPTION,$before,false);
secReset();
echo "PASS: opt-in provider credit, low-credit/quota email warning, deduplication, stale and changed-account evidence\n";
