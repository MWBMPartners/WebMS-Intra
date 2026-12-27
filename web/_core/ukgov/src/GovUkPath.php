<?php
// Path: web/_core/ukgov/src/GovUkPath.php
/**
 * -----------------------------------------------------------------------------
 * GovUkPath — is this a safe path on the GOV.UK website? 🧭
 * -----------------------------------------------------------------------------
 * A GOV.UK page is named by its PATH (`/guidance/gift-aid`). This is the one
 * test of what may be accepted as one, used both before asking for a page and
 * before believing a link in a search answer. It is deliberately narrow:
 *
 *   - it starts with exactly one `/` (so never `//host`, which would name
 *     another website) and is at most 200 characters;
 *   - only letters, digits and `/ . _ - ~` (so no `?`, `#`, `\`, `%`, space,
 *     colon or control character) and no `..` or `//` anywhere.
 *
 * It names a place on www.gov.uk only. The host is a fixed constant in the
 * classes that use a path: a path can never choose the host. Matching the
 * host by "ends with gov.uk" is exactly the mistake this avoids
 * (`evil-www.gov.uk`): the host is never read from the data at all.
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

final class GovUkPath
{
    public const MAX_LENGTH = 200;

    /** True only for a path this library is willing to ask for or to show a link to. */
    public static function isSafe(mixed $path): bool
    {
        if (is_string($path) !== true || strlen($path) < 2 || strlen($path) > self::MAX_LENGTH) {
            return false;
        }
        if (preg_match('#^/[A-Za-z0-9._~/-]+\z#', $path) !== 1) {
            return false;
        }

        return strpos($path, '..') === false && strpos($path, '//') === false;
    }
}
