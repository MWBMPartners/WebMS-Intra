<?php
// Path: public_html/settings/index.php
/**
 * -----------------------------------------------------------------------------
 * Settings Admin UI ⚙️
 * -----------------------------------------------------------------------------
 * Allows Admin / Global Admin users to view and edit portal & app settings
 * stored in tblSettings. Settings are grouped by their dot-notation prefix
 * (e.g. site.*, auth.*, expenses.*). Features:
 *   - Grouped accordion display by setting prefix
 *   - Secrets (rows whose isSensitive mark is on) are NEVER shown: the page
 *     says whether one is set, and lets it be replaced or removed (#597)
 *   - Add new settings via modal
 *   - Delete settings (root admin only)
 *   - Search/filter settings
 *   - A "Changed" mark and the shipped value beside a setting that no longer
 *     holds what it shipped with, and "Go back" (a global administrator only):
 *     see "SHIPPED VALUES" below (A19, #1263)
 *   - Flash messages for success/error feedback
 *
 * SECRETS ARE NEVER SHOWN (#597, 12 October 2026)
 *   WHAT WAS HERE: a global administrator had an "eye" button beside each
 *   secret, and the stored text was already in the page behind it. That text
 *   was the scramble for a properly stored secret, and the REAL value for any
 *   secret the old edit box had stored unprotected.
 *   NOW a secret's value is not put into the page in any form: not in the
 *   list, not in the edit box, not in an attribute for a script to read. Every
 *   value that may appear goes through $shownValue below, which is empty for
 *   a secret. Please keep it that way: a value printed "only for a global
 *   administrator" is still in the page source, the browser's cache and any
 *   screen share.
 *   WHAT AN ADMINISTRATOR SEES INSTEAD: "Not set", "Set", or "Set, but needs
 *   entering again" (stored as readable text, or encrypted with a key file
 *   that has since changed), with a notice at the top naming every setting in
 *   that last state. The page cannot tell those two causes apart, so the
 *   notice describes both and says nothing that is true of only one. An
 *   administrator of ONE organisation is told nothing at all about an
 *   installation-wide secret, not even whether it is set.
 *
 * SHIPPED VALUES (A19, #1263)
 *   web/_core/data/settings-defaults.php is GENERATED from the seeds in the
 *   install script (tools/settings-defaults-generate.py; a hard check fails
 *   when it is stale). It holds no secret, and this page never compares or
 *   shows one: a row whose mark says secret is skipped, so is any key the
 *   file does not name. "Go back" is a second action on the DELETE path, not
 *   a path of its own: every refusal the delete makes (each family that has a
 *   page of its own, the row rules) therefore applies to it unchanged, which
 *   is the point. What it adds is below, beside the delete.
 *
 * @package   Portal\Settings
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.6.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Captcha;
use Portal\Core\GivingRetention;
use Portal\Core\Logger;
use Portal\Core\MailRoutes;
use Portal\Core\Router;
use Portal\Core\SecretSettings;
use Portal\Core\SettingLabels;
use Portal\Core\SettingSchema;
use Portal\Core\SettingsAccess;
use Portal\Core\SettingsRowRule;
use Portal\Core\Site;

// 📌 Page metadata for the template system
$pageTitle   = 'Settings';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Settings' => ''];

// 🏠 ONE canonical address for this page, whichever way it was reached (#823).
//
//    This file answers TWO addresses: `settings` and `admin/settings` are both
//    seeded in tblRoutes and both point here. head-meta.php builds the
//    canonical address and og:url from the request path unless a page names
//    its own, so until #823 this one page told search engines and preview
//    cards it had two "one true addresses".
//
//    `settings` is the one chosen because it is the one the portal itself
//    sends people to, measured on 9 November 2026 rather than assumed:
//      - the menu on every page (`_core/templates/nav.php`) links
//        `Site::url('settings')`, and nowhere links the other;
//      - every redirect in this page's own save handler (`settings/save.php`,
//        43 of them) lands on `Site::url('settings')`, so this is the address
//        in the address bar after every save.
//    `admin/settings` IS linked too — from 18 files, mostly the admin area's
//    own breadcrumbs and help text — so it keeps working and is NOT being
//    retired; it simply is not the address this page calls its own. Count
//    with: grep -rnoE "url(ForScript)?\(\s*'(admin/)?settings'" web
//
//    A clean route, no `.php`, no leading slash — head-meta.php hands it to
//    PortalAddress::absolute(), which adds the organisation's part itself
//    (#536: never join two built addresses).
$pageCanonicalPath = 'settings';

// 🛡️ Admin access check (Router handles isProtected login enforcement)
if (App::isAdmin() === false) {
    // 🤝 Somebody who has been handed a topic page (#1240). They are shown the
    //    topic pages and nothing else in this file: not Advanced, not the
    //    delete below, whatever their request asks for. _topics.php refuses a
    //    topic they were not handed.
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && SettingsAccess::handedToViewer() !== []) {
        $askedTopic = is_string($_GET['topic'] ?? null) === true ? $_GET['topic'] : '';
        require __DIR__ . DIRECTORY_SEPARATOR . '_topics.php';
        return;
    }
    Router::renderError(403);
    return;
}

// 🛡️ Global administrator? App::isRootAdmin() is the one place that decides.
//    For a short while this line ALSO read the flag straight off App::user()
//    and converted it to a whole number. That was a stop-gap: App::isRootAdmin()
//    used to compare with the text '1' while the database hands back the whole
//    number 1, so it was false for every real global administrator, and nobody
//    could delete a setting here. (It also decided who saw a secret's stored
//    text; nobody does now. See "SECRETS ARE NEVER SHOWN" in the header.)
//    App.php now accepts both forms (App::flagIsOn()), so the extra check was
//    removed. Please do not put it back; the full note is beside the same line
//    in web/_apps/settings/save.php.
$isRoot = App::isRootAdmin();

// 📦 The value each setting shipped with (generated; no secret in it). A page
//    that cannot read it simply shows no "Changed" mark and offers no "Go back".
$shippedValues = [];
$shippedFile   = PORTAL_CORE . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'settings-defaults.php';
if (is_file($shippedFile) === true) {
    $shippedLoaded = require $shippedFile;
    if (is_array($shippedLoaded) === true) {
        $shippedValues = $shippedLoaded;
    }
    unset($shippedLoaded);
}

// ↩️ "Go back" travels the DELETE path (A19). It is told apart only here, so
//    that every refusal below — each family of settings that has a page of its
//    own, the row rules, the secret rule — applies to it with no second copy
//    to keep in step. The action is then read as 'delete', and the place that
//    removes the row asks $goBackToShipped before it does.
$goBackToShipped = $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'reset';
if ($goBackToShipped === true) {
    $_POST['action'] = 'delete';
}

// -----------------------------------------------------------------------------
// 🗑️ Handle delete action (POST, root admin only)
// -----------------------------------------------------------------------------
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        $_SESSION['flash_msg']  = 'Invalid or expired form token. Please try again.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('settings'));
        exit();
    }
    // 🧭 Deleting belongs to the Advanced view (#1240): come back to it.
    $_SESSION['settings_last_view'] = 'advanced';
    // -------------------------------------------------------------------------
    // 🚧 THE REFUSALS THAT MATCH THE SAVE HANDLER
    // -------------------------------------------------------------------------
    // Deleting a setting has always been reserved for a global administrator
    // on this page, so the rules below are already satisfied by that gate
    // alone: portal-wide rows, "public" and "public." names, and stored names
    // outside the safe characters. They are still written out, for two
    // reasons.
    //
    // First, the message. "Only root admins can delete settings" tells an
    // administrator nothing about WHY this particular row is different from
    // the rows they are allowed to change on the same screen. Saying that the
    // row is portal-wide, or that it controls the public website, is the
    // difference between an administrator who understands the rule and one
    // who thinks the portal is broken.
    //
    // Second, and more important: if anybody ever widens the gate below from
    // "global administrator" to "any administrator", these two checks are
    // what keeps the rule true. Deleting a portal-wide row is not a smaller
    // act than editing one — it removes the value every other organisation on
    // the installation was reading.
    //
    // Deliberately NOT done here: telling somebody a row exists that they
    // could not otherwise see. The lookup is scoped exactly like the delete,
    // so a row belonging to another organisation reads as "not found".
    $deleteId     = (int) ($_POST['settingID'] ?? 0);
    $deleteSiteId = Site::id();

    // 🔒 The giving-records rule cannot be deleted here by ANYBODY, a global
    //    administrator included (roll-out package A2b). Deleting an
    //    organisation's own "hold" row switches its hold off; deleting its
    //    year-end row moves every keep-until date. Either can put kept donor
    //    records past their date with no warning, and the next retention run
    //    then clears names for good. The rule is changed at Admin, Giving
    //    records, which checks for exactly that. Looked up for everybody, so
    //    it sits before the global-administrator branch below.
    if ($deleteId > 0) {
        $lockedKey = null;
        $lookup    = $mysqli->prepare('SELECT settingKey FROM tblSettings WHERE settingID = ? AND (siteID = ? OR siteID IS NULL) LIMIT 1');
        if ($lookup !== false) {
            $lookup->bind_param('ii', $deleteId, $deleteSiteId);
            $lookup->execute();
            $lockedKey = $lookup->get_result()->fetch_assoc();
            $lookup->close();
        }
        // 🔐 D-289: removing a backup setting changes the schedule or the off-site destination too, so it asks for the
        //    same recent sign-in as the backup pages (SelfServicePassword::isBackupSettingKey()).
        if ($lockedKey !== null
            && \Portal\Core\SelfServicePassword::isBackupSettingKey((string) $lockedKey['settingKey']) === true
            && \Portal\Core\SelfServicePassword::recentlyProvedThemselves((int) ($_SESSION['user_id'] ?? 0)) === false
        ) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is a backup setting and needs a recent sign-in',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\SelfServicePassword::MSG_SENSITIVE_NEEDS_SIGN_IN . ' Nothing has been deleted.';
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }
        // 🔐 D-289: removing a backup setting changes the schedule or the off-site destination too, so it asks for the
        //    same recent sign-in as the backup pages (SelfServicePassword::isBackupSettingKey()).
        if ($lockedKey !== null
            && \Portal\Core\SelfServicePassword::isBackupSettingKey((string) $lockedKey['settingKey']) === true
            && \Portal\Core\SelfServicePassword::recentlyProvedThemselves((int) ($_SESSION['user_id'] ?? 0)) === false
        ) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is a backup setting and needs a recent sign-in',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\SelfServicePassword::MSG_SENSITIVE_NEEDS_SIGN_IN . ' Nothing has been deleted.';
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }
        // 🔑 #836: asked of GivingRetention::lockedInGeneralEditor(), the same
        //    method the save handler asks, rather than a copy of its prefix
        //    test kept here. `false` for "the installation's row" on purpose:
        //    that method's one exception (a global administrator may CHANGE
        //    the installation-wide hold) is an exception for changing it, and
        //    deleting the hold switches it off, so no delete is ever the
        //    exception. With `false` it answers exactly what the old prefix
        //    test answered: every `giving.retention.` row, for everybody.
        if ($lockedKey !== null && GivingRetention::lockedInGeneralEditor((string) $lockedKey['settingKey'], false, $isRoot) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is part of the giving-records rule and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = GivingRetention::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }

        // 🔒 Nor can the two settings that decide how organisations are told
        //    apart be deleted here (#502), by anybody, a global administrator
        //    included. See Site::lockedInGeneralEditor().
        //
        //    WHAT WAS WRONG. The save handler refused to CHANGE them, but
        //    this delete did not ask. A global administrator could delete
        //    the portal-wide "multisite.enabled" row, and multi-organisation
        //    went off at once: every member of every organisation was in the
        //    default organisation, and the members-only gate was off (ran on
        //    12 October 2026). Deleting "multisite.detectionMode" dropped an
        //    installation using own addresses into sign-in session mode. So
        //    Site::LOCKED_MESSAGE, "It can only be changed at…", was untrue.
        //
        //    It uses the row looked up just above, so a row belonging to
        //    another organisation still reads as "not found" further down.
        // 🔒 Nor the copied-in events rule (#493 P1, round 7): deleting it
        //    here would skip the re-work its own card runs. What the reader
        //    falls to then depends on the row: an installation's row missing
        //    reads as the stricter rule, but an organisation's row missing
        //    means "follow the installation", which may be the looser one.
        if ($lockedKey !== null && \Portal\Core\PublicWebsite::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is changed only on '
                . (string) (\Portal\Core\PublicWebsite::lockedPageFor((string) $lockedKey['settingKey'])['name'] ?? '')
                . ' and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\PublicWebsite::lockedMessageFor((string) $lockedKey['settingKey']);
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }
        // 🔒 The foyer screen's two settings (#493 P2b): deleting an organisation's
        //    row here would quietly fall back to the installation's default.
        if ($lockedKey !== null && \Portal\Core\NoticeboardFoyer::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is changed only on Noticeboard, Foyer screen and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\NoticeboardFoyer::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }
        // 💷 The currency (#966): deleting an organisation's row here would switch
        //    it to the installation's currency, and deleting the installation's
        //    would leave every organisation following it with none, with nobody
        //    told. Changed only at Admin, Settings, Organisation (#991: the
        //    installation's on that page's installation card). (This comment
        //    used to speak of a "check for money recorded"; D-139 replaced that
        //    lock with a currency kept on every record.)
        if ($lockedKey !== null && \Portal\Core\Currency::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is the currency and can only be changed on the organisation settings page',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\Currency::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }
        // ⛪ The denomination and day of worship (D-294): deleting the row here
        //    would skip the page that explains nothing already added is removed.
        if ($lockedKey !== null && \Portal\Core\Denominations::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is changed only at Admin, Settings, Denomination',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\Denominations::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }
        // ✝️ The Catholic liturgical calendar (D-299): withheld only on its own page.
        if ($lockedKey !== null && \Portal\Core\LiturgicalCalendar::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is a Catholic calendar setting and can only be changed at Admin, Calendar',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\LiturgicalCalendar::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }
        // ⛪ The church organisation list (D-298): deleting a row here would change what
        //    is switched on or withheld without the page that explains it.
        if ($lockedKey !== null && \Portal\Core\ChurchList::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is a church organisation list setting and can only be changed at Admin, Integrations',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\ChurchList::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }
        // 🇬🇧 The UK government services settings (D-291): deleting one here would change
        //    what is switched on or withheld without the page that explains it.
        if ($lockedKey !== null && \Portal\Core\UkGovServices::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is a UK government services setting and can only be changed at Admin, Integrations, UK government services',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\UkGovServices::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }
        // 💱 The exchange-rate switch (#993): deleting it here would leave the
        //    fetch with no row, which reads as off. Changed only at Admin,
        //    Exchange rates.
        if ($lockedKey !== null && \Portal\Core\ExchangeRates::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is an exchange-rate setting and can only be changed at Admin, Exchange rates',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\ExchangeRates::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }
        // 🔑 The two sign-in group settings (SsoGroupRoles): set only on the Sign-in groups page.
        if ($lockedKey !== null && \Portal\Core\SsoGroupRoles::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is a sign-in groups setting and can only be changed at Admin, Integrations, Sign-in groups',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\SsoGroupRoles::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }
        // 🌍 The country (#967): deleting the installation's row here would leave
        //    every organisation following it with no country, and an
        //    organisation's own with no check at all. Changed only at Admin,
        //    Settings, Organisation (Countries::lockedInGeneralEditor()).
        if ($lockedKey !== null && \Portal\Core\Countries::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is the country and can only be changed on the organisation settings page',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\Countries::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }
        if ($lockedKey !== null && Site::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" decides how organisations are told apart and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = Site::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }

        // 🔒 Nor can the old time-zone setting, or migration 217's mark, be
        //    deleted here (#604), by anybody. Deleting the mark would send
        //    every organisation back to reading "site.timezone", which that
        //    migration removed, so every page would fall to UTC. See
        //    Site::zoneLockedInGeneralEditor().
        if ($lockedKey !== null && Site::zoneLockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '": an organisation\'s time zone is chosen at Admin, Organisations, and this row cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = Site::zoneLockedMessage();
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }

        // 🔒 Nor can the mail server's name or either certificate row be
        //    deleted here (#592), by anybody. The save handler refuses to
        //    change them, and a delete is not a smaller act: with the name's
        //    row gone no SMTP mail can go, and with the certificate rows gone
        //    the e-mail page cannot store a decision. They are changed at
        //    Admin, Integrations, Email. See
        //    MailRoutes::lockedInGeneralEditor(). (Asked here as well as in
        //    the save handler because the two "how organisations are told
        //    apart" rows were once refused there and not here.)
        if ($lockedKey !== null && MailRoutes::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is changed on the e-mail page (Admin, Integrations, Email) and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = MailRoutes::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }

        // 🔒 Nor can the version the database is recorded at be deleted here
        //    (#499), by anybody. With the row gone the installation is one
        //    that "never recorded a version", and such an installation is
        //    never closed for an upgrade at all. See
        //    Maintenance::lockedInGeneralEditor().
        if ($lockedKey !== null && \Portal\Core\Maintenance::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" records the version the database is at and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\Maintenance::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }

        // 🔒 Nor can the reserved-capability list be deleted here (#727), by
        //    anybody. With the row gone every capability becomes re-pointable
        //    by every organisation, which is a decision belonging to whoever
        //    runs the installation — and the two levels may be different
        //    parties (the standing rule of 29 October 2026). The Roles page is
        //    where the list is emptied, with both records written. See
        //    Capabilities::lockedInGeneralEditor().
        if ($lockedKey !== null && \Portal\Core\Capabilities::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" lists the capabilities this installation reserves and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\Capabilities::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }

        // 🧒 #816: nor how long event registrations are kept, nor the
        //    installation's ceiling on it. Deleting the ceiling's row would
        //    remove the ceiling with no check; deleting the installation's
        //    period would drop every organisation following it to 90 days,
        //    which may be above the ceiling; deleting an organisation's own
        //    row is "follow the installation", which the Registrations page
        //    offers and records. See RegistrationRetention::lockedInGeneralEditor().
        if ($lockedKey !== null && \Portal\Core\RegistrationRetention::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is how long event registrations are kept and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\RegistrationRetention::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }

        // 🎙️ #836: nor how long transcripts are kept (#722). The save handler
        //    refused to change or add it, and this delete did not ask, so a
        //    global administrator could delete the installation's row or an
        //    organisation's here: the clear-out then fell back to its built-in
        //    period with nothing on the transcription pages to say a figure had
        //    gone, and no record of who removed it. A delete is not a smaller
        //    act than a change. Its own pages (/admin/settings/transcription and
        //    /admin/transcription) are where it is set and recorded. See
        //    TranscriptRetention::lockedInGeneralEditor().
        //    tools/settings-locks-selftest.php asks this delete about EVERY key
        //    any of these methods locks, so the next method added to the save
        //    handler and not here goes red there.
        // 📜 #932: nor how long the activity log is kept. Deleting the
        //    installation's row would silently move every organisation that
        //    follows it from "never delete" (or any figure) back to a year, and
        //    the next clear-out would act on it. See
        //    ActivityLogRetention::lockedInGeneralEditor().
        if ($lockedKey !== null && \Portal\Core\ActivityLogRetention::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is how long the activity log is kept and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\ActivityLogRetention::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }
        // 🌐 #1019: the same refusal for how long network addresses are kept.
        if ($lockedKey !== null && \Portal\Core\NetworkAddressRetention::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is how long network addresses are kept and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\NetworkAddressRetention::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }
        // 🍪 #934: the same refusal for how long records of privacy-notice and cookie choices are kept.
        if ($lockedKey !== null && \Portal\Core\ConsentRetention::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is how long records of privacy-notice and cookie choices are kept and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\ConsentRetention::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }

        // 🗺️ #1037: nor how long remembered map answers are kept. Deleting the
        //    installation's row would quietly move every organisation that
        //    follows it back to the built-in year. See
        //    GeocodeCacheRetention::lockedInGeneralEditor().
        // 🚧 #989/#992: nor the rota swap limits and the largest online gift.
        //    Deleting the installation's row would quietly move every
        //    organisation that follows it to the built-in figure, with nothing
        //    recorded. See MemberLimits::lockedInGeneralEditor().
        if ($lockedKey !== null && \Portal\Core\MemberLimits::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is a member limit and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\MemberLimits::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }

        if ($lockedKey !== null && \Portal\Core\GeocodeCacheRetention::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is how long remembered map answers are kept and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\GeocodeCacheRetention::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }

        // 🖥️ #1172: nor which program the server runs for local transcription.
        if ($lockedKey !== null && \Portal\Core\Transcription::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" decides which program the server runs and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\Transcription::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }

        if ($lockedKey !== null && \Portal\Core\TranscriptRetention::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" is how long transcripts are kept and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\TranscriptRetention::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }

        // 🛂 #778: nor what outside companies may be sent about a member.
        //    Deleting the INSTALLATION's row would make every service read as
        //    "not allowed" (a missing value is `no`), silently; deleting an
        //    organisation's row is "follow the installation", which its own page
        //    offers and records. See OutsideServices::lockedInGeneralEditor().
        if ($lockedKey !== null && \Portal\Core\OutsideServices::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" decides what outside companies may be sent about a member and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\OutsideServices::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }

        // 🚪 #615, D-102: nor which port numbers a webhook may use. Deleting the
        //    row would quietly put the installation back to standard ports, a
        //    change nobody recorded. See WebhookPorts::lockedInGeneralEditor().
        if ($lockedKey !== null && \Portal\Core\WebhookPorts::lockedInGeneralEditor((string) $lockedKey['settingKey']) === true) {
            Logger::activity(
                'SettingsDeleteRefused',
                'Refused: "' . (string) $lockedKey['settingKey'] . '" decides which port numbers a webhook may use and cannot be deleted here',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = \Portal\Core\WebhookPorts::LOCKED_MESSAGE;
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('settings'));
            exit();
        }
    }

    if ($deleteId > 0 && $isRoot === false) {
        $target = null;
        $lookup = $mysqli->prepare(
            'SELECT settingKey, siteID FROM tblSettings '
            . 'WHERE settingID = ? AND (siteID = ? OR siteID IS NULL) LIMIT 1'
        );
        if ($lookup !== false) {
            $lookup->bind_param('ii', $deleteId, $deleteSiteId);
            $lookup->execute();
            $target = $lookup->get_result()->fetch_assoc();
            $lookup->close();
        }

        if ($target !== null) {
            // 🚧 The row rules, asked of the ONE place that decides them
            //    (#1021): a portal-wide row, a "public" / "public." name in any
            //    letter case, and a stored name outside the safe characters.
            //    The reasons for each, and what was measured, are in
            //    SettingsRowRule. Asked with the name STORED, never one posted.
            $rowRefusal = SettingsRowRule::whyNotChangeable(
                (string) $target['settingKey'],
                $target['siteID'] === null,
                $isRoot
            );
            if ($rowRefusal !== null) {
                $_SESSION['flash_msg']  = SettingsRowRule::refusalWords($rowRefusal, 'delete');
                $_SESSION['flash_type'] = 'danger';
                header('Location: ' . Site::url('settings'));
                exit();
            }
        }
    }

    // ↩️ "Go back" (A19), after every refusal above. A global administrator only
    //    (the gate just below), and never for a secret.
    $goBackWords = '';
    if ($goBackToShipped === true && $isRoot === true && $deleteId > 0) {
        $goRow = null;
        $goStmt = $mysqli->prepare(
            'SELECT `settingKey`, `settingValue`, `isSensitive`, `siteID` FROM `tblSettings` '
            . 'WHERE `settingID` = ? AND (`siteID` = ? OR `siteID` IS NULL) LIMIT 1'
        );
        if ($goStmt !== false) {
            $goStmt->bind_param('ii', $deleteId, $deleteSiteId);
            $goStmt->execute();
            $goRow = $goStmt->get_result()->fetch_assoc();
            $goStmt->close();
        }
        $goBack = static function (string $words, string $type = 'danger'): never {
            $_SESSION['flash_msg']  = $words;
            $_SESSION['flash_type'] = $type;
            header('Location: ' . Site::url('settings'));
            exit();
        };
        if ($goRow === null) {
            $goBack('Nothing was changed. That setting could not be found, or it does not belong to the organisation you are working in.', 'warning');
        }
        $goKey = (string) $goRow['settingKey'];
        // 🔐 A secret is never compared, shown or put back. The mark on the STORED
        //    row decides, and a key the generated file does not name is refused too.
        if (SecretSettings::isMarked($goRow['isSensitive']) === true || isset($shippedValues[$goKey]) === false) {
            Logger::activity('SettingsGoBackRefused', 'Refused: setting ID ' . $deleteId . ' has no shipped value to go back to', $_SESSION['user_id'] ?? null);
            $goBack('Nothing was changed. That setting has no shipped value on record to go back to.');
        }
        if ($goRow['siteID'] !== null) {
            // An organisation's OWN row: going back is removing it, so the
            // organisation follows the installation again. The DELETE below does it.
            $goBackWords = 'Removed this organisation\'s own value; it now follows the installation.';
        } else {
            $shipped = (string) $shippedValues[$goKey];
            if ((string) $goRow['settingValue'] === $shipped) {
                $goBack('Nothing was changed. That setting already holds the value it shipped with.', 'info');
            }
            // The shipped value must still be one the setting can hold (type, range,
            // and what it points at): the same ONE check as a Save.
            $typeProblem = SettingSchema::refusalForRow($mysqli, $deleteId, $goKey, $shipped);
            if ($typeProblem !== '') {
                Logger::activity('SettingsGoBackRefused', 'Refused: the shipped value of setting ID ' . $deleteId . ' is not one it can hold now', $_SESSION['user_id'] ?? null);
                $goBack('Nothing was changed. The value this setting shipped with is no longer accepted: ' . $typeProblem);
            }
            // Written with the row's own rules in the statement, and only while the
            // row still holds what was read (somebody may have changed it a moment ago).
            $currentValue = (string) $goRow['settingValue'];
            $goStmt = $mysqli->prepare(
                'UPDATE `tblSettings` SET `settingValue` = ?, `updatedAt` = NOW() '
                . 'WHERE `settingID` = ? AND `isSensitive` = 0 AND `siteID` IS NULL AND `settingValue` = ? '
                . 'AND ' . SettingsRowRule::nameRuleSql()
            );
            $goFlag = (int) $isRoot;
            $goWritten = 0;
            if ($goStmt !== false) {
                $goStmt->bind_param('sisi', $shipped, $deleteId, $currentValue, $goFlag);
                $goStmt->execute();
                $goWritten = $goStmt->affected_rows;
                $goStmt->close();
            }
            if ($goWritten < 1) {
                $goBack('Nothing was changed. The setting was changed by somebody else a moment ago, so it was left as it is. Look at it again.', 'warning');
            }
            // Numbers only: neither value is written to the record.
            Logger::activity('SettingsGoBack', 'Put setting ID ' . $deleteId . ' back to the value it shipped with', $_SESSION['user_id'] ?? null);
            $goBack('Put "' . SettingLabels::name($goKey) . '" back to the value it shipped with.', 'success');
        }
    }

    if ($isRoot === true) {
        if ($deleteId > 0) {
            // 🔒 THE RULES ARE WRITTEN INTO THE STATEMENT, NOT ONLY CHECKED ABOVE
            //
            //    WHAT WAS WRONG: the refusals above were decided in PHP from a
            //    row read a moment earlier, and the DELETE then ran with only
            //    the organisation scope in it. If the row changed in between,
            //    the delete went ahead on the strength of a check made against
            //    what the row used to be. Nothing was checked afterwards
            //    either: "Setting deleted." was shown even when nothing was.
            //
            //    NOW the statement carries the same rules as the UPDATE in
            //    web/_apps/settings/save.php, using $globalFlag (1 for a global
            //    administrator, 0 for anybody else — worked out from $isRoot,
            //    not written in as 1):
            //      - this organisation's own row is allowed; a portal-wide row
            //        only when $globalFlag is 1;
            //      - when $globalFlag is 0, the name must be made only of A to
            //        Z, digits, full stops, hyphens and underscores, must not
            //        be empty, and must not be "public" or begin "public.", in
            //        any letter case. That text is SettingsRowRule::nameRuleSql(),
            //        the same text the save handler's UPDATE carries (#1021: it
            //        used to be typed out here AND in save.php, under "if one
            //        changes, change both"). WHAT WAS WRONG: this used to test only
            //        LOWER(settingKey) NOT LIKE 'public.%', which misses the
            //        bare name "public" and names the database treats as equal
            //        to a "public." name while LIKE does not (an accent typed as
            //        a separate mark, an invisible character).
            //    Today only a global administrator reaches this line, so both
            //    extra conditions pass. They are in the statement anyway, so
            //    that if the gate around this block is ever widened, the
            //    database still refuses what the refusals above refuse instead
            //    of quietly deleting it.
            //
            //    Then the number of rows actually removed is checked, and zero
            //    is reported as "nothing was deleted", never as success.
            $globalFlag  = (int) $isRoot;
            $rowsDeleted = 0;
            $stmt = $mysqli->prepare(
                'DELETE FROM `tblSettings` '
                . 'WHERE `settingID` = ? '
                . 'AND (`siteID` = ? OR (`siteID` IS NULL AND ? = 1)) '
                . 'AND ' . SettingsRowRule::nameRuleSql()
            );
            if ($stmt !== false) {
                $stmt->bind_param('iiii', $deleteId, $deleteSiteId, $globalFlag, $globalFlag);
                $stmt->execute();
                $rowsDeleted = $stmt->affected_rows;
                $stmt->close();
            }
            if ($rowsDeleted > 0) {
                Logger::activity('SettingsDelete', 'Deleted setting ID ' . $deleteId, $_SESSION['user_id'] ?? null);
                $_SESSION['flash_msg']  = $goBackWords !== '' ? $goBackWords : 'Setting deleted.';
                $_SESSION['flash_type'] = 'success';
            } else {
                $_SESSION['flash_msg']  = 'Nothing was deleted. That setting could not '
                    . 'be found (somebody may have removed it a moment ago), or it does '
                    . 'not belong to the organisation you are working in.';
                $_SESSION['flash_type'] = 'warning';
            }
        }
    } else {
        $_SESSION['flash_msg']  = 'Only a global administrator can delete a '
            . 'setting. An administrator of one organisation can change that '
            . 'organisation\'s own settings, but not remove them.';
        $_SESSION['flash_type'] = 'danger';
    }
    header('Location: ' . Site::url('settings'));
    exit();
}

// -----------------------------------------------------------------------------
// 🧭 Topic pages or Advanced? (#1240)
// -----------------------------------------------------------------------------
// The plain-English topic pages are what /settings shows. Everything below
// this block is the Advanced view: every stored setting, one row each. It is
// shown for ?topic=advanced, for the ?find= links other pages make, and once
// after a save or delete that was made from it.
$lastView = (string) ($_SESSION['settings_last_view'] ?? '');
unset($_SESSION['settings_last_view']);
$askedTopic = is_string($_GET['topic'] ?? null) === true ? $_GET['topic'] : '';
$isAdvancedView = $askedTopic === 'advanced'
    || isset($_GET['find']) === true
    || ($lastView === 'advanced' && $askedTopic === '' && isset($_GET['q']) === false);
if ($isAdvancedView === false) {
    require __DIR__ . DIRECTORY_SEPARATOR . '_topics.php';
    return;
}

// -----------------------------------------------------------------------------
// 📋 Fetch settings list
// -----------------------------------------------------------------------------
// 🌐 Multi-site: show settings for this site (siteID = current) plus global defaults (siteID IS NULL)
$siteId = Site::id();
$rows = [];
$stmt = $mysqli->prepare(
    'SELECT settingID, settingKey, settingValue, isSensitive, siteID, updatedAt '
    . 'FROM tblSettings '
    . 'WHERE siteID = ? OR siteID IS NULL '
    . 'ORDER BY settingKey, siteID DESC'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($r = $result->fetch_assoc()) {
        // 🔒 The automatic upgrade's own record can name a database error or a
        //    folder on the server: a global administrator's only (D-303).
        if ($isRoot === false && \Portal\Core\AutoUpgrade::owns((string) $r['settingKey']) === true) {
            continue;
        }
        $rows[] = $r;
    }
    $stmt->close();
}

// 📊 Group settings by first segment of dot-notation key
//
// 🔐 Each row's state is worked out here, once, and a secret's stored text is
//    dropped from the row at the same moment. Nothing further down this file
//    can print what it was never given.
//      secretState    one of SecretSettings' four states
//      stateHidden    true for an installation-wide secret when the person is
//                     an administrator of one organisation: they are told
//                     nothing about it, not even whether it is set
//      shownValue     the ONLY value the page may print: '' for a secret
$groups        = [];
$unprotected   = [];
foreach ($rows as $row) {
    $row['secretState'] = SecretSettings::state($row['isSensitive'], $row['settingValue']);
    $row['isSecret']    = $row['secretState'] !== SecretSettings::STATE_ORDINARY;
    $row['stateHidden'] = $row['isSecret'] === true && $row['siteID'] === null && $isRoot === false;
    $row['shownValue']  = $row['isSecret'] === true ? '' : (string) $row['settingValue'];
    if ($row['isSecret'] === true) {
        unset($row['settingValue']);
    }
    if ($row['secretState'] === SecretSettings::STATE_UNPROTECTED && $row['stateHidden'] === false) {
        $unprotected[] = (string) $row['settingKey'];
    }

    $parts = explode('.', $row['settingKey'], 2);
    $group = $parts[0] ?? 'other';
    if (isset($groups[$group]) === false) {
        $groups[$group] = [];
    }
    $groups[$group][] = $row;
}
ksort($groups);
// The rows as read still hold every secret's stored text. Only the count is
// needed from here on, so the list itself is dropped.
$settingsCount = count($rows);
unset($rows, $row);

// 📋 Flash message
$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? 'info';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

// 🔍 Check for success query param from old save handler
if (isset($_GET['success']) === true && $flashMsg === '') {
    $flashMsg  = 'Setting saved successfully.';
    $flashType = 'success';
}

// 📄 Include shared header template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- ⚙️ Settings Management -->
<?php
// 📱 #833: the title and its buttons may WRAP onto two lines, and so may the
//    buttons themselves. This row fitted a 320px phone when measured — the
//    page was wider because of a setting's value (see `.portal-data-row` in
//    portal.css) — but it is the row shape that overflowed on /attendance,
//    /photos and /admin/users, so it is made the same as theirs. Where the
//    row fits on one line nothing moves; where it does not, the buttons go
//    onto a line below the title, and `gap-2` keeps 8px between them. (This
//    used to add "a longer translation would do it here": nothing on this
//    page is translated.)
?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <h1 class="mb-0"><i class="fa-solid fa-gear me-2"></i>Settings <small class="text-body-secondary fs-5">Advanced</small></h1>
    <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-outline-secondary" href="<?php echo htmlspecialchars(Site::url('settings?topic=church'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-arrow-left me-1" aria-hidden="true"></i>All topics</a>
        <span class="badge bg-secondary align-self-center"><?php echo $settingsCount; ?> settings</span>
        <button class="btn btn-success" data-bs-toggle="modal" data-bs-target="#addModal">
            <i class="fa-solid fa-plus me-1"></i> Add Setting
        </button>
    </div>
</div>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType, ENT_QUOTES, 'UTF-8'); ?> alert-dismissible fade show" role="<?php echo $flashType === 'danger' ? 'alert' : 'status'; ?>">
        <?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<?php if (count($unprotected) > 0): ?>
    <!-- ⚠️ Secrets that are stored, but that this installation's key does not
         open. Names only, never a value. The usual cause is the old edit box
         on this page (#597), which stored an edited secret as readable text.
         The other is a key file replaced since the secret was saved. The page
         cannot tell which, so every sentence here is true of both. -->
    <div class="alert alert-warning" id="unprotected-secrets">
        <p class="mb-2">
            <i class="fa-solid fa-triangle-exclamation me-1"></i>
            <strong><?php echo count($unprotected); ?> secret
            <?php echo count($unprotected) === 1 ? 'setting needs' : 'settings need'; ?> entering again.</strong>
            <?php echo count($unprotected) === 1 ? 'It is' : 'They are'; ?> not encrypted with this
            installation's key, so <?php echo count($unprotected) === 1 ? 'it is' : 'each is'; ?> used exactly as stored.
        </p>
        <p class="mb-2">
            <?php foreach ($unprotected as $unprotectedKey): ?>
                <code class="me-2 text-break"><?php echo htmlspecialchars($unprotectedKey, ENT_QUOTES, 'UTF-8'); ?></code>
            <?php endforeach; ?>
        </p>
        <p class="mb-2 small">
            <strong>The usual cause:</strong> an older version of this page stored a
            secret as readable text whenever it was edited. Such a value still
            works, but it is stored unprotected: anybody who can read the database
            or a backup of it can read it.
            <strong>The other cause:</strong> the portal's key file has been replaced
            since the secret was saved. Then what is stored cannot be read, and
            whatever uses it will not work.
        </p>
        <?php
        // 🤖 If the bot check's own keys are among them AND cannot be read,
        //    sign-in is running without it (#497, the owner's decision of 13
        //    September 2026). An administrator has to be told that wherever
        //    they are likely to look; the words are Captcha's, so every page
        //    that says it says the same.
        $botCheckBroken = Captcha::brokenNotice();
        ?>
        <?php if ($botCheckBroken !== ''): ?>
            <p class="mb-2 small" id="settings-bot-check-unreadable">
                <strong>This affects sign-in.</strong> <?php echo htmlspecialchars($botCheckBroken, ENT_QUOTES, 'UTF-8'); ?>
            </p>
        <?php endif; ?>
        <p class="mb-0 small">
            <strong>What to do, either way:</strong> find each one below, press its edit
            button, and enter the value again. It is then stored encrypted. If you
            no longer have a value, make a new one where it came from (the
            provider's own website, or a new token for a scheduled job) and enter that.
        </p>
    </div>
<?php endif; ?>

<!-- 🔍 Search filter -->
<div class="mb-4">
    <input type="text" class="form-control" id="settingsSearch" placeholder="Search settings by name, description or value..." aria-label="Search settings">
    <div class="form-text">You can also search by the setting's technical ID, shown in small type under its name. A secret's value is never on this page, so it cannot be searched for. Search for its name.</div>
</div>

<!-- ⚠️ No-JS: expand all accordion panels and show search note -->
<noscript>
    <style>.accordion-collapse { display: block !important; }</style>
    <p class="text-muted small mb-2"><i class="fa-solid fa-circle-info me-1"></i>JavaScript is disabled — all settings groups are expanded. Search filtering requires JavaScript.</p>
</noscript>

<?php
// 🗂️ Tabs (settings-pickers package): the groups are gathered into a few tabs so a
//    page of dozens of groups is not one long scroll. The groups are ALL written
//    into the page whatever the tab, so with no JavaScript every one is there,
//    stacked; assets/js/portal-settings-tabs.js hides the other tabs' groups and
//    shows them all again while somebody is searching. ?tab= names a tab, so
//    one can be linked to. Nothing here changes how a setting is saved.
$advancedTabs = \Portal\Core\SettingPickers::advancedTabs(array_map('strval', array_keys($groups)));
$tabOfGroup   = [];
foreach ($advancedTabs as $tabSlug => $tabInfo) {
    foreach ($tabInfo['groups'] as $tabGroup) {
        $tabOfGroup[$tabGroup] = $tabSlug;
    }
}
$askedTab  = is_string($_GET['tab'] ?? null) === true ? $_GET['tab'] : '';
$activeTab = isset($advancedTabs[$askedTab]) === true ? $askedTab : (string) array_key_first($advancedTabs);
?>
<?php if (count($advancedTabs) > 1): ?>
    <ul class="nav nav-tabs mb-3 portal-settings-tabs" id="settingsTabs" role="tablist" aria-label="Kinds of settings" hidden>
        <?php foreach ($advancedTabs as $tabSlug => $tabInfo): ?>
            <li class="nav-item" role="presentation">
                <a class="nav-link<?php echo $tabSlug === $activeTab ? ' active' : ''; ?>" role="tab" data-tab="<?php echo htmlspecialchars((string) $tabSlug, ENT_QUOTES, 'UTF-8'); ?>"
                   aria-selected="<?php echo $tabSlug === $activeTab ? 'true' : 'false'; ?>"
                   href="<?php echo htmlspecialchars(Site::url('settings?topic=advanced&tab=' . rawurlencode((string) $tabSlug)), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($tabInfo['title'], ENT_QUOTES, 'UTF-8'); ?></a>
            </li>
        <?php endforeach; ?>
    </ul>
    <style nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
        .portal-settings-tabs-on .portal-settings-group[data-tab]:not([data-tab-active]) { display: none; }
    </style>
    <script defer src="<?php echo htmlspecialchars(\Portal\Core\Asset::url('/assets/js/portal-settings-tabs.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php endif; ?>

<!-- 📋 Grouped settings accordion -->
<div class="accordion" id="settingsAccordion" data-active-tab="<?php echo htmlspecialchars($activeTab, ENT_QUOTES, 'UTF-8'); ?>">
    <?php $groupIndex = 0; ?>
    <?php foreach ($groups as $groupName => $groupRows): ?>
        <?php $groupIndex++; ?>
        <div class="accordion-item portal-settings-group" data-group="<?php echo htmlspecialchars($groupName, ENT_QUOTES, 'UTF-8'); ?>"<?php echo isset($tabOfGroup[(string) $groupName]) === true ? ' data-tab="' . htmlspecialchars($tabOfGroup[(string) $groupName], ENT_QUOTES, 'UTF-8') . '"' : ''; ?>>
            <h2 class="accordion-header">
                <button class="accordion-button <?php echo ($groupIndex > 1) ? 'collapsed' : ''; ?>" type="button"
                        data-bs-toggle="collapse" data-bs-target="#group-<?php echo htmlspecialchars($groupName, ENT_QUOTES, 'UTF-8'); ?>"
                        aria-expanded="<?php echo ($groupIndex === 1) ? 'true' : 'false'; ?>">
                    <span class="me-2">
                        <strong><?php echo htmlspecialchars(SettingLabels::groupName((string) $groupName), ENT_QUOTES, 'UTF-8'); ?></strong>
                        <?php if (SettingLabels::groupDescription((string) $groupName) !== ''): ?>
                            <span class="d-block small text-secondary"><?php echo htmlspecialchars(SettingLabels::groupDescription((string) $groupName), ENT_QUOTES, 'UTF-8'); ?></span>
                        <?php endif; ?>
                    </span>
                    <span class="badge bg-secondary"><?php echo count($groupRows); ?></span>
                </button>
            </h2>
            <div id="group-<?php echo htmlspecialchars($groupName, ENT_QUOTES, 'UTF-8'); ?>"
                 class="accordion-collapse collapse <?php echo ($groupIndex === 1) ? 'show' : ''; ?>"
                 data-bs-parent="#settingsAccordion">
                <div class="accordion-body p-0">
                    <div class="portal-data-list">
                        <!-- 🏷️ Header row -->
                        <div class="portal-data-row portal-data-header d-none d-md-flex">
                            <div class="col-md-4">Setting</div>
                            <div class="col-md-4">Value</div>
                            <div class="col-md-2">Updated</div>
                            <div class="col-md-2 text-end">Actions</div>
                        </div>

                        <?php foreach ($groupRows as $row): ?>
                            <?php
                            $isSensitive = $row['isSecret'];
                            // 📦 What this setting shipped with (A19). Never for a secret, and never
                            //    for a row whose value this page was not given: a secret's text was
                            //    dropped above, so there is nothing it could be compared with.
                            $shippedHere = ($isSensitive === false && $row['stateHidden'] === false)
                                ? ($shippedValues[(string) $row['settingKey']] ?? null)
                                : null;
                            $isChanged = $shippedHere !== null && (string) $row['shownValue'] !== (string) $shippedHere;
                            ?>
                            <div class="portal-data-row portal-setting-row"
                                 data-setting-id="<?php echo (int) $row['settingID']; ?>"
                                 data-setting-key="<?php echo htmlspecialchars($row['settingKey'], ENT_QUOTES, 'UTF-8'); ?>">
                                <div class="col-12 col-md-4">
                                    <?php
                                    // 🏷️ The plain-English name and what the setting does, with the
                                    //    stored key small underneath for whoever is talking to
                                    //    support. A key with no label shows as the key alone.
                                    $settingName  = SettingLabels::name((string) $row['settingKey']);
                                    $settingAbout = SettingLabels::description((string) $row['settingKey']);
                                    ?>
                                    <span class="fw-semibold text-break" data-setting-name="1"><?php echo htmlspecialchars($settingName, ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php if (\Portal\Core\SettingSchema::isUnused((string) $row['settingKey']) === true): ?>
                                        <span class="badge text-bg-secondary ms-1">Has no effect at present</span>
                                    <?php endif; ?>
                                    <?php if ($isSensitive === true): ?>
                                        <span class="badge bg-warning text-dark ms-1" title="A secret: never shown on this page">
                                            <i class="fa-solid fa-lock" aria-hidden="true"></i>
                                            <span class="visually-hidden">A secret: never shown on this page</span>
                                        </span>
                                    <?php endif; ?>
                                    <?php if ($settingAbout !== ''): ?>
                                        <span class="d-block small text-secondary"><?php echo htmlspecialchars($settingAbout, ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php endif; ?>
                                    <?php if ($settingName !== (string) $row['settingKey']): ?>
                                        <code class="d-block small text-secondary text-break"><?php echo htmlspecialchars($row['settingKey'], ENT_QUOTES, 'UTF-8'); ?></code>
                                    <?php endif; ?>
                                    <?php /* 🕰️ #484. Not offered for the installation's rows to one
                                             organisation's administrator: the History page would
                                             show them nothing. */ ?>
                                    <?php if ($row['siteID'] !== null || $isRoot === true): ?>
                                        <a class="d-inline-block small" data-history="1"
                                           href="<?php echo htmlspecialchars(Site::url('admin/audit?table=tblSettings&setting=' . rawurlencode((string) $row['settingKey'])), ENT_QUOTES, 'UTF-8'); ?>"
                                           aria-label="History of <?php echo htmlspecialchars($settingName, ENT_QUOTES, 'UTF-8'); ?>">History</a>
                                    <?php endif; ?>
                                </div>
                                <div class="col-12 col-md-4 text-break">
                                    <span class="d-md-none fw-semibold">Value: </span>
                                    <?php if ($row['stateHidden'] === true): ?>
                                        <span class="small text-secondary">Not shown. A global administrator looks after this one.</span>
                                    <?php elseif ($row['secretState'] === SecretSettings::STATE_NOT_SET): ?>
                                        <span class="badge bg-secondary">Not set</span>
                                    <?php elseif ($row['secretState'] === SecretSettings::STATE_PROTECTED): ?>
                                        <span class="badge bg-success">Set</span>
                                        <span class="small text-secondary">Stored encrypted. Never shown.</span>
                                    <?php elseif ($row['secretState'] === SecretSettings::STATE_UNPROTECTED): ?>
                                        <span class="badge bg-warning text-dark">Set, but needs entering again</span>
                                        <span class="small d-block">Not encrypted with this installation's key, so it is used as stored. See the notice at the top.</span>
                                    <?php else: ?>
                                        <span class="small"><?php echo htmlspecialchars(str_replace("\n", ' ', $row['shownValue']), ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php endif; ?>
                                    <?php if ($isChanged === true): ?>
                                        <?php // A19: changed from what it shipped with. The shipped text is cut short for display only. ?>
                                        <span class="badge text-bg-info ms-1" data-changed-badge="1">Changed</span>
                                        <span class="d-block small text-secondary" data-shipped-value="1">Shipped value: <?php
                                            $shippedShown = str_replace("\n", ' ', (string) $shippedHere);
                                            echo $shippedShown === '' ? '(empty)' : htmlspecialchars(mb_strlen($shippedShown) > 120 ? mb_substr($shippedShown, 0, 120) . '…' : $shippedShown, ENT_QUOTES, 'UTF-8');
                                        ?></span>
                                    <?php endif; ?>
                                </div>
                                <div class="col-12 col-md-2 small text-secondary">
                                    <span class="d-md-none fw-semibold">Updated: </span>
                                    <?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment($row['updatedAt'] ?? '', 'Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8'); ?>
                                </div>
                                <div class="col-12 col-md-2 text-md-end mt-2 mt-md-0">
                                    <?php
                                    // 🔒 The giving-records rule is changed on its own page, not
                                    //    here: see GivingRetention::lockedInGeneralEditor(). No
                                    //    Edit or Delete button is shown for those rows, so nobody
                                    //    fills a form in only to be refused; the refusal itself is
                                    //    in the save and delete handlers, not in this hiding.
                                    $isGivingRule = strncasecmp((string) $row['settingKey'], 'giving.retention.', 17) === 0;
                                    $givingLocked = GivingRetention::lockedInGeneralEditor((string) $row['settingKey'], $row['siteID'] === null, $isRoot);
                                    // 🔒 The same for the two settings that decide how organisations
                                    //    are told apart (#502): no Edit and no Delete button, because
                                    //    both handlers refuse them. Only a global administrator can
                                    //    open the page that changes them, so only they get the link.
                                    $organisationsLocked = Site::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And for the mail server's name and the two certificate rows
                                    //    (#592): changed on the e-mail page only, where a changed name
                                    //    asks for the password again and a change to certificate
                                    //    checking shows its warning first. Any administrator can open
                                    //    that page, so everybody gets the link; only a global
                                    //    administrator can change anything on it, and the words say so.
                                    $mailLocked = MailRoutes::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And for the version the database is recorded at (#499): the
                                    //    Upgrade page's button writes it, and both handlers refuse it.
                                    $versionLocked = \Portal\Core\Maintenance::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And for the capabilities this installation reserves (#727):
                                    //    ticked on the Roles page, which any administrator can open,
                                    //    but only a global administrator can change that card.
                                    $capabilityLocksLocked = \Portal\Core\Capabilities::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And for an organisation's time zone (#604): chosen at Admin,
                                    //    Organisations, which only a global administrator can open.
                                    $zoneLocked = Site::zoneLockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And for what outside companies may be sent about a member
                                    //    (#778): set at Admin, Settings, Outside services, which any
                                    //    administrator can open (the installation's row only a global
                                    //    administrator can change there).
                                    $outsideLocked = \Portal\Core\OutsideServices::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And for how long event registrations are kept, with the
                                    //    installation's optional ceiling (#816): set at Admin,
                                    //    Registration retention (the installation's rows only a
                                    //    global administrator can change there).
                                    $registrationsLocked = \Portal\Core\RegistrationRetention::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And for how long the activity log is kept (#932): set at
                                    //    Admin, Maintenance, Retention — an organisation's figure by
                                    //    its own administrator (D-118), the installation's by a global
                                    //    administrator.
                                    // 🌐 #1019: and how long network addresses are kept, on the same page
                                    //    and under the same rules (NetworkAddressRetention, D-178).
                                    $activityLogLocked = \Portal\Core\ActivityLogRetention::lockedInGeneralEditor((string) $row['settingKey'])
                                        || \Portal\Core\NetworkAddressRetention::lockedInGeneralEditor((string) $row['settingKey'])
                                        || \Portal\Core\ConsentRetention::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And for how long remembered map answers are kept (#1037): set
                                    //    on the same page, by the same people.
                                    $geocodeCacheLocked = \Portal\Core\GeocodeCacheRetention::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And the member limits (#989, #992), set on Admin, Settings, Member limits.
                                    $memberLimitsLocked = \Portal\Core\MemberLimits::lockedInGeneralEditor((string) $row['settingKey']);
                                    $copiedRuleLocked = \Portal\Core\PublicWebsite::lockedInGeneralEditor((string) $row['settingKey']);
                                    // #493 P3: WHICH page — the copied-in rule's or Admin, Public website — is
                                    // asked of the ONE place that decides it, never written here.
                                    $publicWebsitePage = \Portal\Core\PublicWebsite::lockedPageFor((string) $row['settingKey']);
                                    // 🔒 And for the noticeboard foyer screen's two settings (#493 P2b).
                                    $foyerLocked = \Portal\Core\NoticeboardFoyer::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And for which port numbers a webhook may use (#615, D-102).
                                    $webhookPortsLocked = \Portal\Core\WebhookPorts::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 #845: how long transcripts are kept (#722) and the currency
                                    //    (#966). Both handlers refused them, but this drawing never
                                    //    asked, so the row offered an Edit button (and, to a global
                                    //    administrator, a Delete button) that could only be refused.
                                    $transcriptLocked = \Portal\Core\TranscriptRetention::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🖥️ #1172: and which program local transcription runs.
                                    $transcriptProgramLocked = \Portal\Core\Transcription::lockedInGeneralEditor((string) $row['settingKey']);
                                    $currencyLocked   = \Portal\Core\Currency::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And the country (#967), changed on the same page as the currency.
                                    $countryLocked    = \Portal\Core\Countries::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And the exchange-rate switch (#993), changed on its own page.
                                    $exchangeRatesLocked = \Portal\Core\ExchangeRates::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And the denomination and day of worship (D-294), changed on their own page.
                                    $denominationLocked = \Portal\Core\Denominations::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And the UK government services settings (D-291), changed on their own page.
                                    $ukGovLocked = \Portal\Core\UkGovServices::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And the church organisation list (D-298), changed on its own page.
                                    $churchListLocked = \Portal\Core\ChurchList::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And the Catholic liturgical calendar (D-299), changed on its own page.
                                    $litcalLocked = \Portal\Core\LiturgicalCalendar::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 And the two sign-in group settings, changed on the Sign-in groups page.
                                    $ssoGroupsLocked = \Portal\Core\SsoGroupRoles::lockedInGeneralEditor((string) $row['settingKey']);
                                    // 🔒 #845: ONE answer each to "is Edit offered" and "is Delete
                                    //    offered", built from the methods' answers above and nothing
                                    //    else. They used to be two separate chains — the Edit chain
                                    //    below and a long `=== false` list on the Delete button — and
                                    //    each lock method had to be added to both by hand, which is
                                    //    how the two above came to be missing from both. The Delete
                                    //    answer differs in ONE place on purpose: the giving-records
                                    //    rule is refused on delete for EVERY row of its family, the
                                    //    installation's hold included (deleting the hold switches it
                                    //    off), while a global administrator may still CHANGE that one
                                    //    row here. tools/settings-locks-selftest.php (sections S and
                                    //    D) fails when a lock method in web/_core is not asked here,
                                    //    or when a locked row draws either button.
                                    // 🚧 #1021: the ROW rules, asked of the ONE place the save
                                    //    and delete handlers ask (SettingsRowRule): for anybody
                                    //    but a global administrator, a portal-wide row, a "public"
                                    //    name and a stored name outside the safe characters are
                                    //    refused whatever the setting is. This drawing used to ask
                                    //    none of them, so an organisation's own administrator was
                                    //    offered Edit on every portal-wide row — hundreds on an
                                    //    ordinary installation — and pressing it was refused. Its
                                    //    note comes LAST in the chain below, because the save
                                    //    handler asks the setting rules first: a row that is both
                                    //    is explained by the page where it IS changed. Section R
                                    //    of tools/settings-locks-selftest.php presses Save on every
                                    //    row drawn and fails where the drawing and the save differ.
                                    $rowRefusal = SettingsRowRule::whyNotChangeable((string) $row['settingKey'], $row['siteID'] === null, $isRoot);
                                    $editLocked = $givingLocked === true || $organisationsLocked === true || $mailLocked === true
                                        || $versionLocked === true || $capabilityLocksLocked === true || $zoneLocked === true
                                        || $outsideLocked === true || $registrationsLocked === true || $activityLogLocked === true
                                        || $geocodeCacheLocked === true || $memberLimitsLocked === true
                                        || $copiedRuleLocked === true || $foyerLocked === true || $webhookPortsLocked === true
                                        || $transcriptLocked === true || $transcriptProgramLocked === true || $currencyLocked === true || $countryLocked === true || $exchangeRatesLocked === true || $denominationLocked === true || $ukGovLocked === true || $churchListLocked === true || $litcalLocked === true || $ssoGroupsLocked === true || $rowRefusal !== null;
                                    $deleteLocked = $editLocked === true || $isGivingRule === true;
                                    ?>
                                    <?php if ($editLocked === true): ?>
                                    <?php /* The note naming where the setting IS changed. One branch per
                                             family below; `data-locked-note` is what the self-test reads,
                                             and an empty note (a lock with no branch) fails it. */ ?>
                                    <span class="d-inline-block" data-locked-note="1">
                                    <?php if ($zoneLocked === true && Site::timezoneFacts()['inRow'] === false): ?>
                                        <?php // Before migration 217 has run, neither page takes a zone: the way on is the upgrade. ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/upgrade'), ENT_QUOTES, 'UTF-8'); ?>">Run the upgrade first (Admin, Upgrade); then time zones are chosen at Admin, Organisations</a>
                                    <?php elseif ($zoneLocked === true && $isRoot === true): ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/sites'), ENT_QUOTES, 'UTF-8'); ?>">Time zones are chosen at Admin, Organisations</a>
                                    <?php elseif ($zoneLocked === true): ?>
                                        <span class="small text-secondary">Time zones are chosen by a global administrator, at Admin, Organisations</span>
                                    <?php elseif ($mailLocked === true): ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/integrations/email'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo $isRoot === true ? 'Changed at Admin, Integrations, Email' : 'Changed by a global administrator, at Admin, Integrations, Email'; ?></a>
                                    <?php elseif ($versionLocked === true && $isRoot === true): ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/upgrade'), ENT_QUOTES, 'UTF-8'); ?>">Recorded by the Upgrade page</a>
                                    <?php elseif ($versionLocked === true): ?>
                                        <span class="small text-secondary">Recorded by a global administrator, on the Upgrade page</span>
                                    <?php elseif ($capabilityLocksLocked === true && $isRoot === true): ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/roles'), ENT_QUOTES, 'UTF-8'); ?>">Ticked at Admin, Roles</a>
                                    <?php elseif ($capabilityLocksLocked === true): ?>
                                        <span class="small text-secondary">Ticked by a global administrator, at Admin, Roles</span>
                                    <?php elseif ($organisationsLocked === true && $isRoot === true): ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/sites/setup'), ENT_QUOTES, 'UTF-8'); ?>">Changed at Admin, Organisations</a>
                                    <?php elseif ($organisationsLocked === true): ?>
                                        <span class="small text-secondary">Changed by a global administrator, at Admin, Organisations</span>
                                    <?php elseif ($outsideLocked === true): ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/settings/outside-services'), ENT_QUOTES, 'UTF-8'); ?>">Changed at Admin, Outside services</a>
                                    <?php elseif ($copiedRuleLocked === true && $publicWebsitePage !== null && ($publicWebsitePage['route'] !== 'admin/public-website'
                                        || (\Portal\Core\PublicWebsiteSetup::maySetUpHere() === true && ($publicWebsitePage['installationOnly'] === false || $isRoot === true)))): ?>
                                        <a class="small" data-locked-page="<?php echo htmlspecialchars($publicWebsitePage['route'], ENT_QUOTES, 'UTF-8'); ?>" href="<?php echo htmlspecialchars(Site::url($publicWebsitePage['route']), ENT_QUOTES, 'UTF-8'); ?>">Changed at <?php echo htmlspecialchars($publicWebsitePage['name'], ENT_QUOTES, 'UTF-8'); ?></a>
                                    <?php elseif ($copiedRuleLocked === true): ?>
                                        <?php // No link: this viewer cannot change it there (D-085, D-094). Who CAN is said per key, by PublicWebsite::lockedPageFor(). ?>
                                        <span class="small text-secondary" data-locked-page="<?php echo htmlspecialchars((string) ($publicWebsitePage['route'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>">Changed by <?php echo htmlspecialchars((string) ($publicWebsitePage['who'] ?? ''), ENT_QUOTES, 'UTF-8'); ?>, at <?php echo htmlspecialchars((string) ($publicWebsitePage['name'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php elseif ($webhookPortsLocked === true): ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/integrations/webhooks'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo $isRoot === true ? 'Changed at Admin, Integrations, Webhooks' : 'Changed by a global administrator, at Admin, Integrations, Webhooks'; ?></a>
                                    <?php elseif ($foyerLocked === true): ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('noticeboard/foyer/setup'), ENT_QUOTES, 'UTF-8'); ?>">Changed at Noticeboard, Foyer screen</a>
                                    <?php elseif ($activityLogLocked === true || $geocodeCacheLocked === true): ?>
                                        <?php /* D-118: an organisation's administrator can open that page for
                                                 THEIR organisation's figure; the installation's is a global
                                                 administrator's, which the page itself enforces. */ ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/maintenance/retention'), ENT_QUOTES, 'UTF-8'); ?>">Changed at Admin, Maintenance, Retention</a>
                                    <?php elseif ($memberLimitsLocked === true): ?>
                                        <?php /* An organisation's own figure by any of its administrators, the installation's by a global administrator; the page itself enforces which. */ ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/settings/member-limits'), ENT_QUOTES, 'UTF-8'); ?>">Changed at Admin, Settings, Member limits</a>
                                    <?php elseif ($registrationsLocked === true): ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/settings/registrations'), ENT_QUOTES, 'UTF-8'); ?>">Changed at Admin, Registration retention</a>
                                    <?php elseif ($givingLocked === true): ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/settings/giving-records'), ENT_QUOTES, 'UTF-8'); ?>">Changed at Admin, Giving records</a>
                                    <?php elseif ($transcriptProgramLocked === true): ?>
                                        <?php /* #1172: Transcription::LOCKED_MESSAGE. */ ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/transcription'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo $isRoot === true ? 'Changed at Admin, Transcription' : 'Changed by a global administrator, at Admin, Transcription'; ?></a>
                                    <?php elseif ($transcriptLocked === true && $row['siteID'] === null): ?>
                                        <?php /* The installation's figure is set on Admin, Transcription (a
                                                 global administrator's card there); an organisation's own on
                                                 Admin, Settings, Transcript retention. TranscriptRetention::LOCKED_MESSAGE. */ ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/transcription'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo $isRoot === true ? 'Changed at Admin, Transcription' : 'Changed by a global administrator, at Admin, Transcription'; ?></a>
                                    <?php elseif ($transcriptLocked === true): ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/settings/transcription'), ENT_QUOTES, 'UTF-8'); ?>">Changed at Admin, Settings, Transcript retention</a>
                                    <?php elseif ($currencyLocked === true): ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/settings/organisation'), ENT_QUOTES, 'UTF-8'); ?>">Changed at Admin, Settings, Organisation</a>
                                    <?php elseif ($countryLocked === true): ?>
                                        <?php /* #967: an organisation's own country by any of its administrators,
                                                 the installation's on that page's installation card by a global
                                                 administrator. Its own branch, one per family, so section D of
                                                 tools/settings-locks-selftest.php can take it out on its own. */ ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/settings/organisation'), ENT_QUOTES, 'UTF-8'); ?>">Changed at Admin, Settings, Organisation</a>
                                    <?php elseif ($exchangeRatesLocked === true): ?>
                                        <?php /* #993: the switch is the installation's, a global administrator's, set on the rates page. */ ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/exchange-rates'), ENT_QUOTES, 'UTF-8'); ?>">Changed at Admin, Exchange rates</a>
                                    <?php elseif ($denominationLocked === true): ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/settings/denomination'), ENT_QUOTES, 'UTF-8'); ?>">Changed at Admin, Settings, Denomination</a>
                                    <?php elseif ($ukGovLocked === true): ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/integrations/uk-services'), ENT_QUOTES, 'UTF-8'); ?>">Changed at Admin, Integrations, UK government services</a>
                                    <?php elseif ($churchListLocked === true): ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/integrations/church-list'), ENT_QUOTES, 'UTF-8'); ?>">Changed at Admin, Integrations, Adventist church organisation list</a>
                                    <?php elseif ($litcalLocked === true): ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/calendar/liturgical'), ENT_QUOTES, 'UTF-8'); ?>">Changed at Admin, Calendar, Catholic liturgical calendar</a>
                                    <?php elseif ($ssoGroupsLocked === true): ?>
                                        <?php /* Each organisation's own choice, set on the Sign-in groups page. */ ?>
                                        <a class="small" href="<?php echo htmlspecialchars(Site::url('admin/integrations/sso-groups'), ENT_QUOTES, 'UTF-8'); ?>">Changed at Admin, Integrations, Sign-in groups</a>
                                    <?php elseif ($rowRefusal !== null): ?>
                                        <?php /* #1021: no link — there is no page where this person could change it either. */ ?>
                                        <span class="small text-secondary" data-row-refusal="<?php echo htmlspecialchars($rowRefusal, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(SettingsRowRule::noteWords($rowRefusal), ENT_QUOTES, 'UTF-8'); ?></span>
                                    <?php endif; ?>
                                    </span>
                                    <?php else: ?>
                                    <button class="btn btn-sm btn-outline-primary me-1" data-bs-toggle="modal" data-bs-target="#editModal"
                                            data-id="<?php echo (int) $row['settingID']; ?>"
                                            data-key="<?php echo htmlspecialchars($row['settingKey'], ENT_QUOTES, 'UTF-8'); ?>"
                                            data-value="<?php echo htmlspecialchars($row['shownValue'], ENT_QUOTES, 'UTF-8'); ?>"
                                            data-sensitive="<?php echo $isSensitive === true ? '1' : '0'; ?>"
                                            data-choices="<?php echo htmlspecialchars((string) json_encode($isSensitive === true ? null : \Portal\Core\SettingSchema::choicesFor((string) $row['settingKey'])), ENT_QUOTES, 'UTF-8'); ?>"
                                            data-name="<?php echo htmlspecialchars($settingName, ENT_QUOTES, 'UTF-8'); ?>"
                                            data-about="<?php echo htmlspecialchars($settingAbout, ENT_QUOTES, 'UTF-8'); ?>"
                                            aria-label="Edit <?php echo htmlspecialchars($settingName, ENT_QUOTES, 'UTF-8'); ?>">
                                        <i class="fa-solid fa-pen" aria-hidden="true"></i>
                                    </button>
                                    <?php endif; ?>
                                    <?php /* 🔒 No Delete button for a locked row: the delete handler refuses
                                             it anyway, so drawing it would offer a control that cannot
                                             work (#727, #845). `$deleteLocked` is worked out above. */ ?>
                                    <?php if ($isRoot === true && $deleteLocked === false): ?>
                                        <form method="post" action="<?php echo htmlspecialchars(Site::url('settings'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="settingID" value="<?php echo (int) $row['settingID']; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                                    data-confirm="Delete the setting &quot;<?php echo htmlspecialchars($settingName, ENT_QUOTES, 'UTF-8'); ?>&quot; (<?php echo htmlspecialchars($row['settingKey'], ENT_QUOTES, 'UTF-8'); ?>)?" data-confirm-destructive="true"
                                                    title="Delete" aria-label="Delete <?php echo htmlspecialchars($settingName, ENT_QUOTES, 'UTF-8'); ?>">
                                                <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <?php
                                    // ↩️ "Go back" (A19): a global administrator, a row that has changed, a
                                    //    shipped value on record, and a row the delete is not refused for —
                                    //    `$deleteLocked` is the SAME answer that decides the Delete button,
                                    //    because the handler runs this on the delete path. For the
                                    //    installation's row the shipped value must also still be one the
                                    //    setting accepts, or the button would offer what is refused.
                                    $goBackOffered = $isRoot === true && $deleteLocked === false && $isChanged === true
                                        && ($row['siteID'] !== null || SettingSchema::check((string) $row['settingKey'], (string) $shippedHere)['ok'] === true);
                                    ?>
                                    <?php if ($goBackOffered === true): ?>
                                        <form method="post" action="<?php echo htmlspecialchars(Site::url('settings'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline" data-go-back="1">
                                            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                            <input type="hidden" name="action" value="reset">
                                            <input type="hidden" name="settingID" value="<?php echo (int) $row['settingID']; ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-secondary ms-1"
                                                    data-confirm="<?php echo $row['siteID'] === null
                                                        ? 'Put &quot;' . htmlspecialchars($settingName, ENT_QUOTES, 'UTF-8') . '&quot; back to the value it shipped with? This changes it for every organisation that follows the installation.'
                                                        : 'Remove this organisation\'s own value for &quot;' . htmlspecialchars($settingName, ENT_QUOTES, 'UTF-8') . '&quot;? It will follow the installation again.'; ?>"
                                                    title="<?php echo $row['siteID'] === null ? 'Go back to the shipped value' : 'Remove this organisation\'s own value'; ?>"
                                                    aria-label="<?php echo $row['siteID'] === null ? 'Go back to the shipped value of ' : 'Remove this organisation\'s own value of '; ?><?php echo htmlspecialchars($settingName, ENT_QUOTES, 'UTF-8'); ?>">
                                                <i class="fa-solid fa-rotate-left" aria-hidden="true"></i>
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<!-- 📝 Edit Modal -->
<div class="modal fade" id="editModal" tabindex="-1" aria-labelledby="editLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-fullscreen-sm-down">
        <div class="modal-content">
            <form method="post" action="<?php echo htmlspecialchars(Site::url('settings/save'), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="settingID" id="edit-settingID">
                <div class="modal-header">
                    <h5 class="modal-title" id="editLabel"><i class="fa-solid fa-pen me-1"></i> Edit Setting</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <div class="fw-semibold text-break" id="edit-settingName"></div>
                        <div class="small text-secondary" id="edit-settingAbout"></div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small text-secondary" for="edit-settingKey">Technical ID</label>
                        <input type="text" class="form-control form-control-sm font-monospace text-secondary" name="settingKey" id="edit-settingKey" readonly>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="edit-settingValue">Value</label>
                        <textarea class="form-control" name="settingValue" id="edit-settingValue" rows="4"></textarea>
                        <?php // Shown instead of the box for an on/off or a choice. It only fills the box in; the box is what is sent. ?>
                        <select class="form-select d-none" id="edit-settingChoice" aria-label="Value"></select>
                        <div class="form-text portal-sensitive-only d-none">
                            <i class="fa-solid fa-lock me-1"></i> This is a secret. It is stored encrypted and is never shown,
                            so this box starts empty. Type a new value to replace the stored one, or leave the box empty to keep it.
                        </div>
                    </div>
                    <!-- 🧹 Only shown for a secret (see the script below). An
                         ordinary setting is emptied by saving an empty box; for
                         a secret an empty box means "keep it", so removing one
                         needs its own tick. -->
                    <div class="form-check portal-sensitive-only d-none">
                        <input class="form-check-input" type="checkbox" value="1" name="clearValue" id="edit-clearValue">
                        <label class="form-check-label" for="edit-clearValue">
                            Remove the stored value
                        </label>
                        <div class="form-text">Whatever uses this setting stops working until a new value is entered. Anything typed above is ignored.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-floppy-disk me-1"></i>Save Changes</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- ➕ Add Modal -->
<div class="modal fade" id="addModal" tabindex="-1" aria-labelledby="addLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-fullscreen-sm-down">
        <div class="modal-content">
            <form method="post" action="<?php echo htmlspecialchars(Site::url('settings/save'), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <div class="modal-header">
                    <h5 class="modal-title" id="addLabel"><i class="fa-solid fa-plus me-1"></i> Add New Setting</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Key <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" name="settingKey" required placeholder="e.g. site.name or app.feature.enabled">
                        <div class="form-text">Use dot-notation for grouping (e.g. <code>site.name</code>)</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label">Value</label>
                        <textarea class="form-control" name="settingValue" rows="4"></textarea>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" value="1" name="isSensitive" id="add-sensitive">
                        <label class="form-check-label" for="add-sensitive">
                            <i class="fa-solid fa-lock me-1"></i> Sensitive (encrypt in database)
                        </label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-success"><i class="fa-solid fa-plus me-1"></i>Add Setting</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- 📦 Settings page scripts -->
<script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
// 📝 Edit modal population
var editModal = document.getElementById('editModal');
editModal.addEventListener('show.bs.modal', function (event) {
    var button = event.relatedTarget;
    document.getElementById('edit-settingID').value    = button.getAttribute('data-id');
    document.getElementById('edit-settingKey').value   = button.getAttribute('data-key');
    document.getElementById('edit-settingValue').value = button.getAttribute('data-value');
    // textContent, never innerHTML: an unknown setting's name is its stored key.
    document.getElementById('edit-settingName').textContent  = button.getAttribute('data-name');
    document.getElementById('edit-settingAbout').textContent = button.getAttribute('data-about');

    // 🔐 The two parts that only apply to a secret: the hint, and the
    //    "Remove the stored value" tick. The tick is cleared every time the
    //    box opens, and switched off for an ordinary setting, so that one
    //    left ticked for the last row can never be sent with this one.
    var isSecret   = button.getAttribute('data-sensitive') === '1';
    var clearValue = document.getElementById('edit-clearValue');
    clearValue.checked  = false;
    clearValue.disabled = !isSecret;
    editModal.querySelectorAll('.portal-sensitive-only').forEach(function (part) {
        part.classList.toggle('d-none', !isSecret);
    });

    // 🎛️ An on/off setting or a choice gets a list to pick from (#1240). The
    //    stored value stays selected, even when it is not one of the choices.
    var box    = document.getElementById('edit-settingValue');
    var choice = document.getElementById('edit-settingChoice');
    var choices = null;
    try { choices = JSON.parse(button.getAttribute('data-choices') || 'null'); } catch (e) { choices = null; }
    var hasChoices = !isSecret && Array.isArray(choices);
    box.classList.toggle('d-none', hasChoices);
    choice.classList.toggle('d-none', !hasChoices);
    choice.textContent = '';
    if (hasChoices) {
        var found = false;
        choices.forEach(function (pair) {
            var option = document.createElement('option');
            option.value = pair[0];
            option.textContent = pair[1];
            if (pair[0] === box.value) { option.selected = true; found = true; }
            choice.appendChild(option);
        });
        if (!found) {
            var odd = document.createElement('option');
            odd.value = box.value;
            odd.textContent = 'Current value isn\'t one of the choices: ' + (box.value === '' ? '(empty)' : box.value);
            odd.selected = true;
            choice.insertBefore(odd, choice.firstChild);
        }
    }
});
document.getElementById('edit-settingChoice').addEventListener('change', function () {
    document.getElementById('edit-settingValue').value = this.value;
});

// 🔍 Search/filter settings
var searchInput = document.getElementById('settingsSearch');
searchInput.addEventListener('input', function () {
    var query = this.value.toLowerCase();
    var rows  = document.querySelectorAll('.portal-setting-row');
    var groups = document.querySelectorAll('.portal-settings-group');

    rows.forEach(function (row) {
        var key = (row.getAttribute('data-setting-key') || '').toLowerCase();
        var text = row.textContent.toLowerCase();
        if (query === '' || key.indexOf(query) !== -1 || text.indexOf(query) !== -1) {
            row.style.display = '';
        } else {
            row.style.display = 'none';
        }
    });

    // Show/hide groups based on whether they have visible rows
    groups.forEach(function (group) {
        var visibleRows = group.querySelectorAll('.portal-setting-row:not([style*="display: none"])');
        if (visibleRows.length === 0 && query !== '') {
            group.style.display = 'none';
        } else {
            group.style.display = '';
            // Auto-expand groups when searching
            if (query !== '') {
                var collapse = group.querySelector('.accordion-collapse');
                if (collapse !== null) {
                    // Through Bootstrap, so the heading's own open/closed
                    // state follows. Adding the class by hand left a phone
                    // needing two taps to close the group again.
                    if (window.bootstrap && window.bootstrap.Collapse) {
                        window.bootstrap.Collapse.getOrCreateInstance(collapse, { toggle: false }).show();
                    } else {
                        collapse.classList.add('show');
                    }
                }
            }
        }
    });
});
// Other pages link here as ?find=<technical ID>, so "go to Settings and set X"
// lands on X. Read in the browser and put only into the search box.
var findSetting = new URLSearchParams(window.location.search).get('find');
if (findSetting !== null && findSetting !== '') {
    searchInput.value = findSetting;
    searchInput.dispatchEvent(new Event('input'));
}
</script>

<?php
// 📄 Include shared footer template
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
?>
