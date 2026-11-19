<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/cdr_report_document.php';
require_login();
if (!can_page('cdr')) {
    http_response_code(403);
    exit('Yetkisiz');
}

$filters = [
    'date_from' => trim((string) ($_GET['date_from'] ?? date('Y-m-d'))),
    'date_to' => trim((string) ($_GET['date_to'] ?? date('Y-m-d'))),
    'src' => trim((string) ($_GET['src'] ?? '')),
    'dst' => trim((string) ($_GET['dst'] ?? '')),
    'internal' => trim((string) ($_GET['internal'] ?? '')),
    'disposition' => trim((string) ($_GET['disposition'] ?? '')),
    'uniqueid' => trim((string) ($_GET['uniqueid'] ?? '')),
];
$deptId = current_dept_id();
$format = strtolower(trim((string) ($_GET['format'] ?? 'excel')));
$stamp = date('Ymd-His');
$result = cdr_report_fetch($deptId, $filters, 25000);
$rows = $result['rows'];

if ($format === 'excel') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="cdr-' . $stamp . '.csv"');
    echo cdr_report_build_csv($rows, $deptId);
    exit;
}

if ($format !== 'pdf') {
    http_response_code(400);
    exit('Geçersiz dışa aktarma biçimi');
}

$pdf = cdr_report_build_pdf($rows, $filters, $deptId, (int) $result['total']);
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="cdr-' . $stamp . '.pdf"');
header('Content-Length: ' . strlen($pdf));
echo $pdf;