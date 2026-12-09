<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/bootstrap.php';
require_login();

$pages = ['dashboard', 'departments', 'users', 'crm', 'extensions', 'webrtc', 'bulk', 'features', 'provisioning', 'trunks', 'pri', 'outbound', 'inbound', 'queues', 'ringgroups', 'ivr', 'visual_ivr', 'visual_ivr_designer', 'time', 'announcements', 'conferences', 'parking', 'flow', 'disa', 'paging', 'speed', 'custom', 'contexts', 'urltriggers', 'sounds', 'blacklist', 'recordings', 'reports', 'report_schedules', 'cdr', 'queue_log', 'queue_missed_calls', 'logs', 'security', 'fail2ban', 'ssl', 'network', 'ntp', 'ami', 'license', 'license_manager', 'system', 'alarmlar', 'integrations', 'backup'];
$page = current_page();
$permissionPage = $page === 'visual_ivr_designer' ? 'visual_ivr' : $page;
if (!in_array($page, $pages, true) || !can_page($permissionPage)) {
    $page = 'dashboard';
    foreach ($pages as $candidate) {
        $candidatePermission = $candidate === 'visual_ivr_designer' ? 'visual_ivr' : $candidate;
        if (can_page($candidatePermission)) {
            $page = $candidate;
            break;
        }
    }
}

$pageFile = __DIR__ . '/pages/' . $page . '.php';
$webphoneMode = $page === 'webrtc';
$webphoneAdminMode = $page === 'webrtc';
include __DIR__ . '/includes/header.php';
include $pageFile;
include __DIR__ . '/includes/footer.php';
