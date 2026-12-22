<?php
// Path: web/_core/ukgov/src/OsKeyText.php
/**
 * -----------------------------------------------------------------------------
 * OsKeyText — is this text even shaped like an Ordnance Survey key? 🔑
 * -----------------------------------------------------------------------------
 * A key is used inside an address, so what is put there must be safe to put
 * there: letters, digits, hyphen and underscore only, a sensible length. This
 * class checks the SHAPE only. It cannot tell whether Ordnance Survey will
 * accept the key; the service does that and says `key-refused`.
 *
 * It never repeats the key: the only things it returns are the fixed outcomes.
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

use MWBM\Connections\Outcome;

final class OsKeyText
{
    /** Null when the text is usable, otherwise the outcome to give straight back (no request is made). */
    public static function check(#[\SensitiveParameter] string $key): ?Outcome
    {
        if (trim($key) === '') {
            return Outcome::failed(Outcome::NO_KEY);
        }
        if (preg_match('/^[A-Za-z0-9_-]{8,128}\z/', $key) !== 1) {
            return Outcome::failed(Outcome::KEY_REFUSED);
        }

        return null;
    }
}
