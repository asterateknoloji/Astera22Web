<?php
require_once __DIR__ . '/../includes/report_mail.php';

$deptId = (string) (current_dept_id() ?? '');
$schedules = $deptId !== '' ? report_mail_schedules($deptId) : [];
$schedulesUi = $deptId !== '' ? report_mail_schedules_ui_rows($deptId) : [];
try {
    $schedulesJson = json_encode(
        $schedulesUi,
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP
    );
} catch (Throwable) {
    $schedulesJson = '[]';
}
$deliveries = $deptId !== '' ? report_mail_delivery_log($deptId) : [];
$periodChoices = report_mail_period_choices();
$typeChoices = report_mail_type_choices();
$weekdays = [1 => 'Pazartesi', 2 => 'Salı', 3 => 'Çarşamba', 4 => 'Perşembe', 5 => 'Cuma', 6 => 'Cumartesi', 7 => 'Pazar'];
$months = [
    1 => 'Ocak', 2 => 'Şubat', 3 => 'Mart', 4 => 'Nisan', 5 => 'Mayıs', 6 => 'Haziran',
    7 => 'Temmuz', 8 => 'Ağustos', 9 => 'Eylül', 10 => 'Ekim', 11 => 'Kasım', 12 => 'Aralık',
];
?>
<style>
.report-schedule-form{display:grid;gap:14px}
.report-schedule-grid{grid-template-columns:repeat(3,minmax(0,1fr));align-items:end}
.report-schedule-grid label{display:grid;gap:5px;font-size:13px;color:var(--muted)}
.report-schedule-grid .wide{grid-column:1/-1}
@media(max-width:800px){.report-schedule-grid{grid-template-columns:1fr 1fr}}
@media(max-width:560px){.report-schedule-grid{grid-template-columns:1fr}}
#reportScheduleModal[hidden]{display:none!important}
.report-schedule-table{width:100%;table-layout:auto}
.report-schedule-table th,.report-schedule-table td{vertical-align:top}
.report-schedule-table .col-task{min-width:9rem;max-width:14rem}
.report-schedule-table .col-report,.report-schedule-table .col-period{white-space:nowrap}
.report-schedule-table .col-timing,.report-schedule-table .col-next{white-space:nowrap}
.report-schedule-table .col-last{min-width:7.5rem}
.report-schedule-table .col-actions{width:1%;white-space:nowrap}
.report-schedule-actions{display:flex;flex-direction:column;gap:6px;align-items:stretch}
.report-schedule-actions .btn{justify-content:center}
.report-schedule-detail td{
    padding-top:0;padding-bottom:12px;font-size:12px;color:var(--muted);
    border-top:none;line-height:1.45;word-break:break-word
}
.report-schedule-detail-label{color:var(--ink-2);font-weight:600}
.report-schedule-item td{border-bottom:none;padding-bottom:6px}
@media(min-width:1100px){
    .report-schedule-actions{flex-direction:row;flex-wrap:wrap}
}
</style>

<article class="card">
    <div class="toolbar">
        <div>
            <h2 style="margin:0">Rapor e-posta görevleri</h2>
            <p class="muted">Kayıtlı görevleri yönetin ve gönderim geçmişini izleyin.</p>
        </div>
    </div>
    <p class="banner">Yeni görev oluşturmak için ilgili raporda filtreleri ayarlayıp <strong>E-posta görevi</strong> düğmesine basın:
        <a href="index.php?p=cdr">Çağrı listesi</a>,
        <a href="index.php?p=reports">Trunk raporu</a>,
        <a href="index.php?p=queue_missed_calls">Kuyruk kaçan çağrılar</a>.
        SMTP için <a href="index.php?p=system">Sistem → E-posta</a>.
    </p>
</article>

