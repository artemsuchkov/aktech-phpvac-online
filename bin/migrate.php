<?php

/**
 * Идемпотентное применение индексов к существующей базе.
 *
 * @spec REQ-DATA-01
 *
 * Запуск: php bin/migrate.php
 * Для чистой базы достаточно php bin/reset-db.php — индексы уже в data/schema.sql.
 */

require __DIR__ . '/../lib/bootstrap.php';

$db = db();

$statements = array(
    'ux_invoices_client_period' => 'CREATE UNIQUE INDEX IF NOT EXISTS ux_invoices_client_period ON invoices(client_id, period)',
    'cargo_client' => 'CREATE INDEX IF NOT EXISTS cargo_client ON cargo(client_id)',
);

foreach ($statements as $name => $sql) {
    try {
        $db->exec($sql);
        echo 'OK   ' . $name . PHP_EOL;
    } catch (Throwable $e) {
        echo 'FAIL ' . $name . ': ' . $e->getMessage() . PHP_EOL;
        echo 'Проверьте дубли пар (client_id, period) в invoices.' . PHP_EOL;
        exit(1);
    }
}

echo 'Индексы применены.' . PHP_EOL;
