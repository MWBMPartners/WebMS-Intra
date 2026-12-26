<?php
// Path: tools/holiday-display-selftest.php
/**
 * -----------------------------------------------------------------------------
 * How a public holiday shows on the calendar, and that it takes no answers 🎌 (D-288, package P4)
 * -----------------------------------------------------------------------------
 * A public holiday is an ordinary copied-in event whose calendar is a holiday
 * source (`tblExternalFeeds.holidaySource`). This test DRIVES the real pages, over
 * real HTTP, on a fresh database, to prove that for such an event:
 *
 *   A  the event page shows a "Public holiday" badge and a note saying where the
 *      date came from (official or a general list), and NO answer box; an ordinary
 *      copied-in event, a hand-made event, and a hand-made event that merely
 *      happens to be called "Christmas Day" are all unchanged and keep their box.
 *      A visitor who may see only the title, date and time is not shown the source.
 *   B  a posted RSVP (going, and also "clear my answer") is refused with a plain
 *      sentence and writes nothing, while the same post to an ordinary event works.
 *   C  an invitation link to a holiday answers nothing and records nothing; to an
 *      ordinary event it still works.
 *   D  the year view lists the holiday (`views/year.php` needed no change).
 *   E  with the holiday column missing (before the upgrade, or after an old
 *      restore) every answer is "not a holiday" and nothing throws.
 *   F  PLANTS: each fault is put into the SCRATCH copy, the named checks must go
 *      red and the others must not, and the file is put back byte for byte.
 *
 * WHAT IT CANNOT PROVE. It does not run the import job or the administrator page
 * for holidays (another test's work), so its holiday calendar and events are
 * inserted directly, in the shape the importer writes. It cannot show how the
 * page looks. Apache is imitated, not run.
 *
 * NEEDS the holiday column on `tblExternalFeeds` (added by the holidays upgrade).
 * Without it this test REFUSES, loudly, and never passes: a pass would prove
 * nothing about a feature that is not there.
 *
 * Usage:  SELFTEST_DB_NAME=selftest_… SELFTEST_DB_PORT=… SELFTEST_DB_PASS=… \
 *             php tools/holiday-display-selftest.php
 *         (SELFTEST_WEB_PORT default 9421; the database must hold full_schema.sql.)
 * Exit:   0 only when every check ran and passed.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

require __DIR__ . '/holiday-harness.php';

const HD_FROM = 942001;
const HD_TO   = 942099;
const HD_NAME = 'Selftest HD';

function hdRemoveWorld(): void
{
    q("DELETE FROM `tblNewsletter` WHERE `title` LIKE 'Selftest HD %'");
    q("DELETE FROM `tblEvents` WHERE `eventName` LIKE 'Selftest HD %'");
    q("DELETE FROM `tblExternalFeeds` WHERE `name` LIKE 'Selftest HD %'");
    hh_removePeople(HD_FROM, HD_TO);
}

hh_boot(['tag' => 'hdisp', 'port' => 9421, 'removeWorld' => 'hdRemoveWorld', 'settings' => ['multisite.enabled' => 'false', 'portal.maintenance.active' => '0']]);

echo "How a public holiday shows on the calendar — self-test (D-288, package P4)\n";

if (q("SHOW COLUMNS FROM `tblExternalFeeds` LIKE 'holidaySource'") === []) {
    refuse('the holiday column tblExternalFeeds.holidaySource is not in this database (the holidays upgrade has not been applied); this test proves nothing without it');
}

// =============================================================================
// 🏗️ The world
// =============================================================================
$memberName = hh_person('hdisp', 'member', 942001, 1, false, false);
$adminName  = hh_person('hdisp', 'admin', 942002, 1, true, false);
hh_start();

$year = (int) gmdate('Y', time() + 60 * 86400);
$day  = gmdate('Y-m-d', time() + 60 * 86400);

/** One feed. holidaySource null makes an ordinary calendar. */
function hdFeed(string $suffix, ?string $holidaySource): int
{
    q(
        'INSERT INTO `tblExternalFeeds` (`siteID`, `name`, `url`, `audienceLevel`, `holidaySource`, `holidayCountry`, `isActive`) VALUES (1, ?, ?, \'members\', ?, ?, 1)',
        'ssss',
        [HD_NAME . ' ' . $suffix, 'https://example.invalid/' . strtolower($suffix) . '.json', $holidaySource, $holidaySource === null ? null : 'GB']
    );

    return (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
}

/** One event. $feed null makes a hand-made one. $level/$detail are the copied-in visibility words. */
function hdEvent(string $title, ?int $feed, string $day, string $level = 'members', string $detail = 'full'): int
{
    $slug = 'selftest-hd-' . bin2hex(random_bytes(4));
    q(
        'INSERT INTO `tblEvents` (`siteID`, `eventName`, `eventSlug`, `startDateTime`, `endDateTime`, `timezone`, `isAllDay`, `status`, `isPublic`, '
        . '`externalFeedID`, `externalUid`, `importLevel`, `importDetail`, `importApiOptOut`, `importSource`, `externalPrivate`) '
        . 'VALUES (1, ?, ?, ?, ?, \'UTC\', 1, \'published\', 0, ?, ?, ?, ?, 0, ?, 0)',
        'ssssissss',
        [HD_NAME . ' ' . $title, $slug, $day . ' 00:00:00', $day . ' 23:59:59', $feed, $feed === null ? null : 'selftest-' . $slug . '@hd.invalid', $level, $detail, $feed === null ? null : 'calendar']
    );

    return (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
}

function hdSlug(int $eventId): string
{
    return (string) q('SELECT `eventSlug` FROM `tblEvents` WHERE `eventID` = ?', 'i', [$eventId])[0]['eventSlug'];
}

$feedHoliday  = hdFeed('Holidays', 'uk-official');
$feedOrdinary = hdFeed('Ordinary', null);
$evHoliday    = hdEvent('Bank holiday', $feedHoliday, $day);
$evHolidayPub = hdEvent('Public basic holiday', $feedHoliday, $day, 'public', 'basic');
$evOrdinary   = hdEvent('Copied event', $feedOrdinary, $day);
$evHandMade   = hdEvent('Hand made', null, $day);
$evXmas       = hdEvent('Christmas Day', null, $day);
// Hand-made events need their level words ignored; make them visible to members.
q('UPDATE `tblEvents` SET `isPublic` = 1 WHERE `eventID` IN (?, ?)', 'ii', [$evHandMade, $evXmas]);

/** An invitation to an event; returns its token. */
function hdInvite(int $eventId, string $label): string
{
    $token = bin2hex(random_bytes(32));
    q('INSERT INTO `tblEventRSVPInvites` (`eventID`, `email`, `displayName`, `token`, `expiresAt`) VALUES (?, ?, ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 DAY))', 'isss', [$eventId, $label . '@hd.invalid', 'Pat', $token]);

    return $token;
}

/** Put the changeable state back to how it starts, so every run of the checks starts level. */
function hdReset(): void
{
    global $evHoliday, $evOrdinary, $evHandMade, $evXmas, $feedHoliday;
    q('DELETE FROM `tblEventRSVPs` WHERE `eventID` IN (?, ?, ?, ?)', 'iiii', [$evHoliday, $evOrdinary, $evHandMade, $evXmas]);
    q('UPDATE `tblEventRSVPInvites` SET `response` = NULL, `usedAt` = NULL');
    q('UPDATE `tblExternalFeeds` SET `holidaySource` = \'uk-official\' WHERE `feedID` = ?', 'i', [$feedHoliday]);
}

$invHoliday  = hdInvite($evHoliday, 'holiday');
$invOrdinary = hdInvite($evOrdinary, 'ordinary');

$adminIn = hh_signIn($adminName);
ok('S02 the made-up administrator signs in through the real sign-in page', $adminIn['in'] === true, said($adminIn['answer']));
$member = hh_signIn($memberName);
ok('S01 the made-up member signs in through the real sign-in page', $member['in'] === true, said($member['answer']));
if ($member['in'] !== true) {
    hh_finish();
}

/** Every check, as label => passed, so the plants can ask which went red. @return array<string,array{0:bool,1:string}> */
function hdChecks(): array
{
    global $member, $evHoliday, $evHolidayPub, $evOrdinary, $evHandMade, $evXmas, $feedHoliday, $invHoliday, $invOrdinary, $year, $day;
    hdReset();
    $r  = [];
    $on = static function (string $label, bool $passed, string $detail = '') use (&$r): void {
        $r[$label] = [$passed, $detail];
    };
    $page = static fn (int $id): array => req($member['jar'], 'GET', '/calendar/event?slug=' . rawurlencode(hdSlug($id)));

    // ---- A. the event page ----
    $h = $page($evHoliday);
    $on('A01 a holiday page answers 200', $h['status'] === 200, said($h));
    $on('A02 a holiday shows the "Public holiday" badge', str_contains($h['body'], 'data-public-holiday') === true);
    $on('A03 a holiday says it takes no answers', str_contains($h['body'], 'This is a public holiday, so it does not take answers.') === true);
    $on('A04 a holiday has NO answer box and no RSVP form', str_contains($h['body'], 'data-rsvp-form') === false && str_contains($h['body'], 'calendar/rsvp') === false);
    $on('A05 a holiday from the official list says the date comes from an official source, naming the calendar', str_contains($h['body'], 'The date comes from an official source.') === true && str_contains($h['body'], HD_NAME . ' Holidays') === true);
    $o = $page($evOrdinary);
    $on('A06 an ordinary copied-in event keeps its answer box and has no holiday badge', str_contains($o['body'], 'data-rsvp-form') === true && str_contains($o['body'], 'data-public-holiday') === false, said($o));
    $m = $page($evHandMade);
    $on('A07 a hand-made event keeps its answer box and has no holiday badge', str_contains($m['body'], 'data-rsvp-form') === true && str_contains($m['body'], 'data-public-holiday') === false, said($m));
    $x = $page($evXmas);
    $on('A08 a hand-made event CALLED "Christmas Day" is still an ordinary event with its answer box (the title decides nothing)', str_contains($x['body'], 'data-rsvp-form') === true && str_contains($x['body'], 'data-public-holiday') === false, said($x));
    q('UPDATE `tblExternalFeeds` SET `holidaySource` = \'general-list\' WHERE `feedID` = ?', 'i', [$feedHoliday]);
    $g = $page($evHoliday);
    $on('A09 from a general list the note says so and does not claim an official source', str_contains($g['body'], 'general list of public holidays') === true && str_contains($g['body'], 'The date comes from an official source.') === false && str_contains($g['body'], 'data-rsvp-form') === false);
    q('UPDATE `tblExternalFeeds` SET `holidaySource` = \'uk-official\' WHERE `feedID` = ?', 'i', [$feedHoliday]);
    $v = req('', 'GET', '/calendar/event?slug=' . rawurlencode(hdSlug($evHolidayPub)));
    $on('A10 a visitor who may see only the title, date and time still sees the badge, but not where the date came from or the calendar name', $v['status'] === 200 && str_contains($v['body'], 'data-public-holiday') === true && str_contains($v['body'], 'official source') === false && str_contains($v['body'], HD_NAME . ' Holidays') === false, said($v));

    // ---- B. a posted RSVP ----
    $token = hh_token($o['body']);
    $on('B00 the ordinary event page carried a form token to post with', $token !== '');
    $rsvpRows = static fn (int $id): int => (int) q('SELECT COUNT(*) AS c FROM `tblEventRSVPs` WHERE `eventID` = ?', 'i', [$id])[0]['c'];
    $post = req($member['jar'], 'POST', '/calendar/rsvp', ['csrf_token' => $token, 'eventID' => (string) $evHoliday, 'slug' => hdSlug($evHoliday), 'response' => 'going']);
    $on('B01 posting "going" to a holiday writes nothing', $rsvpRows($evHoliday) === 0, said($post));
    $after = req($member['jar'], 'GET', '/calendar/event?slug=' . rawurlencode(hdSlug($evHoliday)));
    $on('B02 …and the page afterwards says in plain words that a holiday takes no answers', str_contains($after['body'], 'does not take answers') === true, said($after));
    // A row that should not exist (as if left from before it was a holiday) must survive a "clear my answer": the refusal covers every response.
    q('INSERT IGNORE INTO `tblEventRSVPs` (`eventID`, `userID`, `siteID`, `response`, `status`) VALUES (?, 942001, 1, \'going\', \'confirmed\')', 'i', [$evHoliday]);
    $token2 = hh_token($after['body']) !== '' ? hh_token($after['body']) : hh_token(req($member['jar'], 'GET', '/calendar/event?slug=' . rawurlencode(hdSlug($evOrdinary)))['body']);
    req($member['jar'], 'POST', '/calendar/rsvp', ['csrf_token' => $token2, 'eventID' => (string) $evHoliday, 'slug' => hdSlug($evHoliday), 'response' => 'cancel']);
    $on('B03 "clear my answer" for a holiday is refused as well (the row is left exactly as it was)', $rsvpRows($evHoliday) === 1);
    $o2 = req($member['jar'], 'GET', '/calendar/event?slug=' . rawurlencode(hdSlug($evOrdinary)));
    $post2 = req($member['jar'], 'POST', '/calendar/rsvp', ['csrf_token' => hh_token($o2['body']), 'eventID' => (string) $evOrdinary, 'slug' => hdSlug($evOrdinary), 'response' => 'going']);
    $on('B04 the same post to an ordinary copied-in event still records the answer', $rsvpRows($evOrdinary) === 1, said($post2));
    $m2 = req($member['jar'], 'GET', '/calendar/event?slug=' . rawurlencode(hdSlug($evXmas)));
    $post3 = req($member['jar'], 'POST', '/calendar/rsvp', ['csrf_token' => hh_token($m2['body']), 'eventID' => (string) $evXmas, 'slug' => hdSlug($evXmas), 'response' => 'going']);
    $on('B05 …and to the hand-made "Christmas Day"', $rsvpRows($evXmas) === 1, said($post3));

    // ---- C. invitation links ----
    $ih = req($member['jar'], 'GET', '/calendar/rsvp-by-link?t=' . $invHoliday);
    $on('C01 the invitation page for a holiday offers no answer buttons and says it takes none', str_contains($ih['body'], 'does not take answers') === true && str_contains($ih['body'], 'name="response"') === false, said($ih));
    $ihp = req($member['jar'], 'POST', '/calendar/rsvp-by-link', ['t' => $invHoliday, 'response' => 'going']);
    $row = q('SELECT `response`, `usedAt` FROM `tblEventRSVPInvites` WHERE `token` = ?', 's', [$invHoliday])[0];
    $on('C02 answering that invitation is refused (409) and records nothing', $ihp['status'] === 409 && $row['response'] === null && $row['usedAt'] === null, said($ihp));
    $iop = req($member['jar'], 'POST', '/calendar/rsvp-by-link', ['t' => $invOrdinary, 'response' => 'going']);
    $row2 = q('SELECT `response` FROM `tblEventRSVPInvites` WHERE `token` = ?', 's', [$invOrdinary])[0];
    $on('C03 an invitation to an ordinary event still records the answer', $row2['response'] === 'going', said($iop));

    // ---- D. the year view ----
    $y = req($member['jar'], 'GET', '/calendar?view=year&date=' . $year . '-01-01');
    $on('D01 the year view lists the holiday by name', $y['status'] === 200 && str_contains($y['body'], HD_NAME . ' Bank holiday') === true, said($y));

    return $r;
}


/**
 * G. The Public holidays save page (F4, F10): who may use it, the form token, and what it tells the administrator.
 * The holiday calendar is `$feedHoliday` (uk-official, GB). Every run starts it level.
 *
 * @return array<string,array{0:bool,1:string}>
 */
function hdSaveChecks(): array
{
    global $member, $adminIn, $feedHoliday;
    hdReset();
    q('UPDATE `tblExternalFeeds` SET `holidayRegion` = \'scotland\', `isActive` = 1 WHERE `feedID` = ?', 'i', [$feedHoliday]);
    q('DELETE FROM `tblExternalFeedRuns` WHERE `feedID` = ?', 'i', [$feedHoliday]);
    $r  = [];
    $on = static function (string $label, bool $passed, string $detail = '') use (&$r): void {
        $r[$label] = [$passed, $detail];
    };
    $region = static fn (): string => (string) q('SELECT `holidayRegion` AS r FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [$feedHoliday])[0]['r'];
    $form   = ['action' => 'change', 'country' => 'GB', 'confirmPlace' => '1', 'kind' => 'official', 'region' => 'england-and-wales', 'audience' => 'members'];
    $page   = static fn (array $who): array => req($who['jar'], 'GET', '/admin/calendar/holidays');
    $words  = static function (array $who) use ($page): string {
        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($page($who)['body']), ENT_QUOTES, 'UTF-8')));
    };

    $visitor = req('', 'POST', '/admin/calendar/holidays/save', $form);
    $on('G01 a visitor is sent to sign in and nothing changes', $visitor['status'] === 302 && str_contains($visitor['location'], 'login') === true && $region() === 'scotland', said($visitor));
    // A member can reach some page with a form token; use their own account page's token.
    $memberTok = hh_token(req($member['jar'], 'GET', '/account')['body']);
    $asMember  = req($member['jar'], 'POST', '/admin/calendar/holidays/save', ['csrf_token' => $memberTok] + $form);
    $on('G02 an ordinary member is refused with 403 and nothing changes (the administrator check on the save page)', $asMember['status'] === 403 && $region() === 'scotland', said($asMember));
    $asMemberCheck = req($member['jar'], 'POST', '/admin/calendar/holidays/save', ['csrf_token' => $memberTok, 'action' => 'check-now']);
    $on('G02b ...and so is "check now"', $asMemberCheck['status'] === 403 && (int) q('SELECT COUNT(*) AS c FROM `tblExternalFeedRuns` WHERE `feedID` = ?', 'i', [$feedHoliday])[0]['c'] === 0, said($asMemberCheck));
    $getAdmin = $page($adminIn);
    $on('G03 an administrator opens the page', $getAdmin['status'] === 200, said($getAdmin));
    $badTok = req($adminIn['jar'], 'POST', '/admin/calendar/holidays/save', ['csrf_token' => str_repeat('0', 64)] + $form);
    $on('G04 a wrong form token changes nothing and says so', $badTok['status'] === 302 && $region() === 'scotland' && str_contains($words($adminIn), 'Invalid or expired form token') === true, said($badTok));
    $noTok = req($adminIn['jar'], 'POST', '/admin/calendar/holidays/save', $form);
    $on('G04b no form token at all changes nothing', $region() === 'scotland', said($noTok));

    // F4: a check made within a minute of the last one is refused, and the page must not say the dates were checked.
    q('INSERT INTO `tblExternalFeedRuns` (`feedID`, `siteID`, `startedAt`, `outcome`, `triggeredBy`) VALUES (?, 1, UTC_TIMESTAMP(), \'ok\', \'schedule\')', 'i', [$feedHoliday]);
    $tok = hh_token($page($adminIn)['body']);
    $saved = req($adminIn['jar'], 'POST', '/admin/calendar/holidays/save', ['csrf_token' => $tok] + $form);
    $said = $words($adminIn);
    $on('G05 an administrator can change the nation', $saved['status'] === 302 && $region() === 'england-and-wales', said($saved));
    $on('G06 when the immediate check is refused as too soon, the page does NOT say the dates are checked again now', str_contains($said, 'checked again now') === false && str_contains($said, 'Saved.') === true, $said);
    $on('G07 ...it says plainly they have not been checked yet and what happens next', str_contains($said, 'The dates have not been checked again yet') === true && str_contains($said, 'next time the scheduled check runs') === true, $said);
    $due = (int) q('SELECT (`nextFetchAt` <= UTC_TIMESTAMP()) AS d FROM `tblExternalFeeds` WHERE `feedID` = ?', 'i', [$feedHoliday])[0]['d'];
    $on('G08 ...and that is true: the calendar is left due at once', $due === 1);

    // F6 and F9: what the page says next to the choice of source.
    $text = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($getAdmin['body']), ENT_QUOTES, 'UTF-8')));
    $on('G09 the page warns that a source must list whole years, and says what a partial year costs (past dates removed)',
        str_contains($getAdmin['body'], 'data-holiday-whole-years') === true && str_contains($text, 'whole years') === true && str_contains($text, 'including dates that have already gone by') === true, substr($text, 0, 120));
    $on('G09b (R7) the page does not say an unlisted year is always left alone: it says what a change of place does to it',
        str_contains($text, 'unless you have just changed the place') === true, substr($text, 0, 120));
    $on('G10 the general list\'s licence is named, with the credit line people will see',
        str_contains($text, 'Open Database License') === true && str_contains($text, 'Contains information from OpenHolidays') === true
        && stripos($text, 'not been confirmed') === false);

    return $r;
}

