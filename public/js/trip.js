$(function () {
    var $table = $('.trip_api');
    if (!$table.length) {
        return;
    }

    var $tbody = $table.find('tbody');
    var tripId = $table.data('trip-id');

    // На всякий случай: если data-атрибута нет, берём id из адресной строки.
    if (!tripId) {
        tripId = new URLSearchParams(window.location.search).get('id');
    }
    if (!tripId) {
        return;
    }

    function num2(x) {
        return Number(x || 0).toLocaleString('ru-RU', { maximumFractionDigits: 2 });
    }

    function showMessage(text) {
        $tbody.empty();
        $tbody.append('<tr><td colspan="6" class="empty">' + esc(text) + '</td></tr>');
    }

    $.ajax({
        url: 'api/trip_split.php',
        type: 'GET',
        data: { trip_id: tripId },
        dataType: 'json'
    }).done(function (data) {
        if (!data || data.error) {
            showMessage(data && data.error ? data.error : 'Не удалось получить данные');
            return;
        }

        var clients = data.clients || [];
        $tbody.empty();

        if (!clients.length) {
            showMessage('Данных нет');
            return;
        }

        var totals = {
            cargo_count: 0,
            weight_kg: 0,
            volume_m3: 0,
            share: 0,
            amount: 0
        };

        $.each(clients, function (i, c) {
            var weight = parseFloat(c.weight_kg) || 0;
            var volume = parseFloat(c.volume_m3) || 0;
            var share = parseFloat(c.share) || 0;
            var amount = parseFloat(c.amount) || 0;
            var count = parseInt(c.cargo_count, 10) || 0;

            totals.cargo_count += count;
            totals.weight_kg += weight;
            totals.volume_m3 += volume;
            totals.share += share;
            totals.amount += amount;

            $tbody.append(
                '<tr>' +
                '<td>' + esc(c.name) + '</td>' +
                '<td class="r">' + count + '</td>' +
                '<td class="r">' + num(weight) + '</td>' +
                '<td class="r">' + num2(volume) + '</td>' +
                '<td class="r">' + num(share * 100) + '</td>' +
                '<td class="r">' + money(amount) + '</td>' +
                '</tr>'
            );
        });

        // Итоговая строка: сумма по всем клиентам и стоимость рейса.
        $tbody.append(
            '<tr class="total">' +
            '<td>Итого по клиентам</td>' +
            '<td class="r">' + totals.cargo_count + '</td>' +
            '<td class="r">' + num(totals.weight_kg) + '</td>' +
            '<td class="r">' + num2(totals.volume_m3) + '</td>' +
            '<td class="r">' + num(totals.share * 100) + '</td>' +
            '<td class="r">' + money(totals.amount) + '</td>' +
            '</tr>' +
            '<tr class="total">' +
            '<td colspan="5">Стоимость рейса</td>' +
            '<td class="r">' + money(parseFloat(data.cost) || 0) + '</td>' +
            '</tr>'
        );
    }).fail(function () {
        showMessage('Ошибка загрузки данных');
    });
});
