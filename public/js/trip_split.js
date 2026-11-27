/**
 * Блок «Распределение стоимости» в карточке рейса.
 *
 * @spec REQ-UI-TRIP-01 REQ-UI-TRIP-02 REQ-UI-TRIP-03 REQ-UI-TRIP-04
 *       REQ-UI-TRIP-05 REQ-UI-TRIP-06
 *
 * Данные берутся из api/trip_split.php, серверного дублирующего расчёта нет.
 */
$(function () {
    var $block = $('#trip-split');
    if (!$block.length) {
        return;
    }

    var tripId = $block.data('trip-id');
    var $status = $block.find('[data-role="status"]');
    var $warning = $block.find('[data-role="warning"]');
    var $table = $block.find('[data-role="table"]');
    var $rows = $block.find('[data-role="rows"]');
    var $totals = $block.find('[data-role="totals"]');

    function setStatus(text, isError) {
        $status
            .text(text || '')
            .toggleClass('msg-error', !!isError)
            .prop('hidden', !text);
    }

    function render(data) {
        $rows.empty();
        $totals.empty();

        if (!data.clients || !data.clients.length) {
            $rows.append('<tr><td colspan="6" class="empty">Грузов нет</td></tr>');
        } else {
            $.each(data.clients, function (i, client) {
                $rows.append(
                    '<tr>' +
                    '<td>' + esc(client.name) + '</td>' +
                    '<td class="r">' + client.cargo_count + '</td>' +
                    '<td class="r">' + num(client.weight_kg) + '</td>' +
                    '<td class="r">' + num(client.volume_m3) + '</td>' +
                    '<td class="r">' + num(client.percent) + '</td>' +
                    '<td class="r">' + money(client.amount) + '</td>' +
                    '</tr>'
                );
            });
        }

        $totals.append(
            '<tr class="total"><td colspan="5">Итого по клиентам</td>' +
            '<td class="r">' + money(data.total_amount) + '</td></tr>' +
            '<tr class="total"><td colspan="5">Стоимость рейса</td>' +
            '<td class="r">' + money(data.cost) + '</td></tr>' +
            '<tr class="total"><td colspan="5">Расхождение</td>' +
            '<td class="r">' + money(data.difference) + '</td></tr>'
        );

        var warning = '';
        if (data.fallback === 'equal') {
            warning = 'Объёмы грузов не заполнены — стоимость разделена поровну.';
        }
        $warning.text(warning).prop('hidden', !warning);

        setStatus('');
        $table.prop('hidden', false);
    }

    function fail(xhr) {
        $table.prop('hidden', true);
        $warning.prop('hidden', true);

        var message = 'Не удалось загрузить распределение стоимости.';
        if (xhr && xhr.responseJSON && xhr.responseJSON.message) {
            message += ' ' + xhr.responseJSON.message;
        }
        setStatus(message, true);
    }

    $table.prop('hidden', true);
    $warning.prop('hidden', true);
    setStatus('Загрузка…', false);

    $.getJSON('api/trip_split.php', { trip_id: tripId })
        .done(render)
        .fail(fail);
});
