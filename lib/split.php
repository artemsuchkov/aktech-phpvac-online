<?php

/**
 * Ядро распределения стоимости рейса по объёму груза.
 *
 * @spec REQ-SPLIT-01 REQ-SPLIT-02 REQ-SPLIT-03 REQ-SPLIT-04 REQ-SPLIT-05 REQ-SPLIT-06 REQ-SPLIT-07 REQ-SPLIT-08
 *
 * Правила (раздел 5 спецификации plans/spec-volume-split.md):
 *  - стоимость рейса делится пропорционально объёму груза клиентов;
 *  - все вычисления идут в целых единицах: копейки и 10^-6 м³;
 *  - неделимый остаток распределяется методом наибольших остатков;
 *  - при равенстве остатков преимущество у клиента с меньшим client_id;
 *  - объём NULL или 0 считается нулевым;
 *  - если суммарный объём рейса нулевой, стоимость делится поровну (fallback = equal);
 *  - проценты считаются в десятых долях процента и в сумме дают ровно 100.0.
 */

/** Масштаб объёма: 1 м³ = 1 000 000 целых единиц. */
const SPLIT_VOLUME_SCALE = 1000000;

/** Проценты считаются в десятых долях процента. */
const SPLIT_PERCENT_SCALE = 1000;

/**
 * Объём в целых единицах 10^-6 м³. Отрицательные значения приводятся к нулю.
 *
 * @spec REQ-SPLIT-04 REQ-SPLIT-08
 */
function split_volume_scaled($volumeM3): int
{
    $scaled = (int)round(((float)$volumeM3) * SPLIT_VOLUME_SCALE);
    return $scaled > 0 ? $scaled : 0;
}

/**
 * Деньги в копейках → строка с двумя знаками и точкой. Без float-арифметики.
 *
 * @spec REQ-API-SPLIT-04
 */
function split_money(int $kopecks): string
{
    $sign = $kopecks < 0 ? '-' : '';
    $abs = abs($kopecks);
    return $sign . intdiv($abs, 100) . '.' . str_pad((string)($abs % 100), 2, '0', STR_PAD_LEFT);
}

/**
 * Число для JSON: целое значение отдаётся как int, дробное — как float.
 *
 * @spec REQ-API-SPLIT-04
 */
function split_number($value, int $decimals = 6)
{
    $value = round((float)$value, $decimals);
    if ($value == (int)$value) {
        return (int)$value;
    }
    return $value;
}

/**
 * Распределение неделимого остатка по наибольшим остаткам.
 *
 * @spec REQ-SPLIT-02 REQ-SPLIT-03
 *
 * @param array $bases    целые части по индексам
 * @param array $rems     остатки (числители дробных частей) по индексам
 * @param int   $leftover сколько единиц осталось раздать
 * @param array $order    индексы в порядке приоритета при равенстве (возрастание client_id)
 * @return array обновлённые bases
 */
function distribute_remainder(array $bases, array $rems, int $leftover, array $order = array()): array
{
    if ($leftover <= 0) {
        return $bases;
    }

    if (!$order) {
        $order = array_keys($bases);
    }
    $position = array_flip($order);

    $indexes = array_keys($bases);
    usort($indexes, static function ($a, $b) use ($rems, $position) {
        $byRemainder = ($rems[$b] ?? 0) <=> ($rems[$a] ?? 0);
        if ($byRemainder !== 0) {
            return $byRemainder;
        }
        return ($position[$a] ?? $a) <=> ($position[$b] ?? $b);
    });

    $leftover = min($leftover, count($indexes));
    for ($i = 0; $i < $leftover; $i++) {
        $bases[$indexes[$i]]++;
    }

    return $bases;
}

/**
 * Пропорциональное деление целого числа по целым весам.
 *
 * @spec REQ-SPLIT-02 REQ-SPLIT-08
 *
 * @param int   $total     что делим (копейки или десятые процента)
 * @param array $weights   веса по индексам (масштабированные объёмы)
 * @param int   $weightSum сумма весов, больше нуля
 * @return array целые части по индексам, сумма ровно $total
 */
function split_proportional(int $total, array $weights, int $weightSum): array
{
    if ($weightSum <= 0) {
        return array_fill_keys(array_keys($weights), 0);
    }

    $bases = array();
    $rems = array();
    $assigned = 0;

    foreach ($weights as $index => $weight) {
        $numerator = $total * $weight;
        $bases[$index] = intdiv($numerator, $weightSum);
        $rems[$index] = $numerator % $weightSum;
        $assigned += $bases[$index];
    }

    return distribute_remainder($bases, $rems, $total - $assigned, array_keys($weights));
}

/**
 * Деление на равные части: первые $left индексы получают на единицу больше.
 *
 * @spec REQ-SPLIT-05 REQ-SPLIT-03
 */
