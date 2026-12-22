<?php
/**
 * -----------------------------------------------------------------------------
 * 🔎 One place a typed search word becomes a safe match (M17)
 * -----------------------------------------------------------------------------
 * Path: web/_core/ListSearch.php
 *
 * A search box on a list page is ANDed onto the page's OWN existing WHERE
 * clause, never put in place of it: the page's rule for what a visitor may see
 * (directory visibility, published and not deleted) stays in force whatever is
 * typed. This class only makes the typed word safe.
 *
 * `%`, `_` and the escape character `\` are wildcards or escapes inside a SQL
 * LIKE pattern, so a person searching for "100%" would otherwise match
 * everything. `likePattern()` escapes all three, and the SQL that uses it must
 * say `ESCAPE '\\'` (written `ESCAPE '\\\\'` inside a PHP string).
 *
 * `termFrom()` takes the raw request value: `?q[]=x` is an array, and
 * `trim()` on it would throw, so anything that is not a string is "no search".
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd
 * @copyright All Rights Reserved
 */

declare(strict_types=1);

namespace Portal\Core;

final class ListSearch
{
    /** The longest word searched for; longer is cut, never refused. */
    public const MAX_LENGTH = 100;

    /** The typed word, tidied, or '' for "no search". */
    public static function termFrom(mixed $raw): string
    {
        if (is_string($raw) === false) {
            return '';
        }

        return mb_substr(trim($raw), 0, self::MAX_LENGTH);
    }

    /** `%word%` with the three special characters escaped with `\`. */
    public static function likePattern(string $term): string
    {
        return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term) . '%';
    }

    /** The same match done in PHP, for a list already fetched. Literal, case-blind. */
    public static function contains(?string $haystack, string $term): bool
    {
        return $term === '' || mb_stripos((string) $haystack, $term) !== false;
    }
}
