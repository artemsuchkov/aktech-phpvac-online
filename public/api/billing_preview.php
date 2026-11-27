<?php
require __DIR__ . '/../../lib/bootstrap.php';

$period = isset($_GET['period']) ? trim($_GET['period']) : '';
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
    json_out(array('error' => 'Неверный месяц. Ожидается формат YYYY-MM, например 2026-10.'), 400);
}

json_out(billing_preview_period($period));
