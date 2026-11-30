<?php
use ACh\WPAccounts\{MobileCodeDelivery,Schema,SendResult,Settings,Verification,VerificationError,VerificationPolicy};

$root=getenv('ACH_TEST_WP');
$dir=getenv('ACH_TEST_DIR');
if(!$root||!$dir||$root!==$dir.'/wordpress'||!is_file($root.'/wp-config.php')){
    throw new RuntimeException('Run through isolated fixture.');
}
require $root.'/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
if(DB_NAME!=='accounts_fixture'||DB_HOST!=='localhost:'.$dir.'/db.sock'||
    wp_get_environment_type()!=='local'||get_option('siteurl')!=='https://accounts.test'){
    throw new RuntimeException('Not an isolated fixture.');
}
if(!is_plugin_active('ach-wp-accounts/ach-wp-accounts.php')){
    $result=activate_plugin('ach-wp-accounts/ach-wp-accounts.php');
    if(is_wp_error($result)){throw new RuntimeException('Activation failed');}
}
function reconnectCheck(bool $ok,string $message):void
{
    if(!$ok){throw new RuntimeException($message);}
}
final class ReconnectSender implements MobileCodeDelivery
{
    public int $calls=0;
    public function id():string{return 'fixture';}
    public function send(string $mobile,string $code,string $purpose):SendResult
    {
        ++$this->calls;
        return new SendResult('accepted','fixture','923456');
    }
}

/** Kill only the WordPress connection in this disposable private DB.
 * The core query filter runs before mysqli_query; real wpdb reconnect/retry
 * behavior, not a mock or a synthetic storage error, is exercised.
 */
function interruptManual(callable $operation,string $stage,mysqli $observer):void
{
    global $wpdb;
    $connection=(int)$wpdb->get_var('SELECT CONNECTION_ID()');
    $challenges=Schema::table('challenges');
    $events=Schema::table('events');
    $inTransaction=false;$committing=false;$killed=false;
    $filter=static function(string $sql)use($observer,$connection,$stage,$challenges,$events,&$inTransaction,&$committing,&$killed):string{
        if($killed){return $sql;}
        if($sql==='START TRANSACTION'){$inTransaction=true;if($stage!=='start'){return $sql;}}
        if(!$inTransaction){return $sql;}
        $hit=match($stage){
            'start'=>$sql==='START TRANSACTION',
            'mutation'=>str_starts_with(str_replace(chr(96),'',$sql),'UPDATE '.$challenges.' '),
            'audit'=>str_starts_with($sql,'INSERT INTO '.$events.' '),
            'commit'=>$sql==='COMMIT',
            'after_commit'=>$committing,
        };
        if($sql==='COMMIT'){$committing=true;}
        if($hit){
            $observer->query('KILL CONNECTION '.$connection);
            $killed=true;
        }
        return $sql;
    };
    add_filter('query',$filter,PHP_INT_MAX);
    $returned=false;$error='';
    try{
        try{$operation();$returned=true;}
        catch(VerificationError $failure){$error=$failure->getMessage();}
    }finally{remove_filter('query',$filter,PHP_INT_MAX);}
    reconnectCheck($killed,'Failure injection did not reach '.$stage);
    reconnectCheck(!$returned&&in_array($error,['storage_unavailable','manual_unavailable'],true),'Interrupted operation returned a credential or unexpected error at '.$stage);
    // Inspect the live reconnected handle before a diagnostic SELECT could itself reconnect.
    reconnectCheck($wpdb->dbh instanceof mysqli&&mysqli_thread_id($wpdb->dbh)!==$connection,'WordPress did not reconnect at '.$stage);
}

