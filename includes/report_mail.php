<?php
declare(strict_types=1);

require_once __DIR__ . '/backups.php';
require_once __DIR__ . '/report_period.php';
require_once __DIR__ . '/trunk_report_document.php';
require_once __DIR__ . '/cdr_report_document.php';
require_once __DIR__ . '/queue_missed_report_document.php';
require_once __DIR__ . '/alarms.php';
require_once __DIR__ . '/callcenter.php';

function report_mail_from_email(): string
{
    return 'callcenter@astera.com.tr';
}

function report_mail_apply_sender(array $smtp): array
{
    $smtp['from_email'] = report_mail_from_email();
    return $smtp;
}

function report_mail_period_choices(): array
{
    return [
        'today' => 'Bugün',
        'yesterday' => 'Dün',
        'this_week' => 'Bu hafta',
        'previous_week' => 'Geçen hafta',
        'this_month' => 'Bu ay',
        'previous_month' => 'Geçen ay',
        'custom' => 'Sabit tarih aralığı',
    ];
}

function report_mail_type_choices(): array
{
    return [
        'trunk' => 'Trunk raporu',
        'cdr' => 'Çağrı listesi',
        'queue_missed' => 'Kuyruk kaçan çağrılar',
    ];
}

function report_mail_filter_fields(): array
{
    return [
        'filter_src',
        'filter_dst',
        'filter_internal',
        'filter_disposition',
        'filter_uniqueid',
        'filter_queue_id',
        'filter_phone',
        'filter_mail_status',
    ];
}

function report_mail_parse_filter_post(array $post, string $reportType): array
{
    $filters = array_fill_keys(report_mail_filter_fields(), '');
    if ($reportType === 'trunk') {
        return $filters;
    }
    if ($reportType === 'cdr') {
        $filters['filter_src'] = mb_substr(trim((string) ($post['filter_src'] ?? '')), 0, 64);
        $filters['filter_dst'] = mb_substr(trim((string) ($post['filter_dst'] ?? '')), 0, 64);
        $filters['filter_internal'] = mb_substr(trim((string) ($post['filter_internal'] ?? '')), 0, 64);
        $filters['filter_disposition'] = mb_substr(trim((string) ($post['filter_disposition'] ?? '')), 0, 32);
        $filters['filter_uniqueid'] = mb_substr(trim((string) ($post['filter_uniqueid'] ?? '')), 0, 64);
        return $filters;
    }
    $filters['filter_queue_id'] = mb_substr(trim((string) ($post['filter_queue_id'] ?? '')), 0, 64);
    $filters['filter_phone'] = mb_substr(preg_replace('/\D+/', '', (string) ($post['filter_phone'] ?? '')) ?? '', 0, 32);
    $mailStatus = trim((string) ($post['filter_mail_status'] ?? ''));
    if (!in_array($mailStatus, ['', 'sent', 'partial', 'failed', 'pending', 'not_sent'], true)) {
        $mailStatus = '';
    }
    $filters['filter_mail_status'] = $mailStatus;
    return $filters;
}

function report_mail_filter_summary(array $schedule): string
{
    $parts = [];
    $type = (string) ($schedule['report_type'] ?? 'trunk');
    if ($type === 'cdr') {
        foreach ([
            'filter_src' => 'Arayan',
            'filter_dst' => 'Aranan',
            'filter_internal' => 'Dahili',
            'filter_disposition' => 'Durum',
            'filter_uniqueid' => 'UNIQUEID',
        ] as $key => $label) {
            $value = trim((string) ($schedule[$key] ?? ''));
            if ($value !== '') {
                $parts[] = $label . ': ' . $value;
            }
        }
    } elseif ($type === 'queue_missed') {
        $queueId = trim((string) ($schedule['filter_queue_id'] ?? ''));
        if ($queueId !== '') {
            $parts[] = 'Kuyruk: ' . $queueId;
        }
        $phone = trim((string) ($schedule['filter_phone'] ?? ''));
        if ($phone !== '') {
            $parts[] = 'Numara: ' . $phone;
        }
        $mail = trim((string) ($schedule['filter_mail_status'] ?? ''));
        if ($mail !== '') {
            $parts[] = 'Mail: ' . $mail;
        }
    }
    return $parts ? implode(' · ', $parts) : 'Tüm kayıtlar';
}

function report_mail_guess_period_key(array $filters): string
{
    $from = (string) ($filters['date_from'] ?? '');
    $to = (string) ($filters['date_to'] ?? '');
    foreach (report_period_options() as $key => [, $start, $end]) {
        if ($start->format('Y-m-d') === $from && $end->format('Y-m-d') === $to) {
            return $key;
        }
    }
    return 'yesterday';
}

