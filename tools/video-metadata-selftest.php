<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/video-metadata-selftest.php
 *
 * Tests `Portal\Core\VideoMetadata` (#1257 B6): the reader that shows a manager where, when and with what a member's video was filmed.
 * No database and no web server: it builds tiny MP4 files in PHP, one per case, and asks the real class. Every case is MEASURED
 * against the file it built; the reader must also never throw and never read a big file whole.
 *
 * WHAT IT CANNOT DO: prove the reader understands every phone's files. It covers the atoms the class names (old `udta` text atoms,
 * Apple's `keys` / `ilst`, `mvhd` versions 0 and 1), not a real recording from a real phone.
 * Usage: php tools/video-metadata-selftest.php
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/web/_core/VideoMetadata.php';

use Portal\Core\VideoMetadata;

error_reporting(E_ALL);
set_error_handler(static function (int $no, string $msg): bool {
    if ((error_reporting() & $no) === 0) {
        return false;   // an @-silenced call the reader chose to silence
    }
    echo "  ✗ a PHP notice or warning escaped the reader: {$msg}\n";
    exit(1);
});

$passed = 0;
$failed = 0;
function check(string $name, $got, $want): void
{
    global $passed, $failed;
    if ($got === $want) {
        $passed++;
        echo "  ✓ {$name}\n";

        return;
    }
    $failed++;
    echo "  ✗ {$name}\n      wanted: " . var_export($want, true) . "\n      got:    " . var_export($got, true) . "\n";
}

/** One atom: size, name, body. */
function atom(string $type, string $body): string
{
    return pack('N', 8 + strlen($body)) . $type . $body;
}
/** The 1904 clock for a Unix moment. */
function mp4Time(int $unix): int
{
    return $unix + 2082844800;
}
function mvhd(int $unix, int $scale, int $dur, int $version = 0): string
{
    if ($version === 1) {
        return atom('mvhd', "\x01\0\0\0" . pack('J', mp4Time($unix)) . pack('J', 0) . pack('N', $scale) . pack('J', $dur) . str_repeat("\0", 80));
    }

    return atom('mvhd', "\0\0\0\0" . pack('N', mp4Time($unix)) . pack('N', 0) . pack('N', $scale) . pack('N', $dur) . str_repeat("\0", 80));
}
function oldText(string $type, string $text): string
{
    return atom($type, pack('n', strlen($text)) . pack('n', 0x15C7) . $text);
}
function ftyp(): string
{
    return atom('ftyp', 'isom' . pack('N', 512) . 'isomiso2mp41');
}
function keysBox(array $names): string
{
    $body = "\0\0\0\0" . pack('N', count($names));
    foreach ($names as $n) {
        $body .= pack('N', 8 + strlen($n)) . 'mdta' . $n;
    }

    return atom('keys', $body);
}
function ilstItem(int $index, string $value): string
{
    return atom(pack('N', $index), atom('data', pack('N', 1) . pack('N', 0) . $value));
}
function appleMeta(array $pairs): string
{
    $keys = [];
    $items = '';
    $i = 1;
    foreach ($pairs as $k => $v) {
        $keys[] = $k;
        $items .= ilstItem($i++, $v);
    }

    return atom('meta', "\0\0\0\0" . atom('hdlr', str_repeat("\0", 24)) . keysBox($keys) . atom('ilst', $items));
}

$dir = sys_get_temp_dir() . '/vm-selftest-' . bin2hex(random_bytes(5));
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir): void {
    foreach (glob($dir . '/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($dir);
});
$put = static function (string $name, string $bytes) use ($dir): string {
    file_put_contents($dir . '/' . $name, $bytes);

    return $dir . '/' . $name;
};
$moment = 1750000000;   // 2025-06-15 15:06:40 UTC

echo "A  old-style place atom (udta ©xyz)\n";
$r = VideoMetadata::read($put('a.mp4', ftyp() . atom('mdat', 'xx') . atom('moov', mvhd($moment, 1000, 12500) . atom('udta', oldText("\xA9xyz", '+51.50740-000.12780/') . oldText("\xA9mak", 'Acme') . oldText("\xA9mod", 'Phone 9')))));
check('A1 readable', $r['readable'], true);
check('A2 location found', $r['hasLocation'], true);
check('A3 latitude', $r['latitude'], 51.5074);
check('A4 longitude (west is negative)', $r['longitude'], -0.1278);
check('A5 make', $r['make'], 'Acme');
check('A6 model', $r['model'], 'Phone 9');
check('A7 when', $r['createdAt'], '2025-06-15 15:06 UTC');
check('A8 length 12.5 seconds', $r['durationSeconds'], 12.5);

echo "B  Apple keys / ilst, and a version-1 header\n";
$apple = appleMeta([
    'com.apple.quicktime.location.ISO6709' => '+48.8584+002.2945+035.000/',
    'com.apple.quicktime.make' => 'Apple', 'com.apple.quicktime.model' => 'iPhone 15',
    'com.apple.quicktime.creationdate' => '2025-06-15T16:06:40+0100',
]);
$r = VideoMetadata::read($put('b.mov', ftyp() . atom('moov', mvhd($moment, 600, 6000, 1) . $apple)));
check('B1 location found', [$r['hasLocation'], $r['latitude'], $r['longitude']], [true, 48.8584, 2.2945]);
check('B2 make and model', [$r['make'], $r['model']], ['Apple', 'iPhone 15']);
check('B3 the local time with its offset is preferred', $r['createdAt'], '2025-06-15 16:06 (UTC+01:00)');
check('B4 version-1 header: length 10 seconds', $r['durationSeconds'], 10.0);
// moov before mdat, mdat huge by claim: still read (moov-first files are the usual kind).
$r = VideoMetadata::read($put('b2.mp4', ftyp() . atom('moov', $apple . mvhd($moment, 1, 3)) . atom('mdat', str_repeat('x', 100))));
check('B5 moov first, meta before mvhd', [$r['readable'], $r['hasLocation']], [true, true]);

echo "C  nothing hidden\n";
$r = VideoMetadata::read($put('c.mp4', ftyp() . atom('moov', mvhd($moment, 1000, 3000))));
check('C1 readable, no location', [$r['readable'], $r['hasLocation'], $r['latitude'], $r['longitude']], [true, false, null, null]);
check('C2 no make or model', [$r['make'], $r['model']], [null, null]);
check('C3 length still read', $r['durationSeconds'], 3.0);

echo "D  numbers that are not places are refused\n";
foreach (['+91.0000+010.0000/' => 'latitude 91', '+10.0000+181.0000/' => 'longitude 181', '+abc-def/' => 'letters', '+51.5' => 'one number', '' => 'empty'] as $text => $why) {
    $r = VideoMetadata::read($put('d.mp4', ftyp() . atom('moov', atom('udta', oldText("\xA9xyz", (string) $text)))));
    check("D {$why} is not a location", [$r['readable'], $r['hasLocation']], [true, false]);
}
$r = VideoMetadata::read($put('d2.mp4', ftyp() . atom('moov', atom('udta', oldText("\xA9xyz", '+90.0000-180.0000/')))));
check('D6 the edge values 90 and -180 are real', [$r['hasLocation'], $r['latitude'], $r['longitude']], [true, 90.0, -180.0]);

echo "E  damaged and hostile files never throw\n";
$whole = ftyp() . atom('moov', mvhd($moment, 1000, 3000) . atom('udta', oldText("\xA9xyz", '+51.5-000.1/')));
$r = VideoMetadata::read($put('e1.mp4', substr($whole, 0, strlen($whole) - 9)));
check('E1 cut short inside moov: not readable, no location, says why', [$r['readable'], $r['hasLocation'], $r['reason'] !== ''], [false, false, true]);
$r = VideoMetadata::read($put('e2.mp4', ftyp() . pack('N', 0xFFFFFFF0) . 'moov' . 'tiny'));
check('E2 moov claiming 4 GB: not readable', [$r['readable'], $r['hasLocation']], [false, false]);
$r = VideoMetadata::read($put('e3.mp4', ftyp() . pack('N', 1) . 'moov' . pack('J', 5000000000) . 'tiny'));
check('E3 64-bit size of 5 GB: not readable', [$r['readable'], $r['hasLocation']], [false, false]);
$r = VideoMetadata::read($put('e4.mp4', ftyp() . pack('N', 1) . 'moov' . pack('J', -5)));
check('E4 64-bit size that wraps negative: not readable', $r['readable'], false);
$r = VideoMetadata::read($put('e5.mp4', ftyp() . atom('moov', pack('N', 4) . 'udta' . 'junkjunk')));
check('E5 an atom smaller than its own header is dropped, still readable', [$r['readable'], $r['hasLocation']], [true, false]);
$r = VideoMetadata::read($put('e6.mp4', ftyp() . atom('moov', atom('udta', pack('N', 0x7FFFFFF0) . "\xA9xyz" . 'short'))));
check('E6 an inner atom claiming 2 GB inside a 60-byte parent is dropped', [$r['readable'], $r['hasLocation']], [true, false]);
// Nesting 40 deep, location at the bottom: must not be reached (depth limit) and must not blow the stack.
$deep = oldText("\xA9xyz", '+10.0+020.0/');
for ($i = 0; $i < 40; $i++) {
    $deep = atom('udta', $deep);
}
$r = VideoMetadata::read($put('e7.mp4', ftyp() . atom('moov', $deep)));
check('E7 40 levels deep: readable, the too-deep place is not followed', [$r['readable'], $r['hasLocation']], [true, false]);
$shallow = oldText("\xA9xyz", '+10.0+020.0/');
for ($i = 0; $i < VideoMetadata::MAX_DEPTH - 1; $i++) {
    $shallow = atom('udta', $shallow);
}
$r = VideoMetadata::read($put('e8.mp4', ftyp() . atom('moov', $shallow)));
check('E8 nesting inside the limit IS followed (so E7 is the limit, not a blind reader)', $r['hasLocation'], true);
$many = str_repeat(atom('free', ''), 3000) . atom('udta', oldText("\xA9xyz", '+10.0+020.0/'));
$r = VideoMetadata::read($put('e9.mp4', ftyp() . atom('moov', $many)));
check('E9 3,000 atoms before the place: the atom limit stops the walk', [$r['readable'], $r['hasLocation']], [true, false]);
$r = VideoMetadata::read($put('e10.mp4', ftyp() . str_repeat(atom('free', ''), VideoMetadata::MAX_TOP_ATOMS + 5) . atom('moov', mvhd($moment, 1, 1))));
check('E10 moov behind more than 64 top-level atoms: not found, says so', [$r['readable'], $r['reason'] !== ''], [false, true]);
$r = VideoMetadata::read($put('e11.mp4', "\0\0\0"));
check('E11 a 3-byte file', $r['readable'], false);
$r = VideoMetadata::read($dir . '/does-not-exist.mp4');
check('E12 a missing file', $r['readable'], false);
$r = VideoMetadata::read($put('e13.mp4', random_bytes(5000)));
check('E13 random bytes', [$r['readable'], $r['hasLocation']], [false, false]);
$r = VideoMetadata::read($put('e14.mp4', ftyp() . atom('moov', atom('meta', "\0\0\0\0" . atom('keys', "\0\0\0\0" . pack('N', 99999)) . atom('ilst', pack('N', 9) . 'zz')))));
check('E14 a keys list claiming 99,999 names, a cut-short ilst: no throw', $r['readable'], true);

echo "F  bounds\n";
// A big file: 60 MB of mdat after a small moov-first header. Measures that the read does not load the file (memory stays flat).
$big = $dir . '/big.mp4';
$fh  = fopen($big, 'wb');
fwrite($fh, ftyp() . atom('moov', mvhd($moment, 1000, 3000) . atom('udta', oldText("\xA9xyz", '+51.5-000.1/'))));
fwrite($fh, pack('N', 8 + 60 * 1048576) . 'mdat');
for ($i = 0; $i < 60; $i++) {
    fwrite($fh, str_repeat("\0", 1048576));
}
fclose($fh);
$before = memory_get_peak_usage(true);
$r      = VideoMetadata::read($big);
$grew   = memory_get_peak_usage(true) - $before;
check('F1 a 60 MB file is read', $r['hasLocation'], true);
check('F2 reading it did not load it (peak memory grew by under 8 MB)', $grew < 8 * 1048576, true);
// moov at the END behind a 60 MB mdat: found by seeking, still no big read.
$big2 = $dir . '/big2.mp4';
$fh   = fopen($big2, 'wb');
fwrite($fh, ftyp() . pack('N', 8 + 60 * 1048576) . 'mdat');
for ($i = 0; $i < 60; $i++) {
    fwrite($fh, str_repeat("\0", 1048576));
}
fwrite($fh, atom('moov', mvhd($moment, 1000, 3000) . atom('udta', oldText("\xA9xyz", '+12.0+034.0/'))));
fclose($fh);
$before = memory_get_peak_usage(true);
$r      = VideoMetadata::read($big2);
check('F3 moov at the end of a 60 MB file is found', [$r['hasLocation'], $r['latitude']], [true, 12.0]);
check('F4 and again without loading the file', memory_get_peak_usage(true) - $before < 8 * 1048576, true);
$r = VideoMetadata::read($put('f5.mp4', ftyp() . pack('N', 8 + VideoMetadata::MOOV_MAX_BYTES + 100) . 'moov' . str_repeat("\0", VideoMetadata::MOOV_MAX_BYTES + 100)));
check('F5 a moov bigger than the limit is not read into memory', [$r['readable'], $r['hasLocation']], [false, false]);

echo "G  other kinds\n";
$r = VideoMetadata::read($put('g1.webm', "\x1A\x45\xDF\xA3" . str_repeat("\0", 100)));
check('G1 WebM: not readable, and the words say none were checked', [$r['readable'], $r['format'], str_contains($r['reason'], 'none were checked')], [false, 'webm', true]);
$r = VideoMetadata::read($put('g2.png', "\x89PNG\r\n\x1A\n" . str_repeat("\0", 100)));
check('G2 a picture is not a video type: not readable', [$r['readable'], $r['hasLocation']], [false, false]);

echo "H  make and model are cleaned\n";
$r = VideoMetadata::read($put('h.mp4', ftyp() . atom('moov', atom('udta', oldText("\xA9mak", "Ac\x00me<script>\x1B[0m" . str_repeat('x', 200))))));
check('H1 control characters are dropped and the length capped at 60', [str_contains((string) $r['make'], "\x00"), str_contains((string) $r['make'], "\x1B"), strlen((string) $r['make'])], [false, false, 60]);

echo "I  the 3GPP location atom (udta loci)\n";
function fixed(float $v): string
{
    return pack('N', (int) round($v * 65536) & 0xFFFFFFFF);
}
function loci(string $name, float $lon, float $lat, bool $utf16 = false): string
{
    $n = $utf16 === true ? "\xFE\xFF" . mb_convert_encoding($name, 'UTF-16BE', 'UTF-8') . "\0\0" : $name . "\0";

    return atom('loci', "\0\0\0\0" . pack('n', 0x15C7) . $n . "\x00" . fixed($lon) . fixed($lat) . fixed(0.0) . "\0\0");
}
$r = VideoMetadata::read($put('i1.mp4', ftyp() . atom('moov', mvhd($moment, 1000, 5000) . atom('udta', loci('Home', -0.125, 51.5)))));
check('I1 a loci place is read, west as a minus', [$r['readable'], $r['hasLocation'], $r['latitude'], $r['longitude']], [true, true, 51.5, -0.125]);
$r = VideoMetadata::read($put('i2.mp4', ftyp() . atom('moov', atom('udta', loci('Café', 2.5, -33.25, true)))));
check('I2 a UTF-16 place name is stepped over, and the numbers after it are read', [$r['hasLocation'], $r['latitude'], $r['longitude']], [true, -33.25, 2.5]);
$r = VideoMetadata::read($put('i3.mp4', ftyp() . atom('moov', atom('udta', loci('X', 200.0, 10.0)))));
check('I3 a longitude out of range records nothing', [$r['readable'], $r['hasLocation']], [true, false]);
$r = VideoMetadata::read($put('i4.mp4', ftyp() . atom('moov', atom('udta', loci('X', 0.0, 0.0)))));
check('I4 a place of exactly 0,0 (an empty field) records nothing', $r['hasLocation'], false);
$r = VideoMetadata::read($put('i5.mp4', ftyp() . atom('moov', atom('udta', atom('loci', "\0\0\0\0\x15\xC7Ho")))));
check('I5 a cut-short loci atom records nothing and does not throw', [$r['readable'], $r['hasLocation']], [true, false]);
$r = VideoMetadata::read($put('i6.mp4', ftyp() . atom('moov', atom('udta', atom('loci', "\0\0\0\0\x15\xC7" . str_repeat('A', 40))))));
check('I6 a name that never ends records nothing and does not throw', [$r['readable'], $r['hasLocation']], [true, false]);

echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
