<?php
// Path: _core/HolidayPlace.php
/**
 * -----------------------------------------------------------------------------
 * Public holidays: suggesting the place 📍 (D-288, D-290)
 * -----------------------------------------------------------------------------
 * The administrator page SUGGESTS a country (and, for the UK, a nation) from
 * what the organisation has already told the portal, and the administrator
 * confirms. Nothing here ever chooses: the suggestion is shown with its reason
 * and the choice on the page starts EMPTY, so nothing is stored that nobody
 * confirmed (D-288).
 *
 * WHAT IT READS, AND ONLY THAT. The organisation's country
 * (`Countries::ofOrganisation()`) and the organisation's OWN address rows
 * (`org.address.region` and `org.address.postcode`, read from this
 * organisation's row and not from the merged settings, so one organisation is
 * never placed by another's address). It makes no outside request: the
 * Ordnance Survey aid is a separate, later step that an administrator presses.
 *
 * THE POSTCODE RULE IS A RULE OF THUMB, which is why the administrator
 * confirms. A UK postcode area is the one or two letters at its start. Areas
 * wholly or mostly in Northern Ireland, Scotland or England and Wales are
 * listed below; the border areas (TD, DG, CA, NE) give NO suggestion because a
 * postcode there may be on either side. An area not in the list, or a
 * postcode that cannot be read, gives none. The Isle of Man, Jersey and
 * Guernsey are their own countries (IM, JE, GG), never "UK".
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

final class HolidayPlace
{
    /** Postcode areas that are Northern Ireland's. */
    private const AREAS_NORTHERN_IRELAND = ['BT'];

    /** Postcode areas that are Scotland's. */
    private const AREAS_SCOTLAND = ['AB', 'DD', 'EH', 'FK', 'G', 'HS', 'IV', 'KA', 'KW', 'KY', 'ML', 'PA', 'PH', 'ZE'];

    /** Postcode areas that straddle a border: no suggestion is made for them. */
    private const AREAS_BORDER = ['TD', 'DG', 'CA', 'NE'];

    /** Postcode areas that are England's or Wales's (the two share one list). */
    private const AREAS_ENGLAND_AND_WALES = [
        'AL', 'B', 'BA', 'BB', 'BD', 'BH', 'BL', 'BN', 'BR', 'BS', 'CB', 'CF', 'CH', 'CM', 'CO', 'CR', 'CT', 'CV',
        'CW', 'DA', 'DE', 'DH', 'DL', 'DN', 'DT', 'DY', 'E', 'EC', 'EN', 'EX', 'FY', 'GL', 'GU', 'HA', 'HD', 'HG',
        'HP', 'HR', 'HU', 'HX', 'IG', 'IP', 'KT', 'L', 'LA', 'LD', 'LE', 'LL', 'LN', 'LS', 'LU', 'M', 'ME', 'MK',
        'N', 'NG', 'NN', 'NP', 'NR', 'NW', 'OL', 'OX', 'PE', 'PL', 'PO', 'PR', 'RG', 'RH', 'RM', 'S', 'SA', 'SE',
        'SG', 'SK', 'SL', 'SM', 'SN', 'SO', 'SP', 'SR', 'SS', 'ST', 'SW', 'SY', 'TA', 'TF', 'TN', 'TQ', 'TR', 'TS',
        'TW', 'UB', 'W', 'WA', 'WC', 'WD', 'WF', 'WN', 'WR', 'WS', 'WV', 'YO',
    ];

    /** Postcode areas that belong to a country of their own. */
    private const AREAS_OTHER_COUNTRY = ['IM' => 'IM', 'JE' => 'JE', 'GY' => 'GG'];

    /**
     * The suggestion for one organisation.
     *
     * @return array{country:string, region:?string, why:string}
     *         `country` is '' when none is known; `region` is null when none
     *         is suggested; `why` is a plain sentence for the page.
     */
    public static function suggest(\mysqli $db, int $siteId): array
    {
        $country = Countries::ofOrganisation($siteId);
        $own     = self::ownAddress($db, $siteId);
        $postcode = $own['postcode'];

        // 🏝️ A Crown dependency's postcode names a country of its own.
        $area = self::postcodeArea($postcode);
        if ($area !== null && isset(self::AREAS_OTHER_COUNTRY[$area]) === true
            && ($country === '' || $country === 'GB' || $country === self::AREAS_OTHER_COUNTRY[$area])) {
            $code = self::AREAS_OTHER_COUNTRY[$area];

            return ['country' => $code, 'region' => null, 'why' => 'the postcode begins ' . $area . ', which is not part of the UK'];
        }

        if ($country === '') {
            return [
                'country' => '',
                'region'  => null,
                'why'     => 'this organisation has no country set (set it at Admin, Settings, Organisation)',
            ];
        }
        if ($country !== 'GB') {
            return ['country' => $country, 'region' => null, 'why' => 'the organisation\'s country is ' . Countries::name($country)];
        }

        $nation = self::nationFromText($own['region']);
        if ($nation !== null) {
            return ['country' => 'GB', 'region' => $nation, 'why' => 'the organisation\'s address names that nation'];
        }
        $nation = self::nationFromPostcode($postcode);
        if ($nation !== null) {
            return ['country' => 'GB', 'region' => $nation, 'why' => 'the postcode begins ' . (string) $area];
        }

        return [
            'country' => 'GB',
            'region'  => null,
            'why'     => ($postcode === '')
                ? 'the organisation\'s country is the United Kingdom, but no postcode is stored to say which nation'
                : 'the organisation\'s country is the United Kingdom, but the postcode does not say which nation (it may be on a border)',
        ];
    }

    /**
     * The UK nation (the list's own key) a postcode points to, or null.
     * Lower case, no space and an outward half alone ("eh1") all work.
     */
    public static function nationFromPostcode(string $postcode): ?string
    {
        $area = self::postcodeArea($postcode);
        if ($area === null || in_array($area, self::AREAS_BORDER, true) === true) {
            return null;
        }
        if (in_array($area, self::AREAS_NORTHERN_IRELAND, true) === true) {
            return 'northern-ireland';
        }
        if (in_array($area, self::AREAS_SCOTLAND, true) === true) {
            return 'scotland';
        }
        if (in_array($area, self::AREAS_ENGLAND_AND_WALES, true) === true) {
            return 'england-and-wales';
        }

        return null;
    }

    /** The postcode's area letters (one or two), or null when it cannot be read as a UK postcode. */
    public static function postcodeArea(string $postcode): ?string
    {
        $compact = strtoupper((string) preg_replace('/\s+/', '', trim($postcode)));
        if (preg_match('/^([A-Z]{1,2})[0-9][A-Z0-9]?(?:[0-9][A-Z]{2})?$/', $compact, $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    /** A nation named in a county or region box, or null. */
    public static function nationFromText(string $text): ?string
    {
        $t = strtolower(trim($text));
        if ($t === '') {
            return null;
        }
        if (str_contains($t, 'northern ireland') === true) {
            return 'northern-ireland';
        }
        if (str_contains($t, 'scotland') === true) {
            return 'scotland';
        }
        if (str_contains($t, 'wales') === true || str_contains($t, 'england') === true) {
            return 'england-and-wales';
        }

        return null;
    }

    /**
     * This organisation's OWN region and postcode rows. Not the merged
     * settings: an installation-wide row (or another organisation's) must
     * never place this one.
     *
     * @return array{region:string, postcode:string}
     */
    private static function ownAddress(\mysqli $db, int $siteId): array
    {
        $out = ['region' => '', 'postcode' => ''];
        try {
            $stmt = $db->prepare(
                "SELECT `settingKey`, `settingValue` FROM `tblSettings` WHERE `siteID` = ? "
                . "AND `settingKey` IN ('org.address.region', 'org.address.postcode')"
            );
            $stmt->bind_param('i', $siteId);
            $stmt->execute();
            $result = $stmt->get_result();
            while (($row = $result->fetch_assoc()) !== null) {
                $key = ($row['settingKey'] === 'org.address.region') ? 'region' : 'postcode';
                $out[$key] = trim((string) $row['settingValue']);
            }
            $stmt->close();
        } catch (\Throwable $ignored) {
            // "Nothing known" is the honest answer to a read that failed.
        }

        return $out;
    }
}
