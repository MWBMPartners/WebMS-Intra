<?php
// Path: tools/image-clean-selftest.php
/**
 * Self-test for Portal\Core\ImageClean (#1257, item 14; D-279). No database, no network.
 *
 * What it proves:
 *   A. A JPEG carrying GPS position and a phone make comes out of persist() with NONE of it in the served
 *      copy, and the file exactly as sent is kept privately, byte for byte, in the originals folder.
 *   B. A 4000-pixel picture is served at 2000 pixels or less (aspect kept), the answer says "resized", and
 *      a small picture is NOT scaled up and says it was not resized.
 *   C. A GIF is stored exactly as sent (no separate original) with a reason.
 *   D. A PNG keeps its see-through background; a JPEG taken sideways (orientation mark 6) is served upright.
 *   E. Where the picture library is missing the file is stored as sent WITH the reason. (Driven by a stand-in
 *      mime type GD cannot write, as GD itself cannot be switched off in a running PHP: said plainly.)
 *   F. A file that is not a picture, and a picture too large to open, are stored as sent with a reason.
 *
 * What it CANNOT prove: the upload handler's own request handling (it is exercised by hand over HTTP), and
 * the real "no GD" branch (a PHP without GD cannot also run this test's picture makers).
 *
 * Run: php tools/image-clean-selftest.php   (exit 0 = all passed; refuses, never skips, without GD)
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

if (function_exists('imagecreatetruecolor') === false || function_exists('exif_read_data') === false) {
    echo "REFUSED — this test needs the gd and exif extensions to make its test pictures.\n";
    exit(2);
}
$core = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR;
$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'imgclean_' . bin2hex(random_bytes(4));
mkdir($root . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'noticeboard', 0777, true);
define('PORTAL_ROOT', $root);
require_once $core . 'ImageClean.php';

use Portal\Core\ImageClean;

$pass = 0;
$fail = 0;
function ic_check(string $what, mixed $got, mixed $want = true): void
{
    global $pass, $fail;
    if ($got === $want) {
        $pass++;
        echo "  ok   {$what}\n";
    } else {
        $fail++;
        echo "  FAIL {$what} (got " . var_export($got, true) . ', wanted ' . var_export($want, true) . ")\n";
    }
}
function ic_cleanup(string $dir): void
{
    foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
        if (in_array(basename($f), ['.', '..'], true) === true) {
            continue;
        }
        is_dir($f) === true ? ic_cleanup($f) : @unlink($f);
    }
    @rmdir($dir);
}

/** A JPEG holding GPS position, a phone make and (optionally) an orientation mark, built by hand into EXIF. */
function ic_jpeg_with_exif(int $w, int $h, int $orientation = 1): string
{
    $img = imagecreatetruecolor($w, $h);
    imagefilledrectangle($img, 0, 0, $w, $h, imagecolorallocate($img, 200, 30, 30));
    imagefilledrectangle($img, 0, 0, intdiv($w, 2), $h, imagecolorallocate($img, 30, 30, 200)); // left half blue
    ob_start();
    imagejpeg($img, null, 90);
    $jpeg = (string) ob_get_clean();

    // TIFF block: IFD0 (Make, Orientation, GPS pointer) + GPS IFD (latitude ref/value, longitude ref/value).
    $le  = static fn (int $n, int $len): string => substr(pack('V', $n), 0, $len);
    $ent = static fn (int $tag, int $type, int $count, string $val): string => $le($tag, 2) . $le($type, 2) . $le($count, 4) . str_pad($val, 4, "\0");
    $make = "SecretPhone\0";                         // 12 bytes
    $ifd0Count = 3;
    $ifd0Size = 2 + $ifd0Count * 12 + 4;
    $makeOffset = 8 + $ifd0Size;
    $gpsOffset  = $makeOffset + strlen($make);
    $ifd0  = $le($ifd0Count, 2)
        . $ent(0x010F, 2, strlen($make), $le($makeOffset, 4))
        . $ent(0x0112, 3, 1, $le($orientation, 2))
        . $ent(0x8825, 4, 1, $le($gpsOffset, 4))
        . $le(0, 4);
    $gpsCount = 4;
    $gpsDataOffset = $gpsOffset + 2 + $gpsCount * 12 + 4;
    $latRational = $le(51, 4) . $le(1, 4) . $le(30, 4) . $le(1, 4) . $le(0, 4) . $le(1, 4);   // 51 30 0
    $lonRational = $le(0, 4) . $le(1, 4) . $le(7, 4) . $le(1, 4) . $le(0, 4) . $le(1, 4);     // 0 7 0
    $gps = $le($gpsCount, 2)
        . $ent(0x0001, 2, 2, "N\0")
        . $ent(0x0002, 5, 3, $le($gpsDataOffset, 4))
        . $ent(0x0003, 2, 2, "W\0")
        . $ent(0x0004, 5, 3, $le($gpsDataOffset + 24, 4))
        . $le(0, 4);
    $tiff = "II*\0" . $le(8, 4) . $ifd0 . $make . $gps . $latRational . $lonRational;
    $app1 = "\xFF\xE1" . pack('n', strlen($tiff) + 8) . "Exif\0\0" . $tiff;

    return substr($jpeg, 0, 2) . $app1 . substr($jpeg, 2);
}

