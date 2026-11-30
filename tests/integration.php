<?php
use ACh\WPAccounts\Mobile;
use ACh\WPAccounts\{AccountFlow,Lifecycle,Security,Settings};
use ACh\WPAccounts\Schema;
use ACh\WPAccounts\MobileCodeDelivery;
use ACh\WPAccounts\SendResult;
use ACh\WPAccounts\Verification;
use ACh\WPAccounts\VerificationError;
use ACh\WPAccounts\VerificationPolicy;

$root = getenv('ACH_TEST_WP');
$dir = getenv('ACH_TEST_DIR');
if (!$root || !$dir) {
    throw new RuntimeException('Run through scripts/test-integration.sh.');
}
require $root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
if (get_option('siteurl') !== 'https://accounts.test' || wp_get_environment_type() !== 'local' || DB_NAME !== 'accounts_fixture') {
    throw new RuntimeException('Not an isolated test fixture.');
}
if (!is_plugin_active('ach-wp-accounts/ach-wp-accounts.php')) {
    $result = activate_plugin('ach-wp-accounts/ach-wp-accounts.php');
    if (is_wp_error($result)) {
        throw new RuntimeException($result->get_error_message());
    }
}
require_once WP_PLUGIN_DIR . '/ach-wp-accounts/ach-wp-accounts.php';
require_once __DIR__.'/local-challenge-fixture.php';

