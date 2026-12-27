<?php
// Path: _core/OsKey.php
/**
 * -----------------------------------------------------------------------------
 * The Ordnance Survey key 🗝️ (D-290; public-holidays plan, package P3)
 * -----------------------------------------------------------------------------
 * Ordnance Survey (the national mapping agency) can tell the portal which nation
 * of the UK a postcode is in, which helps an administrator choose the right list
 * of public holidays. It asks for a key, and this class is the ONE place that
 * key is judged, stored, removed and read.
 *
 * WHOSE KEY (D-290): each organisation may bring its OWN key; if it has none,
 * the installation's key (one for everybody, set by a global administrator) is
 * used. Both are optional: the portal works without either, and the
 * administrator then picks the nation by hand.
 *
 * HOW IT IS KEPT. The setting `ukgov.os.apiKey`, one row per level (an
 * organisation's own row has a `siteID`; the installation's has none), always
 * marked sensitive and sealed through `SecretSettings::seal()`. It is never
 * written any other way, never printed, never put in a box, never logged.
 * Pages say only "a key is stored" or "not set".
 *
 * RULES THAT MATTER
 *   - Saving an EMPTY box changes nothing (it keeps the stored key). Taking a key
 *     away is its own action, `remove()`, which DELETES the row so the fall-back
 *     to the installation's key works again. A stored empty text would win over
 *     the fall-back and silently switch the feature off.
 *   - An organisation's own key that cannot be opened (the portal's key file was
 *     replaced) is reported as a problem, and is NEVER quietly replaced by the
 *     installation's key: that would spend somebody else's allowance.
 *   - The key travels in the address of every request to Ordnance Survey, so it is
 *     restricted to the letters, digits and `_ - .` such a key is made of.
 *     Anything else, a space, a control character, a quote, an over-long text,
 *     is refused with a sentence, never cleaned up and stored.
 *   - There is no "Check" button and nothing here claims the key works: the
 *     portal cannot know without asking Ordnance Survey, and this class asks
 *     nobody.
 *
 * WHAT IT CANNOT DO. It cannot tell a key that Ordnance Survey would refuse from
 * one it would accept. It does not decide who may call it: the two pages ask
 * `App::isAdmin()` for an organisation's own key and `App::isRootAdmin()` for
 * the installation's, and say so.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.6.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/blob/main/docs/decisions/290-public-holidays-choices.md
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class OsKey
{
    /** The setting's name, at both levels. */
    public const SETTING = 'ukgov.os.apiKey';

    /** The longest key accepted. Real keys are 32 characters; this leaves room. */
    public const MAX_LENGTH = 100;

    /** The shortest key accepted: the library never sends a shorter one. */
    public const MIN_LENGTH = 8;

    /** What a level holds. */
    public const NOT_SET    = 'not-set';
    public const STORED     = 'stored';
    public const UNREADABLE = 'unreadable';

    /** Whose key is in force. */
    public const WHOSE_OWN          = 'own';
    public const WHOSE_INSTALLATION = 'installation';
    public const WHOSE_NONE         = 'none';
    public const WHOSE_PROBLEM      = 'own-unreadable';

    /**
     * ✋ A typed key as a sentence of refusal, or null when it may be stored.
     * Pass the text already trimmed; an empty text is not judged here (the caller
     * treats it as "keep what is stored").
     */
    public static function whyRefused(#[\SensitiveParameter] string $typed): ?string
    {
        if (mb_strlen($typed, 'UTF-8') > self::MAX_LENGTH) {
            return 'That key is too long to be an Ordnance Survey key. Nothing was saved.';
        }
        if (preg_match('/[\x00-\x20\x7F]/', $typed) === 1) {
            return 'A key has no spaces, line breaks or other hidden characters. Nothing was saved.';
        }
        if (preg_match('/^[A-Za-z0-9_\-]+$/D', $typed) !== 1) {
            return 'A key uses only letters, digits and the signs _ and -. Nothing was saved.';
        }
        // The same rule the library applies before it sends anything (`OsKeyText::check()`):
        // a key it would never send must not be stored under a page that says it "was refused" (check round 1, F5).
        if (mb_strlen($typed, 'UTF-8') < self::MIN_LENGTH) {
            return 'That key is too short to be an Ordnance Survey key (at least ' . self::MIN_LENGTH . ' characters). Nothing was saved.';
        }

        return null;
    }

    /**
     * 📖 What one level holds, never the key. `$siteId` null is the installation.
     *
     * @return string NOT_SET, STORED or UNREADABLE (a row the portal's key does not open)
     */
    public static function stateAt(\mysqli $db, ?int $siteId): string
    {
        $row = self::row($db, $siteId);
        if ($row === false) {
            return self::UNREADABLE; // the read itself failed: not "no key" (check round 1, F6)
        }
        if ($row === null) {
            return self::NOT_SET;
        }
        $state = SecretSettings::state(1, $row['settingValue']);
        if ($state === SecretSettings::STATE_PROTECTED) {
            return self::STORED;
        }
        if ($state === SecretSettings::STATE_UNPROTECTED) {
            return self::UNREADABLE;
        }

        return self::NOT_SET;
    }

    /**
     * 🔍 Which key is in force for an organisation, for a page to describe.
     *
     * @return array{own:string, installation:string, whose:string}
     */
    public static function status(\mysqli $db, int $siteId): array
    {
        $own  = self::stateAt($db, $siteId);
        $inst = self::stateAt($db, null);
        if ($own === self::STORED) {
            $whose = self::WHOSE_OWN;
        } elseif ($own === self::UNREADABLE) {
            // NEVER the installation's key here: see the class note.
            $whose = self::WHOSE_PROBLEM;
        } elseif ($inst === self::STORED) {
            $whose = self::WHOSE_INSTALLATION;
        } else {
            $whose = self::WHOSE_NONE;
        }

        return ['own' => $own, 'installation' => $inst, 'whose' => $whose];
    }

    /**
     * 🔑 The key to send for an organisation, or null when there is none to use.
     * The ONLY place the plain key is opened. Callers must never print or log
     * it, and must put it only in the request's address.
     */
    public static function keyFor(\mysqli $db, int $siteId): ?string
    {
        $status = self::status($db, $siteId);
        if ($status['whose'] === self::WHOSE_OWN) {
            return self::open($db, $siteId);
        }
        if ($status['whose'] === self::WHOSE_INSTALLATION) {
            return self::open($db, null);
        }

        return null;
    }

    /**
     * 💾 Store a key at one level. The row is written in ONE statement keyed on
     * the table's own unique key, so two presses at once leave one row.
     *
     * @return string 'saved', 'refused' (see whyRefused) or 'failed' (could not be sealed or written)
     */
    public static function store(\mysqli $db, ?int $siteId, #[\SensitiveParameter] string $typed): string
    {
        if ($typed === '' || self::whyRefused($typed) !== null) {
            return 'refused';
        }
        $sealed = SecretSettings::seal($typed);
        if ($sealed === null || $sealed === '') {
            return 'failed';
        }
        $key = self::SETTING;
        try {
            $stmt = $db->prepare(
                'INSERT INTO tblSettings (settingKey, settingValue, isSensitive, siteID, updatedAt) '
                . 'VALUES (?, ?, 1, ?, NOW()) '
                . 'ON DUPLICATE KEY UPDATE settingValue = VALUES(settingValue), isSensitive = 1, updatedAt = NOW()'
            );
            if ($stmt === false) {
                return 'failed';
            }
            $stmt->bind_param('ssi', $key, $sealed, $siteId);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable) {
            return 'failed';
        }

        return 'saved';
    }

    /**
     * 🗑️ Delete the row at one level, so the fall-back works again.
     *
     * @return bool true when the row is gone (or never was)
     */
    public static function remove(\mysqli $db, ?int $siteId): bool
    {
        $key = self::SETTING;
        try {
            if ($siteId === null) {
                $stmt = $db->prepare('DELETE FROM tblSettings WHERE settingKey = ? AND siteID IS NULL');
                if ($stmt === false) {
                    return false;
                }
                $stmt->bind_param('s', $key);
            } else {
                $stmt = $db->prepare('DELETE FROM tblSettings WHERE settingKey = ? AND siteID = ?');
                if ($stmt === false) {
                    return false;
                }
                $stmt->bind_param('si', $key, $siteId);
            }
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /** @return array{settingValue:mixed}|null|false the stored row at one level, null when there is none, false when the read failed */
    private static function row(\mysqli $db, ?int $siteId): array|false|null
    {
        $key = self::SETTING;
        try {
            if ($siteId === null) {
                $stmt = $db->prepare('SELECT settingValue FROM tblSettings WHERE settingKey = ? AND siteID IS NULL LIMIT 1');
                if ($stmt === false) {
                    return false;
                }
                $stmt->bind_param('s', $key);
            } else {
                $stmt = $db->prepare('SELECT settingValue FROM tblSettings WHERE settingKey = ? AND siteID = ? LIMIT 1');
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

        return is_array($row) === true ? $row : null;
    }

    /** The plain key at one level, or null when there is none or it will not open. */
    private static function open(\mysqli $db, ?int $siteId): ?string
    {
        $row = self::row($db, $siteId);
        if ($row === null || $row === false || is_string($row['settingValue']) === false) {
            return null;
        }
        $plain = SecretSettings::open($row['settingValue']);

        return ($plain === null || $plain === '') ? null : $plain;
    }
}
