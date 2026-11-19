<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';

function trunk_report_totals(array $rows): array
{
    $totals = [
        'total_calls' => 0,
        'billsec' => 0,
        'answered' => 0,
        'no_answer' => 0,
        'failed' => 0,
        'busy' => 0,
    ];
    foreach ($rows as $row) {
        foreach (array_keys($totals) as $field) {
            $totals[$field] += (int) ($row[$field] ?? 0);
        }
    }
    return $totals;
}

function trunk_report_values(array $row): array
{
    return [
        (string) ($row['trunk_name'] ?? '—'),
        (string) ($row['direction_label'] ?? '—'),
        (string) ((int) ($row['total_calls'] ?? 0)),
        number_format((int) ($row['billsec'] ?? 0) / 60, 1, ',', '.'),
        (string) ((int) ($row['answered'] ?? 0)),
        (string) ((int) ($row['no_answer'] ?? 0)),
        (string) ((int) ($row['failed'] ?? 0)),
        (string) ((int) ($row['busy'] ?? 0)),
    ];
}

function trunk_report_grouped_rows(array $report): array
{
    $groups = [];
    foreach ($report['outbound'] as $index => $outRow) {
        $trunkId = (string) ($outRow['trunk_id'] ?? '');
        $inRow = $report['inbound'][$index] ?? null;
        if ($inRow !== null && (string) ($inRow['trunk_id'] ?? '') !== $trunkId) {
            foreach ($report['inbound'] as $candidate) {
                if ((string) ($candidate['trunk_id'] ?? '') === $trunkId) {
                    $inRow = $candidate;
                    break;
                }
            }
        }
        if ($inRow === null) {
            $inRow = array_merge($outRow, [
                'total_calls' => 0,
                'billsec' => 0,
                'answered' => 0,
                'no_answer' => 0,
                'failed' => 0,
                'busy' => 0,
            ]);
        }
        $name = (string) ($outRow['trunk_name'] ?? $trunkId);
        $groups[] = array_merge($outRow, [
            'trunk_name' => $name,
            'direction_label' => 'Giden',
        ]);
        $groups[] = array_merge($inRow, [
            'trunk_name' => $name,
            'direction_label' => 'Gelen',
        ]);
    }
    return $groups;
}

function trunk_report_build_csv(array $report, array $filters): string
{
    $rows = trunk_report_grouped_rows($report);
    $handle = fopen('php://temp', 'r+');
    if ($handle === false) {
        throw new RuntimeException('CSV oluşturulamadı.');
    }
    fwrite($handle, "\xEF\xBB\xBF");
    $dateFrom = (string) ($filters['date_from'] ?? '');
    $dateTo = (string) ($filters['date_to'] ?? '');
    fputcsv($handle, ['Trunk Raporu', $dateFrom . ' - ' . $dateTo], ';');
    $outcomeHeaders = pbx_trunk_outcome_headers();
    fputcsv(
        $handle,
        ['Hat', 'Yön', 'Toplam çağrı', 'Dakika', $outcomeHeaders[0], $outcomeHeaders[1], $outcomeHeaders[2], $outcomeHeaders[3]],
        ';'
    );
    foreach ($rows as $row) {
        fputcsv($handle, trunk_report_values($row), ';');
    }
    $totals = trunk_report_totals($rows);
    $totals['trunk_name'] = 'TOPLAM';
    $totals['direction_label'] = '';
    fputcsv($handle, trunk_report_values($totals), ';');
    rewind($handle);
    $csv = stream_get_contents($handle) ?: '';
    fclose($handle);
    return $csv;
}

function trunk_pdf_text(string $text): string
{
    $encoded = iconv('UTF-8', 'Windows-1254//TRANSLIT', $text);
    $encoded = $encoded === false ? $text : $encoded;
    return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', ' ', ' '], $encoded);
}

function trunk_pdf_cell(string $value, int $length): string
{
    if (mb_strlen($value, 'UTF-8') > $length) {
        $value = mb_substr($value, 0, max(1, $length - 1), 'UTF-8') . '…';
    }
    return trunk_pdf_text($value);
}

function trunk_report_build_pdf(array $report, array $filters): string
{
    $exportRows = trunk_report_grouped_rows($report);
    $lines = [
        ['type' => 'section', 'title' => 'Trunk çağrı özeti'],
        ['type' => 'header'],
    ];
    foreach ($exportRows as $row) {
        $lines[] = ['type' => 'row', 'values' => trunk_report_values($row)];
    }
    $totals = trunk_report_totals($exportRows);
    $totals['trunk_name'] = 'TOPLAM';
    $totals['direction_label'] = '';
    $lines[] = ['type' => 'total', 'values' => trunk_report_values($totals)];
    $pageChunks = array_chunk($lines, 32);
    if (!$pageChunks) {
        $pageChunks = [[]];
    }
    $columns = [
        ['Hat', 28, 165],
        ['Yön', 10, 58],
        ['Toplam çağrı', 12, 82],
        ['Dakika', 10, 68],
        ['Cevaplanan', 10, 72],
        ['Cevapsız', 10, 72],
        ['Başarısız', 10, 62],
        ['Meşgul', 10, 58],
    ];
    $objects = [];
    $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
    $kids = [];
    foreach (array_keys($pageChunks) as $index) {
        $kids[] = (4 + ($index * 2)) . ' 0 R';
    }
    $objects[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($pageChunks) . ' >>';
    $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica '
        . '/Encoding << /Type /Encoding /BaseEncoding /WinAnsiEncoding '
        . '/Differences [208 /Gbreve 221 /Idotaccent 222 /Scedilla 240 /gbreve 253 /dotlessi 254 /scedilla] >> >>';
    $dateFrom = (string) ($filters['date_from'] ?? '');
    $dateTo = (string) ($filters['date_to'] ?? '');
    foreach ($pageChunks as $pageIndex => $pageLines) {
        $pageId = 4 + ($pageIndex * 2);
        $contentId = $pageId + 1;
        $stream = "BT /F1 15 Tf 24 565 Td (" . trunk_pdf_text('Trunk Raporu') . ") Tj ET\n";
        $subtitle = ($dateFrom ?: 'Tümü') . ' - ' . ($dateTo ?: 'Tümü')
            . '  |  Sayfa ' . ($pageIndex + 1) . '/' . count($pageChunks);
        $stream .= "BT /F1 8 Tf 24 548 Td (" . trunk_pdf_text($subtitle) . ") Tj ET\n";
        $y = 523;
        foreach ($pageLines as $line) {
            $type = (string) ($line['type'] ?? '');
            if ($type === 'space') {
                $y -= 8;
                continue;
            }
            if ($type === 'section') {
                $stream .= sprintf(
                    "BT /F1 10 Tf 24 %.2F Td (%s) Tj ET\n",
                    $y,
                    trunk_pdf_text((string) ($line['title'] ?? ''))
                );
                $y -= 18;
                continue;
            }
            $values = $type === 'header'
                ? array_column($columns, 0)
                : (array) ($line['values'] ?? []);
            $x = 24;
            foreach ($columns as $columnIndex => [$label, $length, $width]) {
                $stream .= sprintf(
                    "BT /F1 %s Tf %.2F %.2F Td (%s) Tj ET\n",
                    in_array($type, ['header', 'total'], true) ? '8' : '7.5',
                    $x,
                    $y,
                    trunk_pdf_cell((string) ($values[$columnIndex] ?? ''), $length)
                );
                $x += $width;
            }
            $stream .= sprintf("0.15 w 24 %.2F m 804 %.2F l S\n", $y - 4, $y - 4);
            $y -= 15;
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