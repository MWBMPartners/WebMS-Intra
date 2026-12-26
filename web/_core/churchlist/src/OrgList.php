<?php
// Path: web/_core/churchlist/src/OrgList.php
/**
 * -----------------------------------------------------------------------------
 * Reading the Adventist organisation list 📖 (D-298)
 * -----------------------------------------------------------------------------
 * Holds the ONE address the list is asked from, and reads an answer. An answer
 * is believed only if it is whole: a partial or odd one is refused outright, so
 * an earlier good copy is never replaced by a worse one. Only the five fields
 * of Entry come out; anything else in the answer is dropped here, before the
 * portal can store or log it.
 *
 * @package   MWBM\ChurchList
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/blob/main/docs/decisions/298-adventist-organisation-list-built-now-switched-off.md
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace MWBM\ChurchList;

use MWBM\Connections\Fetcher;
use MWBM\Connections\Outcome;
use MWBM\Connections\Reading;

final class OrgList
{
    /** The one fixed address. All the bodies, open ones only (closed ones are not asked for). */
    public const ADDRESS = 'https://orgmast.adventist.info/api/orgmast/entity-lookup?EntityTypeFilter=A&IncludeAll=true';

    public const MAX_BYTES = 3145728;
    public const SECONDS = 20;
    public const REDIRECTS = 0;

    public const MAX_NAME = 200;
    public const MAX_PATH = 255;

    /** The top body's kind. */
    public const TOP_KIND = 'AG';

    public function __construct(private readonly Fetcher $fetcher)
    {
    }

    public function fetch(): Outcome
    {
        $got = Reading::body($this->fetcher, self::ADDRESS, self::MAX_BYTES, self::SECONDS, self::REDIRECTS);
        if ($got->ok !== true) {
            return $got;
        }

        return self::parse((string) $got->data);
    }

    /**
     * Read the answer. On success its data is `list<Entry>`.
     *
     * Refused unless: `totalCount` equals the number of items and is not 0; each
     * item has all five fields, a code of 6 letters or digits, a positive unit
     * number and a name of 1 to 200 characters; no code or number twice; each
     * path ends with the body itself and names no body twice; every body in a
     * path is present; exactly one body has nothing above it, of kind AG.
     */
    public static function parse(string $json): Outcome
    {
        $bad  = Outcome::failed(Outcome::NOT_UNDERSTOOD);
        $data = Reading::json($json);
        if ($data === null || is_array($data['items'] ?? null) !== true || array_is_list($data['items']) !== true) {
            return $bad;
        }
        $items = $data['items'];
        $total = $data['totalCount'] ?? null;
        if (is_int($total) !== true || $total < 1 || $total !== count($items)) {
            return $bad;
        }
        $entries = [];
        $codes   = [];
        $units   = [];
        foreach ($items as $item) {
            if (is_array($item) !== true) {
                return $bad;
            }
            $code = $item['orgMastCode'] ?? null;
            $unit = $item['orgUnitId'] ?? null;
            $kind = $item['entityTypeCode'] ?? null;
            $raw  = $item['entityName'] ?? null;
            $tree = $item['orgUnitTreePath'] ?? null;
            if (is_string($code) !== true || preg_match('/^[A-Za-z0-9]{6}\z/', $code) !== 1
                || is_int($unit) !== true || $unit < 1 || $unit > 4294967295
                || is_string($kind) !== true || preg_match('/^[A-Z]{1,12}\z/', $kind) !== 1
                || is_string($raw) !== true || is_string($tree) !== true
                || strlen($tree) > self::MAX_PATH || preg_match('/^(\|[0-9]{1,10}\|){1,30}\z/', $tree) !== 1) {
                return $bad;
            }
            $name = Reading::plainText($raw, self::MAX_NAME + 1);
            if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
                return $bad;
            }
            // The shape was checked above: `|1||2|`, so trimming the ends leaves numbers joined by `||`.
            $path = array_map(static fn (string $p): int => (int) $p, explode('||', trim($tree, '|')));
            if ($path[count($path) - 1] !== $unit || count(array_unique($path)) !== count($path)) {
                return $bad;
            }
            $upper = strtoupper($code);
            if (isset($codes[$upper]) === true || isset($units[$unit]) === true) {
                return $bad;
            }
            $codes[$upper] = true;
            $units[$unit]  = true;
            $entries[]     = new Entry($code, $unit, $kind, $name, $path, $tree);
        }
        $tops = 0;
        foreach ($entries as $entry) {
            if (count($entry->path) === 1) {
                if ($entry->kind !== self::TOP_KIND) {
                    return $bad;
                }
                $tops++;
            }
            foreach ($entry->path as $step) {
                if (isset($units[$step]) !== true) {
                    return $bad;
                }
            }
        }

        return $tops === 1 ? Outcome::success($entries) : $bad;
    }
}
