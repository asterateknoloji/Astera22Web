<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/includes/bootstrap.php';
require_once dirname(__DIR__, 2) . '/includes/gigaset_phonebook.php';

$_GET['model'] = 'maxwell';
$_GET['external'] = '1';
gigaset_phonebook_serve();
