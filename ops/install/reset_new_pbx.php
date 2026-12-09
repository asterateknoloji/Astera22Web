<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/includes/bootstrap.php';

$customerName = trim((string) getenv('ASTERA_INSTALL_CUSTOMER_NAME'));
if ($customerName === '' || mb_strlen($customerName) > 120) {
    throw new InvalidArgumentException('Kurulum musteri adi gecersiz');
}

$clearStores = [
    'extensions',
    'trunks',
    'pri_spans',
    'outbound',
    'inbound',
    'queues',
    'ringgroups',
    'ivrs',
    'timeconditions',
    'conferences',
    'blacklist',
    'parking',
    'flows',
    'disas',
    'pagings',
    'speeddials',
    'customs',
    'url_triggers',
    'pending_changes',
];
foreach ($clearStores as $store) {
    store_write($store, []);
}

$departments = store_read('departments');
$customerDepartmentFound = false;
foreach ($departments as &$department) {
    if (!$customerDepartmentFound && (string) ($department['id'] ?? '') !== 'genel') {
        $department['name'] = $customerName;
        $customerDepartmentFound = true;
    }
}
unset($department);
if ($customerDepartmentFound) {
    store_write('departments', $departments);
}

foreach (['crm_customers', 'crm_call_notes', 'crm_demo_events'] as $legacyCache) {
    store_local_write($legacyCache, []);
}

$generated = generate_all_configs();
if ($generated === []) {
    throw new RuntimeException('Bos PBX yapilandirmasi uretilemedi');
}

echo json_encode([
    'ok' => true,
    'customer_department_updated' => $customerDepartmentFound,
    'generated_count' => count($generated),
    'preserved' => [
        'departments' => count(store_read('departments')),
        'announcements' => count(store_read('announcements')),
        'sounds' => count(store_read('sounds')),
        'media' => count(store_read('media')),
    ],
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
