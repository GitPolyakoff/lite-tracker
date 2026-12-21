<?php
ini_set('display_errors','0');
header('Cache-Control: no-store');
header('X-LiteTracker-Origin: 1');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; img-src 'self' https://avatars.steamstatic.com https://avatars.akamai.steamstatic.com https://avatars.fastly.steamstatic.com https://avatars.cloudflare.steamstatic.com; style-src 'self'; frame-ancestors 'none'; base-uri 'none'");
function abortRequest(int $status,string $message=''): never {
    http_response_code($status);
    header('Content-Type: text/plain; charset=UTF-8');
    exit($message);
}
set_exception_handler(function(Throwable $e){
    error_log('LiteTracker '.get_class($e).' '.$e->getCode().' '.basename($e->getFile()).' '.$e->getLine());
    abortRequest(503,'Service temporarily unavailable. Please try again later.');
});
if(!is_file(__DIR__.'/config.php')) abortRequest(503,'Setup incomplete. Create web/config.php from web/config.example.php.');
$config=require __DIR__.'/config.php';
$base=rtrim($config['url'],'/');
$mirror = is_file(__DIR__.'/mirror.local.php')
    ? require __DIR__.'/mirror.local.php'
    : ($config['mirror_url'] ?? '');
if ($mirror !== '' && ($_SERVER['HTTP_X_LITETRACKER_MIRROR'] ?? '') === $mirror
    && preg_match('~^https://[a-z0-9.-]+$~D', $mirror)) {
    $base = $mirror;
    header('X-LiteTracker-Base: mirror');
}
function database(): PDO {
    global $config;
    static $db;
    $db ??= new PDO($config['dsn'],$config['user'],$config['password'],[
        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES=>false
    ]);
    return $db;
}
function query(string $sql,array $args=[]): PDOStatement {
    $q=database()->prepare($sql);
    $q->execute($args);
    return $q;
}
function steamMatches(array $response,string $steam): bool {
    $params=$response['response']['params']??[];
    return ($params['result']??null)==='OK' && (string)($params['steamid']??'')===$steam;
}
function authFailure(string $reason, int $status): never {
    error_log('LiteTracker Steam verification: '.$reason);
    header('X-LiteTracker-Auth: '.$reason);
    abortRequest($status);
}
function steamErrorReason(int $code, mixed $description, array $private): string {
    $prefix = 'steam-error-'.$code;
    if (!is_string($description) || trim($description) === '') return $prefix.' no-description';
    $text = str_ireplace($private, ' ', $description);
    $text = preg_replace('/\b[a-f0-9]{8,}\b|\S*[0-9@=:\/\\\\]\S*|\S{23,}/i', ' ', $text);
    $text = trim(preg_replace('/[^a-zA-Z -]+|[ ]{2,}/', ' ', $text));
    return $prefix.' '.($text === '' ? 'redacted' : substr($text,0,55));
}
function ticketIdentity(array $fields): ?string {
    $proof = $fields['key'] ?? null;
    if (!is_string($proof) || !preg_match('/^[a-f0-9]{32}$/D', $proof)) authFailure('bad-key-format',422);
    if (($fields['binding'] ?? '') === 'generic') {
        if (array_key_exists('identity',$fields)) authFailure('conflicting-binding',422);
        $file = __DIR__.'/steam.local.php';
        if (!is_file($file) || (require $file) !== 'generic') authFailure('generic-tickets-disabled',403);
        return null;
    }
    $digest = hash('sha256', $proof);
    $expected = substr($digest,0,32);
    if (array_key_exists('identity',$fields)) {
        $identity = $fields['identity'];
        if (!is_string($identity) || !hash_equals($expected,$identity)) authFailure('identity-mismatch-at-hub',403);
        return $identity;
    }
    return match ($fields['binding'] ?? '') {
        'short' => 'LT-'.$expected,
        '' => 'LiteTracker-'.$digest,
        default => authFailure('unknown-binding',422)
    };
}
function verifySteam(string $ticket,string $steam): void {
    global $config;
    $binding = ticketIdentity($_POST);
    $apiKey=trim($config['steam_api_key']??'');
    if(!preg_match('/^[0-9a-f]{32}$/iD',$apiKey)){
        authFailure('hub-key-format',503);
    }
    $params=['key'=>$apiKey,'appid'=>227300,'ticket'=>$ticket,'format'=>'json'];
    if ($binding !== null) $params['identity']=$binding;
    $curl=curl_init('https://api.steampowered.com/ISteamUserAuth/AuthenticateUserTicket/v1/?'.http_build_query($params,'','&',PHP_QUERY_RFC3986));
    curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>8,CURLOPT_FOLLOWLOCATION=>false]);
    $body=curl_exec($curl);
    $status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
    if ($body === false) authFailure('steam-transport-'.curl_errno($curl),503);
    if ($status !== 200) authFailure('steam-http-'.$status,503);
    $reply=json_decode($body,true,16,JSON_BIGINT_AS_STRING);
    if (!is_array($reply)) authFailure('steam-invalid-json',503);
    if (steamMatches($reply,$steam)) return;
    $code = $reply['response']['error']['errorcode'] ?? null;
    if (is_numeric($code)) {
        $description = $reply['response']['error']['errordesc'] ?? null;
        authFailure(steamErrorReason((int)$code, $description, [$apiKey,$ticket,$steam,$binding ?? '']),403);
    }
    if (($reply['response']['params']['result'] ?? null) === 'OK') authFailure('steam-id-mismatch',403);
    authFailure('ticket-not-verified',403);
}