<article class="card flush">
    <table class="report-schedule-table">
        <thead>
            <tr>
                <th class="col-task">Görev</th>
                <th class="col-report">Rapor</th>
                <th class="col-period">Dönem</th>
                <th class="col-timing">Zamanlama</th>
                <th class="col-next">Sonraki</th>
                <th class="col-last">Son gönderim</th>
                <th class="col-actions" aria-label="İşlemler"></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($schedules as $row): ?>
            <?php
            $nextText = '—';
            if (!empty($row['schedule_next_run'])) {
                try {
                    $nextText = (new DateTimeImmutable((string) $row['schedule_next_run']))
                        ->setTimezone(new DateTimeZone('Europe/Istanbul'))->format('d.m.Y H:i');
                } catch (Throwable) {
                    $nextText = '—';
                }
            }
            $periodKey = (string) ($row['report_period'] ?? '');
            $periodLabel = $periodChoices[$periodKey] ?? $periodKey;
            if ($periodKey === 'custom') {
                $periodLabel .= ' (' . ($row['report_date_from'] ?? '') . ' – ' . ($row['report_date_to'] ?? '') . ')';
            }
            $scheduleSummary = match ((string) ($row['schedule_frequency'] ?? '')) {
                'once' => 'Tek sefer',
                'weekly' => 'Haftalık · ' . ($weekdays[(int) ($row['schedule_weekday'] ?? 1)] ?? ''),
                'monthly' => 'Aylık · gün ' . (int) ($row['schedule_day'] ?? 1),
                'yearly' => 'Yıllık · ' . ($months[(int) ($row['schedule_month'] ?? 1)] ?? '') . ' ' . (int) ($row['schedule_day'] ?? 1),
                default => 'Her gün',
            };
            $scheduleSummary .= ' · ' . substr((string) ($row['schedule_time'] ?? '08:00'), 0, 5);
            $recipientPreview = str_replace("\n", ', ', (string) ($row['recipient_emails_text'] ?? ''));
            $lastDeliveryText = '—';
            if (!empty($row['last_delivery_at'])) {
                try {
                    $lastDeliveryText = (new DateTimeImmutable((string) $row['last_delivery_at']))
                        ->setTimezone(new DateTimeZone('Europe/Istanbul'))->format('d.m.Y H:i');
                } catch (Throwable) {
                    $lastDeliveryText = '—';
                }
            }
            $lastDeliveryOk = (string) ($row['last_delivery_status'] ?? '') === 'sent';
            ?>
            <tr class="report-schedule-item" data-schedule-row="<?= (int) $row['schedule_id'] ?>">
                <td class="col-task">
                    <strong><?= e((string) $row['schedule_name']) ?></strong><br>
                    <span class="pill <?= backup_bool($row['schedule_enabled'] ?? false) ? 'ok' : 'dim' ?>">
                        <?= backup_bool($row['schedule_enabled'] ?? false) ? 'Etkin' : 'Kapalı' ?>
                    </span>
                </td>
                <td class="col-report"><?= e($typeChoices[(string) ($row['report_type'] ?? 'trunk')] ?? 'Trunk raporu') ?>
                    <br><small class="muted"><?= e(strtoupper((string) ($row['export_format'] ?? 'excel'))) ?></small></td>
                <td class="col-period"><?= e($periodLabel) ?></td>
                <td class="col-timing"><?= e($scheduleSummary) ?></td>
                <td class="col-next"><?= e($nextText) ?></td>
                <td class="col-last">
                    <?php if (!empty($row['last_delivery_at'])): ?>
                        <span class="pill <?= $lastDeliveryOk ? 'ok' : 'bad' ?>">
                            <?= $lastDeliveryOk ? 'Gönderildi' : 'Başarısız' ?>
                        </span><br>
                        <small><?= e($lastDeliveryText) ?></small>
                    <?php else: ?>
                        <span class="muted">Henüz yok</span>
                    <?php endif; ?>
                </td>
                <td class="col-actions" rowspan="2">
                    <div class="report-schedule-actions backup-actions">
                        <button class="btn sm" type="button" data-edit-schedule="<?= (int) $row['schedule_id'] ?>">Düzenle</button>
                        <button class="btn sm" type="button" data-run-schedule="<?= (int) $row['schedule_id'] ?>">Şimdi gönder</button>
                        <button class="btn sm danger" type="button" data-delete-schedule="<?= (int) $row['schedule_id'] ?>">Sil</button>
                    </div>
                </td>
            </tr>
            <tr class="report-schedule-detail">
                <td colspan="6">
                    <span class="report-schedule-detail-label">Koşullar:</span>
                    <?= e(report_mail_filter_summary($row)) ?>
                    <span aria-hidden="true"> · </span>
                    <span class="report-schedule-detail-label">Alıcılar:</span>
                    <?= e($recipientPreview) ?>
                    <?php if (!empty($row['last_delivery_at'])): ?>
                        <span aria-hidden="true"> · </span>
                        <span class="report-schedule-detail-label">Son alıcı:</span>
                        <?= e((string) ($row['last_delivery_recipient'] ?? '')) ?>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$schedules): ?>
            <tr><td colspan="7" class="muted">Henüz görev yok. Rapor ekranından oluşturun.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</article>