function report_mail_normalize_recipients(string $value): array
{
    $parts = preg_split('/[\s,;]+/', mb_strtolower(trim($value), 'UTF-8')) ?: [];
    $emails = [];
    foreach ($parts as $part) {
        $email = trim((string) $part);
        if ($email === '') {
            continue;
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Geçersiz e-posta adresi: ' . $email);
        }
        $emails[$email] = $email;
        if (count($emails) > 30) {
            throw new RuntimeException('En fazla 30 e-posta alıcısı tanımlanabilir.');
        }
    }
    return array_values($emails);
}

function report_mail_pg_emails(array $emails): string
{
    if (!$emails) {
        return 'ARRAY[]::TEXT[]';
    }
    return 'ARRAY[' . implode(',', array_map('pbx_sql_literal', $emails)) . ']::TEXT[]';
}

function report_mail_period_filters(array $schedule): array
{
    $period = (string) ($schedule['report_period'] ?? 'yesterday');
    if ($period === 'custom') {
        $from = (string) ($schedule['report_date_from'] ?? '');
        $to = (string) ($schedule['report_date_to'] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            throw new RuntimeException('Sabit tarih aralığı geçersiz.');
        }
        return [
            'date_from' => $from,
            'date_to' => $to,
            'label' => $from . ' - ' . $to,
        ];
    }
    $options = report_period_options();
    if (!isset($options[$period])) {
        $period = 'yesterday';
    }
    [$label, $fromDate, $toDate] = $options[$period];
    return [
        'date_from' => $fromDate->format('Y-m-d'),
        'date_to' => $toDate->format('Y-m-d'),
        'label' => $label,
    ];
}

function report_mail_format_recipients(mixed $value): string
{
    if (is_array($value)) {
        return implode("\n", array_map('strval', $value));
    }
    $text = trim((string) $value);
    if (str_starts_with($text, '{') && str_ends_with($text, '}')) {
        $text = substr($text, 1, -1);
        if ($text === '') {
            return '';
        }
        return preg_replace('/,+/', "\n", $text) ?? $text;
    }
    return $text;
}

function report_mail_schedules(string $deptId, int $limit = 100): array
{
    return callcenter_rows(
        'SELECT schedule_id,dept_id,schedule_name,report_type,report_period,'
        . 'report_date_from::text AS report_date_from,report_date_to::text AS report_date_to,'
        . 'export_format,recipient_emails,'
        . "array_to_string(recipient_emails, E'\\n') AS recipient_emails_text,"
        . 'schedule_enabled,schedule_frequency,'
        . "to_char(schedule_time,'HH24:MI') AS schedule_time,schedule_weekday,schedule_day,schedule_month,"
        . 'filter_src,filter_dst,filter_internal,filter_disposition,filter_uniqueid,'
        . 'filter_queue_id,filter_phone,filter_mail_status,'
        . 'schedule_once_at,schedule_next_run,schedule_last_run,created_at,updated_at,'
        . 'last_run.status AS last_run_status,'
        . 'last_run.sent_at AS last_delivery_at,'
        . 'last_run.delivery_status AS last_delivery_status,'
        . 'last_run.recipient_email AS last_delivery_recipient '
        . 'FROM report_mail_schedules '
        . 'LEFT JOIN LATERAL ('
        . 'SELECT r.status,d.sent_at,d.status AS delivery_status,d.recipient_email '
        . 'FROM report_mail_runs r '
        . 'JOIN report_mail_deliveries d ON d.run_id=r.run_id '
        . 'WHERE r.schedule_id=report_mail_schedules.schedule_id '
        . 'ORDER BY r.run_id DESC,d.delivery_id DESC LIMIT 1'
        . ') last_run ON true '
        . 'WHERE dept_id=:dept '
        . 'ORDER BY schedule_enabled DESC,schedule_name,schedule_id LIMIT ' . max(1, min(200, $limit)),
        ['dept' => $deptId]
    );
}

function report_mail_schedule(int $scheduleId, string $deptId): ?array
{
    $rows = callcenter_rows(
        'SELECT * FROM report_mail_schedules WHERE schedule_id=:id AND dept_id=:dept LIMIT 1',
        ['id' => $scheduleId, 'dept' => $deptId]
    );
    return $rows[0] ?? null;
}

