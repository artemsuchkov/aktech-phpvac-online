<?php

/**
 * Счета клиентов за месяц: расчёт по объёму, предпросмотр и применение.
 *
 * @spec REQ-BILL-01 REQ-BILL-02 REQ-BILL-03 REQ-BILL-04 REQ-BILL-05 REQ-BILL-06
 *       REQ-BILL-07 REQ-BILL-08 REQ-BILL-09 REQ-BILL-10 REQ-DATA-02 REQ-DATA-03
 *
 * Единственный источник правила деления — lib/split.php. Предпросмотр и
 * применение используют один и тот же план периода, поэтому экран «было/стало»
 * и фактическая запись не могут разойтись.
 */

/**
 * Проверка формата периода YYYY-MM.
 *
 * @spec REQ-API-PREV-03 REQ-API-APPLY-04
 */
function billing_period_valid($period): bool
{
    return is_string($period) && preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) === 1;
}

/**
 * Расчёт периода по новому правилу, без обращения к счетам.
 *
 * @spec REQ-BILL-02 REQ-BILL-03 REQ-SPLIT-01
 *
 * @return array{clients: array, fallback_trips: array}
 */
function billing_compute_period(string $period): array
{
    $db = db();

    $st = $db->prepare("SELECT id, number, cost FROM trips
        WHERE departure_date LIKE ? AND status <> 'cancelled'
        ORDER BY departure_date, id");
    $st->execute(array($period . '%'));
    $trips = $st->fetchAll();

    $st = $db->prepare('SELECT c.trip_id, c.client_id, cl.name,
            SUM(c.weight_kg) AS weight_kg,
            SUM(COALESCE(c.volume_m3, 0)) AS volume_m3
        FROM cargo c
        JOIN clients cl ON cl.id = c.client_id
        JOIN trips t ON t.id = c.trip_id
        WHERE t.departure_date LIKE ? AND t.status <> \'cancelled\'
        GROUP BY c.trip_id, c.client_id, cl.name
        ORDER BY c.trip_id, c.client_id');
    $st->execute(array($period . '%'));

    $cargoByTrip = array();
    foreach ($st->fetchAll() as $row) {
        $cargoByTrip[(int)$row['trip_id']][] = $row;
    }

    $clients = array();
    $fallbackTrips = array();

    foreach ($trips as $trip) {
        $tripId = (int)$trip['id'];
        $rows = $cargoByTrip[$tripId] ?? array();
        if (!$rows) {
            continue;
        }

        $input = array();
        foreach ($rows as $row) {
            $input[] = array(
                'client_id' => (int)$row['client_id'],
                'volume_m3' => $row['volume_m3'],
            );
        }

        $costKop = (int)round(((float)$trip['cost']) * 100);
        $split = split_cost_by_volume($input, $costKop);

        if ($split['fallback'] === 'equal') {
            $fallbackTrips[] = array(
                'trip_id' => $tripId,
                'number' => $trip['number'],
                'reason' => 'equal',
            );
        }

        foreach ($split['clients'] as $index => $client) {
            $clientId = (int)$client['client_id'];
            if (!isset($clients[$clientId])) {
                $clients[$clientId] = array(
                    'client_id' => $clientId,
                    'name' => $rows[$index]['name'],
                    'trips' => array(),
                    'amount_kop' => 0,
                );
            }
            $clients[$clientId]['trips'][$tripId] = (int)$client['amount_kop'];
            $clients[$clientId]['amount_kop'] += (int)$client['amount_kop'];
        }
    }

    ksort($clients);

    return array('clients' => $clients, 'fallback_trips' => $fallbackTrips);
}

/**
 * Сравнение строк счёта с ожидаемым набором рейсов.
 *
 * @spec REQ-BILL-06 REQ-API-APPLY-06
 */
function billing_lines_differ(int $invoiceId, array $expected): bool
{
    $st = db()->prepare('SELECT trip_id, amount FROM invoice_lines WHERE invoice_id = ?');
    $st->execute(array($invoiceId));

    $actual = array();
    foreach ($st->fetchAll() as $line) {
        $tripId = (int)$line['trip_id'];
        $actual[$tripId] = ($actual[$tripId] ?? 0) + (int)round((float)$line['amount'] * 100);
    }

    ksort($actual);
    ksort($expected);

    if (array_keys($actual) !== array_keys($expected)) {
        return true;
    }
    foreach ($expected as $tripId => $kopecks) {
        if ($actual[$tripId] !== $kopecks) {
            return true;
        }
    }

    return false;
}

/**
 * План периода: что было, что станет, что изменится. Только чтение.
 *
 * @spec REQ-API-PREV-01 REQ-API-PREV-04 REQ-API-PREV-05 REQ-API-PREV-06 REQ-API-PREV-07
 */
function billing_plan(string $period): array
{
    $db = db();
    $computed = billing_compute_period($period);

    $st = $db->prepare('SELECT i.*, cl.name
        FROM invoices i
        JOIN clients cl ON cl.id = i.client_id
        WHERE i.period = ?
        ORDER BY i.client_id');
    $st->execute(array($period));

    $invoices = array();
    foreach ($st->fetchAll() as $invoice) {
        $invoices[(int)$invoice['client_id']] = $invoice;
    }

    $clientIds = array_keys($invoices);
    foreach (array_keys($computed['clients']) as $clientId) {
        if (!in_array($clientId, $clientIds, true)) {
            $clientIds[] = $clientId;
        }
    }
    sort($clientIds);

    $rows = array();
    $totalBefore = 0;
    $totalAfter = 0;
    $willCreate = 0;
    $willUpdate = 0;
    $unchanged = 0;
    $willResetExport = array();

    foreach ($clientIds as $clientId) {
        $invoice = $invoices[$clientId] ?? null;
        $entry = $computed['clients'][$clientId] ?? null;

        $trips = $entry['trips'] ?? array();
        $afterKop = (int)($entry['amount_kop'] ?? 0);
        $beforeKop = $invoice !== null ? (int)round(((float)$invoice['total']) * 100) : 0;

        $changed = $invoice === null
            || $beforeKop !== $afterKop
            || billing_lines_differ((int)$invoice['id'], $trips);

        $exportReset = $changed && $invoice !== null && !empty($invoice['exported_at']);

        if ($invoice === null) {
            $willCreate++;
        } elseif ($changed) {
            $willUpdate++;
        } else {
            $unchanged++;
        }

        if ($exportReset) {
            $willResetExport[] = (int)$invoice['id'];
        }

        $totalBefore += $beforeKop;
        $totalAfter += $afterKop;

        $rows[] = array(
            'client_id' => (int)$clientId,
            'name' => $entry['name'] ?? $invoice['name'],
            'invoice_id' => $invoice !== null ? (int)$invoice['id'] : null,
            'status' => $invoice['status'] ?? null,
            'sent_at' => $invoice['sent_at'] ?? null,
            'exported_at' => $invoice['exported_at'] ?? null,
            'before' => split_money($beforeKop),
            'after' => split_money($afterKop),
            'diff' => split_money($afterKop - $beforeKop),
            'trips_count' => count($trips),
            'changed' => $changed,
            'export_reset' => $exportReset,
            '_before_kop' => $beforeKop,
            '_after_kop' => $afterKop,
            '_trips' => $trips,
        );
    }

    sort($willResetExport);

    return array(
        'period' => $period,
        'clients' => $rows,
        'total_before' => split_money($totalBefore),
        'total_after' => split_money($totalAfter),
        'total_diff' => split_money($totalAfter - $totalBefore),
        'will_create' => $willCreate,
        'will_update' => $willUpdate,
        'unchanged' => $unchanged,
        'will_reset_export' => $willResetExport,
        'fallback_trips' => $computed['fallback_trips'],
    );
}

/**
 * Предпросмотр периода. Ничего не пишет в БД.
 *
 * @spec REQ-API-PREV-01 REQ-API-PREV-02
 */
function billing_preview(string $period): array
{
    $plan = billing_plan($period);

    $plan['clients'] = array_map(static function (array $row): array {
        unset($row['_before_kop'], $row['_after_kop'], $row['_trips']);
        return $row;
    }, $plan['clients']);

    return $plan;
}

/**
 * Пересоздание строк счёта по ожидаемому набору рейсов.
 *
 * @spec REQ-BILL-05 REQ-BILL-09
 */
function billing_replace_lines(int $invoiceId, array $trips): void
{
    $db = db();
    $db->prepare('DELETE FROM invoice_lines WHERE invoice_id = ?')->execute(array($invoiceId));

    if (!$trips) {
        return;
    }

    ksort($trips);
    $insert = $db->prepare('INSERT INTO invoice_lines (invoice_id, trip_id, amount) VALUES (?, ?, ?)');
    foreach ($trips as $tripId => $kopecks) {
        $insert->execute(array($invoiceId, (int)$tripId, $kopecks / 100));
    }
}

/**
 * Применение периода: создать недостающие счета, пересчитать существующие.
 *
 * @spec REQ-BILL-04 REQ-BILL-05 REQ-BILL-06 REQ-BILL-07 REQ-BILL-08 REQ-API-APPLY-02 REQ-API-APPLY-03
 */
function billing_apply(string $period): array
{
    $db = db();
    $plan = null;
    $created = 0;
    $updated = 0;
    $unchanged = 0;
    $exportReset = array();

    $db->beginTransaction();
    try {
        $plan = billing_plan($period);

        $insertInvoice = $db->prepare("INSERT INTO invoices (client_id, period, status, total, created_at)
            VALUES (?, ?, 'draft', ?, datetime('now', 'localtime'))");
        $updateTotal = $db->prepare('UPDATE invoices SET total = ? WHERE id = ?');
        $resetExport = $db->prepare('UPDATE invoices SET exported_at = NULL WHERE id = ?');

        foreach ($plan['clients'] as $row) {
            $trips = $row['_trips'];
            $afterKop = $row['_after_kop'];

            if ($row['invoice_id'] === null) {
                $insertInvoice->execute(array($row['client_id'], $period, $afterKop / 100));
                $invoiceId = (int)$db->lastInsertId();
                billing_replace_lines($invoiceId, $trips);
                $created++;
                continue;
            }

            if (!$row['changed']) {
                $unchanged++;
                continue;
            }

            $invoiceId = (int)$row['invoice_id'];
            $updateTotal->execute(array($afterKop / 100, $invoiceId));
            billing_replace_lines($invoiceId, $trips);
            $updated++;

            if ($row['export_reset']) {
                $resetExport->execute(array($invoiceId));
                $exportReset[] = $invoiceId;
            }
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    sort($exportReset);
    $after = billing_preview($period);

    return array(
        'period' => $period,
        'created' => $created,
        'updated' => $updated,
        'unchanged' => $unchanged,
        'export_reset' => $exportReset,
        'total_before' => $plan['total_before'],
        'total_after' => $plan['total_after'],
        'clients' => $after['clients'],
    );
}

/**
 * Совместимость с кнопкой «Сформировать счета за месяц».
 *
 * @spec REQ-COMPAT-03 REQ-BILL-01
 */
function billing_run_period($period)
{
    $result = billing_apply((string)$period);
    return array('created' => $result['created'], 'updated' => $result['updated']);
}

/**
 * Совместимая обёртка над новым движком.
 *
 * @deprecated используйте trip_split() — обёртка оставлена для старых вызовов.
 * @spec REQ-DATA-03
 */
function calc_share($trip_id)
{
    $split = trip_split((int)$trip_id);
    if ($split === null) {
        return array();
    }

    $result = array();
    foreach ($split['clients'] as $client) {
        $result[$client['client_id']] = array(
            'name' => $client['name'],
            'weight_kg' => $client['weight_kg'],
            'volume_m3' => $client['volume_m3'],
            'cargo_count' => $client['cargo_count'],
            'share' => $client['share'],
            'percent' => $client['percent'],
            'amount' => (float)$client['amount'],
        );
    }

    return $result;
}
