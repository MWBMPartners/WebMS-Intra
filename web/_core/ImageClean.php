<?php
// Path: _core/ImageClean.php
/**
 * -----------------------------------------------------------------------------
 * Picture clean-up on upload 🧼 (#1257, item 14; D-279)
 * -----------------------------------------------------------------------------
 * A photo from a phone carries hidden details: where it was taken (GPS), the
 * phone's make, the time. A notice picture is shown to the public, so the copy
 * that is SERVED has all of that removed and, where this server can open the
 * picture, is no bigger than 2000 pixels on its longest side. The caller keeps the picture as it was sent, privately and
 * never served (as the photo gallery does, `Photos`); this class only makes the
 * clean copy and says what it did.
 *
 * What it does, by type:
 *  - JPEG, PNG, WebP: re-drawn through GD, which carries no hidden details over;
 *    a JPEG's "which way up" mark is applied first, because removing it would
 *    otherwise turn a portrait photo on its side; a picture over 2000 pixels is
 *    scaled down, never up;
 *  - GIF, video, and an animated WebP: left exactly as sent (re-drawing would lose
 *    the animation, and a video is not a picture to GD). The answer says why;
 *  - a JPEG that cannot be opened here (no GD, too many pixels, or too big for
 *    this server's memory — most phones' largest settings on a small host): its
 *    hidden details are left out WITHOUT decoding it (`stripJpeg()`). It is not
 *    made smaller, and it keeps its "which way up" mark and colour profile. It
 *    counts as cleaned. Refusing it instead turned ordinary phone photos away;
 *  - anything else that cannot be processed (a PNG or WebP too big, a type GD
 *    cannot read, a damaged file): left as sent, WITH the reason, so nobody
 *    believes it was cleaned.
 *
 * It never throws: a failed clean is "left as sent" with the reason.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1257
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class ImageClean
{
    /** The longest side, in pixels, a picture is scaled down to (one that cannot be opened keeps its size). */
    public const MAX_EDGE = 2000;

    /**
     * More pixels than this are not opened. GD holds a decoded picture at four bytes a pixel and its memory is
     * NOT counted by PHP's own `memory_limit`: a 6000 x 6600 JPEG (39.6 million pixels) was measured using
     * 198 MB of real memory under a 128 MB limit, and a turned photo needs a second copy. 16 million pixels
     * (a 4000 x 4000 picture) is about 80 MB, and `neededBytes()` / `memoryAllows()` refuse earlier on a small server.
     */
    public const MAX_PIXELS = 16000000;

    /** Real bytes GD needs per pixel (four for the decoded picture, one more for the work in hand), measured. */
    public const BYTES_PER_PIXEL = 5;

    /** The share of this process's `memory_limit` one picture may be estimated to need. */
    public const MEMORY_SHARE = 0.75;

    public const CLEANED   = 'cleaned';
    public const UNTOUCHED = 'untouched';

    /**
     * The estimated memory to open and clean a picture: five bytes a pixel, doubled when it must be turned
     * (a "which way up" mark of 3 or 5 to 8 makes a second copy of the whole picture).
     */
    public static function neededBytes(int $w, int $h, int $orientation): int
    {
        $copies = in_array($orientation, [3, 5, 6, 7, 8], true) === true ? 2 : 1;
        return $w * $h * self::BYTES_PER_PIXEL + ($copies - 1) * min($w * $h, self::MAX_EDGE * self::MAX_EDGE) * self::BYTES_PER_PIXEL;
    }

    /** Is there room for `$needed` bytes within the share of `memory_limit` a picture may take? (No limit set: yes.) */
    public static function memoryAllows(int $needed): bool
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1' || preg_match('/^(\d+)\s*([KMG]?)$/i', $raw, $m) !== 1) {
            return true;
        }
        $limit = (int) $m[1] * match (strtoupper($m[2])) {
            'K' => 1024, 'M' => 1048576, 'G' => 1073741824, default => 1,
        };
        if ($limit <= 0) {
            return true;
        }
        return (float) $needed <= (float) $limit * self::MEMORY_SHARE - (float) memory_get_usage(true);
    }

    /** Where the private originals live: outside the web root and never reachable by any address. */
    public static function originalsDir(): string
    {
        return PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'noticeboard-originals';
    }

    /** The private original of a served file: the same name in the private folder, whatever its type. */
    public static function originalPathFor(string $storedName): string
    {
        return self::originalsDir() . DIRECTORY_SEPARATOR . basename($storedName);
    }

    /**
     * Make the clean copy of an uploaded picture.
     *
     * @return array{status:string, bytes:?string, resized:bool, reason:string}
     *         `status` is CLEANED (`bytes` is the clean picture) or UNTOUCHED (`bytes` null: serve the file as sent,
     *         `reason` says why in plain words).
     */
    public static function clean(string $path, string $mime): array
    {
        $left = static fn (string $why): array => ['status' => self::UNTOUCHED, 'bytes' => null, 'resized' => false, 'reason' => $why];

        if (str_starts_with($mime, 'video/') === true) {
            return $left('A video is stored as it was sent.');
        }
        if ($mime === 'image/gif') {
            return $left('A GIF is stored as it was sent, to keep its animation.');
        }
        if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) === false) {
            return $left('This kind of picture is stored as it was sent.');
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            return $left('The picture could not be read, so it was stored as sent.');
        }
        // A JPEG that cannot be opened here (too big for this server, or no GD) still has its hidden details
        // left out, without decoding it; it is then not made smaller. Anything else is left as sent.
        $orStrip = static function (string $why) use ($left, $mime, $bytes): array {
            $plain = $mime === 'image/jpeg' ? self::stripJpeg($bytes) : null;
            return $plain === null ? $left($why) : ['status' => self::CLEANED, 'bytes' => $plain, 'resized' => false, 'reason' => ''];
        };
        if (function_exists('imagecreatefromstring') === false) {
            return $orStrip('This server has no picture library (GD), so the picture was stored as sent: its hidden details were not removed.');
        }
        if ($mime === 'image/webp' && (str_contains(substr($bytes, 0, 4096), 'ANIM') === true)) {
            return $left('An animated picture is stored as it was sent, to keep its animation.');
        }
        $size = @getimagesizefromstring($bytes);
        if ($size === false) {
            return $left('The picture could not be read, so it was stored as sent.');
        }
        [$w, $h] = [(int) $size[0], (int) $size[1]];
        if ($w <= 0 || $h <= 0 || $w * $h > self::MAX_PIXELS) {
            return $orStrip('The picture is too large to process on this server, so it was stored as sent: its hidden details were not removed.');
        }
        // 🔄 A JPEG's "which way up" mark is read BEFORE the picture is opened, because turning needs a second copy.
        $turn = 1;
        if ($mime === 'image/jpeg') {
            if (function_exists('exif_read_data') === true) {
                $exif = @exif_read_data($path);
                $turn = is_array($exif) === true ? (int) ($exif['Orientation'] ?? 1) : 1;
            } else {
                // Without it a phone photo taken upright would be saved on its side.
                $turn = self::orientationFromBytes($bytes);
            }
        }
        if (self::memoryAllows(self::neededBytes($w, $h, $turn)) === false) {
            return $orStrip('The picture is too large for this server\'s memory to process, so it was stored as sent: its hidden details were not removed.');
        }
        if ($mime === 'image/webp' && function_exists('imagewebp') === false) {
            return $left('This server cannot write WebP pictures, so it was stored as sent: its hidden details were not removed.');
        }

        $img = @imagecreatefromstring($bytes);
        if ($img === false) {
            return $left('The picture could not be decoded, so it was stored as sent: its hidden details were not removed.');
        }

        $resized = false;
        if (max($w, $h) > self::MAX_EDGE) {
            $scale = self::MAX_EDGE / max($w, $h);
            $nw    = max(1, (int) round($w * $scale));
            $nh    = max(1, (int) round($h * $scale));
            $small = self::scaled($img, $nw, $nh);
            if ($small === false) {
                return $orStrip('The picture could not be shrunk, so it was stored as sent: its hidden details were not removed.');
            }
            $img     = $small;
            $resized = true;
        }
        // Turned AFTER shrinking, so the second copy is of the small picture.
        if ($mime === 'image/jpeg') {
            $img = self::orient($img, $turn);
        }

        if ($mime !== 'image/jpeg') {
            imagealphablending($img, false);
            imagesavealpha($img, true);
        }
        ob_start();
        $ok = match ($mime) {
            'image/jpeg' => imagejpeg($img, null, 90),
            'image/png'  => imagepng($img),
            default      => imagewebp($img, null, 90),
        };
        $out = (string) ob_get_clean();
        if ($ok === false || $out === '') {
            return $left('The picture could not be re-saved, so it was stored as sent: its hidden details were not removed.');
        }

        return ['status' => self::CLEANED, 'bytes' => $out, 'resized' => $resized, 'reason' => ''];
    }

    /**
     * Put an uploaded file where it is served from, cleaned where that can be done, and keep the original
     * privately. The ONE place upload.php does this, so a test can drive it without a web request.
     *
     * With a clean copy: the original goes to `originalPathFor()` (never served) and the clean copy to `$dest`.
     * Without one: the file goes to `$dest` exactly as sent and there is no separate original.
     *
     * @param bool $fromUpload True for a file PHP received in a request (moved with `move_uploaded_file()`);
     *                         false for a file already on disk (a test), which is copied.
     *
     * @return array{ok:bool, status:string, resized:bool, reason:string, size:int}
     *         `size` is the size of the file now at `$dest`. `ok` false: nothing is left behind.
     */
    public static function persist(string $tmp, string $dest, string $mime, bool $fromUpload = true): array
    {
        $move = static fn (string $to): bool => $fromUpload === true ? @move_uploaded_file($tmp, $to) : @copy($tmp, $to);
        $res  = self::clean($tmp, $mime);
        if ($res['status'] === self::CLEANED && $res['bytes'] !== null) {
            $orig = self::originalPathFor(basename($dest));
            if (is_dir(dirname($orig)) === false) {
                @mkdir(dirname($orig), 0750, true);
            }
            if ($move($orig) === false) {
                return ['ok' => false, 'status' => $res['status'], 'resized' => false, 'reason' => '', 'size' => 0];
            }
            @chmod($orig, 0640);
            if (@file_put_contents($dest, $res['bytes']) !== strlen($res['bytes'])) {
                @unlink($dest);
                @unlink($orig);
                return ['ok' => false, 'status' => $res['status'], 'resized' => false, 'reason' => '', 'size' => 0];
            }
            return ['ok' => true, 'status' => self::CLEANED, 'resized' => $res['resized'], 'reason' => '', 'size' => strlen($res['bytes'])];
        }
        if ($move($dest) === false) {
            return ['ok' => false, 'status' => $res['status'], 'resized' => false, 'reason' => $res['reason'], 'size' => 0];
        }

        return ['ok' => true, 'status' => self::UNTOUCHED, 'resized' => false, 'reason' => $res['reason'], 'size' => (int) @filesize($dest)];
    }

    /** Turn a picture the way its "which way up" mark says (values 2 to 8 of the standard). */
    private static function orient(\GdImage $img, int $o): \GdImage
    {
        switch ($o) {
            case 2: imageflip($img, IMG_FLIP_HORIZONTAL); break;
            case 3: $img = imagerotate($img, 180, 0) ?: $img; break;
            case 4: imageflip($img, IMG_FLIP_VERTICAL); break;
            case 5: imageflip($img, IMG_FLIP_HORIZONTAL); $img = imagerotate($img, 90, 0) ?: $img; break;
            case 6: $img = imagerotate($img, -90, 0) ?: $img; break;
            case 7: imageflip($img, IMG_FLIP_HORIZONTAL); $img = imagerotate($img, -90, 0) ?: $img; break;
            case 8: $img = imagerotate($img, 90, 0) ?: $img; break;
        }
        return $img;
    }

    /**
     * The picture at a new size, with its see-through parts still see-through. `imagescale()` loses them: a
     * see-through PNG came out solid black (measured with GD 2.3.3), so it is copied onto a clear canvas
     * instead. A palette (8-bit) picture is made full colour first.
     */
    public static function scaled(\GdImage $img, int $w, int $h): \GdImage|false
    {
        imagepalettetotruecolor($img);
        $canvas = imagecreatetruecolor($w, $h);
        if ($canvas === false) {
            return false;
        }
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        // Not imagefill(): a flood fill takes about 4 bytes of work space for every
        // pixel, which neededBytes() does not count, and it crashed a 64 MB server.
        imagefilledrectangle($canvas, 0, 0, $w - 1, $h - 1, imagecolorallocatealpha($canvas, 0, 0, 0, 127));

        return imagecopyresampled($canvas, $img, 0, 0, 0, 0, $w, $h, imagesx($img), imagesy($img)) === true ? $canvas : false;
    }

    /** The same mark, found in a whole JPEG: the blocks before the picture data are walked for the EXIF one. */
    private static function orientationFromBytes(string $jpeg): int
    {
        $len = strlen($jpeg);
        for ($p = 2; $p + 4 <= $len && $jpeg[$p] === "\xFF";) {
            $m = ord($jpeg[$p + 1]);
            $n = (int) unpack('n', $jpeg, $p + 2)[1];
            if ($m === 0xDA || $n < 2) {
                break;
            }
            if ($m === 0xE1 && substr($jpeg, $p + 4, 6) === "Exif\0\0") {
                return self::jpegOrientation(substr($jpeg, $p + 4, $n - 2));
            }
            $p += 2 + $n;
        }
        return 1;
    }

    /** Which way up (1-8) from the JPEG's own EXIF block, read without the exif extension; 1 when absent or unreadable. */
    private static function jpegOrientation(string $app1): int
    {
        if (str_starts_with($app1, "Exif\0\0") === false || strlen($app1) < 20) { return 1; }
        $t  = substr($app1, 6);
        $le = str_starts_with($t, "II*\0");
        if ($le === false && str_starts_with($t, "MM\0*") === false) { return 1; }
        $u16 = static fn (int $o): int => $o >= 0 && $o + 2 <= strlen($t) ? (int) unpack($le ? 'v' : 'n', $t, $o)[1] : 0;
        $u32 = static fn (int $o): int => $o >= 0 && $o + 4 <= strlen($t) ? (int) unpack($le ? 'V' : 'N', $t, $o)[1] : 0;
        $ifd = $u32(4);
        for ($i = 0, $n = min($u16($ifd), 200); $i < $n; $i++) {
            $e = $ifd + 2 + $i * 12;
            if ($u16($e) === 0x0112) { $v = $u16($e + 8); return $v >= 1 && $v <= 8 ? $v : 1; }
        }
        return 1;
    }

    /**
     * The same JPEG picture with every hidden detail left out, WITHOUT decoding it. Null when the file is not
     * exactly what a JPEG should be (then the caller refuses it). An allow-list: what is not named is dropped.
     */
    private static function stripJpeg(string $in): ?string
    {
        $len = strlen($in);
        if ($len < 4 || substr($in, 0, 2) !== "\xFF\xD8") { return null; }
        $head = ''; $body = ''; $turn = 1; $sof = false; $sos = false; $p = 2;
        while ($p < $len) {
            if ($in[$p] !== "\xFF") { return null; }
            while ($p < $len && $in[$p] === "\xFF") { $p++; }
            if ($p >= $len) { return null; }
            $m = ord($in[$p++]);
            if ($m === 0xD9) {                                   // end of picture: nothing after it is kept (motion
                if ($sof === false || $sos === false) { return null; }    // photos and depth maps are glued on there)
                $exif = $turn === 1 ? '' : "\xFF\xE1" . pack('n', 34) . "Exif\0\0MM\0*" . pack('N', 8)
                    . pack('nnnNnnN', 1, 0x0112, 3, 1, $turn, 0, 0);
                return "\xFF\xD8" . $head . $exif . $body . "\xFF\xD9";
            }
            if ($m === 0x00 || $m === 0x01 || ($m >= 0xD0 && $m <= 0xD8) || $p + 2 > $len) { return null; }
            $n = (int) unpack('n', $in, $p)[1];
            if ($n < 2 || $p + $n > $len) { return null; }
            $data = substr($in, $p + 2, $n - 2);
            $p   += $n;
            $seg  = "\xFF" . chr($m) . pack('n', $n) . $data;
            if ($m === 0xE0 && str_starts_with($data, "JFIF\0") === true && strlen($data) >= 14) {
                $head = "\xFF\xE0" . pack('n', 16) . substr($data, 0, 12) . "\0\0";              // without its thumbnail
            } elseif ($m === 0xE1) {
                if ($turn === 1) { $turn = self::jpegOrientation($data); }
            } elseif (($m === 0xE2 && str_starts_with($data, "ICC_PROFILE\0") === true)
                || ($m === 0xEE && str_starts_with($data, 'Adobe') === true)
                || in_array($m, [0xDB, 0xC4, 0xCC, 0xDC, 0xDD], true) === true) {
                $body .= $seg;                                                                    // colours and tables
            } elseif ($m >= 0xC0 && $m <= 0xCF && $m !== 0xC8) {
                if ($sof === true) { return null; }
                $sof = true; $body .= $seg;
            } elseif ($m === 0xDA) {
                if ($sof === false) { return null; }
                $sos = true; $from = $p;
                while (true) {                                                                    // the picture data itself
                    $f = strpos($in, "\xFF", $p);
                    if ($f === false || $f + 1 >= $len) { return null; }
                    $b = ord($in[$f + 1]);
                    if ($b === 0x00 || ($b >= 0xD0 && $b <= 0xD7)) { $p = $f + 2; continue; }
                    $p = $f; break;
                }
                $body .= $seg . substr($in, $from, $p - $from);
            } elseif (($m >= 0xE0 && $m <= 0xEF) || $m === 0xFE) {
                continue;                                                                         // everything else: dropped
            } else { return null; }
        }
        return null;
    }
}