/**
 * H. The data licences' credit lines (#1272): on every page that lists a public
 * holiday by name, only for the source shown, and nowhere else. An organisation
 * has ONE holiday calendar (`uq_feed_holiday_slot`), so each source is checked
 * in turn on the same calendar.
 *
 * @return array<string,array{0:bool,1:string}>
 */
function hdCreditChecks(): array
{
    global $member, $adminIn, $feedHoliday, $evCred, $evOrdinary, $evHolidayPub, $soon, $news;
    hdReset();
    q('UPDATE `tblExternalFeeds` SET `holidayRegion` = \'england-and-wales\', `isActive` = 1 WHERE `feedID` = ?', 'i', [$feedHoliday]);
    // Level with the start: the save page's checks may have re-worked who sees it.
    q('UPDATE `tblEvents` SET `importLevel` = \'public\' WHERE `eventID` = ?', 'i', [$evHolidayPub]);
    $r  = [];
    $on = static function (string $label, bool $passed, string $detail = '') use (&$r): void {
        $r[$label] = [$passed, $detail];
    };
    $get  = static fn (string $path, ?array $who = null): array => req($who === null ? $member['jar'] : $who['jar'], 'GET', $path);
    $text = static fn (string $body): string => (string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($body), ENT_QUOTES, 'UTF-8'));
    $source = static function (?string $kind) use ($feedHoliday): void {
        q('UPDATE `tblExternalFeeds` SET `holidaySource` = ? WHERE `feedID` = ?', 'si', [$kind, $feedHoliday]);
    };
    $ogl  = 'Contains public sector information licensed under the Open Government Licence v3.0';
    $odbl = 'Contains information from OpenHolidays';
    $none = static fn (string $body): bool => str_contains($text($body), $ogl) === false && str_contains($text($body), $odbl) === false
        && str_contains($body, 'data-holiday-credit') === false;
    $event = '/calendar/event?slug=' . rawurlencode(hdSlug($evCred));
    $plan  = '/calendar/year-planner?format=print&year=' . substr($soon, 0, 4);

    foreach (['uk' => ['uk-official', $ogl, $odbl], 'general' => ['general-list', $odbl, $ogl]] as $k => [$kind, $own, $other]) {
        $source($kind);
        // Its own credit, once, and nothing of the other source's.
        $only = static fn (string $body): bool => str_contains($text($body), $own) === true && str_contains($text($body), $other) === false
            && substr_count($body, 'data-holiday-credit') === 1;
        $page = $get($event);
        $on('H01 ' . $k . ': an event page with no description shows its source\'s credit, linked', $only($page['body']) === true
            && str_contains($page['body'], 'rel="noopener noreferrer"') === true, said($page));
        foreach (['H03' => 'list', 'H04' => 'month', 'H05' => 'year'] as $label => $view) {
            $page = $get('/calendar?view=' . $view . '&date=' . $soon);
            $on($label . ' ' . $k . ': the ' . $view . ' view shows the credit once', $only($page['body']) === true, said($page));
        }
        $dash = $get('/');
        $on('H06 ' . $k . ': the Dashboard\'s "Coming up" shows the credit once', str_contains($dash['body'], HD_NAME . ' Soon holiday') === true && $only($dash['body']) === true, said($dash));
        $api     = $get('/api/events/list?limit=100');
        $credits = (array) (json_decode($api['body'], true)['data']['credits'] ?? []);
        $on('H07 ' . $k . ': the events API lists that credit under `credits`', count($credits) === 1 && str_contains((string) $credits[0], $own) === true, said($api));
        $page = $get($plan);
        $on('H08 ' . $k . ': the printed year planner carries the short credit', str_contains($page['body'], 'yp-credit') === true
            && str_contains($text($page['body']), $own) === true && str_contains($text($page['body']), $other) === false, said($page));
        $mail = $get('/newsletter/preview?id=' . $news, $adminIn);
        $on('H08b ' . $k . ': the newsletter\'s events block carries the credit', str_contains($mail['body'], HD_NAME . ' Soon holiday') === true && $only($mail['body']) === true, said($mail));
        // Title-only views: the description (where the importer writes the credit) is withheld.
        $public  = '/e/' . rawurlencode(hdSlug($evHolidayPub));
        $landing = req('', 'GET', $public);
        $on('H11 ' . $k . ': the public event page of a title-only holiday shows the credit once', str_contains($landing['body'], HD_NAME . ' Public basic holiday') === true && $only($landing['body']) === true, said($landing));
        $unfold = static fn (string $ics): string => str_replace(["\r\n ", '\\'], '', $ics);
        $file   = req('', 'GET', '/calendar/export?id=' . $evHolidayPub);
        $on('H12 ' . $k . ': the downloaded calendar file of a title-only holiday carries the short credit', str_contains($unfold($file['body']), $own) === true && str_contains($unfold($file['body']), $other) === false, said($file));
        $token = bin2hex(random_bytes(32));
        q('UPDATE `tblUsers` SET `calendarToken` = ? WHERE `userID` = 942001', 's', [hash('sha256', $token)]);
        // A member is shown title and date only where the event is public at "basic"
        // detail and its calendar is for groups the member is not in.
        q('UPDATE `tblEvents` SET `importDetail` = \'basic\', `importLevel` = \'public\' WHERE `eventID` = ?', 'i', [$evCred]);
        q('UPDATE `tblExternalFeeds` SET `audienceLevel` = \'groups\' WHERE `feedID` = ?', 'i', [$feedHoliday]);
        $feed = req('', 'GET', '/calendar.ics?token=' . $token);
        q('UPDATE `tblEvents` SET `importDetail` = \'full\', `importLevel` = \'members\' WHERE `eventID` = ?', 'i', [$evCred]);
        q('UPDATE `tblExternalFeeds` SET `audienceLevel` = \'members\' WHERE `feedID` = ?', 'i', [$feedHoliday]);
        $on('H13 ' . $k . ': the personal calendar feed carries the credit for a title-only holiday', str_contains($feed['body'], 'Soon holiday') === true && str_contains($unfold($feed['body']), $own) === true, said($feed));
        $detail  = $get('/api/events/detail?id=' . $evHolidayPub);
        $credits = (array) (json_decode($detail['body'], true)['data']['credits'] ?? []);
        $on('H14 ' . $k . ': the single-event API answer lists the credit under `credits`', count($credits) === 1 && str_contains((string) $credits[0], $own) === true, said($detail));
    }

    $source('uk-official');
    q('UPDATE `tblEvents` SET `description` = \'A note of its own.\' WHERE `eventID` = ?', 'i', [$evCred]);
    $described = $get($event);
    $on('H02 an event page with a description adds no second credit line', str_contains($described['body'], 'data-holiday-credit') === false && str_contains($described['body'], 'A note of its own.') === true, said($described));
    q('UPDATE `tblEvents` SET `description` = NULL WHERE `eventID` = ?', 'i', [$evCred]);
    $ordinary = $get('/calendar/event?slug=' . rawurlencode(hdSlug($evOrdinary)));
    $on('H02b an ordinary copied-in event has no credit', $none($ordinary['body']) === true);
    // The visitor's list holds one PUBLIC holiday (title only), and so its credit;
    // the members-only one is not there. With nothing public, no credit at all.
    $visitor = req('', 'GET', '/calendar?view=list');
    q('UPDATE `tblEvents` SET `importLevel` = \'members\' WHERE `eventID` = ?', 'i', [$evHolidayPub]);
    $hidden = req('', 'GET', '/calendar?view=list');
    q('UPDATE `tblEvents` SET `importLevel` = \'public\' WHERE `eventID` = ?', 'i', [$evHolidayPub]);
    $on('H10 a signed-out visitor is shown a credit only when a holiday is listed to them', str_contains($visitor['body'], HD_NAME . ' Public basic holiday') === true
        && str_contains($text($visitor['body']), $ogl) === true && str_contains($visitor['body'], HD_NAME . ' Soon') === false
        && $hidden['status'] === 200 && str_contains($hidden['body'], HD_NAME . ' Public') === false && $none($hidden['body']) === true, said($hidden));

    // Ordinary calendars only: the same events, from a calendar that is no longer a holiday source.
    $source(null);
    $plain = true;
    foreach (['/calendar?view=list', '/calendar?view=month&date=' . $soon, '/', $plan] as $path) {
        $page  = $get($path);
        $plain = $plain && $page['status'] === 200 && $none($page['body']) === true;
    }
    $mail = $get('/newsletter/preview?id=' . $news, $adminIn);
    $api  = $get('/api/events/list?limit=100');
    $on('H09 with only ordinary calendars no page, e-mail or API answer carries a credit', $plain === true && $none($mail['body']) === true
        && array_key_exists('credits', json_decode($api['body'], true)['data'] ?? ['credits' => 1]) === false, said($api));
    $detail = $get('/api/events/detail?id=' . $evOrdinary);
    $on('H15 the single-event API answer for an ordinary event has no `credits`', $detail['status'] === 200 && array_key_exists('credits', json_decode($detail['body'], true)['data'] ?? ['credits' => 1]) === false, said($detail));
    $source('uk-official');

    return $r;
}

