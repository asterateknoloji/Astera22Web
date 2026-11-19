<?php
$ntpSettings = [];
$ntpStatus = [];
try {
    $ntpSettings = ntp_settings();
    $ntpStatus = ntp_live_status();
} catch (Throwable $exception) {
    $ntpStatus = ['ok' => false, 'error' => $exception->getMessage()];
}
$ntpEnabled = in_array(
    strtolower((string) ($ntpSettings['enabled'] ?? 'true')),
    ['1', 't', 'true', 'yes', 'on'],
    true
);
$ntpSynchronized = !empty($ntpStatus['synchronized']);
$ntpServerText = preg_replace(
    '/[\s,;]+/',
    "\n",
    trim((string) ($ntpSettings['ntp_servers'] ?? implode(', ', ntp_default_servers())))
) ?? '';
$manualTimeValue = ntp_manual_time_local_value(
    !empty($ntpStatus['ok']) ? (string) ($ntpStatus['system_time'] ?? '') : ''
);
$currentTimezone = (string) ($ntpStatus['timezone'] ?? 'Europe/Istanbul');
$postgresTimezone = ntp_postgres_timezone();
$pgNeedsSetup = ntp_postgres_timezone_needs_setup($postgresTimezone);
$pgOutOfSync = !$pgNeedsSetup && $postgresTimezone !== '' && $postgresTimezone !== $currentTimezone;
$defaultApplyPg = $pgNeedsSetup || $pgOutOfSync;
$defaultApplyAst = $pgNeedsSetup || $pgOutOfSync;
$timezoneGroups = ntp_timezone_groups();
if ($currentTimezone !== '' && !in_array($currentTimezone, ntp_list_timezones(), true)) {
    $timezoneGroups = ['Mevcut' => [$currentTimezone]] + $timezoneGroups;
}
?>
<style>
.ntp-settings-form{display:grid;gap:18px}
.ntp-server-field{display:grid;gap:7px;width:100%}
.ntp-server-list{width:100%;min-height:190px;resize:vertical;font-family:ui-monospace,Consolas,monospace;line-height:1.65}
.ntp-manual-form{display:grid;gap:14px;max-width:420px}
.ntp-manual-form input[type="datetime-local"]{width:100%}
.ntp-timezone-form{display:grid;gap:12px;max-width:640px;margin:0 0 18px;padding:14px 0 18px;border-bottom:1px solid var(--line)}
.ntp-timezone-search{width:100%}
.ntp-timezone-select{width:100%;font-size:13px}
.ntp-timezone-apply-options{display:grid;gap:8px;padding:10px 12px;border:1px solid var(--line);border-radius:10px;background:var(--line-soft)}
.ntp-timezone-apply-options label{display:flex;align-items:flex-start;gap:8px;color:var(--ink);font-size:13px}
.ntp-timezone-apply-options input{margin-top:3px}
.ntp-timezone-actions{display:flex;flex-wrap:wrap;gap:8px;align-items:center}
</style>
<article class="card">
    <div class="toolbar">
        <div>
            <h2>NTP Saat Eşitleme</h2>
            <p class="muted">Santral saatini güvenilir internet saat sunucularıyla otomatik eşitler.</p>
        </div>
        <span class="pill <?= $ntpSynchronized ? 'ok' : 'bad' ?>">
            <?= $ntpSynchronized ? 'Eşitlenmiş' : 'Eşitlenmemiş' ?>
        </span>
    </div>
    <?php if (empty($ntpStatus['ok'])): ?>
        <p class="alert bad"><?= e((string) ($ntpStatus['error'] ?? 'NTP durumu okunamadı')) ?></p>
    <?php else: ?>
        <dl class="kv">
            <dt>Sistem tarihi / saati</dt><dd><?= e((string) ($ntpStatus['system_time'] ?? '—')) ?></dd>
            <dt>Sistem saat dilimi</dt><dd><?= e((string) ($ntpStatus['timezone'] ?? '—')) ?></dd>
            <dt>PostgreSQL saat dilimi</dt>
            <dd><?= e($postgresTimezone !== '' ? $postgresTimezone : '—') ?>
                <?php if ($pgNeedsSetup): ?>
                    <span class="pill bad">Tanımsız / varsayılan</span>
                <?php elseif ($pgOutOfSync): ?>
                    <span class="pill bad">Sistemden farklı</span>
                <?php else: ?>
                    <span class="pill ok">Uyumlu</span>
                <?php endif; ?>
            </dd>
            <dt>NTP servisi</dt><dd><?= e((string) ($ntpStatus['service'] ?? '—')) ?></dd>
            <dt>Aktif sunucu</dt>
            <dd>
                <?= e((string) (($ntpStatus['server'] ?? '') ?: 'Henüz seçilmedi')) ?>
                <?= !empty($ntpStatus['address']) ? ' · ' . e((string) $ntpStatus['address']) : '' ?>
            </dd>
        </dl>
    <?php endif; ?>
    <form id="ntpTimezoneForm" class="ntp-timezone-form">
        <label>Saat dilimi ara
            <input type="search" class="ntp-timezone-search" id="ntpTimezoneFilter"
                placeholder="Örn. Istanbul, Dubai, New_York" autocomplete="off"
                <?= empty($ntpStatus['ok']) ? 'disabled' : '' ?>>
        </label>
        <label>Saat dilimi
            <select class="ntp-timezone-select" name="timezone" id="ntpTimezoneSelect"
                <?= empty($ntpStatus['ok']) ? 'disabled' : '' ?> required>
                <?php foreach ($timezoneGroups as $region => $zones): ?>
                    <optgroup label="<?= e($region) ?>">
                        <?php foreach ($zones as $zoneId): ?>
                            <option value="<?= e($zoneId) ?>" <?= $currentTimezone === $zoneId ? 'selected' : '' ?>>
                                <?= e(ntp_timezone_option_label($zoneId)) ?>
                            </option>
                        <?php endforeach; ?>
                    </optgroup>
                <?php endforeach; ?>
            </select>
            <small class="muted">Parantez içi UTC offset’tir (ör. +3, −5). Linux <code>timedatectl</code> ile uygulanır.</small>
        </label>
        <div class="ntp-timezone-apply-options" id="ntpTimezoneApplyOptions">
            <label>
                <input type="checkbox" name="apply_postgresql" value="1"
                    <?= $defaultApplyPg ? 'checked' : '' ?>
                    data-ntp-pg-default="<?= $defaultApplyPg ? '1' : '0' ?>">
                <span>
                    <strong>PostgreSQL saat dilimini güncelle</strong>
                    <?php if ($pgNeedsSetup): ?>
                        <br><small class="muted">Saat dilimi boş veya varsayılan (UTC) — uygulama önerilir.</small>
                    <?php elseif ($postgresTimezone !== ''): ?>
                        <br><small class="muted">Mevcut: <?= e($postgresTimezone) ?>
                            <?= $pgOutOfSync ? ' · sistemden farklı' : '' ?></small>
                    <?php endif; ?>
                </span>
            </label>
            <label>
                <input type="checkbox" name="apply_asterisk" value="1"
                    <?= $defaultApplyAst ? 'checked' : '' ?>
                    data-ntp-ast-default="<?= $defaultApplyAst ? '1' : '0' ?>">
                <span>
                    <strong>Asterisk’i yeniden başlat</strong>
                    <br><small class="muted">Yeni sistem saat diliminin çağrı kayıtlarına yansıması için önerilir.</small>
                </span>
            </label>
        </div>
        <div class="ntp-timezone-actions">
            <button class="btn primary" type="submit" <?= empty($ntpStatus['ok']) ? 'disabled' : '' ?>>
                Saat dilimini uygula
            </button>
        </div>
    </form>
    <form id="ntpSettingsForm" class="ntp-settings-form">
        <label><input type="checkbox" name="enabled" <?= $ntpEnabled ? 'checked' : '' ?>>
            Otomatik NTP eşitlemesini etkinleştir
        </label>
        <label class="ntp-server-field">NTP sunucuları
            <textarea class="ntp-server-list" name="ntp_servers" rows="7"
                placeholder="tr.pool.ntp.org&#10;pool.ntp.org&#10;time.cloudflare.com"><?= e($ntpServerText) ?></textarea>
            <small class="muted">Her satıra bir NTP sunucusu yazın. En fazla 8 sunucu.</small>
        </label>
        <div class="toolbar left">
            <button class="btn primary" type="submit">NTP Ayarlarını Uygula</button>
            <button class="btn" type="button" id="ntpSyncNow">Şimdi Eşitle</button>
        </div>
    </form>
