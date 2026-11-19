<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/extension_privacy.php';

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$defaults = extension_identity_privacy([
    'technology' => 'pjsip',
    'phone_modes' => ['softphone'],
]);
$assert(!$defaults['mask_incoming_number'], 'Incoming default must be false');
$assert(!$defaults['mask_outgoing_number'], 'Outgoing default must be false');
$assert($defaults['show_short_numbers'], 'Short-number display default must be true');

$private = [
    'technology' => 'pjsip',
    'phone_modes' => ['webrtc'],
    'mask_incoming_number' => true,
    'mask_outgoing_number' => false,
    'show_short_numbers' => true,
];
$redacted = extension_redact_identity($private, 'incoming', [
    'number' => '905551112233',
    'name' => 'Customer',
]);
$assert($redacted['number'] === '90555111****', 'Number was not masked');
$assert($redacted['name'] === 'Customer', 'Non-phone label was corrupted');
$assert(
    extension_redact_identity($private, 'outgoing', ['number' => '123'])['number'] === '123',
    'Independent outgoing setting was ignored'
);

$deskPhone = $private;
$deskPhone['phone_modes'] = ['desk_phone'];
$assert(
    extension_redact_identity($deskPhone, 'incoming', ['number' => '123'])['number'] === '123',
    'Desk phone must remain unaffected'
);
$assert(extension_mask_phone_number('+90 (532) 123-45-67') === '+90 (532) 123-**-**', 'Formatting changed');
$assert(extension_mask_phone_number('1001') === '1001', 'Four-digit number must remain visible by default');
$assert(extension_mask_phone_number('12345') === '12345', 'Five-digit number must remain visible by default');
$assert(extension_mask_phone_number('123456') === '123456', 'Six-digit number must remain visible by default');
$assert(extension_mask_phone_number('1234567') === '1234567', 'Seven-digit number must remain visible by default');
$assert(extension_mask_phone_number('05321234567') === '0532123****', 'Long number was masked incorrectly');
$assert(
    extension_mask_phone_number('12345', ['show_short_numbers' => false]) === '*****',
    'Disabled short-number display did not fully mask the value'
);
$assert(extension_mask_phone_number('Bilinmiyor') === 'Bilinmiyor', 'Unknown label was corrupted');
$assert(extension_mask_phone_number('Agent 1001') === 'Agent 1001', 'Named label was corrupted');

echo "extension privacy tests passed\n";
