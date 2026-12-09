<?php
declare(strict_types=1);

require_once __DIR__ . '/callcenter.php';
require_once __DIR__ . '/pdf_unicode.php';

function queue_missed_report_filters_from_schedule(array $schedule, array $period): array
{
    $queueIds = preg_split(
        '/\s*,\s*/',
        trim((string) ($schedule['filter_queue_id'] ?? '')),
        -1,
        PREG_SPLIT_NO_EMPTY
    ) ?: [];
    return [
        'date_from' => $period['date_from'],
        'date_to' => $period['date_to'],
        'queue_id' => $queueIds,
        'phone' => preg_replace('/\D+/', '', (string) ($schedule['filter_phone'] ?? '')) ?? '',
        'mail_status' => trim((string) ($schedule['filter_mail_status'] ?? '')),
    ];
}

function queue_missed_report_queue_map(string $deptId): array
{
    $queueMap = [];
    foreach (scoped('queues') as $queue) {
        if ((string) ($queue['dept'] ?? '') !== $deptId) {
            continue;
        }
        $queueId = trim((string) ($queue['id'] ?? ''));
        if ($queueId === '') {
            continue;
        }
        $queueMap[$queueId] = [
            'dept' => $deptId,
            'name' => trim((string) ($queue['name'] ?? '')) ?: $queueId,
            'extension' => trim((string) ($queue['exten'] ?? '')) ?: $queueId,
        ];
    }
    ksort($queueMap, SORT_NATURAL);
    return $queueMap;
}

