<?php
namespace ACh\WPAccounts;

defined('ABSPATH') || exit;

/** Internal domain error codes; presentation adapters translate safe messages. */
final class VerificationError extends \RuntimeException
{
    public function __construct(string $code, public readonly string $limitScope = '')
    {
        parent::__construct($code);
    }
}

/** Security/traffic policy defaults; settings adapter will validate operator input. */
final class VerificationPolicy
{
    public function __construct(
        public readonly int $codeLifetime = 300,
        public readonly int $proofLifetime = 600,
        public readonly int $maxAttempts = 5,
        public readonly int $cooldown = 60,
        public readonly int $mobileHourly = 5,
        public readonly int $networkHourly = 60,
        public readonly int $siteHourly = 300,
        public readonly int $siteDaily = 2000,
        public readonly int $verifyHourly = 25,
        public readonly int $siteThirtyDay = 0,
    ) {
        if ($codeLifetime < 1 || $proofLifetime < 1 || $maxAttempts < 1 || $maxAttempts > 65535 ||
            $verifyHourly < 1 || $verifyHourly > 100 || $cooldown < 1 || min($mobileHourly, $networkHourly, $siteHourly, $siteDaily) < 1 ||
            max($mobileHourly, $networkHourly, $siteHourly, $siteDaily, $siteThirtyDay) > 4294967295 || $siteThirtyDay < 0) {
            throw new \InvalidArgumentException('Invalid verification policy.');
        }
    }
}

/**
 * Internal OTP operations. No HTTP routes, account creation or login authority here.
 * The application adapter must derive flow secrets from its own same-origin state
 * (including account/session binding for authenticated purposes) and authorize each operation.
 * Issue owns its transaction; do not call from an existing database transaction.
 */
final class Verification
{
    public const MANUAL_CAPABILITY = 'ach_wp_accounts_issue_manual_code';
    // Per-operation session variable; reconnecting loses the marker.
    public const MANUAL_TRANSACTION_MARKER = '@ach_wpa_manual_tx';
    private const PURPOSES = ['login', 'link', 'step_up', 'password_reset'];
    private const THIRTY_DAYS = 30 * 86400;

    public function __construct(private readonly VerificationPolicy $policy = new VerificationPolicy())
    {
    }

    public function codeLifetime(): int
    {
        return $this->policy->codeLifetime;
    }

