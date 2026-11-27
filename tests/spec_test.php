<?php

/**
 * Спецификационные тесты проекта (L2 spec-anchored).
 *
 * @spec REQ-TEST-01 REQ-TEST-02 REQ-TEST-03
 *
 * Запуск (внешние зависимости не нужны):
 *   php tests/spec_test.php            — все тесты
 *   php tests/spec_test.php --only=split    — только ядро деления
 *   php tests/spec_test.php --only=api      — только API
 *   php tests/spec_test.php --only=billing  — только счета
 *   php tests/spec_test.php --list          — список тестов
 *
 * Тестовая база собирается из data/schema.sql и data/seed.sql в data/test.sqlite,
 * рабочая data/app.sqlite не затрагивается (APP_DB_FILE). HTTP-эндпоинты
 * проверяются через встроенный сервер PHP на свободном порту.
 */

declare(strict_types=1);

define('SPEC_ROOT', dirname(__DIR__));
define('SPEC_DB', SPEC_ROOT . '/data/test.sqlite');
define('SPEC_FIXTURE', __DIR__ . '/fixtures/october_2026.php');

putenv('APP_DB_FILE=' . SPEC_DB);

// ---------------------------------------------------------------------------
// Разбор аргументов
// ---------------------------------------------------------------------------

$only = null;
$list = false;

foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--only=')) {
        $only = substr($arg, 7);
    } elseif ($arg === '--list') {
        $list = true;
    } elseif ($arg === '--help' || $arg === '-h') {
        echo "php tests/spec_test.php [--only=split|api|billing] [--list]\n";
        exit(0);
    }
}

// ---------------------------------------------------------------------------
// Инфраструктура: БД
// ---------------------------------------------------------------------------

function spec_pdo(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $pdo = new PDO('sqlite:' . SPEC_DB);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');
    }
    return $pdo;
}

/**
 * Выполняет SQL-файл по инструкциям. Нужен, чтобы не зависеть от поддержки
 * мультизапросов драйвером и не тащить внешние библиотеки.
 */
function spec_run_sql_file(PDO $db, string $path): void
{
    $sql = file_get_contents($path);
    if ($sql === false) {
        throw new RuntimeException('Не читается файл: ' . $path);
    }

    $lines = array();
    foreach (preg_split('/\R/', $sql) as $line) {
        if (str_starts_with(ltrim($line), '--')) {
            continue;
        }
        $lines[] = $line;
    }

    foreach (explode(';', implode("\n", $lines)) as $statement) {
        $statement = trim($statement);
        if ($statement === '') {
            continue;
        }
        $keyword = strtoupper($statement);
        if ($keyword === 'BEGIN' || $keyword === 'COMMIT') {
            continue;
        }
        $db->exec($statement);
    }
}

/** Первичная сборка тестовой БД: с нуля из схемы и seed. */
function spec_init_db(): void
{
    if (file_exists(SPEC_DB)) {
        @unlink(SPEC_DB);
    }
    $db = spec_pdo();
    spec_run_sql_file($db, SPEC_ROOT . '/data/schema.sql');
    spec_run_sql_file($db, SPEC_ROOT . '/data/seed.sql');
}

/** Возврат тестовой БД к исходному состоянию seed.sql между тестами. */
function spec_reset_db(): void
{
    $db = spec_pdo();
    $db->exec('DROP TRIGGER IF EXISTS trg_spec_fail');
    $db->exec('PRAGMA foreign_keys = OFF');
    foreach (array('invoice_lines', 'invoices', 'cargo', 'trips', 'clients') as $table) {
        $db->exec('DELETE FROM ' . $table);
    }
    $db->exec('PRAGMA foreign_keys = ON');
    spec_run_sql_file($db, SPEC_ROOT . '/data/seed.sql');
}

