<?php
// Path: _core/HolidayCalendar.php
/**
 * -----------------------------------------------------------------------------
 * Public holidays: switching on, changing and reporting on an organisation's source 🎉 (D-288, D-290)
 * -----------------------------------------------------------------------------
 * THE ONE PLACE A HOLIDAY CHOICE IS STORED. The administrator page
 * (`admin/calendar/holidays`) validates and stores nothing itself; it asks this
 * class. A holiday source is one more row in `tblExternalFeeds`, and
 * `FeedImporter` stays the ONE writer of the events it brings in: nothing here
 * writes, hides or removes an event.
 *
 * WHAT IS DECIDED HERE, once:
 *   * which choices are allowed (`validate()`): the general list only where no
 *     built-in official source exists AND the administrator ticked that they
 *     know of no official address; a place that is confirmed, never one the
 *     page guessed; a nation for the UK list; an https address and a
 *     described mapping for the other two kinds;
 *   * how the row is made (`switchOn()`): under the organisation's own row
 *     lock, with the unique key on `holidaySlot` as the backstop, so two
 *     presses at once make ONE row;
 *   * how it is changed (`change()`): under the calendar's own row lock; the
 *     importer re-reads the choice under that same lock, so a refresh that was
 *     downloading the OLD place writes nothing (D-288's race, plan 2.8);
 *   * what the page may say about it (`status()`).
 *
 * BEFORE THE MIGRATION HAS RUN the six holiday columns do not exist. Files
 * reach a server before anybody presses "Run migrations" (#694), so every
 * reader asks `columnsExist()` first (once per connection) and treats "no
 * columns" as "no holiday source": the importer then behaves exactly as it did
 * before, and the page says to run the upgrade.
 *
 * NOTHING HERE LOGS OR RETURNS AN ADDRESS, A POSTCODE OR A KEY. The activity
 * line carries the calendar number, the country and nation codes and counts.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

use DateTimeImmutable;
use DateTimeZone;

final class HolidayCalendar
{
    /** How often a holiday source is checked, in minutes: once a day. */
    public const CHECK_EVERY_MINS = 1440;

    /** The organisation's category for these dates (found or made on switching on). */
    public const CATEGORY_SLUG = 'public-holidays';

    /** Stored in holidayImportedFor when an old calendar is taken back: matches no real fingerprint, so the next check treats the place as changed. */
    public const TAKEN_BACK_MARK = 'taken-back-after-restore';

    private const ACTOR_MESSAGE = 'Only an administrator of this organisation can change this.';

    private const NEEDS_UPGRADE = 'Public holidays need the database upgrade first: run it at Admin, Upgrade, then come back.';

    /** @var array<int, bool> Whether the holiday columns exist, per connection. */
    private static array $columns = [];

    // =========================================================================
    // 🧱 The columns
    // =========================================================================

    /** Do the six holiday columns exist yet? Asked once per connection. */
    public static function columnsExist(\mysqli $db): bool
    {
        $id = spl_object_id($db);
        if (isset(self::$columns[$id]) === false) {
            try {
                $row = $db->query(
                    "SELECT COUNT(*) AS `n` FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
                    . "AND TABLE_NAME = 'tblExternalFeeds' AND COLUMN_NAME IN "
                    . "('holidaySource','holidayCountry','holidayRegion','holidayMapping','holidayImportedFor','holidaySlot')"
                )->fetch_assoc();
                self::$columns[$id] = ((int) ($row['n'] ?? 0) === 6);
            } catch (\Throwable $ignored) {
                self::$columns[$id] = false;
            }
        }

        return self::$columns[$id];
    }

    /** Forget what was learned about the columns (a test that adds or drops them). */
    public static function forgetColumnCheck(): void
    {
        self::$columns = [];
    }

    /** Is this calendar an organisation's public-holiday source? */
    public static function isHolidayFeed(\mysqli $db, int $feedId): bool
    {
        if (self::columnsExist($db) === false) {
            return false;
        }
        $stmt = $db->prepare('SELECT 1 FROM `tblExternalFeeds` WHERE `feedID` = ? AND `holidaySource` IS NOT NULL');
        $stmt->bind_param('i', $feedId);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_row();
        $stmt->close();

        return $found !== null;
    }

    /** The numbers of this organisation's holiday calendar(s): at most one. @return list<int> */
    public static function holidayFeedIds(\mysqli $db, int $siteId): array
    {
        if (self::columnsExist($db) === false) {
            return [];
        }
        $stmt = $db->prepare('SELECT `feedID` FROM `tblExternalFeeds` WHERE `siteID` = ? AND `holidaySource` IS NOT NULL');
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return array_map(static fn (array $r): int => (int) $r['feedID'], $rows);
    }

    // =========================================================================
    // ✅ Judging a posted choice
    // =========================================================================

    /**
     * Judge what the administrator posted. Writes nothing.
     *
     * @param array<string,mixed> $post
     *
     * @return array{ok:bool, message:string, choice:array<string,mixed>}
     */
    public static function validate(array $post): array
    {
        $fail = static fn (string $m): array => ['ok' => false, 'message' => $m, 'choice' => []];
        $text = static fn (string $k): string => is_string($post[$k] ?? null) === true ? trim((string) $post[$k]) : '';

        $country = strtoupper($text('country'));
        if (preg_match('/^[A-Z]{2}$/', $country) !== 1) {
            return $fail('Choose the country these holidays are for.');
        }
        if ($text('confirmPlace') !== '1') {
            return $fail('Please tick the box to confirm the place. Nothing is chosen for you.');
        }

        $kind      = $text('kind'); // official | address | data | general
        $builtIn   = HolidaySources::builtInFor($country);
        $region    = $text('region');
        $url       = $text('url');
        $mapping   = null;
        $source    = '';

        switch ($kind) {
            case 'official':
                if ($builtIn === null) {
                    return $fail('There is no built-in official list for that country. Give an official calendar address, or describe a data service.');
                }
                $source = (string) $builtIn['source'];
                if (isset($builtIn['regions'][$region]) === false) {
                    return $fail('Choose which nation\'s list to use.');
                }
                $url = ($source === 'uk-official') ? HolidaySources::UK_URL : '';
                break;
            case 'address':
            case 'data':
                $source = ($kind === 'address') ? 'official-address' : 'data-service';
                if ($url === '' || strlen($url) > 2000 || str_starts_with(strtolower($url), 'https://') === false) {
                    return $fail('The address must start with https://.');
                }
                $check = SafeFetch::check($url);
                if ($check['ok'] !== true) {
                    return $fail(($check['message'] ?? '') !== '' ? (string) $check['message'] : SafeFetch::REFUSED_MESSAGE);
                }
                $region = '';
                if ($kind === 'data') {
                    $mapping = [
                        'listPath'  => $text('listPath'),
                        'datePath'  => $text('datePath'),
                        'titlePath' => $text('titlePath'),
                        'notesPath' => $text('notesPath'),
                    ];
                    $why = HolidaySources::whyMappingUnusable($mapping);
                    if ($why !== null) {
                        return $fail($why);
                    }
                }
                break;
            case 'general':
                if (HolidaySources::generalListAllowedFor($country) === false) {
                    return $fail('An official list is known for that country, so the general list is not used there.');
                }
                if ($text('noOfficial') !== '1') {
                    return $fail('The general list is used only where no official source is known. Tick the box to say you know of none.');
                }
                $source = 'general-list';
                $region = $text('regionGeneral');
                if ($region !== '' && preg_match('/^[A-Za-z0-9-]{1,40}$/', $region) !== 1) {
                    return $fail('That region code is not one the general list uses.');
                }
                $url = HolidaySources::GENERAL_URL;
                break;
            default:
                return $fail('Choose where the holidays come from.');
        }

        $audience = ($text('audience') === 'public') ? 'public' : 'members';

        return [
            'ok'      => true,
            'message' => '',
            'choice'  => [
                'source'   => $source,
                'country'  => $country,
                'region'   => ($region === '') ? null : $region,
                'url'      => $url,
                'mapping'  => $mapping === null ? null : json_encode($mapping, JSON_UNESCAPED_SLASHES),
                'audience' => $audience,
                'website'  => ($audience === 'public' && $text('website') === '1') ? 1 : 0,
            ],
        ];
    }

    // =========================================================================
    // 👀 Show me the dates (writes nothing)
    // =========================================================================

    /**
     * Fetch and read the chosen list WITHOUT writing anything, and say what it
     * holds. The one thing the page needs to be honest about is how far the
     * source reaches, because a list that stops at 2029 will not have 2030
     * until its publisher adds it.
     *
     * @param array<string,mixed> $choice From `validate()`.
     *
     * @return array{ok:bool, message:string, years:array<int,int>, sample:list<string>}
     */
    public static function preview(\mysqli $db, int $siteId, array $choice): array
    {
        $feed = [
            'holidaySource'  => $choice['source'],
            'holidayCountry' => $choice['country'],
            'holidayRegion'  => $choice['region'],
            'holidayMapping' => $choice['mapping'],
            'url'            => $choice['url'],
            'siteID'         => $siteId,
        ];
        $zone      = FeedResolver::organisationZone($siteId);
        $firstYear = (int) (new DateTimeImmutable('now', $zone))->format('Y') - 1;
        $got = HolidaySources::fetchFor($db, $feed, microtime(true) + 20, $firstYear + 1);
        if ($got['ok'] !== true) {
            return ['ok' => false, 'message' => 'The list could not be fetched: ' . $got['message'], 'years' => [], 'sample' => []];
        }
        $read = self::read($feed, $got['body'], $firstYear + 1, $firstYear + 3, $zone, FeedImporter::perFeedLimit($siteId));
        if ($read['complete'] !== true) {
            return ['ok' => false, 'message' => $read['message'], 'years' => [], 'sample' => []];
        }
        $years  = [];
        $sample = [];
        foreach ($read['occurrences'] as $occ) {
            $y = (int) substr((string) $occ['start'], 0, 4);
            $years[$y] = ($years[$y] ?? 0) + 1;
            if (count($sample) < 5 && $y === $firstYear + 1) {
                $sample[] = substr((string) $occ['start'], 0, 10) . ' ' . (string) $occ['title'];
            }
        }
        ksort($years);

        return ['ok' => true, 'message' => '', 'years' => $years, 'sample' => $sample];
    }

    /**
     * Read an answer the way the importer will: the same code, so a preview
     * and a real check can never disagree.
     *
     * `$zone` is the organisation's (or the calendar's own) zone, the one the
     * importer labels every stored time with. A calendar file's dates that carry
     * a TIME are therefore read in the zone the file states for them (or this
     * zone where it states none) and come out as readings on THIS zone's clock,
     * exactly as an ordinary calendar's do; reading them in UTC and labelling
     * them with this zone later stored Christmas 00:00 in Auckland as 24
     * December 11:00. Whole-day entries stay plain dates in every zone.
     *
     * `$limit` is `feeds.maxEventsPerFeed` (the caller asks `perFeedLimit()`); a
     * list holding more dates than that is refused whole, as an ordinary
     * calendar's is, rather than writing thousands of events.
     *
     * @param array<string,mixed> $feed
     *
     * @return array{complete:bool, occurrences:list<array<string,mixed>>, years:list<int>, message:string}
     */
    public static function read(array $feed, string $body, int $firstYear, int $lastYear, ?DateTimeZone $zone = null, ?int $limit = null): array
    {
        $source = (string) ($feed['holidaySource'] ?? '');
        $zone   = $zone ?? new DateTimeZone('UTC');
        if ($source === 'official-address') {
            try {
                $parsed = IcsReader::parse($body, microtime(true) + 15);
                if ($parsed['complete'] !== true) {
                    return ['complete' => false, 'occurrences' => [], 'years' => [], 'message' => 'The calendar file was incomplete, so nothing was changed.'];
                }
                $expanded = IcsReader::expand(
                    $parsed, $zone, $zone,
                    new DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $firstYear), $zone),
                    new DateTimeImmutable(sprintf('%04d-12-31 23:59:59', $lastYear), $zone),
                    microtime(true) + 15, $limit
                );
            } catch (\RuntimeException $tooLong) {
                return ['complete' => false, 'occurrences' => [], 'years' => [], 'message' => 'The calendar file could not be read, so nothing was changed.'];
            }
            if ($expanded['capped'] === true) {
                return ['complete' => false, 'occurrences' => [], 'years' => [], 'message' => 'The calendar held more dates than are taken from one list, so nothing was changed.'];
            }
            $occ   = array_values($expanded['occurrences']);
            $years = [];
            foreach ($occ as $o) {
                $years[(int) substr((string) $o['start'], 0, 4)] = true;
            }
            $yl = array_keys($years);
            sort($yl);
            if ($occ === []) {
                return ['complete' => false, 'occurrences' => [], 'years' => [], 'message' => 'The calendar held no dates in the years kept, so nothing was changed.'];
            }

            return ['complete' => true, 'occurrences' => $occ, 'years' => $yl, 'message' => ''];
        }

        if ($source === 'uk-official') {
            $parsed = HolidaySources::parseUk($body, (string) ($feed['holidayRegion'] ?? ''));
        } elseif ($source === 'general-list') {
            $region = (string) ($feed['holidayRegion'] ?? '');
            $parsed = HolidaySources::parseGeneral($body, $region === '' ? null : $region);
        } elseif ($source === 'data-service') {
            $map    = json_decode((string) ($feed['holidayMapping'] ?? ''), true);
            $parsed = HolidaySources::parseDescribed($body, is_array($map) === true ? $map : [], $zone);
        } else {
            return ['complete' => false, 'occurrences' => [], 'years' => [], 'message' => 'This calendar is not a public-holiday source.'];
        }
        if ($parsed['complete'] !== true) {
            return ['complete' => false, 'occurrences' => [], 'years' => [], 'message' => $parsed['message']];
        }
        $built = HolidaySources::occurrencesFor($parsed['entries'], $firstYear, $lastYear);
        if ($built['occurrences'] === []) {
            return ['complete' => false, 'occurrences' => [], 'years' => [], 'message' => 'The list held no dates in the years kept, so nothing was changed.'];
        }

        // 🧢 The same per-calendar limit an ordinary calendar has. A described
        //    service has no limit of its own, so one answer could otherwise write
        //    thousands of events. Refused whole, like every other bad answer.
        $cap = ($limit !== null && $limit >= 1 && $limit <= IcsReader::MAX_EVENTS_PER_FEED_CEILING) ? $limit : IcsReader::MAX_EVENTS_PER_FEED;
        if (count($built['occurrences']) > $cap) {
            return ['complete' => false, 'occurrences' => [], 'years' => [], 'message' => 'The list held more dates than are taken from one calendar (' . $cap . '), so nothing was changed.'];
        }

        return ['complete' => true, 'occurrences' => $built['occurrences'], 'years' => $built['years'], 'message' => ''];
    }

    // =========================================================================
    // ✏️ Switching on and changing
    // =========================================================================

    /**
     * Switch public holidays on for this organisation. One row per organisation:
     * the organisation's own row is locked first, and the unique key on
     * `holidaySlot` is the backstop, so two presses at once make one calendar.
     *
     * @param array<string,mixed> $choice From `validate()`.
     *
     * @return array{ok:bool, message:string, feedId?:int}
     */
    public static function switchOn(\mysqli $db, int $siteId, int $userId, array $choice): array
    {
        if (EventVisibility::isAdminOfSite($db, $userId, $siteId) === false) {
            return ['ok' => false, 'message' => self::ACTOR_MESSAGE];
        }
        if (self::columnsExist($db) === false) {
            return ['ok' => false, 'message' => self::NEEDS_UPGRADE];
        }
        $uk = self::readyUkService($db, $siteId, (string) $choice['source']);
        if ($uk['ok'] !== true) {
            return ['ok' => false, 'message' => $uk['message']];
        }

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

            $has = $db->prepare('SELECT `feedID` FROM `tblExternalFeeds` WHERE `siteID` = ? AND `holidaySource` IS NOT NULL FOR UPDATE');
            $has->bind_param('i', $siteId);
            $has->execute();
            $existing = $has->get_result()->fetch_assoc();
            $has->close();
            if ($existing !== null) {
                $db->rollback();

                return ['ok' => false, 'message' => 'Public holidays are already switched on. Use Change on the Public holidays page.'];
            }

            $categoryId = self::ensureCategory($db, $siteId);

            // 🔁 After a restore that lost the holiday columns, the old holiday
            //    calendar is still here as an ORDINARY calendar holding the
            //    organisation's holiday events. Making a second calendar beside it
            //    would write every holiday twice (the events are identified by
            //    their calendar), so switching on again TAKES THAT ROW BACK: it is
            //    given the choice again and its events are updated in place. It is
            //    found by what it holds (events whose identity begins
            //    `public-holiday:`) or by its address being a built-in list, never
            //    by its name, which an administrator may have changed.
            $orphanId   = self::lostHolidayFeed($db, $siteId, (string) $choice['source'], (string) $choice['url']);
            $source     = (string) $choice['source'];
            $country    = (string) $choice['country'];
            $region     = $choice['region'];
            $url        = (string) $choice['url'];
            $mapping    = $choice['mapping'];
            $audience   = (string) $choice['audience'];
            $website    = (int) $choice['website'];
            $every      = self::CHECK_EVERY_MINS;
            $name       = 'Public holidays';

            if ($orphanId !== null) {
                $adopt = $db->prepare(
                    'UPDATE `tblExternalFeeds` SET `name` = ?, `url` = ?, `fetchEveryMins` = ?, `categoryID` = ?, `audienceLevel` = ?, '
                    . '`websiteOptIn` = ?, `apiOptOut` = 0, `isActive` = 1, `nextFetchAt` = UTC_TIMESTAMP(), `refreshLeaseUntil` = NULL, '
                    . '`lastContentHash` = NULL, `consecutiveFailures` = 0, `holidaySource` = ?, `holidayCountry` = ?, `holidayRegion` = ?, '
                    . '`holidayMapping` = ?, `holidayImportedFor` = ?, `updatedByID` = ?, `updatedAt` = UTC_TIMESTAMP() '
                    . 'WHERE `feedID` = ? AND `siteID` = ? AND `holidaySource` IS NULL'
                );
                // The marker matches no real fingerprint, so the importer reads the next check as
                // "the place has changed" and replaces this place's future days with the new list
                // (an empty marker would say "first check" and leave a different place's days live).
                $marker = self::TAKEN_BACK_MARK;
                $adopt->bind_param('ssiisisssssiii', $name, $url, $every, $categoryId, $audience, $website, $source, $country, $region, $mapping, $marker, $userId, $orphanId, $siteId);
                $adopt->execute();
                $adopt->close();
                FeedResolver::resolveFeed($db, $orphanId, new DateTimeImmutable('now', new DateTimeZone('UTC')));
                $db->commit();
                Logger::activity('PublicHolidaysSwitchedOn', 'Calendar #' . $orphanId . ' (taken back after a restore), ' . $country . ($region !== null ? ' ' . $region : '') . ', ' . $source, $userId);

                return ['ok' => true, 'message' => 'Public holidays are switched on. The earlier holiday calendar was found and taken back, so no date is listed twice.' . $uk['note'], 'feedId' => $orphanId];
            }

            $stmt = $db->prepare(
                'INSERT INTO `tblExternalFeeds` (`siteID`, `name`, `url`, `fetchEveryMins`, `timezone`, `categoryID`, '
                . '`audienceLevel`, `websiteOptIn`, `apiOptOut`, `isActive`, `nextFetchAt`, `createdByID`, `createdAt`, '
                . '`holidaySource`, `holidayCountry`, `holidayRegion`, `holidayMapping`) '
                . 'VALUES (?, ?, ?, ?, NULL, ?, ?, ?, 0, 1, UTC_TIMESTAMP(), ?, UTC_TIMESTAMP(), ?, ?, ?, ?)'
            );
            $stmt->bind_param(
                'issiisiissss',
                $siteId, $name, $url, $every, $categoryId, $audience, $website, $userId,
                $source, $country, $region, $mapping
            );
            try {
                $stmt->execute();
            } catch (\mysqli_sql_exception $clash) {
                $stmt->close();
                $db->rollback();
                if ((int) $clash->getCode() === 1062) {
                    return ['ok' => false, 'message' => 'Public holidays are already switched on. Use Change on the Public holidays page.'];
                }
                throw $clash;
            }
            $feedId = (int) $db->insert_id;
            $stmt->close();
            $db->commit();
        } catch (\Throwable $problem) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
                // The original problem is what matters.
            }
            throw $problem;
        }

        Logger::activity(
            'PublicHolidaysSwitchedOn',
            'Calendar #' . $feedId . ', ' . $country . ($region !== null ? ' ' . $region : '') . ', ' . $source,
            $userId
        );

        return ['ok' => true, 'message' => 'Public holidays are switched on.' . $uk['note'], 'feedId' => $feedId];
    }

    /**
     * The organisation's former holiday calendar, now an ordinary calendar
     * because a restore emptied the holiday columns, or null. Read inside the
     * caller's transaction with the rows locked.
     *
     * Found by what it holds (events whose identity begins `public-holiday:`, which
     * the built-in and described sources write), by its address being a built-in
     * list, or, for an official .ics address, by its address being the one now
     * being switched on: an .ics calendar keeps the file's own identifiers, so
     * nothing else in it says it was a holiday calendar.
     */
    private static function lostHolidayFeed(\mysqli $db, int $siteId, string $source, string $newUrl): ?int
    {
        // Only COUNTS imported rows of one calendar; it shows no event to any viewer, so
        // EventVisibility::where() does not apply (the check's wording: an imported-event refusal is in the statement).
        $stmt = $db->prepare(
            'SELECT f.`feedID`, f.`url`, '
            . '(SELECT COUNT(*) FROM `tblEvents` e WHERE e.`externalFeedID` = f.`feedID` AND e.`siteID` = f.`siteID` '
            . "AND e.`externalUid` LIKE 'public-holiday:%') AS held "
            . 'FROM `tblExternalFeeds` f WHERE f.`siteID` = ? AND f.`holidaySource` IS NULL ORDER BY f.`feedID` FOR UPDATE'
        );
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as $row) {
            if ((int) $row['held'] > 0 || HolidaySources::isBuiltInAddress((string) $row['url']) === true
                || ($source === 'official-address' && $newUrl !== '' && (string) $row['url'] === $newUrl)) {
                return (int) $row['feedID'];
            }
        }

        return null;
    }

    /**
     * Change the place, source or audience of the organisation's holiday
     * calendar. Under the calendar's own row lock; the importer re-reads the
     * choice under that same lock, so a refresh that began on the old choice
     * writes nothing. The next check is made due at once, and the shortcut that
     * skips an unchanged answer is cleared.
     *
     * Who can see the dates is worked out again in the SAME transaction
     * (`FeedResolver::resolveFeed()`), because widening it must never wait for
     * the next refresh (#514 C10 item 2).
     *
     * @param array<string,mixed> $choice From `validate()`.
     *
     * @return array{ok:bool, message:string}
     */
    public static function change(\mysqli $db, int $siteId, int $userId, array $choice): array
    {
        if (EventVisibility::isAdminOfSite($db, $userId, $siteId) === false) {
            return ['ok' => false, 'message' => self::ACTOR_MESSAGE];
        }
        if (self::columnsExist($db) === false) {
            return ['ok' => false, 'message' => self::NEEDS_UPGRADE];
        }
        $uk = self::readyUkService($db, $siteId, (string) $choice['source']);
        if ($uk['ok'] !== true) {
            return ['ok' => false, 'message' => $uk['message']];
        }

        $db->begin_transaction();
        try {
            $find = $db->prepare(
                'SELECT `feedID` FROM `tblExternalFeeds` WHERE `siteID` = ? AND `holidaySource` IS NOT NULL FOR UPDATE'
            );
            $find->bind_param('i', $siteId);
            $find->execute();
            $row = $find->get_result()->fetch_assoc();
            $find->close();
            if ($row === null) {
                $db->rollback();

                return ['ok' => false, 'message' => 'Public holidays are not switched on yet.'];
            }
            $feedId   = (int) $row['feedID'];
            $source   = (string) $choice['source'];
            $country  = (string) $choice['country'];
            $region   = $choice['region'];
            $url      = (string) $choice['url'];
            $mapping  = $choice['mapping'];
            $audience = (string) $choice['audience'];
            $website  = (int) $choice['website'];

            $stmt = $db->prepare(
                'UPDATE `tblExternalFeeds` SET `holidaySource` = ?, `holidayCountry` = ?, `holidayRegion` = ?, '
                . '`holidayMapping` = ?, `url` = ?, `audienceLevel` = ?, `websiteOptIn` = ?, `lastContentHash` = NULL, '
                . '`consecutiveFailures` = 0, `nextFetchAt` = UTC_TIMESTAMP(), `updatedByID` = ?, `updatedAt` = UTC_TIMESTAMP() '
                . 'WHERE `feedID` = ? AND `siteID` = ?'
            );
            $stmt->bind_param('ssssssiiii', $source, $country, $region, $mapping, $url, $audience, $website, $userId, $feedId, $siteId);
            $stmt->execute();
            $stmt->close();

            FeedResolver::resolveFeed($db, $feedId, new DateTimeImmutable('now', new DateTimeZone('UTC')));
            $db->commit();
        } catch (\Throwable $problem) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
                // The original problem is what matters.
            }
            throw $problem;
        }

        Logger::activity(
            'PublicHolidaysChanged',
            'Calendar #' . $feedId . ', ' . $country . ($region !== null ? ' ' . $region : '') . ', ' . $source,
            $userId
        );

        return ['ok' => true, 'message' => 'Saved.' . $uk['note']];
    }

    /**
     * What to tell an administrator after a switch-on or a change, from what the
     * check that was run straight afterwards REALLY did. The save page used to
     * promise "The dates are checked again now" before knowing: a check made
     * within a minute of the last one is refused ("refreshed a moment ago"), so
     * the old place's dates stayed and the page said otherwise.
     *
     * @param array{outcome:string, message:string} $answer From `FeedImporter::refresh()`.
     * @param bool $paused True when the calendar is paused: it is then NOT checked by the
     *                     scheduled check until somebody resumes it, so the words must not
     *                     promise that it will be.
     *
     * @return array{message:string, type:string} type is the flash colour word.
     */
    public static function afterSaveWords(string $saved, array $answer, bool $paused = false): array
    {
        $said = (string) $answer['message'];
        switch ((string) $answer['outcome']) {
            case 'ok':
            case 'unchanged':
                return ['message' => $saved . ' The dates were checked just now. ' . $said, 'type' => 'success'];
            case 'skipped':
                if ($paused === true) {
                    return [
                        'message' => $saved . ' The calendar is paused, so its dates have not been checked. ' . $said
                            . ' They are not checked again until you resume it, and until then the dates already listed stay as they were.',
                        'type' => 'info',
                    ];
                }

                return [
                    'message' => $saved . ' The dates have not been checked again yet. ' . $said
                        . ' They are checked again the next time the scheduled check runs, and until then the dates already listed stay as they were.',
                    'type' => 'info',
                ];
            default:
                return ['message' => $saved . ' The dates could not be checked just now. ' . $said, 'type' => 'warning'];
        }
    }

    /**
     * 🇬🇧 The UK list is the Bank Holidays service on the UK government services page
     * (D-291; plan 3.4: ONE press, not two). Choosing it here switches that service on
     * for this organisation too, and the answer says so. Where the installation
     * withholds it, or the settings cannot be read, the choice is refused, because the
     * list could never be asked for. Any other source needs nothing.
     *
     * @return array{ok:bool, note:string, message:string} `note` is added to the saved message
     */
    private static function readyUkService(\mysqli $db, int $siteId, string $source): array
    {
        if ($source !== 'uk-official') {
            return ['ok' => true, 'note' => '', 'message' => ''];
        }
        $why = UkGovServices::whyNotAllowed($db, $siteId, 'bankHolidays');
        if ($why === null) {
            return ['ok' => true, 'note' => '', 'message' => ''];
        }
        if ($why !== ConnectionSwitch::WHY_OFF) {
            return ['ok' => false, 'note' => '', 'message' => (string) UkGovServices::bankHolidaysRefusal($db, $siteId)];
        }
        if (UkGovServices::setEnabled($db, $siteId, 'bankHolidays', true) !== 'saved') {
            return ['ok' => false, 'note' => '', 'message' => 'The Bank Holidays service could not be switched on, so nothing was changed. Try again, or switch it on at Admin, Integrations, UK government services.'];
        }
        Logger::activity('UkServiceSwitched', 'bankHolidays is now on (switched on with Public holidays)');

        return ['ok' => true, 'note' => ' The Bank Holidays service was switched on for this organisation too (Admin, Integrations, UK government services).', 'message' => ''];
    }

    /**
     * The organisation's category for holidays: found by its address, or made.
     * Text style with one starting colour, which an administrator may change at
     * Event types. If it is later switched off the dates simply lose their colour.
     */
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
        $name   = 'Public holidays';
        $colour = '#8A1538';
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

    /**
     * Where this organisation's holidays stand, or null when they are not
     * switched on (or the upgrade has not run).
     *
     * @return array<string,mixed>|null
     */
    public static function status(\mysqli $db, int $siteId): ?array
    {
        if (self::columnsExist($db) === false) {
            return null;
        }
        $stmt = $db->prepare(
            'SELECT `feedID`, `isActive`, `holidaySource`, `holidayCountry`, `holidayRegion`, `audienceLevel`, '
            . '`websiteOptIn`, `lastFetchedAt`, `lastFetchOk`, `lastFetchMessage`, `lastCompleteAt`, `nextFetchAt`, `url` '
            . 'FROM `tblExternalFeeds` WHERE `siteID` = ? AND `holidaySource` IS NOT NULL LIMIT 1'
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
        // 🇬🇧 When the UK list cannot be asked because the Bank Holidays service is off or
        //    withheld, the page says so beside the dates (they stay as they were).
        $row['ukServiceNote'] = ((string) $row['holidaySource'] === 'uk-official')
            ? UkGovServices::bankHolidaysRefusal($db, $siteId) : null;
        // 🔔 A country that was on the general list and has since been given a
        //    built-in official source is NOT switched silently (D-288): the
        //    page says so and asks the administrator to confirm.
        $row['officialNowAvailable'] = ($row['holidaySource'] === 'general-list'
            && HolidaySources::builtInFor((string) $row['holidayCountry']) !== null);

        return $row;
    }

    /**
     * The words for a region key of a built-in list, or the key itself.
     */
    public static function regionWords(string $country, ?string $region): string
    {
        $builtIn = HolidaySources::builtInFor($country);
        if ($region === null || $region === '') {
            return '';
        }

        return (string) ($builtIn['regions'][$region] ?? $region);
    }
}
