<?php
require_once __DIR__ . '/../includes/report_period.php';
require_once __DIR__ . '/../includes/report_schedule_ui.php';
$filters = report_period_filters($_GET);
$startedAt = microtime(true);
$report = pbx_trunk_report(current_dept_id(), $filters);
$reportDuration = microtime(true) - $startedAt;

$trunkGroups = [];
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
    $trunkGroups[] = [
        'trunk_id' => $trunkId,
        'trunk_name' => (string) ($outRow['trunk_name'] ?? $trunkId),
        'outbound' => $outRow,
        'inbound' => $inRow,
    ];
}

$reportTotals = [
    'total_calls' => 0,
    'billsec' => 0,
    'answered' => 0,
    'no_answer' => 0,
    'failed' => 0,
    'busy' => 0,
];
foreach ($trunkGroups as $group) {
    foreach (['outbound', 'inbound'] as $direction) {
        foreach (array_keys($reportTotals) as $field) {
            $reportTotals[$field] += (int) ($group[$direction][$field] ?? 0);
        }
    }
}
?>
<div class="toolbar">
    <p class="muted">
        Trunk çağrıları PostgreSQL CDR kayıtlarından hesaplanır.
        Hazırlama: <?= e(number_format($reportDuration, 3, ',', '.')) ?> sn.
    </p>
    <div class="toolbar-actions">
        <?php render_report_email_task_button('trunk', 'Trunk raporu e-postası'); ?>
        <a class="btn sm" href="trunk_report_export.php?<?= e(http_build_query(array_merge($filters, ['format' => 'excel']))) ?>">Excel'e aktar</a>
        <a class="btn sm" href="trunk_report_export.php?<?= e(http_build_query(array_merge($filters, ['format' => 'pdf']))) ?>">PDF'e aktar</a>
    </div>
</div>

<article class="card">
    <form method="get" class="cdr-filters">
        <input type="hidden" name="p" value="reports">
        <?php render_report_period_filter($filters); ?>
        <div class="modal-actions">
            <a class="btn" href="index.php?p=reports">Temizle</a>
            <button class="btn primary" type="submit">Raporla</button>
        </div>
    </form>
</article>

<article class="card flush">
    <header class="card-head">
        <div>
            <h2>Trunk çağrı özeti</h2>
            <p class="muted">Her hat için giden ve gelen çağrılar alt alta listelenir. Konuşma süresi cevaplanan çağrıların billsec değerinden hesaplanır.</p>
        </div>
    </header>
    <table>
        <thead>
            <tr>
                <th>Hat</th>
                <th>Yön</th>
                <th>Toplam çağrı</th>
                <th>Dakika</th>
                <th>Cevaplanan</th>
                <th>Cevapsız</th>
                <th>Başarısız</th>
                <th>Meşgul</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($trunkGroups as $group): ?>
            <tr>
                <td rowspan="2"><strong><?= e($group['trunk_name']) ?></strong></td>
                <td>Giden</td>
                <td><?= (int) $group['outbound']['total_calls'] ?></td>
                <td><?= e(number_format((int) $group['outbound']['billsec'] / 60, 1, ',', '.')) ?></td>
                <td><?= (int) $group['outbound']['answered'] ?></td>
                <td><?= (int) $group['outbound']['no_answer'] ?></td>
                <td><?= (int) $group['outbound']['failed'] ?></td>
                <td><?= (int) $group['outbound']['busy'] ?></td>
            </tr>
            <tr>
                <td>Gelen</td>
                <td><?= (int) $group['inbound']['total_calls'] ?></td>
                <td><?= e(number_format((int) $group['inbound']['billsec'] / 60, 1, ',', '.')) ?></td>
                <td><?= (int) $group['inbound']['answered'] ?></td>
                <td><?= (int) $group['inbound']['no_answer'] ?></td>
                <td><?= (int) $group['inbound']['failed'] ?></td>
                <td><?= (int) $group['inbound']['busy'] ?></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$trunkGroups): ?>
            <tr><td colspan="8" class="muted">Bu firma için tanımlı trunk bulunmuyor.</td></tr>
        <?php endif; ?>
        </tbody>
        <tfoot>
            <tr>
                <th colspan="2">TOPLAM</th>
                <th><?= $reportTotals['total_calls'] ?></th>
                <th><?= e(number_format($reportTotals['billsec'] / 60, 1, ',', '.')) ?></th>
                <th><?= $reportTotals['answered'] ?></th>
                <th><?= $reportTotals['no_answer'] ?></th>
                <th><?= $reportTotals['failed'] ?></th>
                <th><?= $reportTotals['busy'] ?></th>
            </tr>
        </tfoot>
    </table>
</article>
<?php render_report_email_task_assets(); ?>