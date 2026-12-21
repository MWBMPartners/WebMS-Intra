<?php
// Path: _core/ImageClean.php
/**
 * -----------------------------------------------------------------------------
 * Picture clean-up on upload 🧼 (#1257, item 14; D-279)
 * -----------------------------------------------------------------------------
 * A photo from a phone carries hidden details: where it was taken (GPS), the
 * phone's make, the time. A notice picture is shown to the public, so the copy
 * that is SERVED has all of that removed and is no bigger than 2000 pixels on
 * its longest side. The caller keeps the picture as it was sent, privately and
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
 *  - no GD, a type GD cannot read, a picture too big to open safely or one that
 *    will not decode: left as sent, WITH the reason, so nobody believes it was cleaned.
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
    /** The longest side, in pixels, of a served picture. */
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
    public const MEMORY_SHARE = 0.5;

    public const CLEANED   = 'cleaned';
    public const UNTOUCHED = 'untouched';

    /**
     * The estimated memory to open and clean a picture: five bytes a pixel, doubled when it must be turned
     * (a "which way up" mark of 3 or 5 to 8 makes a second copy of the whole picture).
     */
    public static function neededBytes(int $w, int $h, int $orientation): int
    {
        $copies = in_array($orientation, [3, 5, 6, 7, 8], true) === true ? 2 : 1;
        return $w * $h * self::BYTES_PER_PIXEL * $copies;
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
        if (function_exists('imagecreatefromstring') === false) {
            return $left('This server has no picture library (GD), so the picture was stored as sent: its hidden details were not removed.');
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            return $left('The picture could not be read, so it was stored as sent.');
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
            return $left('The picture is too large to process on this server, so it was stored as sent: its hidden details were not removed.');
        }
        // 🔄 A JPEG's "which way up" mark is read BEFORE the picture is opened, because turning needs a second copy.
        $turn = 1;
        if ($mime === 'image/jpeg' && function_exists('exif_read_data') === true) {
            $exif = @exif_read_data($path);
            $turn = is_array($exif) === true ? (int) ($exif['Orientation'] ?? 1) : 1;
        }
        if (self::memoryAllows(self::neededBytes($w, $h, $turn)) === false) {
            return $left('The picture is too large for this server\'s memory to process, so it was stored as sent: its hidden details were not removed.');
        }
        if ($mime === 'image/webp' && function_exists('imagewebp') === false) {
            return $left('This server cannot write WebP pictures, so it was stored as sent: its hidden details were not removed.');
        }

        $img = @imagecreatefromstring($bytes);
        if ($img === false) {
            return $left('The picture could not be decoded, so it was stored as sent: its hidden details were not removed.');
        }

        // 🔄 Apply the "which way up" mark now, because it is about to be removed.
        if ($mime === 'image/jpeg' && function_exists('exif_read_data') === true) {
            $img  = self::orient($img, $turn);
            $w    = imagesx($img);
            $h    = imagesy($img);
        }

        $resized = false;
        if (max($w, $h) > self::MAX_EDGE) {
            $scale = self::MAX_EDGE / max($w, $h);
            $nw    = max(1, (int) round($w * $scale));
            $nh    = max(1, (int) round($h * $scale));
            $small = imagescale($img, $nw, $nh);
            if ($small === false) {
                return $left('The picture could not be shrunk, so it was stored as sent: its hidden details were not removed.');
            }
            $img     = $small;
            $resized = true;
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
}
