<?php
// Path: _core/AnnouncementMail.php
/**
 * -----------------------------------------------------------------------------
 * E-mailing an announcement to members when it goes live 📢✉️ (#1224, D-304)
 * -----------------------------------------------------------------------------
 * The ONE place that decides who is sent an announcement, sends it, and says
 * what has happened to it. `sweep()` is a step of `cron/mail-queue`, because an
 * announcement can go live later (by date, or by approval) with nobody pressing
 * anything.
 *
 * AN E-MAIL CANNOT BE RECALLED, so it goes ONCE. In one transaction: one
 * conditional UPDATE claims the announcement (ticked, published, not deleted,
 * time reached, not expired, not already claimed), the messages are written to
 * the mail queue, and only then is it committed. A second run at the same
 * moment waits on the row and then finds `emailedAt` filled. If anything fails,
 * the claim is rolled back with the messages. `emailedAt` is never cleared, so
 * an edit can never send it again.
 *
 * WHY MailQueue::add() AND NOT Mailer::send(). send() with `sendNow` false
 * keeps a message, but if the queue cannot take it, it SENDS IT AT ONCE. Inside
 * a transaction that could be rolled back, that would mean the same person
 * being sent the same notice again at every run. add() only ever stores, and
 * throws when it cannot.
 *
 * WITHDRAWING. Messages still WAITING stop once the announcement is deleted,
 * unpublished, moved to a future publish time, expired, or its tick removed:
 * `stopWithdrawn()` is the one place. Every page and API that changes an
 * announcement calls it at once, and the mail job calls it before it sends, so
 * a route nobody thought of is still caught. Publishing it AGAIN does not send
 * it again, not even to those whose message was stopped: `emailedAt` stays.
 *
 * WHAT THIS CANNOT DO:
 *   - Take back a message already sent, or one a run holds at this moment.
 *   - Stop a waiting message because its READER changed (switched off, left,
 *     or turned these e-mails off). Erasing a person does remove theirs.
 *   - Prove anybody received it: the page says "put in the queue", no more.
 *   - Know about a restore. A backup taken before an announcement was e-mailed
 *     brings it back unclaimed, so DbBackup empties `emailLiveAt` on restored
 *     rows that are ticked and unsent (holdRestoredAnnouncements()). A DRAFT
 *     e-mailed after the backup can still go again if somebody publishes it.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1224
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

use mysqli;

final class AnnouncementMail
{
    /**
     * How long after going live (see liveSql/noteLive) it is still worth
     * e-mailing. After a long stoppage of the job nobody is sent last week's
     * notice, and a waiting message is dropped after the same span.
     */
    public const WINDOW_DAYS = 3;

    /** At most this many announcements in one run of the job. */
    private const PER_RUN = 5;

    /**
     * 🕰️ The moment the three days are counted from: the LATER of `emailLiveAt`
     * (noteLive()) and the publish time. Every one is UTC.
     *
     * NEVER `updatedAt`. It moves for reasons that are not news (pinning an old
     * notice, erasing its author), and counting from it e-mailed six-week-old
     * announcements to everybody. NULL `emailLiveAt` gives NULL, so never due.
     */
    private const SINCE_SQL = 'GREATEST(`emailLiveAt`, COALESCE(`publishAt`, `emailLiveAt`))';

    /**
     * 🔎 The one statement of "may be e-mailed now". Fixed text.
     */
    private static function dueSql(): string
    {
        return '`emailMembers` = 1 AND `emailedAt` IS NULL AND `isPublished` = 1 AND `isDeleted` = 0 '
            . 'AND (`publishAt` IS NULL OR `publishAt` <= UTC_TIMESTAMP()) '
            . 'AND (`expiresAt` IS NULL OR `expiresAt` > UTC_TIMESTAMP()) '
            . 'AND ' . self::SINCE_SQL . ' > UTC_TIMESTAMP() - INTERVAL ' . self::WINDOW_DAYS . ' DAY';
    }

    /**
     * 📷 Whether one announcement can be SEEN now and is ticked. Read it before
     * a change and hand it to noteLive() after.
     *
     * Seen means published AND its publish time reached: a scheduled one is not
     * live yet. Expiry is deliberately left out. If an expired notice counted as
     * not live, extending or clearing its expiry would start the days again and
     * e-mail old news.
     *
     * @return array{visible:bool, ticked:bool}|null Null when there is none.
     */
    public static function liveState(mysqli $db, int $announcementId): ?array
    {
        $stmt = $db->prepare(
            'SELECT `isPublished` = 1 AND (`publishAt` IS NULL OR `publishAt` <= UTC_TIMESTAMP()) AS `visible`, `emailMembers` '
            . 'FROM `tblAnnouncements` WHERE `announcementID` = ?'
        );
        $stmt->bind_param('i', $announcementId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row === null ? null : ['visible' => (int) $row['visible'] === 1, 'ticked' => (int) $row['emailMembers'] === 1];
    }

    /**
     * 🟢 Start the three days: EVERY route that can publish an announcement,
     * change its publish time or tick it calls this after its change. It stamps
     * `emailLiveAt` when it was not already both visible and ticked (published,
     * ticked, or its time cleared or brought to now). One already visible and
     * ticked is never stamped again. A scheduled one is stamped too, and its
     * days still count from `publishAt`, the later of the two. A route that
     * forgets sends nothing, which is the safe way to be wrong.
     *
     * @param array{visible:bool, ticked:bool}|null $before liveState() from
     *        before the change; null for a new announcement.
     */
    public static function noteLive(mysqli $db, int $announcementId, ?array $before): void
    {
        if ($before !== null && $before['visible'] === true && $before['ticked'] === true) {
            return;
        }
        // ⚠️ `updatedAt` = `updatedAt`: this is not an edit of the notice.
        $stmt = $db->prepare(
            'UPDATE `tblAnnouncements` SET `emailLiveAt` = UTC_TIMESTAMP(), `updatedAt` = `updatedAt` '
            . 'WHERE `announcementID` = ? AND `isPublished` = 1 AND `emailMembers` = 1 AND `emailedAt` IS NULL AND `isDeleted` = 0'
        );
        $stmt->bind_param('i', $announcementId);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * ✋ Stop the messages still waiting for announcements that are no longer
     * live or no longer ticked. THE ONE PLACE. With a number, that
     * announcement only; without, every one that has messages waiting.
     *
     * It judges the announcement as STORED, so it can be asked after any
     * change and does nothing to one that is still live. Never throws.
     *
     * @return int|null How many were stopped; null when it could not be done.
     */
    public static function stopWithdrawn(mysqli $db, ?int $announcementId = null): ?int
    {
        try {
            $sql = "SELECT DISTINCT `q`.`origin` FROM `tblMailQueue` `q` WHERE `q`.`status` IN ('queued', 'held') "
                . "AND `q`.`origin` LIKE 'announcement:%' "
                . ($announcementId === null ? '' : 'AND `q`.`origin` = ? ')
                . 'AND NOT EXISTS (SELECT 1 FROM `tblAnnouncements` `a` '
                . 'WHERE `a`.`announcementID` = CAST(SUBSTRING(`q`.`origin`, 14) AS UNSIGNED) '
                . 'AND `a`.`emailMembers` = 1 AND `a`.`isPublished` = 1 AND `a`.`isDeleted` = 0 '
                . 'AND (`a`.`publishAt` IS NULL OR `a`.`publishAt` <= UTC_TIMESTAMP()) '
                . 'AND (`a`.`expiresAt` IS NULL OR `a`.`expiresAt` > UTC_TIMESTAMP()))';
            $stmt = $db->prepare($sql);
            if ($announcementId !== null) {
                $origin = 'announcement:' . $announcementId;
                $stmt->bind_param('s', $origin);
            }
            $stmt->execute();
            $origins = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'origin');
            $stmt->close();

            $stopped = 0;
            foreach ($origins as $origin) {
                $stopped += MailQueue::removeWaitingFrom(
                    $db,
                    (string) $origin,
                    'withdrawn',
                    self::stoppedReason((int) substr((string) $origin, 13))
                );
            }

            return $stopped;
        } catch (\Throwable $e) {
            error_log('Announcement e-mail: could not stop waiting messages: ' . get_class($e));

            return null;
        }
    }

    /**
     * The send log's reason for one stopped message. It names the announcement
     * by number, so stoppedCount() can count them later without a column.
     */
    private static function stoppedReason(int $announcementId): string
    {
        return 'Not sent: announcement #' . $announcementId
            . ' was withdrawn, or its e-mail tick was removed, before this message could go.';
    }

    /** How many of one announcement's messages were stopped, as the send log has it. */
    private static function stoppedCount(mysqli $db, int $announcementId): int
    {
        $reason = self::stoppedReason($announcementId);
        $stmt   = $db->prepare("SELECT COUNT(*) FROM `tblEmailLog` WHERE `errorCode` = 'withdrawn' AND `errorDetail` = ?");
        $stmt->bind_param('s', $reason);
        $stmt->execute();
        $count = (int) $stmt->get_result()->fetch_row()[0];
        $stmt->close();

        return $count;
    }

    /** 🗣️ What stopWithdrawn() did, to add to a page's message. '' when nothing was waiting. */
    public static function stoppedWords(?int $stopped): string
    {
        if ($stopped === null) {
            return ' The portal could not check for e-mails still waiting to go.';
        }
        if ($stopped === 0) {
            return '';
        }

        return ' ' . $stopped . ($stopped === 1 ? ' e-mail still waiting was stopped' : ' e-mails still waiting were stopped')
            . '; ones already sent cannot be recalled.';
    }

    /** How many of one announcement's messages are still waiting to go. */
    public static function waitingCount(mysqli $db, int $announcementId): int
    {
        $origin = 'announcement:' . $announcementId;
        $stmt   = $db->prepare("SELECT COUNT(*) FROM `tblMailQueue` WHERE `origin` = ? AND `status` IN ('queued', 'held')");
        $stmt->bind_param('s', $origin);
        $stmt->execute();
        $count = (int) $stmt->get_result()->fetch_row()[0];
        $stmt->close();

        return $count;
    }

    /**
     * 👥 Who it would reach in one organisation: one entry per e-mail address.
     *
     * The account is switched on, has an active membership of THAT
     * organisation, is not erased or merged away, has a usable address and has
     * not switched announcement e-mails off. Those who refused are dropped
     * BEFORE duplicates are removed, so a shared mailbox is written to when at
     * least one of its owners still wants it (#666). A global administrator
     * with no membership is not a member and is not sent it.
     *
     * @return list<string>
     */
    public static function recipients(mysqli $db, int $siteId): array
    {
        $stmt = $db->prepare(
            'SELECT `u`.`emailAddress`, `u`.`notifyPrefs` FROM `tblUsers` `u` '
            . 'JOIN `tblUserSites` `us` ON `us`.`userID` = `u`.`userID` AND `us`.`siteID` = ? AND `us`.`isActive` = 1 '
            . 'WHERE `u`.`isActive` = 1 '
            . 'AND NOT ' . GdprEraser::emptiedAccountSql('u') . ' '
            . 'AND NOT ' . AccountMerge::mergedAwaySql('u') . ' '
            . 'ORDER BY `u`.`userID`'
        );
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        $addresses = [];
        foreach ($rows as $row) {
            $prefs = $row['notifyPrefs'] === null ? null : (string) $row['notifyPrefs'];
            if (WebPush::notifyPrefAllows($prefs, 'announcementsNew') === false) {
                continue;
            }
            $address = trim((string) $row['emailAddress']);
            if ($address === '' || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                continue;
            }
            $addresses[mb_strtolower($address)] ??= $address;
        }

        return array_values($addresses);
    }

    /**
     * 🏃 One run. Never throws; answers numbers only.
     *
     * Nothing is claimed while nothing could be sent (emergency shutdown, no
     * mail route): claiming then would use up the one chance.
     *
     * @return array{claimed:int, queued:int, failed:int}
     */
    public static function sweep(mysqli $db): array
    {
        $out = ['claimed' => 0, 'queued' => 0, 'failed' => 0];
        try {
            if (Maintenance::isEmergency() === true || Mailer::canSend() === false) {
                return $out;
            }
            $result = $db->query(
                'SELECT `announcementID`, `siteID` FROM `tblAnnouncements` WHERE ' . self::dueSql()
                . ' AND `siteID` IN (SELECT `siteID` FROM `tblSites` WHERE `isActive` = 1) ORDER BY `announcementID`'
            );
            $due = $result->fetch_all(MYSQLI_ASSOC);
            $result->free();
        } catch (\Throwable $e) {
            error_log('Announcement e-mail: could not look for announcements: ' . get_class($e));
            $out['failed'] = 1;

            return $out;
        }

        foreach ($due as $row) {
            if ($out['claimed'] + $out['failed'] >= self::PER_RUN) {
                break;
            }
            try {
                // An organisation with Announcements switched off has no page
                // to link to. It stays unclaimed, and does not count.
                if (AppRegistry::isEnabledForSite('announcements', (int) $row['siteID']) === false) {
                    continue;
                }
                $queued = self::sendOne($db, (int) $row['announcementID'], (int) $row['siteID']);
                if ($queued !== null) {
                    $out['claimed']++;
                    $out['queued'] += $queued;
                }
            } catch (\Throwable $e) {
                // The class only: a fault's words can quote an address.
                error_log('Announcement e-mail: announcement ' . (int) $row['announcementID'] . ' was not sent: ' . get_class($e));
                $out['failed']++;
            }
        }

        return $out;
    }

    /**
     * 📬 Claim one announcement and put its messages in the queue, all or
     * nothing. Null when it was no longer due (another run had it, or it
     * changed in the meantime).
     */
    private static function sendOne(mysqli $db, int $announcementId, int $siteId): ?int
    {
        $db->begin_transaction();
        try {
            // ⚠️ `updatedAt` = `updatedAt`: sending must not make the page say
            //    the announcement was edited.
            $claim = $db->prepare(
                'UPDATE `tblAnnouncements` SET `emailedAt` = UTC_TIMESTAMP(), `updatedAt` = `updatedAt` '
                . 'WHERE `announcementID` = ? AND `siteID` = ? AND ' . self::dueSql()
            );
            $claim->bind_param('ii', $announcementId, $siteId);
            $claim->execute();
            $claimed = $claim->affected_rows;
            $claim->close();
            if ($claimed !== 1) {
                $db->rollback();

                return null;
            }

            $read = $db->prepare(
                'SELECT `title`, `slug`, `body`, `expiresAt`, '
                . 'DATE_ADD(' . self::SINCE_SQL . ', INTERVAL ' . self::WINDOW_DAYS . ' DAY) AS `staleAt` '
                . 'FROM `tblAnnouncements` WHERE `announcementID` = ?'
            );
            $read->bind_param('i', $announcementId);
            $read->execute();
            $a = $read->get_result()->fetch_assoc();
            $read->close();

            $useBy = (string) $a['staleAt'];
            if ($a['expiresAt'] !== null && (string) $a['expiresAt'] < $useBy) {
                $useBy = (string) $a['expiresAt'];
            }

            $message = self::message($siteId, (string) $a['title'], (string) $a['slug'], (string) $a['body']);
            $addresses = self::recipients($db, $siteId);
            foreach ($addresses as $address) {
                // One row each: nobody sees anybody else's address.
                MailQueue::add($db, [
                    'siteId' => $siteId, 'priority' => MailQueue::BULK, 'to' => [$address],
                    'subject' => $message['subject'], 'html' => $message['html'], 'text' => $message['text'],
                    'files' => [], 'expiresAt' => $useBy, 'repeatSafe' => false,
                    'origin' => 'announcement:' . $announcementId,
                ]);
            }

            $count = count($addresses);
            $mark  = $db->prepare('UPDATE `tblAnnouncements` SET `emailedCount` = ?, `updatedAt` = `updatedAt` WHERE `announcementID` = ?');
            $mark->bind_param('ii', $count, $announcementId);
            $mark->execute();
            $mark->close();

            if ($db->commit() === false) {
                throw new \RuntimeException('commit refused');
            }

            return $count;
        } catch (\Throwable $e) {
            $db->rollback();

            throw $e;
        }
    }

    /**
     * ✍️ The message: title, text, a link, and how to switch these off. A link
     * is left out when the portal has no address to give (PortalAddress).
     *
     * The text is plain, and the HTML version is that text ESCAPED, in the
     * portal's e-mail layout: nothing an author typed is ever read as HTML.
     *
     * @return array{subject:string, text:string, html:string}
     */
    private static function message(int $siteId, string $title, string $slug, string $body): array
    {
        $oneLine = trim((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $title));
        $read    = PortalAddress::absolute('announcements/view?slug=' . rawurlencode($slug), $siteId);
        $prefs   = PortalAddress::absolute('account/notifications', $siteId);

        $text = $oneLine . "\n\n" . str_replace("\r\n", "\n", $body) . "\n\n"
            . ($read !== '' ? 'Read it in the portal: ' . $read . "\n\n" : '')
            . 'To stop getting announcements by e-mail, switch off "Announcements" in your notification preferences'
            . ($prefs !== '' ? ': ' . $prefs : ' in the portal.');

        $content      = '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8')) . '</p>';
        $portalName   = Mailer::organisationNameFor($siteId);
        $portalUrl    = PortalAddress::absolute('', $siteId);
        $support      = trim((string) (App::settingForSite('portal.support.email', $siteId) ?? ''));
        $supportEmail = filter_var($support, FILTER_VALIDATE_EMAIL) !== false ? $support : '';

        ob_start();
        include PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'email' . DIRECTORY_SEPARATOR . 'base.html.php';
        $html = (string) ob_get_clean();

        return ['subject' => mb_substr($oneLine, 0, 200), 'text' => $text, 'html' => $html !== '' ? $html : $content];
    }

    /**
     * 🗣️ What is known about one announcement's e-mail, for an administrator.
     * '' when it was never asked for. Never says "sent": the portal knows only
     * what it put in the queue.
     *
     * @param array<string,mixed> $row A `tblAnnouncements` row.
     */
    public static function stateWords(mysqli $db, array $row): string
    {
        $jobStopped = ' The portal\'s scheduled mail job has not run in the last 15 minutes, and nothing goes until it does.';

        if (($row['emailedAt'] ?? null) !== null) {
            $count = (int) ($row['emailedCount'] ?? 0);

            $waiting = self::waitingCount($db, (int) $row['announcementID']);
            $stopped = self::stoppedCount($db, (int) $row['announcementID']);

            return 'E-mail put in the queue for ' . $count . ($count === 1 ? ' person' : ' people') . ' on '
                . I18n::formatMomentDateTime((string) $row['emailedAt'])
                . ($stopped > 0 ? ', but ' . $stopped . ($stopped === 1 ? ' of those messages was' : ' of those messages were')
                    . ' stopped before being sent' : '')
                . '. It will not be sent again.'
                . ($waiting > 0 ? ' Still waiting to go: ' . $waiting . '.' : '')
                . ($waiting > 0 && MailQueue::jobIsRunning($db) === false ? $jobStopped : '');
        }
        if ((int) ($row['emailMembers'] ?? 0) !== 1) {
            return '';
        }

        $now = gmdate('Y-m-d H:i:s');
        if (($row['expiresAt'] ?? null) !== null && (string) $row['expiresAt'] <= $now) {
            return 'It expired before it could be e-mailed, so it will not be.';
        }
        if ((int) $row['isPublished'] === 1) {
            if (($row['emailLiveAt'] ?? null) === null) {
                return 'It will not be e-mailed as it stands. To send it, untick the box and save, then tick it and save again.';
            }
            $liveSince = max((string) $row['emailLiveAt'], (string) ($row['publishAt'] ?? ''));
            if ($liveSince <= gmdate('Y-m-d H:i:s', time() - self::WINDOW_DAYS * 86400)) {
                return 'It was not e-mailed: more than ' . self::WINDOW_DAYS . ' days have passed since it went live with the box ticked.';
            }
        }
        if (AppRegistry::isEnabledForSite('announcements', (int) $row['siteID']) === false) {
            return 'It will not be e-mailed while Announcements is switched off.';
        }
        if (Mailer::canSend() === false) {
            return 'To be e-mailed when it goes live, but e-mail is not set up, so nothing can go.';
        }

        return 'It will be e-mailed when it goes live.' . (MailQueue::jobIsRunning($db) === false ? $jobStopped : '');
    }

    /**
     * The three facts the API returns for one announcement.
     *
     * @return array{emailMembers:bool, emailedAt:?string, emailedCount:?int}
     */
    public static function facts(mysqli $db, int $announcementId, int $siteId): array
    {
        $stmt = $db->prepare('SELECT `emailMembers`, `emailedAt`, `emailedCount` FROM `tblAnnouncements` WHERE `announcementID` = ? AND `siteID` = ?');
        $stmt->bind_param('ii', $announcementId, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return [
            'emailMembers' => (int) ($row['emailMembers'] ?? 0) === 1,
            'emailedAt'    => ($row['emailedAt'] ?? null) === null ? null : (string) $row['emailedAt'],
            'emailedCount' => ($row['emailedCount'] ?? null) === null ? null : (int) $row['emailedCount'],
        ];
    }
}
