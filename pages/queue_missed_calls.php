<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/report_period.php';
require_once __DIR__ . '/../includes/report_schedule_ui.php';

$filters = report_period_filters($_GET);
$validDate = static fn(string $value): bool =>
    preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value) === 1
    && DateTimeImmutable::createFromFormat('!Y-m-d', $value) !== false;
if (!$validDate($filters['date_from']) || !$validDate($filters['date_to'])) {
    $filters = report_period_filters([]);
}
if ($filters['date_from'] > $filters['date_to']) {
    [$filters['date_from'], $filters['date_to']] = [$filters['date_to'], $filters['date_from']];
}

$queueFilterInput = $_GET['queue_id'] ?? [];
$queueFilters = is_array($queueFilterInput)
    ? $queueFilterInput
    : preg_split('/\s*,\s*/', (string) $queueFilterInput, -1, PREG_SPLIT_NO_EMPTY);
$queueFilters = array_values(array_unique(array_filter(array_map(
    static fn(mixed $value): string => trim((string) $value),
    $queueFilters ?: []
))));
$phoneFilter = preg_replace('/\D+/', '', (string) ($_GET['phone'] ?? '')) ?? '';
$mailFilter = (string) ($_GET['mail_status'] ?? '');
$allowedMailFilters = ['', 'sent', 'partial', 'failed', 'pending', 'not_sent'];
if (!in_array($mailFilter, $allowedMailFilters, true)) {
    $mailFilter = '';
}
$cursorTime = trim((string) ($_GET['cursor_time'] ?? ''));
$cursorId = max(0, (int) ($_GET['cursor_id'] ?? 0));
$pageSize = 500;

$queues = scoped('queues');
$queueMap = [];
foreach ($queues as $queue) {
    $queueId = trim((string) ($queue['id'] ?? ''));
    $deptId = trim((string) ($queue['dept'] ?? ''));
    if ($queueId !== '' && $deptId !== '') {
        $queueMap[$queueId] = [
            'dept' => $deptId,
            'name' => trim((string) ($queue['name'] ?? '')) ?: $queueId,
            'extension' => trim((string) ($queue['exten'] ?? '')) ?: $queueId,
        ];
    }
}
ksort($queueMap, SORT_NATURAL);

$internalNumbers = array_values(array_unique(array_filter(array_map(
    static fn(array $extension): string => preg_replace(
        '/\D+/',
        '',
        (string) ($extension['exten'] ?? '')
    ) ?? '',
    scoped('extensions')
))));
$internalNumberSql = $internalNumbers
    ? implode(',', array_map('pbx_sql_literal', $internalNumbers))
    : '';
$callbackInternalPredicate = $internalNumberSql !== ''
    ? "(cd.src_normalized IN ({$internalNumberSql}) "
        . "OR cd.outbound_cnum IN ({$internalNumberSql}))"
    : 'FALSE';

