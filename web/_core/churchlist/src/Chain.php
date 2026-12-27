<?php
// Path: web/_core/churchlist/src/Chain.php
/**
 * -----------------------------------------------------------------------------
 * The line from the top of the church down to one body 🔗 (D-298)
 * -----------------------------------------------------------------------------
 * A chain is a list, top first, of code, unit, name and kind: exactly the shape
 * of church-list-accepted.schema.json, which is what the portal stores when an
 * administrator accepts it and what members are shown.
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

final class Chain
{
    /**
     * @param array<int, Entry> $byUnit Every body needed, keyed by unit number.
     *
     * @return list<array{code:string, unit:int, name:string, kind:string}>|null Null when a body in the path is missing.
     */
    public static function build(array $byUnit, Entry $leaf): ?array
    {
        $chain = [];
        foreach ($leaf->path as $unit) {
            if (isset($byUnit[$unit]) !== true) {
                return null;
            }
            $e       = $byUnit[$unit];
            $chain[] = ['code' => $e->code, 'unit' => $e->unit, 'name' => $e->name, 'kind' => $e->kind];
        }

        return $chain;
    }
}
