<?php
declare(strict_types=1);

function pdf_unicode_u16(string $data, int $offset): int
{
    return (int) (unpack('nvalue', substr($data, $offset, 2))['value'] ?? 0);
}

function pdf_unicode_u32(string $data, int $offset): int
{
    return (int) (unpack('Nvalue', substr($data, $offset, 4))['value'] ?? 0);
}

function pdf_unicode_cid_to_gid_map(string $fontData): string
{
    $tableCount = pdf_unicode_u16($fontData, 4);
    $cmapOffset = 0;
    for ($index = 0; $index < $tableCount; $index++) {
        $recordOffset = 12 + ($index * 16);
        if (substr($fontData, $recordOffset, 4) === 'cmap') {
            $cmapOffset = pdf_unicode_u32($fontData, $recordOffset + 8);
            break;
        }
    }
    if ($cmapOffset <= 0) {
        throw new RuntimeException('PDF font cmap tablosu bulunamadı.');
    }

    $subtableCount = pdf_unicode_u16($fontData, $cmapOffset + 2);
    $format4Offset = 0;
    $bestScore = -1;
    for ($index = 0; $index < $subtableCount; $index++) {
        $recordOffset = $cmapOffset + 4 + ($index * 8);
        $platform = pdf_unicode_u16($fontData, $recordOffset);
        $encoding = pdf_unicode_u16($fontData, $recordOffset + 2);
        $subtableOffset = $cmapOffset + pdf_unicode_u32($fontData, $recordOffset + 4);
        if (pdf_unicode_u16($fontData, $subtableOffset) !== 4) {
            continue;
        }
        $score = $platform === 3 && $encoding === 1 ? 3 : ($platform === 0 ? 2 : 1);
        if ($score > $bestScore) {
            $bestScore = $score;
            $format4Offset = $subtableOffset;
        }
    }
    if ($format4Offset <= 0) {
        throw new RuntimeException('PDF font Unicode cmap tablosu bulunamadı.');
    }

    $segmentCount = intdiv(pdf_unicode_u16($fontData, $format4Offset + 6), 2);
    $endCodeOffset = $format4Offset + 14;
    $startCodeOffset = $endCodeOffset + ($segmentCount * 2) + 2;
    $deltaOffset = $startCodeOffset + ($segmentCount * 2);
    $rangeOffset = $deltaOffset + ($segmentCount * 2);
    $glyphs = array_fill(0, 65536, 0);

    for ($segment = 0; $segment < $segmentCount; $segment++) {
        $start = pdf_unicode_u16($fontData, $startCodeOffset + ($segment * 2));
        $end = pdf_unicode_u16($fontData, $endCodeOffset + ($segment * 2));
        $delta = pdf_unicode_u16($fontData, $deltaOffset + ($segment * 2));
        $range = pdf_unicode_u16($fontData, $rangeOffset + ($segment * 2));
        if ($start === 0xFFFF && $end === 0xFFFF) {
            continue;
        }
        for ($code = $start; $code <= $end && $code <= 0xFFFF; $code++) {
            if ($range === 0) {
                $glyphs[$code] = ($code + $delta) & 0xFFFF;
                continue;
            }
            $glyphOffset = $rangeOffset + ($segment * 2) + $range + (($code - $start) * 2);
            $glyph = pdf_unicode_u16($fontData, $glyphOffset);
            $glyphs[$code] = $glyph === 0 ? 0 : (($glyph + $delta) & 0xFFFF);
        }
    }

    $map = '';
    foreach ($glyphs as $glyph) {
        $map .= pack('n', $glyph);
    }
    return $map;
}

function pdf_unicode_font_objects(array &$objects, int $pageCount): void
{
    $fontPath = '/usr/share/fonts/truetype/dejavu/DejaVuSansMono.ttf';
    $fontData = is_readable($fontPath) ? file_get_contents($fontPath) : false;
    if (!is_string($fontData) || $fontData === '') {
        throw new RuntimeException('Unicode PDF fontu bulunamadı: ' . $fontPath);
    }

    $descendantId = 4 + ($pageCount * 2);
    $descriptorId = $descendantId + 1;
    $mapId = $descendantId + 2;
    $fontFileId = $descendantId + 3;
    $toUnicodeId = $descendantId + 4;
    $cidMap = pdf_unicode_cid_to_gid_map($fontData);
    $compressedMap = gzcompress($cidMap, 9);
    $compressedFont = gzcompress($fontData, 9);
    if ($compressedMap === false || $compressedFont === false) {
        throw new RuntimeException('Unicode PDF fontu sıkıştırılamadı.');
    }

    $toUnicode = "/CIDInit /ProcSet findresource begin\n"
        . "12 dict begin\nbegincmap\n"
        . "/CIDSystemInfo << /Registry (Adobe) /Ordering (UCS) /Supplement 0 >> def\n"
        . "/CMapName /Adobe-Identity-UCS def\n/CMapType 2 def\n"
        . "1 begincodespacerange\n<0000> <FFFF>\nendcodespacerange\n"
        . "1 beginbfrange\n<0000> <FFFF> <0000>\nendbfrange\n"
        . "endcmap\nCMapName currentdict /CMap defineresource pop\nend\nend\n";

    $objects[3] = '<< /Type /Font /Subtype /Type0 /BaseFont /DejaVuSansMono '
        . '/Encoding /Identity-H /DescendantFonts [' . $descendantId . ' 0 R] '
        . '/ToUnicode ' . $toUnicodeId . ' 0 R >>';
    $objects[$descendantId] = '<< /Type /Font /Subtype /CIDFontType2 /BaseFont /DejaVuSansMono '
        . '/CIDSystemInfo << /Registry (Adobe) /Ordering (Identity) /Supplement 0 >> '
        . '/FontDescriptor ' . $descriptorId . ' 0 R /DW 602 /CIDToGIDMap ' . $mapId . ' 0 R >>';
    $objects[$descriptorId] = '<< /Type /FontDescriptor /FontName /DejaVuSansMono /Flags 33 '
        . '/FontBBox [-1144 -767 1470 2106] /ItalicAngle 0 /Ascent 928 /Descent -236 '
        . '/CapHeight 729 /StemV 80 /FontFile2 ' . $fontFileId . ' 0 R >>';
    $objects[$mapId] = '<< /Length ' . strlen($compressedMap)
        . " /Filter /FlateDecode >>\nstream\n" . $compressedMap . "\nendstream";
    $objects[$fontFileId] = '<< /Length ' . strlen($compressedFont)
        . ' /Length1 ' . strlen($fontData)
        . " /Filter /FlateDecode >>\nstream\n" . $compressedFont . "\nendstream";
    $objects[$toUnicodeId] = '<< /Length ' . strlen($toUnicode)
        . " >>\nstream\n" . $toUnicode . "endstream";
}

function pdf_unicode_text(string $text): string
{
    $text = str_replace(["\r", "\n"], ' ', $text);
    $encoded = mb_convert_encoding($text, 'UTF-16BE', 'UTF-8');
    return strtoupper(bin2hex($encoded));
}
