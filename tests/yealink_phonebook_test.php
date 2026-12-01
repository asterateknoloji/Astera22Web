<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/yealink_phonebook.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$assert(yealink_phonebook_ipv4_in_cidr('192.168.181.74', '192.168.181.0/24'), 'CIDR match failed');
$assert(!yealink_phonebook_ipv4_in_cidr('10.0.0.5', '192.168.181.0/24'), 'CIDR must reject foreign IP');

$xml = yealink_phonebook_xml(null);
$assert(str_contains($xml, '<YealinkIPPhoneDirectory>'), 'XML root missing');
$assert(str_contains($xml, '</YealinkIPPhoneDirectory>'), 'XML root not closed');
$assert(str_contains($xml, '<DirectoryEntry>'), 'No directory entries');
$assert(preg_match('/<Name>.*<\/Name>\s*<Telephone>\d+<\/Telephone>/', $xml) === 1, 'Entry shape invalid');

$escaped = yealink_phonebook_xml_text('Ahmet & Yılmaz <test>');
$assert($escaped === 'Ahmet &amp; Yılmaz &lt;test&gt;', 'XML escape failed');

echo "yealink phonebook tests passed\n";