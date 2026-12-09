<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$api = file_get_contents($root . '/Agent/desktop_api.php');
$migration = file_get_contents($root . '/migrations/083_agent_desktop_tokens.sql');
$installer = file_get_contents($root . '/install_new_pbx.sh');

if (!is_string($api)
    || !str_contains($api, "hash('sha256', \$token)")
    || !str_contains($api, "random_bytes(32)")
    || !str_contains($api, "callcenter_agent_authenticate")
    || !str_contains($api, "desktop_agent_extension_payload")) {
    throw new RuntimeException('Desktop Agent API authentication contract is incomplete');
}
if (!is_string($migration)
    || !str_contains($migration, 'callcenter_agent_desktop_tokens')
    || !str_contains($migration, 'dept_id VARCHAR(64) NOT NULL')
    || !str_contains($migration, 'callcenter_agent_desktop_tokens_dept_agent_idx')) {
    throw new RuntimeException('Desktop Agent token migration is not tenant scoped');
}
if (!is_string($installer)
    || !str_contains($installer, '083_agent_desktop_tokens.sql')) {
    throw new RuntimeException('Installer does not include Desktop Agent migration');
}

echo "Desktop Agent API tests: OK\n";
