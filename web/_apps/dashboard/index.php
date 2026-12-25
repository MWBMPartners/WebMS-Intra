<?php
// Path: _apps/dashboard/index.php
/**
 * -----------------------------------------------------------------------------
 * Portal Home Dashboard 🏠
 * -----------------------------------------------------------------------------
 * A member's home page (#1238), in this order: what's coming up (the next
 * three events, each with Going / Can't go), the latest notice, the app
 * tiles, and last the role-aware summary numbers. An administrator's set-up
 * checklist sits above all of it until it is done or dismissed.
 * App list reads from settings table keys ending in `.enabled` = true.
 *
 * Asset Tracker widgets (#410) — "My Assets" (count of assets the current
 * user owns/borrows/holds a licence seat for, via
 * AssetRegister::listForUser(), STRICTLY session-user-scoped) plus a
 * conditional "My Overdue Loans" widget, same "only shown when non-zero"
 * convention as the non-admin "My Pending Claims" expenses widget above it.
 *
 * "Imported events waiting for approval" (#514 part 9) — a card for an
 * administrator of THIS organisation when events copied in from an outside
 * calendar are waiting for a decision. Who is shown it, and its number, are
 * decided by Portal\Core\ImportNotifier::dashboardCard(), not here.
 *
 * @package   Portal\Dashboard
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.11.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/85
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/410
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/514
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\AppRegistry;
use Portal\Core\AssetRegister;
use Portal\Core\Events;
use Portal\Core\EventVisibility;
use Portal\Core\I18n;
use Portal\Core\ImportNotifier;
use Portal\Core\NoticeboardComingUp;
use Portal\Core\Router;
use Portal\Core\Site;

// 📌 Page metadata for the template system
$pageTitle   = 'Dashboard';
$pageSection = 'dashboard';

// 🏠 ONE canonical address for this page, whichever way it was reached (#823).
//
//    The Dashboard answers both `/` (the router rewrites an empty path to the
//    `dashboard` route) and `/dashboard`. head-meta.php builds the canonical
//    address and og:url from the REQUEST path unless a page names its own, so
//    until #823 the same page called itself `…/` on one and `…/dashboard` on
//    the other.
//
//    The front page (`''`) is the one chosen because it is the one the portal
//    itself sends people to, measured on 9 November 2026 rather than assumed:
//    the menu's Home link and the brand link in `_core/templates/nav.php` are
//    both `Site::url('')`, and so is the "Dashboard" breadcrumb that nearly
//    every page carries. `dashboard` by name is linked from 14 files (mostly
//    admin reports) against 295 for the front page, and keeps working; it is
//    simply not the address this page calls its own. Count with:
//    grep -rlE "url\(\s*'dashboard'\s*\)" web   and   grep -rlE "url\(\s*''\s*\)" web
//
//    The EMPTY string is deliberate and is not "unset": head-meta.php accepts
//    any string here, and PortalAddress::absolute('') gives the organisation's
//    own front page, with its first part where one is in use (#536).
$pageCanonicalPath = '';

$userId  = (int) ($_SESSION['user_id'] ?? 0);
$siteId  = Site::id();
$isAdmin = App::isAdmin();

/* -------------------------------------------------------------------------- */
/* 📊 Build stat widgets (role-aware)                                         */
/* -------------------------------------------------------------------------- */
$widgets = [];

