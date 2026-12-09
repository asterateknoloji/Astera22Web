#!/usr/bin/env php
<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/report_mail.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$processed = report_mail_process_due();
if ($processed > 0) {
    fwrite(STDOUT, "Rapor e-posta görevi işlendi: {$processed}\n");
}