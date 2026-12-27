<?php
// Path: _core/ConnectionSwitch.php
/**
 * -----------------------------------------------------------------------------
 * The one on/off rule for a connection to an outside service 🔌 (D-291)
 * -----------------------------------------------------------------------------
 * Several families of outside connections (the UK government services now, and
 * a list of Adventist services later) need the same three-part rule, so it is
 * written once, here, and each family only says what its settings are called.
 *
 * THE RULE. For one service of one family, with `<family>` the first word of the
 * setting names:
 *   `<family>.<service>.withheld`  the INSTALLATION's row only. `1` means no
 *                                  organisation here may use the service. This is
 *                                  how whoever runs the installation (who may be a
 *                                  different party from an organisation's own
 *                                  administrators) says no.
 *   `<family>.<service>.enabled`   the ORGANISATION's own row only. `1` is on.
 *                                  An installation-wide `1` is IGNORED, so nobody
 *                                  can switch a service on for everybody; an
 *                                  organisation switches on only for itself.
 * The stricter level wins (D-013): withheld beats enabled. A missing row means
 * off (files may reach a server before the upgrade has run). A setting that
 * cannot be READ is a refusal, never an "off" that could be read as "allowed".
 *
 * WHAT IT DOES NOT DO. It does not know who may press a switch (the pages ask
 * `App::isAdmin()` / `App::isRootAdmin()`), does not know any service's key, and
 * knows nothing of what a service does. A service that is not built (the
 * catalogue says so) is always refused by the caller passing `$built = false`.
 *
 * Names are checked: a family and a service are letters and digits only, so a
 * posted name can never build an odd setting key.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.6.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/blob/main/docs/decisions/291-uk-government-services-connection-area.md
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class ConnectionSwitch
{
    /** Why a service may not be used. The words a page shows are chosen from these. */
    public const WHY_NOT_BUILT   = 'not-built';
    public const WHY_WITHHELD    = 'withheld';
    public const WHY_OFF         = 'off';
    public const WHY_UNREADABLE  = 'unreadable';
    public const WHY_UNKNOWN     = 'unknown';

    /** Is this a name this class will build a setting key from? */
    public static function isSafeName(string $name): bool
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9]{0,39}\z/', $name) === 1;
    }

    /** The setting that says an installation withholds a service, or null for an unsafe name. */
    public static function withheldKey(string $family, string $service): ?string
    {
        return (self::isSafeName($family) && self::isSafeName($service)) ? $family . '.' . $service . '.withheld' : null;
    }

    /** The setting that says an organisation has a service on, or null for an unsafe name. */
    public static function enabledKey(string $family, string $service): ?string
    {
        return (self::isSafeName($family) && self::isSafeName($service)) ? $family . '.' . $service . '.enabled' : null;
    }

    /**
     * Does the installation withhold the service? Reads the installation's own
     * row alone, never the merged settings. Null when the row could not be read.
     * A missing row is NOT withheld (its default is "no", and nothing here is on
     * until an organisation switches it on).
     */
    public static function isWithheld(\mysqli $db, string $family, string $service): ?bool
    {
        $key = self::withheldKey($family, $service);
        if ($key === null) {
            return null;
        }
        $row = self::read($db, $key, null);

        return $row === false ? null : ($row === '1');
    }

    /**
     * Has this organisation switched the service on? Reads the organisation's
     * OWN row alone: an installation-wide row is ignored on purpose. Null when
     * the row could not be read; a missing row is off.
     */
    public static function isEnabled(\mysqli $db, int $siteId, string $family, string $service): ?bool
    {
        $key = self::enabledKey($family, $service);
        if ($key === null || $siteId < 1) {
            return null;
        }
        $row = self::read($db, $key, $siteId);

        return $row === false ? null : ($row === '1');
    }

    /**
     * May this organisation use the service now? Null when yes, else one of the
     * WHY_ words. Withheld is asked before off, so the page says why.
     */
    public static function whyNotAllowed(\mysqli $db, int $siteId, string $family, string $service, bool $built): ?string
    {
        if (self::isSafeName($family) !== true || self::isSafeName($service) !== true) {
            return self::WHY_UNKNOWN;
        }
        if ($built !== true) {
            return self::WHY_NOT_BUILT;
        }
        $withheld = self::isWithheld($db, $family, $service);
        if ($withheld === null) {
            return self::WHY_UNREADABLE;
        }
        if ($withheld === true) {
            return self::WHY_WITHHELD;
        }
        $enabled = self::isEnabled($db, $siteId, $family, $service);
        if ($enabled === null) {
            return self::WHY_UNREADABLE;
        }

        return $enabled === true ? null : self::WHY_OFF;
    }

    /**
     * Switch a service on or off for ONE organisation. Switching ON is refused
     * while the installation withholds it (and when it cannot be read); switching
     * OFF is always allowed. The row is written in one statement.
     *
     * @return string 'saved', 'withheld', 'unreadable' or 'failed'
     */
    public static function setEnabled(\mysqli $db, int $siteId, string $family, string $service, bool $on): string
    {
        $key = self::enabledKey($family, $service);
        if ($key === null || $siteId < 1) {
            return 'failed';
        }
        if ($on === true) {
            $withheld = self::isWithheld($db, $family, $service);
            if ($withheld === null) {
                return 'unreadable';
            }
            if ($withheld === true) {
                return 'withheld';
            }
        }

        return self::write($db, $key, $on === true ? '1' : '0', $siteId) ? 'saved' : 'failed';
    }

    /** Withhold, or stop withholding, a service for the whole installation. A global administrator's act (the page asks). */
    public static function setWithheld(\mysqli $db, string $family, string $service, bool $withheld): bool
    {
        $key = self::withheldKey($family, $service);

        return $key !== null && self::write($db, $key, $withheld === true ? '1' : '0', null);
    }

    /**
     * An installation-only yes/no setting (for example "an organisation may use the
     * installation's key"). Null when it could not be read; a missing row is no.
     */
    public static function installationFlag(\mysqli $db, string $key): ?bool
    {
        if (self::isSafeKey($key) !== true) {
            return null;
        }
        $row = self::read($db, $key, null);

        return $row === false ? null : ($row === '1');
    }

    /** Write an installation-only yes/no setting. A global administrator's act (the page asks). */
    public static function setInstallationFlag(\mysqli $db, string $key, bool $on): bool
    {
        return self::isSafeKey($key) === true && self::write($db, $key, $on === true ? '1' : '0', null);
    }

    /** A setting key of two to four dotted words: the only shape this class reads or writes. */
    private static function isSafeKey(string $key): bool
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9]*(\.[A-Za-z][A-Za-z0-9]*){1,3}\z/', $key) === 1;
    }

    /**
     * One stored value at one level: the text, null for no row, false for "could
     * not be read".
     */
    private static function read(\mysqli $db, string $key, ?int $siteId): string|false|null
    {
        try {
            if ($siteId === null) {
                $stmt = $db->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL LIMIT 1');
                if ($stmt === false) {
                    return false;
                }
                $stmt->bind_param('s', $key);
            } else {
                $stmt = $db->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ? LIMIT 1');
                if ($stmt === false) {
                    return false;
                }
                $stmt->bind_param('si', $key, $siteId);
            }
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        } catch (\Throwable) {
            return false;
        }

        return is_array($row) === true ? trim((string) $row['settingValue']) : null;
    }

    /** Write one row in ONE statement, keyed on the table's own unique key. */
    private static function write(\mysqli $db, string $key, string $value, ?int $siteId): bool
    {
        try {
            $stmt = $db->prepare(
                'INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`, `updatedAt`) '
                . 'VALUES (?, ?, 0, ?, NOW()) '
                . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`), `updatedAt` = NOW()'
            );
            if ($stmt === false) {
                return false;
            }
            $stmt->bind_param('ssi', $key, $value, $siteId);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable) {
            return false;
        }

        return true;
    }
}