function report_mail_schedule_for_edit(array $row): array
{
    $row['recipient_emails_text'] = report_mail_format_recipients($row['recipient_emails'] ?? '');
    unset($row['recipient_emails']);
    $row['schedule_enabled'] = backup_bool($row['schedule_enabled'] ?? false);
    foreach ([
        'schedule_id', 'schedule_weekday', 'schedule_day', 'schedule_month',
    ] as $intField) {
        if (array_key_exists($intField, $row)) {
            $row[$intField] = (int) $row[$intField];
        }
    }
    foreach ([
        'schedule_once_at', 'schedule_next_run', 'schedule_last_run', 'created_at', 'updated_at',
        'last_delivery_at',
    ] as $timeField) {
        if (!empty($row[$timeField])) {
            try {
                $row[$timeField] = (new DateTimeImmutable((string) $row[$timeField]))
                    ->setTimezone(new DateTimeZone('Europe/Istanbul'))->format(DATE_ATOM);
            } catch (Throwable) {
                $row[$timeField] = (string) $row[$timeField];
            }
        }
    }
    if (!empty($row['schedule_time'])) {
        $row['schedule_time'] = substr((string) $row['schedule_time'], 0, 5);
    }
    return $row;
}

function report_mail_schedules_ui_rows(string $deptId): array
{
    $rows = report_mail_schedules($deptId);
    return array_map('report_mail_schedule_for_edit', $rows);
}

function report_mail_touch_next_run(int $scheduleId, array $schedule): void
{
    $tz = new DateTimeZone('Europe/Istanbul');
    $now = new DateTimeImmutable('now', $tz);
    $timeStr = $now->format('H:i') . ':00';
    if (!backup_bool($schedule['schedule_enabled'] ?? false)) {
        callcenter_execute(
            'UPDATE report_mail_schedules SET schedule_last_run=now(),updated_at=now() WHERE schedule_id=:id',
            ['id' => $scheduleId]
        );
        return;
    }
    $frequency = (string) ($schedule['schedule_frequency'] ?? '');
    if ($frequency === 'once') {
        callcenter_execute(
            'UPDATE report_mail_schedules SET schedule_time=:time,schedule_last_run=now(),updated_at=now() '
            . 'WHERE schedule_id=:id',
            ['time' => $timeStr, 'id' => $scheduleId]
        );
        return;
    }
    $schedule['schedule_time'] = substr($timeStr, 0, 5);
    $next = report_mail_schedule_next_run($schedule, $now);
    callcenter_execute(
        'UPDATE report_mail_schedules SET schedule_time=:time,schedule_last_run=now(),schedule_next_run=:next,'
        . 'updated_at=now() WHERE schedule_id=:id',
        ['time' => $timeStr, 'next' => $next?->format(DATE_ATOM), 'id' => $scheduleId]
    );
}

function report_mail_run_deliveries(int $runId): array
{
    return callcenter_rows(
        'SELECT recipient_email,status,error_message,sent_at FROM report_mail_deliveries '
        . 'WHERE run_id=:run ORDER BY delivery_id',
        ['run' => $runId]
    );
}

function report_mail_format_run_message(int $runId): string
{
    $run = callcenter_rows(
        'SELECT status,error_message FROM report_mail_runs WHERE run_id=:run LIMIT 1',
        ['run' => $runId]
    )[0] ?? [];
    $deliveries = report_mail_run_deliveries($runId);
    if (!$deliveries) {
        return (string) ($run['error_message'] ?? 'Gönderim kaydı oluşturulamadı.');
    }
    $lines = [];
    foreach ($deliveries as $row) {
        $email = (string) ($row['recipient_email'] ?? '');
        if (($row['status'] ?? '') === 'sent') {
            $lines[] = $email . ': gönderildi';
        } else {
            $err = trim((string) ($row['error_message'] ?? ''));
            $lines[] = $email . ': başarısız' . ($err !== '' ? ' (' . $err . ')' : '');
        }
    }
    $status = (string) ($run['status'] ?? '');
    $prefix = match ($status) {
        'sent' => 'Tüm alıcılara gönderildi.',
        'partial' => 'Bazı alıcılara gönderilemedi.',
        'failed' => 'E-posta gönderilemedi.',
        default => 'Gönderim tamamlandı.',
    };
    return $prefix . ' ' . implode(' · ', $lines);
}