function ic_has_gps(string $bytes): bool
{
    $f = tempnam(sys_get_temp_dir(), 'icx');
    file_put_contents($f, $bytes);
    $e = @exif_read_data($f, 'ANY_TAG', true);
    @unlink($f);
    return is_array($e) === true && (isset($e['GPS']) === true || isset($e['IFD0']['Make']) === true || str_contains($bytes, 'SecretPhone') === true);
}

$work = $root . DIRECTORY_SEPARATOR . 'in';
mkdir($work);
$dir = $root . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'noticeboard';

echo "A. GPS and phone details removed; original kept privately\n";
$src = ic_jpeg_with_exif(800, 600);
ic_check('A0 premise: the test picture really carries GPS and a make', ic_has_gps($src), true);
file_put_contents($work . '/a.jpg', $src);
$r = ImageClean::persist($work . '/a.jpg', $dir . '/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.jpg', 'image/jpeg', false);
ic_check('A1 stored', $r['ok'], true);
ic_check('A2 reported as cleaned', $r['status'], ImageClean::CLEANED);
$served = (string) file_get_contents($dir . '/aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.jpg');
ic_check('A3 served copy has no GPS and no make', ic_has_gps($served), false);
ic_check('A4 served copy is still a picture of the same size', array_slice((array) getimagesizefromstring($served), 0, 2), [800, 600]);
$orig = ImageClean::originalPathFor('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa.jpg');
ic_check('A5 the original is kept, byte for byte', is_file($orig) === true ? file_get_contents($orig) : null, $src);
ic_check('A6 the original is outside the served folder', str_starts_with($orig, $dir . DIRECTORY_SEPARATOR), false);
ic_check('A7 the reported size is the served copy\'s', $r['size'], strlen($served));

echo "B. Large pictures shrink; small ones do not grow\n";
$big = imagecreatetruecolor(4000, 3000);
ob_start(); imagejpeg($big, null, 80); file_put_contents($work . '/b.jpg', ob_get_clean());
$r = ImageClean::persist($work . '/b.jpg', $dir . '/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.jpg', 'image/jpeg', false);
$sz = getimagesize($dir . '/bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb.jpg');
ic_check('B1 the longest side is 2000 or less', max($sz[0], $sz[1]) <= 2000, true);
ic_check('B2 the shape is kept (4:3)', [$sz[0], $sz[1]], [2000, 1500]);
ic_check('B3 reported as resized', $r['resized'], true);
$r = ImageClean::persist($work . '/a.jpg', $dir . '/b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2.jpg', 'image/jpeg', false);
ic_check('B4 a small picture is not resized', $r['resized'], false);
$szSmall = getimagesize($dir . '/b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2b2.jpg');
ic_check('B5 and is not scaled up', [$szSmall[0], $szSmall[1]], [800, 600]);

