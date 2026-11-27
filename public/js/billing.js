$(function () {
    var $result = $('#billing_result');
    var $applied = $('#billing_applied');
    var period = $('#billing_filter select[name=month]').val();

    function errorText(xhr, fallback) {
        if (xhr && xhr.responseJSON && xhr.responseJSON.error) {
            return xhr.responseJSON.error;
        }
        return fallback;
    }

    function diffClass(diff) {
        return diff < 0 ? ' negative' : (diff > 0 ? ' positive' : '');
    }

    function renderPreview(data) {
        if (!data.clients || !data.clients.length) {
            $result.html('<p class="empty">За ' + esc(data.period) + ' нет рейсов и счетов.</p>');
            return;
        }

        var html = '<h2>Расчёт за ' + esc(data.period) + '</h2>' +
            '<table class="grid"><thead><tr>' +
            '<th>Клиент</th><th>Счёт</th>' +
            '<th class="r">Сейчас, ₽</th>' +
            '<th class="r">По новому правилу, ₽</th>' +
            '<th class="r">Разница, ₽</th>' +
            '</tr></thead><tbody>';

        $.each(data.clients, function (i, c) {
            var diff = Number(c.diff);
            html += '<tr>' +
                '<td>' + esc(c.name) + '</td>' +
                '<td>' + (c.invoice_id ? '№ ' + esc(c.invoice_id) : '<span class="new">новый</span>') + '</td>' +
                '<td class="r">' + money(c.before) + '</td>' +
                '<td class="r">' + money(c.after) + '</td>' +
                '<td class="r' + diffClass(diff) + '">' + money(diff) + '</td>' +
                '</tr>';
        });

        var totalDiff = Number(data.total_after) - Number(data.total_before);
        html += '<tr class="total">' +
            '<td colspan="2">Итого</td>' +
            '<td class="r">' + money(data.total_before) + '</td>' +
            '<td class="r">' + money(data.total_after) + '</td>' +
            '<td class="r' + diffClass(totalDiff) + '">' + money(totalDiff) + '</td>' +
            '</tr></tbody></table>' +
            '<p class="billing_actions">' +
            '<button type="button" id="billing_apply">Применить</button> ' +
            '<span class="apply_status"></span></p>';

        $result.html(html);
    }

    function renderApplied(data) {
        var actions = { created: 'создан', updated: 'обновлён', unchanged: 'без изменений' };

        var html = '<div class="msg">Счета за ' + esc(data.period) + ' применены: создано ' +
            data.created + ', обновлено ' + data.updated + ', без изменений ' + data.unchanged + '.</div>';

        var changed = $.grep(data.clients || [], function (c) {
            return c.action !== 'unchanged';
        });

        if (!changed.length) {
            html += '<p class="hint">Все счета уже соответствуют новому правилу — изменений нет.</p>';
        } else {
            html += '<h3>Что изменилось</h3>' +
                '<table class="grid"><thead><tr>' +
                '<th>Клиент</th><th>Счёт</th><th>Действие</th>' +
                '<th class="r">Было, ₽</th><th class="r">Стало, ₽</th><th class="r">Разница, ₽</th>' +
                '</tr></thead><tbody>';

            $.each(changed, function (i, c) {
                var diff = Number(c.diff);
                html += '<tr>' +
                    '<td>' + esc(c.name) + '</td>' +
                    '<td>№ ' + esc(c.invoice_id) + '</td>' +
                    '<td>' + esc(actions[c.action] || c.action) + '</td>' +
                    '<td class="r">' + money(c.before) + '</td>' +
                    '<td class="r">' + money(c.after) + '</td>' +
                    '<td class="r' + diffClass(diff) + '">' + money(diff) + '</td>' +
                    '</tr>';
            });

            html += '</tbody></table>';
        }

        $applied.html(html);
        if ($applied[0] && $applied[0].scrollIntoView) {
            $applied[0].scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
    }

    function load() {
        $result.html('<p class="empty">Загрузка…</p>');
        $.getJSON('api/billing_preview.php', { period: period })
            .done(renderPreview)
            .fail(function (xhr) {
                $result.html('<div class="msg error">' +
                    esc(errorText(xhr, 'Не удалось получить расчёт')) + '</div>');
            });
    }

    $result.on('click', '#billing_apply', function () {
        if (!window.confirm('Применить новые суммы за ' + period + '?\n' +
            'Счета за этот месяц будут пересчитаны по новому правилу.')) {
            return;
        }

        var $btn = $(this);
        var $status = $result.find('.apply_status');
        $btn.prop('disabled', true);
        $status.text('Применение…');

        $.post('api/billing_apply.php', { period: period })
            .done(function (data) {
                renderApplied(data);
                load();
            })
            .fail(function (xhr) {
                $status.html('<span class="error">' +
                    esc(errorText(xhr, 'Не удалось применить изменения')) + '</span>');
                $btn.prop('disabled', false);
            });
    });

    load();
});