// The world the credit checks add: a holiday three days from now (so it is among
// the Dashboard's next three) and a newsletter with an events block.
$soon   = gmdate('Y-m-d', time() + 3 * 86400);
$evCred = hdEvent('Soon holiday', $feedHoliday, $soon);
q('UPDATE `tblSettings` SET `settingValue` = \'1\' WHERE `settingKey` = \'newsletter.enabled\' AND `siteID` IS NULL');
q('INSERT INTO `tblNewsletter` (`siteID`, `title`, `subject`) VALUES (1, \'Selftest HD news\', \'News\')');
$news = (int) q('SELECT LAST_INSERT_ID() AS i')[0]['i'];
q('INSERT INTO `tblNewsletterContent` (`newsletterID`, `position`, `blockType`, `payload`) VALUES (?, 1, \'events\', \'{"days":30}\')', 'i', [$news]);

// =============================================================================
// ✅ The real run
// =============================================================================
head('A-D. The real pages');
$base = hdChecks();
foreach ($base as $label => [$passed, $detail]) {
    ok($label, $passed, $detail);
}

head('H. The data licences\' credit lines');
foreach (hdCreditChecks() as $label => [$passed, $detail]) {
    ok($label, $passed, $detail);
}

head('G. The Public holidays save page');
foreach (hdSaveChecks() as $label => [$passed, $detail]) {
    ok($label, $passed, $detail);
}

