<?php
require __DIR__ . '/../../lib/bootstrap.php';

$tripId = isset($_GET['trip_id']) ? (int)$_GET['trip_id'] : 0;

// 1. Сам рейс
$st = db()->prepare(
    "SELECT
        t.id AS trip_id,
        t.number,
        t.departure_date,
        t.cost,
        t.status
     FROM trips t
     WHERE t.id = ?
     LIMIT 1"
);
$st->execute(array($tripId));
$trip = $st->fetch();

if (!$trip) {
    json_out(array('error' => 'Рейс не найден'), 404);
}

// 2. Доли клиентов в стоимости рейса (вес, объём, сумма)
$shares = calc_share($tripId);

// 3. Количество грузовых записей по каждому клиенту
$st = db()->prepare(
    "SELECT c.client_id, COUNT(*) AS cargo_count
     FROM cargo c
     WHERE c.trip_id = ?
     GROUP BY c.client_id"
);
$st->execute(array($tripId));
$cargoCounts = array();
foreach ($st->fetchAll() as $row) {
    $cargoCounts[(int)$row['client_id']] = (int)$row['cargo_count'];
}

$clients = array();
foreach ($shares as $clientId => $share) {
    $clients[] = array(
        'client_id' => $clientId,
        'name' => $share['name'],
        'cargo_count' => isset($cargoCounts[$clientId]) ? $cargoCounts[$clientId] : 0,
        'weight_kg' => (float)$share['weight_kg'],
        'volume_m3' => (float)$share['volume_m3'],
        'share' => round((float)$share['share'], 6),
        'amount' => number_format((float)$share['amount'], 2, '.', ''),
    );
}

// Сортировка по имени клиента (как было раньше)
usort($clients, function ($a, $b) {
    return strcmp($a['name'], $b['name']);
});

$trip['clients'] = $clients;

json_out($trip);