function queue_missed_report_rows(string $deptId, array $filters, int $limit = 25000): array
{
    $queueMap = queue_missed_report_queue_map($deptId);
    if (!$queueMap) {
        return ['rows' => [], 'total' => 0];
    }
    $internalNumbers = array_values(array_unique(array_filter(array_map(
        static fn(array $extension): string => (string) ($extension['dept'] ?? '') === $deptId
            ? (preg_replace('/\D+/', '', (string) ($extension['exten'] ?? '')) ?? '')
            : '',
        store_read('extensions')
    ))));
    $internalNumberSql = $internalNumbers
        ? implode(',', array_map('pbx_sql_literal', $internalNumbers))
        : '';
    $callbackInternalPredicate = $internalNumberSql !== ''
        ? "(cd.src_normalized IN ({$internalNumberSql}) "
            . "OR cd.outbound_cnum IN ({$internalNumberSql}))"
        : 'FALSE';
    $queueFilterInput = $filters['queue_id'] ?? [];
    $queueFilters = is_array($queueFilterInput)
        ? $queueFilterInput
        : preg_split('/\s*,\s*/', (string) $queueFilterInput, -1, PREG_SPLIT_NO_EMPTY);
    $queueFilters = array_values(array_unique(array_filter(array_map(
        static fn(mixed $value): string => trim((string) $value),
        $queueFilters ?: []
    ))));
    $phoneFilter = preg_replace('/\D+/', '', (string) ($filters['phone'] ?? '')) ?? '';
    $mailFilter = trim((string) ($filters['mail_status'] ?? ''));
    $allowedMailFilters = ['', 'sent', 'partial', 'failed', 'pending', 'not_sent'];
    if (!in_array($mailFilter, $allowedMailFilters, true)) {
        $mailFilter = '';
    }
    $queueValues = implode(',', array_map(
        static fn(string $queueId, array $queue): string => '('
            . callcenter_literal($queueId) . ','
            . callcenter_literal((string) $queue['dept']) . ','
            . callcenter_literal((string) $queue['name']) . ','
            . callcenter_literal((string) $queue['extension']) . ')',
        array_keys($queueMap),
        array_values($queueMap)
    ));
    $where = [
        'q.time>=:date_from::date',
        "q.time<(:date_to::date+interval '1 day')",
        "q.event IN ('ABANDON','EXITWITHTIMEOUT')",
    ];
    $params = [
        'date_from' => $filters['date_from'],
        'date_to' => $filters['date_to'],
    ];
    if ($queueFilters) {
        $selectedQueueFilters = array_values(array_filter(
            $queueFilters,
            static fn(string $queueId): bool => isset($queueMap[$queueId])
        ));
        if (!$selectedQueueFilters) {
            $where[] = 'FALSE';
        } else {
            $queuePlaceholders = [];
            foreach ($selectedQueueFilters as $index => $queueId) {
                $parameter = 'queue_id_' . $index;
                $queuePlaceholders[] = ':' . $parameter;
                $params[$parameter] = $queueId;
            }
            $where[] = 'q.queuename IN (' . implode(',', $queuePlaceholders) . ')';
        }
    }
    if ($phoneFilter !== '') {
        $where[] = "regexp_replace(COALESCE(en.data2,''),'[^0-9]','','g') LIKE :phone";
        $params['phone'] = '%' . $phoneFilter . '%';
    }
    $statusExpression = "CASE "
        . "WHEN delivery_count>0 AND sent_count=delivery_count THEN 'sent' "
        . "WHEN sent_count>0 THEN 'partial' "
        . "WHEN failed_count>0 THEN 'failed' "
        . "WHEN pending_count>0 THEN 'pending' "
        . "WHEN recipient_count>0 AND event_time>=now()-interval '2 minutes' THEN 'pending' "
        . "ELSE 'not_sent' END";
    $mailWhere = '';
    if ($mailFilter !== '') {
        $mailWhere = 'WHERE mail_status=:mail_status';
        $params['mail_status'] = $mailFilter;
    }
    $sql = "WITH queue_map(queue_id,dept_id,queue_name,queue_extension) AS (VALUES {$queueValues}), "
        . 'base AS (SELECT q.id AS queue_log_id,q.time AS event_time,q.callid,q.queuename,'
        . 'qm.dept_id,qm.queue_name,qm.queue_extension,q.event,'
        . "COALESCE(en.data2,'') AS caller_number,"
        . "CASE WHEN q.data1~'^[0-9]+$' THEN q.data1::integer END AS exit_position,"
        . "CASE WHEN q.data3~'^[0-9]+$' THEN q.data3::integer ELSE 0 END AS wait_seconds,"
        . 'COALESCE(d.delivery_count,0)::integer AS delivery_count,'
        . 'COALESCE(d.sent_count,0)::integer AS sent_count,'
        . 'COALESCE(d.failed_count,0)::integer AS failed_count,'
        . 'COALESCE(d.pending_count,0)::integer AS pending_count,'
        . "COALESCE(d.delivery_recipients,'') AS delivery_recipients,"
        . "COALESCE(d.error_message,'') AS error_message,d.last_sent_at,"
        . 'COALESCE(r.recipient_count,0)::integer AS recipient_count,'
        . 'cb.calldate AS callback_time,'
        . "COALESCE(NULLIF(cb.outbound_cnum,''),NULLIF(cb.src_normalized,''),cb.src,'') AS callback_extension "
        . 'FROM queue_log q JOIN queue_map qm ON qm.queue_id=q.queuename '
        . 'LEFT JOIN LATERAL (SELECT e.data2 FROM queue_log e '
        . "WHERE e.callid=q.callid AND e.queuename=q.queuename AND e.event='ENTERQUEUE' "
        . 'ORDER BY e.id DESC LIMIT 1) en ON TRUE '
        . 'LEFT JOIN LATERAL (SELECT count(*)::integer AS delivery_count,'
        . "count(*) FILTER (WHERE status='sent')::integer AS sent_count,"
        . "count(*) FILTER (WHERE status='failed')::integer AS failed_count,"
        . "count(*) FILTER (WHERE status='pending')::integer AS pending_count,"
        . "string_agg(recipient_email||' ('||status||')',', ' ORDER BY recipient_email) AS delivery_recipients,"
        . "string_agg(DISTINCT NULLIF(error_message,''),'; ') AS error_message,max(sent_at) AS last_sent_at "
        . 'FROM callcenter_queue_notification_deliveries nd '
        . 'WHERE nd.dept_id=qm.dept_id AND nd.queue_log_id=q.id) d ON TRUE '
        . 'LEFT JOIN LATERAL (SELECT count(*)::integer AS recipient_count '
        . 'FROM callcenter_queue_notification_recipients nr '
        . 'WHERE nr.dept_id=qm.dept_id AND nr.queue_id=q.queuename AND nr.active) r ON TRUE '
        . 'LEFT JOIN LATERAL (SELECT cd.calldate,cd.src_normalized,cd.src,cd.outbound_cnum FROM cdr cd '
        . 'WHERE cd.dept_id=qm.dept_id '
        . "AND regexp_replace(COALESCE(en.data2,''),'[^0-9]','','g')<>'' "
        . "AND right(regexp_replace(COALESCE(cd.dst_normalized,cd.dst,''),'[^0-9]','','g'),10)="
        . "right(regexp_replace(COALESCE(en.data2,''),'[^0-9]','','g'),10) "
        . "AND {$callbackInternalPredicate} "
        . "AND cd.calldate>q.time AND cd.disposition='ANSWERED' "
        . 'ORDER BY cd.calldate,cd.id LIMIT 1) cb ON TRUE '
        . 'WHERE ' . implode(' AND ', $where) . '), '
        . "classified AS (SELECT base.*,{$statusExpression} AS mail_status FROM base), "
        . "filtered AS (SELECT * FROM classified {$mailWhere}), "
        . 'counted AS (SELECT filtered.*,count(*) OVER()::bigint AS total_count FROM filtered) '
        . 'SELECT * FROM counted ORDER BY event_time DESC,queue_log_id DESC LIMIT ' . max(1, min(50000, $limit));
    $rows = callcenter_rows($sql, $params);
    $total = (int) ($rows[0]['total_count'] ?? 0);
    return ['rows' => $rows, 'total' => $total];
}

