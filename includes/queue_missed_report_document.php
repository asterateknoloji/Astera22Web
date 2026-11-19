<?php
declare(strict_types=1);

require_once __DIR__ . '/callcenter.php';

function queue_missed_report_filters_from_schedule(array $schedule, array $period): array
{
    return [
        'date_from' => $period['date_from'],
        'date_to' => $period['date_to'],
        'queue_id' => trim((string) ($schedule['filter_queue_id'] ?? '')),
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
    $queueFilter = trim((string) ($filters['queue_id'] ?? ''));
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
            . callcenter_literal((string) $queue['name']) . ')',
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
    if ($queueFilter !== '' && isset($queueMap[$queueFilter])) {
        $where[] = 'q.queuename=:queue_id';
        $params['queue_id'] = $queueFilter;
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
    $sql = "WITH queue_map(queue_id,dept_id,queue_name) AS (VALUES {$queueValues}), "
        . 'base AS (SELECT q.id AS queue_log_id,q.time AS event_time,q.callid,q.queuename,'
        . 'qm.dept_id,qm.queue_name,q.event,'
        . "COALESCE(en.data2,'') AS caller_number,"
        . "CASE WHEN q.data1~'^[0-9]+$' THEN q.data1::integer END AS exit_position,"
        . "CASE WHEN q.data3~'^[0-9]+$' THEN q.data3::integer ELSE 0 END AS wait_seconds,"
        . 'COALESCE(d.delivery_count,0)::integer AS delivery_count,'
        . 'COALESCE(d.sent_count,0)::integer AS sent_count,'
        . 'COALESCE(d.failed_count,0)::integer AS failed_count,'
        . 'COALESCE(d.pending_count,0)::integer AS pending_count,'
        . "COALESCE(d.delivery_recipients,'') AS delivery_recipients,"
        . "COALESCE(d.error_message,'') AS error_message,d.last_sent_at,"
        . 'COALESCE(r.recipient_count,0)::integer AS recipient_count '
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
        . 'WHERE ' . implode(' AND ', $where) . '), '
        . "classified AS (SELECT base.*,{$statusExpression} AS mail_status FROM base), "
        . "filtered AS (SELECT * FROM classified {$mailWhere}), "
        . 'counted AS (SELECT filtered.*,count(*) OVER()::bigint AS total_count FROM filtered) '
        . 'SELECT * FROM counted ORDER BY event_time DESC,queue_log_id DESC LIMIT ' . max(1, min(50000, $limit));
    $rows = callcenter_rows($sql, $params);
    $total = (int) ($rows[0]['total_count'] ?? 0);
    return ['rows' => $rows, 'total' => $total];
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
        (string) ($row['queue_name'] ?? $row['queuename'] ?? ''),
        (string) ($row['caller_number'] ?? ''),
        (string) ($row['exit_position'] ?? ''),
        (string) ($row['wait_seconds'] ?? '0'),
        queue_missed_report_status_label((string) ($row['mail_status'] ?? 'not_sent')),
        (string) ($row['delivery_recipients'] ?? ''),
        (string) ($row['last_sent_at'] ?? ''),
        (string) ($row['error_message'] ?? ''),
    ];
}

function queue_missed_report_build_csv(array $rows): string
{
    $handle = fopen('php://temp', 'r+');
    if ($handle === false) {
        throw new RuntimeException('Kuyruk raporu CSV oluşturulamadı.');
    }
    fwrite($handle, "\xEF\xBB\xBF");
    fputcsv($handle, [
        'Tarih / Saat', 'Kuyruk', 'Numara', 'Kaçtığı sıra', 'Bekleme (sn)',
        'Mail durumu', 'Alıcılar', 'Gönderim zamanı', 'Hata',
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
    $encoded = iconv('UTF-8', 'Windows-1254//TRANSLIT', $text);
    $encoded = $encoded === false ? $text : $encoded;
    return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $encoded);
}

function queue_missed_report_pdf_cell(string $value, int $length): string
{
    if (mb_strlen($value, 'UTF-8') > $length) {
        $value = mb_substr($value, 0, max(1, $length - 1), 'UTF-8') . '…';
    }
    return queue_missed_report_pdf_text($value);
}

function queue_missed_report_build_pdf(array $rows, array $filters, int $totalCount): string
{
    $columns = [
        ['Tarih', 18, 110],
        ['Kuyruk', 14, 85],
        ['Numara', 14, 80],
        ['Sıra', 6, 40],
        ['Bekleme', 8, 50],
        ['Mail', 12, 70],
        ['Alıcılar', 22, 130],
        ['Hata', 22, 130],
    ];
    $pageChunks = array_chunk($rows, 38);
    if (!$pageChunks) {
        $pageChunks = [[]];
    }
    $objects = [];
    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $kids = [];
    foreach (array_keys($pageChunks) as $index) {
        $kids[] = (4 + ($index * 2)) . ' 0 R';
    }
    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($pageChunks) . ' >>';
    $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
    $dateFrom = (string) ($filters['date_from'] ?? '');
    $dateTo = (string) ($filters['date_to'] ?? '');
    foreach ($pageChunks as $pageIndex => $pageRows) {
        $pageId = 4 + ($pageIndex * 2);
        $contentId = $pageId + 1;
        $stream = "BT /F1 13 Tf 18 568 Td (" . queue_missed_report_pdf_text('Kuyruk kaçan çağrılar') . ") Tj ET\n";
        $subtitle = $dateFrom . ' - ' . $dateTo . '  |  ' . $totalCount . ' kayıt';
        $stream .= "BT /F1 8 Tf 18 552 Td (" . queue_missed_report_pdf_text($subtitle) . ") Tj ET\n";
        $y = 535;
        $x = 18;
        foreach ($columns as [$label, $length, $width]) {
            $stream .= sprintf("BT /F1 7 Tf %.2F %.2F Td (%s) Tj ET\n", $x, $y, queue_missed_report_pdf_text($label));
            $x += $width;
        }
        $y -= 14;
        foreach ($pageRows as $row) {
            $values = queue_missed_report_values($row);
            unset($values[7]);
            $x = 18;
            foreach ($columns as $columnIndex => [$label, $length, $width]) {
                $stream .= sprintf(
                    "BT /F1 6.5 Tf %.2F %.2F Td (%s) Tj ET\n",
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