<article class="card flush" id="reportDeliveryLog">
    <header class="card-head"><h2>E-posta gönderim geçmişi</h2></header>
    <table>
        <thead>
            <tr>
                <th>Zaman</th>
                <th>Görev</th>
                <th>Dönem</th>
                <th>Alıcı</th>
                <th>Durum</th>
                <th>Not</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($deliveries as $item): ?>
            <tr>
                <td><?= !empty($item['sent_at'])
                    ? e(date('d.m.Y H:i:s', strtotime((string) $item['sent_at'])))
                    : (!empty($item['started_at']) ? e(date('d.m.Y H:i:s', strtotime((string) $item['started_at']))) : '—') ?></td>
                <td><?= e((string) ($item['schedule_name'] ?? '')) ?></td>
                <td><?= e((string) ($item['report_period_label'] ?? '')) ?></td>
                <td><?= e((string) ($item['recipient_email'] ?? '')) ?></td>
                <td><span class="pill <?= ($item['status'] ?? '') === 'sent' ? 'ok' : 'bad' ?>">
                    <?= ($item['status'] ?? '') === 'sent' ? 'Gönderildi' : 'Başarısız' ?>
                </span></td>
                <td><small class="muted"><?= e((string) (($item['error_message'] ?? '') ?: '—')) ?></small></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$deliveries): ?>
            <tr><td colspan="6" class="muted">Henüz e-posta gönderimi kaydı yok.</td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</article>