final class FixtureSender implements MobileCodeDelivery
{
    public function __construct(private string $file, private string $state = 'accepted') {}
    public function id(): string { return 'fixture'; }
    public function send(string $mobile, string $code, string $purpose): SendResult
    {
        file_put_contents($this->file, "$mobile $code $purpose\n", FILE_APPEND | LOCK_EX);
        usleep(150000); // Overlap real independent database connections.
        if ($this->state === 'exception') {
            throw new RuntimeException('Synthetic secret must not be persisted.');
        }
        return new SendResult($this->state, 'fixture_status', '123');
    }
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function denied(callable $action, string $expected): void
{
    try {
        $action();
    } catch (VerificationError $error) {
        check($error->getMessage() === $expected, 'Unexpected error: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Expected rejection: ' . $expected);
}

function requestId(): string { return bin2hex(random_bytes(16)); }
function flowId(): string { return bin2hex(random_bytes(32)); }

function codeFrom(string $file): string
{
    $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    check(count($lines) === 1, 'Expected exactly one fixture send');
    return explode(' ', $lines[0])[1];
}

function resetFixture(): void
{
    global $wpdb;
    foreach (['challenges', 'limits'] as $name) {
        check($wpdb->query('TRUNCATE TABLE ' . Schema::table($name)) !== false, 'Fixture reset failed');
    }
}

/** Spawn separate PHP/WP processes, coordinate start after DB connections are ready. */
function race(array $jobs): array
{
    global $dir;
    $barrier = $dir . '/race-' . requestId();
    mkdir($barrier, 0700);
    $children = [];
    try {
        foreach ($jobs as $i => $job) {
            $command = [PHP_BINARY, __FILE__, 'worker', $barrier, (string) $i, json_encode($job, JSON_THROW_ON_ERROR)];
            $proc = proc_open($command, [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
            check(is_resource($proc), 'Cannot spawn integration worker');
            fclose($pipes[0]);
            $children[] = [$proc, $pipes];
        }
        $deadline = microtime(true) + 20;
        while (count(glob($barrier . '/ready-*')) !== count($jobs)) {
            check(microtime(true) < $deadline, 'Workers did not reach barrier');
            usleep(20000);
        }
        touch($barrier . '/go');
        $results = [];
        foreach ($children as $i => [$proc, $pipes]) {
            stream_set_timeout($pipes[1], 25);
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($proc);
            unset($children[$i]);
            check($exit === 0, "Worker failed: $err $out");
            $results[] = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        }
        return $results;
    } finally {
        foreach ($children as [$proc, $pipes]) {
            proc_terminate($proc);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        }
    }
}

/** Flush only the runner's disposable external cache, never a shared cache.
 * Observe presence before and absence in a fresh PHP process afterwards. */
function fixtureCacheSnapshot(bool $evict):array
{
    global $dir,$wp_object_cache;
    check(defined('WP_REDIS_PATH') && WP_REDIS_PATH===$dir.'/cache.sock' &&
        wp_using_ext_object_cache() && $wp_object_cache->redis_status(),'Not the connected disposable Redis fixture');
    $probe=wp_cache_get('eviction-probe','ach-wpa-fixture',false,$found);
    $snapshot=['found'=>$found,'probe'=>$probe,'schema'=>(int)get_option(Lifecycle::VERSION_OPTION),
        'ready'=>Lifecycle::ready(),'legacy_until'=>Lifecycle::legacyLimitsUntil(),
        'revision'=>Settings::current()['revision'],'policy'=>Settings::current()['verification'],
        'mode'=>Security::config()['mode']];
    if($evict){check($found && wp_cache_flush(),'Persistent fixture cache was not flushed');}
    return $snapshot;
}
function evictFixtureCache():void
{
    if(!wp_using_ext_object_cache()){return;}
    $marker=requestId();
    check(wp_cache_set('eviction-probe',$marker,'ach-wpa-fixture',60),'Cache probe could not be warmed');
    $before=race([['action'=>'cache_evict']])[0]['value'];
    check($before['found'] && $before['probe']===$marker,'Fresh process did not see warmed Redis probe');
    $after=race([['action'=>'cache_snapshot']])[0]['value'];
    check(!$after['found'],'Persistent cache probe survived eviction');
    unset($before['found'],$before['probe'],$after['found'],$after['probe']);
    check($before===$after && $after['ready'],'Saved policy or installed schema changed after eviction');
}

if (($argv[1] ?? '') === 'worker') {
    $job = json_decode($argv[4], true, 512, JSON_THROW_ON_ERROR);
    $service = new Verification(!empty($job['saved_policy'])?Settings::policy():new VerificationPolicy(...($job['policy'] ?? [])));
    touch($argv[2] . '/ready-' . $argv[3]);
    $deadline = microtime(true) + 20;
    while (!is_file($argv[2] . '/go')) {
        check(microtime(true) < $deadline, 'Worker start timeout');
        usleep(10000);
    }
    try {
        $value = match ($job['action']) {
            'issue' => $service->issue($job['id'], $job['mobile'], $job['purpose'], $job['flow'], $job['network'], new FixtureSender($job['file'])),
            'manual_issue' => (function()use($service,$job){
                wp_set_current_user($job['actor']);$_SERVER['HTTPS']='on';
                return $service->issueManual($job['id'],$job['mobile'],$job['version'],true);
            })(),
            'account_issue' => (new AccountFlow($service))->issue(
                $job['browser'],$job['ticket'],$job['network'],new FixtureSender($job['file'],$job['state']??'accepted'),$job['token']??''),
            'cache_snapshot' => fixtureCacheSnapshot(false),
            'cache_evict' => fixtureCacheSnapshot(true),
            'verify' => $service->verify($job['id'], $job['purpose'], $job['flow'], $job['code']),
            'consume' => $service->consume($job['id'], $job['purpose'], $job['flow'], $job['proof']),
            'identity' => $GLOBALS['wpdb']->query($GLOBALS['wpdb']->prepare(
                'INSERT IGNORE INTO ' . Schema::table('identities') . ' (user_id,mobile,revision,verified_at) VALUES (%d,%s,%s,%d)',
                $job['user'], $job['mobile'], requestId(), time()
            )),
        };
        echo json_encode(['ok' => true, 'value' => $value], JSON_THROW_ON_ERROR);
    } catch (VerificationError $error) {
        echo json_encode(['ok' => false, 'error' => $error->getMessage()], JSON_THROW_ON_ERROR);
    }
    exit;
}

check(get_bloginfo('version') === getenv('ACH_TEST_WP_VERSION'), 'Unexpected WordPress version');
check((int) get_option('ach_wp_accounts_schema_version') === Schema::VERSION, 'Schema activation failed');
check(wp_next_scheduled('ach_wp_accounts_cleanup') !== false, 'Cleanup not scheduled');

foreach (['09123456789', '+989123456789', '00989123456789', '۹۱۲۳۴۵۶۷۸۹', '٠٩١٢٣٤٥٦٧٨٩', '+98 (912) 345-6789'] as $mobile) {
    check(Mobile::normalize($mobile) === '+989123456789', 'Normalization mismatch');
}
foreach (['1234567890', '+199123456789', '0912abc3456789', '091234567890', '0912.3456789', ''] as $mobile) {
    try {
        Mobile::normalize($mobile);
        throw new RuntimeException('Invalid number accepted');
    } catch (InvalidArgumentException $expected) {}
}

$service = new Verification();
$id = requestId();
$flow = flowId();
$file = "$dir/same-request";
$job = ['action'=>'issue','id'=>$id,'mobile'=>'09123456789','purpose'=>'login','flow'=>$flow,'network'=>'192.0.2.1','file'=>$file];
$results = race(array_fill(0, 8, $job));
check(count(array_filter($results, static fn ($r) => $r['ok'])) === 8, 'Exact replay failed');
$code = codeFrom($file);
check($service->issue($id, '09123456789', 'login', $flow, '192.0.2.1', new FixtureSender($file))['state'] === 'accepted', 'Replay did not adopt final status');
denied(fn () => $service->issue($id, '09123456780', 'login', $flow, '192.0.2.1', new FixtureSender($file)), 'request_conflict');
denied(fn () => $service->verify($id, 'link', $flow, $code), 'invalid_proof');
denied(fn () => $service->verify($id, 'login', flowId(), $code), 'invalid_proof');

$challengeTable = Schema::table('challenges');
$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $challengeTable WHERE id=%s", $id));
check(strlen($row->code_hash) === 64 && $row->code_hash !== $code, 'Code stored unsafely');
check($row->flow_hash !== $flow && $row->attempts == 0, 'Wrong-flow attempts altered state');
$verify = array_merge($job, ['action'=>'verify','code'=>$code]);
$results = race(array_fill(0, 8, $verify));
$success = array_values(array_filter($results, static fn ($r) => $r['ok']));
check(count($success) === 1, 'OTP did not verify exactly once');
$proof = $success[0]['value'];
$row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $challengeTable WHERE id=%s", $id));
check($row->code_hash === '' && $row->proof_hash !== $proof && strlen($row->proof_hash) === 64, 'Proof storage invalid');
denied(fn () => $service->consume($id, 'link', $flow, $proof), 'invalid_proof');
denied(fn () => $service->consume($id, 'login', flowId(), $proof), 'invalid_proof');
$results = race(array_fill(0, 8, array_merge($job, ['action'=>'consume','proof'=>$proof])));
$success = array_values(array_filter($results, static fn ($r) => $r['ok']));
check(count($success) === 1 && $success[0]['value'] === '+989123456789', 'Proof did not consume exactly once');
echo "PASS: concurrent exact request, OTP verification and proof consumption\n";

resetFixture();
$file = "$dir/cooldown";
$jobs = [];
for ($i=0; $i<8; ++$i) {
    $jobs[] = array_merge($job, ['id'=>requestId(),'file'=>$file,'flow'=>flowId()]);
}
$results = race($jobs);
$success = array_filter($results, static fn ($r) => $r['ok']);
check(count($success) === 1, 'Concurrent cooldown bypass');
codeFrom($file);
foreach ($results as $result) {
    check($result['ok'] || $result['error'] === 'rate_limited', 'Unexpected cooldown race outcome');
}
echo "PASS: concurrent distinct request cooldown\n";

resetFixture();
$file = "$dir/budget";
$jobs = [];
for ($i=0; $i<8; ++$i) {
    $jobs[] = array_merge($job, ['id'=>requestId(),'mobile'=>'0912345678'.$i,'network'=>'192.0.2.'.($i+1),'file'=>$file,'policy'=>['siteHourly'=>2]]);
}
$results = race($jobs);
check(count(array_filter($results, static fn ($r) => $r['ok'])) === 2, 'Concurrent site budget bypass');
check(count(file($file)) === 2, 'Site budget send count mismatch');
echo "PASS: concurrent site quota\n";

// Two-stage AccountFlow uses real local work verification and independent PHP
// connections. An uncertain provider result must not cause a duplicate send.
// Reserve distinct tickets before the quota is exhausted; then race them.
resetFixture();
$oldSettings=Settings::current();
$admin=get_user_by('login','fixture_admin');
wp_set_current_user($admin->ID);
update_option(Settings::OPTION,Settings::defaults(),false);
Settings::update(['verification'=>['siteHourly'=>2,'siteDaily'=>2,'siteThirtyDay'=>2],
    'security'=>['mode'=>'emergency','challengeProvider'=>'local','localWorkBits'=>10]],
    Settings::read()['revision']);
wp_set_current_user(0);
$challengeService=new Verification(Settings::policy());
$challengeFlow=new AccountFlow($challengeService);
$jobs=[];
$file="$dir/challenged-race";
for($i=0;$i<4;$i++){
    $browser=flowId();
    $ticket=$challengeFlow->start($browser,'0912345678'.$i,'login','wp');
    $network='192.0.2.'.($i+1);
    $result=$challengeFlow->issue($browser,$ticket,$network,new FixtureSender($file));
    check($result['state']==='challenge_required'&&!file_exists($file),'Premature challenged send');
    $jobs[]=['action'=>'account_issue','saved_policy'=>true,'browser'=>$browser,'ticket'=>$ticket,
        'network'=>$network,'token'=>fixtureLocalProof($result),'file'=>$file];
}
$first=array_replace($jobs[0],['state'=>'uncertain']);
$results=race(array_fill(0,4,$first));
$outcomes=array_map(static fn($r)=>$r['ok']?$r['value']['state']:$r['error'],$results);
$sent=is_file($file)?count(file($file)):0;
if($outcomes!==array_fill(0,4,'uncertain') || $sent!==1){
    // Fixture-only diagnostic: inspect whether InnoDB detected a deadlock,
    // but do not dump SQL statements, request tokens or row contents.
    $engine=$wpdb->get_row('SHOW ENGINE INNODB STATUS');
    $deadlock=str_contains((string)($engine->Status??''),'LATEST DETECTED DEADLOCK');
    echo 'Challenge race outcomes: '.json_encode($outcomes).'; dispatches='.$sent.'; InnoDB deadlock='.($deadlock?'yes':'no').PHP_EOL;
}
check($outcomes===array_fill(0,4,'uncertain') && $sent===1,'Concurrent challenged replay duplicated or lost uncertain dispatch');
$usage=$challengeService->usageSnapshot();
foreach(['last_hour','last_24_hours','last_30_days'] as $window){
    check($usage[$window]===1,'Initial challenged reservation missing from '.$window);
}
evictFixtureCache();
$replay=array_replace($first,['token'=>'']);
$results=race(array_fill(0,2,$replay));
check(count(array_filter($results,static fn($r)=>$r['ok']&&$r['value']['state']==='uncertain'))===2 &&
    count(file($file))===1,'Challenged replay changed after cache eviction');
$results=race(array_slice($jobs,1));
check(count(array_filter($results,static fn($r)=>$r['ok']&&$r['value']['state']==='accepted'))===1 &&
    count(array_filter($results,static fn($r)=>!$r['ok']&&$r['error']==='rate_limited'))===2 &&
    count(file($file))===2,'Concurrent challenged requests bypassed durable remaining quota');
evictFixtureCache();
$usage=$challengeService->usageSnapshot();
foreach(['last_hour','last_24_hours','last_30_days'] as $window){
    check($usage[$window]===2,'Durable reservation count changed in '.$window);
}
$newBrowser=flowId();
$newTicket=$challengeFlow->start($newBrowser,'09123456789','login','wp');
$result=race([['action'=>'account_issue','saved_policy'=>true,'browser'=>$newBrowser,
    'ticket'=>$newTicket,'network'=>'192.0.2.9','file'=>$file]])[0];
check(!$result['ok']&&$result['error']==='rate_limited'&&count(file($file))===2,'Exhausted allowance reset');
update_option(Settings::OPTION,$oldSettings,false);
echo "PASS: concurrent two-stage challenged replay, uncertain dispatch and competing budgets\n";
if(wp_using_ext_object_cache()){echo "PASS: real Redis eviction, cross-process saved policy, challenged replay and durable spend\n";}

// Manual code rotation and redemption across independent WP processes.
resetFixture();
$oldSettings=Settings::current();
wp_set_current_user($admin->ID);$_SERVER['HTTPS']='on';
Settings::update(['security'=>['mode'=>'off','manualVerification'=>true]],Settings::read()['revision']);
$manualService=new Verification(Settings::policy());
wp_set_current_user(0);
$manualId=requestId();$manualFlow=flowId();$manualMobile='09352345781';
$file="$dir/manual-race";
$manualService->issue($manualId,$manualMobile,'login',$manualFlow,'192.0.2.1',new FixtureSender($file,'uncertain'));
wp_set_current_user($admin->ID);
$version=$manualService->manualCandidates([$manualId])[$manualId]['version'];
$manualJob=['action'=>'manual_issue','saved_policy'=>true,'actor'=>$admin->ID,'id'=>$manualId,'mobile'=>$manualMobile,'version'=>$version];
$results=race(array_fill(0,4,$manualJob));
$winners=array_values(array_filter($results,static fn($r)=>$r['ok']));
check(count($winners)===1&&count(array_filter($results,static fn($r)=>!$r['ok']&&$r['error']==='manual_unavailable'))===3,
    'Concurrent manual rotation did not have one winner');
$manualCode=$winners[0]['value']['code'];
evictFixtureCache();
$stale=race([$manualJob])[0];
check(!$stale['ok']&&$stale['error']==='manual_unavailable','Stale manual form replayed after cache eviction');
$verifyJob=['action'=>'verify','saved_policy'=>true,'id'=>$manualId,'purpose'=>'login','flow'=>$manualFlow,'code'=>$manualCode];
$results=race(array_fill(0,4,$verifyJob));
$winners=array_values(array_filter($results,static fn($r)=>$r['ok']));
check(count($winners)===1&&count(array_filter($results,static fn($r)=>!$r['ok']&&$r['error']==='invalid_proof'))===3,
    'Concurrent manual redemption did not produce one proof');
$proof=$winners[0]['value'];
check($manualService->consume($manualId,'login',$manualFlow,$proof)==='+989352345781','Manual proof failed');
$events=Schema::table('events');
check((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $events WHERE request_id=%s AND event_code='manual_code_issued'",$manualId))===1 &&
    (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM $events WHERE request_id=%s AND event_code='manual_code_verified'",$manualId))===1 &&
    count(file($file))===1&&$manualService->usageSnapshot()['last_hour']===1,'Manual audit or SMS accounting duplicated');
update_option(Settings::OPTION,$oldSettings,false);
wp_set_current_user(0);
echo "PASS: concurrent manual rotation, replay after eviction, single proof and audit, no extra SMS\n";

// The rolling budget remains authoritative independent of challenge history
// and the UTC clock-hour boundary. Move only fixture ledger timestamps.
resetFixture();
$file = "$dir/rolling-site";
$rolling = new Verification(new VerificationPolicy(siteHourly:2,siteDaily:10));
$limits = Schema::table('limits');
$siteScope = hash('sha256','ach-wpa:rolling-site');
$rolling->issue(requestId(),'09123456781','login',flowId(),'192.0.2.1',new FixtureSender($file));
$rolling->issue(requestId(),'09123456782','login',flowId(),'192.0.2.2',new FixtureSender($file));
$wpdb->query("DELETE FROM $challengeTable");
$wpdb->query($wpdb->prepare("UPDATE $limits SET occurred_at=%d,bucket_key=SHA2(CONCAT(bucket_key,'aged'),256) WHERE scope_key=%s",time()-1800,$siteScope));
denied(fn()=> $rolling->issue(requestId(),'09123456783','login',flowId(),'192.0.2.3',new FixtureSender($file)),'rate_limited');
check(count(file($file))===2,'Rolling site budget ignored erased challenges or earlier reservations');
$wpdb->query($wpdb->prepare("UPDATE $limits SET occurred_at=%d WHERE scope_key=%s",time()-3601,$siteScope));
$rolling->issue(requestId(),'09123456783','login',flowId(),'192.0.2.3',new FixtureSender($file));
check(count(file($file))===3,'Expired rolling hour did not recover');
echo "PASS: rolling hour survives challenge deletion and recovers after expiry\n";

resetFixture();
$file = "$dir/rolling-month";
$monthPolicy = new Verification(new VerificationPolicy(siteThirtyDay:2));
$monthPolicy->issue(requestId(),'09123456781','login',flowId(),'192.0.2.1',new FixtureSender($file,'uncertain'));
$monthPolicy->issue(requestId(),'09123456782','login',flowId(),'192.0.2.2',new FixtureSender($file,'failed'));
$wpdb->query("DELETE FROM $challengeTable");
$wpdb->query($wpdb->prepare("UPDATE $limits SET occurred_at=%d,bucket_key=SHA2(CONCAT(bucket_key,'aged'),256) WHERE scope_key=%s",time()-172800,$siteScope));
denied(fn()=> $monthPolicy->issue(requestId(),'09123456783','login',flowId(),'192.0.2.3',new FixtureSender($file)),'rate_limited');
check(count(file($file))===2,'Long-period budget ignored attempted dispatches');
if(wp_using_ext_object_cache()){
    evictFixtureCache();
    $result=race([array_replace($job,['id'=>requestId(),'mobile'=>'09123456783','network'=>'192.0.2.3',
        'file'=>$file,'policy'=>['siteThirtyDay'=>2]])])[0];
    check(!$result['ok']&&$result['error']==='rate_limited'&&count(file($file))===2,'Redis eviction reset monthly allowance');
}
$wpdb->query($wpdb->prepare("UPDATE $limits SET occurred_at=%d WHERE scope_key=%s",time()-30*86400-1,$siteScope));
$monthPolicy->issue(requestId(),'09123456783','login',flowId(),'192.0.2.3',new FixtureSender($file));
check(count(file($file))===3,'Long-period allowance did not recover');
echo "PASS: 30-day allowance counts uncertainty/failure and recovers\n";

resetFixture();
$file = "$dir/rolling-day";
$dailyPolicy = new Verification(new VerificationPolicy(siteDaily:1));
$dailyPolicy->issue(requestId(),'09123456781','login',flowId(),'192.0.2.1',new FixtureSender($file));
$wpdb->query($wpdb->prepare("UPDATE $limits SET occurred_at=%d,bucket_key=SHA2(CONCAT(bucket_key,'aged'),256) WHERE scope_key=%s",time()-7200,$siteScope));
denied(fn()=> $dailyPolicy->issue(requestId(),'09123456782','login',flowId(),'192.0.2.2',new FixtureSender($file)),'rate_limited');
if(wp_using_ext_object_cache()){
    evictFixtureCache();
    $result=race([array_replace($job,['id'=>requestId(),'mobile'=>'09123456782','network'=>'192.0.2.2',
        'file'=>$file,'policy'=>['siteDaily'=>1]])])[0];
    check(!$result['ok']&&$result['error']==='rate_limited'&&count(file($file))===1,'Redis eviction reset daily allowance');
}
$wpdb->query($wpdb->prepare("UPDATE $limits SET occurred_at=%d WHERE scope_key=%s",time()-86401,$siteScope));
$dailyPolicy->issue(requestId(),'09123456782','login',flowId(),'192.0.2.2',new FixtureSender($file));
check(count(file($file))===2,'Daily rolling budget boundary failed');
echo "PASS: rolling 24-hour budget independent of hourly allowance\n";

resetFixture();
$file = "$dir/rolling-site-key";
(new Verification())->issue(requestId(),'09123456781','login',flowId(),'192.0.2.1',new FixtureSender($file));
// Previously unconfigured longer allowance still sees recorded site
// dispatches, including across auth salt rotation.
$rotate = static fn($salt,$scheme)=>$scheme==='auth' ? 'isolated-fixture-rotation-'.$salt : $salt;
add_filter('salt',$rotate,10,2);
try {
    denied(fn()=> (new Verification(new VerificationPolicy(siteThirtyDay:1)))->issue(
        requestId(),'09123456782','login',flowId(),'192.0.2.2',new FixtureSender($file)),'rate_limited');
} finally {
    remove_filter('salt',$rotate,10);
}
check(count(file($file))===1,'Late allowance activation or auth salt rotation reset site budget');
echo "PASS: aggregate spend survives enabling allowance and auth salt rotation\n";

resetFixture();
$file = "$dir/rolling-network";
$networkPolicy = new Verification(new VerificationPolicy(networkHourly:1));
$networkPolicy->issue(requestId(),'09123456781','login',flowId(),'2001:db8::1',new FixtureSender($file));
denied(fn()=> $networkPolicy->issue(requestId(),'09123456782','login',flowId(),'2001:db8::2',new FixtureSender($file)),'rate_limited');
$networkPolicy->issue(requestId(),'09123456782','login',flowId(),'2001:db8:0:1::1',new FixtureSender($file));
check(count(file($file))===2,'IPv6 network accounting incorrect');
echo "PASS: rolling IPv6 network quota\n";

// Simulate an actual v1 limits table in the disposable database. Existing
// counters must survive the additive schema migration and still bound sends.
resetFixture();
$file = "$dir/legacy-budget";
$wpdb->query("ALTER TABLE $limits DROP INDEX scope_created, DROP COLUMN scope_key, DROP COLUMN occurred_at");
$legacyKey = hash_hmac('sha256',"site-day\0".(string)(intdiv(time(),86400)*86400),wp_salt('auth'));
$wpdb->insert($limits,['bucket_key'=>$legacyKey,'hits'=>2,'retire_at'=>(intdiv(time(),86400)+1)*86400]);
update_option(\ACh\WPAccounts\Lifecycle::VERSION_OPTION,1,false);
\ACh\WPAccounts\Lifecycle::install();
check(\ACh\WPAccounts\Lifecycle::ready() && \ACh\WPAccounts\Lifecycle::legacyLimitsUntil()>time(),'Quota migration not ready');
check((int)$wpdb->get_var($wpdb->prepare("SELECT hits FROM $limits WHERE bucket_key=%s",$legacyKey))===2,'Legacy spend lost on upgrade');
$legacyPolicy = new Verification(new VerificationPolicy(siteDaily:2));
denied(fn()=> $legacyPolicy->issue(requestId(),'09123456783','login',flowId(),'192.0.2.3',new FixtureSender($file)),'rate_limited');
check(!file_exists($file),'Legacy cap reset during upgrade');
if(wp_using_ext_object_cache()){
    evictFixtureCache();
    $result=race([array_replace($job,['id'=>requestId(),'mobile'=>'09123456783','network'=>'192.0.2.3',
        'file'=>$file,'policy'=>['siteDaily'=>2]])])[0];
    check(!$result['ok']&&$result['error']==='rate_limited'&&!file_exists($file),'Redis eviction reset legacy transition allowance');
    echo "PASS: daily/monthly allowances and v1 upgrade transition survive real Redis eviction\n";
}
delete_option('ach_wp_accounts_legacy_limits_until');
echo "PASS: v1 quota migration preserves existing fixed-window spend\n";

resetFixture();
$id = requestId();
$file = "$dir/attempts";
$service->issue($id, '09123456789', 'login', $flow, '192.0.2.1', new FixtureSender($file));
$code = codeFrom($file);
$bad = $code === '000000' ? '000001' : '000000';
$results = race(array_fill(0, 10, array_merge($verify, ['id'=>$id,'code'=>$bad])));
check(count(array_filter($results, static fn ($r) => $r['ok'])) === 0, 'Invalid OTP verified');
check((int) $wpdb->get_var($wpdb->prepare("SELECT attempts FROM $challengeTable WHERE id=%s", $id)) === 5, 'Concurrent attempt limit bypass');
denied(fn () => $service->verify($id, 'login', $flow, $code), 'invalid_proof');
echo "PASS: concurrent wrong-code attempt limit\n";

// The verification budget is shared across different challenges for one
// mobile, not reset by a successful new SMS issuance.
resetFixture();
$bounded = new Verification(new VerificationPolicy(cooldown: 1, verifyHourly: 2));
$first = requestId();
$file = "$dir/aggregate-first";
$bounded->issue($first, '09123456789', 'login', $flow, '192.0.2.1', new FixtureSender($file));
$actual = codeFrom($file);
$wrong = $actual === '000000' ? '000001' : '000000';
denied(fn()=> $bounded->verify($first,'login',$flow,$wrong),'invalid_proof');
$cooldownKey = hash_hmac('sha256', "cooldown\0+989123456789", wp_salt('auth'));
$wpdb->update(Schema::table('limits'), ['next_at'=>time()-1], ['bucket_key'=>$cooldownKey]);
$second = requestId();
$file = "$dir/aggregate-second";
$bounded->issue($second,'09123456789','login',$flow,'192.0.2.1',new FixtureSender($file));
$actual = codeFrom($file);
$wrong = $actual === '000000' ? '000001' : '000000';
denied(fn()=> $bounded->verify($second,'login',$flow,$wrong),'invalid_proof');
denied(fn()=> $bounded->verify($second,'login',$flow,$actual),'rate_limited');
echo "PASS: verification budget across renewed challenges\n";


foreach (['failed','uncertain','exception'] as $state) {
    resetFixture();
    $id = requestId();
    $file = "$dir/$state";
    $out = $service->issue($id, '09123456789', 'login', $flow, '192.0.2.1', new FixtureSender($file, $state));
    check($out['state'] === ($state === 'exception' ? 'uncertain' : $state), 'Send outcome classification');
    $service->issue($id, '09123456789', 'login', $flow, '192.0.2.1', new FixtureSender($file));
    $code = codeFrom($file);
    if ($state === 'failed') {
        denied(fn () => $service->verify($id, 'login', $flow, $code), 'invalid_proof');
    } else {
        $proof = $service->verify($id, 'login', $flow, $code);
        check($service->consume($id, 'login', $flow, $proof) === '+989123456789', 'Uncertain delivery proof failed');
    }
    $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM $challengeTable WHERE id=%s", $id));
    check(!str_contains(json_encode($row), 'Synthetic secret'), 'Exception leaked');
}
echo "PASS: definite failure, uncertain outcome, no blind resend\n";

resetFixture();
$id = requestId();
$file = "$dir/expired-otp";
$service->issue($id, '09123456789', 'login', $flow, '192.0.2.1', new FixtureSender($file));
$wpdb->query($wpdb->prepare("UPDATE $challengeTable SET expires_at=%d WHERE id=%s", time()-1, $id));
denied(fn () => $service->verify($id, 'login', $flow, codeFrom($file)), 'invalid_proof');
resetFixture();
$id = requestId();
$file = "$dir/expired-proof";
$service->issue($id, '09123456789', 'login', $flow, '192.0.2.1', new FixtureSender($file));
$proof = $service->verify($id, 'login', $flow, codeFrom($file));
$wpdb->query($wpdb->prepare("UPDATE $challengeTable SET proof_expires_at=%d WHERE id=%s", time()-1, $id));
denied(fn () => $service->consume($id, 'login', $flow, $proof), 'invalid_proof');
echo "PASS: OTP and continuation expiry\n";

$jobs = [];
for ($i=0; $i<8; ++$i) {
    $jobs[] = ['action'=>'identity','user'=>100+$i,'mobile'=>'+989123456789'];
}
$results = race($jobs);
check(count(array_filter($results, static fn ($r) => $r['value'] === 1)) === 1, 'Mobile identity uniqueness failed');
$identityTable = Schema::table('identities');
$user = (int) $wpdb->get_var("SELECT user_id FROM $identityTable");
check($wpdb->query($wpdb->prepare("INSERT IGNORE INTO $identityTable (user_id,mobile,revision,verified_at) VALUES (%d,%s,%s,%d)", $user, '+989123456780', requestId(), time())) === 0, 'Per-user identity uniqueness failed');

$wpdb->query($wpdb->prepare("UPDATE $challengeTable SET retire_at=%d WHERE id=%s", time()-1, $id));
Schema::cleanup();
check($wpdb->get_var($wpdb->prepare("SELECT id FROM $challengeTable WHERE id=%s", $id)) === null, 'Expired challenge cleanup failed');
deactivate_plugins('ach-wp-accounts/ach-wp-accounts.php');
check(wp_next_scheduled('ach_wp_accounts_cleanup') === false, 'Cleanup left scheduled on deactivate');
check((int) $wpdb->get_var("SELECT COUNT(*) FROM $identityTable") === 1, 'Deactivation destroyed identity data');
$result = activate_plugin('ach-wp-accounts/ach-wp-accounts.php');
check(!is_wp_error($result) && (int) $wpdb->get_var("SELECT COUNT(*) FROM $identityTable") === 1, 'Reactivation lost identity data');
// The uniqueness race above uses deliberately synthetic IDs, not native
// accounts. Release its exact fixture row after the lifecycle assertions so
// a later restored-snapshot fixture cannot allocate the same ID and inherit
// an unrelated artificial identity.
check(!get_userdata($user) && $wpdb->delete($identityTable,['user_id'=>$user,'mobile'=>'+989123456789'],['%d','%s'])===1,
    'Could not release isolated uniqueness fixture identity');
echo "PASS: real unique constraints, cleanup, state-preserving activation lifecycle\n";
