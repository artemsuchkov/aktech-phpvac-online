<?php

/**
 * Доли клиентов в стоимости рейса.
 *
 * @spec REQ-API-SPLIT-01 REQ-API-SPLIT-02 REQ-API-SPLIT-03 REQ-API-SPLIT-04
 *       REQ-API-SPLIT-05 REQ-API-SPLIT-06 REQ-API-SPLIT-07
 *
 * GET /api/trip_split.php?trip_id=11
 * 200 — контракт раздела 7.1 спецификации;
 * 400 — отсутствующий или нечисловой trip_id;
 * 404 — рейс не найден;
 * 500 — внутренняя ошибка расчёта.
 */

require __DIR__ . '/../../lib/bootstrap.php';

// Ответ всегда JSON: предупреждения PHP не должны попадать в тело.
ini_set('display_errors', '0');

$rawTripId = isset($_GET['trip_id']) ? $_GET['trip_id'] : null;
if (!is_string($rawTripId) || !preg_match('/^\d+$/', $rawTripId) || (int)$rawTripId <= 0) {
    json_out(array(
        'error' => 'invalid_trip_id',
        'message' => 'Параметр trip_id должен быть целым положительным числом',
    ), 400);
}

$tripId = (int)$rawTripId;

try {
    $split = trip_split($tripId);
} catch (Throwable $e) {
    error_log('trip_split.php: ' . $e->getMessage());
    json_out(array(
        'error' => 'internal_error',
        'message' => 'Не удалось рассчитать доли рейса',
    ), 500);
}

if ($split === null) {
    json_out(array(
        'error' => 'trip_not_found',
        'message' => 'Рейс не найден',
    ), 404);
}

json_out($split);
