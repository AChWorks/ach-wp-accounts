<?php
/** Compare PHP blobs using the native lexer. This script never executes them. */
function scopeTokens(string $source): array {
    $result=[];
    foreach (token_get_all($source,TOKEN_PARSE) as $token) {
        if (!is_array($token)) { $result[]=$token; continue; }
        [$kind,$value,$line]=$token;
        if ($kind===T_WHITESPACE) continue;
        // Preserve compiler-sensitive documentation, plugin metadata and any
        // annotation/directive; ordinary explanatory comments are not inputs.
        if (in_array($kind,[T_COMMENT,T_DOC_COMMENT],true) &&
            !preg_match('/@|phpcs|phpstan|psalm|noinspection|coding\s*[:=]|Plugin Name:|Version:|Requires (PHP|at least):/i',$value)) continue;
        if ($kind===T_LINE) $value.=':'.$line;
        $result[]=[$kind,$value];
    }
    return $result;
}
function scopeText(mixed $token): bool {
    if (!is_array($token) || $token[0]!==T_CONSTANT_ENCAPSED_STRING) return false;
    $text=substr($token[1],1,-1);
    // Plain display copy only. Format strings, template variables, markup,
    // escaping/interpolation and empty controls retain functional selection.
    return $text!=='' && !preg_match('/[<>&%{}$\\\\\x00-\x1f]/u',$text);
}
function scopeValue(mixed $token): string {
    return is_array($token)?$token[1]:(string)$token;
}
/** Find a complete argument's enclosing call, without interpreting PHP. */
function scopeArgument(array $tokens,int $first,int $last): array {
    if (!in_array($tokens[$first-1]??null,['(',','],true) ||
        !in_array($tokens[$last+1]??null,[',',')'],true)) return [];
    $depth=0;$argument=0;
    for ($j=$first-1;$j>=0;--$j) {
        $token=$tokens[$j];
        if (in_array($token,[')',']','}'],true)) ++$depth;
        elseif (in_array($token,['(','[','{'],true)) {
            if ($depth>0) { --$depth;continue; }
            if ($token!=='(') return [];
            return [scopeValue($tokens[$j-3]??''),scopeValue($tokens[$j-2]??''),
                scopeValue($tokens[$j-1]??''),$argument];
        } elseif ($depth===0 && $token===',') ++$argument;
        elseif ($depth===0 && $token===';') return [];
    }
    return [];
}
function scopeDisplay(array $tokens,int $i,string $path): bool {
    if (!scopeText($tokens[$i]) || $i<3) return false;
    $fn=scopeValue($tokens[$i-2]??'');
    if (!in_array($fn,['__','esc_html__','esc_attr__','esc_html_e','esc_attr_e'],true) ||
        ($tokens[$i-1]??null)!=='(' || ($tokens[$i+1]??null)!==',' ||
        !in_array(scopeValue($tokens[$i+2]??''),["'ach-wp-accounts'",'"ach-wp-accounts"'],true) ||
        ($tokens[$i+3]??null)!==')') return false;
    // Exclude method/static calls or dynamically resolved functions.
    if (in_array(scopeValue($tokens[$i-3]??''),['::','->','?->','\\'],true)) return false;
    $after=$tokens[$i+4]??null;
    // WordPress's escaped _e functions directly emit text, not a value.
    if (in_array($fn,['esc_html_e','esc_attr_e'],true)) {
        return $after===';' && in_array($path,['includes/AdminView.php','includes/AuthPage.php','includes/Frontend.php','includes/CheckoutUi.php','includes/FormField.php'],true);
    }
    if ($fn==='__') {
        $argument=scopeArgument($tokens,$i-2,$i+3);
        if ($argument && $argument[1]==='::') {
            [$class,,$method,$position]=$argument;
            // These native presentation helpers use only these arguments
            // as text. Other arguments (names, values, flags) are functional.
            $labels=['title'=>[0],'paragraph'=>[0],'endForm'=>[0],
                'input'=>[1,4],'select'=>[1],'checkbox'=>[1,3],'textarea'=>[1,3],'help'=>[0]];
            if ($path==='includes/AdminView.php' && $class==='self' &&
                in_array($position,$labels[$method]??[],true)) return true;
            if (in_array($path,['includes/AdminView.php','includes/AuthPage.php','includes/Frontend.php'],true) &&
                $class==='FormField' && $method==='render' && $position===1) return true;
        }
    }
    if ($fn==='__' && $path==='includes/Frontend.php' &&
        scopeValue($tokens[$i-3]??'')==='=>' && scopeText($tokens[$i-4]??null) &&
        in_array($after,[',',']'],true)) {
        // The explicitly audited string table is serialized to data-strings
        // and consumed by accounts.js as display text, never as an API key.
        for ($j=$i-5;$j>=2;--$j) {
            if ($tokens[$j]===']' || $tokens[$j]===';') return false;
            if ($tokens[$j]==='[') return $tokens[$j-1]==='=' && scopeValue($tokens[$j-2])==='$strings';
        }
    }
    // Returned escaped strings qualify only as direct output, never
    // because a string happens to sit beside an HTML-looking literal.
    if (in_array($fn,['esc_html__','esc_attr__'],true) &&
        in_array($path,['includes/AdminView.php','includes/AuthPage.php','includes/Frontend.php'],true)) {
        if (scopeValue($tokens[$i-3]??'')==='echo' && $after===';') return true;
    }
    return false;
}
try {
    $input=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $old=scopeTokens($input['before']);
    $new=scopeTokens($input['after']);
    $same=count($old)===count($new);
    $labels=[];
    if ($same) {
        foreach ($old as $i=>$token) {
            if ($token===$new[$i]) continue;
            if (!scopeDisplay($old,$i,$input['path']) || !scopeDisplay($new,$i,$input['path'])) {
                $same=false;break;
            }
            $labels[]=substr($token[1],1,-1);
            $labels[]=substr($new[$i][1],1,-1);
        }
    }
    echo json_encode(['copy'=>$same,'labels'=>$labels],JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    // A parser mismatch must never turn a functional change into a skip.
    echo '{"copy":false,"labels":[]}';
}
