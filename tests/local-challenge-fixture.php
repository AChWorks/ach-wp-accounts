<?php
// The local fixture computes a valid proof of work at the configured
// difficulty. No external HTTP request is expected for any local path.
function fixtureLocalProof(array $challenge,?array $other=null):string{
    $bits=$challenge['bits'];$bytes=intdiv($bits,8);$rest=$bits%8;
    $valid=static function(string $seed,int $nonce)use($bytes,$rest):bool{
        $digest=hash('sha256',$seed.':'.$nonce,true);
        return substr($digest,0,$bytes)===str_repeat("\0",$bytes) && (!$rest || (ord($digest[$bytes])>>(8-$rest))===0);
    };
    for($nonce=0;;$nonce++){
        if($valid($challenge['seed'],$nonce)&&(!$other||!$valid($other['seed'],$nonce))){
            return 'local:'.$nonce.':'.(isset($challenge['question'])?array_sum($challenge['question']):'');
        }
    }
}