echo "C. A GIF is stored as sent\n";
$gif = base64_decode('R0lGODlhAQABAIAAAP///wAAACH5BAEAAAAALAAAAAABAAEAAAICRAEAOw==');
file_put_contents($work . '/c.gif', $gif);
$r = ImageClean::persist($work . '/c.gif', $dir . '/cccccccccccccccccccccccccccccccc.gif', 'image/gif', false);
ic_check('C1 stored', $r['ok'], true);
ic_check('C2 untouched', $r['status'], ImageClean::UNTOUCHED);
ic_check('C3 byte for byte', file_get_contents($dir . '/cccccccccccccccccccccccccccccccc.gif'), $gif);
ic_check('C4 gives a reason', $r['reason'] !== '', true);
ic_check('C5 no separate original', is_file(ImageClean::originalPathFor('cccccccccccccccccccccccccccccccc.gif')), false);

echo "D. See-through PNG and sideways JPEG\n";
$png = imagecreatetruecolor(50, 50);
imagealphablending($png, false); imagesavealpha($png, true);
imagefill($png, 0, 0, imagecolorallocatealpha($png, 0, 0, 0, 127));
ob_start(); imagepng($png); file_put_contents($work . '/d.png', ob_get_clean());
ImageClean::persist($work . '/d.png', $dir . '/dddddddddddddddddddddddddddddddd.png', 'image/png', false);
$back = imagecreatefrompng($dir . '/dddddddddddddddddddddddddddddddd.png');
ic_check('D1 the transparent corner is still transparent', (imagecolorat($back, 0, 0) >> 24) & 0x7F, 127);
file_put_contents($work . '/e.jpg', ic_jpeg_with_exif(80, 40, 6));
ImageClean::persist($work . '/e.jpg', $dir . '/eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee.jpg', 'image/jpeg', false);
$e = getimagesize($dir . '/eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee.jpg');
ic_check('D2 an 80x40 picture marked "turn right" is served 40x80', [$e[0], $e[1]], [40, 80]);

echo "E. A type the library cannot write is stored as sent, with the reason\n";
file_put_contents($work . '/f.bmp', $src);
$r = ImageClean::persist($work . '/f.bmp', $dir . '/ffffffffffffffffffffffffffffffff.jpg', 'image/bmp', false);
ic_check('E1 stored as sent', file_get_contents($dir . '/ffffffffffffffffffffffffffffffff.jpg'), $src);
ic_check('E2 untouched with a reason', [$r['status'], $r['reason'] !== ''], [ImageClean::UNTOUCHED, true]);

