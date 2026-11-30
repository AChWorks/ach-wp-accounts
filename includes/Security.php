<?php
namespace ACh\WPAccounts;

defined('ABSPATH') || exit;

/** Optional abuse controls; never an authentication credential or proof. */
final class Security
{
    public const MONITOR_OPTION='ach_wp_accounts_security_monitor';
    public static function defaults(): array
    {
        return [
            'mode'=>'adaptive','challengeProvider'=>'local','localWorkBits'=>12,'localHumanCheck'=>true,'honeypot'=>true,
            'browserHourly'=>4,'browserRecentSeconds'=>300,
            'pressurePercent'=>50,'minSample'=>20,'minVerifiedPercent'=>20,
            'siteKey'=>'','secret'=>'','emailAlerts'=>false,'alertPercent'=>80,
            'creditWarning'=>0,'monitorCredit'=>false,'trustedProxies'=>[],'manualVerification'=>false,
        ];
    }

    public static function config(): array
    {
        return array_replace(self::defaults(),Settings::current()['security']);
    }

    public static function configured(#[\SensitiveParameter] array $config): bool
    {
        return $config['siteKey']!=='' && $config['secret']!=='';
    }

    public static function publicConfig(#[\SensitiveParameter] array $config): array
    {
        $config=array_replace(self::defaults(),array_intersect_key($config,self::defaults()));
        $config['configured']=self::configured($config);
        unset($config['secret']);
        return $config;
    }

    public static function merge(#[\SensitiveParameter] array $old,#[\SensitiveParameter] mixed $patch,bool $writeCredentials): array
    {
        if (!is_array($patch) || array_diff(array_keys($patch),array_keys(self::defaults()))) {
            throw new SettingsError('security');
        }
        if (array_key_exists('secret',$patch) && (!$writeCredentials || !is_ssl())) {
            throw new SettingsError('security.secret','credential_write_forbidden');
        }
        $next=array_replace(self::defaults(),array_intersect_key($old,self::defaults()),$patch);
        if (!in_array($next['mode'],['off','adaptive','emergency'],true)) {
            throw new SettingsError('security.mode');
        }
        if (!in_array($next['challengeProvider'],['local','turnstile'],true)) {
            throw new SettingsError('security.challengeProvider');
        }
        foreach (['localWorkBits'=>[10,18],'browserHourly'=>[1,4294967295],'browserRecentSeconds'=>[1,3600],
            'pressurePercent'=>[1,100],'minSample'=>[1,4294967295],'minVerifiedPercent'=>[0,100],
            'alertPercent'=>[1,100],'creditWarning'=>[0,PHP_INT_MAX]] as $key=>[$min,$max]) {
            if (!is_int($next[$key]) || $next[$key]<$min || $next[$key]>$max) {
                throw new SettingsError('security.'.$key);
            }
        }
        foreach(['emailAlerts','monitorCredit','localHumanCheck','honeypot','manualVerification'] as $key){
            if(!is_bool($next[$key])){throw new SettingsError('security.'.$key);}
        }
        foreach (['siteKey','secret'] as $key) {
            if (!is_string($next[$key]) || !preg_match('/\A[A-Za-z0-9_-]{0,256}\z/D',$next[$key])) {
                throw new SettingsError('security.'.$key);
            }
        }
        $next['trustedProxies']=self::proxyList($next['trustedProxies']);
        if ($next['mode']!=='off' && $next['challengeProvider']==='turnstile' && !self::configured($next)) {
            throw new SettingsError('security.mode','challenge_unconfigured');
        }
        return $next;
    }

    private static function packedIp(string $address): string|false
    {
        $ip=inet_pton($address);
        if($ip!==false && strlen($ip)===16 && substr($ip,0,12)===str_repeat("\0",10)."\xff\xff"){
            return substr($ip,12);
        }
        return $ip;
    }

    private static function proxyList(mixed $list): array
    {
        if(!is_array($list) || !array_is_list($list)){throw new SettingsError('security.trustedProxies');}
        $normalized=[];
        foreach($list as $entry){
            if(!is_string($entry)){throw new SettingsError('security.trustedProxies');}
            $parts=explode('/',trim($entry));
            $ip=self::packedIp($parts[0]);
            $bits=$ip===false?0:strlen($ip)*8;
            $prefix=count($parts)===1?$bits:filter_var($parts[1],FILTER_VALIDATE_INT);
            // Trusting the entire Internet would make forwarded headers
            // client-controlled. Only explicit non-default proxy networks.
            if(count($parts)>2 || $ip===false || $prefix===false || $prefix<1 || $prefix>$bits){
                throw new SettingsError('security.trustedProxies');
            }
            $normalized[]=inet_ntop($ip).'/'.$prefix;
        }
        return array_values(array_unique($normalized));
    }

    private static function trusted(string $address,array $list): bool
    {
        $ip=self::packedIp($address);
        if($ip===false){return false;}
        foreach($list as $entry){
            [$range,$prefix]=explode('/',$entry);
            $network=self::packedIp($range);
            if($network===false || strlen($ip)!==strlen($network)){continue;}
            $bytes=intdiv((int)$prefix,8);$remaining=(int)$prefix%8;
            if(substr($ip,0,$bytes)!==substr($network,0,$bytes)){continue;}
            if(!$remaining || ((ord($ip[$bytes])^ord($network[$bytes])) & (255 << (8-$remaining)))===0){return true;}
        }
        return false;
    }

    /** The default is the web server's resolved peer. Only a configured
     * trusted peer can attest an appended/overwritten X-Forwarded-For chain. */
    public static function network(#[\SensitiveParameter] array $server,#[\SensitiveParameter] ?array $config=null): string
    {
        $peer=(string)($server['REMOTE_ADDR']??'');
        $list=self::proxyList(($config??self::config())['trustedProxies']??[]);
        if(!$list || !self::trusted($peer,$list)){return $peer;}
        $header=$server['HTTP_X_FORWARDED_FOR']??'';
        if(!is_string($header) || $header===''){return $peer;}
        $chain=array_map('trim',explode(',',$header));
        foreach($chain as $address){if(self::packedIp($address)===false){return $peer;}}
        foreach(array_reverse($chain) as $address){
            if(!self::trusted($address,$list)){return $address;}
        }
        return $peer;
    }

    /** Stateless local challenge: the work seed is bound to the exact
     * signed browser ticket and current work policy. It is not an OTP or
     * authentication proof. The issuance transaction owns single-use effects. */
    public static function challenge(#[\SensitiveParameter] array $config, string $id, #[\SensitiveParameter] string $flow): array
    {
        if ($config['challengeProvider']==='turnstile') {
            if (!self::configured($config)) { throw new VerificationError('challenge_unavailable'); }
            return ['state'=>'challenge_required','provider'=>'turnstile','sitekey'=>$config['siteKey'],'binding'=>$id];
        }
        $seed=hash_hmac('sha256',"ach-wpa-local-work\0$flow\0".$config['localWorkBits']."\0".(int)$config['localHumanCheck'],wp_salt('auth'));
        $challenge=['state'=>'challenge_required','provider'=>'local','seed'=>$seed,'bits'=>$config['localWorkBits']];
        if ($config['localHumanCheck']) {
            $challenge['question']=[2+hexdec($seed[0])%8,2+hexdec($seed[1])%8];
        }
        return $challenge;
    }

    public static function verifyLocal(#[\SensitiveParameter] array $config, #[\SensitiveParameter] string $token, string $id, #[\SensitiveParameter] string $flow): void
    {
        $challenge=self::challenge($config,$id,$flow);
        if (!preg_match('/\Alocal:([0-9]{1,16}):([0-9]{0,2})\z/D',$token,$parts)) {
            throw new VerificationError('challenge_invalid');
        }
        if (isset($challenge['question']) && $parts[2] !== (string)array_sum($challenge['question'])) {
            throw new VerificationError('challenge_invalid');
        }
        if (!isset($challenge['question']) && $parts[2]!=='') {
            throw new VerificationError('challenge_invalid');
        }
        $digest=hash('sha256',$challenge['seed'].':'.$parts[1],true);
        $bits=$challenge['bits'];
        $bytes=intdiv($bits,8);
        $remaining=$bits%8;
        if (substr($digest,0,$bytes)!==str_repeat("\0",$bytes) ||
            ($remaining && (ord($digest[$bytes]) >> (8-$remaining))!==0)) {
            throw new VerificationError('challenge_invalid');
        }
    }

    /** Siteverify validates both hostname and the exact signed flow ID.
     * No raw token, provider response, IP or secret is persisted. */
    public static function verifyChallenge(#[\SensitiveParameter] array $config,#[\SensitiveParameter] string $token,string $binding): void
    {
        if (!self::configured($config) || $token==='' || strlen($token)>2048) {
            throw new VerificationError('challenge_invalid');
        }
        try {
            $response=wp_remote_post('https://challenges.cloudflare.com/turnstile/v0/siteverify',[
                'timeout'=>8,'redirection'=>0,'sslverify'=>true,'limit_response_size'=>16384,
                'body'=>['secret'=>$config['secret'],'response'=>$token],
            ]);
        } catch (\Throwable $error) {
            throw new VerificationError('challenge_unavailable');
        }
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response)!==200) {
            throw new VerificationError('challenge_unavailable');
        }
        $data=json_decode(wp_remote_retrieve_body($response),true,16);
        if (!is_array($data) || !is_bool($data['success']??null)) {
            throw new VerificationError('challenge_unavailable');
        }
        $host=strtolower((string)wp_parse_url(home_url('/'),PHP_URL_HOST));
        if ($data['success']!==true || $host==='' ||
            !is_string($data['hostname']??null) || strtolower($data['hostname'])!==$host ||
            ($data['action']??null)!=='ach_otp' || ($data['cdata']??null)!==$binding) {
            throw new VerificationError('challenge_invalid');
        }
    }

    private static function providerFingerprint(#[\SensitiveParameter] array $settings,string $provider): string
    {
        // Configuration-bound evidence; never expose this fingerprint.
        return hash_hmac('sha256',serialize($settings['providers'][$provider]??[]),wp_salt('auth'));
    }

    /** Store an explicitly observed credit check (no SMS dispatch). */
    public static function recordCredit(#[\SensitiveParameter] array $settings,string $provider,SendResult $result,float $started): void
    {
        // A slow previous request must not replace a newer account snapshot.
        if($provider!==$settings['selected_provider']){return;}
        try {
            DatabaseLock::run('security-credit',static function()use($settings,$provider,$result,$started):void{
                wp_cache_delete(Settings::OPTION,'options');
                $current=Settings::current();
                $fingerprint=self::providerFingerprint($settings,$provider);
                if($current['selected_provider']!==$provider ||
                    !hash_equals($fingerprint,self::providerFingerprint($current,$provider))){return;}
                wp_cache_delete(self::MONITOR_OPTION,'options');
                $state=get_option(self::MONITOR_OPTION,[]);
                $state=is_array($state)?$state:[];
                if(($state['credit']['fingerprint']??null)===$fingerprint && ($state['credit']['started']??0)>$started){return;}
                $state['credit']=[
                    'provider'=>$provider,'fingerprint'=>$fingerprint,
                    'as_of'=>time(),'started'=>$started,'state'=>$result->state,'code'=>$result->code,'value'=>$result->credit,
                ];
                update_option(self::MONITOR_OPTION,$state,false);
            });
        } catch(\Throwable $ignored){}
    }

    private static function creditSnapshot(#[\SensitiveParameter] array $settings): array
    {
        $provider=$settings['selected_provider'];
        $state=get_option(self::MONITOR_OPTION,[]);
        $record=$state['credit']??[];
        $fresh=$provider!=='' && ($record['provider']??null)===$provider &&
            hash_equals(self::providerFingerprint($settings,$provider),(string)($record['fingerprint']??''));
        return [
            'provider'=>$provider,
            'as_of'=>$fresh?(int)$record['as_of']:0,
            'state'=>$fresh?(string)$record['state']:'unavailable',
            'code'=>$fresh?(string)$record['code']:'',
            'value'=>$fresh && $record['state']==='accepted'?$record['value']:null,
            'stale'=>!$fresh || $record['state']!=='accepted' || (int)$record['as_of']<time()-2*HOUR_IN_SECONDS,
        ];
    }

    public static function creditStatus(): array
    {
        Settings::requireOperator();
        return self::creditSnapshot(Settings::current());
    }

    /** Opt-in site-local periodic monitoring; no customer request waits for
     * provider credit or email, and no SMS is ever sent by this monitor. */
    public static function scheduleAlert(): void
    {
        try{
            if(!wp_next_scheduled('ach_wp_accounts_security_alert')){
                wp_schedule_single_event(time(),'ach_wp_accounts_security_alert');
            }
        }catch(\Throwable $ignored){}
    }

    public static function monitor(bool $pollCredit=true): void
    {
        if(!Lifecycle::ready()){return;}
        $settings=Settings::current();
        $config=array_replace(self::defaults(),$settings['security']);
        if(!$config['monitorCredit'] && !$config['emailAlerts']){return;}
        try {
            DatabaseLock::run('security-monitor',static function()use($settings,$config,$pollCredit):void{
                if($pollCredit && $config['monitorCredit'] && $settings['selected_provider']!==''){
                    $started=microtime(true);
                    try {
                        $sender=Settings::sender(null,$settings);
                        self::recordCredit($settings,$sender->id(),$sender->connection(),$started);
                    } catch(\Throwable $error) {
                        self::recordCredit($settings,$settings['selected_provider'],new SendResult('uncertain','credit_unavailable'),$started);
                    }
                }
                if(!$config['emailAlerts']){return;}
                $usage=(new Verification())->usageSnapshot();
                $policy=Settings::policy($settings);
                $alerts=[];
                foreach(['last_hour'=>['site_hour',$policy->siteHourly],
                    'last_24_hours'=>['site_day',$policy->siteDaily],
                    'last_30_days'=>['site_thirty_day',$policy->siteThirtyDay]] as $key=>[$reason,$limit]){
                    if($limit>0 && $usage[$key]!==null && $usage[$key]*100 >= $limit*$config['alertPercent']){
                        $alerts[$reason]=$usage[$key].' / '.$limit;
                    }
                }
                $credit=self::creditSnapshot($settings);
                if($config['creditWarning']>0 && !$credit['stale'] && $credit['value']!==null &&
                    (float)$credit['value']<=$config['creditWarning']){
                    $alerts['provider_credit']=$credit['provider'].': '.$credit['value'];
                }
                $email=get_option('admin_email');
                if(!is_email($email)){return;}
                // Use a separate durable option so a concurrent manual
                // credit check cannot overwrite notification state.
                $option=self::MONITOR_OPTION.'_alerts';
                wp_cache_delete($option,'options');
                $previous=get_option($option,[]);
                $previous=is_array($previous)?$previous:[];
                $now=time();
                $due=[];
                foreach($alerts as $reason=>$value){
                    if(($previous[$reason]??0)<=$now-DAY_IN_SECONDS){$due[$reason]=$value;}
                }
                // Unknown usage/credit must not re-arm a sent warning. A
                // repeat is bounded to one per condition per 24 hours.
                $next=$previous;
                foreach($due as $reason=>$value){$next[$reason]=$now;}
                if($next!==$previous){
                    // Claim before the external effect. An uncertain mail
                    // result must not create an unbounded notification flood.
                    update_option($option,$next,false);
                    if(get_option($option,[])!==$next){return;}
                }
                if(!$due){return;}
                $lines=[];
                foreach($due as $reason=>$value){$lines[]=$reason.': '.$value;}
                $sent=wp_mail($email,__('ACh WP Accounts security warning','ach-wp-accounts'),
                    home_url('/')."\n".implode("\n",$lines)."\n".
                    __('Review SMS usage and provider credit in Diagnostics.','ach-wp-accounts'));
                if(!$sent){Diagnostics::accountFailure('security_alert_failed','security_monitor');}
            });
        } catch(\Throwable $ignored){}
    }
}