// =============================================================================
// E. the column missing
// =============================================================================
head('E. Before the upgrade: no holiday column');
require_once dirname(__DIR__) . '/web/_core/HolidayEventFacts.php';
use Portal\Core\HolidayEventFacts;

/** A connection that answers the "is the column there?" question about a column that does not exist. */
$withoutColumn = new class ($creds['db_host'], $creds['db_user'], $creds['db_pass'], $creds['db_name'], $creds['db_port']) extends mysqli {
    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mysqli_result|bool
    {
        return parent::query(str_replace('holidaySource', 'holidaySourceNotThere', $query), $result_mode);
    }
};
HolidayEventFacts::forgetColumnAnswer();
$real = HolidayEventFacts::forEvent($db, $evHoliday, 1);
ok('E01 with the column present the holiday is recognised, as an official source', $real !== null && $real['official'] === true && $real['source'] === 'uk-official');
HolidayEventFacts::forgetColumnAnswer();
$none = null;
$threw = false;
try {
    $none = HolidayEventFacts::forEvent($withoutColumn, $evHoliday, 1);
} catch (Throwable) {
    $threw = true;
}
ok('E02 with the column missing the same event is "not a holiday", and nothing throws', $none === null && $threw === false);
HolidayEventFacts::forgetColumnAnswer();
ok('E03 an event with no outside calendar is never a holiday', HolidayEventFacts::forEvent($db, $evHandMade, 1) === null);
ok('E04 another organisation\'s number never matches (the organisation is part of the question)', HolidayEventFacts::forEvent($db, $evHoliday, 2) === null);