echo "F. Not a picture, and too large\n";
file_put_contents($work . '/g.jpg', 'this is not a picture');
$r = ImageClean::persist($work . '/g.jpg', $dir . '/gggggggggggggggggggggggggggggggg.jpg', 'image/jpeg', false);
ic_check('F1 stored as sent with a reason', [$r['ok'], $r['status'], $r['reason'] !== ''], [true, ImageClean::UNTOUCHED, true]);
$huge = imagecreatetruecolor(8000, 6000); // 48 million pixels, over the limit
ob_start(); imagejpeg($huge, null, 10); file_put_contents($work . '/h.jpg', ob_get_clean());
$r = ImageClean::persist($work . '/h.jpg', $dir . '/hhhhhhhhhhhhhhhhhhhhhhhhhhhhhhhh.jpg', 'image/jpeg', false);
$sz = getimagesize($dir . '/hhhhhhhhhhhhhhhhhhhhhhhhhhhhhhhh.jpg');
ic_check('F2 a JPEG too large to open is still cleaned, at its own size', [$r['status'], $r['resized'], $sz[0], $sz[1]], [ImageClean::CLEANED, false, 8000, 6000]);
ob_start(); imagepng($huge); file_put_contents($work . '/h.png', ob_get_clean());
$r = ImageClean::persist($work . '/h.png', $dir . '/h9999999999999999999999999999999.png', 'image/png', false);
ic_check('F2a a PNG too large to open is stored as sent, with the reason', [$r['status'], str_contains($r['reason'], 'too large')], [ImageClean::UNTOUCHED, true]);
unset($huge);
file_put_contents($work . '/h2.jpg', ic_jpeg_with_exif(4100, 4100, 6)); // 16.8 million pixels: over the 16 million limit
$r = ImageClean::persist($work . '/h2.jpg', $dir . '/hhhhhhhhhhhhhhhhhhhhhhhhhhhhhhh2.jpg', 'image/jpeg', false);
$stripped = (string) file_get_contents($dir . '/hhhhhhhhhhhhhhhhhhhhhhhhhhhhhhh2.jpg');
ic_check('F2b over the limit: the position and make are gone without opening the picture', [$r['status'], ic_has_gps($stripped)], [ImageClean::CLEANED, false]);
$f = $work . '/turn.jpg';
file_put_contents($f, $stripped);
ic_check('F2g and it keeps its "which way up" mark', (int) ((@exif_read_data($f))['Orientation'] ?? 0), 6);
ic_check('F2c the limit is 16 million pixels', ImageClean::MAX_PIXELS, 16000000);
// A server with little memory gives up opening sooner: 3000 x 3000 needs about 45 MB.
$mid = imagecreatetruecolor(3000, 3000);
ob_start(); imagejpeg($mid, null, 10); file_put_contents($work . '/m.jpg', ob_get_clean());
ob_start(); imagepng($mid); file_put_contents($work . '/m.png', ob_get_clean());
unset($mid);
$oldLimit = (string) ini_get('memory_limit');
ini_set('memory_limit', '48M');
$rj = ImageClean::persist($work . '/m.jpg', $dir . '/mmmmmmmmmmmmmmmmmmmmmmmmmmmmmmmm.jpg', 'image/jpeg', false);
$rp = ImageClean::persist($work . '/m.png', $dir . '/m9999999999999999999999999999999.png', 'image/png', false);
ini_set('memory_limit', $oldLimit);
ic_check('F2d too big for a small server\'s memory: a JPEG is cleaned without opening it', [$rj['status'], $rj['resized']], [ImageClean::CLEANED, false]);
ic_check('F2h and a PNG is stored as sent, saying why', [$rp['status'], str_contains($rp['reason'], 'memory')], [ImageClean::UNTOUCHED, true]);
ic_check('F2e the same picture is shrunk where memory is plentiful', ImageClean::persist($work . '/m.jpg', $dir . '/nnnnnnnnnnnnnnnnnnnnnnnnnnnnnnnn.jpg', 'image/jpeg', false)['resized'], true);
ic_check('F2f a turned photo is estimated at twice the size', [ImageClean::neededBytes(1000, 1000, 6), ImageClean::neededBytes(1000, 1000, 1)], [10000000, 5000000]);
ic_check('F3 a missing file is a refusal, never a half-written one', ImageClean::persist($work . '/none.jpg', $dir . '/iiiiiiiiiiiiiiiiiiiiiiiiiiiiiiii.jpg', 'image/jpeg', false)['ok'], false);
ic_check('F4 and leaves nothing behind', is_file($dir . '/iiiiiiiiiiiiiiiiiiiiiiiiiiiiiiii.jpg'), false);

