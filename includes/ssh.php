<?php
declare(strict_types=1);

function pbx_ssh(string $script): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'ast');
    if ($tmp === false) {
        return ['ok' => false, 'code' => 1, 'output' => 'Geçici dosya oluşturulamadı'];
    }
    file_put_contents($tmp, str_replace("\r\n", "\n", trim($script)) . "\n");

    if (PHP_OS_FAMILY === 'Windows') {
        $cmd = sprintf(
            '"%s" -ssh -P %d %s@%s -pw %s -hostkey %s -batch -m "%s"',
            PLINK,
            SSH_PORT,
            SSH_USER,
            PBX_SSH_HOST,
            SSH_PASS,
            PBX_HOSTKEY,
            $tmp
        );
    } else {
        $options = pbx_openssh_options();
        $cmd = pbx_openssh_prefix() . 'ssh ' . $options . ' '
            . escapeshellarg(SSH_USER . '@' . PBX_SSH_HOST)
            . ' bash -s < ' . escapeshellarg($tmp);
    }

    $lines = [];
    $code = 0;
    exec($cmd . ' 2>&1', $lines, $code);
    @unlink($tmp);

    $output = trim(implode("\n", $lines));
    return ['ok' => $code === 0, 'code' => $code, 'output' => $output];
}

function pbx_cli(string $asteriskCommand): string
{
    $safe = str_replace("'", "'\\''", $asteriskCommand);
    $res = pbx_ssh("asterisk -rx '" . $safe . "'");
    return $res['output'];
}

function pbx_upload(string $local, string $remote): array
{
    if (!is_file($local)) {
        return ['ok' => false, 'code' => 1, 'output' => 'Yerel dosya yok: ' . $local];
    }

    if (PHP_OS_FAMILY === 'Windows') {
        $cmd = sprintf(
            '"%s" -P %d -pw %s -hostkey %s -batch "%s" %s@%s:%s',
            PSCP,
            SSH_PORT,
            SSH_PASS,
            PBX_HOSTKEY,
            $local,
            SSH_USER,
            PBX_SSH_HOST,
            $remote
        );
    } else {
        $cmd = pbx_openssh_prefix() . 'scp ' . pbx_openssh_options(true) . ' '
            . escapeshellarg($local) . ' '
            . escapeshellarg(SSH_USER . '@' . PBX_SSH_HOST . ':' . $remote);
    }

    $lines = [];
    $code = 0;
    exec($cmd . ' 2>&1', $lines, $code);
    return ['ok' => $code === 0, 'code' => $code, 'output' => trim(implode("\n", $lines))];
}

function pbx_download(string $remote, string $local): array
{
    if (!is_dir(dirname($local)) && !mkdir(dirname($local), 0770, true) && !is_dir(dirname($local))) {
        return ['ok' => false, 'code' => 1, 'output' => 'Yerel hedef dizini oluşturulamadı'];
    }
    if (PHP_OS_FAMILY === 'Windows') {
        $cmd = sprintf(
            '"%s" -P %d -pw %s -hostkey %s -batch %s@%s:%s "%s"',
            PSCP,
            SSH_PORT,
            SSH_PASS,
            PBX_HOSTKEY,
            SSH_USER,
            PBX_SSH_HOST,
            $remote,
            $local
        );
    } else {
        $cmd = pbx_openssh_prefix() . 'scp ' . pbx_openssh_options(true) . ' '
            . escapeshellarg(SSH_USER . '@' . PBX_SSH_HOST . ':' . $remote) . ' '
            . escapeshellarg($local);
    }
    $lines = [];
    $code = 0;
    exec($cmd . ' 2>&1', $lines, $code);
    return ['ok' => $code === 0 && is_file($local), 'code' => $code, 'output' => trim(implode("\n", $lines))];
}

