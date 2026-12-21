<?php
require dirname(__DIR__).'/bootstrap.php';
$dll = dirname(__DIR__).'/LiteTracker.dll';
$download = is_file($dll)&&is_readable($dll);
if (($_GET['p']??'')==='download') {
    if (!$download) abortRequest(404,'Plugin download unavailable.');
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="LiteTracker.dll"');
    header('Content-Length: '.filesize($dll));
    readfile($dll);
    exit;
}
require dirname(__DIR__).'/auth.php';

function downloadButton(): void {
    global $download;
    if ($download) echo '<a class="primary download" href="?p=download" download="LiteTracker.dll"><span aria-hidden="true">↓</span> Download DLL</a>';
    else echo '<button disabled>Download unavailable</button>';
}

function steamProfile(string $steam): array {
    global $config;
    $cached = $_SESSION['players'][$steam] ?? [];
    if (count($_SESSION['players'] ?? []) > 40) $_SESSION['players'] = [];
    if (($cached['next']??0)>time()) return $cached;
    $cached['next']=time()+300;
    $_SESSION['players'][$steam]=$cached;
    $key = $config['steam_api_key']??'';
    if (!preg_match('/^[a-f0-9]{32}$/iD',$key)||!function_exists('curl_init')) return $cached;
    $url = 'https://api.steampowered.com/ISteamUser/GetPlayerSummaries/v2/?'.http_build_query(['key' => $key,'steamids' => $steam]);
    $ch = curl_init($url);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER => true,CURLOPT_CONNECTTIMEOUT => 2,CURLOPT_TIMEOUT => 4]);
    $raw = curl_exec($ch);
    $player = json_decode((string)$raw,true)['response']['players'][0]??[];
    if (($player['steamid']??'')!==$steam||trim($player['personaname']??'')==='') {
        error_log('LiteTracker: GetPlayerSummaries HTTP '.curl_getinfo($ch,CURLINFO_RESPONSE_CODE).' cURL '.curl_errno($ch));
        return $cached;
    }
    $name = trim($player['personaname']);
    $avatar = $player['avatarfull']??'';
    if (!preg_match('~^https://avatars\.(?:(?:akamai|fastly|cloudflare)\.)?steamstatic\.com/[a-zA-Z0-9_.-]+$~D',$avatar)) $avatar='';
    query('UPDATE lt_users SET persona=? WHERE steam=?',[$name,$steam]);
    return $_SESSION['players'][$steam]=['name' => $name,'avatar' => $avatar,'next' => time()+3600];
}

$pages = ['dashboard' => 'Dashboard','journal' => 'Delivery log','rating' => 'Leaderboard','profile' => 'Profile'];
$detail = $page==='delivery';
if (!is_string($page)||(!$detail&&!isset($pages[$page]))) abortRequest(404);

function cargoLabel(array $job): string {
    $name = trim($job['cargo_name'] ?? '');
    return $name !== '' ? $name : $job['cargo'];
}