<div class="modal" id="reportScheduleModal" hidden>
    <div class="modal-card" id="reportScheduleModalCard">
    <form id="reportScheduleForm">
        <h3 id="reportScheduleModalTitle">Rapor görevi</h3>
        <input type="hidden" name="schedule_id" value="0">
        <input type="hidden" name="filter_src" value="">
        <input type="hidden" name="filter_dst" value="">
        <input type="hidden" name="filter_internal" value="">
        <input type="hidden" name="filter_disposition" value="">
        <input type="hidden" name="filter_uniqueid" value="">
        <input type="hidden" name="filter_queue_id" value="">
        <input type="hidden" name="filter_phone" value="">
        <input type="hidden" name="filter_mail_status" value="">
        <div class="form-grid report-schedule-form report-schedule-grid">
            <label class="wide">Görev adı<input name="schedule_name" maxlength="120" required></label>
            <label>Rapor<select name="report_type">
                <?php foreach ($typeChoices as $value => $label): ?>
                    <option value="<?= e($value) ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>Biçim<select name="export_format">
                <option value="excel">Excel (CSV)</option>
                <option value="pdf">PDF</option>
            </select></label>
            <label>Rapor dönemi<select name="report_period" id="reportMailPeriod">
                <?php foreach ($periodChoices as $value => $label): ?>
                    <option value="<?= e($value) ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label data-report-period-custom>Başlangıç<input type="date" name="report_date_from"></label>
            <label data-report-period-custom>Bitiş<input type="date" name="report_date_to"></label>
            <label class="wide">Alıcı e-postalar
                <textarea name="recipient_emails" rows="4" placeholder="her satıra bir adres"></textarea>
                <small class="muted">En fazla 30 adres</small>
            </label>
            <label class="wide" style="display:flex;align-items:center;gap:8px;color:var(--ink)">
                <input type="checkbox" name="schedule_enabled" checked> Zamanlamayı etkinleştir
            </label>
            <label>Tekrar<select name="schedule_frequency" id="reportScheduleFrequency">
                <?php foreach (['once' => 'Tek sefer', 'daily' => 'Her gün', 'weekly' => 'Her hafta', 'monthly' => 'Her ay', 'yearly' => 'Her yıl'] as $value => $label): ?>
                    <option value="<?= e($value) ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label>Saat<input type="time" name="schedule_time" value="08:00" required></label>
            <label data-schedule-field="once">Tarih<input type="date" name="schedule_date"></label>
            <label data-schedule-field="weekly">Haftanın günü<select name="schedule_weekday">
                <?php foreach ($weekdays as $value => $label): ?>
                    <option value="<?= $value ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
            </select></label>
            <label data-schedule-field="monthly yearly">Ayın günü<input type="number" name="schedule_day" min="1" max="31" value="1"></label>
            <label data-schedule-field="yearly">Ay<select name="schedule_month">
                <?php foreach ($months as $value => $label): ?>
                    <option value="<?= $value ?>"><?= e($label) ?></option>
                <?php endforeach; ?>
            </select></label>
        </div>
        <footer class="modal-actions">
            <button class="btn" type="button" id="reportScheduleCancel">Vazgeç</button>
            <button class="btn primary" type="submit">Kaydet</button>
        </footer>
    </form>
    </div>
</div>

