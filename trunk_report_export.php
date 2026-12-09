<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/trunk_report_document.php';
require_login();
if (!can_page('reports')) {
    http_response_code(403);
    exit('Yetkisiz');
}

$filters = [
    'date_from' => trim((string) ($_GET['date_from'] ?? date('Y-m-d'))),
    'date_to' => trim((string) ($_GET['date_to'] ?? date('Y-m-d'))),
];
$report = pbx_trunk_report(current_dept_id(), $filters);
$format = strtolower(trim((string) ($_GET['format'] ?? 'excel')));
$stamp = date('Ymd-His');

if ($format === 'excel') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="trunk-raporu-' . $stamp . '.csv"');
    echo trunk_report_build_csv($report, $filters);
    exit;
}

if ($format !== 'pdf') {
    http_response_code(400);
    exit('Geçersiz dışa aktarma biçimi');
}

$pdf = trunk_report_build_pdf($report, $filters);
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="trunk-raporu-' . $stamp . '.pdf"');
header('Content-Length: ' . strlen($pdf));
echo $pdf;