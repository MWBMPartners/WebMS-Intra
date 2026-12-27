<?php
// Path: _core/ChurchList.php
/**
 * -----------------------------------------------------------------------------
 * The Adventist church's organisation list ⛪ (D-293, D-298)
 * -----------------------------------------------------------------------------
 * The ONE place that decides anything about it: who may use it, when it is
 * asked for, what is kept, what an organisation accepted, and what members see.
 * The reading of the list itself is `web/_core/churchlist/` (no portal code).
 *
 * THE RULES, in short (the full ones are D-298 and the pages' own words):
 *   - Only a church-type organisation, not withheld by the installation, that
 *     switched it on for itself. Asked every time; unreadable counts as off.
 *   - Only five fields of each body are kept; one copy for the whole
 *     installation, replaced in one transaction and only by a whole answer.
 *   - Pages read only that copy, never the service. Members see only the chain
 *     an administrator ACCEPTED.
 *   - Nothing about any person or organisation is ever sent.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.6.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/blob/main/docs/decisions/298-adventist-organisation-list-built-now-switched-off.md
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'churchlist' . DIRECTORY_SEPARATOR . 'autoload.php';

use MWBM\ChurchList\Chain;
use MWBM\ChurchList\Entry;
use MWBM\ChurchList\OrgList;
use MWBM\Connections\Outcome;

final class ChurchList
{
    public const FAMILY   = 'churchlist';
    public const SERVICE  = 'adventist';
    public const LIST_KEY = 'adventist';

    public const LOCKED_MESSAGE = 'The church organisation list is set at Admin, Integrations, Adventist church organisation list. Nothing was changed.';

    /** Why not, beyond the words of ConnectionSwitch. */
    public const WHY_NOT_CHURCH = 'not-church';

    /** The kinds an organisation may be ITSELF ("This is us"): conference, mission and union offices. */
    public const SELF_KINDS = ['AUC', 'AUM', 'AUOCC', 'AUOCM', 'ALC', 'ALM', 'ALR', 'ALF'];

    /** Kinds with a plain word. An unknown kind shows the name with no label. */
    public const KINDS = ['AG', 'AD', 'ADB', 'AUC', 'AUM', 'AUOCC', 'AUOCM', 'ALC', 'ALM', 'ALR', 'ALF'];

    public const EVERY_DAYS        = 30;
    public const EVERY_SPREAD_SECS = 172800;
    public const RETRY_SECS        = 86400;
    public const CHECK_NOW_SECS    = 3600;
    public const LEASE_SECS        = 300;
    public const STALE_DAYS        = 90;
    public const SEARCH_LIMIT      = 30;
    public const KEEP_PERCENT      = 80;

    /** The words the request's User-Agent says it is for. */
    private const PURPOSE = 'church organisation list';

    /** @var array<int, array<string, mixed>|null> memberPage() answers for this request. */
    private static array $memberCache = [];

    // ── 🔌 who may ──────────────────────────────────────────────────────────

    /** Does the general settings editor have to refuse this key? (Case-blind.) */
    public static function lockedInGeneralEditor(string $key): bool
    {
        return strncasecmp($key, self::FAMILY . '.', strlen(self::FAMILY) + 1) === 0;
    }

    /**
     * Is this organisation church-type? Its own `portal.industry` row if it has
     * one, else the installation's; empty means church. The same rule as
     * Denominations::isChurchOrganisation(), but for ANY organisation, which the
     * scheduled job needs. Null when it cannot be read.
     */
    public static function isChurch(\mysqli $db, int $siteId): ?bool
    {
        try {
            $stmt = $db->prepare(
                'SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = \'portal.industry\' '
                . 'AND (`siteID` = ? OR `siteID` IS NULL) ORDER BY `siteID` IS NULL LIMIT 1'
            );
            $stmt->bind_param('i', $siteId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        } catch (\Throwable) {
            return null;
        }
        $value = strtolower(trim((string) ($row['settingValue'] ?? '')));

        return $value === '' || $value === 'church';
    }

    /** Null when this organisation may use the list now, else why not (rule 1). */
    public static function whyNotAllowed(\mysqli $db, int $siteId): ?string
    {
        $church = self::isChurch($db, $siteId);
        if ($church === null) {
            return ConnectionSwitch::WHY_UNREADABLE;
        }
        if ($church === false) {
            return self::WHY_NOT_CHURCH;
        }

        return ConnectionSwitch::whyNotAllowed($db, $siteId, self::FAMILY, self::SERVICE, true);
    }

    /** @return string 'saved', 'withheld', 'not-church', 'unreadable' or 'failed' */
    public static function setEnabled(\mysqli $db, int $siteId, bool $on): string
    {
        if ($on === true) {
            $church = self::isChurch($db, $siteId);
            if ($church !== true) {
                return $church === null ? 'unreadable' : 'not-church';
            }
        }

        return ConnectionSwitch::setEnabled($db, $siteId, self::FAMILY, self::SERVICE, $on);
    }

    public static function setWithheld(\mysqli $db, bool $withheld): bool
    {
        return ConnectionSwitch::setWithheld($db, self::FAMILY, self::SERVICE, $withheld);
    }

    /** Does any active organisation have it on and may use it? Only then is anybody asked. */
    private static function anyOrganisationWants(\mysqli $db): bool
    {
        $result = $db->query('SELECT `siteID` FROM `tblSites` WHERE `isActive` = 1');
        while (($row = $result->fetch_assoc()) !== null) {
            if (self::whyNotAllowed($db, (int) $row['siteID']) === null) {
                return true;
            }
        }

        return false;
    }

    // ── 📖 the state, for the administrator's page ──────────────────────────

    /**
     * What is held, and when it was last asked for. Null before migration 517
     * has run (or when it cannot be read).
     *
     * @return array{count:int, lastSuccessUtc:?string, lastAttemptUtc:?string, problem:string}|null
     */
    public static function state(\mysqli $db): ?array
    {
        try {
            $row = $db->query(
                'SELECT `entryCount`, `lastSuccessUtc`, `lastAttemptUtc`, `lastProblem` FROM `tblChurchListFetch` '
                . "WHERE `listKey` = '" . self::LIST_KEY . "'"
            )->fetch_assoc();
        } catch (\Throwable) {
            return null;
        }

        return [
            'count'          => (int) ($row['entryCount'] ?? 0),
            'lastSuccessUtc' => isset($row['lastSuccessUtc']) ? (string) $row['lastSuccessUtc'] : null,
            'lastAttemptUtc' => isset($row['lastAttemptUtc']) ? (string) $row['lastAttemptUtc'] : null,
            'problem'        => (string) ($row['lastProblem'] ?? ''),
        ];
    }

    // ── 🌐 asking ───────────────────────────────────────────────────────────

    /**
     * The scheduled job's step. Asks only when some organisation wants the list
     * and it is due; one lease, so two runs cannot ask together. Never throws.
     *
     * @return array{ran:int, error:int, skipped:int}
     */
    public static function refreshIfDue(\mysqli $db): array
    {
        $result = ['ran' => 0, 'error' => 0, 'skipped' => 0];
        try {
            if (self::anyOrganisationWants($db) !== true
                || self::takeLease($db, '(`nextDueUtc` IS NULL OR `nextDueUtc` <= UTC_TIMESTAMP())') !== true) {
                $result['skipped'] = 1;

                return $result;
            }
            $result['ran']   = 1;
            $result['error'] = self::fetchAndStore($db) === '' ? 0 : 1;
        } catch (\Throwable $problem) {
            error_log('Church list: the scheduled step stopped: ' . get_class($problem));
            $result['error'] = 1;
        }

        return $result;
    }

    /**
     * An administrator's "Check now" (and switching on with no copy): at most
     * once an hour for the whole installation.
     *
     * @return string 'ok', 'too-soon', 'not-allowed', or the fixed word for what went wrong
     */
    public static function checkNow(\mysqli $db, int $siteId): string
    {
        if (self::whyNotAllowed($db, $siteId) !== null) {
            return 'not-allowed';
        }
        try {
            if (self::takeLease($db, '(`lastAttemptUtc` IS NULL OR `lastAttemptUtc` <= UTC_TIMESTAMP() - INTERVAL ' . self::CHECK_NOW_SECS . ' SECOND)') !== true) {
                return 'too-soon';
            }
            $problem = self::fetchAndStore($db);

            return $problem === '' ? 'ok' : $problem;
        } catch (\Throwable $problem) {
            error_log('Church list: a check stopped: ' . get_class($problem));

            return 'store-failed';
        }
    }

    /** Note the attempt and take the lease in one statement. `$when` is one of this class's own fixed conditions. */
    private static function takeLease(\mysqli $db, string $when): bool
    {
        $db->query("INSERT IGNORE INTO `tblChurchListFetch` (`listKey`) VALUES ('" . self::LIST_KEY . "')");
        $db->query(
            'UPDATE `tblChurchListFetch` SET `lastAttemptUtc` = UTC_TIMESTAMP(), '
            . '`leaseUntilUtc` = UTC_TIMESTAMP() + INTERVAL ' . self::LEASE_SECS . ' SECOND, '
            // Set BEFORE asking: a run killed while it waits must not be asked
            // again five minutes later. fetchAndStore() sets the real moment.
            . '`nextDueUtc` = UTC_TIMESTAMP() + INTERVAL ' . self::RETRY_SECS . ' SECOND '
            . "WHERE `listKey` = '" . self::LIST_KEY . "' AND (`leaseUntilUtc` IS NULL OR `leaseUntilUtc` < UTC_TIMESTAMP()) AND " . $when
        );

        return $db->affected_rows === 1;
    }

    /** Ask the one address and replace the copy. '' when stored, else a fixed word. */
    private static function fetchAndStore(\mysqli $db): string
    {
        $isTest = str_starts_with((string) ($db->query('SELECT DATABASE() AS d')->fetch_assoc()['d'] ?? ''), 'selftest_');
        $got    = (new OrgList(new UkGovFetcher($isTest, self::PURPOSE)))->fetch();
        $word   = $got->ok === true ? self::store($db, $got->data) : $got->word;
        $secs   = $word === '' ? self::EVERY_DAYS * 86400 + random_int(0, self::EVERY_SPREAD_SECS) : self::RETRY_SECS;
        $stmt   = $db->prepare(
            'UPDATE `tblChurchListFetch` SET `leaseUntilUtc` = NULL, `lastProblem` = ?, '
            . '`nextDueUtc` = UTC_TIMESTAMP() + INTERVAL ? SECOND WHERE `listKey` = ?'
        );
        $key = self::LIST_KEY;
        $stmt->bind_param('sis', $word, $secs, $key);
        $stmt->execute();
        $stmt->close();

        return $word;
    }

    /**
     * Replace the copy in ONE transaction. A list under 80% of the last one is
     * refused: it is more likely cut than true.
     *
     * @param list<Entry> $entries
     */
    private static function store(\mysqli $db, array $entries): string
    {
        try {
            $db->begin_transaction();
            $row = $db->query("SELECT `entryCount` FROM `tblChurchListFetch` WHERE `listKey` = '" . self::LIST_KEY . "' FOR UPDATE")->fetch_assoc();
            if (count($entries) * 100 < (int) ($row['entryCount'] ?? 0) * self::KEEP_PERCENT) {
                $db->rollback();

                return 'shrunk';
            }
            $db->query("DELETE FROM `tblChurchListEntry` WHERE `listKey` = '" . self::LIST_KEY . "'");
            $stmt = $db->prepare(
                'INSERT INTO `tblChurchListEntry` (`listKey`, `entryCode`, `unitID`, `parentUnitID`, `kindCode`, `entryName`, `treePath`) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?)'
            );
            $key = self::LIST_KEY;
            foreach ($entries as $e) {
                $code   = $e->code;
                $unit   = $e->unit;
                $parent = $e->parentUnit();
                $kind   = $e->kind;
                $name   = $e->name;
                $path   = $e->treePath;
                $stmt->bind_param('ssiisss', $key, $code, $unit, $parent, $kind, $name, $path);
                $stmt->execute();
            }
            $stmt->close();
            $count = count($entries);
            $stmt  = $db->prepare('UPDATE `tblChurchListFetch` SET `entryCount` = ?, `lastSuccessUtc` = UTC_TIMESTAMP() WHERE `listKey` = ?');
            $stmt->bind_param('is', $count, $key);
            $stmt->execute();
            $stmt->close();
            $db->commit();
        } catch (\Throwable $problem) {
            try {
                $db->rollback();
            } catch (\Throwable) {
                // Nothing more to do: the connection is gone.
            }
            error_log('Church list: the copy could not be stored: ' . get_class($problem));

            return 'store-failed';
        }

        return '';
    }

    // ── 🔎 reading the copy ─────────────────────────────────────────────────

    /**
     * Bodies whose name holds the typed words, at most SEARCH_LIMIT, with the
     * name of the body above each (two can share a name).
     *
     * @return list<array{code:string, name:string, kind:string, parent:string}>
     */
    public static function search(\mysqli $db, string $words): array
    {
        $words = trim(mb_substr($words, 0, 100));
        if ($words === '') {
            return [];
        }
        $like = '%' . addcslashes($words, '\\%_') . '%';
        $stmt = $db->prepare(
            'SELECT e.`entryCode`, e.`entryName`, e.`kindCode`, p.`entryName` AS `parentName` FROM `tblChurchListEntry` e '
            . 'LEFT JOIN `tblChurchListEntry` p ON p.`listKey` = e.`listKey` AND p.`unitID` = e.`parentUnitID` '
            . 'WHERE e.`listKey` = ? AND e.`entryName` LIKE ? ORDER BY e.`entryName`, e.`entryCode` LIMIT ' . self::SEARCH_LIMIT
        );
        $key = self::LIST_KEY;
        $stmt->bind_param('ss', $key, $like);
        $stmt->execute();
        $out    = [];
        $result = $stmt->get_result();
        while (($row = $result->fetch_assoc()) !== null) {
            $out[] = ['code' => (string) $row['entryCode'], 'name' => (string) $row['entryName'], 'kind' => (string) $row['kindCode'], 'parent' => (string) ($row['parentName'] ?? '')];
        }
        $stmt->close();

        return $out;
    }

    /** One body of the copy by its code, or null. */
    private static function entryBy(\mysqli $db, string $column, string|int $value): ?Entry
    {
        // $column is one of two names typed here, never a request value.
        $stmt = $db->prepare(
            'SELECT `entryCode`, `unitID`, `kindCode`, `entryName`, `treePath` FROM `tblChurchListEntry` WHERE `listKey` = ? AND '
            . ($column === 'unitID' ? '`unitID`' : '`entryCode`') . ' = ?'
        );
        $key = self::LIST_KEY;
        $stmt->bind_param($column === 'unitID' ? 'si' : 'ss', $key, $value);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null) {
            return null;
        }
        $path = array_map('intval', array_values(array_filter(explode('|', (string) $row['treePath']), static fn (string $p): bool => $p !== '')));

        return new Entry((string) $row['entryCode'], (int) $row['unitID'], (string) $row['kindCode'], (string) $row['entryName'], $path, (string) $row['treePath']);
    }

    /**
     * The chain for one code, built from the copy (never from a form).
     *
     * @return list<array{code:string, unit:int, name:string, kind:string}>|null
     */
    public static function chainFor(\mysqli $db, string $code): ?array
    {
        if (preg_match('/^[A-Za-z0-9]{6}\z/', $code) !== 1) {
            return null;
        }
        $leaf = self::entryBy($db, 'entryCode', $code);
        if ($leaf === null) {
            return null;
        }
        $byUnit = [];
        foreach ($leaf->path as $unit) {
            $e = $unit === $leaf->unit ? $leaf : self::entryBy($db, 'unitID', $unit);
            if ($e !== null) {
                $byUnit[$unit] = $e;
            }
        }

        return Chain::build($byUnit, $leaf);
    }

    // ── 🤝 what the organisation accepted ───────────────────────────────────

    /**
     * The organisation's accepted choice, or null when none (or unreadable).
     *
     * @return array{code:string, unit:int, kind:string, showMembers:bool, chain:list<array{code:string, unit:int, name:string, kind:string}>, keptHash:?string, acceptedAtUtc:string}|null
     */
    public static function match(\mysqli $db, int $siteId): ?array
    {
        try {
            $stmt = $db->prepare(
                'SELECT `entryCode`, `unitID`, `matchKind`, `showMembers`, `acceptedJson`, `keptOursHash`, `acceptedAtUtc` '
                . 'FROM `tblChurchListMatch` WHERE `siteID` = ? AND `listKey` = ?'
            );
            $key = self::LIST_KEY;
            $stmt->bind_param('is', $siteId, $key);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        } catch (\Throwable) {
            return null;
        }
        if ($row === null) {
            return null;
        }
        $chain = json_decode((string) $row['acceptedJson'], true);
        if (is_array($chain) !== true || $chain === []) {
            return null;
        }
        $clean = [];
        foreach ($chain as $step) {
            if (is_array($step) !== true || is_string($step['code'] ?? null) !== true || is_int($step['unit'] ?? null) !== true
                || is_string($step['name'] ?? null) !== true || is_string($step['kind'] ?? null) !== true) {
                return null;
            }
            $clean[] = ['code' => $step['code'], 'unit' => $step['unit'], 'name' => $step['name'], 'kind' => $step['kind']];
        }

        return [
            'code' => (string) $row['entryCode'], 'unit' => (int) $row['unitID'], 'kind' => (string) $row['matchKind'],
            'showMembers' => (int) $row['showMembers'] === 1, 'chain' => $clean,
            'keptHash' => $row['keptOursHash'] === null ? null : (string) $row['keptOursHash'], 'acceptedAtUtc' => (string) $row['acceptedAtUtc'],
        ];
    }

    /**
     * How the accepted choice compares with the copy.
     *
     * `status` is 'same', 'changed', 'gone' (no longer listed), 'number' (its code
     * is gone but the same unit number and kind are there) or 'no-copy'.
     * `quiet` is true when the administrator chose to keep theirs for exactly
     * this difference.
     *
     * @return array{status:string, chain:list<array{code:string, unit:int, name:string, kind:string}>|null, code:string, quiet:bool}|null
     */
    public static function comparison(\mysqli $db, int $siteId): ?array
    {
        $match = self::match($db, $siteId);
        if ($match === null) {
            return null;
        }
        $state = self::state($db);
        if ($state === null || $state['count'] === 0) {
            return ['status' => 'no-copy', 'chain' => null, 'code' => '', 'quiet' => true];
        }
        $accepted = $match['chain'];
        $leaf     = $accepted[count($accepted) - 1];
        $chain    = self::chainFor($db, $match['code']);
        $status   = 'same';
        $code     = $match['code'];
        if ($chain === null) {
            $other = self::entryBy($db, 'unitID', $match['unit']);
            if ($other !== null && $other->kind === $leaf['kind']) {
                $status = 'number';
                $code   = $other->code;
                $chain  = self::chainFor($db, $code);
            } else {
                $status = 'gone';
            }
        } elseif ($chain !== $accepted) {
            $status = 'changed';
        }
        $quiet = $status === 'same' || ($match['keptHash'] !== null && hash_equals($match['keptHash'], self::differenceHash($status, $chain)));

        return ['status' => $status, 'chain' => $chain, 'code' => $code, 'quiet' => $quiet];
    }

    private static function differenceHash(string $status, ?array $chain): string
    {
        return hash('sha256', $status . '|' . json_encode($chain));
    }

    /**
     * Accept a body from the copy, as "we belong to it" or "this is us".
     *
     * @return string 'saved', 'not-allowed', 'unknown', 'not-self' or 'failed'
     */
    public static function accept(\mysqli $db, int $siteId, string $code, string $matchKind): string
    {
        if (self::whyNotAllowed($db, $siteId) !== null) {
            return 'not-allowed';
        }
        if ($matchKind !== 'belongs' && $matchKind !== 'self') {
            return 'unknown';
        }
        try {
            $chain = self::chainFor($db, $code);
            if ($chain === null) {
                return 'unknown';
            }
            $leaf = $chain[count($chain) - 1];
            if ($matchKind === 'self' && in_array($leaf['kind'], self::SELF_KINDS, true) !== true) {
                return 'not-self';
            }
            $json = (string) json_encode($chain, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $key  = self::LIST_KEY;
            $stmt = $db->prepare(
                'INSERT INTO `tblChurchListMatch` (`siteID`, `listKey`, `entryCode`, `unitID`, `matchKind`, `acceptedJson`, `acceptedAtUtc`) '
                . 'VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP()) '
                . 'ON DUPLICATE KEY UPDATE `listKey` = VALUES(`listKey`), `entryCode` = VALUES(`entryCode`), `unitID` = VALUES(`unitID`), '
                . '`matchKind` = VALUES(`matchKind`), `acceptedJson` = VALUES(`acceptedJson`), `keptOursHash` = NULL, `acceptedAtUtc` = UTC_TIMESTAMP()'
            );
            $stmt->bind_param('ississ', $siteId, $key, $leaf['code'], $leaf['unit'], $matchKind, $json);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $problem) {
            error_log('Church list: a choice could not be saved: ' . get_class($problem));

            return 'failed';
        }
        self::$memberCache = [];

        return 'saved';
    }

    /** Keep what was accepted; stay quiet until the list differs again. */
    public static function keepOurs(\mysqli $db, int $siteId): string
    {
        if (self::whyNotAllowed($db, $siteId) !== null) {
            return 'not-allowed';
        }
        $comparison = self::comparison($db, $siteId);
        if ($comparison === null || $comparison['status'] === 'same' || $comparison['status'] === 'no-copy') {
            return 'unknown';
        }
        $hash = self::differenceHash($comparison['status'], $comparison['chain']);
        $stmt = $db->prepare('UPDATE `tblChurchListMatch` SET `keptOursHash` = ? WHERE `siteID` = ?');
        $stmt->bind_param('si', $hash, $siteId);
        $stmt->execute();
        $stmt->close();

        return 'saved';
    }

    /** Tick or untick "Show members this page". Ticking needs the list to be allowed now. */
    public static function setShowMembers(\mysqli $db, int $siteId, bool $show): string
    {
        if ($show === true && self::whyNotAllowed($db, $siteId) !== null) {
            return 'not-allowed';
        }
        if (self::match($db, $siteId) === null) {
            return 'unknown';
        }
        $value = $show === true ? 1 : 0;
        $stmt  = $db->prepare('UPDATE `tblChurchListMatch` SET `showMembers` = ? WHERE `siteID` = ?');
        $stmt->bind_param('ii', $value, $siteId);
        $stmt->execute();
        $stmt->close();
        self::$memberCache = [];

        return 'saved';
    }

    /** Remove this organisation's choice. Always allowed. */
    public static function remove(\mysqli $db, int $siteId): string
    {
        try {
            $stmt = $db->prepare('DELETE FROM `tblChurchListMatch` WHERE `siteID` = ?');
            $stmt->bind_param('i', $siteId);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable) {
            return 'failed';
        }
        self::$memberCache = [];

        return 'saved';
    }

    // ── 👥 what members see ─────────────────────────────────────────────────

    /**
     * The members' page, or null when it must answer "not found" (rule 8): the
     * list may not be used now, no choice is accepted, or the administrator has
     * not ticked "Show members this page". Reads the ACCEPTED chain only.
     *
     * @return array{chain:list<array{code:string, unit:int, name:string, kind:string}>, self:bool, ourName:string, lastSuccessUtc:?string, stale:bool}|null
     */
    public static function memberPage(\mysqli $db, int $siteId): ?array
    {
        if (array_key_exists($siteId, self::$memberCache) === true) {
            return self::$memberCache[$siteId];
        }
        $page = null;
        try {
            if (self::whyNotAllowed($db, $siteId) === null) {
                $match = self::match($db, $siteId);
                if ($match !== null && $match['showMembers'] === true) {
                    $stmt = $db->prepare('SELECT `siteName` FROM `tblSites` WHERE `siteID` = ?');
                    $stmt->bind_param('i', $siteId);
                    $stmt->execute();
                    $name = (string) ($stmt->get_result()->fetch_assoc()['siteName'] ?? '');
                    $stmt->close();
                    $state = self::state($db);
                    $last  = $state['lastSuccessUtc'] ?? null;
                    $page  = [
                        'chain' => $match['chain'], 'self' => $match['kind'] === 'self', 'ourName' => $name,
                        'lastSuccessUtc' => $last,
                        'stale' => $last === null || strtotime($last . ' UTC') < time() - self::STALE_DAYS * 86400,
                    ];
                }
            }
        } catch (\Throwable) {
            $page = null;
        }

        return self::$memberCache[$siteId] = $page;
    }

    /** For tests: forget what this request has already worked out. */
    public static function forgetForTest(): void
    {
        self::$memberCache = [];
    }
}
