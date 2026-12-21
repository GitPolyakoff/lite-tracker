<?php
session_name('LiteTrackerState');
session_start(['cookie_secure'=>true,'cookie_httponly'=>true,'cookie_samesite'=>'Lax','cookie_path'=>'/','use_only_cookies'=>true,'use_strict_mode'=>true]);
const LOGIN_COOKIE='__Host-LiteTracker';
const LOGIN_PERIOD=30*86400;
function loginCookie(string $token,int $expires): void {
    setcookie(LOGIN_COOKIE,$token,['expires'=>$expires,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
}
function cleanupLogins(): void {
    query('DELETE FROM lt_web_sessions WHERE expires_at<=? ORDER BY expires_at LIMIT 250',[time()]);
}
function rememberBrowser(string $steam,?string $previous): void {
    $token=bin2hex(random_bytes(32));
    $expires=time()+LOGIN_PERIOD;
    cleanupLogins();
    database()->beginTransaction();
    if($previous!==null) query('DELETE FROM lt_web_sessions WHERE token_hash=?',[$previous]);
    query('INSERT INTO lt_web_sessions(token_hash,steam,expires_at) VALUES(?,?,?)',[hash('sha256',$token),$steam,$expires]);
    database()->commit();
    session_regenerate_id(true);
    $_SESSION=[];
    loginCookie($token,$expires);
}
$token=$_COOKIE[LOGIN_COOKIE]??'';
$digest=is_string($token)&&preg_match('/^[a-f0-9]{64}$/D',$token)?hash('sha256',$token):null;
function go(string $url): never {
    header('Location: '.$url,true,303);
    exit;
}
$page=$_GET['p']??'dashboard';
$provider='https://steamcommunity.com/openid/login';
$ns='http://specs.openid.net/auth/2.0';
$select=$ns.'/identifier_select';
if($page==='login'){
    $state=bin2hex(random_bytes(24));
    $_SESSION['state']=$state;
    $_SESSION['until']=time()+600;
    go($provider.'?'.http_build_query([
        'openid.ns'=>$ns,'openid.mode'=>'checkid_setup','openid.realm'=>$base.'/',
        'openid.return_to'=>$base.'/?p=callback&state='.$state,
        'openid.identity'=>$select,'openid.claimed_id'=>$select
    ]));
}
if($page==='callback'){
    $state=$_SESSION['state']??'';
    unset($_SESSION['state']);
    $bad='Steam sign-in could not be verified. Return to the home page and sign in again.';
    if(!$state||($_GET['state']??null)!==$state||time()>$_SESSION['until']) abortRequest(403,$bad);
    if(($_GET['openid_mode']??'')==='cancel') abortRequest(403,'Sign-in cancelled.');
    $fields=[];
    foreach($_GET as $name=>$v) {
        if(str_starts_with($name,'openid_')&&is_string($v)) $fields['openid.'.substr($name,7)]=$v;
    }
    $identity=$fields['openid.identity']??'';
    $signed=explode(',',$fields['openid.signed']??'');
    if(($fields['openid.ns']??'')!==$ns||($fields['openid.mode']??'')!=='id_res'
        ||($fields['openid.op_endpoint']??'')!==$provider
        ||($fields['openid.return_to']??'')!==$base.'/?p=callback&state='.$state
        ||($fields['openid.claimed_id']??'')!==$identity
        ||array_diff(['op_endpoint','claimed_id','identity','return_to','response_nonce','assoc_handle'],$signed)
        ||!preg_match('~^https://steamcommunity\.com/openid/id/(7656119[0-9]{10})$~D',$identity,$m)) abortRequest(403,$bad);
    $fields['openid.mode']='check_authentication';
    $curl=curl_init($provider);
    curl_setopt_array($curl,[CURLOPT_POSTFIELDS=>http_build_query($fields),CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>12]);
    $reply=curl_exec($curl);
    if($reply===false||curl_getinfo($curl,CURLINFO_RESPONSE_CODE)!==200) abortRequest(502,'Steam is unavailable. Please try again later.');
    if(!preg_match('/^is_valid:true\r?$/m',$reply)) abortRequest(403,$bad);
    query('INSERT INTO lt_users(steam) VALUES(?) ON DUPLICATE KEY UPDATE steam=VALUES(steam)',[$m[1]]);
    rememberBrowser($m[1],$digest);
    go($base.'/?p=dashboard');
}
$account=$digest===null?false:query('SELECT steam,joined,verified_at,persona,expires_at FROM lt_web_sessions JOIN lt_users USING(steam) WHERE token_hash=? AND expires_at>?',[$digest,time()])->fetch();
$steam=$account['steam']??null;
if(!$steam){
    if($token!=='') loginCookie('',1);
    unset($_SESSION['steam'],$_SESSION['player'],$_SESSION['csrf']);
}else{
    if(($_SESSION['steam']??null)!==$steam){
        session_regenerate_id(true);
        $_SESSION=['steam'=>$steam];
    }
    $_SESSION['csrf']=hash_hmac('sha256','LiteTracker web logout',$token);
    if($_SERVER['REQUEST_METHOD']==='GET' && $account['expires_at']<=time()+LOGIN_PERIOD-86400){
        $expires=time()+LOGIN_PERIOD;
        if(query('UPDATE lt_web_sessions SET expires_at=? WHERE token_hash=? AND expires_at=?',[$expires,$digest,$account['expires_at']])->rowCount()){
            loginCookie($token,$expires);
            cleanupLogins();
        }
    }
}
if($_SERVER['REQUEST_METHOD']==='POST'){
    if(!$steam||!is_string($_POST['csrf']??null)||!hash_equals($_SESSION['csrf'],$_POST['csrf'])) abortRequest(403);
    $action=$_POST['action']??'';
    if($action==='logout'||$action==='logout_all'){
        if($action==='logout_all') query('DELETE FROM lt_web_sessions WHERE steam=?',[$steam]);
        else query('DELETE FROM lt_web_sessions WHERE token_hash=?',[$digest]);
        loginCookie('',1);
        setcookie(session_name(),'', ['expires'=>1,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Lax']);
        $_SESSION=[];
        session_destroy();
        go($base.'/');
    }
    abortRequest(400);
}
