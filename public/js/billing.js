/**
 * Экран «Счета за месяц»: предпросмотр и применение пересчёта.
 *
 * @spec REQ-UI-BILL-02 REQ-UI-BILL-03 REQ-UI-BILL-04 REQ-UI-BILL-05
 *       REQ-UI-BILL-06 REQ-UI-BILL-07 REQ-UI-BILL-08 REQ-UI-BILL-09 REQ-UI-BILL-10
 */
$(function () {
    var $form = $('#billing-filter');
    if (!$form.length) {
        return;
    }

    var $period = $form.find('input[name="period"]');
    var $message = $('[data-role="message"]');
    var $status = $('[data-role="status"]');
    var $exportWarning = $('[data-role="export-warning"]');
    var $fallbackWarning = $('[data-role="fallback-warning"]');
    var $table = $('[data-role="table"]');
    var $rows = $('[data-role="rows"]');
    var $totals = $('[data-role="totals"]');
    var $apply = $('[data-role="apply"]');

    var preview = null;
    var busy = false;
    var statusNames = { draft: 'черновик', sent: 'отправлен' };

    function setStatus(text, isError) {
        $status
            .text(text || '')
            .toggleClass('msg-error', !!isError)
            .prop('hidden', !text);
    }

    function setMessage(text, isError) {
        $message
            .text(text || '')
            .toggleClass('msg-error', !!isError)
            .prop('hidden', !text);
    }

    function errorText(xhr, fallback) {
        if (xhr && xhr.responseJSON && xhr.responseJSON.message) {
            return fallback + ' ' + xhr.responseJSON.message;
        }
        return fallback;
    }

    function moneyClass(value) {
        var number = Number(value);
        if (number > 0) {
            return 'diff-up';
        }
        if (number < 0) {
            return 'diff-down';
        }
        return '';
    }

    function invoiceLabel(client) {
        if (!client.invoice_id) {
            return '—';
        }
        var label = '№ ' + client.invoice_id;
        if (client.status) {
            label += ' · ' + esc(statusNames[client.status] || client.status);
        }
        return label;
    }

    function render(data) {
        preview = data;

        $rows.empty();
        $totals.empty();

        if (!data.clients || !data.clients.length) {
            $rows.append('<tr><td colspan="5" class="empty">За этот месяц нет ни счетов, ни грузов</td></tr>');
        } else {
            $.each(data.clients, function (i, client) {
                $rows.append(
                    '<tr>' +
                    '<td>' + esc(client.name) + '</td>' +
                    '<td>' + invoiceLabel(client) + '</td>' +
                    '<td class="r">' + money(client.before) + '</td>' +
                    '<td class="r">' + money(client.after) + '</td>' +
                    '<td class="r ' + moneyClass(client.diff) + '">' + money(client.diff) + '</td>' +
                    '</tr>'
                );
            });
        }

        $totals.append(
            '<tr class="total">' +
            '<td colspan="2">Итого</td>' +
            '<td class="r">' + money(data.total_before) + '</td>' +
            '<td class="r">' + money(data.total_after) + '</td>' +
            '<td class="r ' + moneyClass(data.total_diff) + '">' + money(data.total_diff) + '</td>' +
            '</tr>'
        );

        var changes = (data.will_create || 0) + (data.will_update || 0);
        $apply
            .prop('disabled', busy || changes === 0)
            .text(changes === 0 ? 'Изменений нет' : 'Применить');

        var exportText = '';
        if (data.will_reset_export && data.will_reset_export.length) {
            exportText = 'Счета № ' + data.will_reset_export.join(', № ') +
                ' уже выгружены в 1С. После применения их суммы изменятся, отметка о выгрузке будет снята, ' +
                'и они попадут в повторную выгрузку.';
        }
        $exportWarning.text(exportText).prop('hidden', !exportText);

        var fallbackText = '';
        if (data.fallback_trips && data.fallback_trips.length) {
            fallbackText = 'Объёмы не заполнены, стоимость разделена поровну: ' +
                $.map(data.fallback_trips, function (trip) { return trip.number; }).join(', ') + '.';
        }
        $fallbackWarning.text(fallbackText).prop('hidden', !fallbackText);

        $table.prop('hidden', false);
        setStatus('');
    }

    function load() {
        var period = $period.val();
        if (!period) {
            setStatus('Выберите месяц.', true);
            return;
        }

        busy = true;
        $apply.prop('disabled', true);
        $table.prop('hidden', true);
        setStatus('Загрузка…', false);

        $.getJSON('api/billing_preview.php', { period: period })
            .done(function (data) {
                busy = false;
                render(data);
            })
            .fail(function (xhr) {
                busy = false;
                preview = null;
                $apply.prop('disabled', true);
                setStatus(errorText(xhr, 'Не удалось получить предпросмотр.'), true);
            });
    }

    function apply() {
        if (!preview || busy) {
            return;
        }

        var changes = (preview.will_create || 0) + (preview.will_update || 0);
        var text = 'Пересчитать счета за ' + preview.period + '? Изменятся счета: ' + changes + '.';
        if (preview.will_reset_export && preview.will_reset_export.length) {
            text += ' Счета № ' + preview.will_reset_export.join(', № ') + ' будут повторно выгружены в 1С.';
        }
        if (!window.confirm(text)) {
            return;
        }

        busy = true;
        $apply.prop('disabled', true);
        setStatus('Применяем…', false);
        setMessage('');

        $.post('api/billing_apply.php', { period: preview.period }, null, 'json')
            .done(function (result) {
                busy = false;
                var message = 'Готово: создано ' + result.created +
                    ', обновлено ' + result.updated +
                    ', без изменений ' + result.unchanged + '.';
                if (result.export_reset && result.export_reset.length) {
                    message += ' Снята отметка о выгрузке у счетов № ' +
                        result.export_reset.join(', № ') + ' — они попадут в повторную выгрузку в 1С.';
                }
                setMessage(message, false);
                load();
            })
            .fail(function (xhr) {
                busy = false;
                setStatus(errorText(xhr, 'Не удалось применить пересчёт.'), true);
                $apply.prop('disabled', false);
            });
    }

    $form.on('submit', function (event) {
        event.preventDefault();
        setMessage('');
        load();
    });

    $apply.on('click', apply);

    load();
});
