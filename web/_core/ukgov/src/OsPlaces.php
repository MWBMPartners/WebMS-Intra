<?php
// Path: web/_core/ukgov/src/OsPlaces.php
/**
 * -----------------------------------------------------------------------------
 * OsPlaces — which nation is a postcode in? (Ordnance Survey addresses) 🏠
 * -----------------------------------------------------------------------------
 * Asks Ordnance Survey's address service about ONE full postcode and says which
 * nation the addresses in it are in. THIS SERVICE COSTS MONEY for every
 * request (about 3p each at the price found in December 2026, plus VAT: the
 * portal's own page states the price and the date), so the portal asks only
 * when an administrator presses a button, and caps it at 20 a day. That cap is
 * the PORTAL'S job; this library does not count.
 *
 * WHAT LEAVES THE PORTAL: the postcode, and the key (inside the address).
 * NOTHING else. A text that is not a full UK postcode is refused first.
 *
 * WHAT IS KEPT FROM THE ANSWER: the one-letter country code of each address,
 * and how many addresses were listed. NOT the addresses, house numbers or
 * property numbers the service sends back: a postcode's whole address list is
 * other people's homes, and nothing here needs it, so the reader never copies
 * it out of the answer.
 *
 * OS ITSELF SAYS this service may not suit Northern Ireland, so `BT` is never
 * a reason to ask. NO REDIRECTS are followed (the key is in the address).
 *
 * THE SHAPE OF THE ANSWER IS HAND-READ, NOT SEEN (see OsNames and the plan's
 * "Gate 0"): `results[]` holding `DPA` with `COUNTRY_CODE`. Anything else is
 * `not-understood`.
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

final class OsPlaces
{
    /** The one fixed address (the question is added to it). */
    public const ADDRESS = 'https://api.os.uk/search/places/v1/postcode';

    public const MAX_BYTES = 1048576;
    public const SECONDS = 8;

    public function __construct(private readonly Fetcher $fetcher)
    {
    }

    /**
     * Which nation is this postcode in?
     *
     * @return Outcome On success `['nation' => <a Nation word>, 'count' => int]`.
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
        // `dataset=DPA` asks for the Post Office's own address list, the cheapest
        // reading of one postcode; `maxresults=100` is the most one request may ask.
        $address = self::ADDRESS . '?postcode=' . rawurlencode($standard) . '&dataset=DPA&maxresults=100&key=' . rawurlencode($key);
        $got = Reading::body($this->fetcher, $address, self::MAX_BYTES, self::SECONDS, 0);
        if ($got->ok !== true) {
            return $got;
        }

        return self::parse((string) $got->data);
    }

    /** Test the connection with the fixed public example postcode, never the organisation's own. THIS COSTS ONE PAID REQUEST. */
    public function test(#[\SensitiveParameter] string $key): Outcome
    {
        return $this->nationOf(Postcode::EXAMPLE, $key);
    }

    /**
     * Read the answer. Only the country letter of each address is read; no
     * address text is copied out. Can be tested alone.
     *
     * @return Outcome On success `['nation' => <a Nation word>, 'count' => int]`.
     */
    public static function parse(string $json): Outcome
    {
        $data = Reading::json($json);
        if ($data === null || is_array($data['header'] ?? null) !== true) {
            return Outcome::failed(Outcome::NOT_UNDERSTOOD);
        }
        $results = $data['results'] ?? [];
        if (is_array($results) !== true || array_is_list($results) !== true) {
            return Outcome::failed(Outcome::NOT_UNDERSTOOD);
        }
        $nations = [];
        foreach ($results as $result) {
            $entry = is_array($result) === true ? ($result['DPA'] ?? null) : null;
            if (is_array($entry) !== true) {
                return Outcome::failed(Outcome::NOT_UNDERSTOOD);
            }
            $code = $entry['COUNTRY_CODE'] ?? null;
            if (is_string($code) === true && strtoupper(trim($code)) === Nation::UNASSIGNED_CODE) {
                continue;
            }
            $nation = Nation::fromCode($code);
            if ($nation === null) {
                return Outcome::failed(Outcome::NOT_UNDERSTOOD);
            }
            $nations[] = $nation;
        }

        return Outcome::success(['nation' => Nation::together($nations), 'count' => count($results)]);
    }
}
