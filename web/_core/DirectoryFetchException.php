<?php
// Path: web/_core/DirectoryFetchException.php
/**
 * -----------------------------------------------------------------------------
 * DirectoryFetchException: a directory read that must change nothing 🚫
 * -----------------------------------------------------------------------------
 * Carries ONE fixed word (a key of `DirectorySync::REASONS`) and never the
 * provider's own message, which can quote a secret or a person. See
 * `DirectoryFetch`.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class DirectoryFetchException extends \RuntimeException
{
    /** @return string The fixed word. */
    public function reason(): string
    {
        return $this->getMessage();
    }
}
