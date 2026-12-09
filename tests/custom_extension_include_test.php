<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/includes/generator.php';

function custom_include_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$include = department_custom_extensions_include('120');
custom_include_assert(
    $include === '#tryinclude "/etc/asterisk/from-120_custom.conf"',
    'Department custom include syntax is incorrect'
);

$generator = file_get_contents(dirname(__DIR__) . '/includes/generator.php');
custom_include_assert($generator !== false, 'Generator source could not be read');
$visualPosition = strpos($generator, '#tryinclude astera-ivr-routes/dept_{$code}.conf');
$customPosition = strpos($generator, '{$customExtensionsInclude}', $visualPosition ?: 0);
custom_include_assert(
    $visualPosition !== false && $customPosition !== false && $customPosition > $visualPosition,
    'Custom include must follow generated Visual IVR routes'
);
custom_include_assert(
    str_contains($generator, 'Set(ASTERA_TRUNK_EXTEN=\${FILTER(0-9*#,\${EXTEN})})')
        && str_contains($generator, 'Goto({$from},\${ASTERA_TRUNK_EXTEN},1)'),
    'Internal trunk extensions must be normalized before tenant routing'
);
custom_include_assert(
    !str_contains($generator, "echo 'icesupport=yes' >> /etc/asterisk/rtp.conf")
        && str_contains($generator, 'icesupport[[:space:]]*=/d')
        && str_contains($generator, '/a icesupport=yes'),
    'ICE support must be written inside the rtp.conf general section'
);

$applyHelper = file_get_contents(dirname(__DIR__) . '/ops/sbin/astera-pbx-apply');
custom_include_assert($applyHelper !== false, 'PBX apply helper could not be read');
custom_include_assert(
    str_contains($applyHelper, '[[ -e "$path" ]] && continue')
        && str_contains($applyHelper, 'ln "$temp" "$path"'),
    'Custom file provisioning must preserve existing files'
);

echo "Custom extension include tests: OK\n";
