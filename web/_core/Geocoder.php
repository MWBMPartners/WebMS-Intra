<?php
// Path: _core/Geocoder.php
/**
 * -----------------------------------------------------------------------------
 * Geocoder — Google primary, Nominatim/OSM fallback 🌍 (#456 Chunk A)
 * -----------------------------------------------------------------------------
 * Static class, same structural shape as every other outbound-HTTP adapter
 * in this codebase (`CloudflareStream`, `What3Words`): no SSL overrides,
 * `CURLOPT_FOLLOWLOCATION => false`, short timeouts, JSON decode, never
 * throws. ALL methods are best-effort — they return null on any failure
 * (missing key, transport error, non-OK status, zero results) so a failed
 * or slow geocode NEVER blocks a save (contract §4).
 *
 * Provider chain: Google (when `geo.google.apiKey` is set) -> Nominatim
 * fallback. `geo.autoGeocode` defaults OFF (contract §4) — no silent
 * network I/O appears on upgrade; save handlers consult `autoEnabled()`
 * before auto-geocoding, but the manual `/geo/lookup` action always runs
 * (explicit user intent).
 *
 * NOMINATIM POLICY COMPLIANCE (mandatory, built in from first commit):
 *   1. Descriptive User-Agent — productName/version (admin contact).
 *   2. Spacing — the portal waits about a second between its own calls, using a last-call
 *      timestamp in the `geo.nominatim.lastCallAt` setting row and
 *      `usleep()`ing the remainder, hard-capped at 1.2s. This is NOT a
 *      guarantee of one request a second: there is no lock, so two requests
 *      arriving together both read the old timestamp and both call within
 *      milliseconds, and a failed read of the timestamp skips the wait.
 *   3. Cache — `tblGeocodeCache`, so the same address limited to the same
 *      country (#1035) is normally looked up once. A row keeps a one-way key,
 *      the position and the provider, and no address text (#1037). Only usable answers are
 *      kept (#1034), so an address with no usable answer is asked again,
 *      and "Test connection" deliberately skips READING the cache (it still
 *      writes the fresh answer it gets, which is a real answer).
 *   4. Attribution — respected at the display layer (map_attribution copy).
 *
 * No SSRF guard needed: both hosts are `const`, never caller-supplied.
 *
 * Public methods:
 *   Geocoder::forward($address, $countryCode = null)  -> ?array{lat,lng,formatted,source}
 *     (`formatted` is always null for a forward answer since #1037: the
 *      provider's wording of an address is neither passed on nor cached.)
 *   Geocoder::reverse($lat, $lng)                      -> ?array{formatted,source}
 *     (reverse() has NEVER had a caller: `git log -S"Geocoder::reverse" e3f8cbc1 -- web/`
 *      shows only 3694c693, which added it; 44970579 and later add the name
 *      only in comments like this one. No page turns coordinates into an
 *      address, and none may say it does.)
 *   Geocoder::autoEnabled()                            -> bool
 *   Geocoder::testConnection()                         -> array{success,message}
 *
 * ONE SHAPE FOR A FORWARD ANSWER, BUILT IN ONE PLACE (#1034, 12 November 2026).
 * A forward answer is built ONLY by `answer()`, whichever way it arrives — the
 * Google leg, the Nominatim leg, or the cache — so a fresh answer and a cached
 * one cannot differ in shape. `answer()` returns null for anything that is not
 * a real position, and every caller already treats null as "no answer".
 *
 * What #1033 claimed, and what was measured instead. #1033 said a FRESH
 * answer carried only `formatted` and `source`, so the first live look-up
 * stored an empty position. That is not so, and #1033 was closed: driven
 * against a stand-in for each provider, a fresh answer from both legs carried
 * `lat` and `lng`, and a venue saved with automatic look-up on stored it. The
 * shape #1033 described is `reverse()`'s, a different method.
 * What WAS wrong (#1034), measured over HTTP with `tools/geocoder-selftest.php`
 * on the code before this change: the provider's coordinates were turned into
 * numbers with `(float)` and never checked. A `lat` that was empty or not a
 * number became 0,0 — a real place, in the Gulf of Guinea — and a saved venue
 * stored 0,0; a latitude of 95 was stored as given; `1e999` became infinity,
 * which `/geo/lookup` could not even encode as JSON. Each was also written to
 * the cache, which is asked first for ever after, and a bad Google answer did
 * not fall through to Nominatim because it was not null. A cache row with no
 * coordinates (only possible by hand) came back as 0,0 too. All now come back
 * as "no answer". (The event, organisation and small-group savers take the
 * same answer as the venue; they were read, not driven.)
 *
 * The forward cache key also carries the country a look-up is limited to
 * (#1035); see forwardKeyText(), which says what that did to old rows.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.5.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/456
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

class Geocoder
{
    /** @var string Google Geocoding API. */
    private const GOOGLE_BASE = 'https://maps.googleapis.com/maps/api/geocode/json';

    /** @var string Nominatim/OSM base — /search and /reverse appended per call. */
    private const NOMINATIM_BASE = 'https://nominatim.openstreetmap.org';

    /**
     * @var string Photon (OpenStreetMap data), the look-up service built for
     * suggestions while somebody types. Nominatim's own rules forbid that use,
     * which is why suggestions do not go there.
     */
    private const PHOTON_BASE = 'https://photon.komoot.io/api/';

    /** @var int Minimum microseconds between Nominatim calls (>=1.1s -- policy is <=1 rps). */
    private const NOMINATIM_MIN_INTERVAL_US = 1100000;

    /** @var int Hard cap on the throttle sleep, in microseconds (1.2s). */
    private const NOMINATIM_MAX_SLEEP_US = 1200000;

    /**
     * 🏠 The address is somebody's HOME — a person's own address (D-183).
     *
     * A remembered answer for a home is personal data: the position is kept to
     * about a centimetre (`DECIMAL(10,7)`), so for a house it IS the house, and
     * any online map turns it back into the address without the address being
     * known first. So a home row's key is mixed with the installation's own
     * secret (homeCacheKey()), and the row is described as personal data.
     *
     * THE DEFAULT, on purpose. A caller that does not say is treated as a
     * home: wrongly treating a public place as a home costs one more look-up
     * and a stricter label; wrongly treating a home as public leaves a
     * person's house under a fingerprint anybody can test.
     */
    public const KIND_HOME = 'home';

    /** 🏛️ The address is a PUBLIC place: a venue, a business, the organisation's own address. Not personal. */
    public const KIND_PUBLIC = 'public';

    /* ====================================================================== */
    /* Public surface                                                         */
    /* ====================================================================== */

    /**
     * Address -> coordinates. Cache-first, then Google (if configured),
     * falling back to Nominatim. Best-effort — null on any failure.
     *
     * `$kind` says whether the address is somebody's home or a public place
     * (D-183); see KIND_HOME. Anything but KIND_PUBLIC is a home.
     *
     * @return array{lat: float, lng: float, formatted: ?string, source: string}|null
     */
    public static function forward(string $address, ?string $countryCode = null, string $kind = self::KIND_HOME): ?array
    {
        return self::lookUp($address, $countryCode, true, $kind === self::KIND_PUBLIC ? self::KIND_PUBLIC : self::KIND_HOME);
    }

    /**
     * The forward look-up itself. `$readCache` is false ONLY for
     * testConnection(): a connection test answered from the cache reports
     * "Connected" without contacting any provider, which is what it did until
     * #1034 round 3 (12 November 2026) — after the first success, every press
     * of "Test connection" was answered from the cache, so a broken key or a
     * blocked network still read as connected. A fresh answer is still WRITTEN
     * to the cache: it is a real answer for that address.
     *
     * @return array{lat: float, lng: float, formatted: ?string, source: string}|null
     */
    private static function lookUp(string $address, ?string $countryCode, bool $readCache, string $kind): ?array
    {
        $address = trim($address);
        if ($address === '') {
            return null;
        }

        // 🌍 The country the look-up is limited to is PART OF THE KEY (#1035).
        //    It used to be left out, so "Springfield" limited to the US and
        //    "Springfield" limited to Great Britain shared one cached answer,
        //    and whichever was asked second was given the first one's place —
        //    for ever, because the cache is asked first. See forwardKeyText().
        //
        // 🏠 And whether it is a home (D-183): a home's key is mixed with the
        //    installation's secret, a public place's is not, so the same
        //    address asked both ways is two rows that cannot be told to be the
        //    same address from the database alone.
        //
        // 🔑 A home's key is null when the installation's secret key cannot be
        //    read (#1037 round 4): the address is still looked up, and its
        //    answer is neither read from nor written to the cache. See
        //    homeCacheKey().
        $keyText = self::forwardKeyText($address, $countryCode);
        $hash    = $kind === self::KIND_PUBLIC ? self::cacheKey('forward', $keyText) : self::homeCacheKey($keyText);
        if ($readCache === true && $hash !== null) {
            $cached = self::cacheGet($hash);
            if ($cached !== null) {
                return $cached;
            }
        }

        $result = null;
        if ((string) Settings::get('geo.google.apiKey', '') !== '') {
            $result = self::google('forward', ['address' => $address] + self::googleCountry($countryCode));
        }
        if ($result === null) {
            $result = self::nominatim('forward', ['q' => $address, 'countrycodes' => $countryCode]);
        }
        if ($result === null) {
            return null;
        }

        // 📐 Both legs built `$result` through answer(), which has already
        //    checked and rounded the position, so there is nothing to tidy here
        //    and nothing unchecked reaches the cache.
        if ($hash !== null) {
            self::cachePut($hash, $result['lat'], $result['lng'], $result['source'], $kind);
        }
        return $result;
    }

    /**
     * 🌍 The country limit, in the form Google's Geocoding API takes it (#1036):
     * `components=country:XX`. The Google leg used to send the address alone,
     * so a look-up limited to a country was limited only when it fell through
     * to Nominatim (which has always been sent `countrycodes`); with a Google
     * key set, "Springfield" limited to Great Britain could come back in
     * Illinois.
     *
     * ONLY A TWO-LETTER CODE IS SENT. Google's `components` value is a list
     * joined by `|` (`country:GB|postal_code:CB1`), so a country typed as
     * `GB|locality:Paris` would add a filter nobody chose. Anything that is not
     * exactly two letters sends no country filter at all — the look-up is then
     * unlimited on the Google leg, as every look-up was before this change.
     * Every country this portal stores is two letters (`Countries`), so that
     * case is only reachable by a hand-made request to `/geo/lookup`.
     *
     * `components` and not `region`: `region` only PREFERS a country, and the
     * point of a limit is that an answer outside it is not given.
     *
     * @return array<string, string>
     */
    private static function googleCountry(?string $countryCode): array
    {
        $code = trim((string) $countryCode);
        if (preg_match('/\A[A-Za-z]{2}\z/', $code) !== 1) {
            return [];
        }

        return ['components' => 'country:' . strtoupper($code)];
    }

    /**
     * Coordinates -> display address. Same provider chain as `forward()`, and
     * no cache (#1037).
     *
     * @return array{formatted: string, source: string}|null
     */
    public static function reverse(float $lat, float $lng): ?array
    {
        $coords = GeoLocation::validateCoords($lat, $lng);
        if ($coords === null) {
            return null;
        }
        $queryText = $coords['lat'] . ',' . $coords['lng'];

        // 🔒 NOT CACHED (#1037). The answer to a reverse look-up IS an address
        //    — a member's home, if the position was one — and the cache no
        //    longer keeps any address text. This method has never had a caller
        //    (see the class docblock), so nothing is slower for it.
        $result = null;
        if ((string) Settings::get('geo.google.apiKey', '') !== '') {
            $result = self::google('reverse', ['latlng' => $queryText]);
        }
        if ($result === null) {
            $result = self::nominatim('reverse', ['lat' => (string) $coords['lat'], 'lon' => (string) $coords['lng']]);
        }
        if ($result === null || $result['formatted'] === null) {
            return null;
        }

        return ['formatted' => $result['formatted'], 'source' => $result['source']];
    }

    /**
     * 💡 Is "suggest addresses as you type" switched on? (`geo.addressSuggest`,
     * installation-wide, ON unless a global administrator unticks it on the
     * Geocoding page; the owner's choice, D-256.) It sends half-typed addresses
     * to an outside company, which is why the switch exists and a form draws no
     * suggestion wiring while it is off. A missing row counts as on.
     */
    public static function suggestEnabled(): bool
    {
        return (string) Settings::get('geo.addressSuggest', 'true') === 'true';
    }

    /**
     * 💡 Address suggestions for what has been typed so far. Best-effort: an
     * empty list on any failure, never throws. NOTHING IS REMEMBERED — no cache
     * row, no log line carries the text, because a half-typed home address is
     * personal data and the answer is only useful for the next second.
     *
     * Each suggestion is `{label, line1, city, region, postcode, countryCode,
     * lat, lng}`; a position outside the real range is dropped (#1034's rule).
     * `$countryCode` (two letters), when given, keeps only that country.
     *
     * @return list<array{label:string,line1:string,city:string,region:string,postcode:string,countryCode:string,lat:float,lng:float}>
     */
    public static function suggest(string $text, ?string $countryCode = null): array
    {
        $text = trim(mb_substr($text, 0, 200));
        if (mb_strlen($text) < 4 || self::suggestEnabled() === false) {
            return [];
        }
        $country = $countryCode !== null ? strtoupper(trim($countryCode)) : '';
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            $country = '';
        }

        $contact = (string) Settings::get('privacy.contactEmail', '');
        if ($contact === '') {
            $contact = (string) Settings::get('mail.defaultFromAddress', '');
        }
        $userAgent = Site::productName() . '/' . PORTAL_VERSION . ($contact !== '' ? ' (' . $contact . ')' : '');

        $ch = curl_init(self::PHOTON_BASE . '?' . http_build_query(['q' => $text, 'limit' => '8']));
        if ($ch === false) {
            return [];
        }
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 4);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_USERAGENT, $userAgent);
        $raw  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (is_string($raw) === false || $code !== 200) {
            return [];
        }
        $json = json_decode($raw, true);
        if (is_array($json) === false || is_array($json['features'] ?? null) === false) {
            return [];
        }

        $out = [];
        foreach ($json['features'] as $f) {
            if (is_array($f) === false) {
                continue;
            }
            $props = is_array($f['properties'] ?? null) ? $f['properties'] : [];
            $coord = is_array($f['geometry']['coordinates'] ?? null) ? $f['geometry']['coordinates'] : [];
            $pos = self::answer($coord[1] ?? null, $coord[0] ?? null, null, 'photon');
            if ($pos === null) {
                continue;
            }
            $str = static fn (string $k): string => is_string($props[$k] ?? null) ? trim($props[$k]) : '';
            $cc  = strtoupper($str('countrycode'));
            if ($country !== '' && $cc !== $country) {
                continue;
            }
            $street = $str('street');
            $line1  = trim($str('housenumber') . ' ' . ($street !== '' ? $street : $str('name')));
            $city   = $str('city') !== '' ? $str('city') : ($str('town') !== '' ? $str('town') : $str('county'));
            $parts  = array_values(array_filter([$line1, $city, $str('state'), $str('postcode'), $str('country')], static fn ($v) => $v !== ''));
            if ($parts === []) {
                continue;
            }
            $out[] = [
                'label' => mb_substr(implode(', ', $parts), 0, 300), 'line1' => mb_substr($line1, 0, 255),
                'city' => mb_substr($city, 0, 100), 'region' => mb_substr($str('state'), 0, 100),
                'postcode' => mb_substr($str('postcode'), 0, 20),
                'countryCode' => preg_match('/^[A-Z]{2}$/', $cc) === 1 ? $cc : '',
                'lat' => $pos['lat'], 'lng' => $pos['lng'],
            ];
        }
        return $out;
    }

    /** Save handlers consult this before auto-geocoding; default OFF (contract §4). */
    public static function autoEnabled(): bool
    {
        return (string) Settings::get('geo.autoGeocode', 'false') === 'true';
    }

    /**
     * Admin "Test connection" — looks up a fixed test address with the
     * providers themselves, never the cache, and reports which provider
     * answered. Never echoes provider error text.
     *
     * It skips READING the cache on purpose (#1034 round 3), and still writes
     * the fresh answer it gets: through forward() it was
     * answered from the cache after the first success, so it reported
     * "Connected" without contacting anybody.
     *
     * @return array{success: bool, message: string}
     */
    public static function testConnection(): array
    {
        // A landmark, so a public place (D-183).
        $result = self::lookUp('Westminster, London, United Kingdom', null, false, self::KIND_PUBLIC);
        if ($result !== null) {
            return [
                'success' => true,
                'message' => 'Connected — geocoded the test address via ' . $result['source'] . '.',
            ];
        }
        return [
            'success' => false,
            'message' => 'Could not geocode the test address — check connectivity (and the Google key, if set).',
        ];
    }

    /* ====================================================================== */
    /* Google leg                                                             */
    /* ====================================================================== */

    /**
     * @param array<string, string> $query
     *
     * @return array{lat: float, lng: float, formatted: ?string, source: string}|null
     */
    private static function google(string $mode, array $query): ?array
    {
        $key = (string) Settings::get('geo.google.apiKey', '');
        if ($key === '') {
            return null;
        }

        // 🔒 Key added ONLY via http_build_query (encoded once) — NEVER
        //    logged, NEVER in an exception/return value. Same key-leak
        //    discipline as What3Words::request().
        $url = self::GOOGLE_BASE . '?' . http_build_query($query + ['key' => $key]);

        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 6);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);

        $raw      = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErrNo = curl_errno($ch);
        // No curl_close() here: the handle has been an object since PHP 8.0 and is
        // freed when it goes out of scope. The call has done nothing since then,
        // and PHP 8.5 raises a "deprecated" notice every time it runs (#673).

        if ($raw === false) {
            Logger::errorPlatform(
                'Geocoder',
                'Warning',
                'GEO_GOOGLE_TRANSPORT',
                'Google Geocoding API transport failure',
                'mode=' . $mode . ' httpCode=' . (string) $httpCode . ' curlErrno=' . (string) $curlErrNo
            );
            return null;
        }

        $decoded = json_decode((string) $raw, true);
        if (is_array($decoded) === false) {
            return null;
        }

        $status = (string) ($decoded['status'] ?? '');
        if ($status !== 'OK' || empty($decoded['results']) === true || is_array($decoded['results']) === false) {
            if ($status !== 'ZERO_RESULTS') {
                Logger::errorPlatform(
                    'Geocoder',
                    'Warning',
                    'GEO_GOOGLE_STATUS',
                    'Google Geocoding API non-OK status',
                    'mode=' . $mode . ' httpCode=' . (string) $httpCode . ' status=' . $status
                );
            }
            return null;
        }

        $first = $decoded['results'][0];
        $formatted = (string) ($first['formatted_address'] ?? '');

        if ($mode === 'reverse') {
            return ['lat' => 0.0, 'lng' => 0.0, 'formatted' => $formatted !== '' ? $formatted : null, 'source' => 'google'];
        }

        $location = $first['geometry']['location'] ?? null;
        if (is_array($location) === false || isset($location['lat']) === false || isset($location['lng']) === false) {
            return null;
        }

        // 📐 answer() judges the position; it used to be `(float)` here, which
        //    turned anything that was not a number into 0,0 (#1034).
        // 🔒 The provider's own wording of the address is NOT passed on (#1037):
        //    no caller used it, and an answer that carried it would have to be
        //    cached with it, or a cached answer would differ from a fresh one.
        return self::answer($location['lat'], $location['lng'], null, 'google');
    }

    /* ====================================================================== */
    /* Nominatim leg (policy-compliant — see class docblock)                  */
    /* ====================================================================== */

    /**
     * @param array<string, string|null> $query
     *
     * @return array{lat: float, lng: float, formatted: ?string, source: string}|null
     */
    private static function nominatim(string $mode, array $query): ?array
    {
        self::throttle();

        $path = $mode === 'reverse' ? '/reverse' : '/search';
        $params = array_filter($query, static fn ($v) => $v !== null && $v !== '');
        if ($mode === 'reverse') {
            $params['format'] = 'jsonv2';
        } else {
            $params['format']         = 'jsonv2';
            $params['limit']          = '1';
            $params['addressdetails'] = '0';
        }

        $url = self::NOMINATIM_BASE . $path . '?' . http_build_query($params);

        $contact = (string) Settings::get('privacy.contactEmail', '');
        if ($contact === '') {
            $contact = (string) Settings::get('mail.defaultFromAddress', '');
        }
        if ($contact === '') {
            $contact = 'admin contact unset';
        }
        $userAgent = Site::productName() . '/' . PORTAL_VERSION . ' (' . $contact . ')';

        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 6);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_USERAGENT, $userAgent);

        $raw      = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErrNo = curl_errno($ch);

        if ($raw === false) {
            Logger::errorPlatform(
                'Geocoder',
                'Warning',
                'GEO_NOMINATIM_TRANSPORT',
                'Nominatim transport failure',
                'mode=' . $mode . ' httpCode=' . (string) $httpCode . ' curlErrno=' . (string) $curlErrNo
            );
            return null;
        }

        $decoded = json_decode((string) $raw, true);
        if (is_array($decoded) === false || $httpCode < 200 || $httpCode >= 300) {
            return null;
        }

        if ($mode === 'reverse') {
            $formatted = (string) ($decoded['display_name'] ?? '');
            return $formatted !== '' ? ['lat' => 0.0, 'lng' => 0.0, 'formatted' => $formatted, 'source' => 'nominatim'] : null;
        }

        // 🔍 /search returns a JSON array of results — take the first.
        $first = is_array($decoded) && array_is_list($decoded) ? ($decoded[0] ?? null) : null;
        if (is_array($first) === false || isset($first['lat']) === false || isset($first['lon']) === false) {
            return null;
        }

        // 📐 Nominatim sends its numbers as TEXT ("52.2053"), so `(float)` here
        //    turned an empty or garbled field into 0,0 (#1034). answer() asks
        //    whether it is a number at all before it asks whether it is in range.
        //    The provider's wording of the address is not passed on (#1037),
        //    exactly as on the Google leg.
        return self::answer($first['lat'], $first['lon'], null, 'nominatim');
    }

    /**
     * 📐 The ONE place a forward answer is built (#1034) — from either
     * provider or from the cache — so the three cannot differ in shape.
     *
     * Returns null, meaning "no answer", unless both coordinates are numbers
     * (an int, a float, or numeric text) and on the Earth: latitude
     * -90 to 90, longitude -180 to 180. Exactly 0,0 IS accepted: it is a real
     * place, and refusing it would be a rule about one point rather than about
     * what a position is. What is refused is anything that only BECOMES 0,0 by
     * being forced into a number — which is how the old `(float)` produced it.
     *
     * Why not `GeoLocation::validateCoords()`: that casts with `(float)` before
     * it checks the range, so `'abc'` passes it as 0. It is right for what a
     * person typed into a form, where an empty box is caught first; it is not
     * enough for text a third party's server sent.
     *
     * @return array{lat: float, lng: float, formatted: ?string, source: string}|null
     */
    private static function answer(mixed $lat, mixed $lng, ?string $formatted, string $source): ?array
    {
        foreach ([$lat, $lng] as $part) {
            // `is_numeric()` is true for an int, a float, or text that reads
            // as a number apart from spaces around it (PHP 8 allows leading
            // AND trailing whitespace, so ' 52.2 ' passes and `(float)` reads
            // it as 52.2, which is what was meant); false for '', null, 'abc',
            // '52abc', an array or a bool. Both coordinates are asked, each in
            // its own right: a good latitude never vouches for the longitude.
            if (is_numeric($part) === false) {
                return null;
            }
        }
        $latF = (float) $lat;
        $lngF = (float) $lng;
        // '1e999' is numeric text and becomes INF, which this range test
        // refuses (INF > 90). A separate is_finite() test was written first
        // and deleted: planted out, the self-test stayed green, because NaN —
        // the one value a range test lets through — cannot come from numeric
        // text or from JSON, and a guard nothing can tell from its absence is
        // not a guard.
        if ($latF < -90.0 || $latF > 90.0 || $lngF < -180.0 || $lngF > 180.0) {
            return null;
        }

        return [
            'lat'       => round($latF, 7),
            'lng'       => round($lngF, 7),
            'formatted' => $formatted,
            'source'    => $source,
        ];
    }

    /**
     * Space Nominatim calls about a second apart (its policy asks for at
     * most one a second) using a persisted last-call timestamp
     * (`geo.nominatim.lastCallAt`, global setting). It cannot GUARANTEE that:
     * nothing locks the row between the read and the write, so two requests
     * at once both see the old timestamp and both call. Best-effort on
     * read/write failure — proceed without sleeping rather than fatal.
     * Sleep is hard-capped at 1.2s (bounded — at most ONE geocode call
     * happens per request, so this never compounds).
     */
    private static function throttle(): void
    {
        try {
            $db = App::db();
            $stmt = $db->prepare("SELECT settingValue FROM tblSettings WHERE settingKey = 'geo.nominatim.lastCallAt' AND siteID IS NULL LIMIT 1");
            $last = null;
            if ($stmt !== false) {
                $stmt->execute();
                $row = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                $last = ($row !== null && (string) $row['settingValue'] !== '') ? (float) $row['settingValue'] : null;
            }

            if ($last !== null) {
                $elapsedUs = (microtime(true) - $last) * 1_000_000;
                $remainingUs = self::NOMINATIM_MIN_INTERVAL_US - $elapsedUs;
                if ($remainingUs > 0) {
                    usleep((int) min($remainingUs, self::NOMINATIM_MAX_SLEEP_US));
                }
            }

            $now = (string) microtime(true);
            // The portal's own note, not a change anybody chose (#484).
            DbServer::portalWrite(['geo.nominatim.lastCallAt'], static function () use ($db, $now): void {
                $upd = $db->prepare("UPDATE tblSettings SET settingValue = ? WHERE settingKey = 'geo.nominatim.lastCallAt' AND siteID IS NULL");
                if ($upd !== false) {
                    $upd->bind_param('s', $now);
                    $upd->execute();
                    $upd->close();
                }
            });
        } catch (\Throwable $e) {
            // 🛡️ Best-effort — proceed without throttling rather than fatal.
            error_log('Geocoder::throttle() failed: ' . $e->getMessage());
        }
    }

    /* ====================================================================== */
    /* Cache (tblGeocodeCache — read/written here; also cleared by the        */
    /* retention sweep, GeocodeCacheRetention, and by forgetRemembered())     */
    /* ====================================================================== */

    private static function cacheKey(string $direction, string $queryText): string
    {
        return hash('sha256', $direction . '|' . mb_strtolower(trim($queryText)));
    }

    /**
     * 🏠 A HOME's cache key (D-183), or NULL when it cannot be made safely.
     *
     * The text is what cacheKey() would hash for the same look-up, behind
     * leading words that keep it apart from every other value
     * `AddressFingerprint` makes (network addresses). It is fingerprinted by
     * `AddressFingerprint::withInstallationKey()`: SHA-256 of the
     * installation's own secret (the encryption key in `_auth_keys/enc.key`,
     * outside the web root and outside the database, so not in a database
     * backup) joined to that text. A plain SHA-256 of an address can be
     * checked against any list of addresses; this one needs the key as well.
     *
     * WHEN THE KEY CANNOT BE READ — the file missing, unreadable, empty, or a
     * folder in its place — withInstallationKey() answers null, this answers
     * null, and a home is neither read from nor written to the cache: it is
     * looked up afresh every time. There is deliberately no stand-in salt.
     * `AddressFingerprint::of()` has one, the portal's version, and the first
     * version of this method used of() (#1037 round 4): that version is
     * printed in every release, so a home keyed with it could be tested
     * against any list of addresses — the unsalted fingerprint D-183 rules out
     * by name — while the privacy notice said the key was mixed with "a secret
     * key belonging to this installation". Forgetting a home's answer costs
     * only a fresh look-up; the key coming back costs nothing either.
     */
    private static function homeCacheKey(string $queryText): ?string
    {
        return AddressFingerprint::withInstallationKey(self::homeCacheText($queryText));
    }

    /** What a home's key is made from, before the secret key is mixed in. */
    private static function homeCacheText(string $queryText): string
    {
        return 'geocode-home|forward|' . mb_strtolower(trim($queryText));
    }

    /**
     * 🗝️ Has the secret key been replaced, with no old key still held, while
     * positions for homes are remembered (#1124)? TRUE means only that a row
     * keyed with a lost key is POSSIBLE, never that one exists: a key change
     * made on the portal empties the home rows (forgetAllHomeEntries), so a
     * lost-key row is left only if that step failed. A row's age cannot settle
     * it, because nothing keeps the moment of the change once the old keys are
     * deleted. Say "may" wherever this is reported.
     *
     * WHAT IT CAN SEE: a change made on the portal's Encryption key page leaves
     * the retired-keys file behind (even after its entries are deleted). A key
     * file swapped by hand leaves no trace, and nothing here can know.
     * THROWS when the table cannot be read, like forgetRemembered().
     */
    public static function replacedKeyLost(\mysqli $db): bool
    {
        $path = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_auth_keys' . DIRECTORY_SEPARATOR . SecretSettings::RETIRED_FILE;
        if (is_file($path) === false || SecretSettings::retiredKeys() !== []) {
            return false;
        }
        $result = $db->query("SELECT 1 FROM `tblGeocodeCache` WHERE `addressKind` = 'home' LIMIT 1");
        if ($result === false) {
            throw new \RuntimeException('the remembered answers could not be read');
        }

        return $result->num_rows > 0;
    }

    /**
     * 🌍 What a FORWARD look-up's cache key is made from (#1035): the country
     * it was limited to and the address, as a two-item JSON list —
     * `["gb","1 high street"]`, or `["","1 high street"]` when it was not
     * limited to any country.
     *
     * The COUNTRY half is left exactly as given. `cacheKey()` lower-cases the
     * whole text, so `GB` and `gb` already share one row (Nominatim reads its
     * `countrycodes` the same whatever the case). `JSON_UNESCAPED_UNICODE`
     * keeps `É` as a letter rather than an escape, so that lower-casing folds
     * it to `é` as it always did. A version that ALSO trimmed and lower-cased
     * the country here was written first and taken out: planted back to the
     * untidied form, the self-test stayed green, because `/geo/lookup` trims
     * what it is sent and `cacheKey()` does the rest — a step nothing can tell
     * from its absence. The country is not otherwise judged: the look-up is
     * sent exactly as before, and what was asked is what the row is filed
     * under.
     *
     * THE ADDRESS HALF IS FOLDED FOR SPACING ONLY (#1067, D-209): every run of
     * white space (a line break of either kind, a tab, doubled spaces) becomes
     * one space, a comma is written as `, ` whatever surrounded it, and a
     * leading or trailing space or comma goes. Capitals are not touched here
     * (the key's own lower-casing does that). WHY: an erasure has to find the
     * remembered answer for an address the portal holds, by rebuilding the
     * text the look-up was made from, and the SAME address reaches this method
     * spelt differently. The directory's address box is a textarea: the
     * browser's script sends its line breaks as LF, while the stored copy (a
     * posted form turns each LF into CR LF) has CR LF, so for every address on
     * more than one line the two never matched and an erasure would have found
     * nothing. The small group "Look up" button joins its boxes with ", "
     * without trimming them, so `12 Oak Road , Cambridge` is possible too.
     * This changes ONLY the key. What is sent to the map service is the
     * address exactly as it was typed.
     *
     * Where the folding cannot be applied (text that is not valid UTF-8 makes
     * the pattern functions answer null) the text is used as it is; the
     * eraser then simply cannot rebuild that one spelling, which is the stated
     * limit for an address held in a form nobody can type.
     *
     * WHY A JSON LIST AND NOT `country|address`. With a plain separator a
     * country of `x|y` and an address `a` would give the same text as a
     * country of `x` and an address `y|a` — two different questions sent to
     * the provider, one cached answer. A JSON list cannot be read two ways.
     *
     * WHAT THIS DID TO ROWS ALREADY CACHED. Every forward row written before
     * #1035 was filed under `"<address>"` alone, and a key built here equals
     * one of those only if somebody once typed an address that was itself
     * such a JSON list, so every old forward row becomes a MISS: the address
     * is asked of the provider once more and filed under its new key. That
     * was chosen over keeping the old rows for look-ups with no country,
     * because an old row cannot say whether it was written by a limited
     * look-up — keeping them would keep exactly the wrong answers #1035 is
     * about. The old rows were not deleted here; they stay unused until the
     * nightly clear-out removes them as unused (#1037, D-182,
     * `GeocodeCacheRetention`). Migration 290 removed the reverse rows. No
     * installation existed when this changed (D-135), so in practice there
     * were no such rows. The same is true of the spacing fold above (#1067):
     * a row filed under an unfolded spelling is simply not found again, and
     * the period removes it.
     *
     * The column comment on `tblGeocodeCache.queryHash` says how a key is made
     * for a public place and for a home, where "query text" is this text
     * (D-183). The address itself is not stored at all since #1037.
     */
    private static function forwardKeyText(string $address, ?string $countryCode): string
    {
        $country = $countryCode ?? '';
        $folded  = preg_replace('/\s+/u', ' ', $address);
        if (is_string($folded) === true) {
            $folded = preg_replace('/\s*,[\s,]*/u', ', ', $folded);
        }
        $address = is_string($folded) === true ? trim($folded, ' ,') : $address;
        $text = json_encode(
            [$country, $address],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );

        // json_encode() answers false only for text it cannot encode, which the
        // SUBSTITUTE flag rules out; this keeps the key well defined if not.
        return $text !== false ? $text : '["' . bin2hex($country) . '","' . bin2hex($address) . '"]';
    }

    /**
     * 🗑️ EVERY key an answer for this address may be remembered under (#1067,
     * D-209): the address looked up limited to each country the portal knows
     * (`Countries::choices()`) and to none, as a public place and as a home.
     * This is the ONE place an erasure's keys are made — they are built by the
     * same private methods a look-up uses, never by a copy in the eraser or a
     * test (#647).
     *
     * Nothing says whose home a row is, so the only way to find the rows for
     * an address is to rebuild every key it could have been filed under.
     * Reads no database. A home's key is not made when the installation's
     * secret key cannot be read (homeCacheKey() answers null): then no home
     * row could have been written under it either, and `homeKeysMade` says so
     * for the caller to put in its audit line.
     *
     * The country box on the location forms accepts any two letters, so a
     * look-up limited to a code that is not in the portal's list is reached
     * only when the caller passes it in `$alsoCountries` (#1124: the eraser
     * passes the code stored with a group or meeting place). A code typed for a
     * look-up and never saved is not reached; the keeping period removes such a
     * row.
     *
     * Home keys are made with the current secret key AND every retired key still
     * held (#1124): a key change empties the home rows, but the step that does
     * so can fail, and those rows were keyed with the old key.
     *
     * @param list<string> $alsoCountries Codes stored beside the address.
     *
     * @return array{keys: list<string>, homeKeysMade: bool}
     */
    public static function rememberedKeysFor(string $address, array $alsoCountries = []): array
    {
        $address      = trim($address);
        $homeKeysMade = AddressFingerprint::hasInstallationKey();
        if ($address === '') {
            return ['keys' => [], 'homeKeysMade' => $homeKeysMade];
        }

        $keys    = [];
        $retired = SecretSettings::retiredKeys();
        $codes   = array_merge([''], array_map('strval', array_keys(Countries::choices())), array_map('strval', $alsoCountries));
        foreach (array_unique($codes) as $country) {
            $text = self::forwardKeyText($address, $country === '' ? null : $country);
            $keys[self::cacheKey('forward', $text)] = true;
            $home = self::homeCacheKey($text);
            if ($home !== null) {
                $keys[$home] = true;
            }
            foreach ($retired as $old) {
                // The same recipe as AddressFingerprint::withInstallationKey(), with the old key file's contents.
                $keys[hash('sha256', $old['contents'] . '|' . self::homeCacheText($text))] = true;
            }
        }

        return ['keys' => array_map('strval', array_keys($keys)), 'homeKeysMade' => $homeKeysMade];
    }

    /**
     * 🗑️ Delete the forward answers remembered under any of these keys, and
     * answer how many rows went (#1067, D-209). The only writer here that
     * deletes for a person.
     *
     * UNLIKE cachePut(), THIS THROWS. A look-up that cannot be remembered
     * costs one more request; an erasure that believes a delete which did not
     * happen reports a remembered home as gone. It uses the connection it is
     * given, so the eraser's own step transaction can undo it. Its
     * messages carry no key (a home's key is a fingerprint of the home).
     *
     * @param list<string> $keys
     */
    public static function forgetRemembered(\mysqli $db, array $keys): int
    {
        $gone = 0;
        foreach (array_chunk(array_values(array_unique($keys)), 500) as $chunk) {
            $stmt = $db->prepare(
                "DELETE FROM `tblGeocodeCache` WHERE `direction` = 'forward' AND `queryHash` IN ("
                . implode(', ', array_fill(0, count($chunk), '?')) . ')'
            );
            if ($stmt === false) {
                throw new \RuntimeException('the remembered answers could not be deleted');
            }
            $stmt->bind_param(str_repeat('s', count($chunk)), ...$chunk);
            if ($stmt->execute() === false) {
                $stmt->close();
                throw new \RuntimeException('the remembered answers could not be deleted');
            }
            $gone += (int) $stmt->affected_rows;
            $stmt->close();
        }

        return $gone;
    }

    /**
     * 🗑️ Empty every remembered HOME position (#582 item 3, the owner's
     * decision of 19 December 2026), and answer how many rows went.
     *
     * WHY: a home's cache key is the address fingerprinted with the
     * installation's secret key (homeCacheKey()). When that key is changed,
     * every such key stops matching anything: the rows could no longer be
     * found by `rememberedKeysFor()`, so a person's erasure request would
     * have left their remembered position behind with nobody able to reach
     * it. Forgetting them costs one fresh look-up each; a public place's row
     * (a venue, the organisation) is a plain hash that does not change and
     * is NOT touched.
     *
     * Like forgetRemembered(), THIS THROWS: a key change that believes the
     * rows are gone when they are not would say so on the page.
     */
    public static function forgetAllHomeEntries(\mysqli $db): int
    {
        $stmt = $db->prepare("DELETE FROM `tblGeocodeCache` WHERE `addressKind` = 'home'");
        if ($stmt === false || $stmt->execute() === false) {
            throw new \RuntimeException('the remembered home positions could not be deleted');
        }
        $gone = (int) $stmt->affected_rows;
        $stmt->close();

        return $gone;
    }

    /**
     * @return array{lat: float, lng: float, formatted: ?string, source: string}|null
     */
    private static function cacheGet(string $hash): ?array
    {
        try {
            $db = App::db();
            $stmt = $db->prepare('SELECT `latitude`, `longitude`, `provider` FROM `tblGeocodeCache` WHERE `queryHash` = ? LIMIT 1');
            if ($stmt === false) {
                return null;
            }
            $stmt->bind_param('s', $hash);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row === null) {
                return null;
            }

            // 📐 Built by answer(), the same as a fresh answer (#1034). A row
            //    with no coordinates used to come back as 0,0; it now reads as
            //    a miss, so the provider is asked again and the row is
            //    overwritten by cachePut()'s ON DUPLICATE KEY UPDATE. The same
            //    is true of a row written before #1034 holding a position off
            //    the Earth. Only forward() reads here since #1037.
            $answer = self::answer($row['latitude'], $row['longitude'], null, (string) $row['provider']);
            if ($answer === null) {
                // Not counted as a hit: the row was found but not USED. The
                // count was taken before this test in the first version of
                // #1034, which counted a row nobody could use as a hit.
                return null;
            }

            $upd = $db->prepare('UPDATE `tblGeocodeCache` SET `hitCount` = `hitCount` + 1, `lastUsedAt` = NOW() WHERE `queryHash` = ?');
            if ($upd !== false) {
                $upd->bind_param('s', $hash);
                $upd->execute();
                $upd->close();
            }

            return $answer;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 🔒 Keep a forward answer: its key, the position, which provider gave it
     * and whether the address is a home or a public place. NOTHING ELSE
     * (#1037, D-183).
     *
     * The row used to keep the address as typed (`queryText`) and the
     * provider's own wording of it (`formatted`). An address typed here can be
     * a member's home — a small group's host (#809), or any address a member
     * typed for their own record — and nothing ever removed a cache row, so a
     * home address outlived the record it came from and no erasure could reach
     * it (the cache names nobody, so there is nothing to match an erasure on).
     * Neither column was needed: the row is FOUND by `queryHash`, and no caller
     * used the wording. Migration 290 removes both columns and every row's text.
     * Rows are now also deleted once unused for the period in force
     * (`GeocodeCacheRetention`, D-182), by the nightly clear-out.
     *
     * WHAT STAYS IS STILL PERSONAL FOR A HOME, said plainly because the first
     * version of this comment said the opposite. The position is kept to
     * about a centimetre, so for a house it IS the house: anybody who can
     * read the database can turn it back into the address with any online
     * map, without knowing the address first. That is why a home row is
     * marked (`addressKind`), keyed with the installation's secret
     * (homeCacheKey()), described as personal data in the catalogue and the
     * privacy notice, and deleted once unused for the period in force
     * (D-182, D-183). A public place's row keeps a plain SHA-256 key, which
     * anybody with an address list can test — harmless for a venue.
     */
    private static function cachePut(string $hash, float $lat, float $lng, string $provider, string $kind): void
    {
        try {
            $db = App::db();
            $stmt = $db->prepare(
                'INSERT INTO `tblGeocodeCache` (`queryHash`, `direction`, `latitude`, `longitude`, `provider`, `addressKind`) '
                . "VALUES (?, 'forward', ?, ?, ?, ?) "
                . 'ON DUPLICATE KEY UPDATE `latitude` = VALUES(`latitude`), `longitude` = VALUES(`longitude`), '
                . '`provider` = VALUES(`provider`), `hitCount` = `hitCount` + 1, `lastUsedAt` = NOW()'
            );
            if ($stmt === false) {
                return;
            }
            $kindToStore = $kind === self::KIND_PUBLIC ? self::KIND_PUBLIC : self::KIND_HOME;
            $stmt->bind_param('sddss', $hash, $lat, $lng, $provider, $kindToStore);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $e) {
            error_log('Geocoder::cachePut() failed: ' . $e->getMessage());
        }
    }
}