function queue_missed_report_analytics(string $deptId, array $filters, array $rows): array
{
    $queueMap = queue_missed_report_queue_map($deptId);
    $selectedIds = array_values(array_filter(
        is_array($filters['queue_id'] ?? null) ? $filters['queue_id'] : [],
        static fn(mixed $id): bool => isset($queueMap[(string) $id])
    ));
    $queueIds = $selectedIds ?: array_keys($queueMap);
    $performance = [];
    if ($queueIds) {
        $performanceRows = callcenter_rows(
            "SELECT queuename,"
            . "count(DISTINCT callid) FILTER (WHERE event='ENTERQUEUE')::integer AS total,"
            . "count(DISTINCT callid) FILTER (WHERE event='CONNECT')::integer AS answered,"
            . "count(DISTINCT callid) FILTER "
            . "(WHERE event IN ('ABANDON','EXITWITHTIMEOUT'))::integer AS missed "
            . 'FROM queue_log WHERE time>=:date_from::date '
            . "AND time<(:date_to::date+interval '1 day') AND queuename IN ("
            . implode(',', array_map(
                static fn(mixed $id): string => pbx_sql_literal((string) $id),
                $queueIds
            ))
            . ') GROUP BY queuename ORDER BY total DESC,queuename',
            [
                'date_from' => (string) ($filters['date_from'] ?? date('Y-m-d')),
                'date_to' => (string) ($filters['date_to'] ?? date('Y-m-d')),
            ]
        );
        foreach ($performanceRows as $row) {
            $queueId = (string) ($row['queuename'] ?? '');
            $total = max(0, (int) ($row['total'] ?? 0));
            $answered = max(0, (int) ($row['answered'] ?? 0));
            $performance[] = [
                'extension' => (string) ($queueMap[$queueId]['extension'] ?? $queueId),
                'name' => (string) ($queueMap[$queueId]['name'] ?? $queueId),
                'total' => $total,
                'missed' => max(0, (int) ($row['missed'] ?? 0)),
                'rate' => $total > 0 ? (int) round(($answered / $total) * 100) : 0,
            ];
        }
    }

    $hourly = array_fill(0, 24, ['missed' => 0, 'called_back' => 0]);
    foreach ($rows as $row) {
        $timestamp = strtotime((string) ($row['event_time'] ?? ''));
        if ($timestamp === false) {
            continue;
        }
        $hour = (int) date('G', $timestamp);
        $hourly[$hour]['missed']++;
        if (!empty($row['callback_time'])) {
            $hourly[$hour]['called_back']++;
        }
    }
    return ['queues' => $performance, 'hourly' => $hourly];
}

