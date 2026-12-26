<?php
// Path: _core/LiturgicalSource.php
/**
 * -----------------------------------------------------------------------------
 * Asking the Liturgical Calendar API, and keeping what it said ✝️ (D-294, D-299)
 * -----------------------------------------------------------------------------
 * THE ONE PLACE THE SERVICE IS ASKED. It is run by one volunteer and allows a
 * few requests an hour from one server address, so this class keeps ONE stored
 * answer for the whole installation, by country, language and year, shared by
 * every organisation, and decides IN ONE SHORT TRANSACTION, before the request,
 * whether a request may be made at all:
 *
 *   * never if the stored answer succeeded under 30 days ago (Check now ignores
 *     only this one);
 *   * never within a day of any attempt, whatever its result;
 *   * never when 6 requests were made in the last hour, across the table.
 *
 * WHAT IS STORED is only the days rank 3 and above and the holy days of
 * obligation, as `{key, date, name, grade, holy}`: see
 * `data/liturgical-answer.schema.json`. No readings, colours or messages. A
 * stored answer is replaced only by a WHOLE new one (every day of the year
 * present, at least 60 main days), so a cut or odd answer removes nothing.
 *
 * A DAY IS A DAY, NOT A MOMENT: the date is the first ten characters of the
 * service's text and is never turned into a time.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.6.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/blob/main/docs/decisions/299-catholic-calendar-for-the-five-national-calendars.md
 * @link      https://litcal.johnromanodorazio.com/api/v5
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'connections' . DIRECTORY_SEPARATOR . 'autoload.php';

use MWBM\Connections\Fetcher;
use MWBM\Connections\Reading;

final class LiturgicalSource
{
    /** The one fixed start of every address. */
    public const BASE = 'https://litcal.johnromanodorazio.com/api/v5/calendar/nation/';

    /** The five national calendars the service has. There is none for the UK or Ireland. */
    public const NATIONS = ['CA' => 'Canada', 'IT' => 'Italy', 'NL' => 'Netherlands', 'US' => 'United States', 'VA' => 'Vatican'];

    /** How each stored answer's language must begin. */
    private const LANGUAGE = ['CA' => 'en', 'IT' => 'it', 'NL' => 'nl', 'US' => 'en', 'VA' => 'la'];

    public const PURPOSE     = 'liturgical calendar';
    public const MAX_BYTES   = 3145728;
    public const SECONDS     = 20;
    public const PER_HOUR    = 6;
    public const FRESH_DAYS  = 30;
    public const MAX_NAME    = 200;

    /** `refresh()` words. */
    public const HELD    = 'held';    // an answer is stored
    public const LIMITED = 'limited'; // nothing held, and our own hourly limit stopped the request
    public const WAITING = 'waiting'; // nothing held, asked under a day ago with no fault recorded yet
    public const FAILED  = 'failed';  // nothing held, and the service failed

    /** May this language be chosen for this country? Only Canada has a choice. */
    public static function localeAllowed(string $nation, string $localeKey): bool
    {
        return isset(self::NATIONS[$nation]) === true && ($localeKey === '' || ($nation === 'CA' && $localeKey === 'fr_CA'));
    }

    public static function address(string $nation, string $localeKey, int $year): string
    {
        return self::BASE . $nation . '/' . $year . '?year_type=CIVIL' . ($localeKey === 'fr_CA' ? '&locale=fr_CA' : '');
    }

    /** The plain address without a year, kept on the calendar's row. */
    public static function plainAddress(string $nation): string
    {
        return self::BASE . $nation;
    }

    public static function isOurAddress(string $url): bool
    {
        // EXACT, never a prefix: an ordinary outside calendar may subscribe to
        // the same service (for example with ?returntype=ICS), and must be left
        // to the ordinary reader.
        return str_starts_with($url, self::BASE) && isset(self::NATIONS[substr($url, strlen(self::BASE))]) === true;
    }

    // =========================================================================
    // 📖 Reading an answer
    // =========================================================================

    /**
     * Read one answer for one country, language and year. Refused (nothing
     * returned) unless it is whole; vigil Masses are dropped BEFORE the dates
     * are judged, because the answer also holds 31 December of the year before
     * as the vigil of 1 January.
     *
     * @return array{ok:bool, entries:list<array{key:string,date:string,name:string,grade:int,holy:bool}>, problem:string}
     */
    public static function parse(string $json, string $nation, string $localeKey, int $year): array
    {
        $bad  = static fn (string $why): array => ['ok' => false, 'entries' => [], 'problem' => $why];
        $data = Reading::json($json);
        if ($data === null || isset(self::NATIONS[$nation]) !== true) {
            return $bad('not-understood');
        }
        $s = $data['settings'] ?? null;
        $language = ($localeKey === 'fr_CA') ? 'fr' : self::LANGUAGE[$nation];
        if (is_array($s) !== true
            || (int) ($s['year'] ?? 0) !== $year
            || ($s['year_type'] ?? null) !== 'CIVIL'
            || ($s['national_calendar'] ?? null) !== $nation
            || is_string($s['locale'] ?? null) !== true
            || str_starts_with((string) $s['locale'], $language) !== true) {
            return $bad('wrong-answer');
        }
        $list = $data['litcal'] ?? null;
        if (is_array($list) !== true || array_is_list($list) !== true || $list === []) {
            return $bad('not-understood');
        }
        $entries = [];
        $keys    = [];
        $days    = [];
        $main    = 0;
        foreach ($list as $item) {
            if (is_array($item) !== true) {
                return $bad('not-understood');
            }
            $vigil = $item['is_vigil_mass'] ?? false;
            if ($vigil === true) {
                continue;
            }
            $key   = $item['event_key'] ?? null;
            $date  = $item['date'] ?? null;
            $grade = $item['grade'] ?? null;
            if (is_string($key) !== true || preg_match('/^[A-Za-z0-9_-]{1,100}\z/', $key) !== 1
                || is_string($date) !== true || preg_match('/^(\d{4}-\d{2}-\d{2})T00:00:00\+00:00\z/', $date, $m) !== 1
                || Reading::isRealDay($m[1]) !== true
                || is_int($grade) !== true || $grade < 0 || $grade > 7
                || is_string($item['name'] ?? null) !== true) {
                return $bad('not-understood');
            }
            // Some names start "[ US ]" or "[ USA ]": a marker for the national
            // calendar, not part of the name.
            $name = trim((string) preg_replace('/^\[\s*[A-Z]{2,3}\s*\]\s*/', '', (string) $item['name']));
            $name = Reading::plainText($name, self::MAX_NAME + 1);
            if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
                return $bad('not-understood');
            }
            $day = $m[1];
            if (isset($keys[$key]) === true || substr($day, 0, 4) !== sprintf('%04d', $year)) {
                return $bad('not-whole');
            }
            $keys[$key] = true;
            $days[$day] = true;
            $holy       = ($item['holy_day_of_obligation'] ?? null) === true;
            if ($grade >= 5) {
                $main++;
            }
            if ($grade >= 3 || $holy === true) {
                $entries[] = ['key' => $key, 'date' => $day, 'name' => $name, 'grade' => $grade, 'holy' => $holy];
            }
        }
        $inYear = checkdate(2, 29, $year) === true ? 366 : 365;
        if (count($days) !== $inYear || $main < 60) {
            return $bad('not-whole');
        }

        return ['ok' => true, 'entries' => $entries, 'problem' => ''];
    }

    // =========================================================================
    // 🗄️ The stored answers, and whether to ask
    // =========================================================================

    /**
     * The stored answer, or null. A stored text that is not a list of well-formed
     * days counts as none.
     *
     * @return array{entries:list<array{key:string,date:string,name:string,grade:int,holy:bool}>, at:string}|null
     */
    public static function stored(\mysqli $db, string $nation, string $localeKey, int $year): ?array
    {
        $stmt = $db->prepare('SELECT `entriesJson`, `lastSuccessUtc` FROM `tblLiturgicalAnswer` WHERE `nation` = ? AND `localeKey` = ? AND `yearNo` = ?');
        $stmt->bind_param('ssi', $nation, $localeKey, $year);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null || $row['entriesJson'] === null) {
            return null;
        }
        $list = json_decode((string) $row['entriesJson'], true);
        if (is_array($list) !== true) {
            return null;
        }
        foreach ($list as $e) {
            if (is_array($e) !== true || is_string($e['key'] ?? null) !== true || is_string($e['date'] ?? null) !== true
                || is_string($e['name'] ?? null) !== true || is_int($e['grade'] ?? null) !== true || is_bool($e['holy'] ?? null) !== true) {
                return null;
            }
        }

        return ['entries' => $list, 'at' => (string) $row['lastSuccessUtc']];
    }

    /**
     * Ask the service for one country, language and year IF the rules above allow
     * it, and keep the answer. Never throws for the service's faults.
     *
     * @param bool $force "Check now": may ask although the stored answer is under 30 days old.
     *                    The one-day and hourly limits still apply.
     *
     * @return array{state:string, problem:string, asked:bool}
     */
    public static function refresh(\mysqli $db, string $nation, string $localeKey, int $year, bool $force = false, ?Fetcher $fetcher = null): array
    {
        if (self::localeAllowed($nation, $localeKey) !== true) {
            return ['state' => self::FAILED, 'problem' => 'unknown-calendar', 'asked' => false];
        }

        // 1️⃣ Decide, and note the attempt, BEFORE asking.
        // The row is made outside the transaction (an empty row means nothing),
        // so two runs cannot deadlock on each other's new rows while locking all.
        $make = $db->prepare('INSERT IGNORE INTO `tblLiturgicalAnswer` (`nation`, `localeKey`, `yearNo`) VALUES (?, ?, ?)');
        $make->bind_param('ssi', $nation, $localeKey, $year);
        $make->execute();
        $make->close();

        $db->begin_transaction();
        try {
            $rows = $db->query(
                'SELECT `nation`, `localeKey`, `yearNo`, `lastProblem`, `entriesJson` IS NOT NULL AS `held`, '
                . '`lastSuccessUtc` IS NOT NULL AND `lastSuccessUtc` > UTC_TIMESTAMP() - INTERVAL ' . self::FRESH_DAYS . ' DAY AS `fresh`, '
                . '`lastAttemptUtc` IS NOT NULL AND `lastAttemptUtc` > UTC_TIMESTAMP() - INTERVAL 1 DAY AS `today`, '
                . '`lastAttemptUtc` IS NOT NULL AND `lastAttemptUtc` > UTC_TIMESTAMP() - INTERVAL 1 HOUR AS `thisHour` '
                . 'FROM `tblLiturgicalAnswer` FOR UPDATE'
            )->fetch_all(MYSQLI_ASSOC);
            $mine = null;
            $used = 0;
            foreach ($rows as $row) {
                $used += (int) $row['thisHour'];
                if ($row['nation'] === $nation && $row['localeKey'] === $localeKey && (int) $row['yearNo'] === $year) {
                    $mine = $row;
                }
            }
            $held = $mine !== null && (int) $mine['held'] === 1;
            $stop = null;
            if ($mine === null) {
                $stop = ['state' => self::WAITING, 'problem' => ''];
            } elseif ($force === false && (int) $mine['fresh'] === 1) {
                $stop = ['state' => self::HELD, 'problem' => ''];
            } elseif ((int) $mine['today'] === 1) {
                $problem = (string) ($mine['lastProblem'] ?? '');
                $stop    = ['state' => $held === true ? self::HELD : ($problem !== '' ? self::FAILED : self::WAITING), 'problem' => $problem];
            } elseif ($used >= self::PER_HOUR) {
                $stop = ['state' => $held === true ? self::HELD : self::LIMITED, 'problem' => 'our-hourly-limit'];
            }
            if ($stop !== null) {
                $db->commit();

                return $stop + ['asked' => false];
            }
            $note = $db->prepare('UPDATE `tblLiturgicalAnswer` SET `lastAttemptUtc` = UTC_TIMESTAMP() WHERE `nation` = ? AND `localeKey` = ? AND `yearNo` = ?');
            $note->bind_param('ssi', $nation, $localeKey, $year);
            $note->execute();
            $note->close();
            $db->commit();
        } catch (\Throwable $problem) {
            $db->rollback();
            throw $problem;
        }

        // 2️⃣ Ask. No lock is held while waiting.
        if ($fetcher === null) {
            $isTest  = str_starts_with((string) ($db->query('SELECT DATABASE() AS d')->fetch_assoc()['d'] ?? ''), 'selftest_');
            $fetcher = new UkGovFetcher($isTest, self::PURPOSE);
        }
        $got = Reading::body($fetcher, self::address($nation, $localeKey, $year), self::MAX_BYTES, self::SECONDS, 0);
        $problem = '';
        $entries = null;
        if ($got->ok !== true) {
            $problem = (string) $got->word;
        } else {
            $read = self::parse((string) $got->data, $nation, $localeKey, $year);
            if ($read['ok'] === true) {
                $entries = $read['entries'];
            } else {
                $problem = $read['problem'];
            }
        }

        // 3️⃣ Keep it.
        if ($entries !== null) {
            $json = (string) json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $save = $db->prepare(
                'UPDATE `tblLiturgicalAnswer` SET `entriesJson` = ?, `lastSuccessUtc` = UTC_TIMESTAMP(), `lastProblem` = NULL '
                . 'WHERE `nation` = ? AND `localeKey` = ? AND `yearNo` = ?'
            );
            $save->bind_param('sssi', $json, $nation, $localeKey, $year);
            $save->execute();
            $save->close();
            // Years before last year are of no more use.
            $old  = (int) gmdate('Y') - 1;
            $drop = $db->prepare('DELETE FROM `tblLiturgicalAnswer` WHERE `yearNo` < ?');
            $drop->bind_param('i', $old);
            $drop->execute();
            $drop->close();

            return ['state' => self::HELD, 'problem' => '', 'asked' => true];
        }
        $save = $db->prepare('UPDATE `tblLiturgicalAnswer` SET `lastProblem` = ? WHERE `nation` = ? AND `localeKey` = ? AND `yearNo` = ?');
        $word = mb_substr($problem, 0, 30);
        $save->bind_param('sssi', $word, $nation, $localeKey, $year);
        $save->execute();
        $save->close();

        return ['state' => $held === true ? self::HELD : self::FAILED, 'problem' => $word, 'asked' => true];
    }

}