function split_equally(int $total, int $parts): array
{
    if ($parts <= 0) {
        return array();
    }

    $base = intdiv($total, $parts);
    $left = $total - $base * $parts;

    $result = array();
    for ($i = 0; $i < $parts; $i++) {
        $result[$i] = $base + ($i < $left ? 1 : 0);
    }

    return $result;
}

/**
 * Чистое ядро: делит стоимость по объёмам клиентов.
 *
 * @spec REQ-SPLIT-01 REQ-SPLIT-05 REQ-SPLIT-06 REQ-SPLIT-07
 *
 * @param array $clients список ['client_id' => int, 'volume_m3' => float|null],
 *                       уже упорядоченный по возрастанию client_id
 * @param int   $costKop стоимость рейса в копейках
 * @return array{fallback: string|null, clients: array}
 */
function split_cost_by_volume(array $clients, int $costKop): array
{
    $clients = array_values($clients);
    $count = count($clients);

    if ($count === 0) {
        return array('fallback' => 'empty', 'clients' => array());
    }

    if ($costKop < 0) {
        $costKop = 0;
    }

    $scaled = array();
    $volumeSum = 0;
    foreach ($clients as $index => $client) {
        $scaled[$index] = split_volume_scaled($client['volume_m3'] ?? 0);
        $volumeSum += $scaled[$index];
    }

    if ($volumeSum > 0) {
        $fallback = null;
        $amounts = split_proportional($costKop, $scaled, $volumeSum);
        $percents = split_proportional(SPLIT_PERCENT_SCALE, $scaled, $volumeSum);
    } else {
        $fallback = 'equal';
        $amounts = split_equally($costKop, $count);
        $percents = split_equally(SPLIT_PERCENT_SCALE, $count);
    }

    $result = array();
    foreach ($clients as $index => $client) {
        $percent = $percents[$index] / 10;
        $result[] = array(
            'client_id' => (int)$client['client_id'],
            'volume_m3' => split_number($client['volume_m3'] ?? 0, 6),
            'percent' => (float)$percent,
            'share' => (float)($percent / 100),
            'amount_kop' => (int)$amounts[$index],
        );
    }

    return array('fallback' => $fallback, 'clients' => $result);
}

/**
 * Доли рейса для карточки рейса и API.
 *
 * @spec REQ-SPLIT-01 REQ-API-SPLIT-01 REQ-API-SPLIT-06
 *
 * @return array|null null, если рейс не найден
 */
function trip_split(int $tripId): ?array
{
    $db = db();

    $st = $db->prepare('SELECT id, number, departure_date, vehicle_plate, status, cost
        FROM trips WHERE id = ?');
    $st->execute(array($tripId));
    $trip = $st->fetch();
    if (!$trip) {
        return null;
    }

    $st = $db->prepare('SELECT c.client_id, cl.name,
            COUNT(*) AS cargo_count,
            SUM(c.weight_kg) AS weight_kg,
            SUM(COALESCE(c.volume_m3, 0)) AS volume_m3
        FROM cargo c
        JOIN clients cl ON cl.id = c.client_id
        WHERE c.trip_id = ?
        GROUP BY c.client_id, cl.name
        ORDER BY c.client_id');
    $st->execute(array($tripId));
    $rows = $st->fetchAll();

    $clients = array();
    foreach ($rows as $row) {
        $clients[] = array(
            'client_id' => (int)$row['client_id'],
            'volume_m3' => $row['volume_m3'],
        );
    }

    $costKop = (int)round(((float)$trip['cost']) * 100);
    $split = split_cost_by_volume($clients, $costKop);

    $resultClients = array();
    $weightTotal = 0.0;
    $volumeTotal = 0.0;
    $amountTotal = 0;
    $rowsById = array();
    foreach ($rows as $row) {
        $rowsById[(int)$row['client_id']] = $row;
    }

    foreach ($split['clients'] as $client) {
        $row = $rowsById[$client['client_id']];
        $weightTotal += (float)$row['weight_kg'];
        $volumeTotal += (float)$row['volume_m3'];
        $amountTotal += $client['amount_kop'];

        $resultClients[] = array(
            'client_id' => $client['client_id'],
            'name' => $row['name'],
            'cargo_count' => (int)$row['cargo_count'],
            'weight_kg' => split_number($row['weight_kg'], 3),
            'volume_m3' => split_number($row['volume_m3'], 6),
            'share' => $client['share'],
            'percent' => $client['percent'],
            'amount' => split_money($client['amount_kop']),
        );
    }

    return array(
        'trip_id' => (int)$trip['id'],
        'number' => $trip['number'],
        'departure_date' => $trip['departure_date'],
        'vehicle_plate' => $trip['vehicle_plate'],
        'status' => $trip['status'],
        'cost' => split_money($costKop),
        'weight_total_kg' => split_number($weightTotal, 3),
        'volume_total_m3' => split_number($volumeTotal, 6),
        'clients_count' => count($resultClients),
        'fallback' => $split['fallback'],
        'clients' => $resultClients,
        'total_amount' => split_money($amountTotal),
        'difference' => split_money($costKop - $amountTotal),
    );
}
