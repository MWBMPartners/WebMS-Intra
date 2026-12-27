<?php
// Path: web/_core/ukgov/src/Nation.php
/**
 * -----------------------------------------------------------------------------
 * Nation — the words for "which part of the UK" 🗺️
 * -----------------------------------------------------------------------------
 * What the postcode look-ups say about a place, in a fixed set of words:
 * `england`, `wales`, `scotland`, `northern-ireland`, `outside-uk` (the
 * Channel Islands and the Isle of Man, which are not part of the UK), `mixed`
 * (the answer named more than one) and `none` (nothing was found).
 *
 * Turning one of these into one of the government's three bank-holiday lists
 * is the holidays feature's job, not this library's: England and Wales share
 * one list, so it is not a one-to-one match.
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

final class Nation
{
    public const ENGLAND = 'england';
    public const WALES = 'wales';
    public const SCOTLAND = 'scotland';
    public const NORTHERN_IRELAND = 'northern-ireland';
    public const OUTSIDE_UK = 'outside-uk';
    public const MIXED = 'mixed';
    public const NONE = 'none';

    /**
     * What Ordnance Survey's one-letter country code means. E, W, S and N are
     * the four nations; L (Channel Islands) and M (Isle of Man) are not part of
     * the UK. The letters are as Ordnance Survey's published code list gives them
     * (checked 25 December 2026; no real answer seen, there being no key). An
     * unknown letter is refused, never guessed.
     */
    private const CODES = [
        'E' => self::ENGLAND,
        'W' => self::WALES,
        'S' => self::SCOTLAND,
        'N' => self::NORTHERN_IRELAND,
        'L' => self::OUTSIDE_UK,
        'M' => self::OUTSIDE_UK,
    ];

    /** What Ordnance Survey's place-name service writes for a country. */
    private const NAMES = [
        'england'          => self::ENGLAND,
        'wales'            => self::WALES,
        'scotland'         => self::SCOTLAND,
        'northern ireland' => self::NORTHERN_IRELAND,
        'channel islands'  => self::OUTSIDE_UK,
        'isle of man'      => self::OUTSIDE_UK,
        'jersey'           => self::OUTSIDE_UK,
        'guernsey'         => self::OUTSIDE_UK,
    ];

    /**
     * The letter Ordnance Survey uses for a record it has put in NO country,
     * because it lies outside the land boundaries it uses. It was once read as
     * "Jersey", which is wrong (Gate 0, #1272). It says nothing about the
     * postcode, so such a record is left out of the answer.
     */
    public const UNASSIGNED_CODE = 'J';

    /** The nation for a one-letter country code, or null if the letter is not known. */
    public static function fromCode(mixed $code): ?string
    {
        return is_string($code) === true ? (self::CODES[strtoupper(trim($code))] ?? null) : null;
    }

    /** The nation for a country's name as written by the place-name service, or null if not known. */
    public static function fromName(mixed $name): ?string
    {
        return is_string($name) === true ? (self::NAMES[strtolower(trim($name))] ?? null) : null;
    }

    /**
     * One answer from several: none if there are none, the nation if they all
     * agree, `mixed` if they do not.
     *
     * @param list<string> $nations
     */
    public static function together(array $nations): string
    {
        $unique = array_values(array_unique($nations));
        if ($unique === []) {
            return self::NONE;
        }

        return count($unique) === 1 ? $unique[0] : self::MIXED;
    }

    /** @return list<string> */
    public static function all(): array
    {
        return [self::ENGLAND, self::WALES, self::SCOTLAND, self::NORTHERN_IRELAND, self::OUTSIDE_UK, self::MIXED, self::NONE];
    }
}
