<?php
declare(strict_types=1);

require_once __DIR__ . '/report_mail.php';

function render_report_email_task_button(
    string $reportType,
    string $defaultName = '',
    string $filterFormSelector = '.cdr-filters'
): void {
    $GLOBALS['_report_email_task_ui'] = true;
    $typeLabel = report_mail_type_choices()[$reportType] ?? $reportType;
    $defaultName = $defaultName !== '' ? $defaultName : $typeLabel;
    ?>
    <button
        class="btn sm primary"
        type="button"
        data-report-email-task
        data-report-type="<?= e($reportType) ?>"
        data-default-name="<?= e($defaultName) ?>"
        data-filter-form="<?= e($filterFormSelector) ?>"
    >Görev oluştur</button>
    <?php
}

function render_report_email_task_assets(): void
{
    if (empty($GLOBALS['_report_email_task_ui'])) {
        return;
    }
    static $rendered = false;
    if ($rendered) {
        return;
    }
    $rendered = true;
    $periodChoices = report_mail_period_choices();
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
    </style>
    <div class="modal" id="reportEmailTaskModal" hidden>
        <div class="modal-card">
            <form id="reportEmailTaskForm">
                <h3>E-posta görevi</h3>
                <p class="muted" id="reportEmailTaskSummary">Rapor koşulları ekrandaki filtrelerden alınır.</p>
                <input type="hidden" name="schedule_id" value="0">
                <input type="hidden" name="report_type" value="trunk">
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
                    <label>Gönderim dönemi<select name="report_period" id="reportEmailTaskPeriod">
                        <?php foreach ($periodChoices as $value => $label): ?>
                            <option value="<?= e($value) ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label>Biçim<select name="export_format">
                        <option value="excel">Excel (CSV)</option>
                        <option value="pdf">PDF</option>
                    </select></label>
                    <label data-report-period-custom hidden>Başlangıç<input type="date" name="report_date_from"></label>
                    <label data-report-period-custom hidden>Bitiş<input type="date" name="report_date_to"></label>
                    <label class="wide">Alıcı e-postalar
                        <textarea name="recipient_emails" rows="4" required placeholder="her satıra bir adres"></textarea>
                    </label>
                    <label class="wide" style="display:flex;align-items:center;gap:8px;color:var(--ink)">
                        <input type="checkbox" name="schedule_enabled" checked> Zamanlamayı etkinleştir
                    </label>
                    <label>Tekrar<select name="schedule_frequency" id="reportEmailTaskFrequency">
                        <?php foreach (['once' => 'Tek sefer', 'daily' => 'Her gün', 'weekly' => 'Her hafta', 'monthly' => 'Her ay', 'yearly' => 'Her yıl'] as $value => $label): ?>
                            <option value="<?= e($value) ?>" <?= $value === 'daily' ? 'selected' : '' ?>><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label>Saat<input type="time" name="schedule_time" value="08:00" required></label>
                    <label data-schedule-field="once" hidden>Tarih<input type="date" name="schedule_date"></label>
                    <label data-schedule-field="weekly" hidden>Haftanın günü<select name="schedule_weekday">
                        <?php foreach ($weekdays as $value => $label): ?>
                            <option value="<?= $value ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label data-schedule-field="monthly yearly" hidden>Ayın günü<input type="number" name="schedule_day" min="1" max="31" value="1"></label>
                    <label data-schedule-field="yearly" hidden>Ay<select name="schedule_month">
                        <?php foreach ($months as $value => $label): ?>
                            <option value="<?= $value ?>"><?= e($label) ?></option>
                        <?php endforeach; ?>
                    </select></label>
                </div>
                <footer class="modal-actions">
                    <button class="btn" type="button" id="reportEmailTaskCancel">Vazgeç</button>
                    <button class="btn primary" type="submit">Kaydet</button>
                </footer>
            </form>
        </div>
    </div>
    <script>
    document.addEventListener('DOMContentLoaded', () => {
        const modal = document.getElementById('reportEmailTaskModal');
        const form = document.getElementById('reportEmailTaskForm');
        if (!modal || !form) return;
        const summary = document.getElementById('reportEmailTaskSummary');
        const period = form.querySelector('#reportEmailTaskPeriod');
        const frequency = form.querySelector('#reportEmailTaskFrequency');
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
        const readFilterForm = (selector) => {
            const filterForm = document.querySelector(selector);
            if (!filterForm) return {};
            return Object.fromEntries(new FormData(filterForm).entries());
        };
        const applyScreenFilters = (reportType, filterData) => {
            const set = (name, value) => {
                if (form.elements[name]) form.elements[name].value = value || '';
            };
            set('filter_src', filterData.src || '');
            set('filter_dst', filterData.dst || '');
            set('filter_internal', filterData.internal || '');
            set('filter_disposition', filterData.disposition || '');
            set('filter_uniqueid', filterData.uniqueid || '');
            set('filter_queue_id', filterData.queue_id || '');
            set('filter_phone', (filterData.phone || '').replace(/\D+/g, ''));
            set('filter_mail_status', filterData.mail_status || '');
            const parts = [];
            if (reportType === 'cdr') {
                if (filterData.src) parts.push('Arayan: ' + filterData.src);
                if (filterData.dst) parts.push('Aranan: ' + filterData.dst);
                if (filterData.internal) parts.push('Dahili: ' + filterData.internal);
                if (filterData.disposition) parts.push('Durum: ' + filterData.disposition);
                if (filterData.uniqueid) parts.push('UNIQUEID: ' + filterData.uniqueid);
            } else if (reportType === 'queue_missed') {
                if (filterData.queue_id) parts.push('Kuyruk: ' + filterData.queue_id);
                if (filterData.phone) parts.push('Numara: ' + filterData.phone);
                if (filterData.mail_status) parts.push('Mail: ' + filterData.mail_status);
            } else {
                parts.push('Trunk özeti');
            }
            summary.textContent = parts.length
                ? 'Koşullar: ' + parts.join(' · ')
                : 'Koşul yok — tüm kayıtlar gönderilir.';
            if (filterData.date_from) form.elements.report_date_from.value = filterData.date_from;
            if (filterData.date_to) form.elements.report_date_to.value = filterData.date_to;
        };
        const guessPeriod = (filterData) => {
            const from = filterData.date_from || '';
            const to = filterData.date_to || '';
            const options = <?php
            $periodMap = [];
            foreach (report_period_options() as $key => [, $fromDate, $toDate]) {
                $periodMap[$key] = [$fromDate->format('Y-m-d'), $toDate->format('Y-m-d')];
            }
            echo json_encode($periodMap, JSON_UNESCAPED_UNICODE);
            ?>;
            let matched = '';
            Object.entries(options).forEach(([key, [start, end]]) => {
                if (start === from && end === to) matched = key;
            });
            period.value = matched || 'yesterday';
            toggleFields();
        };
        modal.addEventListener('click', (event) => {
            if (event.target === modal) modal.hidden = true;
        });
        document.querySelectorAll('[data-report-email-task]').forEach((button) => {
            button.addEventListener('click', () => {
                const reportType = button.dataset.reportType || 'trunk';
                const filterData = readFilterForm(button.dataset.filterForm || '.cdr-filters');
                form.reset();
                form.elements.schedule_id.value = '0';
                form.elements.report_type.value = reportType;
                form.elements.schedule_name.value = button.dataset.defaultName || '';
                form.elements.schedule_enabled.checked = true;
                const now = new Date();
                const pad = (value) => String(value).padStart(2, '0');
                let hours = now.getHours();
                let minutes = now.getMinutes() + 5;
                if (minutes >= 60) {
                    minutes -= 60;
                    hours = (hours + 1) % 24;
                }
                form.elements.schedule_time.value = `${pad(hours)}:${pad(minutes)}`;
                if (form.elements.schedule_date) {
                    form.elements.schedule_date.value =
                        `${now.getFullYear()}-${pad(now.getMonth() + 1)}-${pad(now.getDate())}`;
                }
                applyScreenFilters(reportType, filterData);
                guessPeriod(filterData);
                toggleFields();
                modal.hidden = false;
            });
        });
        document.getElementById('reportEmailTaskCancel')?.addEventListener('click', () => {
            modal.hidden = true;
        });
        form.addEventListener('submit', async (event) => {
            event.preventDefault();
            const payload = Object.fromEntries(new FormData(form).entries());
            payload.schedule_enabled = form.elements.schedule_enabled.checked ? '1' : '';
            try {
                const response = await Astera.post('report_schedule_save', payload);
                Astera.toast(response.message || 'Görev kaydedildi');
                modal.hidden = true;
            } catch (error) {
                Astera.toast(error.message, true);
            }
        });
        toggleFields();
    });
    </script>
    <?php
}