function report_mail_delivery_log(string $deptId, int $limit = 80): array
{
    return callcenter_rows(
        'SELECT d.delivery_id,d.run_id,d.recipient_email,d.status,d.error_message,d.sent_at,'
        . 'r.schedule_id,r.report_period_label,r.report_date_from::text AS report_date_from,'
        . 'r.report_date_to::text AS report_date_to,r.export_format,r.status AS run_status,'
        . 's.schedule_name,r.started_at '
        . 'FROM report_mail_deliveries d '
        . 'JOIN report_mail_runs r ON r.run_id=d.run_id '
        . 'JOIN report_mail_schedules s ON s.schedule_id=r.schedule_id '
        . 'WHERE d.dept_id=:dept '
        . 'ORDER BY d.sent_at DESC NULLS LAST,d.delivery_id DESC '
        . 'LIMIT ' . max(1, min(300, $limit)),
        ['dept' => $deptId]
    );
}

function report_mail_schedule_next_run(array $schedule, ?DateTimeImmutable $after = null, bool $allowRecent = false): ?DateTimeImmutable
{
    $mapped = [
        'schedule_enabled' => $schedule['schedule_enabled'] ?? false,
        'schedule_frequency' => $schedule['schedule_frequency'] ?? 'daily',
        'schedule_time' => $schedule['schedule_time'] ?? '08:00',
        'schedule_weekday' => $schedule['schedule_weekday'] ?? 1,
        'schedule_day' => $schedule['schedule_day'] ?? 1,
        'schedule_month' => $schedule['schedule_month'] ?? 1,
        'schedule_once_at' => $schedule['schedule_once_at'] ?? null,
    ];
    return backup_schedule_next_run($mapped, $after, $allowRecent);
}

function report_mail_parse_schedule_post(array $post): array
{
    $period = (string) ($post['report_period'] ?? 'yesterday');
    if (!array_key_exists($period, report_mail_period_choices())) {
        throw new RuntimeException('Rapor dönemi geçersiz.');
    }
    $reportType = (string) ($post['report_type'] ?? 'trunk');
    if (!array_key_exists($reportType, report_mail_type_choices())) {
        throw new RuntimeException('Rapor türü geçersiz.');
    }
    $format = strtolower((string) ($post['export_format'] ?? 'excel'));
    if (!in_array($format, ['excel', 'pdf'], true)) {
        throw new RuntimeException('Dışa aktarma biçimi geçersiz.');
    }
    $emails = report_mail_normalize_recipients((string) ($post['recipient_emails'] ?? ''));
    if (!$emails) {
        throw new RuntimeException('En az bir e-posta alıcısı gerekli.');
    }
    $enabled = backup_bool($post['schedule_enabled'] ?? '');
    $frequency = (string) ($post['schedule_frequency'] ?? 'daily');
    $time = trim((string) ($post['schedule_time'] ?? '08:00'));
    $weekday = (int) ($post['schedule_weekday'] ?? 1);
    $day = (int) ($post['schedule_day'] ?? 1);
    $month = (int) ($post['schedule_month'] ?? 1);
    $date = trim((string) ($post['schedule_date'] ?? ''));
    if (!in_array($frequency, ['once', 'daily', 'weekly', 'monthly', 'yearly'], true)
        || preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $time) !== 1
        || $weekday < 1 || $weekday > 7
        || $day < 1 || $day > 31
        || $month < 1 || $month > 12) {
        throw new RuntimeException('Zamanlama ayarları geçersiz.');
    }
    $onceAt = null;
    if ($frequency === 'once' && ($enabled || $date !== '')) {
        $onceAt = DateTimeImmutable::createFromFormat(
            'Y-m-d H:i',
            $date . ' ' . $time,
            new DateTimeZone('Europe/Istanbul')
        );
        if (!$onceAt || $onceAt->format('Y-m-d') !== $date) {
            throw new RuntimeException('Tek seferlik gönderim tarihi geçersiz.');
        }
    }
    $customFrom = null;
    $customTo = null;
    if ($period === 'custom') {
        $customFrom = trim((string) ($post['report_date_from'] ?? ''));
        $customTo = trim((string) ($post['report_date_to'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $customFrom)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $customTo)
            || $customFrom > $customTo) {
            throw new RuntimeException('Sabit tarih aralığı geçersiz.');
        }
    }
    $name = trim((string) ($post['schedule_name'] ?? ''));
    if ($name === '' || mb_strlen($name) > 120) {
        throw new RuntimeException('Görev adı gerekli (en fazla 120 karakter).');
    }
    $values = array_merge([
        'schedule_name' => $name,
        'report_type' => $reportType,
        'report_period' => $period,
        'report_date_from' => $customFrom,
        'report_date_to' => $customTo,
        'export_format' => $format,
        'recipient_emails' => $emails,
        'schedule_enabled' => $enabled,
        'schedule_frequency' => $frequency,
        'schedule_time' => $time,
        'schedule_weekday' => $weekday,
        'schedule_day' => $day,
        'schedule_month' => $month,
        'schedule_once_at' => $onceAt?->format(DATE_ATOM),
    ], report_mail_parse_filter_post($post, $reportType));
    $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul'));
    $next = null;
    if ($enabled) {
        $next = report_mail_schedule_next_run($values, $now, true);
        if ($next === null) {
            if ($frequency === 'once' && $onceAt !== null && $onceAt <= $now) {
                $next = null;
            } else {
                $message = $frequency === 'once'
                    ? 'Tek seferlik gönderim için gelecekte bir tarih ve saat seçin.'
                    : 'Zamanlama için gelecekte bir çalışma zamanı hesaplanamadı.';
                throw new RuntimeException($message);
            }
        }
    }
    $values['schedule_next_run'] = $next?->format(DATE_ATOM);
    return $values;
}

