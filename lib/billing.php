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
 * Строки счёта в виде [trip_id => amount].
 */
function invoice_lines_map($invoice_id)
{
    $st = db()->prepare("SELECT trip_id, amount FROM invoice_lines WHERE invoice_id = ? ORDER BY trip_id");
    $st->execute(array((int)$invoice_id));

    $map = array();
    foreach ($st->fetchAll() as $row) {
        $map[(int)$row['trip_id']] = (float)$row['amount'];
    }
    return $map;
}

/**
 * Совпадают ли строки счетов с точностью до копейки.
 */
function billing_lines_equal(array $a, array $b)
{
    if (count($a) !== count($b)) {
        return false;
    }
    foreach ($a as $trip_id => $amount) {
        if (!array_key_exists($trip_id, $b) || abs($amount - $b[$trip_id]) > 0.004) {
            return false;
        }
    }
    return true;
}

/**
 * Денежное значение в формате JSON: строка с двумя знаками после точки.
 */
function billing_money_str($x)
{
    return number_format((float)$x, 2, '.', '');
}

/**
 * Данные для формирования счетов за период по новому правилу (calc_share).
 *
 * Новое правило: стоимость рейса делится между клиентами пропорционально
 * объёму груза (amount_volume); если объём нигде не задан — пропорционально
 * весу. Суммы округляются методом наибольших остатков, поэтому сумма долей
 * по рейсу точно равна его стоимости.
 *
 * Возвращает список клиентов, которых касается период: у кого есть рейсы месяца
 * (по дате отправления, кроме отменённых) и/или уже есть счёт за этот период.
 * Для каждого клиента: client_id, name, invoice_id (null, если счёта нет),
 * before (текущая сумма счёта), after (сумма по новому расчёту),
 * lines ([trip_id => amount] — как должны выглядеть строки счёта).
 */
