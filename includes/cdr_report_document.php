<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

function cdr_report_description(array $row): string
{
    $parts = explode('|', (string) ($row['userfield'] ?? ''));
    if (($parts[1] ?? '') === 'CID') {
        $labels = [];
        $inbound = trim((string) ($parts[2] ?? ''));
        $destinationType = strtoupper(trim((string) ($parts[3] ?? '')));
        $destination = trim((string) ($parts[4] ?? ''));
        if ($inbound !== '') {
            $labels[] = 'Inbound: ' . $inbound;
        }
        if ($destination !== '') {
            $labels[] = match ($destinationType) {
                'QUEUE' => 'Kuyruk: ' . $destination,
                'RINGGROUP' => 'Ring grup: ' . $destination,
                default => 'Hedef: ' . $destination,
            };
        }
        return implode(' · ', $labels);
    }
    if (($parts[1] ?? '') === 'BLACKLIST') {
        return 'Kara liste nedeniyle reddedildi: ' . (string) ($parts[2] ?? $row['src'] ?? '');
    }
    if (($parts[1] ?? '') === 'FALLBACK_EXTERNAL') {
        $reason = match (strtoupper((string) ($parts[4] ?? ''))) {
            'BUSY' => 'meşguldü',
            'CHANUNAVAIL', 'CONGESTION' => 'ulaşılamadı',
            default => 'cevaplamadı',
        };
        return trim((string) ($parts[2] ?? '') . ' ' . $reason)
            . '; dış numaraya yönlendirildi: ' . (string) ($parts[3] ?? '');
    }
    return '';
}

function cdr_report_internal(array $row, ?string $deptId): string
{
    $info = pbx_cdr_internal_info($row, $deptId);
    $extension = $info['extension'] ?? null;
    return $extension
        ? trim((string) ($extension['exten'] ?? '') . ' ' . (string) ($extension['name'] ?? ''))
        : '';
}

function cdr_report_values(array $row, ?string $deptId): array
{
    $trunks = pbx_cdr_trunk_labels($row, $deptId);
    return [
        (string) (($row['accountcode'] ?? '') ?: ($row['userfield'] ?? '')),
        (string) ($row['start'] ?? ''),
        (string) ($row['src'] ?? ''),
        cdr_report_internal($row, $deptId),
        (string) ($row['dst'] ?? ''),
        implode(' / ', $trunks),
        (string) ($row['duration'] ?? '0'),
        (string) ($row['billsec'] ?? '0'),
        pbx_disposition_label((string) ($row['disposition'] ?? '')),
        cdr_report_description($row),
        (string) ($row['uniqueid'] ?? ''),
        (string) ($row['linkedid'] ?? ''),
    ];
}

function cdr_report_excel_phone(string $value): string
{
    $value = str_replace(['"', "\r", "\n"], ['""', '', ''], trim($value));
    return $value === '' ? '' : '="' . $value . '"';
}

function cdr_report_filters_from_schedule(array $schedule, array $period): array
{
    $filters = [
        'date_from' => $period['date_from'],
        'date_to' => $period['date_to'],
        'src' => trim((string) ($schedule['filter_src'] ?? '')),
        'dst' => trim((string) ($schedule['filter_dst'] ?? '')),
        'internal' => trim((string) ($schedule['filter_internal'] ?? '')),
        'disposition' => trim((string) ($schedule['filter_disposition'] ?? '')),
        'uniqueid' => trim((string) ($schedule['filter_uniqueid'] ?? '')),
    ];
    foreach ($filters as $key => $value) {
        if ($key === 'date_from' || $key === 'date_to') {
            continue;
        }
        if ($value === '') {
            unset($filters[$key]);
        }
    }
    return $filters;
}

function cdr_report_fetch(?string $deptId, array $filters, int $maxRows = 25000): array
{
    $total = pbx_cdr_count($deptId, $filters);
    $limit = $total > $maxRows ? $maxRows : 0;
    $rows = pbx_cdr($limit > 0 ? $limit : 0, $deptId, $filters);
    return [
        'rows' => $rows,
        'total' => $total,
        'truncated' => $total > count($rows),
    ];
}

