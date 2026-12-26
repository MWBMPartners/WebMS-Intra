<?php
// Path: web/_core/connections/src/Reading.php
/**
 * -----------------------------------------------------------------------------
 * Reading — the shared rules for fetching and reading an answer 📖
 * -----------------------------------------------------------------------------
 * The general part of "ask a service and read what it says", written once so
 * every connection reads the same way:
 *
 *   `body()`       ask the fetcher and turn every way it can go wrong into one
 *                  fixed word (`Outcome`), or give back the body text;
 *   `json()`       read JSON safely: it must be valid, an object or a list (not
 *                  a bare number or word), and not nested absurdly deep;
 *   `plainText()`  take a piece of text from an answer as PLAIN text: control
 *                  characters out, length capped, never HTML;
 *   `isRealDay()`  a real calendar day written YYYY-MM-DD.
 *
 * REFUSE WHEN UNSURE. An answer that is cut off, is not JSON, or lacks a field
 * the reader needs is `not-understood`, never a half answer.
 *
 * WHAT HAPPENS TO A THROWN ERROR. If the application's fetcher throws, the
 * message is NOT read: it may hold the address, and the address may hold a
 * key. The result is `unreachable`.
 *
 * @package   MWBM\Connections
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace MWBM\Connections;

final class Reading
{
    /**
     * How deeply an answer may nest. It was 12, chosen from hand-made answers; the
     * real GOV.UK content answer for /bank-holidays nests 15 deep, so it was
     * refused as "not understood" (Gate 0, 25 December 2026, #1272).
     */
    private const MAX_DEPTH = 32;

    /**
     * Ask for an address; give back the body as the data of a successful
     * outcome, or the one word that says why not.
     *
     * The address is passed to the fetcher and then forgotten: nothing here
     * keeps it, and no outcome can hold it.
     */
    public static function body(Fetcher $fetcher, string $address, int $maxBytes, int $seconds, int $redirects): Outcome
    {
        try {
            $answer = $fetcher->get($address, $maxBytes, $seconds, $redirects);
        } catch (\Throwable $ignored) {
            // Deliberately not read: see the note at the top.
            return Outcome::failed(Outcome::UNREACHABLE);
        }
        $failure = self::failureOf($answer);
        if ($failure !== null) {
            return $failure;
        }
        if (strlen($answer->body) > $maxBytes || mb_check_encoding($answer->body, 'UTF-8') !== true || trim($answer->body) === '') {
            return Outcome::failed(Outcome::NOT_UNDERSTOOD);
        }

        return Outcome::success($answer->body);
    }

    /** The failure an answer stands for, or null for a good (HTTP 200) answer. */
    public static function failureOf(Answer $answer): ?Outcome
    {
        if ($answer->status === 0) {
            return match ($answer->reason) {
                'too-slow' => Outcome::failed(Outcome::TOO_SLOW),
                'too-big'  => Outcome::failed(Outcome::NOT_UNDERSTOOD),
                default    => Outcome::failed(Outcome::UNREACHABLE),
            };
        }
        if ($answer->status === 200) {
            return null;
        }

        return match (true) {
            $answer->status === 401, $answer->status === 403 => Outcome::failed(Outcome::KEY_REFUSED),
            $answer->status === 404, $answer->status === 410 => Outcome::failed(Outcome::NOT_FOUND),
            // GOV.UK's search refuses a question it does not recognise with 422.
            $answer->status === 400, $answer->status === 422 => Outcome::failed(Outcome::NOT_VALID),
            $answer->status === 429 => Outcome::failed(Outcome::TOO_MANY),
            $answer->status >= 500 && $answer->status <= 599 => Outcome::failed(Outcome::UNREACHABLE),
            default => Outcome::failed(Outcome::NOT_UNDERSTOOD),
        };
    }

    /**
     * Read JSON text. Null unless it is valid and holds an object or a list.
     *
     * @return array<mixed>|null
     */
    public static function json(string $body): ?array
    {
        try {
            $data = json_decode($body, true, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
        } catch (\Throwable $ignored) {
            return null;
        }

        return is_array($data) === true ? $data : null;
    }

    /**
     * A piece of an answer as plain text: not a string gives '', control
     * characters (and so any chance of a line break in a header) become a
     * space, the text is trimmed and cut to `$max` characters. Angle brackets
     * are left as they are: this is TEXT, and whatever shows it must escape it.
     */
    public static function plainText(mixed $value, int $max): string
    {
        if (is_string($value) !== true || mb_check_encoding($value, 'UTF-8') !== true) {
            return '';
        }
        $clean = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);

        return mb_substr(trim((string) $clean), 0, $max);
    }

    /** A real calendar day written YYYY-MM-DD (text only: no moment is built). */
    public static function isRealDay(string $text): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $text, $found) !== 1) {
            return false;
        }

        return checkdate((int) $found[2], (int) $found[3], (int) $found[1]) === true && (int) $found[1] >= 1000;
    }
}