</article>
<article class="card">
    <h2>Manuel saat ve tarih</h2>
    <p class="muted">
        Santralin sistem saatini elle ayarlayın. Bu işlem otomatik NTP eşitlemesini kapatır;
        daha sonra tekrar etkinleştirmek için yukarıdaki NTP ayarlarını kullanın.
    </p>
    <form id="ntpManualTimeForm" class="ntp-manual-form">
        <label>Tarih ve saat
            <input type="datetime-local" name="system_time" value="<?= e($manualTimeValue) ?>" required
                <?= $manualTimeValue === '' ? '' : 'step="60"' ?>>
            <small class="muted">Mevcut saat dilimi: <?= e((string) ($ntpStatus['timezone'] ?? '—')) ?></small>
        </label>
        <button class="btn primary" type="submit" <?= empty($ntpStatus['ok']) ? 'disabled' : '' ?>>
            Manuel saati uygula
        </button>
    </form>
</article>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const form = document.getElementById('ntpSettingsForm');
    const timezoneForm = document.getElementById('ntpTimezoneForm');
    const syncButton = document.getElementById('ntpSyncNow');
    const manualForm = document.getElementById('ntpManualTimeForm');
    const tzFilter = document.getElementById('ntpTimezoneFilter');
    const tzSelect = document.getElementById('ntpTimezoneSelect');
    const pgTz = <?= json_encode($postgresTimezone, JSON_UNESCAPED_UNICODE) ?>;
    const pgNeedsSetup = <?= $pgNeedsSetup ? 'true' : 'false' ?>;
    const systemTz = <?= json_encode($currentTimezone, JSON_UNESCAPED_UNICODE) ?>;
    const syncApplyCheckboxes = () => {
        if (!timezoneForm) return;
        const selected = timezoneForm.elements.timezone?.value || '';
        const pgBox = timezoneForm.elements.apply_postgresql;
        const astBox = timezoneForm.elements.apply_asterisk;
        if (!pgBox || !astBox) return;
        if (pgNeedsSetup) {
            pgBox.checked = true;
            astBox.checked = true;
            return;
        }
        const pgMismatch = pgTz !== '' && selected !== '' && pgTz !== selected;
        const sysMismatch = systemTz !== '' && selected !== '' && systemTz !== selected;
        if (pgMismatch || sysMismatch) {
            if (pgBox.dataset.ntpPgDefault !== '1') {
                pgBox.checked = false;
            }
            if (astBox.dataset.ntpAstDefault !== '1') {
                astBox.checked = false;
            }
        }
    };
    tzFilter?.addEventListener('input', () => {
        const query = tzFilter.value.trim().toLowerCase();
        tzSelect?.querySelectorAll('option').forEach((option) => {
            const text = option.textContent?.toLowerCase() || '';
            option.hidden = query !== '' && !text.includes(query);
        });
        tzSelect?.querySelectorAll('optgroup').forEach((group) => {
            const visible = [...group.querySelectorAll('option')].some((option) => !option.hidden);
            group.hidden = !visible;
        });
    });
    tzSelect?.addEventListener('change', syncApplyCheckboxes);
    syncApplyCheckboxes();
    timezoneForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const submitButton = timezoneForm.querySelector('[type="submit"]');
        submitButton.disabled = true;
        try {
            const response = await Astera.post('ntp_timezone_apply', {
                timezone: timezoneForm.elements.timezone.value,
                apply_postgresql: timezoneForm.elements.apply_postgresql?.checked ? '1' : '',
                apply_asterisk: timezoneForm.elements.apply_asterisk?.checked ? '1' : '',
            });
            Astera.toast(response.message || 'Saat dilimi güncellendi');
            setTimeout(() => location.reload(), 900);
        } catch (error) {
            Astera.toast(error.message, true);
            submitButton.disabled = false;
        }
    });
    form?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const submitButton = form.querySelector('[type="submit"]');
        submitButton.disabled = true;
        try {
            const response = await Astera.post('ntp_setting_apply', {
                enabled: form.elements.enabled.checked ? '1' : '',
                ntp_servers: form.elements.ntp_servers.value
            });
            Astera.toast(response.message || 'NTP ayarları uygulandı');
            setTimeout(() => location.reload(), 700);
        } catch (error) {
            Astera.toast(error.message, true);
            submitButton.disabled = false;
        }
    });
    syncButton?.addEventListener('click', async () => {
        syncButton.disabled = true;
        try {
            const response = await Astera.post('ntp_sync_now');
            Astera.toast(response.message || 'NTP eşitlemesi başlatıldı');
            setTimeout(() => location.reload(), 700);
        } catch (error) {
            Astera.toast(error.message, true);
            syncButton.disabled = false;
        }
    });
    manualForm?.addEventListener('submit', async (event) => {
        event.preventDefault();
        const value = manualForm.elements.system_time.value;
        if (!value) {
            Astera.toast('Tarih ve saat seçin', true);
            return;
        }
        const formatted = value.replace('T', ' ');
        if (!window.confirm(
            `Sistem saati "${formatted}" olarak ayarlanacak.\n\nOtomatik NTP eşitlemesi kapatılacak. Devam edilsin mi?`
        )) {
            return;
        }
        const submitButton = manualForm.querySelector('[type="submit"]');
        submitButton.disabled = true;
        try {
            const response = await Astera.post('ntp_manual_time_apply', { system_time: value });
            Astera.toast(response.message || 'Sistem saati güncellendi');
            setTimeout(() => location.reload(), 700);
        } catch (error) {
            Astera.toast(error.message, true);
            submitButton.disabled = false;
        }
    });
});
</script>