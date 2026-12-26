<?php
// Path: _core/LiturgicalCalendar.php
/**
 * -----------------------------------------------------------------------------
 * An organisation's Catholic liturgical calendar: switching on, changing, reporting ✝️ (D-299)
 * -----------------------------------------------------------------------------
 * THE ONE PLACE A LITURGICAL CHOICE IS STORED. Like public holidays, it is one
 * more row in `tblExternalFeeds` (with columns of its own: a `holidaySource`
 * value would make holiday code call these days public holidays), and
 * `FeedImporter` stays the ONE writer of the events. Being on IS that row:
 * there is no second on/off setting. `LiturgicalSource` is the only thing that
 * asks the outside service.
 *
 * WHO MAY USE IT (asked on every page, press and refresh): a church-type
 * organisation, not withheld by the installation. Unreadable counts as
 * withheld. BEFORE MIGRATION 518 the columns do not exist, so every reader asks
 * `columnsExist()` first and ordinary calendars and holidays work as before.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.6.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/blob/main/docs/decisions/299-catholic-calendar-for-the-five-countries-the-service-has.md
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

use DateTimeImmutable;
use DateTimeZone;

final class LiturgicalCalendar
{
    /** The installation's switch family and service (`litcal.catholic.withheld`). */
    public const FAMILY  = 'litcal';
    public const SERVICE = 'catholic';

    /** The weekly run reads the stored answers; `LiturgicalSource` decides whether anybody is asked. */
    public const CHECK_EVERY_MINS = 10080;
    public const WAIT_LIMIT_MINS  = 60;
    public const WAIT_FAILED_MINS = 1440;

    public const CATEGORY_SLUG = 'liturgical-calendar';

    /** Stored in litcalImportedFor when an old calendar is taken back: matches no real fingerprint. */
    public const TAKEN_BACK_MARK = 'taken-back-after-restore';

    public const NO_ANSWERS_WORDS = 'This day comes from the liturgical calendar, so it does not take answers.';

    public const LOCKED_MESSAGE = 'This is changed on its own page: Admin, Calendar, Catholic liturgical calendar. Nothing was changed.';

    private const ACTOR_MESSAGE = 'Only an administrator of this organisation can change this.';
    private const NEEDS_UPGRADE = 'The Catholic calendar needs the database upgrade first: run it at Admin, Upgrade, then come back.';

    /** @var array<int, bool> */
    private static array $columns = [];

    // =========================================================================
    // 🧱 The columns, and who may use it
    // =========================================================================

    public static function columnsExist(\mysqli $db): bool
    {
        $id = spl_object_id($db);
        if (isset(self::$columns[$id]) === false) {
            try {
                $row = $db->query(
                    "SELECT COUNT(*) AS `n` FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
                    . "AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME IN "
                    . "('litcalNation','litcalLocale','litcalDetail','litcalImportedFor','litcalSlot')"
                )->fetch_assoc();
                self::$columns[$id] = ((int) ($row['n'] ?? 0) === 5);
            } catch (\Throwable) {
                self::$columns[$id] = false;
            }
        }

        return self::$columns[$id];
    }

    public static function forgetColumnCheck(): void
    {
        self::$columns = [];
    }

    public static function isLiturgicalFeed(\mysqli $db, int $feedId): bool
    {
        if (self::columnsExist($db) === false) {
            return false;
        }
        $stmt = $db->prepare('SELECT 1 FROM `tblExternalFeeds` WHERE `feedID` = ? AND `litcalNation` IS NOT NULL');
        $stmt->bind_param('i', $feedId);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_row();
        $stmt->close();

        return $found !== null;
    }

    /** At most one. @return list<int> */
    public static function feedIds(\mysqli $db, int $siteId): array
    {
        if (self::columnsExist($db) === false) {
            return [];
        }
        $stmt = $db->prepare('SELECT `feedID` FROM `tblExternalFeeds` WHERE `siteID` = ? AND `litcalNation` IS NOT NULL');
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return array_map(static fn (array $r): int => (int) $r['feedID'], $rows);
    }

    /** The general settings editor refuses these: the pages here are the one place. */
    public static function lockedInGeneralEditor(string $key): bool
    {
        return strncasecmp($key, self::FAMILY . '.', strlen(self::FAMILY) + 1) === 0;
    }

    /** Why this organisation may not use it, or null. */
    public static function whyNotAllowed(\mysqli $db, int $siteId): ?string
    {
        $church = ChurchList::isChurch($db, $siteId);
        if ($church !== true) {
            return $church === null ? 'unreadable' : 'not-church';
        }
        // 🛡️ Withheld, or a switch that cannot be read, both mean no.
        return ConnectionSwitch::isWithheld($db, self::FAMILY, self::SERVICE) === false ? null : 'withheld';
    }

    public static function refusalWords(string $why): string
    {
        return match ($why) {
            'not-church' => 'The Catholic calendar is offered to churches only, and this organisation is set up as another kind. Nothing is asked and the days already listed stay.',
            'withheld'   => 'The person who runs this installation has withheld the Catholic calendar. Nothing is asked and the days already listed stay.',
            default      => 'The portal could not read whether the Catholic calendar may be used, so nothing is asked and the days already listed stay.',
        };
    }

    public static function setWithheld(\mysqli $db, bool $withheld): bool
    {
        return ConnectionSwitch::setWithheld($db, self::FAMILY, self::SERVICE, $withheld);
    }

    // =========================================================================
    // ✅ Judging a posted choice
    // =========================================================================

    /**
     * @param array<string,mixed> $post
     *
     * @return array{ok:bool, message:string, choice:array<string,mixed>}
     */
    public static function validate(int $siteId, array $post): array
    {
        $fail = static fn (string $m): array => ['ok' => false, 'message' => $m, 'choice' => []];
        $text = static fn (string $k): string => is_string($post[$k] ?? null) === true ? trim((string) $post[$k]) : '';

        $nation = strtoupper($text('nation'));
        if (isset(LiturgicalSource::NATIONS[$nation]) !== true) {
            return $fail('Choose one of the five national calendars. There is none for the United Kingdom or Ireland.');
        }
        $locale = $text('locale');
        if (LiturgicalSource::localeAllowed($nation, $locale) !== true) {
            return $fail('That language is not offered for that calendar.');
        }
        if (Countries::ofOrganisation($siteId) !== $nation && $text('otherCountry') !== '1') {
            return $fail('Please tick the box to say you know this is another country\'s calendar and may differ from yours.');
        }
        $audience = ($text('audience') === 'public') ? 'public' : 'members';

        return [
            'ok'      => true,
            'message' => '',
            'choice'  => [
                'nation'   => $nation,
                'locale'   => $locale,
                'detail'   => ($text('feasts') === '1') ? 'feasts' : 'main',
                'audience' => $audience,
                'website'  => ($audience === 'public' && $text('website') === '1') ? 1 : 0,
            ],
        ];
    }

    // =========================================================================
    // 📅 The days
    // =========================================================================

    /** Which choice an import was made for. */
    public static function fingerprint(array $feed): string
    {
        return hash('sha256', (string) ($feed['litcalNation'] ?? '') . "\n" . (string) ($feed['litcalLocale'] ?? ''));
    }

    public static function kindWords(int $grade, string $date): string
    {
        $sunday = (new DateTimeImmutable($date . ' 00:00:00', new DateTimeZone('UTC')))->format('w') === '0';

        return match (true) {
            $grade >= 7 => $sunday ? 'Sunday' : 'Principal day',
            $grade === 6 => 'Solemnity',
            $grade === 5 => $sunday ? 'Sunday' : 'Feast of the Lord',
            $grade === 4 => 'Feast',
            $grade === 3 => 'Memorial',
            default      => 'Day',
        };
    }

    /**
     * Turn stored days into what the importer writes. `$detail` 'main' keeps the
     * main days and holy days; 'feasts' adds feasts and memorials.
     *
     * @param list<array{key:string,date:string,name:string,grade:int,holy:bool}> $entries
     *
     * @return list<array<string,mixed>>
     */
    public static function occurrencesFor(array $entries, string $nation, string $detail): array
    {
        $out = [];
        foreach ($entries as $e) {
            if ($e['grade'] < 5 && $e['holy'] !== true && ($detail !== 'feasts' || $e['grade'] < 3)) {
                continue;
            }
            $uid   = 'liturgical:' . $nation . ':' . substr($e['date'], 0, 4) . ':' . $e['key'];
            $words = self::kindWords($e['grade'], $e['date']) . '.'
                . ($e['holy'] === true ? ' Holy day of obligation in this calendar.' : '')
                . ' From the Liturgical Calendar API, a volunteer-run service. Calendar: ' . LiturgicalSource::NATIONS[$nation] . '.';
            $out[] = [
                'uidHash'       => hash('sha256', $uid, true),
                'recurrenceKey' => '',
                'uid'           => $uid,
                'title'         => $e['name'],
                'description'   => $words,
                'location'      => '',
                'url'           => null,
                'start'         => $e['date'] . ' 00:00:00',
                'end'           => $e['date'] . ' 23:59:59',
                'isAllDay'      => true,
                'private'       => false,
                'duplicate'     => false,
                'cancelled'     => false,
                'isSeries'      => false,
                'categories'    => [],
            ];
        }

        return $out;
    }

    /** This year in the organisation's zone. */
    public static function thisYear(int $siteId): int
    {
        return (int) (new DateTimeImmutable('now', FeedResolver::organisationZone($siteId)))->format('Y');
    }

    // =========================================================================
    // 👀 Show me the days (writes no calendar)
    // =========================================================================

    /**
     * @param array<string,mixed> $choice From `validate()`.
     *
     * @return array{ok:bool, message:string, years:array<int,int>, sample:list<string>, fetched:?string}
     */
    public static function preview(\mysqli $db, int $siteId, array $choice): array
    {
        $none = ['years' => [], 'sample' => [], 'fetched' => null];
        $why  = self::whyNotAllowed($db, $siteId);
        if ($why !== null) {
            return ['ok' => false, 'message' => self::refusalWords($why)] + $none;
        }
        $thisYear = self::thisYear($siteId);
        $years    = [];
        $sample   = [];
        $fetched  = null;
        $missing  = [];
        foreach ([$thisYear, $thisYear + 1] as $year) {
            $got    = LiturgicalSource::refresh($db, $choice['nation'], $choice['locale'], $year);
            $stored = LiturgicalSource::stored($db, $choice['nation'], $choice['locale'], $year);
            if ($stored === null) {
                $missing[$year] = $got['state'];
                continue;
            }
            $days           = self::occurrencesFor($stored['entries'], $choice['nation'], $choice['detail']);
            $years[$year]   = count($days);
            $fetched        = $stored['at'];
            if ($year === $thisYear) {
                foreach (array_slice($days, 0, 5) as $d) {
                    $sample[] = substr((string) $d['start'], 0, 10) . ' ' . $d['title'];
                }
            }
        }
        if ($years === []) {
            return ['ok' => false, 'message' => self::missingWords(reset($missing) ?: LiturgicalSource::FAILED)] + $none;
        }

        return ['ok' => true, 'message' => '', 'years' => $years, 'sample' => $sample, 'fetched' => $fetched];
    }

    public static function missingWords(string $state): string
    {
        return match ($state) {
            LiturgicalSource::LIMITED => 'This portal has asked the calendar service as often as it may this hour, so the days are not fetched yet. Try again in an hour.',
            LiturgicalSource::WAITING => 'The calendar service was asked recently and nothing is stored yet. Try again later.',
            default                   => 'The calendar service could not give the days just now. This portal asks it again in a day.',
        };
    }

    // =========================================================================
    // ✏️ Switching on and changing
    // =========================================================================

    /**
     * @param array<string,mixed> $choice From `validate()`.
     *
     * @return array{ok:bool, message:string, feedId?:int}
     */
    public static function switchOn(\mysqli $db, int $siteId, int $userId, array $choice): array
    {
        $refused = self::whyRefusedFor($db, $siteId, $userId);
        if ($refused !== null) {
            return ['ok' => false, 'message' => $refused];
        }
        $already = 'The Catholic calendar is already switched on. Use Change on its page.';
        $db->begin_transaction();
        try {
            $lock = $db->prepare('SELECT `siteID` FROM `tblSites` WHERE `siteID` = ? FOR UPDATE');
            $lock->bind_param('i', $siteId);
            $lock->execute();
            $site = $lock->get_result()->fetch_assoc();
            $lock->close();
            if ($site === null) {
                $db->rollback();

                return ['ok' => false, 'message' => 'That organisation could not be found.'];
            }
            $has = $db->prepare('SELECT `feedID` FROM `tblExternalFeeds` WHERE `siteID` = ? AND `litcalNation` IS NOT NULL FOR UPDATE');
            $has->bind_param('i', $siteId);
            $has->execute();
            $existing = $has->get_result()->fetch_assoc();
            $has->close();
            if ($existing !== null) {
                $db->rollback();

                return ['ok' => false, 'message' => $already];
            }

            $categoryId = self::ensureCategory($db, $siteId);
            $orphanId   = self::lostFeed($db, $siteId);
            $nation     = (string) $choice['nation'];
            $locale     = (string) $choice['locale'];
            $detail     = (string) $choice['detail'];
            $audience   = (string) $choice['audience'];
            $website    = (int) $choice['website'];
            $url        = LiturgicalSource::plainAddress($nation);
            $every      = self::CHECK_EVERY_MINS;
            $name       = 'Catholic liturgical calendar';

            if ($orphanId !== null) {
                // 🔁 After a restore that lost the columns, take the old calendar
                //    back rather than listing every day twice.
                $mark  = self::TAKEN_BACK_MARK;
                $adopt = $db->prepare(
                    'UPDATE `tblExternalFeeds` SET `name` = ?, `url` = ?, `fetchEveryMins` = ?, `categoryID` = ?, `audienceLevel` = ?, '
                    . '`websiteOptIn` = ?, `apiOptOut` = 0, `isActive` = 1, `nextFetchAt` = UTC_TIMESTAMP(), `refreshLeaseUntil` = NULL, '
                    . '`lastContentHash` = NULL, `consecutiveFailures` = 0, `litcalNation` = ?, `litcalLocale` = ?, `litcalDetail` = ?, '
                    . '`litcalImportedFor` = ?, `updatedByID` = ?, `updatedAt` = UTC_TIMESTAMP() '
                    . 'WHERE `feedID` = ? AND `siteID` = ? AND `litcalNation` IS NULL'
                );
                $adopt->bind_param('ssiisissssiii', $name, $url, $every, $categoryId, $audience, $website, $nation, $locale, $detail, $mark, $userId, $orphanId, $siteId);
                $adopt->execute();
                $adopt->close();
                FeedResolver::resolveFeed($db, $orphanId, new DateTimeImmutable('now', new DateTimeZone('UTC')));
                $db->commit();
                Logger::activity('LiturgicalCalendarSwitchedOn', 'Calendar #' . $orphanId . ' (taken back), ' . $nation, $userId);

                return ['ok' => true, 'message' => 'The Catholic calendar is switched on. The earlier one was found and taken back, so no day is listed twice.', 'feedId' => $orphanId];
            }

            $stmt = $db->prepare(
                'INSERT INTO `tblExternalFeeds` (`siteID`, `name`, `url`, `fetchEveryMins`, `timezone`, `categoryID`, '
                . '`audienceLevel`, `websiteOptIn`, `apiOptOut`, `isActive`, `nextFetchAt`, `createdByID`, `createdAt`, '
                . '`litcalNation`, `litcalLocale`, `litcalDetail`) '
                . 'VALUES (?, ?, ?, ?, NULL, ?, ?, ?, 0, 1, UTC_TIMESTAMP(), ?, UTC_TIMESTAMP(), ?, ?, ?)'
            );
            $stmt->bind_param('issiisiisss', $siteId, $name, $url, $every, $categoryId, $audience, $website, $userId, $nation, $locale, $detail);
            try {
                $stmt->execute();
            } catch (\mysqli_sql_exception $clash) {
                $stmt->close();
                $db->rollback();
                if ((int) $clash->getCode() === 1062) {
                    return ['ok' => false, 'message' => $already];
                }
                throw $clash;
            }
            $feedId = (int) $db->insert_id;
            $stmt->close();
            $db->commit();
        } catch (\Throwable $problem) {
            try {
                $db->rollback();
            } catch (\Throwable) {
                // The original problem is what matters.
            }
            throw $problem;
        }
        Logger::activity('LiturgicalCalendarSwitchedOn', 'Calendar #' . $feedId . ', ' . $nation, $userId);

        return ['ok' => true, 'message' => 'The Catholic calendar is switched on.', 'feedId' => $feedId];
    }

    /**
     * @param array<string,mixed> $choice From `validate()`.
     *
     * @return array{ok:bool, message:string}
     */
    public static function change(\mysqli $db, int $siteId, int $userId, array $choice): array
    {
        $refused = self::whyRefusedFor($db, $siteId, $userId);
        if ($refused !== null) {
            return ['ok' => false, 'message' => $refused];
        }
        $db->begin_transaction();
        try {
            $find = $db->prepare('SELECT `feedID` FROM `tblExternalFeeds` WHERE `siteID` = ? AND `litcalNation` IS NOT NULL FOR UPDATE');
            $find->bind_param('i', $siteId);
            $find->execute();
            $row = $find->get_result()->fetch_assoc();
            $find->close();
            if ($row === null) {
                $db->rollback();

                return ['ok' => false, 'message' => 'The Catholic calendar is not switched on yet.'];
            }
            $feedId   = (int) $row['feedID'];
            $nation   = (string) $choice['nation'];
            $locale   = (string) $choice['locale'];
            $detail   = (string) $choice['detail'];
            $audience = (string) $choice['audience'];
            $website  = (int) $choice['website'];
            $url      = LiturgicalSource::plainAddress($nation);
            $stmt = $db->prepare(
                'UPDATE `tblExternalFeeds` SET `litcalNation` = ?, `litcalLocale` = ?, `litcalDetail` = ?, `url` = ?, '
                . '`audienceLevel` = ?, `websiteOptIn` = ?, `lastContentHash` = NULL, `consecutiveFailures` = 0, '
                . '`nextFetchAt` = UTC_TIMESTAMP(), `updatedByID` = ?, `updatedAt` = UTC_TIMESTAMP() WHERE `feedID` = ? AND `siteID` = ?'
            );
            $stmt->bind_param('sssssiiii', $nation, $locale, $detail, $url, $audience, $website, $userId, $feedId, $siteId);
            $stmt->execute();
            $stmt->close();
            FeedResolver::resolveFeed($db, $feedId, new DateTimeImmutable('now', new DateTimeZone('UTC')));
            $db->commit();
        } catch (\Throwable $problem) {
            try {
                $db->rollback();
            } catch (\Throwable) {
                // The original problem is what matters.
            }
            throw $problem;
        }
        Logger::activity('LiturgicalCalendarChanged', 'Calendar #' . $feedId . ', ' . $nation, $userId);

        return ['ok' => true, 'message' => 'Saved.'];
    }

    private static function whyRefusedFor(\mysqli $db, int $siteId, int $userId): ?string
    {
        if (EventVisibility::isAdminOfSite($db, $userId, $siteId) === false) {
            return self::ACTOR_MESSAGE;
        }
        if (self::columnsExist($db) === false) {
            return self::NEEDS_UPGRADE;
        }
        $why = self::whyNotAllowed($db, $siteId);

        return $why === null ? null : self::refusalWords($why);
    }

    /** The organisation's former liturgical calendar, now an ordinary one after a restore, or null. */
    private static function lostFeed(\mysqli $db, int $siteId): ?int
    {
        // Only COUNTS imported rows of one calendar; it shows no event to any viewer, so
        // EventVisibility::where() does not apply (an imported-event refusal is in the statement).
        $stmt = $db->prepare(
            'SELECT f.`feedID`, f.`url`, '
            . '(SELECT COUNT(*) FROM `tblEvents` e WHERE e.`externalFeedID` = f.`feedID` AND e.`siteID` = f.`siteID` '
            . "AND e.`externalUid` LIKE 'liturgical:%') AS held "
            . 'FROM `tblExternalFeeds` f WHERE f.`siteID` = ? AND f.`litcalNation` IS NULL ORDER BY f.`feedID` FOR UPDATE'
        );
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as $row) {
            if ((int) $row['held'] > 0 || LiturgicalSource::isOurAddress((string) $row['url']) === true) {
                return (int) $row['feedID'];
            }
        }

        return null;
    }

    private static function ensureCategory(\mysqli $db, int $siteId): int
    {
        $slug = self::CATEGORY_SLUG;
        $find = $db->prepare('SELECT `categoryID` FROM `tblEventCategories` WHERE `siteID` = ? AND `categorySlug` = ? LIMIT 1');
        $find->bind_param('is', $siteId, $slug);
        $find->execute();
        $row = $find->get_result()->fetch_assoc();
        $find->close();
        if ($row !== null) {
            return (int) $row['categoryID'];
        }
        $name   = 'Catholic calendar';
        $colour = '#5B2A86';
        $ins = $db->prepare(
            "INSERT INTO `tblEventCategories` (`siteID`, `categoryName`, `categorySlug`, `sortOrder`, `color`, `displayStyle`, `isActive`) "
            . "VALUES (?, ?, ?, 0, ?, 'text', 1)"
        );
        $ins->bind_param('isss', $siteId, $name, $slug, $colour);
        $ins->execute();
        $id = (int) $db->insert_id;
        $ins->close();

        return $id;
    }

    // =========================================================================
    // 📋 What the page says
    // =========================================================================

    /** @return array<string,mixed>|null Null when not switched on (or before the upgrade). */
    public static function status(\mysqli $db, int $siteId): ?array
    {
        if (self::columnsExist($db) === false) {
            return null;
        }
        $stmt = $db->prepare(
            'SELECT `feedID`, `isActive`, `litcalNation`, `litcalLocale`, `litcalDetail`, `audienceLevel`, `websiteOptIn`, '
            . '`lastFetchedAt`, `lastFetchOk`, `lastFetchMessage`, `lastCompleteAt`, `nextFetchAt` '
            . 'FROM `tblExternalFeeds` WHERE `siteID` = ? AND `litcalNation` IS NOT NULL LIMIT 1'
        );
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null) {
            return null;
        }
        $feedId = (int) $row['feedID'];
        $years  = [];
        $held   = $db->prepare(
            'SELECT LEFT(`startDateTime`, 4) AS `y`, COUNT(*) AS `n` FROM `tblEvents` '
            . 'WHERE `externalFeedID` = ? AND `externalFeedID` IS NOT NULL AND `isDeleted` = 0 GROUP BY LEFT(`startDateTime`, 4) ORDER BY `y`'
        );
        $held->bind_param('i', $feedId);
        $held->execute();
        $res = $held->get_result();
        while (($r = $res->fetch_assoc()) !== null) {
            $years[(int) $r['y']] = (int) $r['n'];
        }
        $held->close();
        $row['years'] = $years;
        $answered = [];
        foreach ([self::thisYear($siteId), self::thisYear($siteId) + 1] as $year) {
            $stored = LiturgicalSource::stored($db, (string) $row['litcalNation'], (string) $row['litcalLocale'], $year);
            if ($stored !== null) {
                $answered[$year] = $stored['at'];
            }
        }
        $row['answered'] = $answered;
        $why = self::whyNotAllowed($db, $siteId);
        $row['pausedNote'] = $why === null ? null : self::refusalWords($why);

        return $row;
    }
}