function queue_missed_report_status_label(string $status): string
{
    return match ($status) {
        'sent' => 'Gönderildi',
        'partial' => 'Kısmen gönderildi',
        'failed' => 'Gönderilemedi',
        'pending' => 'Bekliyor',
        default => 'Gönderilmedi',
    };
}

function queue_missed_report_values(array $row): array
{
    return [
        (string) ($row['event_time'] ?? ''),
        (string) ($row['caller_number'] ?? ''),
        (string) ($row['queue_extension'] ?? $row['queuename'] ?? ''),
        (string) ($row['callback_extension'] ?? ''),
        (string) ($row['queue_name'] ?? $row['queuename'] ?? ''),
        'Kaçan',
        (string) ($row['wait_seconds'] ?? '0'),
        (string) ($row['callback_time'] ?? ''),
        queue_missed_report_status_label((string) ($row['mail_status'] ?? 'not_sent')),
        (string) ($row['delivery_recipients'] ?? ''),
        (string) ($row['last_sent_at'] ?? ''),
        (string) ($row['error_message'] ?? ''),
    ];
}

function queue_missed_report_build_csv(array $rows, array $analytics = []): string
{
    $handle = fopen('php://temp', 'r+');
    if ($handle === false) {
        throw new RuntimeException('Kuyruk raporu CSV oluşturulamadı.');
    }
    fwrite($handle, "\xEF\xBB\xBF");
    fputcsv($handle, ['Kuyruk performansı'], ';');
    fputcsv($handle, ['Kuyruk', 'Çağrı', 'Kaçan', 'Cevaplama (%)'], ';');
    foreach ((array) ($analytics['queues'] ?? []) as $queue) {
        fputcsv($handle, [
            trim((string) ($queue['extension'] ?? '') . ' · ' . (string) ($queue['name'] ?? '')),
            (string) ($queue['total'] ?? 0),
            (string) ($queue['missed'] ?? 0),
            (string) ($queue['rate'] ?? 0),
        ], ';');
    }
    fputcsv($handle, [], ';');
    fputcsv($handle, ['Saatlik kaçan çağrılar'], ';');
    fputcsv($handle, ['Saat', 'Kaçan', 'Geri aranan'], ';');
    foreach ((array) ($analytics['hourly'] ?? []) as $hour => $values) {
        if ((int) ($values['missed'] ?? 0) === 0 && (int) ($values['called_back'] ?? 0) === 0) {
            continue;
        }
        fputcsv($handle, [
            sprintf('%02d:00', (int) $hour),
            (string) ($values['missed'] ?? 0),
            (string) ($values['called_back'] ?? 0),
        ], ';');
    }
    fputcsv($handle, [], ';');
    fputcsv($handle, ['Kaçan çağrı ayrıntıları'], ';');
    fputcsv($handle, [
        'Tarih / Saat', 'Arayan', 'Aranan', 'Geri arayan dahili', 'Kuyruk', 'Durum',
        'Bekleme (sn)', 'Geri arama zamanı', 'Mail durumu', 'Alıcılar',
        'Mail gönderim zamanı', 'Açıklama / hata',
    ], ';');
    foreach ($rows as $row) {
        fputcsv($handle, queue_missed_report_values($row), ';');
    }
    rewind($handle);
    $csv = stream_get_contents($handle) ?: '';
    fclose($handle);
    return $csv;
}

function queue_missed_report_pdf_text(string $text): string
{
    return pdf_unicode_text($text);
}

function queue_missed_report_pdf_cell(string $value, int $length): string
{
    if (mb_strlen($value, 'UTF-8') > $length) {
        $value = mb_substr($value, 0, max(1, $length - 1), 'UTF-8') . '…';
    }
    return queue_missed_report_pdf_text($value);
}