echo "G. Leaving the details out of a JPEG that is not opened\n";
$seg = static fn (int $m, string $d): string => "\xFF" . chr($m) . pack('n', strlen($d) + 2) . $d;
$base = ic_jpeg_with_exif(80, 40, 1);
$extra = $seg(0xE0, "JFXX\0\x10THUMBNAIL-SECRET")
    . $seg(0xE1, "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta>XMP-SECRET-PLACE</x:xmpmeta>")
    . $seg(0xED, "Photoshop 3.0\0IPTC-SECRET")
    . $seg(0xFE, 'COMMENT-SECRET')
    . $seg(0xE2, "ICC_PROFILE\0\x01\x01KEEP-COLOURS");
$g = substr($base, 0, 2) . $extra . substr($base, 2) . 'TRAILING-SECRET-MOTION-PHOTO';
file_put_contents($work . '/g2.jpg', $g);
$oldLimit = (string) ini_get('memory_limit');
ini_set('memory_limit', (string) (memory_get_usage(true))); // no room to open it
$r = ImageClean::clean($work . '/g2.jpg', 'image/jpeg');
ini_set('memory_limit', $oldLimit);
$out = (string) $r['bytes'];
ic_check('G1 cleaned', [$r['status'], $r['resized']], [ImageClean::CLEANED, false]);
ic_check('G2 no position or make', ic_has_gps($out), false);
foreach (['THUMBNAIL-SECRET', 'XMP-SECRET', 'IPTC-SECRET', 'COMMENT-SECRET', 'TRAILING-SECRET'] as $k => $word) {
    ic_check('G3.' . ($k + 1) . ' ' . $word . ' is gone', str_contains($out, $word), false);
}
ic_check('G4 the colour profile is kept', str_contains($out, 'KEEP-COLOURS'), true);
ic_check('G5 it is still the same picture', array_slice((array) getimagesizefromstring($out), 0, 2), [80, 40]);

echo "H. A see-through palette PNG made smaller\n";
$p = imagecreate(2400, 100);
$clear = imagecolorallocate($p, 0, 0, 0);
imagecolortransparent($p, $clear);
imagefilledrectangle($p, 0, 0, 1200, 99, imagecolorallocate($p, 200, 0, 0));
imagepng($p, $work . '/h.png');
$r = ImageClean::clean($work . '/h.png', 'image/png');
$back = imagecreatefromstring((string) $r['bytes']);
ic_check('H1 it is made smaller and the see-through half stays see-through', [imagesx($back), (imagecolorat($back, 1900, 50) >> 24) & 0x7F, (imagecolorat($back, 100, 50) >> 24) & 0x7F], [2000, 127, 0]);

$p = imagecreatetruecolor(2400, 100);
imagealphablending($p, false);
imagesavealpha($p, true);
imagefill($p, 0, 0, imagecolorallocatealpha($p, 0, 0, 0, 127));
imagefilledrectangle($p, 0, 0, 1200, 99, imagecolorallocate($p, 200, 0, 0));
imagepng($p, $work . '/h2.png');
$r = ImageClean::clean($work . '/h2.png', 'image/png');
$back = imagecreatefromstring((string) $r['bytes']);
ic_check('H2 as does a full-colour one', [imagesx($back), (imagecolorat($back, 1900, 50) >> 24) & 0x7F, (imagecolorat($back, 100, 50) >> 24) & 0x7F], [2000, 127, 0]);

echo "I. Which way up, on a server without the exif extension\n";
file_put_contents($work . '/i.jpg', ic_jpeg_with_exif(80, 40, 6));
$code = 'define("PORTAL_ROOT", ' . var_export($root, true) . '); require ' . var_export($core . 'ImageClean.php', true) . ';'
    . '$r = Portal\\Core\\ImageClean::clean(' . var_export($work . '/i.jpg', true) . ', "image/jpeg");'
    . '$s = getimagesizefromstring((string) $r["bytes"]); echo json_encode([function_exists("exif_read_data"), $s[0], $s[1]]);';
$out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d disable_functions=exif_read_data -r ' . escapeshellarg($code));
ic_check('I1 a sideways picture is still served upright', $out, '[false,40,80]');

ic_cleanup($root);
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
