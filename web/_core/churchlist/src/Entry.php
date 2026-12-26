<?php
// Path: web/_core/churchlist/src/Entry.php
/**
 * -----------------------------------------------------------------------------
 * One body from the published list 🏛️ (D-298)
 * -----------------------------------------------------------------------------
 * Only the five fields the portal may keep (an allow-list): the church's own
 * code, its unit number, its name, its kind, and the path of unit numbers
 * above it. Every other field of the answer is dropped by OrgList.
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

final class Entry
{
    /** @param list<int> $path Unit numbers from the top down, ending with this body's own. */
    public function __construct(
        public readonly string $code,
        public readonly int $unit,
        public readonly string $kind,
        public readonly string $name,
        public readonly array $path,
        public readonly string $treePath,
    ) {
    }

    /** The unit number of the body directly above, or null for the top. */
    public function parentUnit(): ?int
    {
        $n = count($this->path);

        return $n > 1 ? $this->path[$n - 2] : null;
    }
}