function cdr_report_build_csv(array $rows, ?string $deptId): string
{
    $handle = fopen('php://temp', 'r+');
    if ($handle === false) {
        throw new RuntimeException('CDR CSV oluşturulamadı.');
    }
    fwrite($handle, "\xEF\xBB\xBF");
    fputcsv($handle, [
        'Firma', 'Başlangıç', 'Kaynak', 'Arayan dahili', 'Hedef', 'Trunk', 'Toplam süre (sn)',
        'Konuşma süresi (sn)', 'Durum', 'Açıklama', 'UNIQUEID', 'LINKEDID',
    ], ';');
    foreach ($rows as $row) {
        $values = cdr_report_values($row, $deptId);
        $values[2] = cdr_report_excel_phone($values[2]);
        $values[4] = cdr_report_excel_phone($values[4]);
        $values = array_map(static function (string $value): string {
            return preg_match('/^[=+\-@]/', $value) ? "'" . $value : $value;
        }, $values);
        $values[2] = ltrim($values[2], "'");
        $values[4] = ltrim($values[4], "'");
        fputcsv($handle, $values, ';');
    }
    rewind($handle);
    $csv = stream_get_contents($handle) ?: '';
    fclose($handle);
    return $csv;
}

function cdr_report_pdf_text(string $text): string
{
    $encoded = iconv('UTF-8', 'Windows-1254//TRANSLIT', $text);
    $encoded = $encoded === false ? $text : $encoded;
    return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $encoded);
}

function cdr_report_pdf_cell(string $value, int $length): string
{
    if (mb_strlen($value, 'UTF-8') > $length) {
        $value = mb_substr($value, 0, max(1, $length - 1), 'UTF-8') . '…';
    }
    return cdr_report_pdf_text($value);
}

function cdr_report_build_pdf(array $rows, array $filters, ?string $deptId, int $totalCount): string
{
    $columns = [
        ['Firma', 15, 45],
        ['Başlangıç', 20, 105],
        ['Kaynak', 16, 80],
        ['Arayan dahili', 24, 118],
        ['Hedef', 16, 80],
        ['Trunk', 28, 158],
        ['Süre', 7, 42],
        ['Durum', 11, 68],
        ['Açıklama', 16, 110],
    ];
    $pageChunks = array_chunk($rows, 42);
    if (!$pageChunks) {
        $pageChunks = [[]];
    }
    $pageCount = count($pageChunks);
    $objects = [];
    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $kids = [];
    foreach (array_keys($pageChunks) as $index) {
        $kids[] = (4 + ($index * 2)) . ' 0 R';
    }
    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $pageCount . ' >>';
    $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica '
        . '/Encoding << /Type /Encoding /BaseEncoding /WinAnsiEncoding '
        . '/Differences [208 /Gbreve 221 /Idotaccent 222 /Scedilla 240 /gbreve 253 /dotlessi 254 /scedilla] >> >>';
    foreach ($pageChunks as $pageIndex => $pageRows) {
        $pageId = 4 + ($pageIndex * 2);
        $contentId = $pageId + 1;
        $stream = "BT /F1 13 Tf 18 568 Td (" . cdr_report_pdf_text('CDR Çağrı Raporu') . ") Tj ET\n";
        $subtitle = ($filters['date_from'] ?? '') . ' - ' . ($filters['date_to'] ?? '')
            . '  |  ' . $totalCount . ' kayıt  |  Sayfa ' . ($pageIndex + 1) . '/' . $pageCount;
        $stream .= "BT /F1 8 Tf 18 552 Td (" . cdr_report_pdf_text($subtitle) . ") Tj ET\n";
        $x = 18;
        foreach ($columns as [$label, $length, $width]) {
            $stream .= sprintf("BT /F1 7 Tf %.2F 535 Td (%s) Tj ET\n", $x, cdr_report_pdf_text($label));
            $x += $width;
        }
        $stream .= "0.5 w 18 530 m 824 530 l S\n";
        $y = 517;
        foreach ($pageRows as $row) {
            $values = cdr_report_values($row, $deptId);
            $display = [
                $values[0], $values[1], $values[2], $values[3], $values[4],
                $values[5], $values[7], $values[8], $values[9],
            ];
            $x = 18;
            foreach ($columns as $columnIndex => [$label, $length, $width]) {
                $stream .= sprintf(
                    "BT /F1 6.5 Tf %.2F %.2F Td (%s) Tj ET\n",
                    $x,
                    $y,
                    cdr_report_pdf_cell((string) ($display[$columnIndex] ?? ''), $length)
                );
                $x += $width;
            }
            $stream .= sprintf("0.15 w 18 %.2F m 824 %.2F l S\n", $y - 4, $y - 4);
            $y -= 12;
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