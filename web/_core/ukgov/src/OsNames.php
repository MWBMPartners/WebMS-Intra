<?php
// Path: web/_core/ukgov/src/OsNames.php
/**
 * -----------------------------------------------------------------------------
 * OsNames — which nation is a postcode in? (Ordnance Survey place names) 📍
 * -----------------------------------------------------------------------------
 * Asks Ordnance Survey's free place-name service about ONE full postcode and
 * says which nation of Great Britain it is in. The first help for "suggest my
 * nation".
 *
 * WHAT LEAVES THE PORTAL: the postcode, and the key (inside the address, which
 * is how the service takes it). NOTHING else: no name, no house, no street. A
 * text that is not a full UK postcode is refused before any request is made.
 *
 * LIMITS TO BE HONEST ABOUT: Great Britain only, so a Northern Ireland (BT)
 * postcode is not found and the caller should not ask. The key is free but
 * needed. A key works only for services added to its project.
 *
 * NO REDIRECTS ARE FOLLOWED: the key is in the address, and a redirect would
 * carry it to wherever it pointed.
 *
 * THE KEY. Handed in as an argument marked sensitive, used to build the
 * address, and never stored, returned, or put in a message or an outcome.
 *
 * THE SHAPE OF THE ANSWER IS HAND-READ, NOT SEEN. The fixtures this is tested
 * with are hand-made from the service's documented fields (`results[]` holding
 * `GAZETTEER_ENTRY` with `NAME1`, `LOCAL_TYPE` and `COUNTRY`); the plan's
 * "Gate 0" is saving one real answer. If the real one differs, this reader
 * says `not-understood` rather than guessing.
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

final class OsNames
{
    /** The one fixed address (the question is added to it). */
    public const ADDRESS = 'https://api.os.uk/search/names/v1/find';

    public const MAX_BYTES = 262144;
    public const SECONDS = 8;

    public function __construct(private readonly Fetcher $fetcher)
    {
    }

    /**
     * Which nation is this postcode in?
     *
     * @return Outcome On success its data is `['nation' => <a Nation word>]`.
     */
    public function nationOf(string $postcode, #[\SensitiveParameter] string $key): Outcome
    {
        $standard = Postcode::normalise($postcode);
        if ($standard === null) {
            return Outcome::failed(Outcome::NOT_VALID);
        }
        $checkedKey = OsKeyText::check($key);
        if ($checkedKey !== null) {
            return $checkedKey;
        }
        $address = self::ADDRESS . '?query=' . rawurlencode($standard) . '&maxresults=10&key=' . rawurlencode($key);
        $got = Reading::body($this->fetcher, $address, self::MAX_BYTES, self::SECONDS, 0);
        if ($got->ok !== true) {
            return $got;
        }

        return self::parse((string) $got->data, $standard);
    }

    /** Test the connection with the fixed public example postcode, never the organisation's own. */
    public function test(#[\SensitiveParameter] string $key): Outcome
    {
        return $this->nationOf(Postcode::EXAMPLE, $key);
    }

    /**
     * Read the answer. Only an entry that is a postcode AND is the one asked
     * about counts (a place name that happens to match the words does not).
     * Can be tested alone.
     *
     * @return Outcome On success `['nation' => <a Nation word>]`.
     */
    public static function parse(string $json, string $postcode): Outcome
    {
        $data = Reading::json($json);
        $asked = Postcode::normalise($postcode);
        if ($data === null || $asked === null || is_array($data['header'] ?? null) !== true) {
            return Outcome::failed(Outcome::NOT_UNDERSTOOD);
        }
        $results = $data['results'] ?? [];
        if (is_array($results) !== true || array_is_list($results) !== true) {
            return Outcome::failed(Outcome::NOT_UNDERSTOOD);
        }
        $nations = [];
        foreach ($results as $result) {
            $entry = is_array($result) === true ? ($result['GAZETTEER_ENTRY'] ?? null) : null;
            if (is_array($entry) !== true) {
                return Outcome::failed(Outcome::NOT_UNDERSTOOD);
            }
            $isThePostcode = ($entry['LOCAL_TYPE'] ?? null) === 'Postcode'
                && is_string($entry['NAME1'] ?? null) === true
                && Postcode::normalise($entry['NAME1']) === $asked;
            if ($isThePostcode !== true) {
                continue;
            }
            $nation = Nation::fromName($entry['COUNTRY'] ?? null);
            if ($nation === null) {
                // A country the reader has no word for: refuse, never guess.
                return Outcome::failed(Outcome::NOT_UNDERSTOOD);
            }
            $nations[] = $nation;
        }

        return Outcome::success(['nation' => Nation::together($nations)]);
    }
}
