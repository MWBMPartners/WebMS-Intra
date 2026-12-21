<?php
// Path: _core/NoticeFiles.php
/**
 * -----------------------------------------------------------------------------
 * A notice as a calendar file and as a one-page PDF 📅📄 (#1257, batch B1; D-280)
 * -----------------------------------------------------------------------------
 * THE ONE PLACE a notice is turned into a `.ics` calendar file or a PDF. Both the public
 * door (a notice that is on the public website) and the two members' addresses
 * (`noticeboard/ics`, `noticeboard/pdf`) ask these methods, so the two cannot say different
 * things, and neither reaches for the schedule maths on its own.
 *
 * WHO MAY HAVE ONE (D-280). Public notices offer them on their public page; a members-only
 * notice only to a signed-in member who may see it. `memberNotice()` is the members' rule:
 * the notice's own board must be open to the person, and the notice must be live by the ONE
 * live rule (`NoticeboardSchedule::liveRows()`), so an ended notice, a draft, a notice outside
 * its show days, a filler notice while its board has live ones, and a notice built from an
 * event the person may not see are all refused. The public door asks its own reader
 * (`PublicDoor::posters()`) instead. Every refusal is the caller's single "not found".
 *
 * THE CALENDAR FILE says the organisation's time zone (`Ical::emit()` writes the zone's
 * rules in the file), gives the real end time, and carries the real repeat as an RRULE with
 * EXDATE lines for skipped days (`NoticeboardSchedule::icsFor()`).
 *
 * THE PDF is one plain A4 page (title, when, where, the details, the picture when there is
 * one and it can be drawn, and the page's QR code and address), made by `Pdf::renderBytes()`
 * and sent straight to the browser, never stored, so nothing is left behind for an erasure
 * or the part-file sweep to know about. dompdf cannot fetch an address (`isRemoteEnabled`
 * is off, on purpose), so a picture is read from the portal's own upload folder and written
 * into the page; one that is not the organisation's own upload, is pending, is not a JPEG
 * or PNG, or is large is simply left out.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1257
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class NoticeFiles
{
    /** The largest picture that goes into a PDF (bytes): bigger ones are left out rather than slow the page. */
    private const MAX_PICTURE_BYTES = 3_000_000;

    /** The columns a notice file reads: the board's own, which already include the picture description and the details. */
    public static function columns(\mysqli $db): string
    {
        return NoticeboardPosters::columnsFor($db);
    }

    /**
     * The notice a signed-in person may have a file of, or null for every way of not being one. One reader of
     * the notice and the live rule, then the board and event rules the board's own list applies.
     *
     * @return array<string,mixed>|null The row, with `_when` (the schedule's words) as `liveRows()` leaves it.
     */
    public static function memberNotice(\mysqli $db, int $userId, int $siteId, int $posterId): ?array
    {
        if ($userId <= 0 || $posterId <= 0 || NoticeboardBoards::ready($db) === false) {
            return null;
        }
        $stmt = $db->prepare('SELECT `boardID` FROM `tblNoticeboardPosters` WHERE `posterID` = ? AND `siteID` = ? AND `isDeleted` = 0 LIMIT 1');
        $stmt->bind_param('ii', $posterId, $siteId);
        $stmt->execute();
        $own = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($own === null) {
            return null;
        }
        $board = NoticeboardBoards::boardOfNotice($db, $siteId, $own['boardID']);
        if ($board === null || NoticeboardBoards::maySee($db, $userId, $siteId, $board) === false) {
            return null;
        }
        // Every notice of that board: whether a filler notice shows depends on the others.
        $bw   = NoticeboardBoards::boardWhere('', $board);
        $stmt = $db->prepare(
            'SELECT ' . self::columns($db) . ' FROM `tblNoticeboardPosters` WHERE `siteID` = ? AND `isDeleted` = 0'
            . (NoticeboardSuggestions::ready($db) === true ? ' AND `suggestState` IS NULL' : '') . $bw['sql'] . ' ORDER BY `sortOrder` ASC, `posterID` ASC LIMIT 2000'
        );
        $stmt->bind_param('i' . $bw['types'], $siteId, ...$bw['params']);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        $rows = NoticeboardEvents::visibleTo($db, $userId, $siteId, $rows);
        NoticeboardSchedule::useSiteTimeFormat($siteId);
        $rows = NoticeboardSchedule::liveRows($rows, Site::timezone($siteId), NoticeboardSchedule::VIEW_READER, ', ', null, NoticeboardBoards::defaultBoardId($db, $siteId));
        foreach ($rows as $row) {
            if ((int) $row['posterID'] === $posterId) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Where a notice can be opened, as a whole address, for the file's link and the PDF's QR code: its public page when it is on
     * the public website today, else the members' page (`noticeboard?notice=pN`). '' when no address can be built.
     */
    public static function addressOf(\mysqli $db, int $siteId, array $row): string
    {
        $pid = (int) $row['posterID'];
        if (isset(NoticeboardSchedule::publicTodayIds($db, $siteId)[$pid]) === true) {
            $public = PublicWebsiteSetup::testCopyDoorRule($db, $siteId) === PublicWebsiteSetup::DOOR_TEST_TESTERS
                ? PublicDoor::nameAddressFor($db, $siteId, PublicDoor::NOTICE_PREFIX . $pid)
                : PublicDoor::addressFor($db, $siteId, PublicDoor::NOTICE_PREFIX . $pid);
            if ($public !== '') {
                return $public;
            }
        }
        $boardId = ($row['boardID'] ?? '') === '' || $row['boardID'] === null ? null : (int) $row['boardID'];

        return PortalAddress::forPage(NoticeboardBoards::noticeRoute($boardId, NoticeboardBoards::defaultBoardId($db, $siteId), $pid), $siteId);
    }

    /**
     * The calendar file, or null when the notice has no coming date (ended, or one that cannot be worked out).
     *
     * @param array<string,mixed> $row A live notice row (`columns()`).
     */
    public static function ics(array $row, int $siteId, string $zone, string $orgName, string $address): ?string
    {
        $when = NoticeboardSchedule::icsFor($row, $zone);
        if ($when === null) {
            return null;
        }
        $parts = [];
        $details = trim((string) ($row['details'] ?? ''));
        if ($details !== '') {
            $parts[] = $details;
        }
        $link = trim((string) ($row['link'] ?? ''));
        if ($link !== '') {
            $parts[] = $link;
        }
        $event = [
            'uid'         => 'webms-notice-' . $siteId . '-' . (int) $row['posterID'],
            'summary'     => (string) $row['title'],
            'description' => implode("\n\n", $parts),
            'location'    => trim((string) ($row['location'] ?? '')),
            'startsAt'    => $when['startsAt'],
            'endsAt'      => $when['endsAt'],
            'allDay'      => $when['allDay'],
            'timezone'    => $when['timezone'],
            'exdates'     => $when['exdates'],
        ];
        if ($when['rrule'] !== null) {
            $event['rrule'] = $when['rrule'];
        }
        if ($address !== '') {
            $event['url'] = $address;
        }

        return Ical::emit($orgName !== '' ? $orgName : 'Noticeboard', [$event], $zone);
    }

    /**
     * A picture for the PDF as a `data:` address, or '' (the page then has no picture). Only a JPEG or PNG that is THIS
     * organisation's own upload, not still waiting for a manager's approval, is read.
     */
    public static function pictureFor(\mysqli $db, int $siteId, array $row): string
    {
        if ((string) ($row['mediaType'] ?? '') !== 'image') {
            return '';
        }
        $stored = NoticeboardMedia::extractStoredName((string) ($row['mediaUrl'] ?? ''));
        if ($stored === null || PublicDoor::isMediaName($stored) === false) {
            return '';
        }
        $stmt = $db->prepare('SELECT `mimeType` FROM `tblNoticeboardUploads` WHERE `siteID` = ? AND `storedName` = ?'
            . (NoticeboardSuggestions::ready($db) === true ? ' AND `isPending` = 0' : '') . ' LIMIT 1');
        $stmt->bind_param('is', $siteId, $stored);
        $stmt->execute();
        $up = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($up === null || in_array((string) $up['mimeType'], ['image/jpeg', 'image/png'], true) === false) {
            return '';
        }
        $path = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'noticeboard' . DIRECTORY_SEPARATOR . basename($stored);
        if (is_file($path) === false || is_readable($path) === false || (int) filesize($path) > self::MAX_PICTURE_BYTES) {
            return '';
        }
        $bytes = file_get_contents($path);

        return $bytes === false ? '' : 'data:' . $up['mimeType'] . ';base64,' . base64_encode($bytes);
    }

    /** The one page's HTML. Every value is escaped; there is no script, no outside address and no style from a field. */
    public static function pdfHtml(array $row, string $zone, string $orgName, string $address, string $pictureDataUri): string
    {
        $esc  = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $when = NoticeboardSchedule::whenLabel($row, $zone, ', ');
        $out  = '<!doctype html><html><head><meta charset="utf-8"><title>' . $esc($row['title']) . '</title><style>'
            . '@page{margin:18mm}body{font-family:"DejaVu Sans",sans-serif;color:#1b1f24;font-size:13pt;line-height:1.4}'
            . 'h1{font-size:26pt;margin:0 0 6mm}.kicker{font-size:10pt;letter-spacing:.08em;text-transform:uppercase;color:#3b45b5;margin:0 0 3mm}'
            . '.when,.where{font-size:15pt;margin:0 0 3mm}.details{white-space:pre-wrap;margin:6mm 0}'
            . '.pic{max-width:100%;max-height:110mm;margin:0 0 6mm}.foot{margin-top:10mm;font-size:10pt;color:#57606a}'
            . '.qr{width:34mm;height:34mm}</style></head><body>';
        if ($pictureDataUri !== '') {
            $out .= '<img class="pic" src="' . $esc($pictureDataUri) . '" alt="">';
        }
        if (trim((string) ($row['kicker'] ?? '')) !== '') {
            $out .= '<p class="kicker">' . $esc($row['kicker']) . '</p>';
        }
        $out .= '<h1>' . $esc($row['title']) . '</h1>';
        if ($when !== '') {
            $out .= '<p class="when">' . $esc($when) . '</p>';
        }
        if (trim((string) ($row['location'] ?? '')) !== '') {
            $out .= '<p class="where">' . $esc($row['location']) . '</p>';
        }
        if (trim((string) ($row['details'] ?? '')) !== '') {
            $out .= '<div class="details">' . $esc($row['details']) . '</div>';
        }
        if ($address !== '') {
            $out .= '<div class="foot"><img class="qr" src="' . $esc(Qr::dataUri($address)) . '" alt=""><br>' . $esc($address) . '</div>';
        }
        if ($orgName !== '') {
            $out .= '<p class="foot">' . $esc($orgName) . '</p>';
        }

        return $out . '</body></html>';
    }

    /** Whether a notice PDF can be made here at all (dompdf is uploaded). The ONE test every page asks before it OFFERS the link. */
    public static function pdfAvailable(): bool
    {
        return Pdf::isInstalled();
    }

    /** The PDF's bytes, or false (dompdf missing or it produced nothing; a fault inside dompdf is also false). */
    public static function pdf(\mysqli $db, int $siteId, array $row, string $zone, string $orgName, string $address): string|false
    {
        try {
            return Pdf::renderBytes(self::pdfHtml($row, $zone, $orgName, $address, self::pictureFor($db, $siteId, $row)));
        } catch (\Throwable $e) {
            error_log('[WebMS-Intra] NoticeFiles: a notice PDF could not be made: ' . get_class($e));

            return false;
        }
    }

    /** A file name made of the title: letters, digits and dashes only, never empty. */
    public static function fileName(string $title, string $ext): string
    {
        $base = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $title) ?: $title)), '-');

        return ($base === '' ? 'notice' : substr($base, 0, 60)) . '.' . $ext;
    }
}
