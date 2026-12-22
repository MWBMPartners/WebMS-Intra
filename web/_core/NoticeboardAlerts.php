<?php
// Path: _core/NoticeboardAlerts.php
/**
 * -----------------------------------------------------------------------------
 * Noticeboard — new-notice alerts 🔔 (#1257, batch B4; D-275, D-281)
 * -----------------------------------------------------------------------------
 * A member may ask, board by board, to be told of new notices in two ways: a
 * push message as a notice goes live, and a weekly round-up e-mail. BOTH ARE
 * OPT-IN. A row in `tblNoticeboardAlerts` IS the choice: no row, nothing is ever
 * sent. This deliberately does NOT use `WebPush::notifyPrefAllows()`, whose rule
 * is "a missing choice means yes" — the opposite of D-275.
 *
 * WHEN (D-281) is an administrator's setting, `noticeboard.alertMode`, per
 * organisation (the installation may lock it with `noticeboard.alertModeLocked`):
 *   A  the push is HELD between 21:00 and 08:00 on the organisation's clock and
 *      goes at the first pass after 08:00; the round-up goes Monday 07:00.
 *   B  the push goes at once; the round-up goes Friday 15:00.
 *   C  as A, but each member picks their own round-up day (7:00).
 * A round-up lists the notices that went live since the member's last one, and
 * the others coming up in the next 14 days; it is NOT sent when nothing is new.
 *
 * THE SWEEP (`sweep()`) runs in the mail job's cycle, through the job's own
 * record (`ScheduledJobs`), after the noticeboard-events step. It never throws
 * and never stops the steps around it. For every notice that is live (the ONE
 * live rule, `NoticeboardSchedule::liveRows()`):
 *   - `alertedAt` is set the first time the sweep sees it live — for EVERY
 *     notice, whether or not anybody opted in, so a member who opts in later is
 *     not sent what was already up;
 *   - `pushedAt` is set (claimed in one conditional UPDATE, BEFORE any push, so a
 *     notice is never pushed twice) when its pushes are sent. Never twice comes
 *     before always delivered.
 * Whether a member may still see the board, and the notice, is asked AT SEND
 * TIME (`maySee()`, the event's visibility), never trusted from when they opted in.
 * A push carries the notice's title and nothing else; an e-mail is plain text.
 * Every moment is written from ONE clock the caller may hand in (`$nowUtc`), so
 * the test can stand on either side of a clock change.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1257
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class NoticeboardAlerts
{
    public const MODE_A = 'A';
    public const MODE_B = 'B';
    public const MODE_C = 'C';
    public const MODES  = [self::MODE_A, self::MODE_B, self::MODE_C];

    public const KEY_MODE   = 'noticeboard.alertMode';
    public const KEY_LOCKED = 'noticeboard.alertModeLocked';

    /** The push is held from this hour (inclusive) to the other (exclusive) in modes A and C. */
    public const QUIET_FROM_HOUR = 21;
    public const QUIET_TO_HOUR   = 8;

    /** The round-up's weekday (1 = Monday ... 7 = Sunday) and hour on the organisation's clock, per mode. Mode C: the member's day at 7. */
    public const ROUNDUP_A = ['day' => 1, 'hour' => 7];
    public const ROUNDUP_B = ['day' => 5, 'hour' => 15];
    public const ROUNDUP_C_HOUR = 7;

    public const CHANNEL = 'announcements';
    public const PUSH_SECONDS = 86400;
    /** More new notices than this on one board in one pass are pushed as ONE message with a number. */
    public const MAX_SINGLE_PUSHES = 5;
    /** How many notices of one board one sweep looks at, per kind (still-to-do, and done for the coming-up list). A test lowers it. */
    public static int $rowLimit = 500;
    /** How many days ahead the round-up looks. */
    public const LOOK_AHEAD_DAYS = 14;
    public const MAX_LISTED = 20;

    public const DAY_NAMES = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];

    // =========================================================================
    // 1️⃣ The administrator's setting
    // =========================================================================

    private static function settingRow(\mysqli $db, ?int $siteId, string $key): ?string
    {
        if ($siteId === null) {
            $stmt = $db->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL');
            $stmt->bind_param('s', $key);
        } else {
            $stmt = $db->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ?');
            $stmt->bind_param('si', $key, $siteId);
        }
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row === null ? null : (string) $row['settingValue'];
    }

    private static function modeWord(?string $v): ?string
    {
        return $v !== null && in_array($v, self::MODES, true) === true ? $v : null;
    }

    /** The installation's own mode (A when missing or unreadable). */
    public static function installationMode(\mysqli $db): string
    {
        try {
            return self::modeWord(self::settingRow($db, null, self::KEY_MODE)) ?? self::MODE_A;
        } catch (\Throwable $e) {
            return self::MODE_A;
        }
    }

    public static function isLocked(\mysqli $db): bool
    {
        try {
            return self::settingRow($db, null, self::KEY_LOCKED) === '1';
        } catch (\Throwable $e) {
            return true;   // a fault locks: the installation's own mode, never an unreadable organisation row
        }
    }

    /** The mode in force: the installation's where it is locked, else the organisation's own row, else the installation's. */
    public static function effectiveMode(\mysqli $db, int $siteId): string
    {
        $installation = self::installationMode($db);
        if (self::isLocked($db) === true) {
            return $installation;
        }
        try {
            return self::modeWord(self::settingRow($db, $siteId, self::KEY_MODE)) ?? $installation;
        } catch (\Throwable $e) {
            return $installation;
        }
    }

    public static function modeWords(string $mode): string
    {
        return match ($mode) {
            self::MODE_B => 'A push message goes out at once when a notice goes live, and the weekly e-mail goes on Friday afternoon.',
            self::MODE_C => 'A push message is held overnight (9 pm to 8 am), and each member chooses the day of their weekly e-mail.',
            default      => 'A push message is held overnight (9 pm to 8 am), and the weekly e-mail goes on Monday at 7 am.',
        };
    }

    /** @return array{ok:bool, message:string} */
    public static function saveOrganisation(\mysqli $db, int $siteId, mixed $mode): array
    {
        if (self::isLocked($db) === true) {
            return ['ok' => false, 'message' => 'This installation chooses when alerts go out, so an organisation cannot change it. Nothing was saved.'];
        }
        $m = is_string($mode) === true ? self::modeWord($mode) : null;
        if ($m === null) {
            return ['ok' => false, 'message' => 'That choice was not recognised. Nothing was saved.'];
        }
        self::upsert($db, $siteId, self::KEY_MODE, $m);

        return ['ok' => true, 'message' => 'Saved.'];
    }

    /** @return array{ok:bool, message:string} A global administrator only. */
    public static function saveInstallation(\mysqli $db, mixed $mode, bool $locked, bool $isRootAdmin): array
    {
        if ($isRootAdmin === false) {
            return ['ok' => false, 'message' => 'Only a global administrator of the whole installation can change this. Nothing was saved.'];
        }
        $m = is_string($mode) === true ? self::modeWord($mode) : null;
        if ($m === null) {
            return ['ok' => false, 'message' => 'That choice was not recognised. Nothing was saved.'];
        }
        self::upsert($db, null, self::KEY_MODE, $m);
        self::upsert($db, null, self::KEY_LOCKED, $locked === true ? '1' : '0');

        return ['ok' => true, 'message' => 'Saved.'];
    }

    private static function upsert(\mysqli $db, ?int $siteId, string $key, string $value): void
    {
        $stmt = $db->prepare(
            'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) VALUES (?, ?, ?, ?, 0) '
            . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
        );
        $default = $value;
        $stmt->bind_param('isss', $siteId, $key, $value, $default);
        $stmt->execute();
        $stmt->close();
    }

    // =========================================================================
    // 2️⃣ A member's own choices (the ONE writer of tblNoticeboardAlerts)
    // =========================================================================

    public static function ready(\mysqli $db): bool
    {
        return NoticeboardSuggestions::ready($db) === true && self::tableExists($db) === true;
    }

    private static function tableExists(\mysqli $db): bool
    {
        try {
            $r = $db->query("SHOW TABLES LIKE 'tblNoticeboardAlerts'");

            return $r !== false && $r->num_rows > 0;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * The boards this person may switch alerts on for (every board with notices of its own that they may open), each with their
     * current choice.
     *
     * @return list<array{boardID:int, name:string, weeklyEmail:bool, pushOnLive:bool, roundupDay:?int}>
     */
    public static function choicesFor(\mysqli $db, int $userId, int $siteId): array
    {
        $out = [];
        if ($userId <= 0 || self::ready($db) === false) {
            return $out;
        }
        $stmt = $db->prepare('SELECT `boardID`, `weeklyEmail`, `pushOnLive`, `roundupDay` FROM `tblNoticeboardAlerts` WHERE `userID` = ? AND `siteID` = ?');
        $stmt->bind_param('ii', $userId, $siteId);
        $stmt->execute();
        $mine = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            $mine[(int) $r['boardID']] = $r;
        }
        $stmt->close();
        foreach (NoticeboardBoards::seeableBy($db, $userId, $siteId) as $board) {
            if ((string) $board['kind'] !== 'board') {
                continue;
            }
            $id    = (int) $board['boardID'];
            $row   = $mine[$id] ?? null;
            $out[] = [
                'boardID' => $id, 'name' => (string) $board['name'],
                'weeklyEmail' => $row !== null && (int) $row['weeklyEmail'] === 1,
                'pushOnLive'  => $row !== null && (int) $row['pushOnLive'] === 1,
                'roundupDay'  => $row !== null && $row['roundupDay'] !== null ? (int) $row['roundupDay'] : null,
            ];
        }

        return $out;
    }

    /**
     * Save one member's choice for one board. Both off removes the row (no row = nothing is sent). A board the person cannot see, or
     * that holds no notices of its own, is refused with the same words as a board that does not exist.
     *
     * @return array{ok:bool, message:string}
     */
    public static function saveOne(\mysqli $db, int $userId, int $siteId, int $boardId, bool $weeklyEmail, bool $pushOnLive, mixed $roundupDay): array
    {
        $gone = ['ok' => false, 'message' => 'That noticeboard is not here.'];
        if ($userId <= 0 || self::ready($db) === false) {
            return $gone;
        }
        $db->begin_transaction();
        try {
            $board = NoticeboardManage::readBoard($db, $siteId, $boardId, true);
            if ($board === null || (string) $board['kind'] !== 'board' || NoticeboardBoards::maySee($db, $userId, $siteId, $board) === false) {
                $db->rollback();

                return $gone;
            }
            if ($weeklyEmail === false && $pushOnLive === false) {
                $del = $db->prepare('DELETE FROM `tblNoticeboardAlerts` WHERE `boardID` = ? AND `userID` = ?');
                $del->bind_param('ii', $boardId, $userId);
                $del->execute();
                $del->close();
            } else {
                $day = null;
                if (is_string($roundupDay) === true && preg_match('/^[1-7]$/', $roundupDay) === 1) {
                    $day = (int) $roundupDay;
                } elseif (is_int($roundupDay) === true && $roundupDay >= 1 && $roundupDay <= 7) {
                    $day = $roundupDay;
                }
                $now = gmdate('Y-m-d H:i:s');
                $w   = $weeklyEmail === true ? 1 : 0;
                $p   = $pushOnLive === true ? 1 : 0;
                $up  = $db->prepare(
                    'INSERT INTO `tblNoticeboardAlerts` (`boardID`, `siteID`, `userID`, `weeklyEmail`, `pushOnLive`, `roundupDay`, `createdAtUtc`) VALUES (?, ?, ?, ?, ?, ?, ?) '
                    . 'ON DUPLICATE KEY UPDATE `weeklyEmail` = VALUES(`weeklyEmail`), `pushOnLive` = VALUES(`pushOnLive`), `roundupDay` = VALUES(`roundupDay`)'
                );
                $up->bind_param('iiiiiis', $boardId, $siteId, $userId, $w, $p, $day, $now);
                $up->execute();
                $up->close();
            }
            $db->commit();
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
            }
            throw $e;
        }

        return ['ok' => true, 'message' => 'Your alert choices were saved.'];
    }

    /**
     * Save what a form with SEVERAL boards posted (the Notification preferences page). Only a board the form marked as drawn
     * (`nbAlertDrawn[<boardID>]`) is touched, so a board that was not on the page can never have its choice changed or cleared (#667).
     *
     * @param array<string,mixed> $post
     * @return int How many boards were written.
     */
    public static function saveFromPost(\mysqli $db, int $userId, int $siteId, array $post): int
    {
        $drawn = is_array($post['nbAlertDrawn'] ?? null) === true ? $post['nbAlertDrawn'] : [];
        $email = is_array($post['nbAlertEmail'] ?? null) === true ? $post['nbAlertEmail'] : [];
        $push  = is_array($post['nbAlertPush'] ?? null) === true ? $post['nbAlertPush'] : [];
        $day   = is_array($post['nbAlertDay'] ?? null) === true ? $post['nbAlertDay'] : [];
        $done  = 0;
        foreach ($drawn as $key => $mark) {
            $id = (int) $key;
            if ($mark !== '1' || $id <= 0) {
                continue;
            }
            $r = self::saveOne($db, $userId, $siteId, $id, ($email[$key] ?? '') === '1', ($push[$key] ?? '') === '1', $day[$key] ?? null);
            if ($r['ok'] === true) {
                $done++;
            }
        }

        return $done;
    }

    /** The form block for one board's choices, as plain HTML (shared by the board page and the notifications page). */
    public static function formFields(array $choice, string $mode, string $idPrefix): string
    {
        $esc = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $id  = (int) $choice['boardID'];
        $h   = '<input type="hidden" name="nbAlertDrawn[' . $id . ']" value="1">';
        $h  .= '<div class="form-check"><input class="form-check-input" type="checkbox" name="nbAlertPush[' . $id . ']" value="1" id="' . $esc($idPrefix) . 'push-' . $id . '"'
            . ($choice['pushOnLive'] === true ? ' checked' : '') . '><label class="form-check-label" for="' . $esc($idPrefix) . 'push-' . $id . '">Tell me with a pop-up message when a new notice goes up</label></div>';
        $h  .= '<div class="form-check"><input class="form-check-input" type="checkbox" name="nbAlertEmail[' . $id . ']" value="1" id="' . $esc($idPrefix) . 'mail-' . $id . '"'
            . ($choice['weeklyEmail'] === true ? ' checked' : '') . '><label class="form-check-label" for="' . $esc($idPrefix) . 'mail-' . $id . '">Send me a weekly e-mail round-up</label></div>';
        if ($mode === self::MODE_C) {
            $h .= '<div class="mt-1"><label class="form-label small mb-0" for="' . $esc($idPrefix) . 'day-' . $id . '">Round-up day</label> <select class="form-select form-select-sm d-inline-block w-auto" name="nbAlertDay[' . $id . ']" id="' . $esc($idPrefix) . 'day-' . $id . '">';
            foreach (self::DAY_NAMES as $n => $name) {
                $h .= '<option value="' . $n . '"' . (($choice['roundupDay'] ?? 1) === $n ? ' selected' : '') . '>' . $esc($name) . '</option>';
            }
            $h .= '</select></div>';
        }

        return $h;
    }

    // =========================================================================
    // 3️⃣ The sweep
    // =========================================================================

    /**
     * Is this moment inside the overnight hold for the mode? A and C hold the push between 21:00 and 08:00 ON THE ORGANISATION'S CLOCK;
     * B never holds. The hour is read from the moment converted to the organisation's zone, so a clock-change night is judged by what
     * the wall clock really says.
     */
    public static function isQuiet(string $mode, \DateTimeImmutable $nowUtc, string $zoneName): bool
    {
        if ($mode === self::MODE_B) {
            return false;
        }
        $hour = (int) $nowUtc->setTimezone(new \DateTimeZone($zoneName))->format('G');

        return $hour >= self::QUIET_FROM_HOUR || $hour < self::QUIET_TO_HOUR;
    }

    /**
     * The most recent round-up moment (as UTC) at or before `$nowUtc`, for a weekday (1 Monday ... 7 Sunday) and hour on the
     * organisation's clock.
     */
    public static function lastRoundupSlot(\DateTimeImmutable $nowUtc, string $zoneName, int $day, int $hour): \DateTimeImmutable
    {
        $zone  = new \DateTimeZone($zoneName);
        $local = $nowUtc->setTimezone($zone);
        $back  = ((int) $local->format('N') - $day + 7) % 7;
        $slot  = $local->setTime(0, 0)->modify('-' . $back . ' days')->setTime($hour, 0);
        if ($slot > $local) {
            $slot = $slot->modify('-7 days')->setTime($hour, 0);
        }

        return $slot->setTimezone(new \DateTimeZone('UTC'));
    }

    /** @return array{day:int, hour:int} */
    private static function roundupFor(string $mode, mixed $memberDay): array
    {
        if ($mode === self::MODE_B) {
            return self::ROUNDUP_B;
        }
        if ($mode === self::MODE_C) {
            $d = $memberDay === null ? 1 : (int) $memberDay;

            return ['day' => $d >= 1 && $d <= 7 ? $d : 1, 'hour' => self::ROUNDUP_C_HOUR];
        }

        return self::ROUNDUP_A;
    }

    /**
     * One pass over every active organisation. Never throws; numbers only come back.
     *
     * @param \DateTimeImmutable|null $nowUtc "Now". Null = the real moment.
     * @param callable|null           $mail   For tests: called in place of `Mailer::send()` with (address, subject, body, options).
     * @param callable|null           $push   For tests: called in place of `WebPush::sendToChannel()` with its arguments; answers `['sent'=>int, ...]`.
     *
     * @return array{marked:int, pushed:int, pushHeld:int, emails:int, failed:int}
     */
    public static function sweep(\mysqli $db, ?\DateTimeImmutable $nowUtc = null, ?callable $mail = null, ?callable $push = null): array
    {
        $out = ['marked' => 0, 'pushed' => 0, 'pushHeld' => 0, 'emails' => 0, 'failed' => 0];
        $nowUtc = ($nowUtc ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('UTC'));
        try {
            if (self::ready($db) === false) {
                return $out;
            }
            $sites = array_column($db->query('SELECT `siteID` FROM `tblSites` WHERE `isActive` = 1')->fetch_all(MYSQLI_ASSOC), 'siteID');
        } catch (\Throwable $e) {
            error_log('Noticeboard alerts: the sweep could not start: ' . get_class($e));
            $out['failed']++;

            return $out;
        }
        foreach ($sites as $sid) {
            try {
                self::sweepSite($db, (int) $sid, $nowUtc, $mail, $push, $out);
            } catch (\Throwable $e) {
                $out['failed']++;
                error_log('Noticeboard alerts: an organisation\'s pass stopped: ' . get_class($e));
            }
        }

        return $out;
    }

    /** @param array{marked:int, pushed:int, pushHeld:int, emails:int, failed:int} $out */
    private static function sweepSite(\mysqli $db, int $siteId, \DateTimeImmutable $nowUtc, ?callable $mail, ?callable $push, array &$out): void
    {
        $mode = self::effectiveMode($db, $siteId);
        $zone = Site::timezone($siteId);
        $nowLocal = $nowUtc->setTimezone(new \DateTimeZone($zone))->format('Y-m-d H:i:s');
        $stamp = $nowUtc->format('Y-m-d H:i:s');
        $quiet = self::isQuiet($mode, $nowUtc, $zone);
        $defaultBoardId = NoticeboardBoards::defaultBoardId($db, $siteId);

        $stmt = $db->prepare('SELECT ' . NoticeboardBoards::COLUMNS . ' FROM `tblNoticeboards` WHERE `siteID` = ? AND `kind` = \'board\' AND `isArchived` = 0 ORDER BY `boardID`');
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $boards = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        foreach ($boards as $board) {
            foreach (['boardID', 'siteID', 'isDefault', 'onPublicDoor', 'isArchived', 'sortOrder'] as $k) {
                $board[$k] = (int) $board[$k];
            }
            try {
                $live = self::liveNotices($db, $siteId, $board, $zone, $nowLocal, $defaultBoardId);
                $live = self::reopenBackfilled($db, $siteId, $live, $zone);
                // 1) first seen live: marked for every notice, opted in or not.
                foreach ($live as $i => $row) {
                    if ($row['alertedAt'] === null) {
                        $m = $db->prepare('UPDATE `tblNoticeboardPosters` SET `alertedAt` = ? WHERE `posterID` = ? AND `siteID` = ? AND `alertedAt` IS NULL');
                        $pid = (int) $row['posterID'];
                        $m->bind_param('sii', $stamp, $pid, $siteId);
                        $m->execute();
                        if ($m->affected_rows === 1) {
                            $out['marked']++;
                            $live[$i]['alertedAt'] = $stamp;
                        }
                        $m->close();
                    }
                }
                // 2) the push, held overnight in A and C.
                $toPush = array_values(array_filter($live, static fn (array $r): bool => $r['pushedAt'] === null));
                if ($toPush !== []) {
                    if ($quiet === true) {
                        $out['pushHeld'] += count($toPush);
                    } else {
                        $out['pushed'] += self::pushNotices($db, $siteId, $board, $toPush, $stamp, $push);
                    }
                }
                // 3) the round-up.
                $out['emails'] += self::roundups($db, $siteId, $board, $live, $mode, $zone, $nowUtc, $nowLocal, $mail);
            } catch (\Throwable $e) {
                $out['failed']++;
                error_log('Noticeboard alerts: a board\'s pass stopped: ' . get_class($e));
            }
        }
    }

    /**
     * The notices live on a board right now, as a reader sees them (the ONE live rule), each with `alertedAt` and `pushedAt` (null or text).
     *
     * @param array<string,mixed> $board
     * @return list<array<string,mixed>>
     */
    private static function liveNotices(\mysqli $db, int $siteId, array $board, string $zone, string $nowLocal, ?int $defaultBoardId): array
    {
        $bw   = NoticeboardBoards::boardWhere('', $board);
        $cols = NoticeboardPosters::columnsFor($db) . ', `alertedAt`, `pushedAt`';
        $base = 'SELECT ' . $cols . ' FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0 AND `isDraft` = 0 AND `suggestState` IS NULL' . $bw['sql'];
        $lim  = max(1, self::$rowLimit);

        // 1) What STILL NEEDS ATTENTION first, newest first: not yet marked or pushed, or marked before its own show-from day (the upgrade's
        //    backfill, see `reopenBackfilled()`; `DATE(alertedAt) <= showFrom` is a safe superset, the exact test is made in PHP). A once-only
        //    notice whose day was before yesterday is over and is left out, so old ended rows never fill the batch and starve newer ones.
        //    #1257 B4 fix 3: this used to be ONE query ordered by id with LIMIT 500 over every notice, so past 500 notices the newer ones were
        //    never marked, pushed or rounded up. Anything left over by the limit is picked up by the next sweep.
        $yesterday = (new \DateTimeImmutable(substr($nowLocal, 0, 10), new \DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d');
        $stmt = $db->prepare(
            $base . ' AND (`alertedAt` IS NULL OR `pushedAt` IS NULL OR (`showFrom` IS NOT NULL AND DATE(`alertedAt`) <= `showFrom`)) '
            . "AND (`scheduleType` <> 'once' OR `eventDate` IS NULL OR `eventDate` >= ?) ORDER BY `posterID` DESC LIMIT " . $lim
        );
        $stmt->bind_param('i' . $bw['types'] . 's', $siteId, ...[...$bw['params'], $yesterday]);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $seen = [];
        foreach ($rows as $r) {
            $seen[(int) $r['posterID']] = true;
        }
        // 2) Then what is already done, newest first: only needed for the round-up's "coming up soon" list.
        $stmt = $db->prepare($base . ' AND `alertedAt` IS NOT NULL AND `pushedAt` IS NOT NULL ORDER BY `posterID` DESC LIMIT ' . $lim);
        $stmt->bind_param('i' . $bw['types'], $siteId, ...$bw['params']);
        $stmt->execute();
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
            if (isset($seen[(int) $r['posterID']]) === false) {
                $rows[] = $r;
            }
        }
        $stmt->close();
        usort($rows, static fn (array $a, array $b): int => (int) $a['posterID'] <=> (int) $b['posterID']);

        return NoticeboardSchedule::liveRows($rows, $zone, NoticeboardSchedule::VIEW_READER, ', ', $nowLocal, $defaultBoardId);
    }

    /**
     * 🔁 #1257 B4 fix 5. Migration 501 marked EVERY existing notice as already alerted and pushed, including ones scheduled to appear
     * LATER (`showFrom` in the future); left alone those would never be announced. A notice cannot be marked before it is live, so a mark
     * whose local day is EARLIER than the notice's own show-from day can only be that backfill: it is cleared (one conditional UPDATE) and
     * the notice is announced as new when it appears. No schema change; a notice with no show-from day is untouched.
     *
     * @param list<array<string,mixed>> $live
     * @return list<array<string,mixed>> `$live` with the cleared marks reflected.
     */
    private static function reopenBackfilled(\mysqli $db, int $siteId, array $live, string $zone): array
    {
        foreach ($live as $i => $row) {
            $from = (string) ($row['showFrom'] ?? '');
            if ($from === '' || $row['alertedAt'] === null) {
                continue;
            }
            $markedDay = (new \DateTimeImmutable((string) $row['alertedAt'], new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($zone))->format('Y-m-d');
            if (strcmp($markedDay, $from) >= 0) {
                continue;
            }
            $m   = $db->prepare('UPDATE `tblNoticeboardPosters` SET `alertedAt` = NULL, `pushedAt` = NULL WHERE `posterID` = ? AND `siteID` = ? AND `alertedAt` = ?');
            $pid = (int) $row['posterID'];
            $at  = (string) $row['alertedAt'];
            $m->bind_param('iis', $pid, $siteId, $at);
            $m->execute();
            if ($m->affected_rows === 1) {
                $live[$i]['alertedAt'] = null;
                $live[$i]['pushedAt']  = null;
            }
            $m->close();
        }

        return $live;
    }

    /**
     * Send the push messages for notices going live. The notice is CLAIMED (`pushedAt`) first, in one conditional UPDATE, so a notice is never
     * pushed twice; a claimed notice nobody opted in for is simply done. Members are asked about at SEND time.
     *
     * @param array<string,mixed>       $board
     * @param list<array<string,mixed>> $notices
     * @return int Notices claimed and pushed.
     */
    private static function pushNotices(\mysqli $db, int $siteId, array $board, array $notices, string $stamp, ?callable $push): int
    {
        $claimed = [];
        foreach ($notices as $row) {
            $c   = $db->prepare('UPDATE `tblNoticeboardPosters` SET `pushedAt` = ? WHERE `posterID` = ? AND `siteID` = ? AND `pushedAt` IS NULL');
            $pid = (int) $row['posterID'];
            $c->bind_param('sii', $stamp, $pid, $siteId);
            $c->execute();
            if ($c->affected_rows === 1) {
                $claimed[] = $row;
            }
            $c->close();
        }
        if ($claimed === []) {
            return 0;
        }
        $boardId = (int) $board['boardID'];
        $stmt = $db->prepare('SELECT a.`userID` FROM `tblNoticeboardAlerts` a WHERE a.`boardID` = ? AND a.`siteID` = ? AND a.`pushOnLive` = 1 ORDER BY a.`userID`');
        $stmt->bind_param('ii', $boardId, $siteId);
        $stmt->execute();
        $optedIn = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'userID'));
        $stmt->close();
        // Still allowed to see the board, asked NOW.
        $may = [];
        foreach ($optedIn as $uid) {
            if (self::accountIsOn($db, $uid, $siteId) === true && NoticeboardBoards::maySee($db, $uid, $siteId, $board) === true) {
                $may[] = $uid;
            }
        }
        if ($may === []) {
            return count($claimed);
        }
        $path = Site::url('noticeboard') . ((int) $board['isDefault'] === 1 ? '' : '?board=' . $boardId);
        $send = static function (array $payload, array $to, string $tag) use ($siteId, $push): void {
            if ($push !== null) {
                $push($siteId, self::CHANNEL, $payload, self::PUSH_SECONDS, 'normal', $tag, null, $to);

                return;
            }
            WebPush::sendToChannel($siteId, self::CHANNEL, $payload, self::PUSH_SECONDS, 'normal', $tag, null, $to);
        };
        // 🔒 #1257 B4 fix 6: what each person may SEE is asked first, so a message never counts or names a notice they cannot open
        //    (a notice built from an event their board audience may not see). A person who may see more than MAX_SINGLE_PUSHES gets ONE
        //    message worded with THEIR OWN count; people with the same count share one send.
        $perNotice = [];
        $bigCounts = [];
        foreach ($may as $uid) {
            $mine = NoticeboardEvents::visibleTo($db, $uid, $siteId, $claimed);
            if ($mine === []) {
                continue;
            }
            if (count($mine) > self::MAX_SINGLE_PUSHES) {
                $bigCounts[count($mine)][] = $uid;
                continue;
            }
            foreach ($mine as $row) {
                $perNotice[(int) $row['posterID']][] = $uid;
            }
        }
        foreach ($bigCounts as $n => $to) {
            $send(['title' => $n . ' new notices on ' . (string) $board['name'], 'body' => '', 'url' => $path, 'tag' => 'noticeboard-' . $boardId], $to, 'noticeboard-' . $boardId);
        }
        foreach ($claimed as $row) {
            $pid = (int) $row['posterID'];
            if (isset($perNotice[$pid]) === true) {
                // The notice's title and nothing else: the words can appear on a locked screen.
                $send(['title' => (string) $row['title'], 'body' => '', 'url' => $path, 'tag' => 'noticeboard-' . $pid], $perNotice[$pid], 'noticeboard-' . $pid);
            }
        }

        return count($claimed);
    }

    /** Is the person's account, and their membership of this organisation, switched on? */
    private static function accountIsOn(\mysqli $db, int $userId, int $siteId): bool
    {
        $stmt = $db->prepare('SELECT 1 FROM `tblUsers` u JOIN `tblUserSites` us ON us.`userID` = u.`userID` AND us.`siteID` = ? WHERE u.`userID` = ? AND u.`isActive` = 1 AND us.`isActive` = 1');
        $stmt->bind_param('ii', $siteId, $userId);
        $stmt->execute();
        $on = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();

        return $on;
    }

    /**
     * The weekly round-ups due for one board. A member's round-up is DUE when its latest slot (the mode's weekday and hour on the
     * organisation's clock) is later than the moment they opted in or last had a round-up considered. It is claimed first (one conditional UPDATE),
     * and sent only if something is new: a live notice first seen after that baseline. Nothing new = nothing is sent, but the slot is used up.
     *
     * @param array<string,mixed>       $board
     * @param list<array<string,mixed>> $live
     * @return int E-mails handed to the mail service.
     */
    private static function roundups(\mysqli $db, int $siteId, array $board, array $live, string $mode, string $zone, \DateTimeImmutable $nowUtc, string $nowLocal, ?callable $mail): int
    {
        $boardId = (int) $board['boardID'];
        $stmt = $db->prepare(
            'SELECT a.`alertID`, a.`userID`, a.`roundupDay`, a.`lastDigestAtUtc`, a.`createdAtUtc`, u.`emailAddress` FROM `tblNoticeboardAlerts` a '
            . 'JOIN `tblUsers` u ON u.`userID` = a.`userID` WHERE a.`boardID` = ? AND a.`siteID` = ? AND a.`weeklyEmail` = 1 ORDER BY a.`alertID`'
        );
        $stmt->bind_param('ii', $boardId, $siteId);
        $stmt->execute();
        $people = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $sent  = 0;
        $stamp = $nowUtc->format('Y-m-d H:i:s');
        $utc   = new \DateTimeZone('UTC');
        foreach ($people as $p) {
            $when = self::roundupFor($mode, $p['roundupDay']);
            $slot = self::lastRoundupSlot($nowUtc, $zone, $when['day'], $when['hour']);
            $baseText = (string) ($p['lastDigestAtUtc'] ?? $p['createdAtUtc']);
            $base = new \DateTimeImmutable($baseText, $utc);
            if ($slot <= $base) {
                continue;   // not due: this slot is no later than the opt-in or the last round-up
            }
            // Claim the slot first: a second sweep cannot send it again.
            $old = $p['lastDigestAtUtc'];
            $c   = $db->prepare(
                'UPDATE `tblNoticeboardAlerts` SET `lastDigestAtUtc` = ? WHERE `alertID` = ? AND (`lastDigestAtUtc` <=> ?)'
            );
            $aid = (int) $p['alertID'];
            $c->bind_param('sis', $stamp, $aid, $old);
            $c->execute();
            $won = $c->affected_rows === 1;
            $c->close();
            if ($won === false) {
                continue;
            }
            $uid = (int) $p['userID'];
            $address = trim((string) $p['emailAddress']);
            if (self::accountIsOn($db, $uid, $siteId) === false || NoticeboardBoards::maySee($db, $uid, $siteId, $board) === false
                || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $mine = NoticeboardEvents::visibleTo($db, $uid, $siteId, $live);
            $new  = [];
            $soon = [];
            $limitDay = $nowUtc->setTimezone(new \DateTimeZone($zone))->modify('+' . self::LOOK_AHEAD_DAYS . ' days')->format('Y-m-d');
            foreach ($mine as $row) {
                $isNew = $row['alertedAt'] !== null && strcmp((string) $row['alertedAt'], $baseText) > 0;
                if ($isNew === true) {
                    $new[] = $row;
                } else {
                    $next = substr((string) ($row['_nextAt'] ?? ''), 0, 10);
                    if ($next !== '' && strcmp($next, substr($nowLocal, 0, 10)) >= 0 && strcmp($next, $limitDay) <= 0) {
                        $soon[] = $row;
                    }
                }
            }
            if ($new === []) {
                continue;   // nothing new: no e-mail
            }
            $body = self::roundupBody($board, $new, $soon, $siteId);
            $subject = 'New on the noticeboard: ' . (string) $board['name'];
            $options = ['bodyIsText' => true, 'siteId' => $siteId];
            try {
                if ($mail !== null) {
                    $mail($address, $subject, $body, $options);
                } else {
                    Mailer::send($address, $subject, $body, [], $options);
                }
                $sent++;
            } catch (\Throwable $e) {
                error_log('Noticeboard alerts: a round-up could not be handed to the mail service: ' . get_class($e));
            }
        }

        return $sent;
    }

    /**
     * @param array<string,mixed>       $board
     * @param list<array<string,mixed>> $new
     * @param list<array<string,mixed>> $soon
     */
    private static function roundupBody(array $board, array $new, array $soon, int $siteId): string
    {
        $line = static function (array $r): string {
            $when = trim((string) ($r['_when'] ?? ''));

            return '- ' . (string) $r['title'] . ($when !== '' ? ' (' . $when . ')' : '');
        };
        $text = 'New on the noticeboard "' . (string) $board['name'] . "\":\n" . implode("\n", array_map($line, array_slice($new, 0, self::MAX_LISTED))) . "\n";
        if (count($new) > self::MAX_LISTED) {
            $text .= '... and ' . (count($new) - self::MAX_LISTED) . " more.\n";
        }
        if ($soon !== []) {
            $text .= "\nAlso coming up in the next " . self::LOOK_AHEAD_DAYS . " days:\n" . implode("\n", array_map($line, array_slice($soon, 0, self::MAX_LISTED))) . "\n";
        }
        $link = PortalAddress::absolute('noticeboard' . ((int) $board['isDefault'] === 1 ? '' : '?board=' . (int) $board['boardID']), $siteId);
        $acct = PortalAddress::absolute('account/notifications', $siteId);

        return $text . "\n" . ($link !== '' ? 'Open the noticeboard: ' . $link . "\n" : '')
            . 'You are sent this because you switched on the weekly round-up for this board.'
            . ($acct !== '' ? ' To stop it: ' . $acct : ' To stop it, change your choice under Notification preferences in the portal.');
    }
}
