<?php

/**
 * Экран «Счета за месяц»: предпросмотр «было / стало» и применение пересчёта.
 *
 * @spec REQ-UI-BILL-01 REQ-UI-BILL-02 REQ-UI-BILL-03 REQ-UI-BILL-04 REQ-UI-BILL-05
 *       REQ-UI-BILL-06 REQ-UI-BILL-07 REQ-UI-BILL-08 REQ-UI-BILL-09 REQ-UI-BILL-10
 */

require __DIR__ . '/../lib/bootstrap.php';

$periods = db()->query('SELECT DISTINCT period FROM invoices ORDER BY period DESC')->fetchAll(PDO::FETCH_COLUMN);

$requested = isset($_GET['period']) ? $_GET['period'] : '';
if (billing_period_valid($requested)) {
    $period = $requested;
} elseif ($periods) {
    $period = $periods[0];
} else {
    $period = date('Y-m');
}

page_header('Счета за месяц');
?>
<h1>Счета за месяц</h1>

<div class="msg" data-role="message" hidden></div>

<form class="filter" id="billing-filter">
    Месяц:
    <input type="month" name="period" value="<?= h($period) ?>">
    <button type="submit">Показать</button>
    <a href="invoices.php">Счета клиентов</a>
</form>

<div class="msg msg-warn" data-role="export-warning" hidden></div>
<div class="msg msg-warn" data-role="fallback-warning" hidden></div>
<div class="msg" data-role="status">Загрузка…</div>

<table class="grid" data-role="table" hidden>
    <thead>
    <tr>
        <th>Клиент</th>
        <th>Счёт</th>
        <th class="r">Сумма сейчас, ₽</th>
        <th class="r">По новому правилу, ₽</th>
        <th class="r">Разница, ₽</th>
    </tr>
    </thead>
    <tbody data-role="rows"></tbody>
    <tfoot data-role="totals"></tfoot>
</table>

<div class="actions">
    <button type="button" data-role="apply" disabled>Применить</button>
</div>

<script src="js/billing.js"></script>
<?php page_footer();