function report_mail_save_schedule(string $deptId, array $values, int $scheduleId = 0, string $actor = ''): int
{
    if (!callcenter_dept_exists($deptId)) {
        throw new RuntimeException('Firma bulunamadı.');
    }
    $actor = $actor !== '' ? $actor : store_actor();
    $emailSql = report_mail_pg_emails($values['recipient_emails']);
    $enabledSql = !empty($values['schedule_enabled']) ? 'TRUE' : 'FALSE';
    $customFromSql = $values['report_date_from'] !== null
        ? pbx_sql_literal((string) $values['report_date_from']) . '::date' : 'NULL';
    $customToSql = $values['report_date_to'] !== null
        ? pbx_sql_literal((string) $values['report_date_to']) . '::date' : 'NULL';
    $onceSql = $values['schedule_once_at'] !== null
        ? pbx_sql_literal((string) $values['schedule_once_at']) . '::timestamptz' : 'NULL';
    $nextSql = $values['schedule_next_run'] !== null
        ? pbx_sql_literal((string) $values['schedule_next_run']) . '::timestamptz' : 'NULL';
    if ($scheduleId > 0) {
        $existing = report_mail_schedule($scheduleId, $deptId);
        if (!$existing) {
            throw new RuntimeException('Görev bulunamadı.');
        }
        callcenter_execute(
            'UPDATE report_mail_schedules SET schedule_name=:name,report_type=:type,report_period=:period,'
            . 'report_date_from=' . $customFromSql . ',report_date_to=' . $customToSql . ',export_format=:format,'
            . 'recipient_emails=' . $emailSql . ',schedule_enabled=' . $enabledSql . ',schedule_frequency=:frequency,'
            . 'schedule_time=:time::time,schedule_weekday=:weekday,schedule_day=:day,schedule_month=:month,'
            . 'filter_src=:filter_src,filter_dst=:filter_dst,filter_internal=:filter_internal,'
            . 'filter_disposition=:filter_disposition,filter_uniqueid=:filter_uniqueid,'
            . 'filter_queue_id=:filter_queue_id,filter_phone=:filter_phone,filter_mail_status=:filter_mail_status,'
            . 'schedule_once_at=' . $onceSql . ',schedule_next_run=' . $nextSql . ',updated_at=now(),'
            . 'updated_by=:actor WHERE schedule_id=:id AND dept_id=:dept',
            [
                'name' => $values['schedule_name'],
                'type' => $values['report_type'],
                'period' => $values['report_period'],
                'format' => $values['export_format'],
                'frequency' => $values['schedule_frequency'],
                'time' => $values['schedule_time'],
                'weekday' => (int) $values['schedule_weekday'],
                'day' => (int) $values['schedule_day'],
                'month' => (int) $values['schedule_month'],
                'filter_src' => $values['filter_src'],
                'filter_dst' => $values['filter_dst'],
                'filter_internal' => $values['filter_internal'],
                'filter_disposition' => $values['filter_disposition'],
                'filter_uniqueid' => $values['filter_uniqueid'],
                'filter_queue_id' => $values['filter_queue_id'],
                'filter_phone' => $values['filter_phone'],
                'filter_mail_status' => $values['filter_mail_status'],
                'actor' => $actor,
                'id' => $scheduleId,
                'dept' => $deptId,
            ]
        );
        return $scheduleId;
    }
    $row = callcenter_rows(
        'INSERT INTO report_mail_schedules '
        . '(dept_id,schedule_name,report_type,report_period,report_date_from,report_date_to,export_format,'
        . 'recipient_emails,schedule_enabled,schedule_frequency,schedule_time,schedule_weekday,schedule_day,'
        . 'filter_src,filter_dst,filter_internal,filter_disposition,filter_uniqueid,'
        . 'filter_queue_id,filter_phone,filter_mail_status,'
        . 'schedule_month,schedule_once_at,schedule_next_run,created_by,updated_by) VALUES ('
        . ':dept,:name,:type,:period,' . $customFromSql . ',' . $customToSql . ',:format,'
        . $emailSql . ',' . $enabledSql . ',:frequency,:time::time,:weekday,:day,'
        . ':filter_src,:filter_dst,:filter_internal,:filter_disposition,:filter_uniqueid,'
        . ':filter_queue_id,:filter_phone,:filter_mail_status,'
        . ':month,' . $onceSql . ',' . $nextSql . ',:actor,:actor) RETURNING schedule_id',
        [
            'dept' => $deptId,
            'name' => $values['schedule_name'],
            'type' => $values['report_type'],
            'period' => $values['report_period'],
            'format' => $values['export_format'],
            'frequency' => $values['schedule_frequency'],
            'time' => $values['schedule_time'],
            'weekday' => (int) $values['schedule_weekday'],
            'day' => (int) $values['schedule_day'],
            'filter_src' => $values['filter_src'],
            'filter_dst' => $values['filter_dst'],
            'filter_internal' => $values['filter_internal'],
            'filter_disposition' => $values['filter_disposition'],
            'filter_uniqueid' => $values['filter_uniqueid'],
            'filter_queue_id' => $values['filter_queue_id'],
            'filter_phone' => $values['filter_phone'],
            'filter_mail_status' => $values['filter_mail_status'],
            'month' => (int) $values['schedule_month'],
            'actor' => $actor,
        ]
    )[0] ?? [];
    return (int) ($row['schedule_id'] ?? 0);
}

