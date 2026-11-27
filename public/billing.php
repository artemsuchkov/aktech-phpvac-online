<?php
require __DIR__ . '/../lib/bootstrap.php';

$months = db()->query("SELECT DISTINCT m FROM (
        SELECT substr(departure_date, 1, 7) AS m FROM trips WHERE departure_date <> ''
        UNION
        SELECT period AS m FROM invoices WHERE period <> ''
    ) AS months
    WHERE m GLOB '[0-9][0-9][0-9][0-9]-[0-9][0-9]'
    ORDER BY m DESC")->fetchAll(PDO::FETCH_COLUMN);

$month = isset($_GET['month']) ? trim($_GET['month']) : '';
if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month)) {
    $month = $months ? $months[0] : date('Y-m');
}
if (!in_array($month, $months, true)) {
    $months[] = $month;
    rsort($months);
}

page_header('Счета за месяц');
?>
<h1>Счета за месяц</h1>
<p class="hint">Выберите месяц и нажмите «Показать», чтобы сравнить текущие счета с расчётом по новому правилу.</p>

<form id="billing_filter" class="filter" method="get">
    Месяц:
    <select name="month">
        <?php foreach ($months as $m): ?>
            <option value="<?= h($m) ?>"<?= $m === $month ? ' selected' : '' ?>><?= h($m) ?></option>
        <?php endforeach; ?>
    </select>
    <button type="submit">Показать</button>
</form>

<div id="billing_applied"></div>
<div id="billing_result" class="billing-result"></div>

<script src="js/billing.js"></script>
<?php page_footer();
