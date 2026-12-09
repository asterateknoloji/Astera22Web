<?php
declare(strict_types=1);

function installer_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$installer = (string) file_get_contents(dirname(__DIR__) . '/install_new_pbx.sh');

preg_match_all(
    '/^(?:php -l|bash -n|php|test -s) "\$TARGET_APP_DIR\/([^"$]+)"(?:\s|$)/m',
    $installer,
    $validatedFiles
);
foreach (array_unique($validatedFiles[1] ?? []) as $relativePath) {
    installer_assert(
        is_file(dirname(__DIR__) . '/' . $relativePath),
        'Kurulum doğrulamasında bulunmayan dosya zorunlu tutuluyor: ' . $relativePath
    );
}

installer_assert(
    str_contains($installer, 'PHP_BIN="$(readlink -f "$PHP_BIN")"')
        && str_contains($installer, 'PHP_VERSION="$("$PHP_BIN" -r'),
    'Distro varsayılan PHP CLI binary ve sürümü sabitlenmelidir'
);
installer_assert(
    str_contains($installer, 'ensure_required_php_extension curl curl curl')
        && str_contains($installer, 'ensure_required_php_extension pdo_pgsql pgsql pdo_pgsql pgsql'),
    'curl ve pdo_pgsql seçilen PHP sürümü için zorunlu kurulmalıdır'
);
installer_assert(
    str_contains($installer, 'apt-cache show "${PHP_PACKAGE_PREFIX}-${package_suffix}"')
        && str_contains($installer, 'apt-cache show "php-${package_suffix}"'),
    'Sürüme özel paket tercih edilmeli ve distro meta paketine geri düşülmelidir'
);
installer_assert(
    str_contains($installer, 'phpenmod -v "$PHP_VERSION" "$module"'),
    'Zorunlu uzantılar seçilen PHP sürümü için etkinleştirilmelidir'
);
installer_assert(
    str_contains($installer, <<<'CHECK'
"$PHP_BIN" -r 'exit(extension_loaded($argv[1]) ? 0 : 1);' "$extension_name"
CHECK),
    'Uzantı doğrulaması aynı PHP binary üzerinde extension_loaded kullanmalıdır'
);
installer_assert(
    !str_contains($installer, 'php -m | grep -Fxq'),
    'pipefail altında hatalı SIGPIPE sonucu üreten php -m boru hattı kullanılmamalıdır'
);
installer_assert(
    !str_contains($installer, 'for required_php_ext in curl pdo_pgsql pdo_mysql; do'),
    'pdo_mysql ana kurulum için zorunlu olmamalıdır'
);
installer_assert(
    str_contains($installer, '|| ! "${APT_GET[@]}" install -y --no-install-recommends "$php_mysql_package"; then'),
    'PHP MySQL paketi best-effort kurulmalıdır'
);
installer_assert(
    str_contains($installer, 'APT_GET=(apt-get -o DPkg::Lock::Timeout=900)'),
    'Paket yöneticisi kilidi açılana kadar installer beklemelidir'
);
installer_assert(
    str_contains($installer, <<<'CHECK'
if ! "$PHP_BIN" -r 'exit(extension_loaded("pdo_mysql") ? 0 : 1);'; then
CHECK)
        && str_contains($installer, 'Visual IVR MySQL/MariaDB entegrasyonu icin gerekir'),
    'Eksik pdo_mysql için açıklayıcı bilgi mesajı verilmelidir'
);
installer_assert(
    !str_contains($installer, 'Zorunlu PHP uzantisi yuklu degil: pdo_mysql'),
    'Eksik pdo_mysql kurulumu durdurmamalıdır'
);
installer_assert(
    str_contains($installer, '078_system_backup_exact_restore.sql')
        && str_contains($installer, '079_restore_runtime_grants.sql')
        && str_contains($installer, '080_panel_user_queue_scope.sql')
        && str_contains($installer, '081_queue_missed_followups.sql')
        && str_contains($installer, '082_queue_missed_followup_direction.sql')
        && str_contains($installer, '085_alarm_defaults_disabled.sql'),
    'Installer güncel 078-085 migration dosyalarını uygulamalıdır'
);
installer_assert(
    str_contains($installer, 'Eksik kaynak migration: migrations/%s')
        && substr_count($installer, '080_panel_user_queue_scope.sql') >= 2
        && substr_count($installer, '082_queue_missed_followup_direction.sql') >= 2
        && substr_count($installer, '085_alarm_defaults_disabled.sql') >= 2,
    'Installer hedefe başlamadan önce güncel migration kaynak dosyalarını doğrulamalıdır'
);
installer_assert(
    str_contains($installer, 'SELECT 1 FROM astera_schema_migrations WHERE version =')
        && str_contains($installer, 'Migration zaten uygulanmis, atlaniyor:'),
    'Installer daha önce uygulanmış migration dosyalarını tekrar çalıştırmamalıdır'
);
installer_assert(
    str_contains($installer, "WHERE status IN ('queued', 'running')")
        && str_contains($installer, 'systemctl restart astera-backup-worker.service')
        && str_contains($installer, 'journalctl -u astera-backup-worker.service -n 80'),
    'Installer taşınmış backup işlerini kapatmalı ve backup worker hatasını tanılamalıdır'
);
installer_assert(
    str_contains($installer, 'Runtime veritabani yetkileri migration durumundan bagimsiz yenileniyor')
        && substr_count($installer, '079_restore_runtime_grants.sql') >= 3,
    'İçe aktarılan migration kaydı olsa da runtime veritabanı yetkileri yeniden uygulanmalıdır'
);
installer_assert(
    str_contains($installer, 'Eksik backup worker service dosyasi'),
    'Backup worker unit dosyası hedef kuruluma başlamadan doğrulanmalıdır'
);
installer_assert(
    str_contains($installer, 'make NOISY_BUILD=yes -j1 third-party')
        && str_contains($installer, 'Asterisk 22 bundled PJProject tek is parcaciginda derleniyor'),
    'Bundled PJProject paralel derlemeden önce ayrıntılı ve tek iş parçacığında derlenmelidir'
);
installer_assert(
    str_contains($installer, 'ops/asterisk/pjproject_openssl4.patch')
        && str_contains($installer, "patch -d third-party/pjproject/source -p1 --forward")
        && str_contains($installer, "utc = tm->type == V_ASN1_UTCTIME;"),
    'OpenSSL 4 kullanan hedefler için resmi bundled PJProject uyumluluk yaması uygulanmalıdır'
);
installer_assert(
    str_contains($installer, 'Tani icin gecici calisma dizini korundu:'),
    'Başarısız derlemenin geçici çalışma dizini tanı için korunmalıdır'
);
installer_assert(
    str_contains($installer, 'ops/install/reset_new_pbx.sql')
        && str_contains($installer, 'ops/install/reset_new_pbx.php')
        && str_contains($installer, 'Kaynak santral verileri yeni PBX icin sifirlaniyor')
        && str_contains($installer, '<"$NEW_PBX_RESET_SQL"'),
    'Yeni kurulum kaynak santralin işletme verilerini otomatik sıfırlamalıdır'
);
installer_assert(
    str_contains($installer, 'touch /var/log/asterisk/security.log')
        && str_contains($installer, 'chown asterisk:asterisk /var/log/asterisk/security.log')
        && str_contains($installer, 'chmod 0640 /var/log/asterisk/security.log'),
    'Fail2ban doğrulanmadan önce Asterisk güvenlik günlüğü hazırlanmalıdır'
);
installer_assert(
    !str_contains($installer, 'gigaset/n720/n720_dahili_harici_directory.php'),
    'Kaldırılan N720 dahili ve harici rehber dosyası kurulumda zorunlu tutulmamalıdır'
);
installer_assert(
    str_contains($installer, '/var/spool/asterisk/monitor -type f -delete')
        && str_contains($installer, 'PRESERVED_MEDIA_FILE_COUNT')
        && str_contains($installer, '/var/lib/asterisk/sounds/custom'),
    'Görüşme kayıtları temizlenirken yüklenen medya dosyaları korunmalıdır'
);

$newPbxResetSql = (string) file_get_contents(
    dirname(__DIR__) . '/ops/install/reset_new_pbx.sql'
);
installer_assert(
    str_contains($newPbxResetSql, 'TRUNCATE TABLE')
        && str_contains($newPbxResetSql, 'callcenter_agents')
        && str_contains($newPbxResetSql, 'callcenter_agent_sessions')
        && str_contains($newPbxResetSql, 'callcenter_survey_evaluations')
        && str_contains($newPbxResetSql, 'call_recordings')
        && str_contains($newPbxResetSql, 'queue_log'),
    'Yeni PBX SQL sıfırlaması çağrı ve Agent geçmişini kapsamalıdır'
);

$ringgroupLicensing = (string) file_get_contents(
    dirname(__DIR__) . '/migrations/055_ringgroup_licensing.sql'
);
installer_assert(
    substr_count($ringgroupLicensing, "'panel.users'") === 3,
    '055 migration tekrar çalıştırıldığında panel.users lisans kodunu reddetmemelidir'
);

echo "install_new_pbx_test: OK\n";
