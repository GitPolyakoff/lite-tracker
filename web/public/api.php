<?php
require dirname(__DIR__).'/bootstrap.php';
if($_SERVER['REQUEST_METHOD']!=='POST') abortRequest(405);
if(($_SERVER['CONTENT_LENGTH']??0)>6144) abortRequest(413);
function field(string $name,string $pattern): string {
    $v=$_POST[$name]??null;
    if(!is_string($v)||!preg_match($pattern,$v)) abortRequest(422);
    return $v;
}
function label(string $name): string {
    $limit=$name==='cargo_name'?255:127;
    $s=field($name,'/^(?:[a-f0-9]{2}){0,'.$limit.'}$/D');
    $v=hex2bin($s);
    if(preg_match('/^[^\x00-\x1f]*$/uD',$v)!==1) abortRequest(422);
    return $v;
}
$steam=field('steam','/^7656119\d{10}$/D');
$key=field('key','/^[a-f0-9]{32}$/D');
$digest=hash('sha256',$key);
if(isset($_POST['ticket'])){
    $ticket=field('ticket','/^[a-f0-9]{2,5120}$/D');
    if(strlen($ticket)%2) abortRequest(422);
    $nick=trim(label('persona'));
    verifySteam($ticket,$steam);
    query('INSERT INTO lt_users(steam,session_hash,persona,verified_at) VALUES(?,?,?,UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE session_hash=VALUES(session_hash),persona=COALESCE(VALUES(persona),persona),verified_at=UTC_TIMESTAMP()',
        [$steam,$digest,$nick===''?null:$nick]);
    abortRequest(204);
}
$hash = query('SELECT session_hash FROM lt_users WHERE steam=? AND verified_at>UTC_TIMESTAMP()-INTERVAL 24 HOUR', [$steam])->fetchColumn();
if (!$hash || !hash_equals($hash, $digest)) abortRequest(403);
function metric(string $key,int $max): ?int {
    if(!isset($_POST[$key])||$_POST[$key]==='-1') return null;
    $v=(int)field($key,'/^\d{1,15}$/D');
    if($v>$max) abortRequest(422);
    return $v;
}
$id=field('id','/^[a-f0-9]{32}$/D');
$seq=field('seq','/^[1-9]\d{0,8}$/D');
$state=field('state','/^[0-4]$/D');
$start=field('start','/^\d{10}$/D');
$updated=field('updated','/^\d{10}$/D');
$meters=field('meters','/^\d{1,9}$/D');
if($updated<$start||$updated>time()+900) abortRequest(422);
$payout=null;
if($state==='2'&&isset($_POST['payout'])&&$_POST['payout']!=='-9223372036854775808')
    $payout=field('payout','/^-?\d{1,15}$/D');
$cargoName=isset($_POST['cargo_name'])?trim(label('cargo_name')):'';
$data=[
    'steam'=>$steam,'id'=>$id,'seq'=>$seq,'state'=>$state,'started'=>$start,'updated'=>$updated,
    'meters'=>$meters,'origin'=>label('origin'),'dest'=>label('dest'),'cargo'=>label('cargo'),
    'cargo_name'=>$cargoName===''?null:$cargoName,
    'brand'=>isset($_POST['brand'])?label('brand'):null,'model'=>isset($_POST['model'])?label('model'):null,
    'speed_kmh'=>metric('speed',65535),'peak_kmh'=>metric('peak',65535),
    'mass_kg'=>metric('mass',2147483647),'fuel_ml'=>metric('fuel',999999999999),
    'cargo_damage_bp'=>metric('damage',10000),'truck_wear_bp'=>metric('truck',10000),
    'trailer_wear_bp'=>metric('trailer',10000),'price_eur'=>metric('price',999999999999999),
    'payout_eur'=>$payout
];
$updates=[];
foreach(array_keys($data) as $column){
    if(in_array($column,['steam','id','started','seq','state'],true)) continue;
    $value=$column==='meters'?'GREATEST(meters,VALUES(meters))':"VALUES($column)";
    if($column==='cargo_name') $value="COALESCE(VALUES(cargo_name),cargo_name)";
    $updates[]="$column=IF(state NOT IN (2,3) AND seq<VALUES(seq),$value,$column)";
}
$updates[]='state=IF(state NOT IN (2,3) AND seq<VALUES(seq),VALUES(state),state)';
$updates[]='seq=GREATEST(seq,VALUES(seq))';
query('INSERT INTO lt_jobs ('.implode(',',array_keys($data)).') VALUES ('.
    implode(',',array_fill(0,count($data),'?')).') ON DUPLICATE KEY UPDATE '.implode(',',$updates),array_values($data));
http_response_code(204);
