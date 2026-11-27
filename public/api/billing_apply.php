<?php

/**
 * Применение пересчёта счетов периода.
 *
 * @spec REQ-API-APPLY-01 REQ-API-APPLY-02 REQ-API-APPLY-03 REQ-API-APPLY-04
 *       REQ-API-APPLY-05 REQ-API-APPLY-06 REQ-BILL-04 REQ-BILL-07
 *
 * POST /api/billing_apply.php (period=2026-10)
 * Повторный вызов с тем же периодом не меняет данные и не создаёт дублей.
 */

require __DIR__ . '/../../lib/bootstrap.php';

ini_set('display_errors', '0');

if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    json_out(array(
        'error' => 'method_not_allowed',
        'message' => 'Метод должен быть POST',
    ), 405);
}

$period = null;
if (isset($_POST['period'])) {
    $period = $_POST['period'];
} elseif (isset($_GET['period'])) {
    $period = $_GET['period'];
}

if (!billing_period_valid($period)) {
    json_out(array(
        'error' => 'invalid_period',
        'message' => 'Период должен быть в формате YYYY-MM',
    ), 400);
}

try {
    $result = billing_apply($period);
} catch (Throwable $e) {
    error_log('billing_apply.php: ' . $e->getMessage());
    json_out(array(
        'error' => 'internal_error',
        'message' => 'Не удалось применить пересчёт счетов',
    ), 500);
}

json_out($result);
