<?php

/**
 * Делит сумму $total на части пропорционально $weights так,
 * чтобы сумма частей точно равнялась $total (до копейки).
 *
 * Используется метод наибольших остатков: каждому достаётся целое число
 * копеек, а «потерянные» при делении копейки раздаются по одной тем,
 * у кого дробный остаток больше. При равенстве остатков приоритет
 * у меньшего ключа (client_id) — так результат детерминирован.
 *
 * @param float            $total   Сумма в рублях.
 * @param array<int,float> $weights Веса: client_id => вес.
 * @return array<int,float>         Суммы в рублях: client_id => сумма.
 */
function split_money($total, array $weights)
{
    $result = array();
    if (!$weights) {
        return $result;
    }

    $total_cents = (int) round($total * 100);
    $sign = $total_cents < 0 ? -1 : 1; // корректно работаем и со скидками
    $total_cents = abs($total_cents);

    $weight_sum = 0.0;
    foreach ($weights as $w) {
        $weight_sum += (float)$w;
    }
    if ($weight_sum <= 0) {
        // Вырожденный случай (все веса нулевые): делим поровну,
        // чтобы сумма частей всё равно совпала с $total.
        $weights = array_fill_keys(array_keys($weights), 1.0);
        $weight_sum = (float)count($weights);
    }

    $parts = array();
    $assigned = 0;
    foreach ($weights as $key => $w) {
        $exact = $total_cents * (float)$w / $weight_sum;
        // +1e-9 защищает от 2.9999999999 из-за двоичной арифметики
        $floor = (int) floor($exact + 1e-9);
        $parts[$key] = array('cents' => $floor, 'frac' => $exact - $floor);
        $assigned += $floor;
    }

    // Раскидываем «потерянные» копейки по наибольшим остаткам.
    $left = max(0, $total_cents - $assigned);

    $keys = array_keys($parts);
    usort($keys, function ($a, $b) use ($parts) {
        $cmp = $parts[$b]['frac'] <=> $parts[$a]['frac'];
        return $cmp !== 0 ? $cmp : ($a <=> $b);
    });

    $n = count($keys);
    for ($i = 0; $i < $left; $i++) {
        $parts[$keys[$i % $n]]['cents']++;
    }

    foreach ($parts as $key => $p) {
        $result[$key] = $sign * $p['cents'] / 100;
    }

    return $result;
}

/**
 * Доли клиентов в стоимости рейса.
 *
 * Стоимость рейса делится между клиентами пропорционально весу и объёму
 * их груза. Суммы округляются методом наибольших остатков, поэтому сумма
 * amount и сумма amount_volume точно равны стоимости рейса (до копейки).
 * Возвращает [client_id => [name, weight_kg, share, amount, volume_m3, share_volume, amount_volume]],
 * share: доля от 0 до 1.
 */
function calc_share($trip_id)
{
    $trip_id = (int)$trip_id;
    $trip = db()->query("SELECT cost FROM trips WHERE id = $trip_id")->fetch();

    $rows = db()->query("SELECT c.client_id, cl.name, SUM(c.weight_kg) AS weight_kg, SUM(c.volume_m3) AS volume_m3
        FROM cargo c
        JOIN clients cl ON cl.id = c.client_id
        WHERE c.trip_id = $trip_id
        GROUP BY c.client_id, cl.name")->fetchAll();

    $weight_weights = array();
    $volume_weights = array();
    foreach ($rows as $row) {
        $client_id = (int)$row['client_id'];
        $weight_weights[$client_id] = (float)$row['weight_kg'];
        $volume_weights[$client_id] = (float)$row['volume_m3'];
    }

    $total_weight = array_sum($weight_weights);
    $total_volume = array_sum($volume_weights);

    $amounts = split_money($trip['cost'], $weight_weights);
    // Если объём нигде не задан, делим по весу, иначе итог по объёму был бы нулевым.
    $amounts_volume = $total_volume > 0
        ? split_money($trip['cost'], $volume_weights)
        : $amounts;

    $result = array();
    foreach ($rows as $row) {
        $client_id = (int)$row['client_id'];
        $result[$client_id] = array(
            'name' => $row['name'],
            'weight_kg' => $row['weight_kg'],
            'share' => $total_weight > 0 ? $row['weight_kg'] / $total_weight : 0,
            'amount' => $amounts[$client_id],
            'volume_m3' => $row['volume_m3'],
            'share_volume' => $total_volume > 0 ? $row['volume_m3'] / $total_volume : 0,
            'amount_volume' => $amounts_volume[$client_id],
        );
    }

    return $result;
}

/**
 * Сформировать счета клиентов за месяц.
 *
 * Для каждого клиента берутся рейсы месяца (по дате отправления, кроме отменённых) и его доля в каждом из них.
 * Если счёт за месяц уже есть, его строки пересчитываются заново.
 */
function billing_run_period($period)
{
    $db = db();
    $created = 0;
    $updated = 0;

    $db->beginTransaction();
    foreach (get_clients() as $client) {
        $trips = $db->query("SELECT DISTINCT t.id FROM trips t
            JOIN cargo c ON c.trip_id = t.id
            WHERE c.client_id = {$client['id']}
              AND t.departure_date LIKE '{$period}%'
              AND t.status <> 'cancelled'
            ORDER BY t.departure_date")->fetchAll(PDO::FETCH_COLUMN);
        if (!$trips) {
            continue;
        }

        $invoice = $db->query("SELECT * FROM invoices WHERE client_id = {$client['id']} AND period = '{$period}'")->fetch();
        if ($invoice) {
            $invoice_id = $invoice['id'];
            $db->exec("DELETE FROM invoice_lines WHERE invoice_id = $invoice_id");
            $updated++;
        } else {
            $db->exec("INSERT INTO invoices (client_id, period, status, total, created_at)
                VALUES ({$client['id']}, '{$period}', 'draft', 0, datetime('now', 'localtime'))");
            $invoice_id = $db->lastInsertId();
            $created++;
        }

        $total = 0;
        foreach ($trips as $trip_id) {
            $shares = calc_share($trip_id);
            $amount = $shares[$client['id']]['amount'];
            $db->exec("INSERT INTO invoice_lines (invoice_id, trip_id, amount) VALUES ($invoice_id, $trip_id, $amount)");
            $total += $amount;
        }
        $total = round($total, 2);
        $db->exec("UPDATE invoices SET total = $total WHERE id = $invoice_id");
    }
    $db->commit();

    return array('created' => $created, 'updated' => $updated);
}