function report_mail_delete_schedule(int $scheduleId, string $deptId): void
{
    callcenter_execute(
        'DELETE FROM report_mail_schedules WHERE schedule_id=:id AND dept_id=:dept',
        ['id' => $scheduleId, 'dept' => $deptId]
    );
}

function report_mail_resolve_filters(array $schedule, array $period): array
{
    $reportType = (string) ($schedule['report_type'] ?? 'trunk');
    if ($reportType === 'cdr') {
        return cdr_report_filters_from_schedule($schedule, $period);
    }
    if ($reportType === 'queue_missed') {
        return queue_missed_report_filters_from_schedule($schedule, $period);
    }
    return [
        'date_from' => $period['date_from'],
        'date_to' => $period['date_to'],
    ];
}

function report_mail_build_document(string $reportType, string $deptId, array $filters, string $format): array
{
    $stamp = date('Ymd-His');
    if ($reportType === 'trunk') {
        $report = pbx_trunk_report($deptId, $filters);
        if ($format === 'pdf') {
            return [
                'filename' => 'trunk-raporu-' . $stamp . '.pdf',
                'mime' => 'application/pdf',
                'content' => trunk_report_build_pdf($report, $filters),
            ];
        }
        return [
            'filename' => 'trunk-raporu-' . $stamp . '.csv',
            'mime' => 'text/csv; charset=UTF-8',
            'content' => trunk_report_build_csv($report, $filters),
        ];
    }
    if ($reportType === 'cdr') {
        $result = cdr_report_fetch($deptId, $filters);
        $rows = $result['rows'];
        if ($format === 'pdf') {
            return [
                'filename' => 'cagri-listesi-' . $stamp . '.pdf',
                'mime' => 'application/pdf',
                'content' => cdr_report_build_pdf($rows, $filters, $deptId, (int) $result['total']),
            ];
        }
        return [
            'filename' => 'cagri-listesi-' . $stamp . '.csv',
            'mime' => 'text/csv; charset=UTF-8',
            'content' => cdr_report_build_csv($rows, $deptId),
        ];
    }
    if ($reportType === 'queue_missed') {
        $result = queue_missed_report_rows($deptId, $filters);
        $rows = $result['rows'];
        $analytics = queue_missed_report_analytics($deptId, $filters, $rows);
        if ($format === 'pdf') {
            return [
                'filename' => 'kuyruk-kacan-' . $stamp . '.pdf',
                'mime' => 'application/pdf',
                'content' => queue_missed_report_build_pdf(
                    $rows,
                    $filters,
                    (int) $result['total'],
                    $analytics
                ),
            ];
        }
        return [
            'filename' => 'kuyruk-kacan-' . $stamp . '.csv',
            'mime' => 'text/csv; charset=UTF-8',
            'content' => queue_missed_report_build_csv($rows, $analytics),
        ];
    }
    throw new RuntimeException('Desteklenmeyen rapor türü: ' . $reportType);
}

