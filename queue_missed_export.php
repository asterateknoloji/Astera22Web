<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_once __DIR__ . '/includes/report_period.php';
require_once __DIR__ . '/includes/queue_missed_report_document.php';

require_login();
if (!can_page('queue_missed_calls')) {
    http_response_code(403);
    exit('Yetkisiz');
}

$period = report_period_filters($_GET);
$queueInput = $_GET['queue_id'] ?? [];
$queueIds = is_array($queueInput)
    ? $queueInput
    : preg_split('/\s*,\s*/', (string) $queueInput, -1, PREG_SPLIT_NO_EMPTY);
$queueIds = array_values(array_unique(array_filter(array_map(
    static fn(mixed $value): string => trim((string) $value),
    $queueIds ?: []
))));
$mailStatus = trim((string) ($_GET['mail_status'] ?? ''));
if (!in_array($mailStatus, ['', 'sent', 'partial', 'failed', 'pending', 'not_sent'], true)) {
    $mailStatus = '';
}
$filters = [
    'date_from' => $period['date_from'],
    'date_to' => $period['date_to'],
    'queue_id' => $queueIds,
    'phone' => preg_replace('/\D+/', '', (string) ($_GET['phone'] ?? '')) ?? '',
    'mail_status' => $mailStatus,
];

$format = strtolower(trim((string) ($_GET['format'] ?? 'excel')));
$deptId = (string) current_dept_id();
$result = queue_missed_report_rows($deptId, $filters, 50000);
$rows = $result['rows'];
$analytics = queue_missed_report_analytics($deptId, $filters, $rows);
$stamp = date('Ymd-His');

if ($format === 'excel') {
    $content = queue_missed_report_build_csv($rows, $analytics);
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="kuyruk-kacan-' . $stamp . '.csv"');
    header('Content-Length: ' . strlen($content));
    echo $content;
    exit;
}

if ($format !== 'pdf') {
    http_response_code(400);
    exit('Geçersiz dışa aktarma biçimi');
}

$content = queue_missed_report_build_pdf($rows, $filters, (int) $result['total'], $analytics);
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="kuyruk-kacan-' . $stamp . '.pdf"');
header('Content-Length: ' . strlen($content));
echo $content;