global $wpdb;
$observer=new mysqli('localhost',DB_USER,DB_PASSWORD,DB_NAME,0,$dir.'/db.sock');
$original=Settings::current();
$settings=$original;
$settings['security']['manualVerification']=true;
$settings['security']['mode']='off';
update_option(Settings::OPTION,$settings,false);
$_SERVER['HTTPS']='on';
$admin=get_user_by('login','fixture_admin')->ID;
$service=new Verification(new VerificationPolicy(cooldown:1,siteHourly:300));
$challenges=Schema::table('challenges');$events=Schema::table('events');
$sender=new ReconnectSender();
$count=0;
$snapshot=static fn(string $id)=>$wpdb->get_row($wpdb->prepare("SELECT * FROM $challenges WHERE id=%s",$id),ARRAY_A);
$audit=static fn(string $id,string $code)=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $events WHERE request_id=%s AND event_code=%s",$id,$code));
$usage=static fn()=>array_intersect_key($service->usageSnapshot(),array_flip(['last_hour','last_24_hours','last_30_days']));
try{
    foreach(['audit','start','mutation','commit','after_commit'] as $stage){
        foreach(['issue','verify'] as $kind){
            wp_set_current_user(0);
            $id=bin2hex(random_bytes(16));$flow=bin2hex(random_bytes(32));
            $mobile='093523459'.str_pad((string)++$count,2,'0',STR_PAD_LEFT);
            $service->issue($id,$mobile,'login',$flow,'192.0.2.90',$sender);
            wp_set_current_user($admin);
            $version=$service->manualCandidates([$id])[$id]['version'];
            $issue=fn()=>$service->issueManual($id,$mobile,$version,true);
            $operation=$issue;
            if($kind==='verify'){
                $code=$issue()['code'];
                wp_set_current_user(0);
                $operation=fn()=>$service->verify($id,'login',$flow,$code);
            }
            $before=$snapshot($id);$beforeUsage=$usage();$beforeCalls=$sender->calls;
            $event=$kind==='issue'?'manual_code_issued':'manual_code_verified';
            reconnectCheck($audit($id,$event)===0,'Unexpected previous audit');
            interruptManual($operation,$stage,$observer);
            $after=$snapshot($id);$audits=$audit($id,$event);
            reconnectCheck($sender->calls===$beforeCalls&&$usage()===$beforeUsage,'Interrupted manual operation changed SMS accounting');
            if($stage!=='after_commit'){
                reconnectCheck($after===$before&&$audits===0,
                    'Interrupted '.$kind.'/'.$stage.' left a credential transition or false audit (audit count '.$audits.')');
                // The same form/code remains usable when the transaction rolled back.
                $result=$operation();
                reconnectCheck($audit($id,$event)===1,'Recovery did not record exactly one audit');
                if($kind==='verify'){
                    reconnectCheck($service->consume($id,'login',$flow,$result)==='+98'.substr($mobile,1),'Recovered proof unusable');
                }
            }else{
                // COMMIT succeeded, but the original connection was lost
                // before the final confirmation. Neither secret is returned.
                reconnectCheck($audits===1&&$after!==$before,'Uncertain commit was not atomic');
                if($kind==='issue'){
                    reconnectCheck($after['manual_revision']!==$before['manual_revision']&&
                        $after['code_hash']!==$before['code_hash']&&$after['expires_at']===$before['expires_at']&&
                        $after['attempts']===$before['attempts'],'Committed rotation changed policy');
                    try{$operation();throw new RuntimeException('Old form replayed after uncertain commit');}
                    catch(VerificationError $error){reconnectCheck($error->getMessage()==='manual_unavailable','Unexpected stale form error');}
                    $fresh=$service->manualCandidates([$id])[$id]['version'];
                    $freshCode=$service->issueManual($id,$mobile,$fresh,true)['code'];
                    wp_set_current_user(0);
                    $proof=$service->verify($id,'login',$flow,$freshCode);
                    reconnectCheck($service->consume($id,'login',$flow,$proof)==='+98'.substr($mobile,1),'Explicit reissue after uncertain commit failed');
                }else{
                    reconnectCheck((int)$after['verified_at']>0&&$after['code_hash']===''&&
                        (int)$after['consumed_at']===0&&$after['proof_hash']!=='','Committed verification is inconsistent');
                    try{$operation();throw new RuntimeException('Old code replayed after uncertain commit');}
                    catch(VerificationError $error){reconnectCheck($error->getMessage()==='invalid_proof','Unexpected verification replay error');}
                }
            }
            echo 'PASS: real wpdb disconnect '.$kind.'/'.$stage.', atomic audit and credential state, no returned credential, no extra SMS'.PHP_EOL;
        }
    }
}finally{
    wp_set_current_user(0);
    update_option(Settings::OPTION,$original,false);
    $observer->close();
}
