<?php
// Path: _core/VideoMetadata.php
/**
 * -----------------------------------------------------------------------------
 * VideoMetadata — what a video file says about where and when it was filmed (#1257, B6)
 * -----------------------------------------------------------------------------
 * A video filmed on a phone often carries the place it was filmed, the moment, and the phone's make and model. The portal stores a
 * member's video exactly as sent (D-283), so those details go public when a manager approves the notice. This class lets the manager
 * SEE them first. It only READS; it never changes or removes anything.
 *
 * Plain PHP, no outside program (shared hosting has none): it walks the "atoms" of an MP4 / MOV file, which are chunks that start with
 * a four-byte size and a four-byte name.
 *
 * What it understands (and so what "no hidden details found" really means):
 *   - MP4 and MOV (ISO base media files): the `mvhd` header (creation time, length), the old-style `udta` atoms `©xyz` (place), the 3GPP `loci` (place),
 *     `©mak` (make) and `©mod` (model), and Apple's `meta` / `keys` / `ilst` form (`com.apple.quicktime.location.ISO6709`,
 *     `.make`, `.model`, `.creationdate`).
 *   - WebM and anything else: NOT read. The answer says so; it is never "none exist".
 * A place stored some other way (inside a separate track, or a maker's own atom) is not seen, so an empty result means "none were
 * read", never "none exist".
 *
 * Hard bounds, because the file comes from a stranger: at most 64 top-level atoms are stepped over with `fseek` (the file is never
 * read whole, and a 5 GB file costs the same as a 5 KB one); only the `moov` atom is read into memory, and only when it is no bigger
 * than MOOV_MAX_BYTES; inside it the walk is at most MAX_DEPTH deep and MAX_BOXES atoms long; an atom whose size runs past its
 * parent, or is smaller than its own header, stops that walk. NEVER THROWS: any fault comes back as `readable` = false.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class VideoMetadata
{
    /** The most of a file's `moov` atom that is read into memory (phone videos: well under 1 MB). */
    public const MOOV_MAX_BYTES = 4194304;
    /** The most top-level atoms stepped over. */
    public const MAX_TOP_ATOMS = 64;
    /** The deepest nesting walked inside `moov`. */
    public const MAX_DEPTH = 6;
    /** The most atoms looked at inside `moov`. */
    public const MAX_BOXES = 2000;

    /** Seconds between 1904-01-01 (the MP4 clock's zero) and 1970-01-01. */
    private const EPOCH_1904 = 2082844800;

    /**
     * Read one file.
     *
     * @return array{readable:bool, format:string, reason:string, hasLocation:bool, latitude:?float, longitude:?float,
     *               createdAt:?string, durationSeconds:?float, make:?string, model:?string}
     */
    public static function read(string $path): array
    {
        $none = [
            'readable' => false, 'format' => 'unknown', 'reason' => '', 'hasLocation' => false, 'latitude' => null, 'longitude' => null,
            'createdAt' => null, 'durationSeconds' => null, 'make' => null, 'model' => null,
        ];
        try {
            return self::readInner($path, $none);
        } catch (\Throwable $e) {
            $none['reason'] = 'The file could not be read.';

            return $none;
        }
    }

    /**
     * @param array<string,mixed> $none
     * @return array<string,mixed>
     */
    private static function readInner(string $path, array $none): array
    {
        $size = @filesize($path);
        $fh   = $size === false || $size < 12 ? false : @fopen($path, 'rb');
        if ($fh === false) {
            $none['reason'] = 'The file could not be opened.';

            return $none;
        }
        try {
            $head = (string) fread($fh, 12);
            if (str_starts_with($head, "\x1A\x45\xDF\xA3") === true) {
                $none['format'] = 'webm';
                $none['reason'] = 'This kind of video (WebM) is not read for hidden details, so none were checked.';

                return $none;
            }
            if (substr($head, 4, 4) !== 'ftyp') {
                $none['reason'] = 'This is not a video type that is read for hidden details.';

                return $none;
            }
            $none['format'] = 'mp4';
            // 🔎 Step over the top-level atoms by seeking; read only `moov`.
            $pos = 0;
            $moov = null;
            for ($i = 0; $i < self::MAX_TOP_ATOMS && $pos + 8 <= $size; $i++) {
                fseek($fh, $pos);
                $h = (string) fread($fh, 16);
                if (strlen($h) < 8) {
                    break;
                }
                $len  = (int) unpack('N', substr($h, 0, 4))[1];
                $type = substr($h, 4, 4);
                $hdr  = 8;
                if ($len === 1) {
                    if (strlen($h) < 16) {
                        break;
                    }
                    $big = unpack('J', substr($h, 8, 8))[1];
                    if (is_int($big) === false || $big < 0) {
                        break;
                    }
                    $len = $big;
                    $hdr = 16;
                } elseif ($len === 0) {
                    $len = $size - $pos;
                }
                if ($len < $hdr) {
                    break;
                }
                if ($type === 'moov') {
                    if ($pos + $len > $size || $len - $hdr > self::MOOV_MAX_BYTES) {
                        $none['reason'] = 'The video\'s header section is cut short or unusually large, so it was not read.';

                        return $none;
                    }
                    fseek($fh, $pos + $hdr);
                    $moov = (string) fread($fh, $len - $hdr);
                    break;
                }
                $pos += $len;
            }
        } finally {
            fclose($fh);
        }
        if ($moov === null) {
            $none['reason'] = 'The video\'s header section was not found, so no hidden details could be read.';

            return $none;
        }
        $found = ['lat' => null, 'lon' => null, 'created' => null, 'createdText' => null, 'duration' => null, 'make' => null, 'model' => null];
        $count = 0;
        self::walk($moov, 0, strlen($moov), 0, $count, $found);

        $none['readable'] = true;
        if ($found['lat'] !== null && $found['lon'] !== null) {
            $none['hasLocation'] = true;
            $none['latitude']    = $found['lat'];
            $none['longitude']   = $found['lon'];
        }
        $none['createdAt']       = $found['createdText'] ?? $found['created'];
        $none['durationSeconds'] = $found['duration'];
        $none['make']            = $found['make'];
        $none['model']           = $found['model'];

        return $none;
    }

    /**
     * Walk the atoms of `$b` between `$from` and `$to`, filling `$found`. Never reads outside `[$from,$to)`.
     *
     * @param array<string,mixed> $found
     */
    private static function walk(string $b, int $from, int $to, int $depth, int &$count, array &$found): void
    {
        if ($depth > self::MAX_DEPTH) {
            return;
        }
        $pos = $from;
        while ($pos + 8 <= $to && $count < self::MAX_BOXES) {
            $count++;
            $len  = (int) unpack('N', substr($b, $pos, 4))[1];
            $type = substr($b, $pos + 4, 4);
            $hdr  = 8;
            if ($len === 1) {
                if ($pos + 16 > $to) {
                    return;
                }
                $big = unpack('J', substr($b, $pos + 8, 8))[1];
                if (is_int($big) === false || $big < 0) {
                    return;
                }
                $len = $big;
                $hdr = 16;
            } elseif ($len === 0) {
                $len = $to - $pos;
            }
            if ($len < $hdr || $pos + $len > $to) {
                return;     // 🛑 size smaller than its own header, or running past its parent (a 4 GB claim lands here)
            }
            $bodyFrom = $pos + $hdr;
            $bodyTo   = $pos + $len;
            switch ($type) {
                case 'mvhd':
                    self::mvhd($b, $bodyFrom, $bodyTo, $found);
                    break;
                case 'moov':
                case 'udta':
                case 'trak':
                    self::walk($b, $bodyFrom, $bodyTo, $depth + 1, $count, $found);
                    break;
                case 'meta':
                    self::meta($b, $bodyFrom, $bodyTo, $depth + 1, $count, $found);
                    break;
                case "\xA9xyz":
                    self::place(self::oldString($b, $bodyFrom, $bodyTo), $found);
                    break;
                case 'loci':
                    self::loci($b, $bodyFrom, $bodyTo, $found);
                    break;
                case "\xA9mak":
                    $found['make'] ??= self::clean(self::oldString($b, $bodyFrom, $bodyTo));
                    break;
                case "\xA9mod":
                    $found['model'] ??= self::clean(self::oldString($b, $bodyFrom, $bodyTo));
                    break;
            }
            $pos += $len;
        }
    }

    /** The movie header: creation time and length. @param array<string,mixed> $found */
    private static function mvhd(string $b, int $from, int $to, array &$found): void
    {
        if ($to - $from < 20) {
            return;
        }
        $version = ord($b[$from]);
        if ($version === 1) {
            if ($to - $from < 32) {
                return;
            }
            $created   = unpack('J', substr($b, $from + 4, 8))[1];
            $timescale = unpack('N', substr($b, $from + 20, 4))[1];
            $duration  = unpack('J', substr($b, $from + 24, 8))[1];
        } else {
            $created   = unpack('N', substr($b, $from + 4, 4))[1];
            $timescale = unpack('N', substr($b, $from + 12, 4))[1];
            $duration  = unpack('N', substr($b, $from + 16, 4))[1];
        }
        if (is_int($created) === true && $created > self::EPOCH_1904 && $created - self::EPOCH_1904 < 4102444800) {
            $found['created'] ??= gmdate('Y-m-d H:i', $created - self::EPOCH_1904) . ' UTC';
        }
        if (is_int($timescale) === true && $timescale > 0 && is_int($duration) === true && $duration >= 0 && $duration / $timescale < 10000000) {
            $found['duration'] ??= round($duration / $timescale, 1);
        }
    }

    /**
     * Apple's `meta` atom: `keys` names each item, `ilst` holds the values by number. QuickTime's own `meta` has no version/flags
     * word, MP4's does: told apart by whether the first four bytes are zero.
     *
     * @param array<string,mixed> $found
     */
    private static function meta(string $b, int $from, int $to, int $depth, int &$count, array &$found): void
    {
        if ($to - $from >= 4 && substr($b, $from, 4) === "\0\0\0\0") {
            $from += 4;
        }
        $keys = [];
        $ilst = null;
        $pos  = $from;
        $n    = 0;
        while ($pos + 8 <= $to && $n < 50 && $count < self::MAX_BOXES) {
            $n++;
            $count++;
            $len  = (int) unpack('N', substr($b, $pos, 4))[1];
            $type = substr($b, $pos + 4, 4);
            if ($len < 8 || $pos + $len > $to) {
                break;
            }
            if ($type === 'keys' && $len >= 16) {
                $entries = (int) unpack('N', substr($b, $pos + 12, 4))[1];
                $p = $pos + 16;
                for ($k = 1; $k <= min($entries, 100) && $p + 8 <= $pos + $len; $k++) {
                    $el = (int) unpack('N', substr($b, $p, 4))[1];
                    if ($el < 8 || $p + $el > $pos + $len) {
                        break;
                    }
                    $keys[$k] = substr($b, $p + 8, $el - 8);
                    $p += $el;
                }
            } elseif ($type === 'ilst') {
                $ilst = [$pos + 8, $pos + $len];
            }
            $pos += $len;
        }
        if ($ilst === null) {
            return;
        }
        $p = $ilst[0];
        $m = 0;
        while ($p + 8 <= $ilst[1] && $m < 100 && $count < self::MAX_BOXES) {
            $m++;
            $count++;
            $il = (int) unpack('N', substr($b, $p, 4))[1];
            if ($il < 8 || $p + $il > $ilst[1]) {
                break;
            }
            $name  = substr($b, $p + 4, 4);
            $value = self::dataValue($b, $p + 8, $p + $il);
            $key   = $keys[(int) unpack('N', $name)[1]] ?? null;
            if ($value !== null) {
                if ($key === 'com.apple.quicktime.location.ISO6709' || $name === "\xA9xyz") {
                    self::place($value, $found);
                } elseif ($key === 'com.apple.quicktime.make' || $name === "\xA9mak") {
                    $found['make'] ??= self::clean($value);
                } elseif ($key === 'com.apple.quicktime.model' || $name === "\xA9mod") {
                    $found['model'] ??= self::clean($value);
                } elseif ($key === 'com.apple.quicktime.creationdate'
                    && preg_match('/^(\d{4})-(\d\d)-(\d\d)T(\d\d):(\d\d):\d\d(Z|[+-]\d{4})?$/', $value, $d) === 1) {
                    $zone = $d[6] ?? '';
                    $found['createdText'] ??= $d[1] . '-' . $d[2] . '-' . $d[3] . ' ' . $d[4] . ':' . $d[5]
                        . ($zone === 'Z' ? ' UTC' : ($zone !== '' ? ' (UTC' . substr($zone, 0, 3) . ':' . substr($zone, 3) . ')' : ''));
                }
            }
            $p += $il;
        }
    }

    /** The text inside an `ilst` item's `data` atom (8 bytes: type and locale, then the value). */
    private static function dataValue(string $b, int $from, int $to): ?string
    {
        if ($from + 16 > $to || substr($b, $from + 4, 4) !== 'data') {
            return null;
        }
        $len = (int) unpack('N', substr($b, $from, 4))[1];
        if ($len < 16 || $from + $len > $to) {
            return null;
        }

        return substr($b, $from + 16, $len - 16);
    }

    /** An old-style `udta` text atom: two bytes of length, two of language, then the text. */
    private static function oldString(string $b, int $from, int $to): ?string
    {
        if ($to - $from < 4) {
            return null;
        }
        $n = (int) unpack('n', substr($b, $from, 2))[1];
        $n = min($n, $to - $from - 4);

        return $n > 0 ? substr($b, $from + 4, $n) : null;
    }

    /**
     * ISO 6709: `+51.5074-000.1278/` or `+51.5074-000.1278+012.000/`. Both numbers must be real and in range, or nothing is recorded.
     *
     * @param array<string,mixed> $found
     */
    private static function place(?string $text, array &$found): void
    {
        if ($text === null || $found['lat'] !== null) {
            return;
        }
        if (preg_match('/^([+-]\d{1,3}(?:\.\d{1,10})?)([+-]\d{1,3}(?:\.\d{1,10})?)(?:[+-]\d+(?:\.\d+)?)?(?:CRS\w*)?\/?$/', trim($text), $m) !== 1) {
            return;
        }
        $lat = (float) $m[1];
        $lon = (float) $m[2];
        if (is_finite($lat) === false || is_finite($lon) === false || abs($lat) > 90.0 || abs($lon) > 180.0) {
            return;
        }
        $found['lat'] = $lat;
        $found['lon'] = $lon;
    }

    /**
     * The 3GPP location atom `loci` (inside `udta`): version and flags (4 bytes), language (2), a place NAME ending in a zero byte
     * (or two, if it starts with a UTF-16 byte-order mark), one role byte, then longitude and latitude as signed 16.16 fixed-point
     * numbers. Only the two numbers are used. Anything short, out of range or malformed records nothing.
     *
     * @param array<string,mixed> $found
     */
    private static function loci(string $b, int $from, int $to, array &$found): void
    {
        if ($found['lat'] !== null || $to - $from < 6 + 1 + 1 + 8) {
            return;
        }
        $p = $from + 6;
        if (substr($b, $p, 2) === "\xFE\xFF" || substr($b, $p, 2) === "\xFF\xFE") {
            while ($p + 2 <= $to && substr($b, $p, 2) !== "\0\0") {
                $p += 2;
            }
            $p += 2;
        } else {
            while ($p < $to && $b[$p] !== "\0") {
                $p++;
            }
            $p += 1;
        }
        $p += 1;   // the role byte
        if ($p + 8 > $to) {
            return;
        }
        $lon = (int) unpack('l', pack('l', (int) unpack('N', substr($b, $p, 4))[1]))[1] / 65536.0;
        $lat = (int) unpack('l', pack('l', (int) unpack('N', substr($b, $p + 4, 4))[1]))[1] / 65536.0;
        if (abs($lat) > 90.0 || abs($lon) > 180.0 || ($lat === 0.0 && $lon === 0.0)) {
            return;
        }
        $found['lat'] = round($lat, 5);
        $found['lon'] = round($lon, 5);
    }

    /** A make or model: printable characters only, at most 60, or null. */
    private static function clean(?string $s): ?string
    {
        if ($s === null) {
            return null;
        }
        $s = trim((string) preg_replace('/[^\x20-\x7E]/', '', $s));

        return $s === '' ? null : substr($s, 0, 60);
    }
}