$rows = [];
$reportDuration = 0.0;
if ($queueMap) {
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
    $cursorWhere = '';
    if ($cursorTime !== '' && $cursorId > 0) {
        $cursorWhere = 'WHERE (event_time,queue_log_id)<(:cursor_time::timestamp,:cursor_id)';
        $params['cursor_time'] = $cursorTime;
        $params['cursor_id'] = $cursorId;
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
        . "COALESCE(r.active_recipients,'') AS active_recipients,s.created_at AS service_started_at,"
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
        . 'LEFT JOIN LATERAL (SELECT count(*)::integer AS recipient_count,'
        . "string_agg(email,', ' ORDER BY email) AS active_recipients "
        . 'FROM callcenter_queue_notification_recipients nr '
        . 'WHERE nr.dept_id=qm.dept_id AND nr.queue_id=q.queuename AND nr.active) r ON TRUE '
        . 'LEFT JOIN callcenter_queue_notification_state s ON s.dept_id=qm.dept_id '
        . 'LEFT JOIN LATERAL (SELECT cd.calldate,cd.src_normalized,cd.src,cd.outbound_cnum FROM cdr cd '
        . 'WHERE cd.dept_id=qm.dept_id '
        . "AND regexp_replace(COALESCE(en.data2,''),'[^0-9]','','g')<>'' "
        . "AND right(regexp_replace(COALESCE(cd.dst_normalized,cd.dst,''),'[^0-9]','','g'),10)="
        . "right(regexp_replace(COALESCE(en.data2,''),'[^0-9]','','g'),10) "
        . "AND {$callbackInternalPredicate} "
        . "AND cd.calldate>q.time AND cd.disposition='ANSWERED' "
        . "ORDER BY cd.calldate,cd.id LIMIT 1) cb ON TRUE "
        . 'WHERE ' . implode(' AND ', $where) . '), '
        . "classified AS (SELECT base.*,{$statusExpression} AS mail_status FROM base), "
        . "filtered AS (SELECT * FROM classified {$mailWhere}), "
        . 'counted AS (SELECT filtered.*,count(*) OVER()::bigint AS total_count,'
        . 'count(*) FILTER (WHERE callback_time IS NOT NULL) OVER()::bigint AS called_back_count,'
        . 'COALESCE(round(avg(wait_seconds) OVER()),0)::integer AS average_wait_seconds,'
        . 'count(*) OVER(PARTITION BY queuename)::integer AS queue_missed_count,'
        . "count(*) OVER(PARTITION BY date_trunc('hour',event_time))::integer AS hour_missed_count,"
        . "count(*) FILTER (WHERE callback_time IS NOT NULL) OVER(PARTITION BY date_trunc('hour',event_time))::integer AS hour_called_back_count "
        . 'FROM filtered) '
        . "SELECT * FROM counted {$cursorWhere} "
        . "ORDER BY event_time DESC,queue_log_id DESC LIMIT {$pageSize}";
    $startedAt = microtime(true);
    $rows = callcenter_rows($sql, $params);
    $reportDuration = microtime(true) - $startedAt;
}

$totalCount = (int) ($rows[0]['total_count'] ?? 0);
$calledBackCount = (int) ($rows[0]['called_back_count'] ?? 0);
$notCalledBackCount = max(0, $totalCount - $calledBackCount);
$averageWaitSeconds = (int) ($rows[0]['average_wait_seconds'] ?? 0);
$hourlyMissed = array_fill(0, 24, ['missed' => 0, 'called_back' => 0]);
$queueMissedStats = [];
foreach ($rows as $row) {
    $hour = (int) date('G', strtotime((string) ($row['event_time'] ?? '')));
    if ($hour >= 0 && $hour <= 23) {
        $hourlyMissed[$hour] = [
            'missed' => (int) ($row['hour_missed_count'] ?? 0),
            'called_back' => (int) ($row['hour_called_back_count'] ?? 0),
        ];
    }
    $queueId = (string) ($row['queuename'] ?? '');
    if ($queueId !== '' && !isset($queueMissedStats[$queueId])) {
        $queueMissedStats[$queueId] = [
            'name' => (string) ($row['queue_name'] ?? $queueId),
            'extension' => (string) ($row['queue_extension'] ?? $queueId),
            'missed' => (int) ($row['queue_missed_count'] ?? 0),
        ];
    }
}
$hourlyMax = max(1, ...array_map(
    static fn(array $hour): int => max((int) $hour['missed'], (int) $hour['called_back']),
    $hourlyMissed
));
$activeHours = array_keys(array_filter(
    $hourlyMissed,
    static fn(array $hour): bool => (int) $hour['missed'] > 0 || (int) $hour['called_back'] > 0
));
$displayHours = $activeHours
    ? range(max(0, min($activeHours) - 1), min(23, max($activeHours) + 1))
    : range(8, 18);

$queuePerformanceRows = [];
if ($queueMap) {
    $performanceQueueIds = $queueFilters
        ? array_values(array_filter($queueFilters, static fn(string $id): bool => isset($queueMap[$id])))
        : array_keys($queueMap);
    if ($performanceQueueIds) {
        $performanceParams = [
            'performance_from' => $filters['date_from'],
            'performance_to' => $filters['date_to'],
        ];
        $performanceRows = callcenter_rows(
            "SELECT queuename,"
            . "count(DISTINCT callid) FILTER (WHERE event='ENTERQUEUE')::integer AS total,"
            . "count(DISTINCT callid) FILTER (WHERE event='CONNECT')::integer AS answered,"
            . "count(DISTINCT callid) FILTER "
            . "(WHERE event IN ('ABANDON','EXITWITHTIMEOUT'))::integer AS missed "
            . 'FROM queue_log WHERE time>=:performance_from::date '
            . "AND time<(:performance_to::date+interval '1 day') AND queuename IN ("
            . implode(',', array_map(
                static fn(mixed $id): string => pbx_sql_literal((string) $id),
                $performanceQueueIds
            ))
            . ') GROUP BY queuename ORDER BY total DESC,queuename',
            $performanceParams
        );
        foreach ($performanceRows as $performanceRow) {
            $queueId = (string) ($performanceRow['queuename'] ?? '');
            $total = max(0, (int) ($performanceRow['total'] ?? 0));
            $answered = max(0, (int) ($performanceRow['answered'] ?? 0));
            $queuePerformanceRows[] = [
                'id' => $queueId,
                'extension' => (string) ($queueMap[$queueId]['extension'] ?? $queueId),
                'name' => (string) ($queueMap[$queueId]['name'] ?? $queueId),
                'total' => $total,
                'answered' => $answered,
                'missed' => max(0, (int) ($performanceRow['missed'] ?? 0)),
                'rate' => $total > 0 ? (int) round(($answered / $total) * 100) : 0,
            ];
        }
    }
}
$performanceTotal = array_sum(array_column($queuePerformanceRows, 'total'));
$performanceAnswered = array_sum(array_column($queuePerformanceRows, 'answered'));
$performanceMissed = array_sum(array_column($queuePerformanceRows, 'missed'));
$performanceRate = $performanceTotal > 0
    ? (int) round(($performanceAnswered / $performanceTotal) * 100)
    : 0;
$statusLabels = [
    'sent' => ['Gönderildi', 'ok'],
    'partial' => ['Kısmen gönderildi', 'warn'],
    'failed' => ['Gönderilemedi', 'bad'],
    'pending' => ['Bekliyor', 'warn'],
    'not_sent' => ['Gönderilmedi', 'dim'],
];
$reasonFor = static function (array $row): string {
    $status = (string) ($row['mail_status'] ?? 'not_sent');
    if ($status === 'sent') {
        return 'Tüm alıcılara başarıyla gönderildi.';
    }
    if ($status === 'partial') {
        return trim((string) ($row['error_message'] ?? ''))
            ?: 'Bazı alıcılara gönderildi, bazı alıcılarda hata oluştu.';
    }
    if ($status === 'failed') {
        return trim((string) ($row['error_message'] ?? ''))
            ?: 'E-posta gönderimi başarısız oldu.';
    }
    if ($status === 'pending') {
        return 'Bildirim servisi tarafından işlenmesi bekleniyor.';
    }
    if ((int) ($row['recipient_count'] ?? 0) === 0) {
        return 'Bu kuyruk için aktif e-posta alıcısı tanımlı değildi.';
    }
    if (!empty($row['service_started_at'])
        && strtotime((string) $row['event_time']) < strtotime((string) $row['service_started_at'])) {
        return 'Kaçan çağrı bildirim özelliği bu olaydan sonra etkinleştirildi.';
    }
    return 'Bildirim kaydı oluşmadı; servis günlükleri kontrol edilmeli.';
};
$exportQuery = [
    'date_from' => $filters['date_from'],
    'date_to' => $filters['date_to'],
    'queue_id' => $queueFilters,
    'phone' => $phoneFilter,
    'mail_status' => $mailFilter,
];
?>
<div class="queue-missed-page">
<div class="toolbar queue-missed-toolbar">
    <p class="muted">
        PostgreSQL kuyruk olayları ve e-posta teslim kayıtları birlikte gösterilir.
        Toplam <?= $totalCount ?> kaçan çağrı · Hazırlama <?= e(number_format($reportDuration, 3, ',', '.')) ?> sn.
    </p>
    <div class="toolbar-actions">
        <?php render_report_email_task_button('queue_missed', 'Kuyruk kaçan çağrılar e-postası'); ?>
        <a class="btn sm" href="queue_missed_export.php?<?= e(http_build_query(array_merge($exportQuery, ['format' => 'excel']))) ?>">Excel'e aktar</a>
        <a class="btn sm" href="queue_missed_export.php?<?= e(http_build_query(array_merge($exportQuery, ['format' => 'pdf']))) ?>">PDF'e aktar</a>
        <button class="btn sm" type="button" onclick="location.reload()">Yenile</button>
    </div>
</div>

<article class="card queue-missed-filters">
    <form method="get" class="cdr-filters">
        <input type="hidden" name="p" value="queue_missed_calls">
        <?php render_report_period_filter($filters); ?>
        <div class="cdr-queue-filter">
            <span>Kuyruk</span>
            <details class="cdr-queue-select" data-queue-missed-select>
                <summary><span data-queue-missed-label><?= $queueFilters
                    ? e(count($queueFilters) . ' kuyruk seçildi')
                    : 'Tüm kuyruklar' ?></span></summary>
                <div class="cdr-queue-options">
                <?php foreach ($queueMap as $queueId => $queue): ?>
                    <label>
                        <input type="checkbox" name="queue_id[]" value="<?= e($queueId) ?>" <?= in_array((string) $queueId, $queueFilters, true) ? 'checked' : '' ?>>
                        <span><strong><?= e((string) $queue['extension']) ?></strong> · <?= e((string) $queue['name']) ?></span>
                    </label>
                <?php endforeach; ?>
                </div>
            </details>
            <small>Birden fazla kuyruk seçilebilir; seçim yoksa tümü gösterilir.</small>
        </div>
        <label>Arayan numara<input name="phone" value="<?= e($phoneFilter) ?>" placeholder="0530..."></label>
        <label>Mail durumu
            <select name="mail_status">
                <option value="">Tümü</option>
                <?php foreach ($statusLabels as $value => [$label]): ?>
                    <option value="<?= e($value) ?>" <?= $mailFilter === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <div class="modal-actions">
            <a class="btn" href="index.php?p=queue_missed_calls">Temizle</a>
            <button class="btn primary" type="submit">Raporla</button>
        </div>
    </form>
</article>
<script>
(() => {
    const select = document.querySelector('[data-queue-missed-select]');
    if (!select) return;
    const label = select.querySelector('[data-queue-missed-label]');
    const checkboxes = [...select.querySelectorAll('input[type="checkbox"]')];
    const updateLabel = () => {
        const checked = checkboxes.filter((checkbox) => checkbox.checked);
        if (checked.length === 0) {
            label.textContent = 'Tüm kuyruklar';
        } else if (checked.length === 1) {
            label.textContent = checked[0].closest('label')?.querySelector('span')?.textContent?.trim()
                || '1 kuyruk seçildi';
        } else {
            label.textContent = `${checked.length} kuyruk seçildi`;
        }
    };
    checkboxes.forEach((checkbox) => checkbox.addEventListener('change', updateLabel));
    document.addEventListener('click', (event) => {
        if (!select.contains(event.target)) select.open = false;
    });
    updateLabel();
})();
</script>

<section class="queue-missed-kpis" aria-label="Kaçan çağrı göstergeleri">
    <article class="queue-missed-kpi incoming">
        <span><?= ui_icon('phone') ?></span>
        <div><small>Toplam Gelen Çağrı</small><strong><?= number_format($performanceTotal, 0, ',', '.') ?></strong></div>
    </article>
    <article class="queue-missed-kpi total">
        <span><?= ui_icon('phone-incoming') ?></span>
        <div><small>Toplam Kaçan Çağrı</small><strong><?= number_format($totalCount, 0, ',', '.') ?></strong></div>
    </article>
    <article class="queue-missed-kpi unanswered">
        <span><?= ui_icon('phone-forwarded') ?></span>
        <div><small>Geri Aranmayan</small><strong><?= number_format($notCalledBackCount, 0, ',', '.') ?></strong></div>
    </article>
    <article class="queue-missed-kpi callback">
        <span><?= ui_icon('phone-call') ?></span>
        <div><small>Geri Aranan Çağrı</small><strong><?= number_format($calledBackCount, 0, ',', '.') ?></strong></div>
    </article>
    <article class="queue-missed-kpi wait">
        <span><?= ui_icon('clock') ?></span>
        <div><small>Ortalama Bekleme Süresi</small><strong><?= e(gmdate('H:i:s', max(0, $averageWaitSeconds))) ?></strong></div>
    </article>
</section>

<section class="queue-missed-analytics">
    <article class="card queue-missed-trend">
        <header>
            <h2><?= ui_icon('chart-column') ?> Kaçan Çağrı Trendi</h2>
            <div class="queue-missed-legend"><span><i></i>Kaçan</span><span><i></i>Geri aranan</span></div>
        </header>
        <div class="queue-missed-bars">
            <?php foreach ($displayHours as $hour): ?>
                <?php
                $missedCount = (int) $hourlyMissed[$hour]['missed'];
                $calledBackCountForHour = (int) $hourlyMissed[$hour]['called_back'];
                $missedHeight = $missedCount > 0
                    ? max(2, (int) round(($missedCount / $hourlyMax) * 88))
                    : 0;
                $calledHeight = $calledBackCountForHour > 0
                    ? max(2, (int) round(($calledBackCountForHour / $hourlyMax) * 88))
                    : 0;
                ?>
                <div class="queue-missed-bar" title="<?= sprintf('%02d:00 · %d kaçan · %d geri aranan', $hour, $hourlyMissed[$hour]['missed'], $hourlyMissed[$hour]['called_back']) ?>">
                    <div>
                        <?php if ($missedCount > 0): ?>
                            <i style="height:<?= $missedHeight ?>%"><span><?= $missedCount ?></span></i>
                        <?php endif; ?>
                        <?php if ($calledBackCountForHour > 0): ?>
                            <b style="height:<?= $calledHeight ?>%"><span><?= $calledBackCountForHour ?></span></b>
                        <?php endif; ?>
                    </div>
                    <small><?= sprintf('%02d:00', $hour) ?></small>
                </div>
            <?php endforeach; ?>
        </div>
    </article>
    <article class="card queue-missed-performance">
        <header><div><small>SEÇİLİ DÖNEM</small><h2>Kuyruk performansı</h2></div></header>
        <?php if ($queuePerformanceRows): ?>
            <div class="cdr-queue-list">
                <div class="cdr-queue-head"><span>Kuyruk</span><span>Çağrı</span><span>Kaçan</span><span>Cevaplama</span></div>
                <?php foreach (array_slice($queuePerformanceRows, 0, 5) as $queuePerformance): ?>
                    <div class="cdr-queue-row">
                        <span><strong><?= e($queuePerformance['extension']) ?></strong> · <?= e($queuePerformance['name']) ?></span>
                        <span><?= number_format($queuePerformance['total'], 0, ',', '.') ?></span>
                        <span><?= number_format($queuePerformance['missed'], 0, ',', '.') ?></span>
                        <span class="cdr-queue-rate"><i><b style="width:<?= $queuePerformance['rate'] ?>%"></b></i><strong>%<?= $queuePerformance['rate'] ?></strong></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <p class="muted">Seçili dönemde kuyruk çağrısı yok.</p>
        <?php endif; ?>
    </article>
</section>

<article class="card flush queue-missed-table-card">
    <header class="card-head">
        <div><h2><?= ui_icon('list') ?> Son Kaçan Çağrılar</h2><p class="muted"><?= number_format($totalCount, 0, ',', '.') ?> kayıt</p></div>
    </header>
    <table>
        <thead>
            <tr>
                <th>Tarih / Saat</th>
                <th>Arayan</th>
                <th>Aranan</th>
                <th>Dahili</th>
                <th>Kuyruk</th>
                <th>Durum</th>
                <th>Bekleme Süresi</th>
                <th>Geri Arama</th>
                <th>Detay</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($rows as $row): ?>
            <?php [$statusLabel, $statusClass] = $statusLabels[(string) $row['mail_status']] ?? ['Bilinmiyor', 'dim']; ?>
            <tr>
                <td><?= e(date('d.m.Y H:i:s', strtotime((string) $row['event_time']))) ?></td>
                <td><strong><?= e($row['caller_number'] ?: 'Bilinmiyor') ?></strong></td>
                <td><strong><?= e((string) $row['queue_extension']) ?></strong></td>
                <td><?= empty($row['callback_extension']) ? '—' : e((string) $row['callback_extension']) ?></td>
                <td><strong><?= e($row['queue_name']) ?></strong><small><code><?= e($row['queuename']) ?></code></small></td>
                <td><span class="pill bad">Kaçan</span></td>
                <td><?= e(gmdate('H:i:s', max(0, (int) $row['wait_seconds']))) ?></td>
                <td>
                    <?php if (!empty($row['callback_time'])): ?>
                        <strong><?= e((string) $row['callback_extension']) ?> dahili</strong>
                        <small><?= e(date('d.m.Y H:i:s', strtotime((string) $row['callback_time']))) ?> aradı</small>
                    <?php else: ?>
                        <span class="muted">Yok</span>
                    <?php endif; ?>
                </td>
                <td>
                    <details class="queue-missed-detail">
                        <summary aria-label="Detayı göster"><?= ui_icon('circle-alert') ?></summary>
                        <div>
                            <strong>Mail: <?= e($statusLabel) ?></strong>
                            <span><?= e($row['delivery_recipients'] ?: $row['active_recipients'] ?: 'Alıcı yok') ?></span>
                            <span><?= e($reasonFor($row)) ?></span>
                        </div>
                    </details>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$rows): ?>
            <tr><td colspan="9" class="muted">Seçilen dönemde kaçan kuyruk çağrısı bulunamadı.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</article>

<?php if (count($rows) === $pageSize): ?>
    <?php
    $last = $rows[array_key_last($rows)];
    $nextQuery = $_GET;
    $nextQuery['p'] = 'queue_missed_calls';
    $nextQuery['cursor_time'] = (string) $last['event_time'];
    $nextQuery['cursor_id'] = (int) $last['queue_log_id'];
    ?>
    <div class="modal-actions">
        <a class="btn" href="index.php?<?= e(http_build_query($nextQuery)) ?>">Sonraki <?= $pageSize ?> kayıt</a>
    </div>
<?php endif; ?>
<?php render_report_email_task_assets(); ?>
</div>