// =============================================================================
// F. planted faults
// =============================================================================
head('F. Planted faults (scratch copy only)');
/**
 * Plant, run every check silently, say which went red, put back.
 *
 * @param list<string> $mustBeRed label prefixes that must fail
 */
function hdPlant(string $name, string $relative, string $find, string $replace, array $mustBeRed, array $mustStayGreen): void
{
    global $base;
    $original = hh_plant($relative, $find, $replace);
    $got      = hdChecks();
    $red      = array_keys(array_filter($got, static fn (array $v): bool => $v[0] === false));
    $back     = hh_unplant($relative, $original);
    $redOk    = true;
    foreach ($mustBeRed as $prefix) {
        $hit = array_filter($red, static fn (string $l): bool => str_starts_with($l, $prefix));
        $redOk = $redOk && $hit !== [];
    }
    $greenOk = true;
    foreach ($mustStayGreen as $prefix) {
        $hit = array_filter($red, static fn (string $l): bool => str_starts_with($l, $prefix));
        $greenOk = $greenOk && $hit === [];
    }
    ok('F ' . $name . ': the named checks went red (' . implode(', ', $mustBeRed) . ') and ' . implode(', ', $mustStayGreen) . ' stayed green; red: ' . implode(' ', array_map(static fn (string $l): string => substr($l, 0, 3), $red)), $redOk && $greenOk);
    ok('F ' . $name . ': the file was put back byte for byte', $back === true);
}