function billing_period_data($period)
{
    $db = db();
    $rows = array();

    $trips_st = $db->prepare("SELECT DISTINCT t.id FROM trips t
        JOIN cargo c ON c.trip_id = t.id
        WHERE c.client_id = ?
          AND t.departure_date LIKE ?
          AND t.status <> 'cancelled'
        ORDER BY t.departure_date, t.id");

    foreach (get_clients() as $client) {
        $client_id = (int)$client['id'];
        $trips_st->execute(array($client_id, $period . '%'));
        $trips = $trips_st->fetchAll(PDO::FETCH_COLUMN);
        if (!$trips) {
            continue;
        }

        $lines = array();
        $after = 0.0;
        foreach ($trips as $trip_id) {
            $trip_id = (int)$trip_id;
            $shares = calc_share($trip_id);
            if (!isset($shares[$client_id])) {
                continue;
            }
            $amount = round((float)$shares[$client_id]['amount_volume'], 2);
            $lines[$trip_id] = $amount;
            $after += $amount;
        }

        $rows[$client_id] = array(
            'client_id' => $client_id,
            'name' => $client['name'],
            'invoice_id' => null,
            'before' => 0.0,
            'after' => round($after, 2),
            'lines' => $lines,
        );
    }

    $inv_st = $db->prepare("SELECT i.id, i.client_id, i.total, cl.name
        FROM invoices i
        JOIN clients cl ON cl.id = i.client_id
        WHERE i.period = ?
        ORDER BY cl.name, i.id");
    $inv_st->execute(array($period));

    foreach ($inv_st->fetchAll() as $invoice) {
        $client_id = (int)$invoice['client_id'];
        if (isset($rows[$client_id])) {
            $rows[$client_id]['invoice_id'] = (int)$invoice['id'];
            $rows[$client_id]['before'] = round((float)$invoice['total'], 2);
            $rows[$client_id]['name'] = $invoice['name'];
        } else {
            // Счёт есть, а рейсов в периоде нет — пересчёт обнулит его.
            $rows[$client_id] = array(
                'client_id' => $client_id,
                'name' => $invoice['name'],
                'invoice_id' => (int)$invoice['id'],
                'before' => round((float)$invoice['total'], 2),
                'after' => 0.0,
                'lines' => array(),
            );
        }
    }

    uasort($rows, function ($a, $b) {
        return strcmp($a['name'], $b['name']);
    });

    return array_values($rows);
}

/**
 * Предпросмотр формирования счетов за период. Ничего не пишет в базу.
 *
 * Возвращает период, список клиентов с суммами «было / станет / изменение»
 * и итоги по периоду. Суммы — строки с двумя знаками после точки.
 */
function billing_preview_period($period)
{
    $clients = array();
    $total_before = 0.0;
    $total_after = 0.0;

    foreach (billing_period_data($period) as $row) {
        $total_before += $row['before'];
        $total_after += $row['after'];
        $clients[] = array(
            'client_id' => $row['client_id'],
            'name' => $row['name'],
            'invoice_id' => $row['invoice_id'],
            'before' => billing_money_str($row['before']),
            'after' => billing_money_str($row['after']),
            'diff' => billing_money_str($row['after'] - $row['before']),
        );
    }

    return array(
        'period' => $period,
        'clients' => $clients,
        'total_before' => billing_money_str($total_before),
        'total_after' => billing_money_str($total_after),
    );
}

/**
 * Применить формирование счетов за период.
 *
 * Создаёт недостающие счета, пересчитывает существующие (строки и итог).
 * Идемпотентен: повторный вызов с тем же периодом ничего не меняет и не
 * создаёт дублей. Статус, даты отправки и выгрузки существующих счетов
 * не затрагиваются.
 *
 * Возвращает счётчики created/updated/unchanged, итоги до и после,
 * а также список клиентов с действием по каждому.
 */
function billing_apply_period($period)
{
    $db = db();
    $created = 0;
    $updated = 0;
    $unchanged = 0;
    $total_before = 0.0;
    $total_after = 0.0;
    $clients = array();

    $db->beginTransaction();
    try {
        foreach (billing_period_data($period) as $row) {
            $before = $row['before'];
            $after = $row['after'];
            $lines = $row['lines'];
            $invoice_id = $row['invoice_id'];

            $total_before += $before;
            $total_after += $after;

            if ($invoice_id === null) {
                if (!$lines) {
                    continue;
                }
                $st = $db->prepare("INSERT INTO invoices (client_id, period, status, total, created_at)
                    VALUES (?, ?, 'draft', ?, datetime('now', 'localtime'))");
                $st->execute(array($row['client_id'], $period, $after));
                $invoice_id = (int)$db->lastInsertId();
                $action = 'created';
                $created++;
            } else {
                $existing = invoice_lines_map($invoice_id);
                if (billing_lines_equal($existing, $lines) && abs($before - $after) <= 0.004) {
                    $unchanged++;
                    $clients[] = array(
                        'client_id' => $row['client_id'],
                        'name' => $row['name'],
                        'invoice_id' => $invoice_id,
                        'action' => 'unchanged',
                        'before' => billing_money_str($before),
                        'after' => billing_money_str($after),
                        'diff' => billing_money_str($after - $before),
                    );
                    continue;
                }
                $db->prepare("DELETE FROM invoice_lines WHERE invoice_id = ?")->execute(array($invoice_id));
                $action = 'updated';
                $updated++;
            }

            $line_st = $db->prepare("INSERT INTO invoice_lines (invoice_id, trip_id, amount) VALUES (?, ?, ?)");
            foreach ($lines as $trip_id => $amount) {
                $line_st->execute(array($invoice_id, $trip_id, $amount));
            }
            $db->prepare("UPDATE invoices SET total = ? WHERE id = ?")->execute(array($after, $invoice_id));

            $clients[] = array(
                'client_id' => $row['client_id'],
                'name' => $row['name'],
                'invoice_id' => $invoice_id,
                'action' => $action,
                'before' => billing_money_str($before),
                'after' => billing_money_str($after),
                'diff' => billing_money_str($after - $before),
            );
        }
        $db->commit();
    } catch (Exception $e) {
        $db->rollBack();
        throw $e;
    }

    return array(
        'period' => $period,
        'created' => $created,
        'updated' => $updated,
        'unchanged' => $unchanged,
        'total_before' => billing_money_str($total_before),
        'total_after' => billing_money_str($total_after),
        'clients' => $clients,
    );
}

/**
 * Сформировать счета клиентов за месяц.
 *
 * Оставлено для страницы billing_run.php: выполняет то же, что и
 * billing_apply_period(), но возвращает только счётчики.
 */
function billing_run_period($period)
{
    $result = billing_apply_period($period);

    return array('created' => $result['created'], 'updated' => $result['updated']);
}