function report_mail_execute(array $schedule, bool $manual = false): int
{
    $scheduleId = (int) ($schedule['schedule_id'] ?? 0);
    $deptId = (string) ($schedule['dept_id'] ?? '');
    if ($scheduleId <= 0 || $deptId === '') {
        throw new RuntimeException('Geçersiz zamanlama kaydı.');
    }
    $period = report_mail_period_filters($schedule);
    $filters = report_mail_resolve_filters($schedule, $period);
    $filterSummary = report_mail_filter_summary($schedule);
    $format = (string) ($schedule['export_format'] ?? 'excel');
    $reportType = (string) ($schedule['report_type'] ?? 'trunk');
    $run = callcenter_rows(
        'INSERT INTO report_mail_runs '
        . '(schedule_id,dept_id,status,report_period_label,report_date_from,report_date_to,export_format) '
        . 'VALUES (:schedule,:dept,\'running\',:label,:from,:to,:format) RETURNING run_id',
        [
            'schedule' => $scheduleId,
            'dept' => $deptId,
            'label' => $period['label'],
            'from' => $period['date_from'],
            'to' => $period['date_to'],
            'format' => $format,
        ]
    )[0] ?? [];
    $runId = (int) ($run['run_id'] ?? 0);
    if ($runId <= 0) {
        throw new RuntimeException('Gönderim kaydı oluşturulamadı.');
    }
    $smtp = callcenter_rows(
        'SELECT * FROM callcenter_alarm_smtp_settings WHERE dept_id=:dept AND enabled LIMIT 1',
        ['dept' => $deptId]
    )[0] ?? null;
    if (!$smtp) {
        $error = 'SMTP ayarları tanımlı değil. Sistem → E-posta sekmesinden SMTP\'yi etkinleştirin.';
        callcenter_execute(
            'UPDATE report_mail_runs SET status=\'failed\',error_message=:error,completed_at=now() WHERE run_id=:run',
            ['error' => $error, 'run' => $runId]
        );
        if (!$manual) {
            report_mail_advance_schedule($scheduleId, $schedule);
        }
        throw new RuntimeException($error);
    }
    $smtp = report_mail_apply_sender($smtp);
    $rawRecipients = $schedule['recipient_emails'] ?? [];
    if (is_array($rawRecipients)) {
        $recipients = array_values(array_filter(
            array_map('strval', $rawRecipients),
            static fn(string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false
        ));
    } else {
        try {
            $recipients = report_mail_normalize_recipients(report_mail_format_recipients($rawRecipients));
        } catch (RuntimeException) {
            $recipients = [];
        }
    }
    if (!$recipients) {
        $error = 'Alıcı e-posta listesi boş.';
        callcenter_execute(
            'UPDATE report_mail_runs SET status=\'failed\',error_message=:error,completed_at=now() WHERE run_id=:run',
            ['error' => $error, 'run' => $runId]
        );
        throw new RuntimeException($error);
    }
    try {
        $document = report_mail_build_document($reportType, $deptId, $filters, $format);
    } catch (Throwable $exception) {
        $error = mb_substr($exception->getMessage(), 0, 1000);
        callcenter_execute(
            'UPDATE report_mail_runs SET status=\'failed\',error_message=:error,completed_at=now() WHERE run_id=:run',
            ['error' => $error, 'run' => $runId]
        );
        if (!$manual) {
            report_mail_advance_schedule($scheduleId, $schedule);
        }
        throw $exception;
    }
    $typeLabel = report_mail_type_choices()[$reportType] ?? $reportType;
    $subject = '[Astera] ' . (string) ($schedule['schedule_name'] ?? $typeLabel)
        . ' · ' . $period['label'];
    $html = '<h2>Planlı rapor gönderimi</h2>'
        . '<p><strong>Görev:</strong> ' . e((string) ($schedule['schedule_name'] ?? '')) . '</p>'
        . '<p><strong>Rapor:</strong> ' . e($typeLabel) . '</p>'
        . '<p><strong>Dönem:</strong> ' . e($period['label']) . ' ('
        . e($period['date_from']) . ' – ' . e($period['date_to']) . ')</p>'
        . '<p><strong>Koşullar:</strong> ' . e($filterSummary) . '</p>'
        . '<p><strong>Biçim:</strong> ' . e(strtoupper($format)) . '</p>'
        . '<p>Rapor ekte gönderilmiştir.</p>';
    $sentCount = 0;
    foreach ($recipients as $recipient) {
        $status = 'failed';
        $error = '';
        try {
            astera_alarm_send_email($smtp, [$recipient], $subject, $html, [[
                'filename' => $document['filename'],
                'mime' => $document['mime'],
                'content' => $document['content'],
            ]]);
            $status = 'sent';
            $sentCount++;
        } catch (Throwable $exception) {
            $error = mb_substr($exception->getMessage(), 0, 1000);
        }
        callcenter_execute(
            'INSERT INTO report_mail_deliveries '
            . '(run_id,dept_id,recipient_email,status,error_message,sent_at) '
            . 'VALUES (:run,:dept,:email,:status,:error,CASE WHEN :status = \'sent\' THEN now() ELSE NULL END)',
            [
                'run' => $runId,
                'dept' => $deptId,
                'email' => $recipient,
                'status' => $status,
                'error' => $error,
            ]
        );
    }
    $runStatus = match (true) {
        $sentCount === count($recipients) => 'sent',
        $sentCount > 0 => 'partial',
        default => 'failed',
    };
    $runError = $runStatus === 'sent' ? '' : 'Bazı alıcılara e-posta gönderilemedi.';
    callcenter_execute(
        'UPDATE report_mail_runs SET status=:status,error_message=:error,completed_at=now() WHERE run_id=:run',
        ['status' => $runStatus, 'error' => $runError, 'run' => $runId]
    );
    if (!$manual) {
        report_mail_advance_schedule($scheduleId, $schedule);
    }
    return $runId;
}

function report_mail_advance_schedule(int $scheduleId, array $schedule): void
{
    if (!backup_bool($schedule['schedule_enabled'] ?? false)) {
        return;
    }
    $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul'));
    if ((string) ($schedule['schedule_frequency'] ?? '') === 'once') {
        callcenter_execute(
            'UPDATE report_mail_schedules SET schedule_enabled=FALSE,schedule_last_run=now(),'
            . 'schedule_next_run=NULL,updated_at=now() WHERE schedule_id=:id',
            ['id' => $scheduleId]
        );
        return;
    }
    $next = report_mail_schedule_next_run($schedule, $now);
    callcenter_execute(
        'UPDATE report_mail_schedules SET schedule_last_run=now(),schedule_next_run=:next,updated_at=now() '
        . 'WHERE schedule_id=:id',
        ['next' => $next?->format(DATE_ATOM), 'id' => $scheduleId]
    );
}

function report_mail_process_due(): int
{
    $pdo = callcenter_pdo();
    if (!$pdo) {
        return 0;
    }
    $processed = 0;
    $pdo->beginTransaction();
    try {
        $dueRows = callcenter_rows(
            'SELECT * FROM report_mail_schedules WHERE schedule_enabled '
            . 'AND schedule_next_run IS NOT NULL AND schedule_next_run <= now() '
            . 'ORDER BY schedule_next_run,schedule_id FOR UPDATE SKIP LOCKED LIMIT 5'
        );
        $schedules = [];
        $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Istanbul'));
        foreach ($dueRows as $row) {
            $scheduleId = (int) ($row['schedule_id'] ?? 0);
            if ((string) ($row['schedule_frequency'] ?? '') === 'once') {
                callcenter_execute(
                    'UPDATE report_mail_schedules SET schedule_last_run=now(),schedule_enabled=FALSE,'
                    . 'schedule_next_run=NULL,updated_at=now() WHERE schedule_id=:id',
                    ['id' => $scheduleId]
                );
            } else {
                $next = report_mail_schedule_next_run($row, $now);
                callcenter_execute(
                    'UPDATE report_mail_schedules SET schedule_last_run=now(),schedule_next_run=:next,'
                    . 'updated_at=now() WHERE schedule_id=:id',
                    ['next' => $next?->format(DATE_ATOM), 'id' => $scheduleId]
                );
            }
            $schedules[] = $row;
        }
        $pdo->commit();
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $exception;
    }
    foreach ($schedules as $schedule) {
        try {
            report_mail_execute($schedule, true);
            $processed++;
        } catch (Throwable $exception) {
            error_log('Rapor e-posta görevi başarısız ['
                . (int) ($schedule['schedule_id'] ?? 0) . ']: ' . $exception->getMessage());
        }
    }
    return $processed;
}