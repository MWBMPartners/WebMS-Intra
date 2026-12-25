<?php
// Path: _core/GovUkDocuments.php
/**
 * -----------------------------------------------------------------------------
 * A GOV.UK page in Documents: the ONE place that adds one and checks one 🇬🇧
 * -----------------------------------------------------------------------------
 * (D-291, D-292; plan package U3.) An administrator searches GOV.UK for a page
 * (the Gift Aid, DBS or safeguarding guidance, say), chooses one, and it is
 * stored as an ordinary LINK document whose service is `govuk`. This class does
 * the two things that touch GOV.UK for it, and nothing else may:
 *
 *   add()      ask GOV.UK about the chosen page and store the link.
 *   recheck()  ask again, and keep what GOV.UK now says.
 *
 * NO SECOND WAY OF ASKING. Both go through `UkGovServices::govUkContent()`,
 * which applies the organisation's on/off rule, the installation's "withheld"
 * and the fixed address, and through the library's `GovUkPath` test. This class
 * never opens a connection and never writes a GOV.UK host name of its own: the
 * stored address is built by `DocumentLinks::govUkAddress()`.
 *
 * WHAT IS STORED, AND WHERE IT COMES FROM. The title and description come from
 * GOV.UK's own answer about that path, NEVER from the form that was posted, so
 * a hand-made post cannot put words in GOV.UK's mouth. They are plain text
 * (the library reads no HTML) and are escaped wherever they are shown.
 * `sourceChangedAtUtc` is when GOV.UK says the page last changed (a real
 * moment, so it is converted to UTC; it is NOT a clock reading), `sourceCheckedAtUtc`
 * is when we last asked, and `sourceState` is `live`, `changed`, `withdrawn`,
 * `moved` or `gone` as of the LAST check.
 *
 * NOTHING CHECKS BY ITSELF. A check happens only when an administrator presses
 * the button (the page says so). A check that FAILS (GOV.UK unreachable, slow,
 * or an answer we cannot read) changes nothing and keeps the old facts. "No
 * longer there" is the one failure that IS an answer, and is recorded as `gone`.
 *
 * WHAT THIS CANNOT DO. It cannot tell whether a real GOV.UK answer looks like
 * the hand-made ones the tests use (Gate 0 in the plan has not been done), and
 * a page GOV.UK has not made available through its content service answers "no
 * longer there" although it exists; the words say "GOV.UK did not have this page
 * when we asked", never that it was removed.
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

require_once __DIR__ . DIRECTORY_SEPARATOR . 'ukgov' . DIRECTORY_SEPARATOR . 'autoload.php';

use MWBM\Connections\Outcome;
use MWBM\UkServices\GovUkPath;

final class GovUkDocuments
{
    public const STATE_LIVE      = 'live';
    public const STATE_CHANGED   = 'changed';
    public const STATE_WITHDRAWN = 'withdrawn';
    public const STATE_MOVED     = 'moved';
    public const STATE_GONE      = 'gone';

    /** The two services both screens need, in the order they are explained. */
    public const SERVICES = ['govUkSearch', 'govUkContent'];

    /**
     * Why this organisation cannot use the screens now, in a sentence, or null when it can.
     * Asks the ONE rule (`UkGovServices::whyNotAllowed()`) for each of the two services.
     */
    public static function whyUnavailable(\mysqli $db, int $siteId, bool $needSearch): ?string
    {
        $services = $needSearch === true ? self::SERVICES : ['govUkContent'];
        $names    = ['govUkSearch' => 'The GOV.UK search', 'govUkContent' => 'Asking GOV.UK about a page'];
        foreach ($services as $service) {
            $why = UkGovServices::whyNotAllowed($db, $siteId, $service);
            if ($why === null) {
                continue;
            }

            return match ($why) {
                ConnectionSwitch::WHY_WITHHELD   => $names[$service] . ' has been withheld by whoever runs this installation, so it cannot be used here.',
                ConnectionSwitch::WHY_UNREADABLE => 'The settings for ' . strtolower($names[$service]) . ' could not be read, so it is treated as off.',
                default                          => $names[$service] . ' is switched off for this organisation. An administrator can switch it on at Admin, Integrations, UK government services.',
            };
        }

        return null;
    }

    /** A GOV.UK date text turned into a UTC moment for the database, or null when it cannot be read. */
    public static function utcFrom(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return null;
        }
        try {
            $moment = new \DateTimeImmutable($text);
        } catch (\Throwable) {
            return null;
        }
        $utc = $moment->setTimezone(new \DateTimeZone('UTC'));
        $year = (int) $utc->format('Y');

        return $year >= 1000 && $year <= 9999 ? $utc->format('Y-m-d H:i:s') : null;
    }

    /**
     * The state to store after a check that got a real answer.
     *
     * @param string|null $oldChanged the date stored before (UTC text) or null
     * @param string|null $newChanged GOV.UK's date now (UTC text) or null
     * @param string      $libState   the library's word: live, withdrawn or moved
     */
    public static function stateAfter(?string $oldChanged, ?string $newChanged, string $libState): string
    {
        if ($libState === 'withdrawn') {
            return self::STATE_WITHDRAWN;
        }
        if ($libState === 'moved') {
            return self::STATE_MOVED;
        }

        return $oldChanged !== null && $newChanged !== null && $oldChanged !== $newChanged ? self::STATE_CHANGED : self::STATE_LIVE;
    }

    /** Words for a stored state, for an administrator. */
    public static function stateWords(?string $state): string
    {
        return match ($state) {
            self::STATE_LIVE      => 'Unchanged since we last looked',
            self::STATE_CHANGED   => 'GOV.UK has changed this page',
            self::STATE_WITHDRAWN => 'Withdrawn by GOV.UK',
            self::STATE_MOVED     => 'GOV.UK says this page has moved',
            self::STATE_GONE      => 'No longer there',
            default               => 'Not checked yet',
        };
    }

    /** A sentence for a failed ask, from the library's fixed words. Never holds an address or an answer. */
    private static function failureSentence(Outcome $outcome): string
    {
        return $outcome->sentence();
    }

    /**
     * Add a GOV.UK page as a document.
     *
     * @return array{ok:bool, sentence:string}
     */
    public static function add(\mysqli $db, int $siteId, int $userId, string $path, ?int $categoryId): array
    {
        if (GovUkPath::isSafe($path) !== true) {
            return ['ok' => false, 'sentence' => 'That is not a page on GOV.UK we can add.'];
        }
        $why = self::whyUnavailable($db, $siteId, false);
        if ($why !== null) {
            return ['ok' => false, 'sentence' => $why];
        }
        $address = DocumentLinks::govUkAddress($path);
        if (self::existing($db, $siteId, $address) !== null) {
            return ['ok' => false, 'sentence' => 'That page is already in the library.'];
        }
        if ($categoryId !== null && self::categoryIsOurs($db, $siteId, $categoryId) !== true) {
            $categoryId = null;
        }
        $outcome = UkGovServices::govUkContent($db, $siteId, $path);
        if ($outcome === null) {
            return ['ok' => false, 'sentence' => 'Asking GOV.UK is not available now. Nothing was added.'];
        }
        if ($outcome->ok !== true) {
            return ['ok' => false, 'sentence' => $outcome->word === Outcome::NOT_FOUND
                ? 'GOV.UK did not have that page when we asked, so nothing was added.'
                : self::failureSentence($outcome) . ' Nothing was added.'];
        }
        $data = (array) $outcome->data;
        if (($data['state'] ?? '') !== 'live') {
            return ['ok' => false, 'sentence' => ($data['state'] ?? '') === 'withdrawn'
                ? 'GOV.UK has withdrawn that page, so it was not added.'
                : 'GOV.UK says that page has moved, so it was not added. Search again for its new place.'];
        }
        if (($data['state'] ?? '') === 'moved') {
            return ['ok' => false, 'sentence' => 'GOV.UK says that page has moved, so nothing was added. Search again for its new address.'];
        }
        $title = mb_substr((string) ($data['title'] ?? ''), 0, 255);
        if ($title === '') {
            return ['ok' => false, 'sentence' => 'GOV.UK gave no title for that page, so nothing was added.'];
        }
        $description = (string) ($data['description'] ?? '');
        $changed     = self::utcFrom((string) ($data['updatedAt'] ?? ''));
        $checked     = gmdate('Y-m-d H:i:s');
        $state       = self::STATE_LIVE;
        $stmt = $db->prepare(
            'INSERT INTO `tblDocuments` (`siteID`, `categoryID`, `kind`, `linkUrl`, `linkService`, `sourceChangedAtUtc`, `sourceCheckedAtUtc`, `sourceState`, '
            . '`title`, `description`, `fileName`, `filePath`, `fileSize`, `mimeType`, `uploadedByID`) '
            . "VALUES (?, ?, 'link', ?, 'govuk', ?, ?, ?, ?, ?, '', '', 0, NULL, ?)"
        );
        if ($stmt === false) {
            return ['ok' => false, 'sentence' => 'The page could not be saved. Nothing was added.'];
        }
        $stmt->bind_param('iissssssi', $siteId, $categoryId, $address, $changed, $checked, $state, $title, $description, $userId);
        $saved = $stmt->execute();
        $stmt->close();

        return $saved === true
            ? ['ok' => true, 'sentence' => 'The GOV.UK page was added to the library.']
            : ['ok' => false, 'sentence' => 'The page could not be saved. Nothing was added.'];
    }

    /**
     * Ask GOV.UK again about one stored GOV.UK page and keep the answer.
     *
     * @return array{ok:bool, sentence:string, state:string}  `state` is a STATE_ word, or '' when nothing was learned
     */
    public static function recheck(\mysqli $db, int $siteId, int $documentId): array
    {
        $stmt = $db->prepare(
            "SELECT `linkUrl`, `sourceChangedAtUtc` FROM `tblDocuments` WHERE `documentID` = ? AND `siteID` = ? AND `isDeleted` = 0 AND `kind` = 'link' AND `linkService` = 'govuk' LIMIT 1"
        );
        if ($stmt === false) {
            return ['ok' => false, 'sentence' => 'The check could not be run.', 'state' => ''];
        }
        $stmt->bind_param('ii', $documentId, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $path = $row === null ? null : DocumentLinks::govUkPathOf((string) $row['linkUrl']);
        if ($row !== null && $path === null && str_contains((string) $row['linkUrl'], '?') === true) {
            return ['ok' => false, 'sentence' => 'This address has a query part (after the ?), so it cannot be checked. Add the page again without it.', 'state' => ''];
        }
        if ($row === null || $path === null) {
            return ['ok' => false, 'sentence' => 'That is not a GOV.UK page in this library, so nothing was checked.', 'state' => ''];
        }
        $why = self::whyUnavailable($db, $siteId, false);
        if ($why !== null) {
            return ['ok' => false, 'sentence' => $why . ' Nothing was checked.', 'state' => ''];
        }
        // 🔢 A day's allowance of checks for this organisation, taken BEFORE asking (D-291). Not counted
        //    for a check refused above, because nothing was asked. A failed ask still uses one.
        if (UkGovServices::takeGovUkRecheck($db, $siteId) !== true) {
            return ['ok' => false, 'sentence' => 'This organisation has made its ' . UkGovServices::GOVUK_RECHECKS_PER_DAY . ' GOV.UK page checks for today (or the count could not be read), so nothing was checked. Try again tomorrow.', 'state' => ''];
        }
        $outcome = UkGovServices::govUkContent($db, $siteId, $path);
        if ($outcome === null) {
            return ['ok' => false, 'sentence' => 'Asking GOV.UK is not available now. Nothing was checked.', 'state' => ''];
        }
        $oldChanged = $row['sourceChangedAtUtc'] === null ? null : (string) $row['sourceChangedAtUtc'];
        $checked    = gmdate('Y-m-d H:i:s');
        if ($outcome->ok !== true) {
            if ($outcome->word !== Outcome::NOT_FOUND) {
                // A failed ask is not an answer: keep the old facts exactly as they were.
                return ['ok' => false, 'sentence' => self::failureSentence($outcome) . ' The old details were kept.', 'state' => ''];
            }
            $state   = self::STATE_GONE;
            $changed = $oldChanged;
        } else {
            $data    = (array) $outcome->data;
            $changed = self::utcFrom((string) ($data['updatedAt'] ?? '')) ?? $oldChanged;
            $state   = self::stateAfter($oldChanged, $changed, (string) ($data['state'] ?? 'live'));
        }
        $address = DocumentLinks::govUkAddress($path);
        // Only the row we read, only while it still has the address we asked about.
        $upd = $db->prepare(
            "UPDATE `tblDocuments` SET `sourceChangedAtUtc` = ?, `sourceCheckedAtUtc` = ?, `sourceState` = ? WHERE `documentID` = ? AND `siteID` = ? AND `isDeleted` = 0 AND `linkService` = 'govuk' AND `linkUrl` = ?"
        );
        if ($upd === false) {
            return ['ok' => false, 'sentence' => 'The answer could not be saved. The old details were kept.', 'state' => ''];
        }
        $upd->bind_param('sssiis', $changed, $checked, $state, $documentId, $siteId, $address);
        $done = $upd->execute();
        $upd->close();
        if ($done !== true) {
            return ['ok' => false, 'sentence' => 'The answer could not be saved. The old details were kept.', 'state' => ''];
        }

        return ['ok' => true, 'sentence' => 'Checked. ' . self::stateWords($state) . '.', 'state' => $state];
    }

    /** The id of a live document with this stored address in this organisation, or null. */
    private static function existing(\mysqli $db, int $siteId, string $address): ?int
    {
        $stmt = $db->prepare("SELECT `documentID` FROM `tblDocuments` WHERE `siteID` = ? AND `kind` = 'link' AND `linkUrl` = ? AND `isDeleted` = 0 LIMIT 1");
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('is', $siteId, $address);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row === null ? null : (int) $row['documentID'];
    }

    private static function categoryIsOurs(\mysqli $db, int $siteId, int $categoryId): bool
    {
        $stmt = $db->prepare('SELECT `categoryID` FROM `tblDocCategories` WHERE `categoryID` = ? AND `siteID` = ? LIMIT 1');
        if ($stmt === false) {
            return false;
        }
        $stmt->bind_param('ii', $categoryId, $siteId);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_assoc() !== null;
        $stmt->close();

        return $found;
    }
}
