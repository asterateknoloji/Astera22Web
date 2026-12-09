<?php
declare(strict_types=1);

require_once __DIR__ . '/yealink_phonebook.php';
require_once __DIR__ . '/crm_repository.php';

/**
 * @return list<array{name:string,number:string,type:string,dept:string}>
 */
function gigaset_phonebook_entries(?string $deptId = null, bool $includeExternal = true): array
{
    $entries = [];
    foreach (yealink_phonebook_entries($deptId) as $entry) {
        $entries[] = [
            'name' => (string) $entry['name'],
            'number' => (string) $entry['telephone'],
            'type' => 'internal',
            'dept' => (string) $entry['sort_dept'],
        ];
    }

    if (!$includeExternal) {
        return $entries;
    }

    $where = $deptId !== null && $deptId !== ''
        ? ' WHERE c.dept_id = ' . pbx_sql_literal($deptId)
        : '';
    $customers = crm_db_json_rows(
        'SELECT c.dept_id AS dept, c.company, c.contact, '
        . 'p.phone_type, p.display_value, p.normalized_value '
        . 'FROM crm_customer_phones p '
        . 'JOIN crm_customers c ON c.id=p.customer_id AND c.dept_id=p.dept_id'
        . $where
        . ' ORDER BY c.dept_id,c.company,c.id,p.phone_type,p.id LIMIT 10000'
    );
    foreach ($customers as $customer) {
        $number = trim((string) (
            $customer['display_value'] ?? $customer['normalized_value'] ?? ''
        ));
        if ($number === '') {
            continue;
        }
        $name = trim((string) ($customer['company'] ?? ''));
        $contact = trim((string) ($customer['contact'] ?? ''));
        if ($name === '') {
            $name = $contact !== '' ? $contact : $number;
        } elseif ($contact !== '' && mb_strtolower($contact, 'UTF-8') !== mb_strtolower($name, 'UTF-8')) {
            $name .= ' · ' . $contact;
        }
        $rowDept = (string) ($customer['dept'] ?? '');
        $entries[] = [
            'name' => $name,
            'number' => $number,
            'type' => 'external',
            'dept' => $rowDept !== '' ? dept_code_of($rowDept) : '',
        ];
    }

    usort($entries, static fn(array $left, array $right): int =>
        [
            $left['dept'],
            mb_strtolower($left['name'], 'UTF-8'),
            preg_replace('/\D+/', '', $left['number']) ?? '',
        ] <=> [
            $right['dept'],
            mb_strtolower($right['name'], 'UTF-8'),
            preg_replace('/\D+/', '', $right['number']) ?? '',
        ]
    );
    return $entries;
}

function gigaset_phonebook_matches(string $value, string $pattern): bool
{
    $pattern = trim($pattern);
    if ($pattern === '' || $pattern === '*') {
        return true;
    }
    $quoted = preg_quote($pattern, '/');
    $regex = '/^' . str_replace('\*', '.*', $quoted) . '$/iu';
    return preg_match($regex, $value) === 1;
}

/**
 * @param list<array{name:string,number:string,type:string,dept:string}> $entries
 * @return list<array{name:string,number:string,type:string,dept:string}>
 */
function gigaset_phonebook_filter(array $entries, array $query): array
{
    $namePattern = trim((string) ($query['ln'] ?? $query['fn'] ?? '*'));
    $numberPattern = trim((string) ($query['hm'] ?? $query['sip'] ?? '*'));
    return array_values(array_filter(
        $entries,
        static fn(array $entry): bool =>
            gigaset_phonebook_matches((string) $entry['name'], $namePattern)
            && gigaset_phonebook_matches((string) $entry['number'], $numberPattern)
    ));
}

function gigaset_phonebook_search_xml(
    ?string $deptId,
    array $query,
    bool $includeExternal = true
): string
{
    return gigaset_phonebook_search_xml_from_entries(
        gigaset_phonebook_entries($deptId, $includeExternal),
        $query
    );
}

function gigaset_phonebook_search_xml_from_entries(array $sourceEntries, array $query): string
{
    $entries = gigaset_phonebook_filter($sourceEntries, $query);
    $total = count($entries);
    $count = max(1, min(500, (int) ($query['count'] ?? 50)));
    $first = max(1, (int) ($query['first'] ?? 1));
    if (!empty($query['last'])) {
        $first = max(1, (int) $query['last'] - $count + 1);
    }
    $page = array_slice($entries, $first - 1, $count);
    $last = $page ? $first + count($page) - 1 : 0;
    if (!$page) {
        $first = 0;
    }

    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
        . '<list response="get list" type="pb" total="' . $total
        . '" first="' . $first . '" last="' . $last . '" reqid="astera">' . "\n";
    foreach ($page as $entry) {
        $xml .= "  <entry>\n"
            . '    <ln>' . yealink_phonebook_xml_text((string) $entry['name']) . "</ln>\n";
        $numberTag = (string) $entry['type'] === 'internal' ? 'sip' : 'mb';
        $xml .= '    <' . $numberTag . '>'
            . yealink_phonebook_xml_text((string) $entry['number'])
            . '</' . $numberTag . ">\n  </entry>\n";
    }
    return $xml . "</list>\n";
}

function gigaset_phonebook_maxwell_xml(?string $deptId): string
{
    return gigaset_phonebook_maxwell_xml_from_entries(
        gigaset_phonebook_entries($deptId)
    );
}

function gigaset_phonebook_maxwell_xml_from_entries(array $entries): string
{
    $total = count($entries);
    $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
        . '<list response="get_list" sc="ln" type="pb" total="' . $total
        . '" first="' . ($total > 0 ? 1 : 0) . '" last="' . $total . "\">\n"
        . "  <entry_list>\n";
    foreach ($entries as $index => $entry) {
        $xml .= '    <entry id="' . ($index + 1) . '" sc="ln" Type="pb">' . "\n"
            . '      <fn>' . yealink_phonebook_xml_text((string) $entry['name']) . "</fn>\n"
            . '      <mb>' . yealink_phonebook_xml_text((string) $entry['number']) . "</mb>\n"
            . "    </entry>\n";
    }
    return $xml . "  </entry_list>\n</list>\n";
}

function gigaset_phonebook_serve(): void
{
    if (!yealink_phonebook_client_allowed()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Forbidden';
        return;
    }
    $scope = yealink_phonebook_sanitize_id((string) ($_GET['dept'] ?? ''));
    $deptId = yealink_phonebook_resolve_scope($scope);
    if ($scope !== '' && $deptId === null) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Department not found';
        return;
    }
    $model = strtolower(yealink_phonebook_sanitize_id((string) ($_GET['model'] ?? 'n870')));
    if (!in_array($model, ['n720', 'n870', 'maxwell'], true)) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Model not found';
        return;
    }
    header('Content-Type: application/xml; charset=UTF-8');
    header('Cache-Control: private, max-age=30');
    $includeExternal = !isset($_GET['external'])
        || filter_var($_GET['external'], FILTER_VALIDATE_BOOL);
    echo $model === 'maxwell'
        ? gigaset_phonebook_maxwell_xml($deptId)
        : gigaset_phonebook_search_xml($deptId, $_GET, $includeExternal);
}
