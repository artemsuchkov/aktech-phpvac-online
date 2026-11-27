<?php

/**
 * Golden fixture октября 2026.
 *
 * @spec REQ-TEST-01 REQ-TEST-02
 *
 * Файл заморожен на этапе E0 и является оракулом приёмки (раздел 9 спецификации
 * plans/spec-volume-split.md). После CP-1 файл не редактируется: расхождение
 * реализации с этими числами означает ошибку реализации, а не ошибку fixture.
 *
 * Все суммы — строки с двумя знаками и точкой, проценты — числа с одним знаком.
 */

return array(
    'period' => '2026-10',

    // Раздел 9.1: доли по рейсам. Клиенты внутри рейса — по возрастанию client_id.
    'trips' => array(
        5 => array(
            'number' => 'КЗН-1105',
            'cost' => '81900.00',
            'fallback' => null,
            'clients' => array(
                array('client_id' => 5, 'volume_m3' => 0.0, 'percent' => 0.0, 'amount' => '0.00'),
                array('client_id' => 6, 'volume_m3' => 6.2, 'percent' => 100.0, 'amount' => '81900.00'),
            ),
        ),
        6 => array(
            'number' => 'КЗН-1106',
            'cost' => '50000.00',
            'fallback' => null,
            'clients' => array(
                array('client_id' => 3, 'volume_m3' => 4.0, 'percent' => 33.4, 'amount' => '16666.67'),
                array('client_id' => 4, 'volume_m3' => 4.0, 'percent' => 33.3, 'amount' => '16666.67'),
                array('client_id' => 5, 'volume_m3' => 4.0, 'percent' => 33.3, 'amount' => '16666.66'),
            ),
        ),
        7 => array(
            'number' => 'СПБ-1107',
            'cost' => '51614.07',
            'fallback' => null,
            'clients' => array(
                array('client_id' => 1, 'volume_m3' => 18.6, 'percent' => 67.6, 'amount' => '34909.88'),
                array('client_id' => 2, 'volume_m3' => 3.1, 'percent' => 11.3, 'amount' => '5818.31'),
                array('client_id' => 4, 'volume_m3' => 2.0, 'percent' => 7.3, 'amount' => '3753.75'),
                array('client_id' => 5, 'volume_m3' => 3.8, 'percent' => 13.8, 'amount' => '7132.13'),
            ),
        ),
        8 => array(
            'number' => 'НН-1108',
            'cost' => '53400.00',
            'fallback' => 'equal',
            'clients' => array(
                array('client_id' => 2, 'volume_m3' => 0.0, 'percent' => 33.4, 'amount' => '17800.00'),
                array('client_id' => 5, 'volume_m3' => 0.0, 'percent' => 33.3, 'amount' => '17800.00'),
                array('client_id' => 6, 'volume_m3' => 0.0, 'percent' => 33.3, 'amount' => '17800.00'),
            ),
        ),
        9 => array(
            'number' => 'СПБ-1109',
            'cost' => '65540.15',
            'fallback' => null,
            'clients' => array(
                array('client_id' => 2, 'volume_m3' => 0.0, 'percent' => 0.0, 'amount' => '0.00'),
                array('client_id' => 3, 'volume_m3' => 2.1, 'percent' => 13.1, 'amount' => '8602.15'),
                array('client_id' => 4, 'volume_m3' => 2.4, 'percent' => 15.0, 'amount' => '9831.02'),
                array('client_id' => 5, 'volume_m3' => 11.5, 'percent' => 71.9, 'amount' => '47106.98'),
            ),
        ),
        10 => array(
            'number' => 'ВРН-1110',
            'cost' => '42100.00',
            'fallback' => null,
            'clients' => array(
                array('client_id' => 2, 'volume_m3' => 0.0, 'percent' => 0.0, 'amount' => '0.00'),
                array('client_id' => 3, 'volume_m3' => 1.0, 'percent' => 100.0, 'amount' => '42100.00'),
            ),
        ),
        11 => array(
            'number' => 'МСК-1111',
            'cost' => '48750.50',
            'fallback' => null,
            'clients' => array(
                array('client_id' => 1, 'volume_m3' => 8.0, 'percent' => 80.0, 'amount' => '39000.40'),
                array('client_id' => 2, 'volume_m3' => 2.0, 'percent' => 20.0, 'amount' => '9750.10'),
            ),
        ),
        12 => array(
            'number' => 'ВРН-1112',
            'cost' => '61306.08',
            'fallback' => null,
            'clients' => array(
                array('client_id' => 3, 'volume_m3' => 0.0, 'percent' => 0.0, 'amount' => '0.00'),
                array('client_id' => 5, 'volume_m3' => 0.0, 'percent' => 0.0, 'amount' => '0.00'),
                array('client_id' => 6, 'volume_m3' => 3.6, 'percent' => 100.0, 'amount' => '61306.08'),
            ),
        ),
    ),

    // Сумма стоимостей рейсов октября и, одновременно, сумма долей (раздел 9.1).
    'trip_costs_total' => '454610.80',

    // Раздел 9.1, итоговая строка: суммы по клиентам за месяц.
    'client_totals' => array(
        1 => '73910.28',
        2 => '33368.41',
        3 => '67368.82',
        4 => '30251.44',
        5 => '88705.77',
        6 => '161006.08',
    ),

    // Раздел 9.2: предпросмотр 2026-10. Порядок — по возрастанию client_id.
    'preview' => array(
        'clients' => array(
            array(
                'client_id' => 1, 'name' => 'ООО «Хрустим»', 'invoice_id' => 12,
                'status' => 'draft', 'sent_at' => null, 'exported_at' => null,
                'before' => '7083.88', 'after' => '73910.28', 'diff' => '66826.40',
                'changed' => true, 'export_reset' => false,
            ),
            array(
                'client_id' => 2, 'name' => 'ООО «Родник»', 'invoice_id' => 10,
                'status' => 'sent', 'sent_at' => '2026-11-03 10:40', 'exported_at' => '2026-11-04 11:05',
                'before' => '173092.95', 'after' => '33368.41', 'diff' => '-139724.54',
                'changed' => true, 'export_reset' => true,
            ),
            array(
                'client_id' => 3, 'name' => 'ООО «Молочный двор»', 'invoice_id' => 7,
                'status' => 'draft', 'sent_at' => null, 'exported_at' => null,
                'before' => '101736.72', 'after' => '67368.82', 'diff' => '-34367.90',
                'changed' => true, 'export_reset' => false,
            ),
            array(
                'client_id' => 4, 'name' => 'ООО «Пекарня Злата»', 'invoice_id' => 9,
                'status' => 'sent', 'sent_at' => '2026-11-06 15:20', 'exported_at' => null,
                'before' => '17894.80', 'after' => '30251.44', 'diff' => '12356.64',
                'changed' => true, 'export_reset' => false,
            ),
            array(
                'client_id' => 5, 'name' => 'ООО «Упаковка Плюс»', 'invoice_id' => 11,
                'status' => 'draft', 'sent_at' => null, 'exported_at' => null,
                'before' => '24392.58', 'after' => '88705.77', 'diff' => '64313.19',
                'changed' => true, 'export_reset' => false,
            ),
            array(
                'client_id' => 6, 'name' => 'ООО «Мясной ряд»', 'invoice_id' => 8,
                'status' => 'sent', 'sent_at' => '2026-11-03 10:40', 'exported_at' => '2026-11-04 11:05',
                'before' => '130409.85', 'after' => '161006.08', 'diff' => '30596.23',
                'changed' => true, 'export_reset' => true,
            ),
        ),
        'total_before' => '454610.78',
        'total_after' => '454610.80',
        'total_diff' => '0.02',
        'will_create' => 0,
        'will_update' => 6,
        'unchanged' => 0,
        'will_reset_export' => array(8, 10),
        'fallback_trips' => array(
            array('trip_id' => 8, 'number' => 'НН-1108', 'reason' => 'equal'),
        ),
    ),

    // Раздел 9.3: применение 2026-10.
    'apply' => array(
        'created' => 0,
        'updated' => 6,
        'unchanged' => 0,
        'export_reset' => array(8, 10),
        'total_before' => '454610.78',
        'total_after' => '454610.80',
        // Второй вызов того же периода.
        'repeat' => array(
            'created' => 0,
            'updated' => 0,
            'unchanged' => 6,
            'export_reset' => array(),
        ),
        // Статусы и даты, которые не должны измениться (REQ-BILL-05).
        'invoices_after' => array(
            7 => array('status' => 'draft', 'sent_at' => null, 'exported_at' => null),
            8 => array('status' => 'sent', 'sent_at' => '2026-11-03 10:40', 'exported_at' => null),
            9 => array('status' => 'sent', 'sent_at' => '2026-11-06 15:20', 'exported_at' => null),
            10 => array('status' => 'sent', 'sent_at' => '2026-11-03 10:40', 'exported_at' => null),
            11 => array('status' => 'draft', 'sent_at' => null, 'exported_at' => null),
            12 => array('status' => 'draft', 'sent_at' => null, 'exported_at' => null),
        ),
    ),

    // Полный контракт trip_split(11) из раздела 7.1 (REQ-API-SPLIT-01).
    'trip_11_response' => array(
        'trip_id' => 11,
        'number' => 'МСК-1111',
        'departure_date' => '2026-10-24 15:30',
        'status' => 'delivered',
        'cost' => '48750.50',
        'weight_total_kg' => 2120,
        'volume_total_m3' => 10.0,
        'clients_count' => 2,
        'fallback' => null,
        'clients' => array(
            array(
                'client_id' => 1, 'name' => 'ООО «Хрустим»', 'cargo_count' => 2,
                'weight_kg' => 120, 'volume_m3' => 8.0, 'share' => 0.8,
                'percent' => 80.0, 'amount' => '39000.40',
            ),
            array(
                'client_id' => 2, 'name' => 'ООО «Родник»', 'cargo_count' => 1,
                'weight_kg' => 2000, 'volume_m3' => 2.0, 'share' => 0.2,
                'percent' => 20.0, 'amount' => '9750.10',
            ),
        ),
        'total_amount' => '48750.50',
        'difference' => '0.00',
    ),
);