hdPlant(
    'P1 the RSVP handler no longer refuses a holiday',
    '_apps/calendar/rsvp.php',
    'if (\\Portal\\Core\\HolidayEventFacts::forEvent($mysqli, $eventId, $siteId) !== null) {',
    'if (false) {',
    ['B01', 'B03'],
    ['A0', 'C0']
);
hdPlant(
    'P2 the event page forgets to hide the answer box',
    '_apps/calendar/event.php',
    "\$rsvpEnabled = (\$event['status'] !== 'cancelled') && \$holiday === null;",
    "\$rsvpEnabled = (\$event['status'] !== 'cancelled');",
    ['A04'],
    ['B0', 'C0']
);
hdPlant(
    'P3 the invitation page forgets to refuse a holiday',
    '_apps/calendar/rsvp-by-link.php',
    'if (\\Portal\\Core\\HolidayEventFacts::forEvent($mysqli, (int) $invite[\'eventID\'], (int) $invite[\'siteID\']) !== null) {',
    'if (false) {',
    ['C01', 'C02'],
    ['A0', 'B0']
);
hdPlant(
    'P4 the helper counts every copied-in event as a holiday (forgets to look at the calendar\'s holiday source)',
    '_core/HolidayEventFacts.php',
    "AND ef.holidaySource IS NOT NULL LIMIT 1",
    "LIMIT 1",
    ['A06'],
    ['A01', 'A07', 'A08']
);
hdPlant(
    'P5 the helper joins any calendar of the organisation instead of the event\'s own',
    '_core/HolidayEventFacts.php',
    "'JOIN tblExternalFeeds ef ON ef.feedID = e.externalFeedID AND ef.siteID = e.siteID '",
    "'JOIN tblExternalFeeds ef ON ef.siteID = e.siteID '",
    ['A06', 'B04'],
    ['A01', 'A07', 'A08', 'B05']
);
/** A plant judged on the save-page checks only. @param list<string> $mustBeRed */
function hdPlantSave(string $name, string $relative, string $find, string $replace, array $mustBeRed): void
{
    $original = hh_plant($relative, $find, $replace);
    $got      = hdSaveChecks();
    $red      = array_keys(array_filter($got, static fn (array $v): bool => $v[0] === false));
    $back     = hh_unplant($relative, $original);
    $redOk    = true;
    foreach ($mustBeRed as $prefix) {
        $redOk = $redOk && array_filter($red, static fn (string $l): bool => str_starts_with($l, $prefix)) !== [];
    }
    ok('F ' . $name . ': the named checks went red (' . implode(', ', $mustBeRed) . '); red: ' . implode(' ', array_map(static fn (string $l): string => substr($l, 0, 4), $red)), $redOk);
    ok('F ' . $name . ': the file was put back byte for byte', $back === true);
}
hdPlantSave('P6 the save page forgets its administrator check', '_apps/admin/calendar/holidays-save.php', 'if (EventVisibility::isAdminOfSite($mysqli, $userId, $siteId) === false) {', 'if (false) {', ['G02']);
hdPlantSave('P7 the save page forgets its form token check', '_apps/admin/calendar/holidays-save.php', "if (Auth::verifyCsrf(is_string(\$_POST['csrf_token'] ?? null) === true ? (string) \$_POST['csrf_token'] : '') === false) {", 'if (false) {', ['G04']);
hdPlantSave('P8 the page goes back to promising the dates are checked now', '_core/HolidayCalendar.php', "return ['ok' => true, 'message' => 'Saved.' . \$uk['note']];", "return ['ok' => true, 'message' => 'Saved. The dates are checked again now.'];", ['G06']);
hdPlantSave('P9 the page loses its whole-years warning', '_apps/admin/calendar/holidays.php', 'including dates that have already gone by.', 'and so on.', ['G09']);
hdPlantSave('P10 the page loses the licence and the credit', '_apps/admin/calendar/holidays.php', 'Its data is under the Open Database License, so people who see these holidays are shown this line: <?php echo $esc(\\Portal\\Core\\HolidaySources::GENERAL_CREDIT); ?>', 'The terms under which its data may be used have not been confirmed yet.', ['G10']);

