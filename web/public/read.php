<?php
require dirname(__DIR__).'/bootstrap.php';

function respond(array $body, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    exit;
}

function param(string $name, string $pattern, string $default = ''): string
{
    if (!isset($_GET[$name])) return $default;
    $value = $_GET[$name];
    if (!is_string($value) || !preg_match($pattern, $value)) {
        respond(['error' => "Invalid $name"], 400);
    }
    return $value;
}

set_exception_handler(function (Throwable $e) {
    error_log('LiteTracker read API: '.get_class($e).' '.$e->getCode());
    respond(['error' => 'Service temporarily unavailable'], 503);
});

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    header('Allow: GET');
    respond(['error' => 'GET required'], 405);
}

$resource = param('resource', '/^(drivers|jobs|leaderboard)$/D', 'drivers');
$steam = param('steam', '/^[0-9]{17}$/D');
$id = param('id', '/^[a-f0-9]{32}$/D');
$state = param('state', '/^[0-4]$/D');
$page = (int)param('page', '/^[1-9][0-9]{0,6}$/D', '1');
$limit = (int)param('limit', '/^([1-9][0-9]?|100)$/D', '25');
$args = [];
$where = [];

if ($steam !== '') {
    $where[] = 'u.steam=?';
    $args[] = $steam;
}

if ($resource === 'jobs') {
    if ($state !== '') {
        $where[] = 'j.state=?';
        $args[] = $state;
    }
    if ($id !== '') {
        if (!$steam) respond(['error' => 'Supply steam with id'], 400);
        $where[] = 'j.id=?';
        $args[] = $id;
    }
    $sql = 'SELECT u.steam, u.persona, j.id, j.seq, j.state, j.started, j.updated, j.meters,
                   j.origin, j.dest, j.cargo, j.cargo_name, j.brand, j.model, j.speed_kmh, j.peak_kmh, j.mass_kg,
                   j.fuel_ml, j.cargo_damage_bp, j.truck_wear_bp, j.trailer_wear_bp, j.price_eur, j.payout_eur
            FROM lt_jobs j JOIN lt_users u ON u.steam=j.steam';
    $order = ' ORDER BY j.updated DESC, u.steam, j.id';
} else {
    if ($state !== '' || $id !== '') respond(['error' => 'Use resource=jobs for state or id'], 400);
    $join = $resource === 'drivers' ? 'LEFT JOIN' : 'JOIN';
    $sql = "SELECT u.steam, u.persona, u.joined, COUNT(j.id) AS deliveries,
                   COALESCE(SUM(j.meters),0) AS meters, MAX(j.meters) AS longest_meters,
                   ROUND(AVG(j.meters)) AS average_meters, MAX(j.peak_kmh) AS peak_kmh,
                   SUM(j.payout_eur) AS payout_eur, SUM(j.fuel_ml) AS fuel_ml,
                   SUM(j.mass_kg) AS mass_kg, MAX(j.updated) AS last_delivery
            FROM lt_users u $join lt_jobs j ON j.steam=u.steam AND j.state=2";
    $order = " GROUP BY u.steam, u.persona, u.joined ORDER BY meters DESC, deliveries DESC, u.steam";
}

if ($where) $sql .= ' WHERE '.implode(' AND ', $where);
$rows = query($sql.$order.' LIMIT ? OFFSET ?', [...$args, $limit + 1, ($page - 1) * $limit])->fetchAll();
$more = count($rows) > $limit;
if ($more) array_pop($rows);
if (!$rows && ($id !== '' || ($resource === 'drivers' && $steam !== '' && $page === 1))) {
    respond(['error' => 'Not found'], 404);
}
foreach ($rows as &$row) {
    foreach (['meters','mass_kg','payout_eur','fuel_ml','average_meters'] as $field) {
        if (isset($row[$field])) $row[$field] = (int)$row[$field];
    }
    if (isset($row['state'])) {
        $row['status'] = ['accepted','loaded','delivered','cancelled','interrupted'][$row['state']];
    }
}
unset($row);
respond(['resource' => $resource, 'page' => $page, 'limit' => $limit,
    'next_page' => $more ? $page + 1 : null, 'data' => $rows]);