<script id="reportSchedulesData" type="application/json"><?= $schedulesJson ?></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const modal = document.getElementById('reportScheduleModal');
    const modalCard = document.getElementById('reportScheduleModalCard');
    const form = document.getElementById('reportScheduleForm');
    if (!modal || !form) return;
    let data = [];
    try {
        data = JSON.parse(document.getElementById('reportSchedulesData')?.textContent || '[]');
    } catch (error) {
        console.error('Görev listesi okunamadı', error);
        Astera.toast('Görev listesi yüklenemedi', true);
    }
    const byId = Object.fromEntries(data.map((row) => [String(row.schedule_id), row]));
    const frequency = form.querySelector('#reportScheduleFrequency');
    const period = form.querySelector('#reportMailPeriod');
    if (!frequency || !period) return;
    const defaultScheduleWhen = () => {
        const now = new Date();
        const pad = (value) => String(value).padStart(2, '0');
        if (form.elements.schedule_date) {
            form.elements.schedule_date.value = `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
        }
        let hours = now.getHours();
        let minutes = now.getMinutes() + 5;
        if (minutes >= 60) {
            minutes -= 60;
            hours = (hours + 1) % 24;
        }
        if (form.elements.schedule_time) {
            form.elements.schedule_time.value = `${pad(hours)}:${pad(minutes)}`;
        }
    };
    const toggleFields = () => {
        const freq = frequency.value;
        form.querySelectorAll('[data-schedule-field]').forEach((label) => {
            const allowed = (label.getAttribute('data-schedule-field') || '').split(/\s+/);
            label.hidden = !allowed.includes(freq);
        });
        const custom = period.value === 'custom';
        form.querySelectorAll('[data-report-period-custom]').forEach((label) => {
            label.hidden = !custom;
        });
    };
    frequency.addEventListener('change', toggleFields);
    period.addEventListener('change', toggleFields);
    toggleFields();
    const openModal = (row = null) => {
        form.reset();
        form.elements.schedule_id.value = row ? String(row.schedule_id) : '0';
        document.getElementById('reportScheduleModalTitle').textContent = row ? 'Görevi düzenle' : 'Yeni rapor görevi';
        if (!row) {
            defaultScheduleWhen();
        }
        if (row) {
            form.elements.schedule_name.value = row.schedule_name || '';
            form.elements.report_type.value = row.report_type || 'trunk';
            form.elements.export_format.value = row.export_format || 'excel';
            form.elements.report_period.value = row.report_period || 'yesterday';
            form.elements.report_date_from.value = row.report_date_from || '';
            form.elements.report_date_to.value = row.report_date_to || '';
            form.elements.recipient_emails.value = String(row.recipient_emails_text || '').replace(/\\n/g, '\n');
            form.elements.schedule_enabled.checked = row.schedule_enabled === true
                || ['1', 't', 'true', 'yes', 'on'].includes(String(row.schedule_enabled ?? '').toLowerCase());
            form.elements.schedule_frequency.value = row.schedule_frequency || 'daily';
            form.elements.schedule_time.value = (row.schedule_time || '08:00').slice(0, 5);
            form.elements.schedule_weekday.value = row.schedule_weekday || 1;
            form.elements.schedule_day.value = row.schedule_day || 1;
            form.elements.schedule_month.value = row.schedule_month || 1;
            if (row.schedule_once_at) {
                form.elements.schedule_date.value = row.schedule_once_at.slice(0, 10);
            }
            ['filter_src', 'filter_dst', 'filter_internal', 'filter_disposition', 'filter_uniqueid',
                'filter_queue_id', 'filter_phone', 'filter_mail_status'].forEach((field) => {
                if (form.elements[field]) form.elements[field].value = row[field] || '';
            });
        }
        toggleFields();
        modal.hidden = false;
    };
    modalCard?.addEventListener('click', (event) => event.stopPropagation());
    modal.addEventListener('click', (event) => {
        if (event.target === modal) modal.hidden = true;
    });
    document.getElementById('reportScheduleCancel')?.addEventListener('click', () => {
        modal.hidden = true;
    });
    document.querySelectorAll('[data-edit-schedule]').forEach((button) => {
        button.addEventListener('click', () => openModal(byId[button.dataset.editSchedule] || null));
    });
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const payload = Object.fromEntries(new FormData(form).entries());
        payload.schedule_enabled = form.elements.schedule_enabled.checked ? '1' : '';
        if (!String(payload.recipient_emails || '').trim()) {
            Astera.toast('En az bir e-posta alıcısı gerekli', true);
            return;
        }
        try {
            const response = await Astera.post('report_schedule_save', payload);
            Astera.toast(response.message || 'Görev kaydedildi');
            modal.hidden = true;
            setTimeout(() => location.reload(), 500);
        } catch (error) {
            Astera.toast(error.message, true);
        }
    });
    document.querySelectorAll('[data-run-schedule]').forEach((button) => {
        button.addEventListener('click', async () => {
            button.disabled = true;
            try {
                const response = await Astera.post('report_schedule_run', { schedule_id: button.dataset.runSchedule });
                Astera.toast(response.message || 'Gönderim tamamlandı');
                setTimeout(() => location.reload(), 1200);
            } catch (error) {
                Astera.toast(error.message, true);
                button.disabled = false;
            }
        });
    });
    document.querySelectorAll('[data-delete-schedule]').forEach((button) => {
        button.addEventListener('click', async () => {
            if (!window.confirm('Bu rapor görevi silinsin mi?')) return;
            try {
                await Astera.post('report_schedule_delete', { schedule_id: button.dataset.deleteSchedule });
                Astera.toast('Görev silindi');
                setTimeout(() => location.reload(), 500);
            } catch (error) {
                Astera.toast(error.message, true);
            }
        });
    });
});
</script>