function queue_missed_report_build_pdf(
    array $rows,
    array $filters,
    int $totalCount,
    array $analytics = []
): string
{
    $columns = [
        ['Tarih', 18, 110],
        ['Arayan', 14, 80],
        ['Aranan', 10, 55],
        ['Dahili', 10, 55],
        ['Kuyruk', 16, 95],
        ['Durum', 8, 45],
        ['Bekleme', 8, 50],
        ['Geri arama', 18, 105],
        ['Mail', 12, 70],
    ];
    $pages = [['type' => 'summary', 'rows' => []]];
    foreach (array_chunk($rows, 38) as $chunk) {
        $pages[] = ['type' => 'detail', 'rows' => $chunk];
    }
    $pageCount = count($pages);
    $objects = [];
    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $kids = [];
    foreach (array_keys($pages) as $index) {
        $kids[] = (4 + ($index * 2)) . ' 0 R';
    }
    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $pageCount . ' >>';
    pdf_unicode_font_objects($objects, $pageCount);
    $dateFrom = (string) ($filters['date_from'] ?? '');
    $dateTo = (string) ($filters['date_to'] ?? '');
    foreach ($pages as $pageIndex => $page) {
        $pageId = 4 + ($pageIndex * 2);
        $contentId = $pageId + 1;
        $stream = "BT /F1 13 Tf 18 568 Td <" . queue_missed_report_pdf_text('Kuyruk kaçan çağrılar') . "> Tj ET\n";
        $subtitle = $dateFrom . ' - ' . $dateTo . '  |  ' . $totalCount . ' kayıt'
            . '  |  Sayfa ' . ($pageIndex + 1) . '/' . $pageCount;
        $stream .= "BT /F1 8 Tf 18 552 Td <" . queue_missed_report_pdf_text($subtitle) . "> Tj ET\n";

        if (($page['type'] ?? '') === 'summary') {
            $stream .= "BT /F1 11 Tf 18 525 Td <"
                . queue_missed_report_pdf_text('Kuyruk performansı') . "> Tj ET\n";
            $summaryColumns = [
                ['Kuyruk', 18],
                ['Çağrı', 420],
                ['Kaçan', 500],
                ['Cevaplama', 580],
            ];
            foreach ($summaryColumns as [$label, $x]) {
                $stream .= sprintf(
                    "BT /F1 7 Tf %.2F 507 Td <%s> Tj ET\n",
                    $x,
                    queue_missed_report_pdf_text($label)
                );
            }
            $stream .= "0.5 w 18 502 m 824 502 l S\n";
            $y = 488;
            foreach (array_slice((array) ($analytics['queues'] ?? []), 0, 8) as $queue) {
                $queueLabel = trim((string) ($queue['extension'] ?? '') . ' · ' . (string) ($queue['name'] ?? ''));
                $summaryValues = [
                    [queue_missed_report_pdf_cell($queueLabel, 48), 18],
                    [queue_missed_report_pdf_text((string) ($queue['total'] ?? 0)), 420],
                    [queue_missed_report_pdf_text((string) ($queue['missed'] ?? 0)), 500],
                    [queue_missed_report_pdf_text('%' . (string) ($queue['rate'] ?? 0)), 580],
                ];
                foreach ($summaryValues as [$value, $x]) {
                    $stream .= sprintf("BT /F1 7 Tf %.2F %.2F Td <%s> Tj ET\n", $x, $y, $value);
                }
                $y -= 15;
            }

            $stream .= "BT /F1 11 Tf 18 350 Td <"
                . queue_missed_report_pdf_text('Saatlik kaçan çağrılar') . "> Tj ET\n";
            $stream .= "0.16 0.49 0.83 rg 570 348 7 7 re f 0.17 0.72 0.41 rg 660 348 7 7 re f 0 0 0 rg\n";
            $stream .= "BT /F1 7 Tf 580 348 Td <" . queue_missed_report_pdf_text('Kaçan') . "> Tj ET\n";
            $stream .= "BT /F1 7 Tf 670 348 Td <" . queue_missed_report_pdf_text('Geri aranan') . "> Tj ET\n";
            $hourly = (array) ($analytics['hourly'] ?? []);
            $activeHours = array_keys(array_filter(
                $hourly,
                static fn(array $values): bool =>
                    (int) ($values['missed'] ?? 0) > 0 || (int) ($values['called_back'] ?? 0) > 0
            ));
            $displayHours = $activeHours
                ? range(max(0, min($activeHours) - 1), min(23, max($activeHours) + 1))
                : range(8, 18);
            $hourMax = max(1, ...array_map(
                static fn(int $hour): int => max(
                    (int) ($hourly[$hour]['missed'] ?? 0),
                    (int) ($hourly[$hour]['called_back'] ?? 0)
                ),
                $displayHours
            ));
            $chartX = 24.0;
            $chartY = 88.0;
            $chartHeight = 225.0;
            $groupWidth = 790.0 / max(1, count($displayHours));
            $stream .= "0.85 0.88 0.92 RG 0.25 w 24 88 m 814 88 l S 24 200 m 814 200 l S 24 313 m 814 313 l S\n";
            foreach ($displayHours as $index => $hour) {
                $missed = (int) ($hourly[$hour]['missed'] ?? 0);
                $calledBack = (int) ($hourly[$hour]['called_back'] ?? 0);
                $missedHeight = ($missed / $hourMax) * $chartHeight;
                $calledHeight = ($calledBack / $hourMax) * $chartHeight;
                $x = $chartX + ($index * $groupWidth) + ($groupWidth * 0.2);
                $barWidth = max(2.0, min(10.0, $groupWidth * 0.24));
                if ($missedHeight > 0) {
                    $stream .= sprintf(
                        "0.16 0.49 0.83 rg %.2F %.2F %.2F %.2F re f\n",
                        $x,
                        $chartY,
                        $barWidth,
                        $missedHeight
                    );
                }
                if ($calledHeight > 0) {
                    $stream .= sprintf(
                        "0.17 0.72 0.41 rg %.2F %.2F %.2F %.2F re f\n",
                        $x + $barWidth + 2,
                        $chartY,
                        $barWidth,
                        $calledHeight
                    );
                }
                $stream .= sprintf(
                    "0 0 0 rg BT /F1 6 Tf %.2F 74 Td <%s> Tj ET\n",
                    $x,
                    queue_missed_report_pdf_text(sprintf('%02d:00', $hour))
                );
            }
        } else {
            $y = 535;
            $x = 18;
            foreach ($columns as [$label, $length, $width]) {
                $stream .= sprintf(
                    "BT /F1 7 Tf %.2F %.2F Td <%s> Tj ET\n",
                    $x,
                    $y,
                    queue_missed_report_pdf_text($label)
                );
                $x += $width;
            }
            $y -= 14;
            foreach ((array) ($page['rows'] ?? []) as $row) {
                $values = array_slice(queue_missed_report_values($row), 0, count($columns));
                $x = 18;
                foreach ($columns as $columnIndex => [$label, $length, $width]) {
                    $stream .= sprintf(
                        "BT /F1 6.5 Tf %.2F %.2F Td <%s> Tj ET\n",
                        $x,
                        $y,
                        queue_missed_report_pdf_cell((string) ($values[$columnIndex] ?? ''), $length)
                    );
                    $x += $width;
                }
                $y -= 11;
                if ($y < 40) {
                    break;
                }
            }
        }
        $objects[$pageId] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 842 595] '
            . '/Resources << /Font << /F1 3 0 R >> >> /Contents ' . $contentId . ' 0 R >>';
        $objects[$contentId] = "<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream";
    }
    ksort($objects);
    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [0];
    foreach ($objects as $id => $object) {
        $offsets[$id] = strlen($pdf);
        $pdf .= $id . " 0 obj\n" . $object . "\nendobj\n";
    }
    $xref = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
    for ($id = 1; $id <= count($objects); $id++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$id]);
    }
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\n"
        . "startxref\n" . $xref . "\n%%EOF";
    return $pdf;
}