// 📋 Pending expense claims (user's own, or all for admins/approvers)
if (isset($SETTINGS['expenses']['enabled']) === true && $SETTINGS['expenses']['enabled'] === 'true') {
    if ($isAdmin === true) {
        // #545: the administrator's OWN pending claims are left out of this
        // number, because the page it links to (/expenses/approve) no longer
        // lists them: nobody decides their own claim. Counting them would
        // show "1" above a list that is empty.
        $expStmt = $mysqli->prepare(
            'SELECT COUNT(*) AS cnt FROM tblExpenseClaims WHERE status = \'Pending\' AND siteID = ? AND userID <> ?'
        );
        if ($expStmt !== false) {
            $expStmt->bind_param('ii', $siteId, $userId);
            $expStmt->execute();
            $cnt = (int) ($expStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
            $expStmt->close();
            $widgets[] = [
                'label' => 'Pending Claims',
                'value' => $cnt,
                'icon'  => 'fa-solid fa-file-invoice-dollar',
                'color' => $cnt > 0 ? 'warning' : 'success',
                'url'   => Site::url('expenses/approve'),
            ];
        }
    } else {
        $expStmt = $mysqli->prepare(
            'SELECT COUNT(*) AS cnt FROM tblExpenseClaims WHERE status = \'Pending\' AND userID = ? AND siteID = ?'
        );
        if ($expStmt !== false) {
            $expStmt->bind_param('ii', $userId, $siteId);
            $expStmt->execute();
            $cnt = (int) ($expStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
            $expStmt->close();
            if ($cnt > 0) {
                $widgets[] = [
                    'label' => 'My Pending Claims',
                    'value' => $cnt,
                    'icon'  => 'fa-solid fa-file-invoice-dollar',
                    'color' => 'warning',
                    // There is no /expenses page — this used to lead to
                    // "page not found". The Expenses page lists the
                    // person's own claims in this organisation (each
                    // linking to the claim, where a pending one can be
                    // withdrawn, and changed only while nobody has decided
                    // on it — ExpenseRules::whyNotEditable()) above the
                    // form for a new one.
                    // Until #834 (7 November 2026) it was the form ONLY,
                    // and this comment said a claimant "sees" their claims
                    // there, which was untrue: nothing listed them anywhere.
                    'url'   => Site::url('expenses/submit'),
                ];
            }
        }
    }
}

// 📅 Upcoming events this week
//
// 👁️ #514 part P2: the count now uses the one shared visibility rule
//    (EventVisibility::where(), "session" mode, the signed-in person as the
//    viewer), so it counts exactly the events this person may see. Before, it
//    counted every published event of the organisation, whoever was asking —
//    including events copied in from outside calendars at levels this person
//    is not in. (Hidden imported events are still counted for an
//    administrator, who may open them; the calendar grids leave those out.)
//    The fragment is appended after the literal conditions
//    (tools/audit-checks/check_sql_columns.py reads only those; the
//    fragment's own column names are checked by
//    tools/event-visibility-selftest.php), and its values are bound after the
//    organisation's.
if (isset($SETTINGS['calendar']['enabled']) === true && $SETTINGS['calendar']['enabled'] === 'true') {
    $visibility = EventVisibility::where('e', EventVisibility::MODE_SESSION, EventVisibility::sessionViewerId(), date('Y-m-d'));
    // 🕰️ "This week" on EACH EVENT'S OWN CLOCK (#804): from what its clock
    //    reads now to seven days on. This was `NOW()` and `DATE_ADD(NOW(), …)`,
    //    the DATABASE SERVER's clock in its own session zone, so the count
    //    took in events that had begun hours ago, or missed ones still to
    //    come, whenever the organisation was in a different zone from the
    //    database host. The expression is written twice, so its values are
    //    bound twice, in the order the marks appear.
    $nowOnClock = Events::nowOnItsOwnClock($mysqli, 'e', $siteId);
    $evStmt = $mysqli->prepare(
        'SELECT COUNT(*) AS cnt FROM tblEvents e '
        . 'WHERE e.isDeleted = 0 AND e.siteID = ? '
        . 'AND `e`.`startDateTime` >= ' . $nowOnClock['sql'] . ' '
        . 'AND `e`.`startDateTime` <= DATE_ADD(' . $nowOnClock['sql'] . ', INTERVAL 7 DAY) '
        . 'AND e.status = \'published\''
        . $visibility['sql']
    );
    if ($evStmt !== false) {
        $evStmt->bind_param(
            'i' . $nowOnClock['types'] . $nowOnClock['types'] . $visibility['types'],
            ...array_merge([$siteId], $nowOnClock['params'], $nowOnClock['params'], $visibility['params'])
        );
        $evStmt->execute();
        $cnt = (int) ($evStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
        $evStmt->close();
        $widgets[] = [
            'label' => 'Events This Week',
            'value' => $cnt,
            'icon'  => 'fa-solid fa-calendar-week',
            'color' => 'primary',
            'url'   => Site::url('calendar'),
        ];
    }
}

// ⏳ Imported events waiting for approval (#514 part 9).
//
// Events copied in from an outside calendar can wait for an administrator to
// approve or decline showing them more widely. Until this card, an
// administrator learned that only by opening the list.
//
// WHO SEES IT is decided inside ImportNotifier::dashboardCard(), by the gate
// of the approvals list itself (EventVisibility::isAdminOfSite()): a site
// administrator of THIS organisation, or a global administrator. It answers
// null for everybody else, and when nothing is waiting, so a member's page
// holds no card and no number: a count would tell them that hidden events
// exist.
//
// NOT `$isAdmin` (App::isAdmin()), which the cards below use. That also
// says yes to the old portal-wide "administrator" flag, which says nothing
// about which organisation somebody belongs to (#514 leak-hunt finding 3).
//
// The number covers this organisation only, and only calendars that are
// switched on (a paused calendar's events can be shown to nobody whatever is
// decided). The link is built by Site::url() inside the class, so it keeps
// the organisation's part of the address.
$importsCard = ImportNotifier::dashboardCard($mysqli, $userId, $siteId);
if ($importsCard !== null) {
    $widgets[] = $importsCard;
}

// 📦 Asset Tracker — "my assets" count + any overdue loans to me (#410).
// listForUser() is already STRICTLY session-user-scoped (see its own doc
// on AssetRegister) — this dashboard card never accepts/derives an id
// from anything other than $userId above.
if (isset($SETTINGS['assets']['enabled']) === true && $SETTINGS['assets']['enabled'] === 'true') {
    $myAssets = AssetRegister::listForUser($userId);
    $myAssetCount = count($myAssets);
    if ($myAssetCount > 0) {
        $widgets[] = [
            'label' => 'My Assets',
            'value' => $myAssetCount,
            'icon'  => 'fa-solid fa-box',
            'color' => 'primary',
            'url'   => Site::url('assets/my'),
        ];
    }
    // 🚨 Only surfaced when non-zero — mirrors the non-admin "My Pending
    // Claims" widget's own if ($cnt > 0) convention above.
    $myOverdueLoanCount = count(array_filter(
        $myAssets,
        static fn (array $a): bool => (bool) ($a['loanIsOverdue'] ?? false) === true
    ));
    if ($myOverdueLoanCount > 0) {
        $widgets[] = [
            'label' => 'My Overdue Loans',
            'value' => $myOverdueLoanCount,
            'icon'  => 'fa-solid fa-triangle-exclamation',
            'color' => 'danger',
            'url'   => Site::url('assets/my'),
        ];
    }
}

// 🔢 Total active users (admin only)
if ($isAdmin === true) {
    $usrStmt = $mysqli->prepare(
        'SELECT COUNT(*) AS cnt FROM tblUsers u '
        . 'JOIN tblUserSites us ON us.userID = u.userID AND us.siteID = ? AND us.isActive = 1 '
        . 'WHERE u.isActive = 1'
    );
    if ($usrStmt !== false) {
        $usrStmt->bind_param('i', $siteId);
        $usrStmt->execute();
        $cnt = (int) ($usrStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
        $usrStmt->close();
        $widgets[] = [
            'label' => 'Active Users',
            'value' => $cnt,
            'icon'  => 'fa-solid fa-users',
            'color' => 'info',
            'url'   => Site::url('admin/users'),
        ];
    }
}

// 📋 Recent activity count (last 24h, admin only)
//
// WHAT WAS WRONG: this counted rows with `createdAt >= ...`, but
// tblActivityLogs has no `createdAt` column — every row's time is stored in
// a column called `timestamp` (see its CREATE TABLE in full_schema.sql).
// mysqli's strict report mode (set in bootstrap.php) turns that into a
// thrown mysqli_sql_exception the moment prepare() runs, and the portal's
// global exception handler turns any uncaught exception into a 500 — so
// EVERY administrator (global or site) got the portal's generic server-error
// page (web/_core/templates/error-500.php) instead of their dashboard the
// instant they opened it — or, with debug mode switched on, a raw stack
// trace instead of that page (see bootstrap.php's exception handler).
// Members never hit this, because the `if ($isAdmin === true)` guard below
// skips the whole widget for them — that is why the fault was
// administrator-only, reproduced and confirmed against a real MySQL 8.0.36
// database on 13 September 2026.
if ($isAdmin === true) {
    $actStmt = $mysqli->prepare(
        'SELECT COUNT(*) AS cnt FROM tblActivityLogs '
        . 'WHERE `timestamp` >= DATE_SUB(NOW(), INTERVAL 24 HOUR) AND (siteID = ? OR siteID IS NULL)'
    );
    if ($actStmt !== false) {
        $actStmt->bind_param('i', $siteId);
        $actStmt->execute();
        $cnt = (int) ($actStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
        $actStmt->close();
        $widgets[] = [
            'label' => 'Activity (24h)',
            'value' => $cnt,
            'icon'  => 'fa-solid fa-chart-line',
            'color' => 'secondary',
            'url'   => Site::url('admin/activity'),
        ];
    }
}

/* -------------------------------------------------------------------------- */
/* 🏗️ Build app list from $SETTINGS                                          */
/* -------------------------------------------------------------------------- */
// The same two corrections the main menu needed (see _core/templates/nav.php
// for the full explanation):
//
//   1. Accept '1' as well as 'true'. The "Apps" screen at /admin/apps writes
//      '1' when you switch an app on, so an app switched on there never got a
//      card here, even though it worked if you typed its address.
//   2. Take the real address from the app registry, and leave out any card
//      whose address does not exist. Several apps keep their entry page
//      somewhere else — Decision Card at /decision-card, Reports at
//      /admin/reports — and Kids has no front page at all, so those cards led
//      to "page not found".
$apps = [];
$appRegistryEntries = AppRegistry::all();
foreach ($SETTINGS as $key => $arr) {
    if (is_array($arr) === false || isset($arr['enabled']) === false) {
        continue;
    }

    $enabledValue = (string) $arr['enabled'];
    if ($enabledValue !== 'true' && $enabledValue !== '1') {
        continue;
    }

    // 'landing' is the page to open; 'route' is only the prefix used to work
    // out which app owns a page, and for Expenses, Kids and Worship that
    // prefix is not a page at all.
    $appRoute = (string) (
        $appRegistryEntries[$key]['landing']
        ?? $appRegistryEntries[$key]['route']
        ?? $key
    );
    if (Router::routeExists($appRoute) === false) {
        continue;
    }

    // 🛡️ An app whose own page is for administrators is not offered to
    //    everybody (#569). nav.php and this loop both build their list from
    //    the app switches with NO regard to who is looking, so the moment an
    //    administrator switched on SMS, transcription, translation or Zoom,
    //    every member was offered a menu entry — or a card — that bounced
    //    them straight back with "access denied". Nothing was exposed; it
    //    just looked broken, and it looked broken to everybody except the
    //    one person who could use it.
    //
    //    The test is the ADDRESS, not a list of app names: an app whose
    //    landing page lives under `admin/` is an administrator's page by
    //    construction, and a new one added later is covered without anybody
    //    remembering to add it here.
    //
    //    WHAT THIS CANNOT DO: cover an app that is restricted by something
    //    other than being an administrator. Pastoral Care is the example —
    //    its page needs the `care_team` role and its address is not under
    //    `admin/`, so this would still offer it to everybody. That is why
    //    migration 225 deliberately leaves `care.enabled` switched off
    //    rather than turning it on with the other finished apps.
    // One rule, shared with the top bar: AppRegistry::mayOpen(). It holds the
    // admin/ test described above, the Visitors test (#1151), Invitations and
    // Children's Ministry.
    if (AppRegistry::mayOpen((string) $key, $appRoute) === false) {
        continue;
    }

    $apps[] = [
        'key'   => $key,
        'name'  => $arr['displayName'] ?? ($appRegistryEntries[$key]['name'] ?? ucfirst($key)),
        // 🧊 The last fallback is the registry's own ("fa-solid fa-cube"). It
        //    used to be 'app.svg', a picture that has never existed.
        'icon'  => $arr['displayIcon'] ?? ($appRegistryEntries[$key]['icon'] ?? 'fa-solid fa-cube'),
        'color' => $arr['brandColor']  ?? ($appRegistryEntries[$key]['color'] ?? '#0d6efd'),
        'url'   => Router::url($appRoute),
        // 📝 One plain sentence about what the app is for, from the registry (#1263 F14).
        //    Shown under the name so a new member can tell the tiles apart.
        'description' => trim((string) ($appRegistryEntries[$key]['description'] ?? '')),
    ];
}

/* -------------------------------------------------------------------------- */
/* 📢 Pinned announcements for dashboard                                      */
/* -------------------------------------------------------------------------- */
$pinnedAnnouncements = [];
$now = gmdate('Y-m-d H:i:s');
$pnStmt = $mysqli->prepare(
    'SELECT announcementID, title, slug, body, priority, createdAt FROM tblAnnouncements '
    . 'WHERE siteID = ? AND isPinned = 1 AND isPublished = 1 AND isDeleted = 0 '
    . 'AND (publishAt IS NULL OR publishAt <= ?) '
    . 'AND (expiresAt IS NULL OR expiresAt > ?) '
    . 'ORDER BY priority = \'urgent\' DESC, priority = \'important\' DESC, createdAt DESC LIMIT 5'
);
if ($pnStmt !== false) {
    $pnStmt->bind_param('iss', $siteId, $now, $now);
    $pnStmt->execute();
    $pnResult = $pnStmt->get_result();
    while ($pnRow = $pnResult->fetch_assoc()) {
        $pinnedAnnouncements[] = $pnRow;
    }
    $pnStmt->close();
}

/* -------------------------------------------------------------------------- */
/* 📅 What's coming up: the next three events (#1238)                         */
/* -------------------------------------------------------------------------- */
// WHICH EVENTS: published, not deleted, this organisation's, allowed by the one
// visibility rule for this person (EventVisibility::where(), "session" mode),
// without hidden imported events (as the calendar's own lists leave them out),
// and NOT YET OVER on each event's own clock: Events::lastReadingNotOverSql()
// against Events::nowOnItsOwnClock(), the SQL twin of Events::isOver(), which
// is what calendar/rsvp will ask again when the answer arrives. The order is
// the real moment each starts (Events::soonestByRealStart(), #811).
$comingUp     = [];
$showComingUp = AppRegistry::isEnabled('calendar') === true
    && AppRegistry::mayOpen('calendar', 'calendar') === true;
if ($showComingUp === true) {
    $upViewer     = EventVisibility::sessionViewerId();
    $upVisibility = EventVisibility::where('e', EventVisibility::MODE_SESSION, $upViewer, date('Y-m-d'));
    $upFullDetail = EventVisibility::fullDetailSelect('e', EventVisibility::MODE_SESSION, $upViewer, date('Y-m-d'), 'canSeeFull');
    $readComingUp = static function (?string $upTo, ?int $max) use ($mysqli, $siteId, $upVisibility, $upFullDetail): array {
        $nowOnClock = Events::nowOnItsOwnClock($mysqli, 'e', $siteId);
        // EventVisibility::where() is appended below (see $upVisibility).
        $sql = sprintf(
            'SELECT `e`.`eventID`, `e`.`eventName`, `e`.`eventSlug`, `e`.`startDateTime`, `e`.`endDateTime`, '
            . '`e`.`timezone`, `e`.`isAllDay`, `e`.`locationName`, `e`.`capacity`, `e`.`externalFeedID`, '
            . '`e`.`registrationEnabled`, `e`.`registrationOpensAt`, `e`.`registrationClosesAt`, %s '
            . 'FROM `tblEvents` `e` '
            . 'WHERE `e`.`isDeleted` = 0 AND `e`.`siteID` = ? AND `e`.`status` = \'published\' '
            . 'AND (`e`.`externalFeedID` IS NULL OR `e`.`importLevel` <> \'hidden\') ',
            $upFullDetail['sql']
        )
            . 'AND ' . Events::lastReadingNotOverSql('e') . ' >= ' . $nowOnClock['sql']
            . $upVisibility['sql']
            . ($upTo !== null ? ' AND `e`.`startDateTime` <= CAST(? AS DATETIME)' : '')
            . ' ORDER BY `e`.`startDateTime`, `e`.`eventID`'
            . ($max !== null ? ' LIMIT ?' : '');
        $types  = $upFullDetail['types'] . 'i' . $nowOnClock['types'] . $upVisibility['types'];
        $params = array_merge($upFullDetail['params'], [$siteId], $nowOnClock['params'], $upVisibility['params']);
        if ($upTo !== null) {
            $types   .= 's';
            $params[] = $upTo;
        }
        if ($max !== null) {
            $types   .= 'i';
            $params[] = $max;
        }
        $stmt = $mysqli->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return $rows;
    };

    // A failure here must not take the whole home page away: the section says
    // it could not be read, which is not the same as "nothing coming up".
    try {
        foreach (Events::soonestByRealStart($mysqli, $siteId, 3, $readComingUp) as $upRow) {
            $canSeeFull = (int) $upRow['canSeeFull'] === 1;
            $upRow      = EventVisibility::redact($upRow, $canSeeFull);
            $upId       = (int) $upRow['eventID'];

            // This person's own answer, and how many have said Going (the same
            // count the event's own page uses to decide that it is full).
            $ansStmt = $mysqli->prepare(
                'SELECT (SELECT `response` FROM `tblEventRSVPs` WHERE `eventID` = ? AND `userID` = ? LIMIT 1) AS `mine`, '
                . '(SELECT COUNT(*) FROM `tblEventRSVPs` WHERE `eventID` = ? AND `response` = \'going\') AS `going`'
            );
            $ansStmt->bind_param('iii', $upId, $userId, $upId);
            $ansStmt->execute();
            $answers = $ansStmt->get_result()->fetch_assoc();
            $ansStmt->close();

            $upRow['mine'] = $answers['mine'] !== null ? (string) $answers['mine'] : null;
            // At "title, date and time only" the event's page counts nobody,
            // so this page does not either; calendar/rsvp still decides.
            $upRow['full'] = $canSeeFull === true
                && $upRow['capacity'] !== null
                && (int) $answers['going'] >= (int) $upRow['capacity'];

            // Registration open now, on the event's own clock: the same test
            // calendar/event.php makes before it draws its Register button.
            $regNow = I18n::wallClockNow(Site::zoneFor((string) $upRow['timezone']));
            $upRow['register'] = $canSeeFull === true
                && (int) $upRow['registrationEnabled'] === 1
                && ($upRow['registrationOpensAt'] === null || (string) $upRow['registrationOpensAt'] <= $regNow)
                && ($upRow['registrationClosesAt'] === null || (string) $upRow['registrationClosesAt'] >= $regNow);

            $comingUp[] = $upRow;
        }
    } catch (\Throwable $e) {
        \Portal\Core\Logger::exception($e);
        $comingUp     = null;
    }
}

/* -------------------------------------------------------------------------- */
/* 📢 The latest notice (#1238)                                               */
/* -------------------------------------------------------------------------- */
// Pinned announcements come first, as they always have. With none pinned, the
// newest announcement is shown instead, by the same conditions as the
// announcements list itself.
$notices = $pinnedAnnouncements;
if (count($notices) === 0
    && AppRegistry::isEnabled('announcements') === true
    && AppRegistry::mayOpen('announcements', 'announcements') === true
) {
    $lnStmt = $mysqli->prepare(
        'SELECT `announcementID`, `title`, `slug`, `body`, `priority`, `createdAt` FROM `tblAnnouncements` '
        . 'WHERE `siteID` = ? AND `isPublished` = 1 AND `isDeleted` = 0 '
        . 'AND (`publishAt` IS NULL OR `publishAt` <= ?) '
        . 'AND (`expiresAt` IS NULL OR `expiresAt` > ?) '
        . 'ORDER BY `createdAt` DESC, `announcementID` DESC LIMIT 1'
    );
    if ($lnStmt !== false) {
        $lnStmt->bind_param('iss', $siteId, $now, $now);
        $lnStmt->execute();
        $notices = $lnStmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $lnStmt->close();
    }
}
$noticeLink = null;
if (AppRegistry::isEnabled('noticeboard') === true && AppRegistry::mayOpen('noticeboard', 'noticeboard') === true) {
    $noticeLink = ['url' => Site::url('noticeboard'), 'label' => 'Open the Noticeboard'];
} elseif (AppRegistry::isEnabled('announcements') === true && AppRegistry::mayOpen('announcements', 'announcements') === true) {
    $noticeLink = ['url' => Site::url('announcements'), 'label' => 'All announcements'];
}

// 📌 Coming up on the noticeboard (#1257): the next three dated notices this member may see. The class asks
//    the boards' own "who may see" and the one live rule; nothing is worked out here. Shown only where the
//    Noticeboard app is on for this member.
$noticesSoon = [];
if (AppRegistry::isEnabled('noticeboard') === true && AppRegistry::mayOpen('noticeboard', 'noticeboard') === true) {
    $noticesSoon = NoticeboardComingUp::forMember($mysqli, $userId, $siteId);
}

// 💬 What the last form said (an RSVP from this page comes back here).
$flashMsg  = (string) ($_SESSION['flash_msg'] ?? '');
$flashType = (string) ($_SESSION['flash_type'] ?? 'info');
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
if (in_array($flashType, ['success', 'info', 'warning', 'danger'], true) === false) {
    $flashType = 'info';
}

// 🌅 Build greeting for the hero. UK-style "Good morning/afternoon/evening".
$hour = (int) date('G');
if ($hour < 12) {
    $greeting = t('dashboard.greeting_morning');
} elseif ($hour < 17) {
    $greeting = t('dashboard.greeting_afternoon');
} elseif ($hour < 22) {
    $greeting = t('dashboard.greeting_evening');
} else {
    $greeting = t('dashboard.greeting_hello');
}
$userFirstName = $_SESSION['user_name'] ?? 'there';
// First word of the full name — friendlier than "Alex Example" in a greeting
$userFirstName = preg_split('/\s+/', trim($userFirstName), 2)[0] ?? 'there';
$heroSiteName  = Site::branding('name') ?? ($SETTINGS['site']['name'] ?? 'Portal');
$todayDate     = date('l, j F Y');

// 📄 Include shared header template (DOCTYPE, <head>, navbar, breadcrumbs)
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- 🌅 Dashboard Hero -->
<section class="portal-dashboard-hero mb-4">
    <p class="portal-dashboard-hero-eyebrow">
        <?php echo htmlspecialchars($todayDate, ENT_QUOTES, 'UTF-8'); ?>
    </p>
    <h1 class="portal-dashboard-hero-title">
        <?php echo htmlspecialchars($greeting . ', ' . $userFirstName, ENT_QUOTES, 'UTF-8'); ?>
    </h1>
    <p class="portal-dashboard-hero-subtitle">
        <?php echo htmlspecialchars(t('dashboard.welcome_to', ['site' => $heroSiteName]), ENT_QUOTES, 'UTF-8'); ?>
    </p>
</section>

<?php
// 🎯 First-run empty-state panel (#222). Shown to admins only, on the
//    dashboard, until the admin has completed (or dismissed) the
//    initial setup checklist. Detection is heuristic — looks at a
//    handful of "has the portal been customised?" signals.
$showFirstRun = false;
// ✉️ Can the portal send e-mail? Asked of Mailer, the one place that knows
//    (#580, #592), and only for an administrator who has not dismissed the
//    checklist, because nobody else is shown the answer.
//    This used to look for a setting called `email.from`. Nothing ever wrote
//    that setting or sent with it (migration 213 deletes it), so the step
//    stayed "to do" on a portal whose mail worked, and an address typed into
//    it ticked the step on a portal that could send nothing.
$mailCanSend = false;
if (\Portal\Core\App::isAdmin() === true) {
    $dismissed = (string) ($SETTINGS['portal']['first_run']['dismissed'] ?? '0');
    if ($dismissed !== '1') {
        $mailCanSend = \Portal\Core\Mailer::canSend();
        // Shown until it is dismissed or every step below is done. It used to
        // appear only while two of three "still new" signals were true, so
        // setting up e-mail and posting one announcement took the list away
        // with the backup and the clear-out job still untouched.
        $showFirstRun = true;
    }
}

// The steps. Each one is ticked from what is really true of the portal, so
// there is no "Mark done" button: a button let a step be ticked that had never
// been done, and left a step unticked that had.
//
// The questions that cost a query or a look at the disk are asked only while
// the checklist is being shown at all.
$firstRunSteps = [];
if ($showFirstRun === true) {
    // The organisation's OWN name (tblSites). 'Portal' is what a new
    // installation calls it until somebody gives it a name.
    $orgName = trim((string) (Site::branding('name') ?? ''));
    $firstRunSteps['organisation_name'] = [
        'label' => 'Name your organisation',
        'href'  => Site::url('admin/sites'),
        'done'  => in_array($orgName, ['', 'Portal'], true) === false,
    ];
    $firstRunSteps['email_delivery'] = [
        'label' => 'Set up e-mail (Microsoft 365, Google or an SMTP mailbox)',
        'href'  => Site::url('admin/integrations/email'),
        // Done ONLY when a route is really set up. A stored "done" mark is not
        // read for this one: with it set, the step was ticked while
        // password-reset e-mails went nowhere.
        // WHAT IT CANNOT SHOW: that a message arrives. The e-mail page's
        // "Send test" is for that.
        'done'  => $mailCanSend,
    ];
    // The Privacy page names the data controller from these two settings.
    // BOTH are asked for: with only one, people are told either who holds
    // their details or where to write about them, and not the other.
    $firstRunSteps['data_controller'] = [
        'label' => 'Name who is responsible for personal data',
        'href'  => Site::url('admin/settings/privacy-contact'),
        'done'  => trim((string) ($SETTINGS['privacy']['controllerName'] ?? '')) !== ''
                && trim((string) ($SETTINGS['privacy']['contactEmail'] ?? '')) !== '',
    ];
    // Offered to a global administrator only: apps are switched for the whole
    // installation, and only they can press the buttons on that page. The
    // mark is written by Admin, Apps when a switch is saved (#1238).
    if (\Portal\Core\App::isRootAdmin() === true) {
        $firstRunSteps['choose_apps'] = [
            'label' => 'Choose the apps you use',
            'href'  => Site::url('admin/apps'),
            'done'  => (string) ($SETTINGS['portal']['first_run']['steps']['choose_apps'] ?? '0') === '1',
        ];
    }
    // Offered to a global administrator only: the page it leads to answers
    // "page not found" to anybody else.
    if (\Portal\Core\App::isRootAdmin() === true) {
        $firstRunSteps['scheduled_jobs'] = [
            'label' => 'Set up the scheduled jobs',
            'href'  => Site::url('admin/scheduled-jobs'),
            'done'  => \Portal\Core\ScheduledJobTokens::areSetUp($mysqli),
        ];
    }
    // Asked of the same list the Backups page shows. An unfinished folder is
    // listed there too and is not a backup, hence `complete`.
    $hasBackup = false;
    foreach ((new \Portal\Core\DbBackup($mysqli))->listSnapshots() as $snapshot) {
        if ($snapshot['complete'] === true) {
            $hasBackup = true;
            break;
        }
    }
    $firstRunSteps['test_backup'] = [
        'label' => 'Run a test backup',
        'href'  => Site::url('admin/maintenance/backup'),
        'done'  => $hasBackup,
    ];
    // Done once an invitation has been made here, or somebody other than the
    // installing administrator has a working account.
    $invited = false;
    try {
        $invStmt = $mysqli->prepare(
            'SELECT (EXISTS (SELECT 1 FROM `tblInvitation` WHERE `siteID` = ?)) AS `anyInvite`, '
            . '(SELECT COUNT(*) FROM `tblUsers` WHERE `isActive` = 1) AS `activeAccounts`'
        );
        $invStmt->bind_param('i', $siteId);
        $invStmt->execute();
        $invRow = $invStmt->get_result()->fetch_assoc();
        $invStmt->close();
        $invited = (int) ($invRow['anyInvite'] ?? 0) === 1 || (int) ($invRow['activeAccounts'] ?? 0) > 1;
    } catch (\Throwable $e) {
        // Not ticked is the honest answer when it could not be asked.
    }
    $firstRunSteps['invite_users'] = [
        'label' => 'Invite your first people',
        'href'  => Site::url('invites/new'),
        'done'  => $invited,
    ];
    $firstRunSteps['first_announcement'] = [
        'label' => 'Post your first announcement',
        'href'  => Site::url('announcements/manage'),
        'done'  => (string) ($SETTINGS['portal']['first_run']['steps']['first_announcement'] ?? '0') === '1'
                || count($pinnedAnnouncements) > 0,
    ];
    if (count(array_filter($firstRunSteps, static fn (array $step): bool => $step['done'] === false)) === 0) {
        $showFirstRun = false;
    }
}

// 🎯 While the checklist is on screen the welcome tour does not start by
//    itself (tours/api/active.php reads this), and the checklist offers it
//    as a button instead, to somebody who has not taken it yet.
// 👋 The welcome card (#1263 F14): for a member in their first 30 days in THIS organisation, and
//    never in the same place as the administrator's set-up panel. It stores nothing: "Hide this"
//    is remembered by the browser alone (like the theme), so there is no record for an erasure
//    to reach. A failed read means no card.
$showWelcome = false;
if ($showFirstRun === false && $userId > 0) {
    try {
        $welcomeStmt = $mysqli->prepare(
            'SELECT 1 FROM `tblUserSites` WHERE `userID` = ? AND `siteID` = ? AND `isActive` = 1 '
            . 'AND `joinedAt` >= (UTC_TIMESTAMP() - INTERVAL 30 DAY) LIMIT 1'
        );
        $welcomeStmt->bind_param('ii', $userId, $siteId);
        $welcomeStmt->execute();
        $showWelcome = $welcomeStmt->get_result()->fetch_assoc() !== null;
        $welcomeStmt->close();
    } catch (\Throwable $e) {
        $showWelcome = false;
    }
}
$supportEmail = trim((string) ($SETTINGS['portal']['support']['email'] ?? ''));

$offerTour = false;
if ($showFirstRun === true) {
    $_SESSION['first_run_showing'] = $siteId;
    if ((string) ($SETTINGS['portal']['tours']['welcome_active'] ?? '1') === '1') {
        try {
            $tourStmt = $mysqli->prepare(
                'SELECT 1 FROM `tblTours` `t` WHERE `t`.`tourKey` = \'welcome\' AND `t`.`isActive` = 1 '
                . 'AND NOT EXISTS (SELECT 1 FROM `tblUserTours` `ut` WHERE `ut`.`tourID` = `t`.`tourID` AND `ut`.`userID` = ?) LIMIT 1'
            );
            $tourStmt->bind_param('i', $userId);
            $tourStmt->execute();
            $offerTour = $tourStmt->get_result()->fetch_assoc() !== null;
            $tourStmt->close();
        } catch (\Throwable $e) {
            // No button is the right answer when it could not be asked.
        }
    }
} else {
    unset($_SESSION['first_run_showing']);
}
?>
<?php if ($flashMsg !== ''): ?>
<div class="alert alert-<?php echo $flashType; ?>" role="status"><?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>
<?php if ($showFirstRun === true): ?>
<div class="card border-primary mb-4 portal-first-run">
    <div class="card-body">
        <div class="d-flex justify-content-between align-items-start mb-2">
            <div>
                <h2 class="h5 mb-1"><i class="fa-solid fa-wand-magic-sparkles me-1 text-primary" aria-hidden="true"></i> Get your portal ready</h2>
                <p class="text-muted small mb-0">A short setup checklist — work through these to make your portal ready for users.</p>
            </div>
            <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/settings/dismiss-first-run'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(\Portal\Core\Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <button type="submit" class="btn btn-sm btn-link text-muted">Dismiss</button>
            </form>
        </div>
        <ul class="list-unstyled mb-0">
            <?php foreach ($firstRunSteps as $step): ?>
                <li class="py-1">
                    <?php if ($step['done']): ?>
                        <i class="fa-solid fa-check-circle text-success me-1" aria-hidden="true"></i>
                        <span class="visually-hidden"><?php echo htmlspecialchars(t('dashboard.step_done'), ENT_QUOTES, 'UTF-8'); ?></span>
                        <s class="text-muted"><?php echo htmlspecialchars($step['label'], ENT_QUOTES, 'UTF-8'); ?></s>
                    <?php else: ?>
                        <i class="fa-regular fa-circle text-muted me-1" aria-hidden="true"></i>
                        <span class="visually-hidden"><?php echo htmlspecialchars(t('dashboard.step_todo'), ENT_QUOTES, 'UTF-8'); ?></span>
                        <a href="<?php echo htmlspecialchars($step['href'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($step['label'], ENT_QUOTES, 'UTF-8'); ?></a>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($offerTour === true): ?>
        <button type="button" class="btn btn-sm btn-outline-primary mt-2" id="portal-take-tour">
            <i class="fa-solid fa-route me-1" aria-hidden="true"></i>Take the tour
        </button>
        <script nonce="<?php echo htmlspecialchars(App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
        document.getElementById('portal-take-tour').addEventListener('click', function () {
            if (!window.Portal || !window.Portal.Tour || typeof window.Portal.url !== 'function') { return; }
            fetch(window.Portal.url('api/tours/active') + '?take=1', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (json) {
                    if (json && json.data) { window.Portal.Tour.start(json.data); }
                })
                .catch(function () { /* tours are not critical */ });
        });
        </script>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<?php if ($showComingUp === true): ?>
<section class="mb-4" aria-labelledby="portal-coming-up-heading" data-coming-up>
    <div class="d-flex justify-content-between align-items-baseline mb-2">
        <h2 class="h5 mb-0" id="portal-coming-up-heading"><i class="fa-solid fa-calendar-day me-2" aria-hidden="true"></i>What&rsquo;s coming up</h2>
        <a class="small" href="<?php echo htmlspecialchars(Site::url('calendar'), ENT_QUOTES, 'UTF-8'); ?>">Open the calendar</a>
    </div>
    <?php if ($comingUp === null): ?>
        <p class="text-muted mb-0">The next events could not be read just now. The calendar may still have them.</p>
    <?php elseif (count($comingUp) === 0): ?>
        <p class="text-muted mb-0">Nothing is coming up yet.</p>
    <?php else: ?>
        <div class="row g-3">
        <?php foreach ($comingUp as $up): ?>
            <div class="col-12 col-lg-4">
                <div class="card h-100" data-coming-up-event="<?php echo (int) $up['eventID']; ?>">
                    <div class="card-body d-flex flex-column">
                        <h3 class="h6 mb-1 text-break">
                            <a href="<?php echo htmlspecialchars(Site::url('calendar/event') . '?slug=' . urlencode((string) $up['eventSlug']), ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none"><?php echo htmlspecialchars((string) $up['eventName'], ENT_QUOTES, 'UTF-8'); ?></a>
                        </h3>
                        <p class="small text-muted mb-1">
                            <i class="fa-regular fa-clock me-1" aria-hidden="true"></i><?php echo htmlspecialchars(I18n::eventSpanWords((string) $up['startDateTime'], $up['endDateTime'] !== null ? (string) $up['endDateTime'] : null, (int) $up['isAllDay'] === 1), ENT_QUOTES, 'UTF-8'); ?>
                        </p>
                        <?php if ((string) ($up['locationName'] ?? '') !== ''): ?>
                        <p class="small text-muted mb-1 text-break">
                            <i class="fa-solid fa-location-dot me-1" aria-hidden="true"></i><?php echo htmlspecialchars((string) $up['locationName'], ENT_QUOTES, 'UTF-8'); ?>
                        </p>
                        <?php endif; ?>
                        <div class="mt-auto pt-2">
                        <?php if ($up['register'] === true): ?>
                            <a class="btn btn-primary w-100" data-coming-up-register href="<?php echo htmlspecialchars(Site::url('calendar/event/register') . '?slug=' . urlencode((string) $up['eventSlug']), ENT_QUOTES, 'UTF-8'); ?>">Register</a>
                        <?php else: ?>
                            <?php
                            $isGoing  = $up['mine'] === 'going';
                            $isNot    = $up['mine'] === 'not_going';
                            $goingOff = $up['full'] === true && $isGoing === false;
                            ?>
                            <form method="post" action="<?php echo htmlspecialchars(Site::url('calendar/rsvp'), ENT_QUOTES, 'UTF-8'); ?>" data-coming-up-rsvp>
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(\Portal\Core\Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="eventID" value="<?php echo (int) $up['eventID']; ?>">
                                <input type="hidden" name="slug" value="<?php echo htmlspecialchars((string) $up['eventSlug'], ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="back" value="home">
                                <div class="d-flex gap-2">
                                    <button type="submit" name="response" value="going" class="btn flex-fill <?php echo $isGoing === true ? 'btn-success' : 'btn-outline-success'; ?>" aria-pressed="<?php echo $isGoing === true ? 'true' : 'false'; ?>"<?php echo $goingOff === true ? ' disabled' : ''; ?>>
                                        <i class="fa-solid fa-check me-1" aria-hidden="true"></i>Going
                                    </button>
                                    <button type="submit" name="response" value="not_going" class="btn flex-fill <?php echo $isNot === true ? 'btn-secondary' : 'btn-outline-secondary'; ?>" aria-pressed="<?php echo $isNot === true ? 'true' : 'false'; ?>">
                                        <i class="fa-solid fa-xmark me-1" aria-hidden="true"></i>Can&rsquo;t go
                                    </button>
                                </div>
                                <?php if ($goingOff === true): ?>
                                <p class="small text-muted mt-1 mb-0">This event is full.</p>
                                <?php elseif ($up['mine'] === 'maybe'): ?>
                                <p class="small text-muted mt-1 mb-0">You answered Maybe.</p>
                                <?php endif; ?>
                            </form>
                        <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
        </div>
        <?php
        // 📜 The data licences' credit for any public holiday listed above.
        echo \Portal\Core\HolidayEventFacts::creditHtml(
            \Portal\Core\HolidayEventFacts::creditForFeeds($mysqli, $siteId, array_column($comingUp, 'externalFeedID'))
        );
        ?>
    <?php endif; ?>
</section>
<?php endif; ?>

<!-- 📢 The latest notice -->
<?php if (count($notices) > 0 || $noticeLink !== null): ?>
<section class="mb-4" aria-labelledby="portal-notice-heading" data-latest-notice>
    <div class="d-flex justify-content-between align-items-baseline mb-2">
        <h2 class="h5 mb-0" id="portal-notice-heading"><i class="fa-solid fa-bullhorn me-2" aria-hidden="true"></i>Latest notice</h2>
        <?php if ($noticeLink !== null): ?>
        <a class="small" href="<?php echo htmlspecialchars($noticeLink['url'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($noticeLink['label'], ENT_QUOTES, 'UTF-8'); ?></a>
        <?php endif; ?>
    </div>
    <?php if (count($notices) === 0): ?>
        <p class="text-muted mb-0">No notices at the moment.</p>
    <?php endif; ?>
    <?php foreach ($notices as $pAnn): ?>
        <?php
        $pColors = ['urgent' => 'danger', 'important' => 'warning', 'normal' => 'info'];
        $pColor  = $pColors[$pAnn['priority']] ?? 'info';
        ?>
        <div class="alert alert-<?php echo $pColor; ?> d-flex align-items-start mb-2">
            <i class="fa-solid <?php echo count($pinnedAnnouncements) > 0 ? 'fa-thumbtack' : 'fa-bullhorn'; ?> me-2 mt-1" aria-hidden="true"></i>
            <div class="text-break">
                <strong>
                    <a href="<?php echo htmlspecialchars(Site::url('announcements/view'), ENT_QUOTES, 'UTF-8'); ?>?slug=<?php echo htmlspecialchars(urlencode($pAnn['slug']), ENT_QUOTES, 'UTF-8'); ?>" class="alert-link text-decoration-none">
                        <?php echo htmlspecialchars($pAnn['title'], ENT_QUOTES, 'UTF-8'); ?>
                    </a>
                </strong>
                <span class="d-block small">
                    <?php echo htmlspecialchars(\Portal\Core\Markdown::excerpt((string) $pAnn['body'], 120), ENT_QUOTES, 'UTF-8'); ?>
                </span>
            </div>
        </div>
    <?php endforeach; ?>
</section>
<?php endif; ?>

<?php if (count($noticesSoon) > 0): ?>
<!-- 📌 Coming up on the noticeboard (#1257) -->
<section class="mb-4" aria-labelledby="portal-noticeboard-soon-heading" data-noticeboard-coming-up>
    <h2 class="h5 mb-2" id="portal-noticeboard-soon-heading"><i class="fa-solid fa-thumbtack me-2" aria-hidden="true"></i>Coming up on the noticeboard</h2>
    <ul class="list-group">
    <?php foreach ($noticesSoon as $soon): ?>
        <li class="list-group-item d-flex flex-wrap justify-content-between gap-2">
            <a class="text-break" href="<?php echo htmlspecialchars(Site::url('noticeboard') . '?board=' . (int) $soon['boardID'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($soon['title'], ENT_QUOTES, 'UTF-8'); ?></a>
            <span class="text-muted small"><?php echo htmlspecialchars($soon['when'], ENT_QUOTES, 'UTF-8'); ?></span>
        </li>
    <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?php if ($showWelcome === true): ?>
<?php // 👋 Welcome card (#1263 F14). Hidden by portal.js when this browser has already hidden it. ?>
<section class="card border-info mb-4" data-portal-welcome aria-labelledby="portalWelcomeHeading">
    <div class="card-body d-flex flex-wrap gap-3 justify-content-between align-items-start">
        <div>
            <h2 class="h5" id="portalWelcomeHeading"><?php echo htmlspecialchars(t('dashboard.welcome_title'), ENT_QUOTES, 'UTF-8'); ?></h2>
            <p class="mb-2"><?php echo htmlspecialchars(t('dashboard.welcome_text'), ENT_QUOTES, 'UTF-8'); ?></p>
            <ul class="mb-0">
                <li><a href="<?php echo htmlspecialchars(Site::url('help/getting-started'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(t('dashboard.welcome_getting_started'), ENT_QUOTES, 'UTF-8'); ?></a></li>
                <li><a href="<?php echo htmlspecialchars(Site::url('account'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(t('nav.my_account'), ENT_QUOTES, 'UTF-8'); ?></a></li>
                <li><a href="<?php echo htmlspecialchars(Site::url('account/notifications'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(t('nav.notification_preferences'), ENT_QUOTES, 'UTF-8'); ?></a></li>
            </ul>
        </div>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-portal-welcome-hide><?php echo htmlspecialchars(t('dashboard.welcome_hide'), ENT_QUOTES, 'UTF-8'); ?></button>
    </div>
</section>
<?php endif; ?>

<?php if (count($apps) === 0): ?>
<?php // 📭 Nothing switched on for this person (#1263 F15): say so and say who to ask, not a blank page. ?>
<div class="card mb-4" data-portal-no-apps>
    <div class="card-body">
        <h2 class="h5"><?php echo htmlspecialchars(t('dashboard.no_apps_title'), ENT_QUOTES, 'UTF-8'); ?></h2>
        <p class="mb-2">
            <?php echo htmlspecialchars(t('dashboard.no_apps_text'), ENT_QUOTES, 'UTF-8'); ?>
            <?php // Only an address that is really one becomes a link, as the footer does. ?>
            <?php if ($supportEmail !== '' && filter_var($supportEmail, FILTER_VALIDATE_EMAIL) !== false): ?>
                <?php echo htmlspecialchars(t('dashboard.no_apps_ask'), ENT_QUOTES, 'UTF-8'); ?>
                <a href="mailto:<?php echo htmlspecialchars($supportEmail, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($supportEmail, ENT_QUOTES, 'UTF-8'); ?></a>.
            <?php else: ?>
                <?php echo htmlspecialchars(t('dashboard.no_apps_ask_admin'), ENT_QUOTES, 'UTF-8'); ?>
            <?php endif; ?>
        </p>
        <a href="<?php echo htmlspecialchars(Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-sm btn-outline-primary"><?php echo htmlspecialchars(t('nav.help_centre'), ENT_QUOTES, 'UTF-8'); ?></a>
    </div>
</div>
<?php endif; ?>

<!-- 🎴 App Cards Grid -->
<?php // 📑 A heading for the grid, hidden from sight but there for a screen reader's heading list (#1263 F7). ?>
<h2 class="visually-hidden"><?php echo htmlspecialchars(t('dashboard.your_apps'), ENT_QUOTES, 'UTF-8'); ?></h2>
<div class="row g-4">
    <?php foreach ($apps as $app): ?>
        <div class="col-6 col-sm-6 col-md-4 col-lg-3">
            <a href="<?php echo htmlspecialchars($app['url'], ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none text-reset">
                <div class="card app-card h-100 shadow-sm" style="border-top:4px solid <?php echo htmlspecialchars($app['color'], ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="card-body text-center">
                        <?php
                        // 🖼️ AN APP'S ICON IS AN ICON FONT'S CLASS NAME ("fa-solid fa-receipt"):
                        //    that is what the registry and every seeded displayIcon setting hold.
                        //    This line used to write it into <img src="/assets/images/…">, so a
                        //    browser asked for a picture called "fa-solid fa-receipt" for every
                        //    card: 15 "not found" answers on each visit to the first page a new
                        //    customer sees (found 13 October 2026).
                        //
                        //    An <img> is drawn only for a REAL picture: a plain file name (no
                        //    folder in it) that exists under assets/images in the web folder.
                        //    A name that looks like a picture but is not there gets the generic
                        //    icon, never a broken picture.
                        //
                        //
                        //    THE PICTURE'S ADDRESS IS WRITTEN BARE, NOT BUILT BY Site::url(),
                        //    as header.php writes its files' addresses. A real file is answered
                        //    by the web server itself, and has no organisation's part: where
                        //    organisations are told apart by the first part of the address,
                        //    Site::url() would add that part and the picture would be "not
                        //    found". (For a few hours on 13 October 2026 it was built by
                        //    Site::url(); no app had a picture for an icon, so nothing broke.)
                        //
                        //    NO "address-check: allow" MARKER ON THE LINE, on purpose. The check
                        //    (tools/audit-checks/check_site_aware_addresses.py) already takes an
                        //    address under a real folder of the web folder for the web server's
                        //    own, and calls a marker on such a line an error ("an allow marker
                        //    on a line where nothing is found"; tried on 13 October 2026).
                        $iconName      = (string) $app['icon'];
                        $iconLooksFile = preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*\.(svg|png|gif|webp|jpe?g)$/i', $iconName) === 1;
                        $iconIsPicture = $iconLooksFile === true && is_file(
                            PORTAL_WEBROOT . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'images' . DIRECTORY_SEPARATOR . $iconName
                        ) === true;
                        $iconAddress   = '/assets/images/' . $iconName;
                        ?>
                        <?php if ($iconIsPicture === true): ?>
                            <img src="<?php echo htmlspecialchars($iconAddress, ENT_QUOTES, 'UTF-8'); ?>" alt="" width="48" class="mb-3">
                        <?php else: ?>
                            <div class="mb-3" style="color:<?php echo htmlspecialchars($app['color'], ENT_QUOTES, 'UTF-8'); ?>">
                                <i class="<?php echo htmlspecialchars($iconLooksFile === true ? 'fa-solid fa-cube' : $iconName, ENT_QUOTES, 'UTF-8'); ?> fa-2x" aria-hidden="true"></i>
                            </div>
                        <?php endif; ?>
                        <h3 class="h5 card-title mb-0"><?php echo htmlspecialchars($app['name'], ENT_QUOTES, 'UTF-8'); ?></h3>
                        <?php if ($app['description'] !== ''): ?>
                        <p class="small text-secondary mt-2 mb-0" data-app-description><?php echo htmlspecialchars($app['description'], ENT_QUOTES, 'UTF-8'); ?></p>
                        <?php endif; ?>
                    </div>
                </div>
            </a>
        </div>
    <?php endforeach; ?>
</div>

<!-- 📊 Stat Widgets -->
<?php if (count($widgets) > 0): ?>
<div class="row g-3 mt-4 mb-4">
    <?php foreach ($widgets as $w): ?>
        <div class="col-6 col-md-3">
            <a href="<?php echo htmlspecialchars($w['url'], ENT_QUOTES, 'UTF-8'); ?>" class="text-decoration-none">
                <div class="card border-<?php echo htmlspecialchars($w['color'], ENT_QUOTES, 'UTF-8'); ?> h-100">
                    <div class="card-body py-3 d-flex align-items-center">
                        <div class="me-3 text-<?php echo htmlspecialchars($w['color'], ENT_QUOTES, 'UTF-8'); ?>">
                            <i class="<?php echo htmlspecialchars($w['icon'], ENT_QUOTES, 'UTF-8'); ?> fa-2x" aria-hidden="true"></i>
                        </div>
                        <div>
                            <div class="h4 mb-0 fw-bold"><?php echo (int) $w['value']; ?></div>
                            <small class="text-muted"><?php echo htmlspecialchars($w['label'], ENT_QUOTES, 'UTF-8'); ?></small>
                        </div>
                    </div>
                </div>
            </a>
        </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php
// 📄 Include shared footer template (close container, footer bar, JS, debug panel)
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