function spec_snapshot(): array
{
    $db = spec_pdo();
    return array(
        'hash' => file_exists(SPEC_DB) ? hash_file('sha256', SPEC_DB) : '',
        'invoices' => (int)$db->query('SELECT COUNT(*) FROM invoices')->fetchColumn(),
        'lines' => (int)$db->query('SELECT COUNT(*) FROM invoice_lines')->fetchColumn(),
        'max_invoice_id' => (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM invoices')->fetchColumn(),
    );
}

/**
 * Содержимое счетов и строк периода — для проверки отката без учёта схемы БД.
 */
function spec_period_state(string $period): array
{
    $db = spec_pdo();

    $st = $db->prepare('SELECT id, client_id, status, total, sent_at, exported_at
        FROM invoices WHERE period = ? ORDER BY id');
    $st->execute(array($period));
    $invoices = $st->fetchAll();

    $st = $db->prepare('SELECT l.id, l.invoice_id, l.trip_id, l.amount
        FROM invoice_lines l
        JOIN invoices i ON i.id = l.invoice_id
        WHERE i.period = ?
        ORDER BY l.id');
    $st->execute(array($period));

    return array('invoices' => $invoices, 'lines' => $st->fetchAll());
}

// ---------------------------------------------------------------------------
// Инфраструктура: HTTP
// ---------------------------------------------------------------------------

function spec_stop_server(): void
{
    $process = $GLOBALS['spec_server_process'] ?? null;
    if (is_resource($process)) {
        proc_terminate($process);
        proc_close($process);
    }
    $GLOBALS['spec_server_process'] = null;
}

/** Поднимает встроенный сервер PHP на свободном порту либо берёт SPEC_BASE_URL. */
function spec_server(): string
{
    static $base = null;
    if ($base !== null) {
        return $base;
    }

    $external = getenv('SPEC_BASE_URL');
    if (is_string($external) && $external !== '') {
        $base = rtrim($external, '/');
        return $base;
    }

    $port = 0;
    $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($probe !== false) {
        $name = stream_socket_get_name($probe, false);
        $port = (int)substr($name, strrpos($name, ':') + 1);
        fclose($probe);
    }
    if ($port <= 0) {
        $port = 8123;
    }

    $log = SPEC_ROOT . '/data/test-server.log';
    $env = getenv();
    $env['APP_DB_FILE'] = SPEC_DB;

    $command = array(PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', SPEC_ROOT . '/public');
    $descriptors = array(
        1 => array('file', $log, 'a'),
        2 => array('file', $log, 'a'),
    );

    $process = @proc_open($command, $descriptors, $pipes, SPEC_ROOT, $env);
    if (!is_resource($process)) {
        throw new RuntimeException('Не удалось запустить встроенный сервер PHP, см. ' . $log);
    }
    $GLOBALS['spec_server_process'] = $process;
    register_shutdown_function('spec_stop_server');

    $ready = false;
    for ($i = 0; $i < 100; $i++) {
        $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($socket !== false) {
            fclose($socket);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        throw new RuntimeException('Встроенный сервер не поднялся, см. ' . $log);
    }

    $base = 'http://127.0.0.1:' . $port;
    return $base;
}

/**
 * @return array{status:int, body:string|false, json:mixed}
 */
function spec_http(string $method, string $path, array $form = array()): array
{
    $options = array(
        'method' => $method,
        'ignore_errors' => true,
        'timeout' => 15,
    );
    if ($form) {
        $options['header'] = "Content-Type: application/x-www-form-urlencoded\r\n";
        $options['content'] = http_build_query($form);
    }

    $body = @file_get_contents(spec_server() . $path, false, stream_context_create(array('http' => $options)));

    $status = 0;
    $headers = isset($http_response_header) ? $http_response_header : array();
    foreach ($headers as $header) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $matches)) {
            $status = (int)$matches[1];
            break;
        }
    }

    $json = null;
    if (is_string($body) && $body !== '') {
        $json = json_decode($body, true);
    }

    return array('status' => $status, 'body' => $body, 'json' => $json);
}

// ---------------------------------------------------------------------------
// Проверки
// ---------------------------------------------------------------------------

function spec_fail(string $message): void
{
    throw new RuntimeException($message);
}

function spec_repr($value): string
{
    if (is_array($value)) {
        return json_encode($value, JSON_UNESCAPED_UNICODE);
    }
    if (is_bool($value)) {
        return $value ? 'true' : 'false';
    }
    if ($value === null) {
        return 'null';
    }
    return (string)$value;
}

function assert_true($condition, string $message): void
{
    if (!$condition) {
        spec_fail($message);
    }
}

function assert_same($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        spec_fail($message . ': ожидалось ' . spec_repr($expected) . ', получено ' . spec_repr($actual));
    }
}

function spec_money($value): string
{
    if (is_string($value) && preg_match('/^-?\d+\.\d{2}$/', $value)) {
        return $value;
    }
    return number_format((float)$value, 2, '.', '');
}

function assert_money($expected, $actual, string $message): void
{
    $expected = spec_money($expected);
    $actual = spec_money($actual);
    if ($expected !== $actual) {
        spec_fail($message . ': ожидалось ' . $expected . ', получено ' . $actual);
    }
}

function assert_percent($expected, $actual, string $message): void
{
    if (abs((float)$expected - (float)$actual) > 0.0001) {
        spec_fail($message . ': ожидалось ' . spec_repr($expected) . ' %, получено ' . spec_repr($actual));
    }
}

function require_function(string $name, string $stage): void
{
    if (!function_exists($name)) {
        spec_fail('не реализовано: ' . $name . '() — этап ' . $stage);
    }
}

function require_endpoint(string $relativePath, string $stage): void
{
    if (!file_exists(SPEC_ROOT . '/public/' . $relativePath)) {
        spec_fail('не реализовано: public/' . $relativePath . ' — этап ' . $stage);
    }
}

function spec_bootstrap(): void
{
    require_once SPEC_ROOT . '/lib/bootstrap.php';
}

function spec_fixture(): array
{
    static $fixture = null;
    if ($fixture === null) {
        $fixture = require SPEC_FIXTURE;
    }
    return $fixture;
}

/** Тесты обязаны работать на копии БД, а не на data/app.sqlite (REQ-TEST-03). */
function spec_assert_isolated_db(): void
{
    spec_bootstrap();
    require_function('db', 'E0');
    $row = db()->query('PRAGMA database_list')->fetch();
    $file = isset($row['file']) ? (string)$row['file'] : '';
    $actual = $file !== '' ? realpath($file) : false;
    $expected = realpath(SPEC_DB);
    if ($actual === false || $expected === false || $actual !== $expected) {
        spec_fail('тесты работают не на копии БД: ' . ($file !== '' ? $file : '(путь не определён)'));
    }
}

function spec_clients_by_id(array $split): array
{
    if (!isset($split['clients']) || !is_array($split['clients'])) {
        spec_fail('в ответе нет поля clients[]');
    }
    $byId = array();
    foreach ($split['clients'] as $client) {
        $byId[(int)$client['client_id']] = $client;
    }
    return $byId;
}

function spec_json_error(array $response, string $expectedCode, string $message): void
{
    assert_true(is_array($response['json']), $message . ': ответ не JSON, тело: ' . spec_repr($response['body']));
    assert_same($expectedCode, $response['json']['error'] ?? null, $message . ': код ошибки');
}

/**
 * Сверка предпросмотра периода с golden fixture (раздел 9.2).
 *
 * @spec REQ-API-PREV-01 REQ-API-PREV-04 REQ-API-PREV-05 REQ-API-PREV-06 REQ-API-PREV-07
 */
function spec_assert_preview(array $json, string $context): void
{
    $expected = spec_fixture()['preview'];

    assert_same('2026-10', $json['period'] ?? null, $context . ': period');
    assert_same(count($expected['clients']), count($json['clients'] ?? array()), $context . ': число клиентов');
    assert_money($expected['total_before'], $json['total_before'] ?? null, $context . ': total_before');
    assert_money($expected['total_after'], $json['total_after'] ?? null, $context . ': total_after');
    assert_money($expected['total_diff'], $json['total_diff'] ?? null, $context . ': total_diff');
    assert_same($expected['will_create'], $json['will_create'] ?? null, $context . ': will_create');
    assert_same($expected['will_update'], $json['will_update'] ?? null, $context . ': will_update');
    assert_same($expected['unchanged'], $json['unchanged'] ?? null, $context . ': unchanged');
    assert_same($expected['will_reset_export'], $json['will_reset_export'] ?? null, $context . ': will_reset_export');

    foreach ($expected['clients'] as $index => $expectedClient) {
        $actual = $json['clients'][$index] ?? array();
        $clientId = $expectedClient['client_id'];
        $label = $context . ', клиент ' . $clientId;

        assert_same($clientId, $actual['client_id'] ?? null, $context . ': порядок клиентов, позиция ' . $index);
        assert_same($expectedClient['invoice_id'], $actual['invoice_id'] ?? null, $label . ': invoice_id');
        assert_same($expectedClient['status'], $actual['status'] ?? null, $label . ': status');
        assert_money($expectedClient['before'], $actual['before'] ?? null, $label . ': before');
        assert_money($expectedClient['after'], $actual['after'] ?? null, $label . ': after');
        assert_money($expectedClient['diff'], $actual['diff'] ?? null, $label . ': diff');
        assert_same($expectedClient['export_reset'], $actual['export_reset'] ?? null, $label . ': export_reset');
    }

    $fallback = $json['fallback_trips'] ?? array();
    assert_same(1, count($fallback), $context . ': fallback_trips, должен быть один рейс');
    assert_same(8, (int)($fallback[0]['trip_id'] ?? 0), $context . ': fallback_trips, trip_id');
}

// ---------------------------------------------------------------------------
// Тесты: ядро деления (группа split)
// ---------------------------------------------------------------------------

function test_req_split_01_volume_based(): void
{
    spec_bootstrap();
    spec_assert_isolated_db();
    require_function('trip_split', 'E1');

    $clients = spec_clients_by_id(trip_split(11));

    assert_percent(80.0, $clients[1]['percent'] ?? null, 'рейс 11, клиент 1: процент');
    assert_money('39000.40', $clients[1]['amount'] ?? null, 'рейс 11, клиент 1: сумма');
    assert_percent(20.0, $clients[2]['percent'] ?? null, 'рейс 11, клиент 2: процент');
    assert_money('9750.10', $clients[2]['amount'] ?? null, 'рейс 11, клиент 2: сумма');
}

function test_req_split_02_sum_equals_cost(): void
{
    spec_bootstrap();
    spec_assert_isolated_db();
    require_function('trip_split', 'E1');

    foreach (spec_fixture()['trips'] as $tripId => $expected) {
        $split = trip_split((int)$tripId);

        $sumKop = 0;
        foreach ($split['clients'] as $client) {
            $sumKop += (int)round((float)$client['amount'] * 100);
        }
        assert_same(
            (int)round((float)$expected['cost'] * 100),
            $sumKop,
            'рейс ' . $tripId . ': сумма долей не равна стоимости рейса'
        );
        assert_money($expected['cost'], $split['cost'] ?? null, 'рейс ' . $tripId . ': cost');
        assert_money($expected['cost'], $split['total_amount'] ?? null, 'рейс ' . $tripId . ': total_amount');
        assert_money('0.00', $split['difference'] ?? null, 'рейс ' . $tripId . ': difference');
    }
}

function test_req_split_03_deterministic(): void
{
    spec_bootstrap();
    spec_assert_isolated_db();
    require_function('trip_split', 'E1');

    $first = trip_split(7);
    $second = trip_split(7);

    assert_same(
        json_encode($first, JSON_UNESCAPED_UNICODE),
        json_encode($second, JSON_UNESCAPED_UNICODE),
        'повторный расчёт на тех же данных дал другой результат'
    );

    $ids = array_map(static fn(array $client): int => (int)$client['client_id'], $first['clients']);
    $sorted = $ids;
    sort($sorted);
    assert_same($sorted, $ids, 'клиенты должны идти по возрастанию client_id');
}

function test_req_split_04_null_volume(): void
{
    spec_bootstrap();
    spec_assert_isolated_db();
    require_function('trip_split', 'E1');

    $trip9 = spec_clients_by_id(trip_split(9));
    assert_money('0.00', $trip9[2]['amount'] ?? null, 'рейс 9, клиент 2 с NULL объёмом');
    assert_percent(0.0, $trip9[2]['percent'] ?? null, 'рейс 9, клиент 2: процент');

    $trip5 = spec_clients_by_id(trip_split(5));
    assert_money('0.00', $trip5[5]['amount'] ?? null, 'рейс 5, клиент 5 с нулевым объёмом');
}

function test_req_split_05_equal_fallback(): void
{
    spec_bootstrap();
    spec_assert_isolated_db();
    require_function('trip_split', 'E1');

    $split = trip_split(8);
    assert_same('equal', $split['fallback'] ?? null, 'рейс 8: признак fallback');

    $clients = spec_clients_by_id($split);
    foreach (array(2, 5, 6) as $clientId) {
        assert_money('17800.00', $clients[$clientId]['amount'] ?? null, 'рейс 8, клиент ' . $clientId);
    }
}

function test_req_split_06_percent_sum(): void
{
    spec_bootstrap();
    spec_assert_isolated_db();
    require_function('trip_split', 'E1');

    $clients = spec_clients_by_id(trip_split(6));
    assert_percent(33.4, $clients[3]['percent'] ?? null, 'рейс 6, клиент 3');
    assert_percent(33.3, $clients[4]['percent'] ?? null, 'рейс 6, клиент 4');
    assert_percent(33.3, $clients[5]['percent'] ?? null, 'рейс 6, клиент 5');

    // Инвариант по всем рейсам октября: проценты совпадают с fixture и дают ровно 100.0.
    foreach (spec_fixture()['trips'] as $tripId => $expected) {
        $actual = spec_clients_by_id(trip_split((int)$tripId));
        $sum = 0.0;

        foreach ($expected['clients'] as $expectedClient) {
            $clientId = $expectedClient['client_id'];
            $percent = $actual[$clientId]['percent'] ?? null;
            assert_percent($expectedClient['percent'], $percent, 'рейс ' . $tripId . ', клиент ' . $clientId . ': процент');
            assert_percent(
                (float)$percent / 100,
                $actual[$clientId]['share'] ?? null,
                'рейс ' . $tripId . ', клиент ' . $clientId . ': share должен быть равен percent/100'
            );
            $sum += (float)$percent;
        }

        assert_true(
            abs($sum - 100.0) < 0.0001,
            'рейс ' . $tripId . ': сумма процентов должна быть 100.0, получено ' . $sum
        );
    }
}

function test_req_split_07_empty_trip(): void
{
    spec_bootstrap();
    spec_assert_isolated_db();
    require_function('trip_split', 'E1');

    $db = spec_pdo();
    $db->exec("INSERT INTO trips (id, number, departure_date, vehicle_plate, capacity_kg, cost, status)
        VALUES (999, 'TEST-999', '2026-10-01 09:00', 'X000XX00', 1000, 100.00, 'planned')");

    try {
        $split = trip_split(999);
        assert_same(array(), $split['clients'] ?? null, 'рейс без грузов: clients должен быть пустым');
        assert_same('empty', $split['fallback'] ?? null, 'рейс без грузов: fallback');
        assert_money('0.00', $split['total_amount'] ?? null, 'рейс без грузов: total_amount');
    } finally {
        $db->exec('DELETE FROM trips WHERE id = 999');
    }
}

function test_req_split_08_largest_remainder(): void
{
    spec_bootstrap();
    spec_assert_isolated_db();
    require_function('trip_split', 'E1');

    $trip7 = spec_clients_by_id(trip_split(7));
    assert_money('34909.88', $trip7[1]['amount'] ?? null, 'рейс 7, клиент 1');
    assert_money('5818.31', $trip7[2]['amount'] ?? null, 'рейс 7, клиент 2');
    assert_money('3753.75', $trip7[4]['amount'] ?? null, 'рейс 7, клиент 4');
    assert_money('7132.13', $trip7[5]['amount'] ?? null, 'рейс 7, клиент 5 (остаток 1 копейка)');

    $trip6 = spec_clients_by_id(trip_split(6));
    assert_money('16666.67', $trip6[3]['amount'] ?? null, 'рейс 6, клиент 3 (остаток 2 копейки)');
    assert_money('16666.67', $trip6[4]['amount'] ?? null, 'рейс 6, клиент 4 (остаток 2 копейки)');
    assert_money('16666.66', $trip6[5]['amount'] ?? null, 'рейс 6, клиент 5');
}

// ---------------------------------------------------------------------------
// Тесты: API долей (группа api)
// ---------------------------------------------------------------------------

function test_req_api_split_01_contract(): void
{
    require_endpoint('api/trip_split.php', 'E2');

    $response = spec_http('GET', '/api/trip_split.php?trip_id=11');
    assert_same(200, $response['status'], 'рейс 11: HTTP-код');
    assert_true(is_array($response['json']), 'рейс 11: ответ не JSON, тело: ' . spec_repr($response['body']));

    $expected = spec_fixture()['trip_11_response'];
    $json = $response['json'];

    foreach (array('trip_id', 'number', 'status', 'fallback') as $field) {
        assert_same($expected[$field], $json[$field] ?? null, 'рейс 11: поле ' . $field);
    }
    assert_money($expected['cost'], $json['cost'] ?? null, 'рейс 11: cost');
    assert_money($expected['total_amount'], $json['total_amount'] ?? null, 'рейс 11: total_amount');
    assert_money('0.00', $json['difference'] ?? null, 'рейс 11: difference');
    assert_same(count($expected['clients']), count($json['clients'] ?? array()), 'рейс 11: число клиентов');

    foreach ($expected['clients'] as $index => $expectedClient) {
        $actual = $json['clients'][$index] ?? array();
        assert_same($expectedClient['client_id'], $actual['client_id'] ?? null, 'рейс 11: client_id клиента ' . $index);
        assert_money($expectedClient['amount'], $actual['amount'] ?? null, 'рейс 11: сумма клиента ' . $expectedClient['client_id']);
        assert_percent($expectedClient['percent'], $actual['percent'] ?? null, 'рейс 11: процент клиента ' . $expectedClient['client_id']);
        assert_same($expectedClient['cargo_count'], $actual['cargo_count'] ?? null, 'рейс 11: cargo_count клиента ' . $expectedClient['client_id']);
    }
}

function test_req_api_split_02_not_found(): void
{
    require_endpoint('api/trip_split.php', 'E2');

    $response = spec_http('GET', '/api/trip_split.php?trip_id=999999');
    assert_same(404, $response['status'], 'несуществующий рейс: HTTP-код');
    spec_json_error($response, 'trip_not_found', 'несуществующий рейс');
}

function test_req_api_split_03_invalid_id(): void
{
    require_endpoint('api/trip_split.php', 'E2');

    $response = spec_http('GET', '/api/trip_split.php?trip_id=abc');
    assert_same(400, $response['status'], 'нечисловой trip_id: HTTP-код');
    spec_json_error($response, 'invalid_trip_id', 'нечисловой trip_id');
}

function test_req_api_split_05_read_only(): void
{
    spec_reset_db();
    require_endpoint('api/trip_split.php', 'E2');

    $before = spec_snapshot();
    spec_http('GET', '/api/trip_split.php?trip_id=11');
    $after = spec_snapshot();

    assert_same($before['hash'], $after['hash'], 'API долей изменил файл БД');
    assert_same($before['lines'], $after['lines'], 'API долей изменил строки счетов');
}

// ---------------------------------------------------------------------------
// Тесты: счета (группа billing)
// ---------------------------------------------------------------------------

function test_req_api_prev_02_read_only(): void
{
    spec_reset_db();
    require_endpoint('api/billing_preview.php', 'E4');

    $before = spec_snapshot();
    $response = spec_http('GET', '/api/billing_preview.php?period=2026-10');
    $after = spec_snapshot();

    assert_same(200, $response['status'], 'предпросмотр: HTTP-код');
    assert_same($before['hash'], $after['hash'], 'предпросмотр изменил файл БД');
    assert_same($before['invoices'], $after['invoices'], 'предпросмотр изменил число счетов');
    assert_same($before['max_invoice_id'], $after['max_invoice_id'], 'предпросмотр создал счёт');
    assert_same($before['lines'], $after['lines'], 'предпросмотр изменил строки счетов');
}

function test_req_api_prev_01_october(): void
{
    spec_reset_db();
    require_endpoint('api/billing_preview.php', 'E4');

    $response = spec_http('GET', '/api/billing_preview.php?period=2026-10');
    assert_same(200, $response['status'], 'предпросмотр: HTTP-код');
    assert_true(is_array($response['json']), 'предпросмотр: ответ не JSON, тело: ' . spec_repr($response['body']));

    spec_assert_preview($response['json'], 'предпросмотр');
}

function test_req_api_prev_03_invalid_period(): void
{
    require_endpoint('api/billing_preview.php', 'E4');

    foreach (array('2026-13', 'окт', '') as $period) {
        $response = spec_http('GET', '/api/billing_preview.php?period=' . urlencode($period));
        assert_same(400, $response['status'], 'период "' . $period . '": HTTP-код');
        spec_json_error($response, 'invalid_period', 'период "' . $period . '"');
    }
}

function test_req_bill_06_idempotent(): void
{
    spec_reset_db();
    require_endpoint('api/billing_apply.php', 'E4');

    $first = spec_http('POST', '/api/billing_apply.php', array('period' => '2026-10'));
    assert_same(200, $first['status'], 'применение: HTTP-код');
    assert_true(is_array($first['json']), 'применение: ответ не JSON, тело: ' . spec_repr($first['body']));

    $expected = spec_fixture()['apply'];
    assert_same($expected['created'], $first['json']['created'] ?? null, 'created');
    assert_same($expected['updated'], $first['json']['updated'] ?? null, 'updated');
    assert_same($expected['unchanged'], $first['json']['unchanged'] ?? null, 'unchanged');
    assert_same($expected['export_reset'], $first['json']['export_reset'] ?? null, 'export_reset');
    assert_money($expected['total_after'], $first['json']['total_after'] ?? null, 'total_after');

    $afterFirst = spec_snapshot();

    $second = spec_http('POST', '/api/billing_apply.php', array('period' => '2026-10'));
    assert_same(200, $second['status'], 'повторное применение: HTTP-код');
    $repeat = $expected['repeat'];
    assert_same($repeat['created'], $second['json']['created'] ?? null, 'повтор: created');
    assert_same($repeat['updated'], $second['json']['updated'] ?? null, 'повтор: updated');
    assert_same($repeat['unchanged'], $second['json']['unchanged'] ?? null, 'повтор: unchanged');
    assert_same($repeat['export_reset'], $second['json']['export_reset'] ?? null, 'повтор: export_reset');

    $afterSecond = spec_snapshot();
    assert_same($afterFirst['hash'], $afterSecond['hash'], 'повторное применение изменило файл БД');
}

function test_req_bill_05_statuses_kept(): void
{
    spec_reset_db();
    require_endpoint('api/billing_apply.php', 'E4');

    $response = spec_http('POST', '/api/billing_apply.php', array('period' => '2026-10'));
    assert_same(200, $response['status'], 'применение: HTTP-код');

    $db = spec_pdo();
    foreach (spec_fixture()['apply']['invoices_after'] as $invoiceId => $expected) {
        $row = $db->query('SELECT status, sent_at, exported_at FROM invoices WHERE id = ' . (int)$invoiceId)->fetch();
        assert_true(is_array($row), 'счёт ' . $invoiceId . ' не найден');
        assert_same($expected['status'], $row['status'], 'счёт ' . $invoiceId . ': статус');
        assert_same($expected['sent_at'], $row['sent_at'], 'счёт ' . $invoiceId . ': sent_at');
        assert_same($expected['exported_at'], $row['exported_at'], 'счёт ' . $invoiceId . ': exported_at');
    }
}

function test_req_bill_07_export_reset(): void
{
    spec_reset_db();
    require_endpoint('api/billing_apply.php', 'E4');

    $response = spec_http('POST', '/api/billing_apply.php', array('period' => '2026-10'));
    assert_same(200, $response['status'], 'применение: HTTP-код');
    assert_same(array(8, 10), $response['json']['export_reset'] ?? null, 'export_reset');

    $db = spec_pdo();
    $exported = $db->query('SELECT id FROM invoices WHERE period = \'2026-10\' AND exported_at IS NOT NULL')
        ->fetchAll(PDO::FETCH_COLUMN);
    assert_same(array(), $exported, 'после пересчёта не должно остаться выгруженных счетов октября');

    $sentAt = $db->query('SELECT sent_at FROM invoices WHERE id = 8')->fetchColumn();
    assert_same('2026-11-03 10:40', $sentAt, 'sent_at у счёта 8 должен сохраниться');
}

function test_req_bill_08_rollback(): void
{
    spec_reset_db();
    require_endpoint('api/billing_apply.php', 'E4');

    $before = spec_period_state('2026-10');
    $db = spec_pdo();
    $db->exec("CREATE TRIGGER trg_spec_fail BEFORE INSERT ON invoice_lines
        WHEN NEW.trip_id = 7
        BEGIN
            SELECT RAISE(ABORT, 'spec rollback test');
        END");

    try {
        $response = spec_http('POST', '/api/billing_apply.php', array('period' => '2026-10'));
        assert_same(500, $response['status'], 'сбой в середине периода: ожидался HTTP 500');
        spec_json_error($response, 'internal_error', 'сбой в середине периода');
    } finally {
        $db->exec('DROP TRIGGER IF EXISTS trg_spec_fail');
    }

    $after = spec_period_state('2026-10');
    assert_same($before, $after, 'после сбоя счета и строки периода должны остаться без изменений');
}

function test_req_data_02_totals(): void
{
    spec_reset_db();
    require_endpoint('api/billing_apply.php', 'E4');

    $response = spec_http('POST', '/api/billing_apply.php', array('period' => '2026-10'));
    assert_same(200, $response['status'], 'применение: HTTP-код');

    $db = spec_pdo();
    $invoiceTotal = (int)round((float)$db->query(
        "SELECT SUM(total) FROM invoices WHERE period = '2026-10'"
    )->fetchColumn() * 100);
    $lineTotal = (int)round((float)$db->query(
        "SELECT SUM(l.amount) FROM invoice_lines l
         JOIN invoices i ON i.id = l.invoice_id
         WHERE i.period = '2026-10'"
    )->fetchColumn() * 100);

    $fixture = spec_fixture();
    $expectedTotal = (int)round((float)$fixture['trip_costs_total'] * 100);

    assert_same($expectedTotal, $invoiceTotal, 'сумма счетов октября должна равняться сумме стоимостей рейсов');
    assert_same($invoiceTotal, $lineTotal, 'сумма строк счетов должна равняться сумме счетов');

    foreach ($fixture['client_totals'] as $clientId => $expected) {
        $total = $db->query(
            "SELECT total FROM invoices WHERE period = '2026-10' AND client_id = " . (int)$clientId
        )->fetchColumn();
        assert_money($expected, $total, 'клиент ' . $clientId . ': итог счёта за октябрь');
    }
}

function test_req_data_01_unique_index(): void
{
    spec_bootstrap();
    spec_assert_isolated_db();
    spec_reset_db();

    $db = spec_pdo();
    $indexes = $db->query("PRAGMA index_list('invoices')")->fetchAll();
    $names = array_map(static fn(array $row): string => (string)$row['name'], $indexes);
    assert_true(
        in_array('ux_invoices_client_period', $names, true),
        'нет уникального индекса ux_invoices_client_period, есть: ' . implode(', ', $names)
    );

    $failed = false;
    try {
        $db->exec("INSERT INTO invoices (client_id, period, status, total) VALUES (1, '2026-10', 'draft', 0)");
    } catch (PDOException $e) {
        $failed = true;
    }
    assert_true($failed, 'дубль счёта (client_id, period) должен отклоняться БД');
}

// ---------------------------------------------------------------------------
// Тесты: движок счетов (группа engine)
// ---------------------------------------------------------------------------

function test_req_bill_02_period_scope(): void
{
    spec_bootstrap();
    spec_assert_isolated_db();
    spec_reset_db();
    require_function('billing_compute_period', 'E3');

    $october = billing_compute_period('2026-10');
    assert_true(isset($october['clients'][1]), 'октябрь: клиент 1 должен присутствовать');
    assert_same(2, count($october['clients'][1]['trips']), 'октябрь: у клиента 1 два рейса');
    assert_true(!isset($october['clients'][1]['trips'][1]), 'октябрь не должен содержать рейс 1');

    $september = billing_compute_period('2026-09');
    assert_true(isset($september['clients'][1]), 'сентябрь: клиент 1 должен присутствовать');
    assert_true(!isset($september['clients'][1]['trips'][11]), 'сентябрь не должен содержать рейс 11');

    $db = spec_pdo();
    $db->exec("UPDATE trips SET status = 'cancelled' WHERE id = 11");
    try {
        $cancelled = billing_compute_period('2026-10');
        assert_true(
            !isset($cancelled['clients'][1]['trips'][11]),
            'отменённый рейс не должен попадать в период'
        );
        assert_money(
            '34909.88',
            split_money($cancelled['clients'][1]['amount_kop']),
            'клиент 1: после отмены рейса 11 остаётся только рейс 7'
        );
    } finally {
        $db->exec("UPDATE trips SET status = 'delivered' WHERE id = 11");
    }
}

function test_req_bill_03_engine_october(): void
{
    spec_bootstrap();
    spec_assert_isolated_db();
    spec_reset_db();
    require_function('billing_preview', 'E3');

    spec_assert_preview(billing_preview('2026-10'), 'движок');
}

function test_req_bill_06_engine_idempotent(): void
{
    spec_bootstrap();
    spec_assert_isolated_db();
    spec_reset_db();
    require_function('billing_apply', 'E3');

    $expected = spec_fixture()['apply'];

    $first = billing_apply('2026-10');
    assert_same($expected['created'], $first['created'], 'первое применение: created');
    assert_same($expected['updated'], $first['updated'], 'первое применение: updated');
    assert_same($expected['unchanged'], $first['unchanged'], 'первое применение: unchanged');
    assert_same($expected['export_reset'], $first['export_reset'], 'первое применение: export_reset');
    assert_money($expected['total_before'], $first['total_before'], 'первое применение: total_before');
    assert_money($expected['total_after'], $first['total_after'], 'первое применение: total_after');

    $afterFirst = spec_snapshot();

    $second = billing_apply('2026-10');
    assert_same($expected['repeat']['created'], $second['created'], 'повтор: created');
    assert_same($expected['repeat']['updated'], $second['updated'], 'повтор: updated');
    assert_same($expected['repeat']['unchanged'], $second['unchanged'], 'повтор: unchanged');
    assert_same($expected['repeat']['export_reset'], $second['export_reset'], 'повтор: export_reset');

    $afterSecond = spec_snapshot();
    assert_same($afterFirst['hash'], $afterSecond['hash'], 'повторное применение изменило файл БД');
}

function test_req_bill_07_engine_export_reset(): void
{
    spec_bootstrap();
    spec_assert_isolated_db();
    spec_reset_db();
    require_function('billing_apply', 'E3');

    billing_apply('2026-10');

    $db = spec_pdo();
    $exported = $db->query("SELECT id FROM invoices WHERE period = '2026-10' AND exported_at IS NOT NULL")
        ->fetchAll(PDO::FETCH_COLUMN);
    assert_same(array(), $exported, 'после пересчёта не должно остаться выгруженных счетов октября');

    $row = $db->query('SELECT status, sent_at, exported_at FROM invoices WHERE id = 8')->fetch();
    assert_same('sent', $row['status'], 'счёт 8: статус сохранён');
    assert_same('2026-11-03 10:40', $row['sent_at'], 'счёт 8: sent_at сохранён');
    assert_same(null, $row['exported_at'], 'счёт 8: exported_at сброшен');

    $row = $db->query('SELECT status, sent_at, exported_at FROM invoices WHERE id = 9')->fetch();
    assert_same('sent', $row['status'], 'счёт 9: статус сохранён');
    assert_same('2026-11-06 15:20', $row['sent_at'], 'счёт 9: sent_at сохранён');
    assert_same(null, $row['exported_at'], 'счёт 9: exported_at остаётся пустым');
}

function test_req_bill_08_engine_rollback(): void
{
    spec_bootstrap();
    spec_assert_isolated_db();
    spec_reset_db();
    require_function('billing_apply', 'E3');

    $before = spec_snapshot();
    $db = spec_pdo();
    $db->exec("CREATE TRIGGER trg_spec_fail BEFORE INSERT ON invoice_lines
        WHEN NEW.trip_id = 7
        BEGIN
            SELECT RAISE(ABORT, 'spec rollback test');
        END");

    $threw = false;
    try {
        billing_apply('2026-10');
    } catch (Throwable $e) {
        $threw = true;
    } finally {
        $db->exec('DROP TRIGGER IF EXISTS trg_spec_fail');
    }

    assert_true($threw, 'сбой внутри периода должен выбрасывать исключение');

    $after = spec_snapshot();
    assert_same($before['invoices'], $after['invoices'], 'после сбоя число счетов должно остаться прежним');
    assert_same($before['lines'], $after['lines'], 'после сбоя число строк счетов должно остаться прежним');
    assert_same($before['max_invoice_id'], $after['max_invoice_id'], 'после сбоя не должно появиться новых счетов');

    $total = (int)round((float)$db->query("SELECT SUM(total) FROM invoices WHERE period = '2026-10'")->fetchColumn() * 100);
    assert_money('454610.78', split_money($total), 'после сбоя суммы счетов должны остаться исходными');
}

function test_req_bill_09_zero_share_line(): void
{
    spec_bootstrap();
    spec_assert_isolated_db();
    spec_reset_db();
    require_function('billing_apply', 'E3');

    $db = spec_pdo();
    $db->exec("INSERT INTO trips (id, number, departure_date, vehicle_plate, capacity_kg, cost, status)
        VALUES (998, 'TEST-998', '2026-10-30 10:00', 'X000XX00', 5000, 1000.00, 'delivered')");
    $db->exec("INSERT INTO cargo (id, trip_id, client_id, description, weight_kg, volume_m3, pallets)
        VALUES (9001, 998, 1, 'Тест без объёма', 10, NULL, NULL)");
    $db->exec("INSERT INTO cargo (id, trip_id, client_id, description, weight_kg, volume_m3, pallets)
        VALUES (9002, 998, 2, 'Тест с объёмом', 10, 5, NULL)");

    try {
        billing_apply('2026-10');

        $line = $db->query("SELECT l.amount FROM invoice_lines l
            JOIN invoices i ON i.id = l.invoice_id
            WHERE i.period = '2026-10' AND i.client_id = 1 AND l.trip_id = 998")->fetch();
        assert_true(is_array($line), 'у клиента 1 должна появиться строка по рейсу 998');
        assert_money('0.00', $line['amount'], 'доля клиента 1 в рейсе 998 равна нулю');

        $second = billing_apply('2026-10');
        assert_same(0, $second['updated'], 'повтор после нулевой строки не должен обновлять счета');
        assert_same(0, $second['created'], 'повтор не должен создавать счета');
    } finally {
        $db->exec('DELETE FROM invoice_lines WHERE trip_id = 998');
        $db->exec('DELETE FROM cargo WHERE trip_id = 998');
        $db->exec('DELETE FROM trips WHERE id = 998');
    }
}

function test_req_data_02_engine_totals(): void
{
    spec_bootstrap();
    spec_assert_isolated_db();
    spec_reset_db();
    require_function('billing_apply', 'E3');

    billing_apply('2026-10');

    $db = spec_pdo();
    $invoiceTotal = (int)round((float)$db->query(
        "SELECT SUM(total) FROM invoices WHERE period = '2026-10'"
    )->fetchColumn() * 100);
    $lineTotal = (int)round((float)$db->query(
        "SELECT SUM(l.amount) FROM invoice_lines l
         JOIN invoices i ON i.id = l.invoice_id
         WHERE i.period = '2026-10'"
    )->fetchColumn() * 100);

    $fixture = spec_fixture();
    assert_same(
        (int)round((float)$fixture['trip_costs_total'] * 100),
        $invoiceTotal,
        'сумма счетов октября должна равняться сумме стоимостей рейсов'
    );
    assert_same($invoiceTotal, $lineTotal, 'сумма строк счетов должна равняться сумме счетов');

    foreach ($fixture['client_totals'] as $clientId => $expected) {
        $total = $db->query(
            "SELECT total FROM invoices WHERE period = '2026-10' AND client_id = " . (int)$clientId
        )->fetchColumn();
        assert_money($expected, $total, 'клиент ' . $clientId . ': итог счёта за октябрь');
    }
}

// ---------------------------------------------------------------------------
// Реестр тестов
// ---------------------------------------------------------------------------

function spec_tests(): array
{
    return array(
        array('group' => 'split', 'name' => 'test_req_split_01_volume_based', 'fn' => 'test_req_split_01_volume_based'),
        array('group' => 'split', 'name' => 'test_req_split_02_sum_equals_cost', 'fn' => 'test_req_split_02_sum_equals_cost'),
        array('group' => 'split', 'name' => 'test_req_split_03_deterministic', 'fn' => 'test_req_split_03_deterministic'),
        array('group' => 'split', 'name' => 'test_req_split_04_null_volume', 'fn' => 'test_req_split_04_null_volume'),
        array('group' => 'split', 'name' => 'test_req_split_05_equal_fallback', 'fn' => 'test_req_split_05_equal_fallback'),
        array('group' => 'split', 'name' => 'test_req_split_06_percent_sum', 'fn' => 'test_req_split_06_percent_sum'),
        array('group' => 'split', 'name' => 'test_req_split_07_empty_trip', 'fn' => 'test_req_split_07_empty_trip'),
        array('group' => 'split', 'name' => 'test_req_split_08_largest_remainder', 'fn' => 'test_req_split_08_largest_remainder'),
        array('group' => 'api', 'name' => 'test_req_api_split_01_contract', 'fn' => 'test_req_api_split_01_contract'),
        array('group' => 'api', 'name' => 'test_req_api_split_02_not_found', 'fn' => 'test_req_api_split_02_not_found'),
        array('group' => 'api', 'name' => 'test_req_api_split_03_invalid_id', 'fn' => 'test_req_api_split_03_invalid_id'),
        array('group' => 'api', 'name' => 'test_req_api_split_05_read_only', 'fn' => 'test_req_api_split_05_read_only'),
        array('group' => 'billing', 'name' => 'test_req_api_prev_01_october', 'fn' => 'test_req_api_prev_01_october'),
        array('group' => 'billing', 'name' => 'test_req_api_prev_02_read_only', 'fn' => 'test_req_api_prev_02_read_only'),
        array('group' => 'billing', 'name' => 'test_req_api_prev_03_invalid_period', 'fn' => 'test_req_api_prev_03_invalid_period'),
        array('group' => 'billing', 'name' => 'test_req_api_apply_01_method', 'fn' => 'test_req_api_apply_01_method'),
        array('group' => 'billing', 'name' => 'test_req_bill_05_statuses_kept', 'fn' => 'test_req_bill_05_statuses_kept'),
        array('group' => 'billing', 'name' => 'test_req_bill_06_idempotent', 'fn' => 'test_req_bill_06_idempotent'),
        array('group' => 'billing', 'name' => 'test_req_bill_07_export_reset', 'fn' => 'test_req_bill_07_export_reset'),
        array('group' => 'billing', 'name' => 'test_req_bill_08_rollback', 'fn' => 'test_req_bill_08_rollback'),
        array('group' => 'engine', 'name' => 'test_req_bill_02_period_scope', 'fn' => 'test_req_bill_02_period_scope'),
        array('group' => 'engine', 'name' => 'test_req_bill_03_engine_october', 'fn' => 'test_req_bill_03_engine_october'),
        array('group' => 'engine', 'name' => 'test_req_bill_06_engine_idempotent', 'fn' => 'test_req_bill_06_engine_idempotent'),
        array('group' => 'engine', 'name' => 'test_req_bill_07_engine_export_reset', 'fn' => 'test_req_bill_07_engine_export_reset'),
        array('group' => 'engine', 'name' => 'test_req_bill_08_engine_rollback', 'fn' => 'test_req_bill_08_engine_rollback'),
        array('group' => 'engine', 'name' => 'test_req_bill_09_zero_share_line', 'fn' => 'test_req_bill_09_zero_share_line'),
        array('group' => 'engine', 'name' => 'test_req_data_01_unique_index', 'fn' => 'test_req_data_01_unique_index'),
        array('group' => 'engine', 'name' => 'test_req_data_02_engine_totals', 'fn' => 'test_req_data_02_engine_totals'),
        array('group' => 'billing', 'name' => 'test_req_data_02_totals', 'fn' => 'test_req_data_02_totals'),
    );
}

function test_req_api_apply_01_method(): void
{
    require_endpoint('api/billing_apply.php', 'E4');

    $response = spec_http('GET', '/api/billing_apply.php?period=2026-10');
    assert_same(405, $response['status'], 'GET на billing_apply.php: HTTP-код');
    spec_json_error($response, 'method_not_allowed', 'GET на billing_apply.php');

    $invalid = spec_http('POST', '/api/billing_apply.php', array('period' => '2026-10-01'));
    assert_same(400, $invalid['status'], 'неверный период применения: HTTP-код');
    spec_json_error($invalid, 'invalid_period', 'неверный период применения');
}

// ---------------------------------------------------------------------------
// Запуск
// ---------------------------------------------------------------------------

if ($list) {
    foreach (spec_tests() as $test) {
        echo $test['group'] . '  ' . $test['name'] . PHP_EOL;
    }
    exit(0);
}

$selected = array_values(array_filter(
    spec_tests(),
    static fn(array $test): bool => $only === null || $test['group'] === $only
));

if (!$selected) {
    fwrite(STDERR, 'Нет тестов для группы "' . $only . '". Доступно: split, api, billing' . PHP_EOL);
    exit(2);
}

echo 'Спецификационные тесты: ' . count($selected) . ' шт.' . PHP_EOL;
echo 'Тестовая БД: ' . SPEC_DB . PHP_EOL . PHP_EOL;

spec_init_db();

$passed = 0;
$failures = array();

foreach ($selected as $test) {
    try {
        $test['fn']();
        $passed++;
        echo 'PASS  ' . $test['name'] . PHP_EOL;
    } catch (Throwable $e) {
        $failures[] = array('name' => $test['name'], 'message' => $e->getMessage());
        echo 'FAIL  ' . $test['name'] . PHP_EOL;
        echo '      ' . $e->getMessage() . PHP_EOL;
    }
}

spec_stop_server();

echo PHP_EOL . 'Итог: ' . $passed . ' из ' . count($selected) . ' тестов пройдено.';

if ($failures) {
    echo ' Провалено: ' . count($failures) . '.' . PHP_EOL;
    exit(1);
}

echo PHP_EOL;
exit(0);
