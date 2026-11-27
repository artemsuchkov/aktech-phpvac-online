<?php
require __DIR__ . '/../../lib/bootstrap.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Allow: POST');
    json_out(array('error' => 'Метод не поддерживается. Используйте POST.'), 405);
}

$period = isset($_POST['period']) ? trim($_POST['period']) : '';
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period)) {
    json_out(array('error' => 'Неверный месяц. Ожидается формат YYYY-MM, например 2026-10.'), 400);
}

try {
    json_out(billing_apply_period($period));
} catch (Exception $e) {
    json_out(array('error' => 'Не удалось применить изменения: ' . $e->getMessage()), 500);
}