function h($v) {
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function pagination(string $page, string $scope, int $offset, int $pageCount): void {
    if ($pageCount <= 1) return;
    ?>
    <nav class="pager" aria-label="Pagination">
        <?php if ($offset): ?>
            <a href="?p=<?= $page ?><?= $scope ?>&amp;n=<?= $offset-1 ?>">← Previous</a>
        <?php endif ?>
        <span>Page <?= $offset+1 ?> of <?= $pageCount ?></span>
        <?php if ($offset+1<$pageCount): ?>
            <a href="?p=<?= $page ?><?= $scope ?>&amp;n=<?= $offset+1 ?>">Next →</a>
        <?php endif ?>
    </nav>
    <?php
}

function km($v) {
    return number_format($v / 1000, 1, '.', ',');
}

function quantity($value,string $unit,int $digits=0,int $scale=1): string {
    return $value===null?'—':number_format($value/$scale,$digits,'.',',').' '.$unit;
}

function instruments(array $r,bool $live=false): void {
    $truck = trim($r['brand'].' '.$r['model']);
    $rate = $r['meters']>0 && $r['fuel_ml']!==null ? 100*$r['fuel_ml']/$r['meters'] : null;
    $items = ['Truck' => $truck===''?'—':$truck,'Cargo weight' => quantity($r['mass_kg'],'kg')];
    if ($live) $items['Last recorded speed']=quantity($r['speed_kmh'],'km/h');
    $items+=[
        'Top speed' => quantity($r['peak_kmh'],'km/h'),
        'Fuel used' => quantity($r['fuel_ml'],'L',2,1000),
        'Fuel consumption' => quantity($rate,'L/100 km',1),
        'Cargo damage' => quantity($r['cargo_damage_bp'],'%',2,100),
        'Truck wear · max' => quantity($r['truck_wear_bp'],'%',2,100),
        'Trailer wear · max' => quantity($r['trailer_wear_bp'],'%',2,100),
        'Quoted price' => quantity($r['price_eur'],'€'),
        'Payout' => quantity($r['payout_eur'],'€')
    ];
    echo '<dl class="gauges">';
    foreach ($items as $name => $value) {
        echo '<div><dt>'.h($name).'</dt><dd>'.h($value).'</dd></div>';
    }
    echo '</dl>';
}

function status($row) {
    return $row['state']<2 && time()-$row['updated']>180?'No recent data':['Accepted','Loaded','Delivered','Cancelled','Interrupted'][$row['state']];
}
$dash = $page==='dashboard';
$offset = max(0,min(100000,(int)($_GET['n']??0)));
$limit = $dash ? 5 : 10;
$journal = $page === 'journal';
$community = ($journal || $dash) && ($_GET['scope'] ?? '') === 'all';
$subject = $steam;
$own = true;
$scope = $community ? '&amp;scope=all' : '';
if ($steam) {
    $csrf = '<input type="hidden" name="csrf" value="'.h($_SESSION['csrf']).'">';
    $player = steamProfile($steam);
    $nickname = $player['name']??($account['persona']?:'Steam driver');
    if ($page === 'profile' || $detail) {
        $subject = $_GET['driver'] ?? $steam;
        if (!is_string($subject) || !preg_match('/^[0-9]{17}$/D', $subject)) {
            abortRequest(404, 'Driver not found.');
        }

        $own = $subject === $steam;
        $driver = $own ? $account : query(
            'SELECT persona, joined FROM lt_users WHERE steam=?',
            [$subject]
        )->fetch();
        if (!$driver) abortRequest(404, 'Driver not found.');

        $person = $own ? $player : [];
        if (!$own && $page === 'profile' && str_starts_with($subject, '7656119')) {
            $person = steamProfile($subject);
        }
        $subjectName = $person['name'] ?? ($driver['persona'] ?: 'Steam driver');
    }
    if ($detail) {
        $id = $_GET['id']??'';
        if (!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)) abortRequest(404,'Job not found.');
        $j = query('SELECT * FROM lt_jobs WHERE steam=? AND id=?',[$subject,$id])->fetch();
        if (!$j || (!$own && (int)$j['state'] !== 2)) abortRequest(404,'Job not found.');
    }
    if ($journal || $page === 'rating') {
        if ($journal) {
            $total = $community
                ? query('SELECT COUNT(*) FROM lt_jobs WHERE state=2')->fetchColumn()
                : query('SELECT COUNT(*) FROM lt_jobs WHERE steam=?', [$steam])->fetchColumn();
        } else {
            $total = query('SELECT COUNT(DISTINCT steam) FROM lt_jobs WHERE state=2')->fetchColumn();
        }
        $pageCount = max(1, (int)ceil($total / $limit));
        $offset = min($offset, $pageCount - 1);
    }

    if ($dash || $journal) {
        $filter = $community ? 'j.state=2' : 'j.steam=?';
        $params = $community ? [] : [$steam];
        $jobs = query(
            "SELECT j.steam, u.persona, j.id, j.origin, j.dest, j.cargo, j.cargo_name, j.mass_kg, j.state, j.updated, j.meters
             FROM lt_jobs j JOIN lt_users u ON u.steam=j.steam
             WHERE $filter ORDER BY j.updated DESC, j.steam, j.id LIMIT ? OFFSET ?",
            [...$params, $limit, $dash ? 0 : $offset * $limit]
        )->fetchAll();
    }

    if ($dash || $page === 'profile') {
        $stats = query(
            'SELECT COUNT(*) total, COALESCE(SUM(meters),0) distance, COALESCE(AVG(meters),0) mean,
                    MAX(meters) longest, SUM(payout_eur) earnings, MAX(peak_kmh) peak, SUM(fuel_ml) fuel,
                    SUM(mass_kg) mass, AVG(cargo_damage_bp) damage
             FROM lt_jobs WHERE state=2'.($community ? '' : ' AND steam=?'),
            $community ? [] : [$subject]
        )->fetch();
    }
    if ($dash && $community) {
        $active = query('SELECT COUNT(DISTINCT steam) FROM lt_jobs WHERE state<2 AND updated>=?', [time()-180])->fetchColumn();
        $drivers = query('SELECT COUNT(DISTINCT steam) FROM lt_jobs WHERE state=2')->fetchColumn();
    } elseif ($dash) {
        $current = query('SELECT * FROM lt_jobs WHERE steam=? AND state<2 ORDER BY updated DESC LIMIT 1',[$steam])->fetch();
    }
}
$title = $detail ? 'Job details' : ($own ? $pages[$page] : 'Driver profile');
?>
<!doctype html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <?php if ($steam&&$dash): ?>
            <meta http-equiv="refresh" content="30">
        <?php endif ?>
        <title><?= $steam?$title:'Sign in' ?> · LiteTracker</title>
        <link rel="stylesheet" href="style.css">
    </head>
    <body>
        <?php if (!$steam): ?>
            <main class="welcome">
                <section>
                    <div class="brand">LiteTracker</div>
                    <small>EURO TRUCK SIMULATOR 2</small>
                    <h1>Your delivery<br>log</h1>
                    <p>Track your current job, see how far you’ve driven with cargo and check your rank.</p>
                    <a class="primary" href="?p=login">Sign in through Steam <span>↗</span></a>
                    <p class="ref">Stay signed in for 30 days. Sign out on shared computers.</p>
                </section>
            </main>
        <?php else: ?>
            <header>
                <div class="wrap bar">
                    <a class="brand" href="./">LiteTracker</a>
                    <nav>
                        <?php foreach ($pages as $k=>$label): ?>
                            <a href="?p=<?= $k ?>" class="<?= ($page===$k||($detail&&$k==='journal'))?'active':'' ?>"><?= $label ?></a>
                        <?php endforeach ?>
                    </nav>
                    <form method="post"><?= $csrf ?>
                        <button name="action" value="logout">Sign out</button>
                    </form>
                </div>
            </header>
            <main class="wrap">
                <small>ETS2 &nbsp; / &nbsp; <bdi class="nickname"><?= h($subjectName ?? $nickname) ?></bdi>
                </small>
                <div class="titlebar"><h1><?= h($title) ?></h1>
                </div>
                <?php if ($dash): ?>
                    <nav class="switch" aria-label="Dashboard filter">
                        <a class="<?= !$community?'active':'' ?>" href="?p=dashboard">My stats</a>
                        <a class="<?= $community?'active':'' ?>" href="?p=dashboard&amp;scope=all">All drivers</a>
                    </nav>
                    <div class="metrics">
                        <?php foreach (['Deliveries'=>$stats['total'],'Distance with cargo'=>km($stats['distance']).' km','Average trip distance'=>km($stats['mean']).' km'] as $name=>$value): ?>
                            <section>
                                <small><?= $name ?></small>
                                <strong><?= $value ?></strong>
                            </section>
                        <?php endforeach ?>
                    </div>
                    <?php if ($community): ?>
                        <section class="route">
                            <small>Fleet activity</small>
                            <strong><?= (int)$active ?> active now</strong>
                            <?= (int)$drivers ?> drivers with completed deliveries · Activity in the last 3 minutes
                        </section>
                    <?php else: ?>
                        <section class="route">
                            <small>Current job</small>
                            <?php if ($current): ?>
                                <strong><?= h($current['origin']) ?> <em>→</em> <?= h($current['dest']) ?></strong>
                                <?= h(cargoLabel($current)) ?> · <?= km($current['meters']) ?> km · <?= status($current) ?> · <?= gmdate('H:i:s',$current['updated']) ?> UTC
                                <?php instruments($current,true) ?>
                            <?php else: ?>
                                <h2>No active job</h2>Your route will appear here when you accept a job.
                            <?php endif ?>
                        </section>
                    <?php endif ?>
                    <div class="bar">
                        <h2><?= $community ? "Recent deliveries" : "Recent jobs" ?></h2>
                        <a href="?p=journal<?= $scope ?>">View all jobs →</a>
                    </div>
                <?php endif ?>
                <?php if (isset($pageCount)) pagination($page, $scope, $offset, $pageCount) ?>
                <?php if ($dash||$page==='journal'): ?>
                    <?php if ($journal): ?>
                        <nav class="switch" aria-label="Delivery filter">
                            <a class="<?= !$community?'active':'' ?>" href="?p=journal">My jobs</a>
                            <a class="<?= $community?'active':'' ?>" href="?p=journal&amp;scope=all">All drivers</a>
                        </nav>
                    <?php endif ?>
                    <div class="sheet joblist">
                        <div class="line labels">
                            <small>Updated · UTC</small>
                            <small>Route</small>
                            <small>Cargo</small>
                            <small>Status</small>
                            <small>Distance</small>
                        </div>
                        <?php foreach ($jobs as $j): ?>
                            <div class="entry">
                                <?php if ($journal || $community): ?>
                                    <a class="byline" href="?p=profile&amp;driver=<?= h($j['steam']) ?>"><bdi><?= h($j['persona'] ?: 'Steam driver') ?></bdi> ↗</a>
                                <?php endif ?>
                                <a class="line job" href="?p=delivery<?= $scope ?>&amp;driver=<?= h($j['steam']) ?>&amp;id=<?= h($j['id']) ?>&amp;n=<?= $offset ?>&amp;from=<?= $page ?>">
                                    <time><?= gmdate('Y-m-d H:i',$j['updated']) ?></time>
                                    <span class="cities"><?= h($j['origin']) ?> <em>→</em> <?= h($j['dest']) ?></span>
                                    <span class="goods"><?= h(cargoLabel($j)) ?> · <?= quantity($j['mass_kg'],'kg') ?></span>
                                    <span class="tag s<?= $j['state'] ?>"><?= status($j) ?></span>
                                    <b><?= km($j['meters']) ?> km</b><em aria-hidden="true">›</em>
                                </a>
                            </div>
                        <?php endforeach ?>
                        <?php if (!$jobs): ?>
                            <p class="empty"><?= $community ? 'No completed deliveries yet.' : 'No jobs yet.' ?></p>
                        <?php endif ?>
                    </div>
                <?php elseif ($detail): ?>
                    <?php $back=($_GET['from']??'')==='dashboard'?'dashboard':'journal'; ?>
                    <?php $seconds=max(0,$j['updated']-$j['started']); ?>
                    <a href="?p=<?= $back ?><?= ($_GET["scope"]??"")==="all"?"&amp;scope=all":"" ?>&amp;n=<?= $offset ?>">← Back to <?= h($pages[$back]) ?></a>
                    <section class="route detail">
                        <a href="?p=profile&amp;driver=<?= h($subject) ?>"><?= h($subjectName) ?> ↗</a>
                        <div class="bar">
                            <small class="nickname"><?= h(cargoLabel($j)) ?></small>
                            <span class="tag s<?= $j['state'] ?>"><?= status($j) ?></span>
                        </div>
                        <strong><?= h($j['origin']) ?> <em>→</em> <?= h($j['dest']) ?></strong>
                        <dl class="gauges">
                            <div>
                                <dt>Distance with cargo</dt>
                                <dd><?= quantity($j['meters'],'km',3,1000) ?></dd>
                            </div>
                            <div>
                                <dt>Started · UTC</dt>
                                <dd><?= gmdate('Y-m-d H:i:s',$j['started']) ?></dd>
                            </div>
                            <div>
                                <dt><?= in_array((int)$j['state'],[2,3])?'Ended':'Updated' ?> · UTC</dt>
                                <dd><?= gmdate('Y-m-d H:i:s',$j['updated']) ?></dd>
                            </div>
                            <div>
                                <dt>Elapsed incl. pauses</dt>
                                <dd><?= sprintf('%dh %02dm %02ds',intdiv($seconds,3600),intdiv($seconds%3600,60),$seconds%60) ?></dd>
                            </div>
                        </dl>
                        <?php instruments($j) ?>
                        <p class="ref">Job ID · <?= h($j['id']) ?></p>
                    </section>
                <?php elseif ($page==='rating'): ?>
                    <?php $rows=query('SELECT steam,MAX(persona) persona,COUNT(*) total,SUM(meters) distance FROM lt_jobs JOIN lt_users USING(steam) WHERE state=2 GROUP BY steam ORDER BY distance DESC,total DESC,steam LIMIT ? OFFSET ?',[$limit, $offset * $limit])->fetchAll();
                    ?>
                    <p>Ranked by total distance driven with cargo on completed deliveries.</p>
                    <div class="sheet">
                        <table>
                            <thead>
                                <tr>
                                    <th>Rank</th>
                                    <th>Driver</th>
                                    <th>Deliveries</th>
                                    <th>km</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($rows as $i=>$r): ?>
                                    <tr>
                                        <td><?= $offset * $limit + $i + 1 ?></td>
                                        <td>
                                            <a href="?p=profile&amp;driver=<?= h($r['steam']) ?>"><bdi><?= h($r['persona']??$r['steam']) ?></bdi><?= $r['steam']===$steam?' · You':'' ?></a>
                                        </td>
                                        <td><?= $r['total'] ?></td>
                                        <td><?= km($r['distance']) ?></td>
                                    </tr>
                                <?php endforeach ?>
                                <?php if (!$rows): ?>
                                    <tr>
                                        <td colspan="4">No completed deliveries yet</td>
                                    </tr>
                                <?php endif ?>
                            </tbody>
                        </table>
                    </div>
                <?php else: ?>
                    <div class="profile-grid">
                        <section class="driver">
                            <div class="identity">
                                <?php if (!empty($person['avatar'])): ?>
                                    <img src="<?= h($person['avatar']) ?>" width="88" height="88" alt="">
                                <?php else: ?>
                                    <span class="monogram" aria-hidden="true"><?= h(preg_match("/^./u",preg_replace("/^\[Demo\] /", "", $subjectName),$first)?$first[0]:"?") ?></span>
                                <?php endif ?>
                                <div>
                                    <small>Steam profile</small>
                                    <h2><bdi><?= h($subjectName) ?></bdi></h2>
                                    <?php if (str_starts_with($subject, '7656119')): ?>
                                        <a href="https://steamcommunity.com/profiles/<?= h($subject) ?>">View on Steam ↗</a>
                                    <?php endif ?>
                                </div>
                            </div>
                            <dl class="gauges">
                                <div>
                                    <dt>SteamID64</dt>
                                    <dd><?= h($subject) ?></dd>
                                </div>
                                <div>
                                    <dt>Member since</dt>
                                    <dd><?= h(substr($driver['joined'],0,10)) ?></dd>
                                </div>
                                <div>
                                    <dt>Deliveries</dt>
                                    <dd><?= $stats['total'] ?></dd>
                                </div>
                                <div>
                                    <dt>Distance with cargo</dt>
                                    <dd><?= km($stats['distance']) ?> km</dd>
                                </div>
                                <div>
                                    <dt>Longest delivery</dt>
                                    <dd><?= quantity($stats['longest'],'km',1,1000) ?></dd>
                                </div>
                                <div>
                                    <dt>Total payouts</dt>
                                    <dd><?= quantity($stats['earnings'],'€') ?></dd>
                                </div>
                            </dl>
                            <?php if ($own && empty($person['name'])): ?>
                                <p>Steam profile data is temporarily unavailable. The hub will retry in five minutes.</p>
                            <?php endif ?>
                            <?php if ($own): ?>
                                <hr>
                                <small>Website access</small>
                                <p class="ref">Your browser stays signed in for 30 days. Signing out here does not stop game tracking.</p>
                                <form method="post"><?= $csrf ?>
                                    <button name="action" value="logout_all">Sign out on all devices</button>
                                </form>
                            <?php endif ?>
                        </section>
                        <?php if ($own): ?>
                            <section class="plugin">
                                <small>ETS2 · Windows x64</small>
                                <h2>LiteTracker plugin</h2>
                                <p>Close ETS2 and copy the DLL to this folder inside your game directory.</p>
                                <code>bin/win_x64/plugins/</code>
                                <?php downloadButton() ?>
                                <p>Launch ETS2 through Steam to sync automatically.</p>
                                <hr>
                                <small>Last verified game session</small>
                                <p><?= $account['verified_at']?h($account['verified_at']).' UTC':'Waiting for the first connection' ?></p>
                            </section>
                        <?php else: ?>
                            <section class="plugin">
                                <small>Completed deliveries</small>
                                <h2>Driving statistics</h2>
                                <dl class="gauges">
                                    <div>
                                        <dt>Top speed</dt>
                                        <dd><?= quantity($stats['peak'],'km/h') ?></dd>
                                    </div>
                                    <div>
                                        <dt>Average distance</dt>
                                        <dd><?= quantity($stats['mean'],'km',1,1000) ?></dd>
                                    </div>
                                    <div>
                                        <dt>Fuel used</dt>
                                        <dd><?= quantity($stats['fuel'],'L',1,1000) ?></dd>
                                    </div>
                                    <div>
                                        <dt>Cargo hauled</dt>
                                        <dd><?= quantity($stats['mass'],'t',1,1000) ?></dd>
                                    </div>
                                    <div>
                                        <dt>Average cargo damage</dt>
                                        <dd><?= quantity($stats['damage'],'%',2,100) ?></dd>
                                    </div>
                                </dl>
                            </section>
                        <?php endif ?>
                    </div>
                <?php endif ?>
                <?php if (isset($pageCount)) pagination($page, $scope, $offset, $pageCount) ?>
            </main>
        <?php endif ?>
        <footer>
            <div class="wrap bar">
                <span>LiteTracker is free to use and is not affiliated with or endorsed by SCS Software.</span>
                <a class="git" href="https://github.com/GitPolyakoff/lite-tracker" target="_blank" rel="noopener noreferrer">GitHub ↗</a>
            </div>
        </footer>
    </body>
</html>
