<?php
// Path: web/_core/Denominations.php
/**
 * -----------------------------------------------------------------------------
 * Denominations — the ONE place a church's denomination is read, judged,
 * written and turned into "what we can set up for you" (D-294, D-295)
 * -----------------------------------------------------------------------------
 * WHAT IS STORED
 *   org.denomination   the organisation's OWN row in tblSettings, one word from
 *                      the list in data/denominations.php. No row means "Not
 *                      specified". There is NO installation-wide row, ever:
 *                      two churches on one installation may differ, and an
 *                      installation row would be inherited by every one of them.
 *   org.worshipDay     1 to 7, Monday first, again the organisation's own row
 *                      only. No row means today's behaviour (nothing assumed).
 *
 * WHO IS ASKED AT ALL: only a church-type organisation. `portal.industry` is one
 * answer for the whole installation; '' (never chosen) is read as church because
 * that is the portal's own default (AiAssistant reads it the same way). When the
 * industry is something else the stored choice is kept but asked for nowhere.
 *
 * WHAT CHOOSING DOES: nothing but store the word. Every offer (more worship-day,
 * attendance types, classes, event types) is a separate tick box and only ever
 * ADDS what is missing. Changing or clearing the choice later deletes nothing.
 * Nothing installation-wide is touched: in particular the Sabbath quiet hours
 * switch (portal.sabbath.enabled) is one for the whole installation and is never
 * switched from here.
 *
 * WHAT THIS CLASS DOES NOT DO: judge who may use the page (the page does, with
 * App::isAdmin()), and it does not read the other organisation's rows: every
 * query here is for ONE siteID.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class Denominations
{
    /** The setting that holds an organisation's denomination (its own row only). */
    public const SETTING = 'org.denomination';

    /** The setting that holds an organisation's day of worship, 1 (Monday) to 7 (Sunday). */
    public const WORSHIP_DAY_SETTING = 'org.worshipDay';

    /** The word for "no choice". It is never stored: choosing it removes the row. */
    public const NONE = 'none';

    /** The words shown when the general settings editor refuses one of these keys. */
    public const LOCKED_MESSAGE = 'The denomination and the day of worship are changed only at Admin, Settings, Denomination, '
        . 'where a choice never changes anything you have not ticked.';

    /** @var array<int, string> */
    private const DAY_NAMES = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    /**
     * Every denomination in the data file, offered or not.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        static $data = null;
        if ($data === null) {
            /** @var array<string, array<string, mixed>> $data */
            $data = require __DIR__ . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'denominations.php';
        }

        return $data;
    }

    /**
     * Only the ones the page shows and a form may post (status 'now').
     *
     * @return array<string, array<string, mixed>>
     */
    public static function offered(): array
    {
        return array_filter(self::all(), static fn (array $d): bool => ($d['status'] ?? '') === 'now');
    }

    /** Is this word one the page offers? A 'later' one is NOT accepted. */
    public static function isOffered(string $key): bool
    {
        return array_key_exists($key, self::offered());
    }

    /** The plain name of a denomination, or '' for an unknown word. */
    public static function nameOf(string $key): string
    {
        return (string) (self::all()[$key]['name'] ?? '');
    }

    /** The name of a day number, or '' when it is not 1 to 7. */
    public static function dayName(int $day): string
    {
        return self::DAY_NAMES[$day] ?? '';
    }

    /**
     * Is this a church-type organisation? `portal.industry` is '' until somebody
     * chooses, and the portal's own default is church, so '' counts as church.
     */
    public static function isChurchOrganisation(): bool
    {
        $industry = strtolower(trim((string) (App::settings('portal.industry') ?? '')));

        return $industry === '' || $industry === 'church';
    }

    /** Does the general settings editor have to refuse this key? (Case-blind.) */
    public static function lockedInGeneralEditor(string $key): bool
    {
        return strcasecmp($key, self::SETTING) === 0 || strcasecmp($key, self::WORSHIP_DAY_SETTING) === 0;
    }

    // ── 📖 reading ──────────────────────────────────────────────────────────

    /** The stored value of one of the two keys at THIS organisation's own level, or null when there is no row. */
    private static function ownRow(\mysqli $db, int $siteId, string $key): ?string
    {
        $stmt = $db->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ? LIMIT 1');
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('si', $key, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row === null ? null : (string) $row['settingValue'];
    }

    /**
     * This organisation's denomination word. Anything stored that is not an
     * offered word (a hand edit, a 'later' one) reads as NONE: never guessed.
     */
    public static function chosen(\mysqli $db, int $siteId): string
    {
        $value = self::ownRow($db, $siteId, self::SETTING);

        return ($value !== null && $value !== self::NONE && self::isOffered($value) === true) ? $value : self::NONE;
    }

    /**
     * This organisation's own day of worship (1 to 7), or null when it has not
     * set one. Null means "change nothing about today's behaviour", which is
     * what every page that listens must do.
     */
    public static function worshipDay(\mysqli $db, int $siteId): ?int
    {
        $value = self::ownRow($db, $siteId, self::WORSHIP_DAY_SETTING);
        if ($value === null || preg_match('/^[1-7]$/', $value) !== 1) {
            return null;
        }

        return (int) $value;
    }

    /**
     * The small-group form template this organisation's denomination offers, or
     * null (no choice, not a church, or a denomination with none). Only ever a
     * link the person presses: it fills two boxes of the NEW group form and
     * writes nothing (D-294).
     *
     * @return array{label: string, groupType: string, description: string}|null
     */
    public static function groupTemplate(\mysqli $db, int $siteId): ?array
    {
        if (self::isChurchOrganisation() === false) {
            return null;
        }
        $t = self::all()[self::chosen($db, $siteId)]['groupTemplate'] ?? null;
        if (is_array($t) === false) {
            return null;
        }

        return ['label' => (string) $t['label'], 'groupType' => (string) $t['groupType'], 'description' => (string) $t['description']];
    }

    /**
     * Does this church-type organisation's choice make the Adventist classes
     * offer apply on the Attendance types page? The ONE test for page and save.
     */
    public static function offersAttendanceClasses(\mysqli $db, int $siteId): bool
    {
        return self::isChurchOrganisation() === true
            && array_key_exists('attendanceClasses', self::offersFor(self::chosen($db, $siteId)));
    }

    // ── ✍️ writing ──────────────────────────────────────────────────────────

    /**
     * Stores (or, for NONE, removes) this organisation's denomination row, and
     * nothing else. Changing it later removes nothing that an offer added.
     *
     * @return array{ok: bool, message: string}
     */
    public static function choose(\mysqli $db, int $siteId, string $key): array
    {
        if ($key !== self::NONE && self::isOffered($key) === false) {
            return ['ok' => false, 'message' => 'That is not one of the choices, so nothing was saved.'];
        }
        $setting = self::SETTING;
        if ($key === self::NONE) {
            $stmt = $db->prepare('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ?');
            $stmt->bind_param('si', $setting, $siteId);
        } else {
            $default = '';
            $stmt = $db->prepare(
                'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, ?, 0) '
                . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
            );
            $stmt->bind_param('isss', $siteId, $setting, $key, $default);
        }
        $stmt->execute();
        $stmt->close();

        return ['ok' => true, 'message' => $key === self::NONE
            ? 'Saved: no denomination is chosen. Anything you added earlier is still there.'
            : 'Saved: ' . self::nameOf($key) . '. Nothing has been added: tick what you want below and press the button.'];
    }

    // ── 🎁 what we can set up for you ───────────────────────────────────────

    /**
     * The offers of one denomination, keyed by their short name.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function offersFor(string $key): array
    {
        $d = self::all()[$key] ?? null;
        if ($d === null || ($d['status'] ?? '') !== 'now') {
            return [];
        }

        return (array) ($d['offers'] ?? []);
    }

    /**
     * What one offer would do for this organisation, changing NOTHING.
     *
     * @return array{label: string, present: list<string>, missing: list<string>}
     */
    public static function preview(\mysqli $db, int $siteId, string $denomination, string $offerId): array
    {
        $offer = self::offersFor($denomination)[$offerId] ?? null;
        if ($offer === null) {
            return ['label' => '', 'present' => [], 'missing' => []];
        }
        $label   = (string) $offer['label'];
        $present = [];
        $missing = [];

        if ($offerId === 'worshipDay') {
            $day  = (int) $offer['day'];
            $held = self::worshipDay($db, $siteId);
            if ($held === null) {
                $missing[] = 'Day of worship: ' . self::dayName($day);
            } else {
                // Already chosen (this or another day): left exactly as it is.
                $present[] = 'Day of worship: ' . self::dayName($held);
            }
        } elseif ($offerId === 'attendanceClasses') {
            $s       = AttendanceClasses::missingDefaults($db, $siteId);
            $present = $s['present'];
            $missing = $s['missing'];
            if ($s['parentExists'] === false) {
                array_unshift($missing, (string) AttendanceClasses::defaults()['parent']['name']);
            }
        } elseif ($offerId === 'attendanceTypes' || $offerId === 'eventTypes') {
            $have = self::existingTypes($db, $siteId, $offerId);
            foreach ((array) $offer['items'] as $item) {
                if (self::alreadyThere($have, (string) $item['name'], (string) $item['slug']) === true) {
                    $present[] = (string) $item['name'];
                } else {
                    $missing[] = (string) $item['name'];
                }
            }
        }

        return ['label' => $label, 'present' => $present, 'missing' => $missing];
    }

    /**
     * Does what one offer says, ADDING ONLY WHAT IS MISSING, in one transaction
     * that first locks this organisation's own row (two administrators pressing
     * at once take turns; the per-site unique marks are the backstop). Never
     * renames, re-orders, moves, switches on or deletes anything that exists.
     *
     * @return array{added: list<string>, present: list<string>}
     * @throws \RuntimeException when nothing could be done (nothing is kept)
     */
    public static function applyOffer(\mysqli $db, int $siteId, string $denomination, string $offerId): array
    {
        $offer = self::offersFor($denomination)[$offerId] ?? null;
        if ($offer === null) {
            throw new \RuntimeException('That is not something this choice offers.');
        }

        // The classes are added by their own method, which takes its own lock.
        if ($offerId === 'attendanceClasses') {
            $r     = AttendanceClasses::addDefaults($db, $siteId);
            $added = $r['added'];
            if ($r['parentAdded'] === true) {
                array_unshift($added, (string) AttendanceClasses::defaults()['parent']['name']);
            }

            return ['added' => $added, 'present' => $r['present']];
        }

        $db->begin_transaction();
        try {
            $lock = $db->prepare('SELECT `siteID` FROM `tblSites` WHERE `siteID` = ? FOR UPDATE');
            if ($lock === false) {
                throw new \RuntimeException('Could not lock the organisation.');
            }
            $lock->bind_param('i', $siteId);
            $lock->execute();
            $exists = $lock->get_result()->fetch_assoc() !== null;
            $lock->close();
            if ($exists === false) {
                throw new \RuntimeException('That organisation does not exist.');
            }

            $added   = [];
            $present = [];
            if ($offerId === 'worshipDay') {
                $day = (int) $offer['day'];
                // Read AFTER the lock, so the second of two presses sees the first.
                if (self::worshipDay($db, $siteId) === null) {
                    $setting = self::WORSHIP_DAY_SETTING;
                    $value   = (string) $day;
                    $default = '';
                    $ins     = $db->prepare(
                        'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, ?, 0) '
                        . 'ON DUPLICATE KEY UPDATE `settingValue` = `settingValue`'
                    );
                    $ins->bind_param('isss', $siteId, $setting, $value, $default);
                    $ins->execute();
                    $ins->close();
                    $added[] = 'Day of worship: ' . self::dayName($day);
                } else {
                    $present[] = 'Day of worship: ' . self::dayName((int) self::worshipDay($db, $siteId));
                }
            } elseif ($offerId === 'attendanceTypes' || $offerId === 'eventTypes') {
                $have = self::existingTypes($db, $siteId, $offerId);
                $next = 0;
                foreach ($have as $row) {
                    $next = max($next, $row['sort']);
                }
                foreach ((array) $offer['items'] as $item) {
                    $name = (string) $item['name'];
                    $slug = (string) $item['slug'];
                    if (self::alreadyThere($have, $name, $slug) === true) {
                        $present[] = $name;
                        continue;
                    }
                    $next++;
                    if ($offerId === 'attendanceTypes') {
                        $ins = $db->prepare(
                            'INSERT INTO `tblAttendanceServiceTypes` (`siteID`, `parentID`, `typeName`, `typeSlug`, `sortOrder`) VALUES (?, NULL, ?, ?, ?)'
                        );
                    } else {
                        $ins = $db->prepare(
                            'INSERT INTO `tblEventTypes` (`siteID`, `parentID`, `typeName`, `typeSlug`, `sortOrder`) VALUES (?, NULL, ?, ?, ?)'
                        );
                    }
                    $ins->bind_param('issi', $siteId, $name, $slug, $next);
                    $ins->execute();
                    $ins->close();
                    $have[] = ['name' => strtolower($name), 'slug' => strtolower($slug), 'sort' => $next];
                    $added[] = $name;
                }
            }
            $db->commit();

            return ['added' => $added, 'present' => $present];
        } catch (\Throwable $e) {
            $db->rollback();
            throw new \RuntimeException('That could not be added, and nothing was changed.', 0, $e);
        }
    }

    /**
     * Every type of one kind this organisation has, at any depth, switched-off
     * ones included (a type somebody deliberately switched off is never brought
     * back), as lower-cased name, mark and sort number.
     *
     * @return list<array{name: string, slug: string, sort: int}>
     */
    private static function existingTypes(\mysqli $db, int $siteId, string $offerId): array
    {
        $sql = $offerId === 'attendanceTypes'
            ? 'SELECT `typeName`, `typeSlug`, `sortOrder` FROM `tblAttendanceServiceTypes` WHERE `siteID` = ?'
            : 'SELECT `typeName`, `typeSlug`, `sortOrder` FROM `tblEventTypes` WHERE `siteID` = ?';
        $stmt = $db->prepare($sql);
        $out  = [];
        if ($stmt === false) {
            return $out;
        }
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) {
            $out[] = ['name' => strtolower((string) $r['typeName']), 'slug' => strtolower((string) $r['typeSlug']), 'sort' => (int) $r['sortOrder']];
        }
        $stmt->close();

        return $out;
    }

    /**
     * @param list<array{name: string, slug: string, sort: int}> $have
     */
    private static function alreadyThere(array $have, string $name, string $slug): bool
    {
        $n = strtolower($name);
        $s = strtolower($slug);
        foreach ($have as $row) {
            if ($row['name'] === $n || $row['slug'] === $s) {
                return true;
            }
        }

        return false;
    }
}
