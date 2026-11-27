<?php
require __DIR__ . '/../lib/bootstrap.php';

$periods = db()->query("SELECT DISTINCT period FROM invoices ORDER BY period DESC")->fetchAll(PDO::FETCH_COLUMN);
$period = isset($_GET['period']) ? $_GET['period'] : '';
if (!in_array($period, $periods) && $periods) {
    $period = $periods[0];
}

$st = db()->prepare("SELECT i.*, cl.name AS client_name
    FROM invoices i
    JOIN clients cl ON cl.id = i.client_id
    WHERE i.period = ?
    ORDER BY cl.name");
$st->execute(array($period));
$invoices = $st->fetchAll();

$total = 0;
foreach ($invoices as $invoice) {
    $total += $invoice['total'];
}

page_header('Счета');
?>
<h1>Счета клиентов</h1>

<?php if (!empty($_GET['msg'])): ?>
    <div class="msg"><?= h($_GET['msg']) ?></div>
<?php endif; ?>

<form class="filter" method="get">
    Месяц:
    <select name="period" onchange="this.form.submit()">
        <?php foreach ($periods as $p): ?>
            <option value="<?= h($p) ?>"<?= $p == $period ? ' selected' : '' ?>><?= h($p) ?></option>
        <?php endforeach; ?>
    </select>
    <a href="export_1c.php">Выгрузить отправленные счета в 1С</a>
</form>

<table class="grid">
    <thead>
    <tr>
        <th>Счёт</th>
        <th>Клиент</th>
        <th>Статус</th>
        <th class="r">Сумма, ₽</th>
        <th>Отправлен</th>
        <th>Выгружен в 1С</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($invoices as $invoice): ?>
        <tr>
            <td><a href="invoice.php?id=<?= $invoice['id'] ?>">№ <?= $invoice['id'] ?></a></td>
            <td><?= h($invoice['client_name']) ?></td>
            <td><?= h(invoice_status_name($invoice['status'])) ?></td>
            <td class="r"><?= money($invoice['total']) ?></td>
            <td><?= h(format_dt($invoice['sent_at'])) ?></td>
            <td><?= h(format_dt($invoice['exported_at'])) ?></td>
        </tr>
    <?php endforeach; ?>
    <?php if (!$invoices): ?>
        <tr><td colspan="6" class="empty">Счетов нет</td></tr>
    <?php endif; ?>
    <tr class="total">
        <td colspan="3">Итого</td>
        <td class="r"><?= money($total) ?></td>
        <td colspan="2"></td>
    </tr>
    </tbody>
</table>

<h2>Сформировать счета за месяц</h2>
<form class="actions" method="post" action="billing_run.php">
    <input type="month" name="period" value="<?= h($period) ?>">
    <button type="submit">Сформировать</button> <button type="button" id="prew">Предпросмотр</button>
</form>
<div class="billing_preview"></div>

<script>
$(function () {
    var $preview = $('.billing_preview');
    var $period = $('.actions input[name=period]');

    function errorText(xhr, fallback) {
        if (xhr.responseJSON && xhr.responseJSON.error) {
            return xhr.responseJSON.error;
        }
        return fallback;
    }

    function renderPreview(data) {
        if (!data.clients || !data.clients.length) {
            $preview.html('<p class="empty">За ' + esc(data.period) + ' нечего формировать: нет рейсов и счетов.</p>');
            return;
        }

        var html = '<h3>Предпросмотр за ' + esc(data.period) + '</h3>' +
            '<table class="grid"><thead><tr>' +
            '<th>Клиент</th><th>Счёт</th>' +
            '<th class="r">Было, ₽</th><th class="r">Станет, ₽</th><th class="r">Изменение, ₽</th>' +
            '</tr></thead><tbody>';

        $.each(data.clients, function (i, c) {
            var diff = Number(c.diff);
            var cls = diff < 0 ? ' negative' : (diff > 0 ? ' positive' : '');
            html += '<tr>' +
                '<td>' + esc(c.name) + '</td>' +
                '<td>' + (c.invoice_id ? '№ ' + esc(c.invoice_id) : '<span class="new">новый</span>') + '</td>' +
                '<td class="r">' + money(c.before) + '</td>' +
                '<td class="r">' + money(c.after) + '</td>' +
                '<td class="r' + cls + '">' + money(c.diff) + '</td>' +
                '</tr>';
        });

        html += '<tr class="total">' +
            '<td colspan="2">Итого</td>' +
            '<td class="r">' + money(data.total_before) + '</td>' +
            '<td class="r">' + money(data.total_after) + '</td>' +
            '<td class="r">' + money(Number(data.total_after) - Number(data.total_before)) + '</td>' +
            '</tr></tbody></table>' +
            '<p class="preview_actions"><button type="button" id="apply">Применить изменения</button> ' +
            '<span class="apply_status"></span></p>';

        $preview.html(html);
    }

    $('#prew').on('click', function () {
        var period = $period.val();
        $preview.html('<p class="empty">Загрузка…</p>');
        $.getJSON('api/billing_preview.php', { period: period })
            .done(renderPreview)
            .fail(function (xhr) {
                $preview.html('<div class="msg error">' + esc(errorText(xhr, 'Не удалось получить предпросмотр')) + '</div>');
            });
    });

    $preview.on('click', '#apply', function () {
        var $btn = $(this);
        var $status = $preview.find('.apply_status');
        $btn.prop('disabled', true);
        $status.text('Применение…');
        $.post('api/billing_apply.php', { period: $period.val() })
            .done(function (data) {
                var msg = 'Счета за ' + data.period + ': создано ' + data.created +
                    ', обновлено ' + data.updated + ', без изменений ' + data.unchanged;
                window.location.href = 'invoices.php?period=' + encodeURIComponent(data.period) +
                    '&msg=' + encodeURIComponent(msg);
            })
            .fail(function (xhr) {
                $status.html('<span class="error">' + esc(errorText(xhr, 'Не удалось применить изменения')) + '</span>');
                $btn.prop('disabled', false);
            });
    });
});
</script>
<?php page_footer();