// ---- the plants for the credit lines (H) ----
/** A plant judged on the credit checks only. @param list<string> $mustBeRed */
function hdPlantCredit(string $name, string $find, string $replace, array $mustBeRed, string $file = '_core/HolidayEventFacts.php'): void
{
    $original = hh_plant($file, $find, $replace);
    $got      = hdCreditChecks();
    $red      = array_keys(array_filter($got, static fn (array $v): bool => $v[0] === false));
    $back     = hh_unplant($file, $original);
    $redOk    = true;
    foreach ($mustBeRed as $prefix) {
        $redOk = $redOk && array_filter($red, static fn (string $l): bool => str_starts_with($l, $prefix)) !== [];
    }
    ok('F ' . $name . ': the named checks went red (' . implode(', ', $mustBeRed) . '); red: ' . implode(' ', array_map(static fn (string $l): string => substr($l, 0, 3), $red)), $redOk);
    ok('F ' . $name . ': the file was put back byte for byte', $back === true);
}
hdPlantCredit('P11 creditForFeeds() always answers nothing', "        \$ids = [];\n        foreach (\$feedIds as \$id) {", "        return [];\n        \$ids = [];\n        foreach (\$feedIds as \$id) {", ['H03', 'H04', 'H05', 'H06', 'H08']);
hdPlantCredit('P12 creditForFeeds() always answers a credit', "        \$ids = [];\n        foreach (\$feedIds as \$id) {", "        return [HolidaySources::UK_CREDIT];\n        \$ids = [];\n        foreach (\$feedIds as \$id) {", ['H09']);
hdPlantCredit('P13 the public event page prints no credit', "            \\Portal\\Core\\HolidayEventFacts::creditsForEvent(\$mysqli, (int) \$event['eventID'], \$siteId)\n", "            []\n", ['H11'], '_apps/calendar/public-landing.php');
hdPlantCredit('P14 the downloaded file loses the credit', "\$entry['description'] = implode(' ', \\Portal\\Core\\HolidayEventFacts::creditsForEvent(\$db, (int) \$ev['eventID'], \$siteId));", "\$entry['description'] = '';", ['H12'], '_apps/calendar/export.php');
hdPlantCredit('P15 the personal feed loses the credit', "\$entry['description'] = implode(' ', \\Portal\\Core\\HolidayEventFacts::creditsForEvent(\$db, (int) \$r['eventID'], \$siteId));", "\$entry['description'] = '';", ['H13'], '_apps/calendar/feed.php');
hdPlantCredit('P16 the single-event API loses the credit', "\$credits = \\Portal\\Core\\HolidayEventFacts::creditsForEvent(\$db, (int) \$event['eventID'], \$siteId);", "\$credits = [];", ['H14'], '_apps/events/api/detail.php');
hh_finish();
