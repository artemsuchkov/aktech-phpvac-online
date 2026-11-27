<?php

function db()
{
    static $pdo = null;

    if ($pdo === null) {
        // @spec REQ-TEST-03 — тесты работают на копии БД через APP_DB_FILE.
        $file = getenv('APP_DB_FILE');
        if ($file === false || $file === '') {
            $file = __DIR__ . '/../data/app.sqlite';
        }
        if (!file_exists($file)) {
            die('База не создана. Запустите: php bin/reset-db.php');
        }
        $pdo = new PDO('sqlite:' . $file);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec('PRAGMA foreign_keys = ON');
    }

    return $pdo;
}
