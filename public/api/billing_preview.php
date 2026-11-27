<?php

/**
 * Предпросмотр счетов периода: что изменится по новому правилу.
 *
 * @spec REQ-API-PREV-01 REQ-API-PREV-02 REQ-API-PREV-03 REQ-API-PREV-04
 *       REQ-API-PREV-05 REQ-API-PREV-06 REQ-API-PREV-07
 *
 * GET /api/billing_preview.php?period=2026-10
 * Метод ничего не пишет в базу.
 */

require __DIR__ . '/../../lib/bootstrap.php';

ini_set('display_errors', '0');

$period = isset($_GET['period']) ? $_GET['period'] : null;

if (!billing_period_valid($period)) {
    json_out(array(
        'error' => 'invalid_period',
        'message' => 'Период должен быть в формате YYYY-MM',
    ), 400);
}

try {
    $preview = billing_preview($period);
} catch (Throwable $e) {
    error_log('billing_preview.php: ' . $e->getMessage());
    json_out(array(
        'error' => 'internal_error',
        'message' => 'Не удалось рассчитать предпросмотр счетов',
    ), 500);
}

json_out($preview);