    private function digest(string $kind, #[\SensitiveParameter] string ...$parts): string
    {
        return hash_hmac('sha256', $kind . "\0" . implode("\0", $parts), wp_salt('auth'));
    }

    private function validateContext(string $id, string $purpose, #[\SensitiveParameter] string $flow, bool $allowTest = false): void
    {
        if (!preg_match('/\A[0-9a-f]{32}\z/D', $id) || !preg_match('/\A[0-9a-f]{64}\z/D', $flow) ||
            (!in_array($purpose, self::PURPOSES, true) && !($allowTest && in_array($purpose, ['test_login','test_link','test_step_up','test_password_reset'], true)))) {
            throw new VerificationError('invalid_context');
        }
    }

    private function query(#[\SensitiveParameter] string $sql): int
    {
        global $wpdb;
        $previous = $wpdb->suppress_errors(true);
        try {
            $result = $wpdb->query($sql);
            if ($result === false) {
                throw new VerificationError('storage_unavailable');
            }
            return (int) $result;
        } finally {
            $wpdb->suppress_errors($previous);
        }
    }

    private function row(#[\SensitiveParameter] string $sql): ?object
    {
        global $wpdb;
        $previous = $wpdb->suppress_errors(true);
        try {
            $row = $wpdb->get_row($sql);
            if ($wpdb->last_error !== '') {
                throw new VerificationError('storage_unavailable');
            }
            return $row;
        } finally {
            $wpdb->suppress_errors($previous);
        }
    }

    private function connection(): string
    {
        $row = $this->row('SELECT CONNECTION_ID() AS connection_id');
        if (!$row) {
            throw new VerificationError('storage_unavailable');
        }
        return (string) $row->connection_id;
    }

    private function challenge(string $id, bool $lock = false): ?object
    {
        global $wpdb;
        $table = Schema::table('challenges');
        return $this->row($wpdb->prepare("SELECT * FROM `$table` WHERE id = %s" . ($lock ? ' FOR UPDATE' : ''), $id));
    }

    private function matches(object $row, string $purpose, #[\SensitiveParameter] string $flow): bool
    {
        return $row->purpose === $purpose && hash_equals($row->flow_hash, $this->digest('flow', $flow));
    }

    private function publicState(object $row): array
    {
        return [
            'id' => $row->id,
            'state' => $row->send_state === 'pending' ? 'uncertain' : $row->send_state,
            'expires_at' => (int) $row->expires_at,
            'expires_in' => max(0, (int) $row->expires_at - time()),
            'retry_after' => max(0, (int) $row->resend_at - time()),
        ] + ($row->send_state==='failed' && $this->manualEligible($row,time()) && self::manualEnabled()
            ? ['manual_available'=>true] : []);
    }

    /** Preserve v1 fixed-window accounting only during a schema transition. */
    private function reserveLegacy(string $mobile, string $network, int $now): void
    {
        global $wpdb;
        $table = Schema::table('limits');
        $hour = intdiv($now, 3600) * 3600;
        $day = intdiv($now, 86400) * 86400;
        // Keep the exact v1 lock order while old in-flight requests may
        // still be finishing. New-code issuance holds the separate site lock.
        $buckets = [
            $this->digest('cooldown', $mobile) => [0,$now+$this->policy->cooldown,'mobile_cooldown'],
            $this->digest('mobile-hour', $mobile, (string)$hour) => [$this->policy->mobileHourly,$hour+3600,'mobile_hour'],
            $this->digest('network-hour', $network, (string)$hour) => [$this->policy->networkHourly,$hour+3600,'network_hour'],
            $this->digest('site-hour', (string)$hour) => [$this->policy->siteHourly,$hour+3600,'site_hour'],
            $this->digest('site-day', (string)$day) => [$this->policy->siteDaily,$day+86400,'site_day'],
        ];
        ksort($buckets, SORT_STRING);
        foreach ($buckets as $key => [$limit,$retire,$reason]) {
            $this->query($wpdb->prepare("INSERT INTO `$table` (bucket_key,retire_at) VALUES (%s,%d) ON DUPLICATE KEY UPDATE bucket_key=bucket_key",$key,$retire));
            if ($reason==='mobile_cooldown') {
                $this->reserveCooldown($key,$now,$retire);
            } elseif ($this->query($wpdb->prepare("UPDATE `$table` SET hits=hits+1 WHERE bucket_key=%s AND hits<%d",$key,$limit)) !== 1) {
                throw new VerificationError('rate_limited',$reason);
            }
        }
    }

    /** Lock and update the mobile cooldown in the surrounding transaction. */
    private function reserveCooldown(string $key,int $now,int $retire): void
    {
        global $wpdb;
        $table = Schema::table('limits');
        $row = $this->row($wpdb->prepare("SELECT next_at FROM `$table` WHERE bucket_key=%s FOR UPDATE",$key));
        if (!$row) { throw new VerificationError('storage_unavailable'); }
        if ((int)$row->next_at > $now) { throw new VerificationError('rate_limited','mobile_cooldown'); }
        $this->query($wpdb->prepare("UPDATE `$table` SET next_at=%d,retire_at=%d WHERE bucket_key=%s",$retire,$retire,$key));
    }

    private function rollingCount(string $scope,int $now,int $window): int
    {
        global $wpdb;
        $table = Schema::table('limits');
        $row = $this->row($wpdb->prepare(
            "SELECT COALESCE(SUM(hits),0) AS hits FROM `$table` WHERE scope_key=%s AND occurred_at>%d FOR UPDATE",
            $scope,$now-$window
        ));
        if (!$row) { throw new VerificationError('storage_unavailable'); }
        return (int)$row->hits;
    }

    private function checkRolling(string $scope,int $now,int $window,int $limit,string $reason): int
    {
        $count=$this->rollingCount($scope,$now,$window);
        if ($count >= $limit) { throw new VerificationError('rate_limited',$reason); }
        return $count;
    }

    private function recordRolling(string $scope, int $now, int $window): void
    {
        global $wpdb;
        $table = Schema::table('limits');
        // The scope is already pseudonymized where necessary. Site usage
        // must not reset if WordPress authentication salts are rotated.
        $key = hash('sha256', "ach-wpa-rolling-entry\0$scope\0$now");
        $this->query($wpdb->prepare(
            "INSERT INTO `$table` (bucket_key,scope_key,occurred_at,hits,retire_at) VALUES (%s,%s,%d,1,%d)
             ON DUPLICATE KEY UPDATE hits=hits+1",
            $key,$scope,$now,$now+$window
        ));
    }

    /** Called inside the challenge transaction, before any provider effect. */
    private function reserve(string $mobile,string $network,string $browser,bool $challengePassed,#[\SensitiveParameter] array $security,bool $honeypot): bool
    {
        global $wpdb;
        $table = Schema::table('limits');
        $month = self::THIRTY_DAYS;
        // One durable site lock serializes reservations across all time
        // boundaries. No provider call occurs while this lock is held.
        // Quota reads are current locking reads, even if a third-party
        // WordPress hook established a consistent-read snapshot earlier.
        $lock = hash('sha256','ach-wpa:rolling-site-lock');
        $this->query($wpdb->prepare(
            "INSERT INTO `$table` (bucket_key,retire_at) VALUES (%s,%d)
             ON DUPLICATE KEY UPDATE retire_at=GREATEST(retire_at,VALUES(retire_at))",
            $lock,time()+$month
        ));
        $now = time();
        $site = self::siteScope();
        // Reject a saturated site-hour before making per-client reservations.
        $siteHits=$this->checkRolling($site,$now,3600,$this->policy->siteHourly,'site_hour');
        if (Lifecycle::legacyLimitsUntil() > $now) {
            $this->reserveLegacy($mobile,$network,$now);
        } else {
            $cooldown = $this->digest('cooldown',$mobile);
            $retire = $now+$this->policy->cooldown;
            $this->query($wpdb->prepare("INSERT INTO `$table` (bucket_key,retire_at) VALUES (%s,%d) ON DUPLICATE KEY UPDATE bucket_key=bucket_key",$cooldown,$retire));
            $this->reserveCooldown($cooldown,$now,$retire);
        }
        $recipient = $this->digest('rolling-mobile',$mobile);
        $client = $this->digest('rolling-network',$network);
        $this->checkRolling($recipient,$now,3600,$this->policy->mobileHourly,'mobile_hour');
        $networkHits=$this->checkRolling($client,$now,3600,$this->policy->networkHourly,'network_hour');
        $dayHits=$this->checkRolling($site,$now,86400,$this->policy->siteDaily,'site_day');
        $monthHits=0;
        if ($this->policy->siteThirtyDay > 0) {
            $monthHits=$this->checkRolling($site,$now,$month,$this->policy->siteThirtyDay,'site_thirty_day');
        }
        // Only browser-originated customer requests carry this server-owned
        // scope. Test messages remain bounded by the same spend quotas.
        if ($browser!=='') {
            $browserScope=$this->digest('rolling-browser',$browser);
            $browserHits=$this->rollingCount($browserScope,$now,3600);
            if ($security['mode']!=='off' && !$challengePassed) {
                $browserRisk=$browserHits >= $security['browserHourly'] &&
                    $this->rollingCount($browserScope,$now,$security['browserRecentSeconds'])>0;
                $threshold=$security['pressurePercent'];
                $hourPressure=$siteHits*100 >= $this->policy->siteHourly*$threshold;
                $budgetPressure=$hourPressure || $dayHits*100 >= $this->policy->siteDaily*$threshold ||
                    ($this->policy->siteThirtyDay>0 && $monthHits*100 >= $this->policy->siteThirtyDay*$threshold);
                $networkPressure=$networkHits*100 >= $this->policy->networkHourly*$threshold;
                // A long-window budget can be under pressure without a
                // current burst. Assess mature outcomes then, but do not
                // combine historic consumption with IP volume alone: that
                // would disproportionately challenge healthy shared NATs.
                $risk=$security['mode']==='emergency' || $browserRisk || ($security['honeypot'] && $honeypot) ||
                    ($hourPressure && ($networkPressure ||
                        $this->rollingCount($site,$now,300)*100 >= $this->policy->siteHourly*$threshold)) ||
                    ($budgetPressure && $this->lowVerification($now,$security));
                if ($risk) {
                    throw new VerificationError('challenge_required','adaptive');
                }
            }
            // Collect bounded pseudonymous browser history even when disabled
            // so enabling protection cannot reset recent behavior.
            $this->recordRolling($browserScope,$now,max(3600,$security['browserRecentSeconds']));
        }
        $this->recordRolling($recipient,$now,3600);
        $this->recordRolling($client,$now,3600);
        // Anonymous aggregate usage remains available even if a longer
        // allowance is enabled later or challenge/diagnostic rows are erased.
        $this->recordRolling($site,$now,$month);
        if(!$security['emailAlerts']){return false;}
        foreach([[$siteHits,$this->policy->siteHourly],[$dayHits,$this->policy->siteDaily],[$monthHits,$this->policy->siteThirtyDay]] as [$used,$limit]){
            $threshold=$limit*$security['alertPercent'];
            if($limit>0 && $used*100<$threshold && ($used+1)*100>=$threshold){return true;}
        }
        return false;
    }

    private function lowVerification(int $now,#[\SensitiveParameter] array $security): bool
    {
        global $wpdb;
        $table=Schema::table('challenges');
        // Mature accepted/uncertain customer reservations only, within the
        // existing indexed one-hour cohort. Distinct recipient outcomes
        // prevent repeated successes to a few numbers from masking a broad
        // set of unverified recipients. Aggregate only; persist no new PII
        // or counters. Nonlocking heuristic, never a budget invariant.
        $row=$this->row($wpdb->prepare(
            "SELECT COUNT(*) AS total, COALESCE(SUM(verified_at>0),0) AS verified,
                    COUNT(DISTINCT mobile) AS recipients,
                    COUNT(DISTINCT CASE WHEN verified_at>0 THEN mobile END) AS verified_recipients
             FROM $table WHERE created_at>%d AND created_at<=%d
             AND purpose IN ('login','link','step_up','password_reset') AND send_state IN ('accepted','uncertain')",
            $now-3600,$now-600
        ));
        if(!$row){return false;}
        foreach([[$row->total,$row->verified],[$row->recipients,$row->verified_recipients]] as [$sample,$verified]){
            if((int)$sample >= $security['minSample'] &&
                (int)$verified*100 < (int)$sample*$security['minVerifiedPercent']){return true;}
        }
        return false;
    }

    private static function siteScope(): string
    {
        return hash('sha256','ach-wpa:rolling-site');
    }

    /** Operator-only conservative dispatch reservations, not delivery/balance.
     * Null counts indicate unavailable storage, never a zero-use assertion. */
    public function siteUsage(): array
    {
        Settings::requireOperator();
        return $this->usageSnapshot();
    }

    /** Internal for the site-owned scheduled monitor. */
    public function usageSnapshot(): array
    {
        global $wpdb;
        $table = Schema::table('limits');
        $now = time();
        $transition = Lifecycle::legacyLimitsUntil();
        $usage = [
            'as_of'=>$now, 'last_hour'=>null, 'last_24_hours'=>null, 'last_30_days'=>null,
            'legacy_transition_until'=>$transition,
            'pre_upgrade_history_missing'=>$transition > 0 && $now < $transition - 86400 + self::THIRTY_DAYS,
        ];
        if (!Lifecycle::ready()) { return $usage; }
        try {
            $row = $this->row($wpdb->prepare(
                "SELECT COALESCE(SUM(CASE WHEN occurred_at>%d THEN hits ELSE 0 END),0) AS hourly,
                        COALESCE(SUM(CASE WHEN occurred_at>%d THEN hits ELSE 0 END),0) AS daily,
                        COALESCE(SUM(hits),0) AS monthly
                 FROM `$table` WHERE scope_key=%s AND occurred_at>%d",
                $now-3600,$now-86400,self::siteScope(),$now-self::THIRTY_DAYS
            ));
            if ($row) {
                $usage['last_hour'] = (int)$row->hourly;
                $usage['last_24_hours'] = (int)$row->daily;
                $usage['last_30_days'] = (int)$row->monthly;
            }
        } catch (VerificationError $ignored) {
            // Keep readiness inspectable when the traffic ledger is unavailable.
        }
        return $usage;
    }

    /**
     * Exact request replay never sends again. A different id is an explicit new
     * request subject to the same quotas. Network must be derived from trusted
     * server request context (not a caller-controlled forwarding header).
     */
    public function issue(string $id, string $mobile, string $purpose, #[\SensitiveParameter] string $flow, string $network, MobileCodeDelivery $sender, string $identityRevision = '', #[\SensitiveParameter] string $browser = '', bool $challengePassed = false, #[\SensitiveParameter] ?array $security = null, bool $honeypot = false): array
    {
        global $wpdb;
        $this->validateContext($id, $purpose, $flow, true);
        if ($identityRevision !== '' && !preg_match('/\A[0-9a-f]{32}\z/D', $identityRevision)) {
            throw new VerificationError('invalid_context');
        }
        $test = str_starts_with($purpose, 'test_');
        $security ??= Security::defaults();
        $mobile = Mobile::normalize($mobile);
        $ip = inet_pton($network);
        $provider = $sender->id();
        if ($ip === false || !preg_match('/\A[a-z0-9_-]{1,32}\z/D', $provider)) {
            throw new VerificationError('invalid_context');
        }
        // Aggregate IPv6 addresses by /64; do not trust spoofable HTTP headers.
        if (strlen($ip) === 16 && substr($ip, 0, 12) === str_repeat(chr(0), 10) . chr(255) . chr(255)) {
            $ip = substr($ip, 12);
        }
        $network = bin2hex(strlen($ip) === 16 ? substr($ip, 0, 8) : $ip);
        $table = Schema::table('challenges');
        $now = time();
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $flowHash = $this->digest('flow', $flow);
        $codeHash = $test ? '' : $this->digest('code', $id, $mobile, $purpose, $flow, $code);
        $connection = $this->connection();

        $alertDue=false;
        $this->query('START TRANSACTION');
        try {
            // A unique insert serializes concurrent replays without a gap lock.
            // A no-op duplicate update can report 1 with CLIENT_FOUND_ROWS,
            // so identify ownership with the freshly generated reservation identifier.
            $reservation = bin2hex(random_bytes(16));
            $this->query($wpdb->prepare(
                "INSERT INTO `$table` (id,reservation_id,mobile,identity_revision,purpose,flow_hash,code_hash,provider,send_state,max_attempts,created_at,expires_at,resend_at,retire_at)
                 VALUES (%s,%s,%s,%s,%s,%s,%s,%s,'pending',%d,%d,%d,%d,%d) ON DUPLICATE KEY UPDATE id=id",
                $id, $reservation, $mobile, $test ? '' : $identityRevision, $purpose, $flowHash, $codeHash, $provider, $this->policy->maxAttempts, $now, $now + $this->policy->codeLifetime,
                $now + $this->policy->cooldown,
                $now + max(86400, $this->policy->codeLifetime + $this->policy->proofLifetime)
            ));
            $row = $this->challenge($id, true);
            if (!$row) {
                throw new VerificationError('storage_unavailable');
            }
            $owned = hash_equals($row->reservation_id, $reservation);
            if (!$owned) {
                if (!$this->matches($row, $purpose, $flow) || $row->mobile !== $mobile) {
                    throw new VerificationError('request_conflict');
                }
            } else {
                $alertDue=$this->reserve($mobile,$network,$test?'':$browser,$challengePassed,$security,$honeypot);
            }
            // WordPress may reconnect after a lost DB connection. Never enter
            // the external boundary unless the original transaction committed.
            if ($this->connection() !== $connection) {
                throw new VerificationError('storage_unavailable');
            }
            $this->query('COMMIT');
            if ($this->connection() !== $connection) {
                throw new VerificationError('storage_unavailable');
            }
        } catch (\Throwable $error) {
            try {
                $this->query('ROLLBACK');
            } catch (\Throwable $ignored) {
                // No external effect is entered on this failure path.
            }
            throw $error;
        }
        if (!$owned) {
            return $this->publicState($row);
        }

        if($alertDue){Security::scheduleAlert();}
        $start = hrtime(true);
        try {
            $result = $sender->send($mobile, $code, $test ? substr($purpose, 5) : $purpose);
        } catch (\Throwable $error) {
            // Exception text may include secrets; uncertainty is not a retry.
            $result = new SendResult('uncertain', 'transport_exception');
        }
        $duration = (int) min(4294967295, (hrtime(true) - $start) / 1000000);
        $this->query($wpdb->prepare(
            "UPDATE `$table` SET send_state=%s,provider_code=%s,provider_reference=%s,duration_ms=%d,
             code_hash=IF(%s='failed' AND manual_actor=0,'',code_hash) WHERE id=%s AND send_state='pending'",
            $result->state, $result->code, $result->reference, $duration, $result->state, $id
        ));
        $row = $this->challenge($id);
        if (!$row) {
            throw new VerificationError('storage_unavailable');
        }
        Diagnostics::recordSend($row);
        return $this->publicState($row);
    }

    /**
     * A new SMS must not reset the entire guessing budget. Preserve the
     * default effective 5 sends x 5 attempts per mobile/hour independently
     * of configurable provider traffic. Count only active matching challenges.
     */
    private function reserveVerificationAttempt(string $mobile, int $now): void
    {
        global $wpdb;
        $table = Schema::table('limits');
        $hour = intdiv($now, 3600) * 3600;
        $key = $this->digest('verify-mobile-hour', $mobile, (string)$hour);
        $this->query($wpdb->prepare(
            "INSERT INTO $table (bucket_key,retire_at) VALUES (%s,%d) ON DUPLICATE KEY UPDATE bucket_key=bucket_key",
            $key, $hour + 3600
        ));
        $changed = $this->query($wpdb->prepare(
            "UPDATE $table SET hits=hits+1 WHERE bucket_key=%s AND hits<%d", $key, $this->policy->verifyHourly
        ));
        if ($changed !== 1) {
            throw new VerificationError('rate_limited');
        }
    }

    public static function manualEnabled(): bool
    {
        return Lifecycle::ready() && Security::config()['manualVerification']===true;
    }

    public static function manualAllowed(): bool
    {
        return self::manualEnabled() && is_ssl() && current_user_can('manage_options') &&
            current_user_can(self::MANUAL_CAPABILITY) && get_current_user_id()>0;
    }

    private function manualEligible(object $row,int $now): bool
    {
        return in_array($row->purpose,self::PURPOSES,true) &&
            in_array($row->send_state,['accepted','uncertain','failed','pending'],true) &&
            (int)$row->expires_at>$now && (int)$row->verified_at===0 &&
            (int)$row->consumed_at===0 && (int)$row->attempts<(int)$row->max_attempts;
    }

    private function manualVersion(object $row): string
    {
        // Opaque optimistic-concurrency token, never the stored hash or flow.
        return $this->digest('manual-version',$row->id,$row->reservation_id,$row->code_hash,(string)$row->manual_actor,$row->manual_revision);
    }

    /** Only the authorized native diagnostic page receives action versions. */
    public function manualCandidates(array $ids): array
    {
        if(!self::manualAllowed() || !$ids){return [];}
        global $wpdb;
        $ids=array_values(array_filter($ids,static fn($id)=>is_string($id)&&preg_match('/\A[0-9a-f]{32}\z/D',$id)));
        if(!$ids){return [];}
        $table=Schema::table('challenges');
        $old=$wpdb->suppress_errors(true);
        try{
            $rows=$wpdb->get_results($wpdb->prepare("SELECT * FROM $table WHERE id IN (".
                implode(',',array_fill(0,count($ids),'%s')).")",...$ids));
            if(!is_array($rows)||$wpdb->last_error!==''){throw new VerificationError('storage_unavailable');}
        }finally{$wpdb->suppress_errors($old);}
        $candidates=[];
        foreach($rows as $row){
            if($this->manualEligible($row,time())){
                $candidates[$row->id]=['version'=>$this->manualVersion($row),'expires_at'=>(int)$row->expires_at];
            }
        }
        return $candidates;
    }

    private function assertManualConnection(string $marker): void
    {
        $row=$this->row('SELECT '.self::MANUAL_TRANSACTION_MARKER.' AS marker');
        if(!$row || $row->marker!==$marker){throw new VerificationError('storage_unavailable');}
    }

    /** wpdb can reconnect and replay an individual SQL statement. Set a fresh
     * server-session marker before START and require it inside every mutation,
     * not just in a preceding connection check. A replay on a replacement
     * connection cannot change either table. No credential is returned unless
     * COMMIT and the post-commit confirmation both succeed on this session.
     */
    private function manualTransaction(callable $operation): mixed
    {
        global $wpdb;
        $marker=bin2hex(random_bytes(16));
        $this->query($wpdb->prepare('SET '.self::MANUAL_TRANSACTION_MARKER.' = %s',$marker));
        try{
            $this->query('START TRANSACTION');
            $this->assertManualConnection($marker);
            $result=$operation($marker);
            $this->assertManualConnection($marker);
            $this->query('COMMIT');
            $this->assertManualConnection($marker);
            return $result;
        }catch(\Throwable $error){
            try{$this->query('ROLLBACK');}catch(\Throwable $ignored){}
            throw $error;
        }
    }

    /** Issue a new code, not a disclosure of the previously sent OTP.
     * Full mobile matching prevents operator confusion between masked rows;
     * the operator's explicit attestation is the alternate ownership evidence.
     * The existing signed browser flow still owns actual proof and account use.
     */
    public function issueManual(string $id,#[\SensitiveParameter] string $mobile,string $version,bool $confirmed): array
    {
        if(!self::manualAllowed()){throw new VerificationError('forbidden');}
        if(!$confirmed){throw new VerificationError('confirmation_required');}
        if(!preg_match('/\A[0-9a-f]{32}\z/D',$id)||!preg_match('/\A[0-9a-f]{64}\z/D',$version)){
            throw new VerificationError('manual_unavailable');
        }
        try{$mobile=Mobile::normalize($mobile);}catch(\InvalidArgumentException $error){throw new VerificationError('invalid_mobile');}
        $actor=get_current_user_id();
        return $this->manualTransaction(function(string $marker)use($id,$mobile,$version,$actor):array{
            global $wpdb;
            $row=$this->challenge($id,true);
            $now=time();
            if(!self::manualAllowed()){throw new VerificationError('forbidden');}
            if(!$row || !$this->manualEligible($row,$now) || $row->mobile!==$mobile ||
                !hash_equals($this->manualVersion($row),$version)){
                throw new VerificationError('manual_unavailable');
            }
            // For an explicit reissue, avoid reproducing the last manual code.
            do{
                $code=str_pad((string)random_int(0,999999),6,'0',STR_PAD_LEFT);
                $hash=$this->digest('manual-code',$id,$mobile,$row->purpose,$row->flow_hash,$code);
            }while(hash_equals($row->code_hash,$hash));
            $table=Schema::table('challenges');
            $changed=$this->query($wpdb->prepare(
                "UPDATE $table SET code_hash=%s,manual_actor=%d,manual_revision=%s WHERE id=%s AND code_hash=%s AND manual_actor=%d AND manual_revision=%s
                 AND expires_at>%d AND verified_at=0 AND consumed_at=0 AND attempts<max_attempts
                 AND ".self::MANUAL_TRANSACTION_MARKER."=%s",
                $hash,$actor,bin2hex(random_bytes(16)),$id,$row->code_hash,(int)$row->manual_actor,$row->manual_revision,time(),$marker));
            if($changed!==1){
                $this->assertManualConnection($marker);
                throw new VerificationError('manual_unavailable');
            }
            Diagnostics::recordManual($row,$actor,'manual_code_issued',$now,$marker);
            return ['request_id'=>$id,'code'=>$code,'expires_at'=>(int)$row->expires_at];
        });
    }

    /** OTP is single-use; proof is a separate random single-use continuation. */
    public function verify(string $id, string $purpose, #[\SensitiveParameter] string $flow, #[\SensitiveParameter] string $code): string
    {
        global $wpdb;
        $this->validateContext($id, $purpose, $flow);
        $row = $this->challenge($id);
        $now = time();
        $manual=(int)($row->manual_actor??0);
        if (!$row || !$this->matches($row, $purpose, $flow) || (int)$row->expires_at <= $now ||
            (int)$row->verified_at !== 0 || (int)$row->attempts >= (int)$row->max_attempts ||
            $row->code_hash === '' || ($manual>0
                ? (!self::manualEnabled() || !in_array($row->send_state,['accepted','uncertain','pending','failed'],true))
                : !in_array($row->send_state, ['accepted','uncertain','pending'], true))) {
            throw new VerificationError('invalid_proof');
        }
        $this->reserveVerificationAttempt($row->mobile, $now);
        $code = Mobile::asciiDigits($code);
        $correct = preg_match('/\A[0-9]{6}\z/D', $code) &&
            hash_equals($row->code_hash, $manual>0
                ? $this->digest('manual-code',$id,$row->mobile,$purpose,$row->flow_hash,$code)
                : $this->digest('code', $id, $row->mobile, $purpose, $flow, $code));
        $proof = bin2hex(random_bytes(32));
        $proofHash = $this->digest('proof', $id, $purpose, $flow, $proof);
        $table = Schema::table('challenges');
        $where = $wpdb->prepare(
            " WHERE id=%s AND flow_hash=%s AND purpose=%s AND (send_state IN ('accepted','uncertain','pending') OR (send_state='failed' AND manual_actor>0))
              AND expires_at>%d AND verified_at=0 AND attempts<max_attempts AND code_hash=%s AND code_hash<>'' AND manual_actor=%d AND manual_revision=%s",
            $id, $row->flow_hash, $purpose, $now, $row->code_hash,$manual,$row->manual_revision
        );
        // A compare-and-set, not a read-modify-write attempt counter.
        if ($correct) {
            $expires = $now + $this->policy->proofLifetime;
            $sql = $wpdb->prepare(
                "UPDATE `$table` SET attempts=attempts+1,verified_at=%d,proof_hash=%s,proof_expires_at=%d,
                 retire_at=GREATEST(retire_at,%d),code_hash=''",
                $now, $proofHash, $expires, $expires
            ) . $where;
            $changed=$manual>0 ? $this->manualTransaction(function(string $marker)use($wpdb,$sql,$row,$manual,$now):int{
                $changed=$this->query($sql.$wpdb->prepare(' AND '.self::MANUAL_TRANSACTION_MARKER.'=%s',$marker));
                if($changed===1){Diagnostics::recordManual($row,$manual,'manual_code_verified',$now,$marker);}
                return $changed;
            }) : $this->query($sql);
            if ($changed === 1) {
                return $proof;
            }
        } else {
            $this->query("UPDATE `$table` SET attempts=attempts+1" . $where);
        }
        throw new VerificationError('invalid_proof');
    }

    /** Consume exactly once; account policy/authorization is a separate boundary. */
    public function consume(string $id, string $purpose, #[\SensitiveParameter] string $flow, #[\SensitiveParameter] string $proof): string
    {
        global $wpdb;
        $this->validateContext($id, $purpose, $flow);
        $row = $this->challenge($id);
        $now = time();
        if (!$row || !$this->matches($row, $purpose, $flow) ||
            !preg_match('/\A[0-9a-f]{64}\z/D', $proof) ||
            !hash_equals($row->proof_hash, $this->digest('proof', $id, $purpose, $flow, $proof))) {
            throw new VerificationError('invalid_proof');
        }
        $table = Schema::table('challenges');
        $changed = $this->query($wpdb->prepare(
            "UPDATE `$table` SET consumed_at=%d,proof_hash='' WHERE id=%s AND flow_hash=%s AND purpose=%s
             AND proof_hash=%s AND verified_at>0 AND consumed_at=0 AND proof_expires_at>%d",
            $now, $id, $row->flow_hash, $purpose, $row->proof_hash, $now
        ));
        if ($changed !== 1) {
            throw new VerificationError('invalid_proof');
        }
        return $row->mobile;
    }
}
