<?php
// Path: web/_core/ukgov/src/GovUkSearch.php
/**
 * -----------------------------------------------------------------------------
 * GovUkSearch — find a GOV.UK page by its words 🔎
 * -----------------------------------------------------------------------------
 * Asks GOV.UK's search service for pages matching some words an administrator
 * typed (to find, say, the Gift Aid or DBS page to link to).
 *
 * WHAT LEAVES THE PORTAL: those words, and nothing else. No key. The page
 * that offers the box says "do not type anybody's name"; this class cannot
 * know whether somebody did, which is why it is only ever asked by a button an
 * administrator presses, never in the background. Words that are empty, too
 * long, not valid text or hold a control character are refused before any
 * request is made. The service's guide states no rate limit, and it refuses
 * a question it does not recognise with an HTTP 422 (read as `not-valid`).
 *
 * WHAT COMES BACK. For each hit: title, a short description, the date GOV.UK
 * gives, and the page's PATH (never a full address). TEXT ONLY: a title with
 * `<script>` in it is returned as that text, for whatever shows it to escape.
 * A hit whose link is not a safe GOV.UK path (it names another website, or
 * holds a `//`, `..`, `?`, `\` or `%`) is DROPPED, and counted in `dropped`,
 * never shown as a link. The count is how an administrator would learn of it.
 *
 * @package   MWBM\UkServices
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace MWBM\UkServices;

use MWBM\Connections\Fetcher;
use MWBM\Connections\Outcome;
use MWBM\Connections\Reading;

final class GovUkSearch
{
    /** The one fixed address (the question is added to it). */
    public const ADDRESS = 'https://www.gov.uk/api/search.json';

    public const MAX_BYTES = 1048576;
    public const SECONDS = 15;
    public const REDIRECTS = 2;

    /** The longest search words accepted, and the most hits asked for. */
    public const MAX_WORDS = 100;
    public const MAX_HITS = 20;

    public function __construct(private readonly Fetcher $fetcher)
    {
    }

    /**
     * Search.
     *
     * @return Outcome On success `['hits' => list<array{title,description,path,when}>, 'dropped' => int]`.
     */
    public function find(string $words, int $howMany = 10): Outcome
    {
        $clean = trim($words);
        if ($clean === '' || mb_strlen($clean) > self::MAX_WORDS || mb_check_encoding($clean, 'UTF-8') !== true || preg_match('/[\x00-\x1F\x7F]/', $clean) === 1) {
            return Outcome::failed(Outcome::NOT_VALID);
        }
        $count = max(1, min(self::MAX_HITS, $howMany));
        $address = self::ADDRESS . '?' . http_build_query(['q' => $clean, 'count' => $count], '', '&', PHP_QUERY_RFC3986);
        $got = Reading::body($this->fetcher, $address, self::MAX_BYTES, self::SECONDS, self::REDIRECTS);
        if ($got->ok !== true) {
            return $got;
        }

        return self::parse((string) $got->data);
    }

    /** Test the connection with a fixed plain word. */
    public function test(): Outcome
    {
        $outcome = $this->find('tax', 1);

        return $outcome->ok === true ? Outcome::success(null) : $outcome;
    }

    /**
     * Read the answer. Can be tested alone.
     *
     * @return Outcome On success `['hits' => list<array{title:string,description:string,path:string,when:string}>, 'dropped' => int]`.
     */
    public static function parse(string $json): Outcome
    {
        $data = Reading::json($json);
        if ($data === null || is_array($data['results'] ?? null) !== true || array_is_list($data['results']) !== true) {
            return Outcome::failed(Outcome::NOT_UNDERSTOOD);
        }
        $hits = [];
        $dropped = 0;
        foreach ($data['results'] as $hit) {
            if (is_array($hit) !== true) {
                return Outcome::failed(Outcome::NOT_UNDERSTOOD);
            }
            $title = Reading::plainText($hit['title'] ?? null, 300);
            if (GovUkPath::isSafe($hit['link'] ?? null) !== true || $title === '') {
                $dropped++;
                continue;
            }
            $when = $hit['public_timestamp'] ?? '';
            $hits[] = [
                'title'       => $title,
                'description' => Reading::plainText($hit['description'] ?? null, 500),
                'path'        => (string) $hit['link'],
                'when'        => is_string($when) === true && preg_match('/^\d{4}-\d{2}-\d{2}T[0-9:.+Z-]{4,32}\z/', $when) === 1 ? $when : '',
            ];
        }

        return Outcome::success(['hits' => $hits, 'dropped' => $dropped]);
    }
}