function pbx_openssh_options(bool $forScp = false): string
{
    $options = [
        $forScp ? '-P' : '-p',
        (string) SSH_PORT,
        '-o',
        SSH_KEY !== '' ? 'BatchMode=yes' : 'BatchMode=no',
        '-o',
        'ConnectTimeout=10',
        '-o',
        'LogLevel=ERROR',
    ];
    if (SSH_KEY !== '') {
        $options[] = '-i';
        $options[] = SSH_KEY;
    }
    if (SSH_KNOWN_HOSTS !== '') {
        $options[] = '-o';
        $options[] = 'UserKnownHostsFile=' . SSH_KNOWN_HOSTS;
        $options[] = '-o';
        $options[] = 'StrictHostKeyChecking=yes';
    } else {
        $options[] = '-o';
        $options[] = 'StrictHostKeyChecking=accept-new';
    }
    return implode(' ', array_map('escapeshellarg', $options));
}

function pbx_openssh_prefix(): string
{
    if (SSH_KEY === '' && SSH_PASS !== '') {
        return 'sshpass -p ' . escapeshellarg(SSH_PASS) . ' ';
    }
    return '';
}

function pbx_apply_files(
    array $files,
    array $beforeReload = [],
    bool $preferLocalHelper = false
): array
{
    $entries = [];
    foreach ($files as $local => $remote) {
        $localHash = md5_file($local);
        $contents = file_get_contents($local);
        if ($localHash === false || $contents === false) {
            return [
                'ok' => false,
                'changed' => [],
                'output' => 'Yapılandırma dosyası okunamadı: ' . $local,
            ];
        }
        $entries[] = [
            'name' => basename($remote),
            'remote' => $remote,
            'hash' => strtolower($localHash),
            'encoded' => base64_encode($contents),
        ];
    }
    if ($entries === []) {
        return ['ok' => true, 'changed' => [], 'output' => 'Uygulanacak yapılandırma yok.'];
    }

    if ($preferLocalHelper && PHP_OS_FAMILY !== 'Windows') {
        $helper = '/usr/local/sbin/astera-pbx-apply';
        if (is_executable($helper)) {
            $command = 'sudo -n ' . escapeshellarg($helper);
            foreach ($entries as $entry) {
                $command .= ' ' . escapeshellarg($entry['name']);
            }
            $lines = [];
            $code = 0;
            exec($command . ' 2>&1', $lines, $code);
            $changed = [];
            $runtimeOutput = [];
            foreach ($lines as $line) {
                if (str_starts_with($line, '__ASTERA_CHANGED__')) {
                    $changed[] = substr($line, strlen('__ASTERA_CHANGED__'));
                } elseif ($line !== '__ASTERA_NO_CHANGES__' && trim($line) !== '') {
                    $runtimeOutput[] = $line;
                }
            }
            $log = [];
            foreach ($entries as $entry) {
                $log[] = $entry['name'] . (
                    in_array($entry['name'], $changed, true)
                        ? ': yüklendi'
                        : ': değişiklik yok'
                );
            }
            if ($runtimeOutput !== []) {
                $log[] = implode("\n", $runtimeOutput);
            }
            return [
                'ok' => $code === 0,
                'changed' => array_values(array_unique($changed)),
                'output' => trim(implode("\n", $log)),
            ];
        }
    }

    $token = bin2hex(random_bytes(6));
    $commands = ["set -e\numask 022\nchanged_files=''"];
    foreach ($entries as $entry) {
        $remote = escapeshellarg($entry['remote']);
        $commands[] = 'current_hash=$(test -f ' . $remote
            . ' && md5sum ' . $remote . " | awk '{print \$1}' || true)\n"
            . 'if [ "$current_hash" != ' . escapeshellarg($entry['hash']) . ' ]; then '
            . 'changed_files="$changed_files ' . $entry['name'] . '"; '
            . 'echo ' . escapeshellarg('__ASTERA_CHANGED__' . $entry['name']) . '; fi';
    }
    $commands[] = 'if [ -z "$changed_files" ]; then echo __ASTERA_NO_CHANGES__; exit 0; fi';
    foreach ($beforeReload as $command) {
        $commands[] = $command;
    }
    foreach ($entries as $entry) {
        $remoteTemp = dirname($entry['remote']) . '/.' . $entry['name'] . '.' . $token;
        $commands[] = 'case " $changed_files " in *" ' . $entry['name'] . ' "*) '
            . 'printf %s ' . escapeshellarg($entry['encoded'])
            . ' | base64 -d > ' . escapeshellarg($remoteTemp) . '; '
            . 'mv -f ' . escapeshellarg($remoteTemp) . ' ' . escapeshellarg($entry['remote'])
            . ';; esac';
    }
    array_push($commands,
        'chown asterisk:asterisk /etc/asterisk/pjsip.conf /etc/asterisk/pjsip_endpoints.conf /etc/asterisk/pjsip_trunks.conf /etc/asterisk/extensions.conf /etc/asterisk/queues_web.conf /etc/asterisk/voicemail_web.conf /etc/asterisk/confbridge_web.conf /etc/asterisk/res_parking_web.conf /etc/asterisk/musiconhold_web.conf /etc/asterisk/features_web.conf /etc/asterisk/http.conf 2>/dev/null || true',
        'chown root:root /etc/dahdi/system.conf /etc/asterisk/chan_dahdi_web.conf 2>/dev/null || true',
        'chmod 0644 /etc/dahdi/system.conf /etc/asterisk/chan_dahdi_web.conf 2>/dev/null || true'
    );
    $commands[] = 'case " $changed_files " in *" extensions.conf "*) '
        . "asterisk -rx 'dialplan reload';; esac";
    $commands[] = 'case " $changed_files " in *" pjsip.conf "*|*" pjsip_endpoints.conf "*|*" pjsip_trunks.conf "*) '
        . "asterisk -rx 'pjsip reload';; esac";
    $commands[] = 'case " $changed_files " in *" queues_web.conf "*) '
        . "asterisk -rx 'module reload app_queue.so';; esac";
    $commands[] = 'case " $changed_files " in *" voicemail_web.conf "*) '
        . "asterisk -rx 'voicemail reload';; esac";
    $commands[] = 'case " $changed_files " in *" confbridge_web.conf "*) '
        . "asterisk -rx 'module reload app_confbridge.so';; esac";
    $commands[] = 'case " $changed_files " in *" res_parking_web.conf "*) '
        . "asterisk -rx 'module reload res_parking.so';; esac";
    $commands[] = 'case " $changed_files " in *" musiconhold_web.conf "*) '
        . "asterisk -rx 'moh reload';; esac";
    $commands[] = 'case " $changed_files " in *" features_web.conf "*) '
        . "asterisk -rx 'core reload';; esac";
    $commands[] = 'case " $changed_files " in *" system.conf "*|*" chan_dahdi_web.conf "*) '
        . "if grep -q '^span=' /etc/dahdi/system.conf; then "
            . "command -v dahdi_cfg >/dev/null || exit 1; "
            . "modprobe dahdi || exit 1; dahdi_cfg || exit 1; "
            . "fi; systemctl restart asterisk || exit 1; "
            . "attempt=0; while [ ! -S /run/asterisk/asterisk.ctl ] && [ \"\$attempt\" -lt 30 ]; do "
            . "attempt=\$((attempt + 1)); sleep 1; done; "
            . 'test -S /run/asterisk/asterisk.ctl || exit 1;; esac';
    $reload = pbx_ssh(implode("\n", $commands));

    $changed = [];
    $runtimeOutput = [];
    foreach (preg_split('/\r?\n/', (string) ($reload['output'] ?? '')) as $line) {
        if (str_starts_with($line, '__ASTERA_CHANGED__')) {
            $changed[] = substr($line, strlen('__ASTERA_CHANGED__'));
        } elseif ($line !== '__ASTERA_NO_CHANGES__' && trim($line) !== '') {
            $runtimeOutput[] = $line;
        }
    }
    $changed = array_values(array_unique($changed));
    $log = [];
    foreach ($entries as $entry) {
        $log[] = $entry['name'] . (
            in_array($entry['name'], $changed, true)
                ? ': yüklendi'
                : ': değişiklik yok'
        );
    }
    if ($runtimeOutput !== []) {
        $log[] = implode("\n", $runtimeOutput);
    }
    return [
        'ok' => $reload['ok'],
        'changed' => $changed,
        'output' => trim(implode("\n", $log)),
    ];
}
