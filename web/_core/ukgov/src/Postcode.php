<?php
// Path: web/_core/ukgov/src/Postcode.php
/**
 * -----------------------------------------------------------------------------
 * Postcode — is this a full UK postcode, and nothing more? 📮
 * -----------------------------------------------------------------------------
 * The two Ordnance Survey services are only ever asked about a POSTCODE. This
 * class is the gate: anything that is not a complete UK postcode is refused
 * BEFORE any request is made, so a house number, a street, a name or a whole
 * address typed into the wrong box can never leave the portal.
 *
 * `normalise()` accepts capitals or lower case, with or without the space, and
 * gives back the one standard form (`SW1A 2AA`). Anything with a word, a
 * number or a symbol too many comes back null.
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

final class Postcode
{
    /**
     * The postcode a test sends instead of the organisation's own: a public
     * building's, so a test of the connection tells nobody anything about the
     * organisation.
     */
    public const EXAMPLE = 'SW1A 2AA';

    /**
     * The pattern the government publishes for a full UK postcode (outward
     * code, a space, inward code), applied to capitals with one space.
     */
    private const PATTERN = '/^(GIR 0AA|[A-PR-UWYZ]([0-9]{1,2}|([A-HK-Y][0-9]([0-9ABEHMNPRV-Y])?)|[0-9][A-HJKPSTUW]|[A-HK-Y][0-9][ABEHMNPRV-Y]) [0-9][ABD-HJLNP-UW-Z]{2})\z/';

    /** The standard form of a full UK postcode, or null if the text is anything else. */
    public static function normalise(string $text): ?string
    {
        $trimmed = trim($text);
        // Only letters, digits and at most one run of spaces: a comma, a house
        // number plus street, or a second line makes it "not only a postcode".
        if ($trimmed === '' || strlen($trimmed) > 8 || preg_match('/^[A-Za-z0-9]+ ?[A-Za-z0-9]+\z/', $trimmed) !== 1) {
            return null;
        }
        $compact = strtoupper(str_replace(' ', '', $trimmed));
        if (strlen($compact) < 5 || strlen($compact) > 7) {
            return null;
        }
        $standard = substr($compact, 0, -3) . ' ' . substr($compact, -3);

        return preg_match(self::PATTERN, $standard) === 1 ? $standard : null;
    }

    /** The letters a postcode starts with (`SW`, `BT`), or '' if it is not a full postcode. */
    public static function area(string $text): string
    {
        $standard = self::normalise($text);
        if ($standard === null) {
            return '';
        }

        return preg_match('/^[A-Z]+/', $standard, $found) === 1 ? $found[0] : '';
    }
}
