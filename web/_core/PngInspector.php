<?php
// Path: _core/PngInspector.php
/**
 * -----------------------------------------------------------------------------
 * The ONE place a PNG or animated PNG (APNG) is recognised and checked 🖼️
 * -----------------------------------------------------------------------------
 * A logo that arrives as a PNG is READ chunk by chunk and WRITTEN BACK OUT as a
 * fresh file holding only the chunks that draw a picture. We do this ourselves
 * rather than through the GD library because GD re-encodes only the first
 * frame, which would silently throw the animation away.
 *
 * What it checks (anything wrong refuses the file with a plain reason):
 *   - the eight signature bytes; the file is trusted by its bytes, never by its
 *     name or the type a browser claims;
 *   - every chunk: a sane length, a four-letter name and a matching CRC;
 *   - IHDR first, IEND last and nothing after it, one acTL at most and before
 *     the first IDAT;
 *   - for an animation: the frame count in acTL equals the number of fcTL, the
 *     sequence numbers of fcTL and fdAT run 0, 1, 2 ... with no gap or repeat,
 *     every frame sits inside the picture, every frame after the default one
 *     has picture data;
 *   - size limits: MAX_DIMENSION on each side, MAX_FRAMES frames and
 *     MAX_DECODED_BYTES for the whole animation once opened out (width x
 *     height x 4 x frames), so a small file cannot turn into gigabytes in a
 *     browser. Each picture's compressed data is also opened here, capped at
 *     the size its header promises, which catches a "zip bomb" inside it.
 * What it throws away: everything that is not needed to draw (text, EXIF,
 * colour profile, timestamps, physical size, any unknown chunk that is
 * marked optional). An unknown chunk that is marked CRITICAL is a refusal.
 *
 * WHAT IT CANNOT DO: judge how the picture looks (flashing frames, offensive
 * content), and it does not check that the decoded pixel data is well formed
 * beyond its size; a browser's own decoder does that. A frame delay below 100 ms
 * is passed as it is (browsers raise very short delays themselves).
 *
 * It also makes the STILL picture used for people who ask for less motion: the
 * same file with the animation chunks removed, which every PNG reader shows as
 * the default image.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class PngInspector
{
    public const SIGNATURE = "\x89PNG\r\n\x1a\n";
    public const MAX_BYTES = 2097152;
    public const MAX_DIMENSION = 2048;
    public const MAX_FRAMES = 200;
    public const MAX_DECODED_BYTES = 67108864;

    /** Chunks that are kept (they matter for drawing). */
    private const KEEP = ['IHDR', 'PLTE', 'tRNS', 'IDAT', 'IEND', 'acTL', 'fcTL', 'fdAT', 'gAMA', 'cHRM', 'sRGB'];

    /** Does this look like a PNG? The one place the signature is tested. */
    public static function isPng(string $bytes): bool
    {
        return str_starts_with($bytes, self::SIGNATURE);
    }

    /**
     * @return array{ok:bool, why:?string, animated:bool, frames:int, width:int, height:int, clean:?string, still:?string}
     */
    public static function inspect(string $bytes): array
    {
        $no = static fn (string $why): array => ['ok' => false, 'why' => $why, 'animated' => false, 'frames' => 0, 'width' => 0, 'height' => 0, 'clean' => null, 'still' => null];

        if (strlen($bytes) > self::MAX_BYTES) {
            return $no('That picture is too big. A logo can be 2 MB at most.');
        }
        if (self::isPng($bytes) === false) {
            return $no('That file is not a PNG picture.');
        }
        $len = strlen($bytes);
        $pos = 8;
        $chunks = [];
        $sawEnd = false;
        while ($pos < $len) {
            if ($sawEnd === true) {
                return $no('That PNG has extra data after its end, so it was not accepted.');
            }
            if ($pos + 12 > $len) {
                return $no('That PNG is cut short or damaged.');
            }
            $size = unpack('N', substr($bytes, $pos, 4))[1];
            $type = substr($bytes, $pos + 4, 4);
            if ($size > $len || $pos + 12 + $size > $len || preg_match('/\A[A-Za-z]{4}\z/', $type) !== 1) {
                return $no('That PNG is cut short or damaged.');
            }
            $data = substr($bytes, $pos + 8, $size);
            $crc  = unpack('N', substr($bytes, $pos + 8 + $size, 4))[1];
            if ($crc !== (crc32($type . $data) & 0xFFFFFFFF)) {
                return $no('That PNG is damaged (a checksum does not match).');
            }
            if ($type === 'IEND') {
                $sawEnd = true;
            }
            $chunks[] = [$type, $data];
            $pos += 12 + $size;
        }
        if ($sawEnd === false || $chunks === [] || $chunks[0][0] !== 'IHDR' || strlen($chunks[0][1]) !== 13) {
            return $no('That PNG is incomplete or damaged.');
        }
        [$w, $h, $depth, $colour, , , $interlace] = self::header($chunks[0][1]);
        if ($w < 1 || $h < 1 || $w > self::MAX_DIMENSION || $h > self::MAX_DIMENSION) {
            return $no('That picture is too large. A logo can be ' . self::MAX_DIMENSION . ' pixels wide and tall at most.');
        }
        $channels = [0 => 1, 2 => 3, 3 => 1, 4 => 2, 6 => 4][$colour] ?? 0;
        if ($channels === 0 || in_array($depth, [1, 2, 4, 8, 16], true) === false) {
            return $no('That PNG has a colour format that is not allowed.');
        }
        $bitsPerPixel = $channels * $depth;

        // Order and animation checks.
        $seenIdat = false;
        $acTL = null;
        $fcTLs = [];           // list of [seq, w, h, x, y]
        $fdatPerFrame = [];    // frame index => concatenated data
        $idatData = '';
        $seq = -1;
        $frameIndex = -1;
        $firstFcTLBeforeIdat = false;
        $kept = [];
        foreach ($chunks as $i => [$type, $data]) {
            if ($i > 0 && $type === 'IHDR') {
                return $no('That PNG is damaged (two headers).');
            }
            if (in_array($type, self::KEEP, true) === false) {
                if (ctype_upper($type[0]) === true) {
                    return $no('That PNG holds a part this portal does not accept (' . $type . ').');
                }
                continue; // optional extra chunk: text, EXIF, profile, time, etc. Dropped.
            }
            if ($type === 'PLTE' && $seenIdat === true) {
                return $no('That PNG is damaged (colour table in the wrong place).');
            }
            if ($type === 'acTL') {
                if ($acTL !== null || $seenIdat === true || strlen($data) !== 8) {
                    return $no('That animated PNG is damaged (animation header in the wrong place).');
                }
                $u = unpack('Nframes/Nplays', $data);
                $acTL = $u['frames'];
                if ($acTL < 1 || $acTL > self::MAX_FRAMES) {
                    return $no('That animated PNG has too many frames. A logo animation can have ' . self::MAX_FRAMES . ' frames at most.');
                }
            } elseif ($type === 'fcTL') {
                if ($acTL === null || strlen($data) !== 26) {
                    return $no('That animated PNG is damaged (frame header without an animation header).');
                }
                $u = unpack('Nseq/Nfw/Nfh/Nfx/Nfy/ndelnum/ndelden/Cdispose/Cblend', $data);
                if ($u['seq'] !== $seq + 1) {
                    return $no('That animated PNG is damaged (frames are out of order).');
                }
                $seq = $u['seq'];
                if ($u['fw'] < 1 || $u['fh'] < 1 || $u['fx'] + $u['fw'] > $w || $u['fy'] + $u['fh'] > $h
                    || $u['dispose'] > 2 || $u['blend'] > 1) {
                    return $no('That animated PNG is damaged (a frame does not fit inside the picture).');
                }
                $fcTLs[] = [$u['fw'], $u['fh']];
                $frameIndex++;
                if ($seenIdat === false) {
                    $firstFcTLBeforeIdat = true;
                }
                if (count($fcTLs) > $acTL) {
                    return $no('That animated PNG is damaged (more frames than it says).');
                }
            } elseif ($type === 'fdAT') {
                if ($acTL === null || $frameIndex < 0 || strlen($data) < 5) {
                    return $no('That animated PNG is damaged (frame data in the wrong place).');
                }
                $s = unpack('N', substr($data, 0, 4))[1];
                if ($s !== $seq + 1) {
                    return $no('That animated PNG is damaged (frames are out of order).');
                }
                $seq = $s;
                $fdatPerFrame[$frameIndex] = ($fdatPerFrame[$frameIndex] ?? '') . substr($data, 4);
            } elseif ($type === 'IDAT') {
                $seenIdat = true;
                $idatData .= $data;
            }
            $kept[] = [$type, $data];
        }
        if ($idatData === '') {
            return $no('That PNG has no picture data.');
        }
        $animated = $acTL !== null;
        $frames   = $animated ? count($fcTLs) : 1;
        if ($animated === true) {
            if ($frames !== $acTL) {
                return $no('That animated PNG is damaged (the frame count does not match).');
            }
            // Frame 0 either uses IDAT (its fcTL came first) or is hidden and the
            // animation's frames all come from fdAT.
            for ($f = ($firstFcTLBeforeIdat ? 1 : 0); $f < $frames; $f++) {
                if (isset($fdatPerFrame[$f]) === false) {
                    return $no('That animated PNG is damaged (a frame has no picture data).');
                }
            }
        }
        if ($w * $h * 4 * max(1, $frames) > self::MAX_DECODED_BYTES) {
            return $no('That animation would use too much memory when opened (limit about 64 MB: reduce the size or the number of frames).');
        }
        // Open each picture's compressed data, never past the size its header allows.
        $bound = static function (int $fw, int $fh) use ($bitsPerPixel, $interlace): int {
            $row = intdiv($fw * $bitsPerPixel + 7, 8) + 1;

            return $fh * $row * ($interlace === 1 ? 2 : 1) + 64;
        };
        if (self::opensWithin($idatData, $bound($firstFcTLBeforeIdat ? $fcTLs[0][0] : $w, $firstFcTLBeforeIdat ? $fcTLs[0][1] : $h)) === false) {
            return $no('That PNG is damaged or hides far more data than its size says.');
        }
        foreach ($fdatPerFrame as $f => $blob) {
            if (self::opensWithin($blob, $bound($fcTLs[$f][0], $fcTLs[$f][1])) === false) {
                return $no('That animated PNG is damaged or hides far more data than its size says.');
            }
        }

        $build = static function (array $chunkList): string {
            $out = self::SIGNATURE;
            foreach ($chunkList as [$type, $data]) {
                $out .= pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data) & 0xFFFFFFFF);
            }

            return $out;
        };
        $still = null;
        if ($animated === true) {
            $still = $build(array_values(array_filter($kept, static fn (array $c): bool => in_array($c[0], ['acTL', 'fcTL', 'fdAT'], true) === false)));
        }

        return ['ok' => true, 'why' => null, 'animated' => $animated, 'frames' => $frames, 'width' => $w, 'height' => $h,
            'clean' => $build($kept), 'still' => $still];
    }

    /** @return list<int> width, height, depth, colour, compression, filter, interlace */
    private static function header(string $ihdr): array
    {
        $u = unpack('Nw/Nh/Cdepth/Ccolour/Ccomp/Cfilter/Cinterlace', $ihdr);

        return [$u['w'], $u['h'], $u['depth'], $u['colour'], $u['comp'], $u['filter'], $u['interlace']];
    }

    /** Does this zlib data open without going over $max bytes? */
    private static function opensWithin(string $zlib, int $max): bool
    {
        // The warning zlib_decode gives for bad data is turned into "false" here.
        $r = @zlib_decode($zlib, $max);

        return is_string($r);
    }
}
