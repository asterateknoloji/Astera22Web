<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/gigaset_phonebook.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$sample = [
    ['name' => 'Ahmet Yılmaz', 'number' => '117', 'type' => 'internal', 'dept' => '120'],
    ['name' => 'Örnek Firma', 'number' => '05321112233', 'type' => 'external', 'dept' => '120'],
];
$filtered = gigaset_phonebook_filter($sample, ['ln' => 'Ahmet*', 'hm' => '*']);
$assert(count($filtered) === 1 && $filtered[0]['number'] === '117', 'Name search failed');
$filtered = gigaset_phonebook_filter($sample, ['ln' => '*', 'hm' => '0532*']);
$assert(count($filtered) === 1 && $filtered[0]['type'] === 'external', 'Reverse number search failed');

$searchXml = gigaset_phonebook_search_xml_from_entries($sample, ['first' => 1, 'count' => 10]);
$assert(str_contains($searchXml, '<list response="get list"'), 'N720/N870 XML root missing');
$assert(str_contains($searchXml, '<sip>'), 'Internal SIP number missing');

$maxwellXml = gigaset_phonebook_maxwell_xml_from_entries($sample);
$assert(str_contains($maxwellXml, '<entry_list>'), 'Maxwell entry list missing');
$assert(str_contains($maxwellXml, '<mb>'), 'Maxwell number missing');

echo "gigaset phonebook tests passed\n";
