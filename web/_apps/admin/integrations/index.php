<?php
// Path: public_html/admin/integrations/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Integration Diagnostics 🔌
 * -----------------------------------------------------------------------------
 * Provides live connectivity tests for Microsoft 365 OAuth login,
 * Microsoft Graph email sending (shared mailbox / SendAs), and
 * Google OAuth configuration. Admin-only.
 *
 * Tests:
 *   1. MS365 OAuth Login — checks required settings are configured
 *   2. MS365 Graph Token — attempts client-credentials token acquisition
 *   3. MS365 Graph Email — sends a test email via Mailer::send() (the real
 *      production path — direct or shared-mailbox, whichever is active)
 *   4. Google OAuth — checks configuration status
 *   5. Google Email — checks Gmail API service account config and sends test
 *
 * #234 additions: shared-mailbox status/edit sub-section on the Graph API
 * card (mode badge, last-send indicator from tblEmailLog), and the test
 * flow now goes through Mailer::send() instead of duplicating the
 * token+sendMail cURL flow inline.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/234
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/943
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\InstallationSettings;
use Portal\Core\Logger;
use Portal\Core\Mailer;
use Portal\Core\MailerGoogle;
use Portal\Core\MailRoutes;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\SsoNewAccounts;
use Portal\Core\WebPush;

// 📌 Page metadata
$pageTitle   = 'Integration diagnostics';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => ''];

// 🛡️ Admin access check
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}

// 🚩 A message left by a redirect (e.g. ms365-mail-save.php, #234) is printed once by the shared box in header.php.

// ============================================================================
// 🚧 This page's three tests are for a global administrator only (#592)
// ============================================================================
// Each of them acts for the WHOLE installation, not for one organisation: two
// send a real message through the installation's mail route, and the third
// signs in to Microsoft with the installation's own secret. Until the portal
// could send through an SMTP mailbox that mattered less; since then "Send
// Test Email" reaches that mailbox, so an administrator of ONE organisation
// could send mail from it to any address, held back only by the hourly limit
// that every organisation shares. The e-mail page (email.php) already kept
// its own test for a global administrator; this page had been left open.
//
// Anybody else is refused, told why, and the refusal is written to the
// activity log, the way the e-mail page does it. The forms are also not shown
// to them further down, but it is this refusal that enforces the rule: a
// request can be posted without the form.
$isGlobalAdmin = App::isRootAdmin();
/**
 * Stop here unless the person is a global administrator. Called by each of the
 * three tests AFTER its form-token check, so that a forged request from
 * another website cannot fill the activity log with refusals.
 *
 * @param string $what What was asked for, in words, for the activity log.
 *                     Always one of this page's own three phrases, never
 *                     anything a visitor sent.
 */
$globalAdminOnly = static function (string $what) use ($isGlobalAdmin): void {
    if ($isGlobalAdmin === true) {
        return;
    }
    // Who is asking. Logger::activity() does not work this out for itself.
    $actorId = isset($_SESSION['user_id']) === true ? (int) $_SESSION['user_id'] : null;
    Logger::activity(
        'SettingsGroupSaveRefused',
        'Refused: ' . $what . ' on the Integrations page is for a global administrator only',
        $actorId
    );
    $_SESSION['flash_msg'] = 'These tests use the mail and sign-in settings of the whole installation, which every organisation shares, '
        . 'not only yours. Only a global administrator can run them. Nothing was sent or tested.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('admin/integrations'));
    exit();
};

// ============================================================================
// 📧 Handle test-email POST
// ============================================================================
$emailResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) === true && $_POST['action'] === 'send_test_email') {
    // 🛡️ CSRF verification
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        $_SESSION['flash_msg']  = 'Invalid or expired form token. Please try again.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/integrations'));
        exit();
    }
    $globalAdminOnly('sending a test message');

    $testRecipient = trim($_POST['test_recipient'] ?? '');

    if (filter_var($testRecipient, FILTER_VALIDATE_EMAIL) === false) {
        $emailResult = ['success' => false, 'message' => 'Invalid email address.', 'details' => ''];
    } else {
        $emailResult = sendTestEmail($testRecipient);
    }
}

// ============================================================================
// 🔍 Handle token-test POST
// ============================================================================
$tokenResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) === true && $_POST['action'] === 'test_token') {
    // 🛡️ CSRF verification
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        $_SESSION['flash_msg']  = 'Invalid or expired form token. Please try again.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/integrations'));
        exit();
    }
    $globalAdminOnly('testing the sign-in to Microsoft 365 for sending mail');

    $tokenResult = testGraphToken();
}

// ============================================================================
// 📧 Handle Google test-email POST
// ============================================================================
$googleEmailResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) === true && $_POST['action'] === 'send_google_test_email') {
    // 🛡️ CSRF verification
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        $_SESSION['flash_msg']  = 'Invalid or expired form token. Please try again.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/integrations'));
        exit();
    }
    $globalAdminOnly('sending a test message through Google');

    $testRecipient = trim($_POST['test_recipient'] ?? '');

    if (filter_var($testRecipient, FILTER_VALIDATE_EMAIL) === false) {
        $googleEmailResult = ['success' => false, 'message' => 'Invalid email address.', 'details' => ''];
    } else {
        $googleEmailResult = sendGoogleTestEmail($testRecipient);
    }
}

// ============================================================================
// 📋 Gather configuration status
// ============================================================================

// -- MS365 OAuth (end-user login) settings --
$ms365OAuthSettings = [
    'auth.ms365.enduser.clientID'     => 'Client ID',
    'auth.ms365.enduser.clientSecret' => 'Client Secret',
    'auth.ms365.enduser.redirectURI'  => 'Redirect URI',
    'auth.ms365.tenantID'             => 'Tenant ID',
];

$ms365OAuthStatus = [];
$ms365OAuthAllSet = true;
foreach ($ms365OAuthSettings as $key => $label) {
    $val = App::settings($key) ?? '';
    $isSet = ($val !== '');
    $ms365OAuthStatus[] = ['key' => $key, 'label' => $label, 'configured' => $isSet];
    if ($isSet === false) {
        $ms365OAuthAllSet = false;
    }
}

// -- MS365 Graph API (app-wide / mail) settings --
$ms365GraphSettings = [
    'auth.ms365.appwide.clientID'     => 'App Client ID',
    'auth.ms365.appwide.clientSecret' => 'App Client Secret',
    'auth.ms365.tenantID'             => 'Tenant ID (shared)',
    'mail.defaultFromAddress'         => 'From Address (Shared Mailbox)',
    'mail.defaultFromName'            => 'From Display Name',
];

$ms365GraphStatus = [];
$ms365GraphAllSet = true;
foreach ($ms365GraphSettings as $key => $label) {
    $val = App::settings($key) ?? '';
    $isSet = ($val !== '');
    // 🔒 Show non-sensitive values for verification; mask secrets
    $displayVal = '';
    if ($isSet === true) {
        if (strpos($key, 'Secret') !== false || strpos($key, 'secret') !== false) {
            $displayVal = '••••••••';
        } elseif ($key === 'mail.defaultFromAddress' || $key === 'mail.defaultFromName' || $key === 'auth.ms365.enduser.redirectURI') {
            $displayVal = $val;
        } else {
            // Show first 8 chars of IDs/tenant for verification
            $displayVal = substr($val, 0, 8) . '…';
        }
    }
    $ms365GraphStatus[] = ['key' => $key, 'label' => $label, 'configured' => $isSet, 'display' => $displayVal];
    if ($isSet === false) {
        $ms365GraphAllSet = false;
    }
}

// -- MS365 Graph shared-mailbox sending (#234) --
//
// 🏢 THE FOUR BOXES SHOW THE INSTALLATION'S OWN ROWS, never the merged settings
//    (#943, #674). ms365-mail-save.php writes all four installation-wide
//    (`siteID IS NULL`). WHAT WAS WRONG: they were read from the merged settings,
//    where the open organisation's own row has already won, so a global
//    administrator who opened this page inside such an organisation saw ITS mailbox,
//    pressed Save untouched, and made it the mailbox every organisation's mail is
//    sent from.
$sharedMailboxAddr = trim((string) (InstallationSettings::value('mail.ms365.sharedMailbox') ?? ''));
$sharedMailboxName = trim((string) (InstallationSettings::value('mail.ms365.sharedMailboxName') ?? ''));
$saveToSentItems    = ((string) (InstallationSettings::value('mail.ms365.saveToSentItems') ?? 'true')) === 'true';
$fallbackProvider   = (string) (InstallationSettings::value('mail.fallbackProvider') ?? '');
$installWideDiffering = InstallationSettings::differsHere(
    'mail.ms365.sharedMailbox',
    'mail.ms365.sharedMailboxName',
    'mail.ms365.saveToSentItems',
    'mail.fallbackProvider'
);
// 📤 "Active mode" and the sender shown below say what THIS organisation's mail is
//    really sent with, which is what Mailer reads: the merged settings. Kept apart
//    from the boxes on purpose.
$mailboxInForce     = trim((string) (App::settings('mail.ms365.sharedMailbox') ?? ''));
$mailboxNameInForce = trim((string) (App::settings('mail.ms365.sharedMailboxName') ?? ''));
$ms365Mode          = $mailboxInForce !== '' ? 'ms365-shared' : 'ms365';
// 🔍 Display-only mirror of Mailer::effectiveSender() — read-only, never
//    used to send; the real resolution lives in _core/Mailer.php.
$effectiveFromAddr = $mailboxInForce !== '' ? $mailboxInForce : (string) (App::settings('mail.defaultFromAddress') ?? '');
$effectiveFromName = $mailboxInForce !== ''
    ? ($mailboxNameInForce !== '' ? $mailboxNameInForce : (string) (App::settings('mail.defaultFromName') ?? ''))
    : (string) (App::settings('mail.defaultFromName') ?? '');

// -- Most recent tblEmailLog row — "last send" indicator (#234) --
$lastSend = null;
$lsStmt = $mysqli->prepare('SELECT provider, status, httpCode, errorCode, sentAt FROM tblEmailLog ORDER BY emailLogID DESC LIMIT 1');
if ($lsStmt !== false) {
    $lsStmt->execute();
    $lastSend = $lsStmt->get_result()->fetch_assoc();
    $lsStmt->close();
}

// -- Google OAuth settings --
$googleSettings = [
    'auth.google.clientID'      => 'Client ID',
    'auth.google.clientSecret'  => 'Client Secret',
    'auth.google.redirectURI'   => 'Redirect URI',
    'auth.google.hostedDomain'  => 'Hosted Domain (optional)',
];

$googleStatus = [];
$googleAllSet = true;
foreach ($googleSettings as $key => $label) {
    $val = App::settings($key) ?? '';
    $isSet = ($val !== '');
    // hostedDomain is optional, don't count it as missing
    $isRequired = ($key !== 'auth.google.hostedDomain');
    $googleStatus[] = ['key' => $key, 'label' => $label, 'configured' => $isSet, 'required' => $isRequired];
    if ($isSet === false && $isRequired === true) {
        $googleAllSet = false;
    }
}

// -- Mail provider & Google email settings --
$mailProvider = App::settings('mail.provider') ?? 'ms365';

$googleMailSettings = [
    'mail.provider'                     => 'Mail Provider',
    'mail.google.serviceAccountKeyFile' => 'Service Account Key File',
    'mail.google.delegateUser'          => 'Delegate User (Sender)',
    'mail.defaultFromName'              => 'From Display Name (shared)',
];

$googleMailStatus = [];
$googleMailAllSet = true;
foreach ($googleMailSettings as $key => $label) {
    $val   = App::settings($key) ?? '';
    $isSet = ($val !== '');
    // 🔍 mail.provider and defaultFromName are always set, not critical for Google check
    $isRequired = ($key !== 'mail.provider' && $key !== 'mail.defaultFromName');
    $displayVal = '';
    if ($isSet === true) {
        if (strpos($key, 'KeyFile') !== false) {
            $displayVal = $val; // Show filename (not secret — it's just the filename)
        } elseif ($key === 'mail.provider') {
            $displayVal = strtoupper($val);
        } else {
            $displayVal = $val;
        }
    }
    $googleMailStatus[] = ['key' => $key, 'label' => $label, 'configured' => $isSet, 'required' => $isRequired, 'display' => $displayVal];
    if ($isSet === false && $isRequired === true) {
        $googleMailAllSet = false;
    }
}

// 🔍 Is the key file one the portal can use? MailerGoogle::keyFileProblem() is
//    the ONE judge (#598 item 9), asked by Mailer::canSend() and by the Google
//    sender too, so this page cannot say "Found" and "Configured" while sending
//    refuses. It used to ask is_readable() here itself, which said "Found" for
//    a name climbing out of the key folder ("../…") and for a file that is not
//    a key at all. The sentence says what is wrong; it is shown to the
//    administrator under the file name.
$keyFileName    = (string) (App::settings('mail.google.serviceAccountKeyFile') ?? '');
$keyFileProblem = $keyFileName !== '' ? MailerGoogle::keyFileProblem($keyFileName) : null;
$keyFileExists  = $keyFileName !== '' && $keyFileProblem === null;

// 🏷️ "Incomplete" is a red word, so it is kept for a card the portal is really using or somebody has
//    started filling in. A feature nobody has switched on or begun to set up reads "Not set up", in
//    a neutral colour: a fresh installation should not open on four red marks for things it never
//    asked for (#1263, A10). A card counts as IN USE when any value that only a person would have
//    typed is present, or (for the two mail cards) when it is the route mail is really sent by.
//    This only changes the badge: every Missing mark and every instruction below it is untouched,
//    so a genuine half-finished set-up is still red.
$anySet = static function (array $keys): bool {
    foreach ($keys as $k) {
        if (trim((string) (App::settings($k) ?? '')) !== '') {
            return true;
        }
    }
    return false;
};
$mailRouteChosen    = MailRoutes::chosenRoute();
$ms365OAuthInUse    = $anySet(['auth.ms365.enduser.clientID', 'auth.ms365.enduser.clientSecret', 'auth.ms365.enduser.redirectURI']);
$ms365GraphInUse    = $anySet(['auth.ms365.appwide.clientID', 'auth.ms365.appwide.clientSecret', 'mail.ms365.sharedMailbox'])
    || str_contains($mailRouteChosen, 'ms365') === true;
$googleOAuthInUse   = $anySet(['auth.google.clientID', 'auth.google.clientSecret', 'auth.google.redirectURI']);
$googleMailInUse    = $anySet(['mail.google.serviceAccountKeyFile', 'mail.google.delegateUser'])
    || str_contains($mailRouteChosen, 'google') === true;
$notSetUpBadge = '<span class="badge bg-secondary" data-not-set-up><i class="fa-solid fa-circle-minus me-1" aria-hidden="true"></i>Not set up</span>';

// -- Webhooks (#324) — count configured for the Webhooks card badge --
$webhookCount = 0;
$webhookSiteId = Site::id();
$stmt = $mysqli->prepare('SELECT COUNT(*) AS webhookTotal FROM tblWebhooks WHERE siteID = ?');
if ($stmt !== false) {
    $stmt->bind_param('i', $webhookSiteId);
    $stmt->execute();
    $webhookRow = $stmt->get_result()->fetch_assoc();
    $webhookCount = (int) ($webhookRow['webhookTotal'] ?? 0);
    $stmt->close();
}

// ============================================================================
// 🆕 May a Microsoft or Google sign-in make a NEW account? (#1042, D-185)
// ============================================================================
// Two boxes, each filled from ITS OWN level's row (#674): the installation's
// from InstallationSettings::value(), the open organisation's from its own row
// read directly — never from the merged settings, where the organisation's row
// has already won, so a Save that touched nothing would write the wrong level.
// A missing installation row reads as '1', which is what SsoNewAccounts does.
$ssoInstallValue = InstallationSettings::value(SsoNewAccounts::SETTING_KEY);
$ssoInstallAllows = SsoNewAccounts::levelAllows($ssoInstallValue);
$ssoOwnValue = null;
$ssoOwnUnread = false;
try {
    $ssoSite = Site::id();
    $ssoKey  = SsoNewAccounts::SETTING_KEY;
    $ssoRead = $mysqli->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ? LIMIT 1');
    $ssoRead->bind_param('si', $ssoKey, $ssoSite);
    $ssoRead->execute();
    $ssoRow = $ssoRead->get_result()->fetch_assoc();
    $ssoRead->close();
    $ssoOwnValue = $ssoRow === null ? null : (string) $ssoRow['settingValue'];
} catch (\Throwable $ssoReadFailed) {
    $ssoOwnUnread = true;
}
// An organisation row that does not refuse (a stored '1') changes nothing,
// because the stricter level wins, so it is shown as following.
$ssoOwnRefuses = $ssoOwnValue !== null && SsoNewAccounts::levelAllows($ssoOwnValue) === false;
$ssoInForce = SsoNewAccounts::allowed();

// 📄 Include header
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- 🔌 Integration Diagnostics -->
<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-plug-circle-check me-2" aria-hidden="true"></i>Integration diagnostics</h1>
        <p class="text-secondary mb-0">Test Microsoft 365 OAuth, Graph API email, and Google OAuth integrations.</p>
    </div>
    <a href="<?php echo htmlspecialchars(Site::url('admin'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1" aria-hidden="true"></i>Admin dashboard
    </a>
</div>

<?php
// 🧭 A16: the way to EVERY page under admin/integrations/. Most had no link from here, so
//    they were reachable only by typing the address. Each entry is a real page with a route
//    (tools/admin-lists-selftest.php compares this list with the folder, both ways: a page
//    added without a link here, or a link here to a page that is gone, fails it).
$hubPages = [
    ['admin/integrations/api-keys',          'fa-key',               'API keys',               'Keys for other programs to use the portal'],
    ['admin/integrations/email',             'fa-envelope',          'E-mail sending',          'How the portal sends e-mail, and its certificate check'],
    ['admin/integrations/email-templates',   'fa-envelope-open-text', 'E-mail wording',          'The wording of each e-mail the portal sends'],
    ['admin/integrations/chat-alerts',       'fa-comments',          'Chat alerts',            'Urgent notices in Slack, Teams or WhatsApp groups'],
    ['admin/integrations/whatsapp-public',   'fa-comment-dots', 'WhatsApp messages',       'Public messages waiting for approval'],
    ['admin/integrations/mailercloud',       'fa-paper-plane',       'Mailercloud',            'A mailing list kept in step with people who opted in'],
    ['admin/integrations/files',             'fa-folder-tree',       'OneDrive and Google Drive', 'Linking files from OneDrive or Google Drive'],
    ['admin/integrations/google-directory',  'fa-address-book',      'Google directory',       'Google Workspace people and groups'],
    ['admin/integrations/monitoring',        'fa-heart-pulse',       'Monitoring',             'An outside service that checks the portal is up'],
    ['admin/integrations/teams',             'fa-video',             'Microsoft Teams meetings', 'Making Teams meetings for events'],
    ['admin/integrations/zoom',              'fa-video',             'Zoom',                   'Making Zoom meetings for events'],
];
?>
<div class="card mb-4" data-integration-hub>
    <div class="card-header"><h2 class="h5 mb-0"><i class="fa-solid fa-plug me-2" aria-hidden="true"></i>More integrations</h2></div>
    <div class="card-body">
        <div class="row g-2">
            <?php foreach ($hubPages as $hubPage): ?>
                <div class="col-12 col-md-6 col-lg-4">
                    <a href="<?php echo htmlspecialchars(Site::url($hubPage[0]), ENT_QUOTES, 'UTF-8'); ?>" class="d-block text-decoration-none border rounded p-2 h-100">
                        <i class="fa-solid <?php echo htmlspecialchars($hubPage[1], ENT_QUOTES, 'UTF-8'); ?> me-1" aria-hidden="true"></i><strong><?php echo htmlspecialchars($hubPage[2], ENT_QUOTES, 'UTF-8'); ?></strong>
                        <div class="small text-muted"><?php echo htmlspecialchars($hubPage[3], ENT_QUOTES, 'UTF-8'); ?></div>
                    </a>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- ====================================================================== -->
<!-- 1️⃣ MS365 OAuth Login Configuration                                     -->
<!-- ====================================================================== -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0"><i class="fa-brands fa-microsoft me-2" aria-hidden="true"></i>MS365 OAuth Login</h5>
        <?php if ($ms365OAuthAllSet === true): ?>
            <span class="badge bg-success"><i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i>Configured</span>
        <?php else: ?>
            <?php if ($ms365OAuthInUse === true) { ?><span class="badge bg-danger"><i class="fa-solid fa-circle-xmark me-1" aria-hidden="true"></i>Incomplete</span><?php } else { echo $notSetUpBadge; } ?>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <p class="text-secondary small mb-3">
            These settings control end-user login via Microsoft 365. Configure them in
            <a href="<?php echo htmlspecialchars(Site::url('admin/settings'), ENT_QUOTES, 'UTF-8'); ?>">Admin Settings</a>.
        </p>
        <p class="small mb-3">
            <a href="<?php echo htmlspecialchars(Site::url('admin/integrations/sso-guide/microsoft'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-book-open me-1" aria-hidden="true"></i>Step-by-step guide: set up sign-in with Microsoft 365</a>
            &middot;
            <a href="<?php echo htmlspecialchars(Site::url('admin/integrations/sso-groups'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-users-gear me-1" aria-hidden="true"></i>Sign-in groups: roles from Microsoft groups</a>
            &middot;
            <a href="<?php echo htmlspecialchars(Site::url('admin/integrations/sso-gate'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-door-closed me-1" aria-hidden="true"></i>Who may sign in with Microsoft</a>
            &middot;
            <a href="<?php echo htmlspecialchars(Site::url('admin/integrations/directory-sync'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-address-book me-1" aria-hidden="true"></i>Directory sync: leavers and people not yet invited</a>
            &middot;
            <a href="<?php echo htmlspecialchars(Site::url('admin/integrations/shared-libraries'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-book-bookmark me-1" aria-hidden="true"></i>Shared libraries: SharePoint and Google shared drives</a>
        </p>
        <div class="portal-data-list">
            <?php foreach ($ms365OAuthStatus as $item): ?>
                <div class="portal-data-row">
                    <div class="col-12 col-md-4 fw-semibold"><?php echo htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="col-12 col-md-4 text-muted small font-monospace"><?php echo htmlspecialchars($item['key'], ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="col-12 col-md-4">
                        <?php if ($item['configured'] === true): ?>
                            <span class="badge bg-success"><i class="fa-solid fa-check me-1" aria-hidden="true"></i>Set</span>
                            <?php
                            // Show redirect URI value for easy Azure AD verification
                            if ($item['key'] === 'auth.ms365.enduser.redirectURI') {
                                $redirectVal = App::settings($item['key']) ?? '';
                                echo ' <code class="ms-2 small">' . htmlspecialchars($redirectVal, ENT_QUOTES, 'UTF-8') . '</code>';
                            }
                            ?>
                        <?php else: ?>
                            <span class="badge bg-danger"><i class="fa-solid fa-xmark me-1" aria-hidden="true"></i>Missing</span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- ====================================================================== -->
<!-- 🆕 New accounts by Microsoft or Google sign-in (#1042, D-185)           -->
<!-- ====================================================================== -->
<div class="card mb-4" id="sso-new-accounts">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0"><i class="fa-solid fa-user-plus me-2" aria-hidden="true"></i>New accounts by Microsoft or Google sign-in</h5>
        <?php if ($ssoInForce === true): ?>
            <span class="badge bg-secondary" data-sso-in-force="allow">Allowed here</span>
        <?php else: ?>
            <span class="badge bg-secondary" data-sso-in-force="refuse">Refused here</span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <p class="text-secondary small mb-3">
            When somebody signs in with Microsoft or Google and no account here is linked to them or has their
            e-mail address, the portal can make them a new account, or refuse. When it refuses, somebody signing in
            is told to ask an administrator for an invitation. This setting is only for somebody signing in: a
            member who is already signed in and links Microsoft or Google from their Account page is never given
            a new account, whatever is chosen here. They are told that sign-in could not be used with their
            account, and nothing on it changes. A member whose e-mail address changed after a backup was restored looks exactly like
            a newcomer, so making an account can give them a second, empty one. Refusing turns real newcomers away
            too. If either the installation or this organisation refuses, it is refused.
        </p>
        <?php if (App::isRootAdmin() === true): ?>
            <form method="POST" action="<?php echo htmlspecialchars(Site::url('admin/integrations/sso-accounts-save'), ENT_QUOTES, 'UTF-8'); ?>" class="mb-3">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="level" value="installation">
                <label class="form-label fw-semibold" for="sso-install-choice">For the whole installation (every organisation)</label>
                <div class="d-flex flex-column flex-sm-row gap-2">
                    <select class="form-select" id="sso-install-choice" name="choice">
                        <option value="1"<?php echo $ssoInstallAllows === true ? ' selected' : ''; ?>>Make a new account</option>
                        <option value="0"<?php echo $ssoInstallAllows === false ? ' selected' : ''; ?>>Refuse</option>
                    </select>
                    <button type="submit" class="btn btn-primary">Save</button>
                </div>
            </form>
        <?php else: ?>
            <p class="small mb-3">For the whole installation: <strong><?php echo $ssoInstallAllows === true ? 'a new account is made' : 'refused'; ?></strong>. Only a global administrator can change this.</p>
        <?php endif; ?>
        <?php if ($ssoOwnUnread === true): ?>
            <p class="small text-danger mb-0">This organisation's own choice could not be read, so it is not offered for changing now. Try again shortly.</p>
        <?php else: ?>
            <form method="POST" action="<?php echo htmlspecialchars(Site::url('admin/integrations/sso-accounts-save'), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="level" value="organisation">
                <label class="form-label fw-semibold" for="sso-own-choice">For this organisation</label>
                <div class="d-flex flex-column flex-sm-row gap-2">
                    <select class="form-select" id="sso-own-choice" name="choice">
                        <option value="follow"<?php echo $ssoOwnRefuses === false ? ' selected' : ''; ?>>Follow the installation's choice</option>
                        <option value="0"<?php echo $ssoOwnRefuses === true ? ' selected' : ''; ?>>Refuse here</option>
                    </select>
                    <button type="submit" class="btn btn-primary">Save</button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>

<!-- ====================================================================== -->
<!-- 2️⃣ MS365 Graph API — Configuration & Token Test                        -->
<!-- ====================================================================== -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0"><i class="fa-solid fa-key me-2" aria-hidden="true"></i>MS365 Graph API — Token &amp; Mail Config</h5>
        <?php if ($ms365GraphAllSet === true): ?>
            <span class="badge bg-success"><i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i>Configured</span>
        <?php else: ?>
            <?php if ($ms365GraphInUse === true) { ?><span class="badge bg-danger"><i class="fa-solid fa-circle-xmark me-1" aria-hidden="true"></i>Incomplete</span><?php } else { echo $notSetUpBadge; } ?>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <p class="text-secondary small mb-3">
            These settings are used by the <strong>app-level</strong> (client credentials) Graph API integration
            for sending email from a shared mailbox via <code>SendAs</code> / delegate access.
        </p>
        <div class="portal-data-list mb-4">
            <?php foreach ($ms365GraphStatus as $item): ?>
                <div class="portal-data-row">
                    <div class="col-12 col-md-3 fw-semibold"><?php echo htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="col-12 col-md-4 text-muted small font-monospace"><?php echo htmlspecialchars($item['key'], ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="col-12 col-md-5">
                        <?php if ($item['configured'] === true): ?>
                            <span class="badge bg-success"><i class="fa-solid fa-check me-1" aria-hidden="true"></i>Set</span>
                            <?php if ($item['display'] !== '' && $item['display'] !== '••••••••'): ?>
                                <code class="ms-2 small"><?php echo htmlspecialchars($item['display'], ENT_QUOTES, 'UTF-8'); ?></code>
                            <?php elseif ($item['display'] === '••••••••'): ?>
                                <span class="ms-2 text-muted small"><?php echo htmlspecialchars($item['display'], ENT_QUOTES, 'UTF-8'); ?></span>
                            <?php endif; ?>
                        <?php else: ?>
                            <span class="badge bg-danger"><i class="fa-solid fa-xmark me-1" aria-hidden="true"></i>Missing</span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- 🔑 Token Acquisition Test -->
        <h6 class="border-bottom pb-2 mb-3"><i class="fa-solid fa-vial me-2" aria-hidden="true"></i>Token Acquisition Test</h6>

        <?php if ($ms365GraphAllSet === false): ?>
            <div class="alert alert-warning small mb-0">
                <i class="fa-solid fa-triangle-exclamation me-2" aria-hidden="true"></i>
                Cannot test token acquisition — one or more Graph API settings are missing.
            </div>
        <?php else: ?>
            <?php if ($tokenResult !== null): ?>
                <div class="alert alert-<?php echo ($tokenResult['success'] === true) ? 'success' : 'danger'; ?> small" role="alert" aria-live="polite">
                    <i class="fa-solid fa-<?php echo ($tokenResult['success'] === true) ? 'circle-check' : 'circle-xmark'; ?> me-2" aria-hidden="true"></i>
                    <strong><?php echo ($tokenResult['success'] === true) ? 'Token Acquired' : 'Token Failed'; ?></strong>
                    — <?php echo htmlspecialchars($tokenResult['message'], ENT_QUOTES, 'UTF-8'); ?>
                    <?php if ($tokenResult['details'] !== ''): ?>
                        <pre class="mt-2 mb-0 p-2 bg-body-tertiary rounded small" style="white-space:pre-wrap;"><?php echo htmlspecialchars($tokenResult['details'], ENT_QUOTES, 'UTF-8'); ?></pre>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php // 🚧 Shown to a global administrator only: anybody else who posted it would be refused (see the top of this file). ?>
            <?php if ($isGlobalAdmin === true): ?>
            <form method="POST" action="<?php echo htmlspecialchars(Site::url('admin/integrations'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="action" value="test_token">
                <button type="submit" class="btn btn-outline-primary btn-sm">
                    <i class="fa-solid fa-key me-1" aria-hidden="true"></i>Test Token Acquisition
                </button>
            </form>
            <?php else: ?>
                <p class="small text-muted mb-0" data-global-admin-only="test_token">This test uses the whole installation&rsquo;s Microsoft 365 settings, so only a global administrator can run it.</p>
            <?php endif; ?>
        <?php endif; ?>

        <!-- 🏢 Shared-mailbox sending (#234) -->
        <h6 class="border-bottom pb-2 mb-3 mt-4"><i class="fa-solid fa-users-rectangle me-2" aria-hidden="true"></i>Shared-Mailbox Sending</h6>
        <p class="text-secondary small mb-3">
            When set, Graph <code>sendMail</code> is routed through this shared mailbox instead of
            <?php echo \Portal\Core\SettingLabels::mention('mail.defaultFromAddress'); ?> — same app-only client-credentials token, with an
            explicit <code>from</code> identity. Leave the mailbox blank to keep today's direct-send
            behaviour (this feature is OFF by default — empty mailbox = off, no separate toggle).
        </p>

        <div class="portal-data-list mb-3">
            <div class="portal-data-row">
                <div class="col-12 col-md-3 fw-semibold">Active mode</div>
                <div class="col-12 col-md-9">
                    <span class="badge bg-<?php echo ($ms365Mode === 'ms365-shared') ? 'primary' : 'secondary'; ?>">
                        <?php echo ($ms365Mode === 'ms365-shared') ? 'Shared mailbox (ms365-shared)' : 'Direct (mail.defaultFromAddress)'; ?>
                    </span>
                    <?php if ($effectiveFromAddr !== ''): ?>
                        <code class="ms-2 small"><?php echo htmlspecialchars($effectiveFromAddr, ENT_QUOTES, 'UTF-8'); ?></code>
                        <?php if ($effectiveFromName !== ''): ?>
                            <span class="text-muted small">(<?php echo htmlspecialchars($effectiveFromName, ENT_QUOTES, 'UTF-8'); ?>)</span>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php if ($lastSend !== null): ?>
                <div class="portal-data-row">
                    <div class="col-12 col-md-3 fw-semibold">Last send</div>
                    <div class="col-12 col-md-9">
                        <span class="badge bg-<?php echo ((string) $lastSend['status'] === 'sent') ? 'success' : 'danger'; ?>">
                            <?php echo htmlspecialchars(strtoupper((string) $lastSend['status']), ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                        <span class="text-muted small ms-2">
                            <?php echo htmlspecialchars(\Portal\Core\PlainLabels::value((string) $lastSend['provider']), ENT_QUOTES, 'UTF-8'); ?>
                            &middot; <?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment((string) $lastSend['sentAt'], 'Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8'); ?>
                            <?php if ((string) $lastSend['status'] === 'failed' && (string) $lastSend['errorCode'] !== ''): ?>
                                &middot; <code><?php echo htmlspecialchars((string) $lastSend['errorCode'], ENT_QUOTES, 'UTF-8'); ?></code>
                            <?php endif; ?>
                        </span>
                    </div>
                </div>
            <?php else: ?>
                <div class="portal-data-row">
                    <div class="col-12 col-md-3 fw-semibold">Last send</div>
                    <div class="col-12 col-md-9 text-muted small">No sends logged yet.</div>
                </div>
            <?php endif; ?>
        </div>

        <?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'install-wide-notice.php'; ?>

        <form method="POST" action="<?php echo htmlspecialchars(Site::url('admin/integrations/ms365-mail-save'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-2">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
            <div class="col-12 col-md-6">
                <label for="ms365_shared_mailbox" class="form-label small fw-semibold">Shared mailbox address</label>
                <input type="email" class="form-control form-control-sm" id="ms365_shared_mailbox" name="sharedMailbox"
                       placeholder="office@example.org"
                       value="<?php echo htmlspecialchars($sharedMailboxAddr, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="form-text small">Blank keeps sending from <?php echo \Portal\Core\SettingLabels::mention('mail.defaultFromAddress'); ?> (today's behaviour).</div>
            </div>
            <div class="col-12 col-md-6">
                <label for="ms365_shared_mailbox_name" class="form-label small fw-semibold">Display name</label>
                <input type="text" class="form-control form-control-sm" id="ms365_shared_mailbox_name" name="sharedMailboxName"
                       placeholder="Church Office"
                       value="<?php echo htmlspecialchars($sharedMailboxName, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="form-text small">Falls back to <?php echo \Portal\Core\SettingLabels::mention('mail.defaultFromName'); ?> when left blank.</div>
            </div>
            <div class="col-12 col-md-6">
                <div class="form-check mt-2">
                    <input type="checkbox" class="form-check-input" id="ms365_save_sent" name="saveToSentItems" value="1"
                           <?php echo ($saveToSentItems === true) ? 'checked' : ''; ?>>
                    <label class="form-check-label small" for="ms365_save_sent">
                        Keep a copy in the shared mailbox's Sent Items
                    </label>
                </div>
            </div>
            <div class="col-12 col-md-6">
                <label for="ms365_fallback_provider" class="form-label small fw-semibold">Fallback provider on Graph failure</label>
                <select class="form-select form-select-sm" id="ms365_fallback_provider" name="fallbackProvider">
                    <option value="" <?php echo ($fallbackProvider === '') ? 'selected' : ''; ?>>None — fail loudly (recommended)</option>
                    <option value="google" <?php echo ($fallbackProvider === 'google') ? 'selected' : ''; ?>>Google (Gmail API)</option>
                </select>
            </div>
            <div class="col-12">
                <button type="submit" class="btn btn-primary btn-sm">
                    <i class="fa-solid fa-floppy-disk me-1" aria-hidden="true"></i>Save Shared-Mailbox Settings
                </button>
            </div>
        </form>
    </div>
</div>

<!-- ====================================================================== -->
<!-- 3️⃣ MS365 Graph API — Send Test Email                                   -->
<!-- ====================================================================== -->
<div class="card mb-4">
    <div class="card-header">
        <h5 class="mb-0"><i class="fa-solid fa-envelope me-2" aria-hidden="true"></i>MS365 Graph API — Send Test Email</h5>
    </div>
    <div class="card-body">
        <p class="text-secondary small mb-3">
            Sends via <code>Portal\Core\Mailer::send()</code> — the exact path every portal email
            takes — from the effective sender
            (<strong><?php echo htmlspecialchars($effectiveFromAddr !== '' ? $effectiveFromAddr : 'not set', ENT_QUOTES, 'UTF-8'); ?></strong>,
            <span class="badge bg-<?php echo ($ms365Mode === 'ms365-shared') ? 'primary' : 'secondary'; ?>"><?php echo htmlspecialchars($ms365Mode, ENT_QUOTES, 'UTF-8'); ?></span>).
            This verifies Graph <code>Mail.Send</code> app-only permissions (and, when a shared mailbox is
            configured above, that it is inside the Application Access Policy scope).
        </p>

        <?php if ($ms365GraphAllSet === false): ?>
            <div class="alert alert-warning small mb-0">
                <i class="fa-solid fa-triangle-exclamation me-2" aria-hidden="true"></i>
                Cannot send test email — Graph API settings are incomplete.
            </div>
        <?php else: ?>
            <?php if ($emailResult !== null): ?>
                <div class="alert alert-<?php echo ($emailResult['success'] === true) ? 'success' : 'danger'; ?> small" role="alert" aria-live="polite">
                    <i class="fa-solid fa-<?php echo ($emailResult['success'] === true) ? 'circle-check' : 'circle-xmark'; ?> me-2" aria-hidden="true"></i>
                    <strong><?php echo ($emailResult['success'] === true) ? 'Email Sent' : 'Email Failed'; ?></strong>
                    — <?php echo htmlspecialchars($emailResult['message'], ENT_QUOTES, 'UTF-8'); ?>
                    <?php if ($emailResult['details'] !== ''): ?>
                        <pre class="mt-2 mb-0 p-2 bg-body-tertiary rounded small" style="white-space:pre-wrap;"><?php echo htmlspecialchars($emailResult['details'], ENT_QUOTES, 'UTF-8'); ?></pre>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php // 🚧 Shown to a global administrator only: this sends a real message through the installation's mail route. ?>
            <?php if ($isGlobalAdmin === true): ?>
            <form method="POST" action="<?php echo htmlspecialchars(Site::url('admin/integrations'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-2 align-items-end">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="action" value="send_test_email">
                <div class="col-12 col-md-6 col-lg-4">
                    <label for="test_recipient" class="form-label small fw-semibold">Recipient Email</label>
                    <input type="email" class="form-control form-control-sm" id="test_recipient" name="test_recipient"
                           placeholder="you@example.com" required
                           value="<?php echo htmlspecialchars($_SESSION['user_email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div class="col-12 col-md-auto">
                    <button type="submit" class="btn btn-primary btn-sm">
                        <i class="fa-solid fa-paper-plane me-1" aria-hidden="true"></i>Send Test Email
                    </button>
                </div>
            </form>
            <?php else: ?>
                <p class="small text-muted mb-0" data-global-admin-only="send_test_email">A test sends a real message through the mail route every organisation on this installation shares, so only a global administrator can send one.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<!-- ====================================================================== -->
<!-- 4️⃣ Google OAuth Configuration                                          -->
<!-- ====================================================================== -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0"><i class="fa-brands fa-google me-2" aria-hidden="true"></i>Google OAuth</h5>
        <?php if ($googleAllSet === true): ?>
            <span class="badge bg-success"><i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i>Configured</span>
        <?php else: ?>
            <?php if ($googleOAuthInUse === true) { ?><span class="badge bg-danger"><i class="fa-solid fa-circle-xmark me-1" aria-hidden="true"></i>Incomplete</span><?php } else { echo $notSetUpBadge; } ?>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <p class="text-secondary small mb-3">
            Google Workspace OAuth settings for user login. Configure in
            <a href="<?php echo htmlspecialchars(Site::url('admin/settings'), ENT_QUOTES, 'UTF-8'); ?>">Admin Settings</a>.
        </p>
        <p class="small mb-3">
            <a href="<?php echo htmlspecialchars(Site::url('admin/integrations/sso-guide/google'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-book-open me-1" aria-hidden="true"></i>Step-by-step guide: set up sign-in with Google Workspace</a>
        </p>
        <div class="portal-data-list">
            <?php foreach ($googleStatus as $item): ?>
                <div class="portal-data-row">
                    <div class="col-12 col-md-4 fw-semibold">
                        <?php echo htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8'); ?>
                    </div>
                    <div class="col-12 col-md-4 text-muted small font-monospace"><?php echo htmlspecialchars($item['key'], ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="col-12 col-md-4">
                        <?php if ($item['configured'] === true): ?>
                            <span class="badge bg-success"><i class="fa-solid fa-check me-1" aria-hidden="true"></i>Set</span>
                        <?php elseif ($item['required'] === false): ?>
                            <span class="badge bg-secondary"><i class="fa-solid fa-minus me-1" aria-hidden="true"></i>Optional</span>
                        <?php else: ?>
                            <span class="badge bg-danger"><i class="fa-solid fa-xmark me-1" aria-hidden="true"></i>Missing</span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- ====================================================================== -->
<!-- 5️⃣ Google Email — Gmail API Configuration & Test                        -->
<!-- ====================================================================== -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0"><i class="fa-solid fa-envelope me-2" aria-hidden="true"></i>Google Email — Gmail API</h5>
        <?php if ($googleMailAllSet === true && $keyFileExists === true): ?>
            <span class="badge bg-success"><i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i>Configured</span>
        <?php else: ?>
            <?php if ($googleMailInUse === true) { ?><span class="badge bg-danger"><i class="fa-solid fa-circle-xmark me-1" aria-hidden="true"></i>Incomplete</span><?php } else { echo $notSetUpBadge; } ?>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <p class="text-secondary small mb-3">
            Google Workspace email sending via the Gmail API using a service account with domain-wide delegation.
            The service account impersonates the delegate user to send from a shared/generic mailbox.
        </p>

        <!-- 📋 Settings status -->
        <div class="portal-data-list mb-4">
            <?php foreach ($googleMailStatus as $item): ?>
                <div class="portal-data-row">
                    <div class="col-12 col-md-3 fw-semibold"><?php echo htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="col-12 col-md-4 text-muted small font-monospace"><?php echo htmlspecialchars($item['key'], ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="col-12 col-md-5">
                        <?php if ($item['configured'] === true): ?>
                            <span class="badge bg-success"><i class="fa-solid fa-check me-1" aria-hidden="true"></i>Set</span>
                            <?php if ($item['display'] !== ''): ?>
                                <code class="ms-2 small"><?php echo htmlspecialchars($item['display'], ENT_QUOTES, 'UTF-8'); ?></code>
                            <?php endif; ?>
                        <?php elseif ($item['required'] === false): ?>
                            <span class="badge bg-secondary"><i class="fa-solid fa-minus me-1" aria-hidden="true"></i>Optional</span>
                        <?php else: ?>
                            <span class="badge bg-danger"><i class="fa-solid fa-xmark me-1" aria-hidden="true"></i>Missing</span>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>

            <!-- 📂 Key file existence check -->
            <?php if ($keyFileName !== ''): ?>
                <div class="portal-data-row">
                    <div class="col-12 col-md-3 fw-semibold">Key File on Disk</div>
                    <div class="col-12 col-md-4 text-muted small font-monospace">_auth_keys/<?php echo htmlspecialchars($keyFileName, ENT_QUOTES, 'UTF-8'); ?></div>
                    <div class="col-12 col-md-5">
                        <?php if ($keyFileExists === true): ?>
                            <span class="badge bg-success" data-key-file="usable"><i class="fa-solid fa-check me-1" aria-hidden="true"></i>Found</span>
                        <?php else: ?>
                            <span class="badge bg-danger" data-key-file="unusable"><i class="fa-solid fa-xmark me-1" aria-hidden="true"></i>Cannot be used</span>
                            <div class="small text-danger mt-1">Still needed: <?php echo htmlspecialchars((string) $keyFileProblem, ENT_QUOTES, 'UTF-8'); ?></div>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <!-- 📧 Active provider indicator -->
        <div class="alert alert-<?php echo ($mailProvider === 'google') ? 'primary' : 'secondary'; ?> small mb-3">
            <i class="fa-solid fa-toggle-<?php echo ($mailProvider === 'google') ? 'on' : 'off'; ?> me-2" aria-hidden="true"></i>
            <strong>Active mail provider:</strong>
            <code><?php echo htmlspecialchars(strtoupper($mailProvider), ENT_QUOTES, 'UTF-8'); ?></code>
            <?php if ($mailProvider !== 'google'): ?>
                — Set <code>mail.provider = google</code> in Settings to use Gmail API.
            <?php else: ?>
                — Gmail API is the active email backend.
            <?php endif; ?>
        </div>

        <!-- 📧 Send Test Email -->
        <h6 class="border-bottom pb-2 mb-3"><i class="fa-solid fa-vial me-2" aria-hidden="true"></i>Send Test Email via Gmail API</h6>

        <?php if ($googleMailAllSet === false || $keyFileExists === false): ?>
            <div class="alert alert-warning small mb-0">
                <i class="fa-solid fa-triangle-exclamation me-2" aria-hidden="true"></i>
                Cannot send test email — Google email settings are incomplete or key file is missing.
            </div>
        <?php else: ?>
            <?php if ($googleEmailResult !== null): ?>
                <div class="alert alert-<?php echo ($googleEmailResult['success'] === true) ? 'success' : 'danger'; ?> small" role="alert" aria-live="polite">
                    <i class="fa-solid fa-<?php echo ($googleEmailResult['success'] === true) ? 'circle-check' : 'circle-xmark'; ?> me-2" aria-hidden="true"></i>
                    <strong><?php echo ($googleEmailResult['success'] === true) ? 'Email Sent' : 'Email Failed'; ?></strong>
                    — <?php echo htmlspecialchars($googleEmailResult['message'], ENT_QUOTES, 'UTF-8'); ?>
                    <?php if ($googleEmailResult['details'] !== ''): ?>
                        <pre class="mt-2 mb-0 p-2 bg-body-tertiary rounded small" style="white-space:pre-wrap;"><?php echo htmlspecialchars($googleEmailResult['details'], ENT_QUOTES, 'UTF-8'); ?></pre>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <?php // 🚧 Shown to a global administrator only: this sends a real message as the installation's Google sender. ?>
            <?php if ($isGlobalAdmin === true): ?>
            <form method="POST" action="<?php echo htmlspecialchars(Site::url('admin/integrations'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-2 align-items-end">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="action" value="send_google_test_email">
                <div class="col-12 col-md-6 col-lg-4">
                    <label for="google_test_recipient" class="form-label small fw-semibold">Recipient Email</label>
                    <input type="email" class="form-control form-control-sm" id="google_test_recipient" name="test_recipient"
                           placeholder="you@example.com" required
                           value="<?php echo htmlspecialchars($_SESSION['user_email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div class="col-12 col-md-auto">
                    <button type="submit" class="btn btn-primary btn-sm">
                        <i class="fa-brands fa-google me-1" aria-hidden="true"></i>Send Test Email via Gmail
                    </button>
                </div>
            </form>
            <?php else: ?>
                <p class="small text-muted mb-0" data-global-admin-only="send_google_test_email">A test sends a real message as the Google sender every organisation on this installation shares, so only a global administrator can send one.</p>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<!-- ====================================================================== -->
<!-- 6️⃣ Cloudflare Stream — Event Team Hub video playback (#386)             -->
<!-- ====================================================================== -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0"><i class="fa-solid fa-video me-2" aria-hidden="true"></i>Cloudflare Stream</h5>
        <?php
        $cfStreamEnabled = ((string) (App::settings('cfstream.enabled') ?? 'false')) === 'true';
        ?>
        <?php if ($cfStreamEnabled === true): ?>
            <span class="badge bg-success"><i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i>Enabled</span>
        <?php else: ?>
            <span class="badge bg-secondary"><i class="fa-solid fa-circle-minus me-1" aria-hidden="true"></i>Disabled</span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <p class="text-secondary small mb-3">
            Signing key + video-playback settings for the Calendar <a href="<?php echo htmlspecialchars(Site::url('calendar'), ENT_QUOTES, 'UTF-8'); ?>">Team Hub</a>'s
            YouTube / Vimeo / Cloudflare Stream video grid (#386).
        </p>
        <a href="<?php echo htmlspecialchars(Site::url('admin/integrations/cloudflare-stream'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary btn-sm">
            <i class="fa-solid fa-arrow-right me-1" aria-hidden="true"></i>Manage Cloudflare Stream
        </a>
    </div>
</div>

<!-- ====================================================================== -->
<!-- 6️⃣b what3words — Location addressing (#456)                            -->
<!-- ====================================================================== -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0"><i class="fa-solid fa-location-crosshairs me-2" aria-hidden="true"></i>what3words</h5>
        <?php
        $w3wEnabled = ((string) (App::settings('w3w.enabled') ?? 'false')) === 'true';
        ?>
        <?php if ($w3wEnabled === true): ?>
            <span class="badge bg-success"><i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i>Enabled</span>
        <?php else: ?>
            <span class="badge bg-secondary"><i class="fa-solid fa-circle-minus me-1" aria-hidden="true"></i>Disabled (manual entry always works)</span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <p class="text-secondary small mb-3">
            Address a 3m square with three simple words. The <code>///word.word.word</code> field is
            always available for manual entry across Events, Venues, Resources and Asset Locations —
            this integration adds validation, coordinate conversion, and typing autosuggest.
        </p>
        <a href="<?php echo htmlspecialchars(Site::url('admin/integrations/what3words'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary btn-sm">
            <i class="fa-solid fa-arrow-right me-1" aria-hidden="true"></i>Manage what3words
        </a>
    </div>
</div>

<!-- ====================================================================== -->
<!-- 6️⃣c Geocoding — Address ↔ coordinates (#456)                          -->
<!-- ====================================================================== -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0"><i class="fa-solid fa-earth-europe me-2" aria-hidden="true"></i>Geocoding</h5>
        <?php
        $geoHasKey = ((string) (App::settings('geo.google.apiKey') ?? '')) !== '';
        ?>
        <?php if ($geoHasKey === true): ?>
            <span class="badge bg-success"><i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i>Google configured</span>
        <?php else: ?>
            <span class="badge bg-secondary"><i class="fa-solid fa-circle-minus me-1" aria-hidden="true"></i>Nominatim only</span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <p class="text-secondary small mb-3">
            Address <i class="fa-solid fa-arrow-right" aria-hidden="true"></i> coordinates (one way only).
            Google first when a key is set, then OpenStreetMap Nominatim when Google has no usable answer
            or there is no key. The portal waits about a second between its own calls to Nominatim, but
            two look-ups made at the same moment are not held apart. Usable answers are kept.
        </p>
        <?php
        // 🗝️ The Ordnance Survey key (D-290): said in words, from the same helper the Geocoding
        //    page uses. Never the key, never part of it.
        $osKeyWhose = \Portal\Core\OsKey::status(App::db(), Site::id())['whose'];
        $osKeyWords = [
            \Portal\Core\OsKey::WHOSE_OWN          => ['success', 'Ordnance Survey key: stored (this organisation\'s own)'],
            \Portal\Core\OsKey::WHOSE_INSTALLATION => ['success', 'Ordnance Survey key: stored (the installation\'s)'],
            \Portal\Core\OsKey::WHOSE_PROBLEM      => ['warning text-dark', 'Ordnance Survey key: stored but cannot be read'],
            \Portal\Core\OsKey::WHOSE_NONE         => ['secondary', 'Ordnance Survey key: not set'],
        ];
        ?>
        <p class="mb-3"><span class="badge bg-<?php echo $osKeyWords[$osKeyWhose][0]; ?>" data-os-key-card="<?php echo htmlspecialchars($osKeyWhose, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($osKeyWords[$osKeyWhose][1], ENT_QUOTES, 'UTF-8'); ?></span></p>
        <a href="<?php echo htmlspecialchars(Site::url('admin/integrations/geocoding'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary btn-sm">
            <i class="fa-solid fa-arrow-right me-1" aria-hidden="true"></i>Manage Geocoding
        </a>
    </div>
</div>

<!-- ====================================================================== -->
<!-- 6️⃣d UK government services — bank holidays, GOV.UK, Ordnance Survey (D-291) -->
<!-- ====================================================================== -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0"><i class="fa-solid fa-landmark me-2" aria-hidden="true"></i>UK government services</h5>
        <?php
        // 🇬🇧 How many of the built services THIS organisation has on, from the one class that decides.
        $ukOn = 0;
        foreach (\Portal\Core\UkGovServices::services() as $ukService) {
            if (\Portal\Core\UkGovServices::whyNotAllowed(App::db(), Site::id(), $ukService) === null) {
                $ukOn++;
            }
        }
        ?>
        <span class="badge bg-<?php echo $ukOn > 0 ? 'success' : 'secondary'; ?>" data-uk-services-on="<?php echo (int) $ukOn; ?>"><?php echo $ukOn > 0 ? (int) $ukOn . ' switched on' : 'All off'; ?></span>
    </div>
    <div class="card-body">
        <p class="text-secondary small mb-3">
            Bank holidays, GOV.UK pages and Ordnance Survey postcode look-ups. Every one is off until an
            administrator of this organisation switches it on, and none is sent a member&rsquo;s details.
            We are not part of the government.
        </p>
        <a href="<?php echo htmlspecialchars(Site::url('admin/integrations/uk-services'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary btn-sm">
            <i class="fa-solid fa-arrow-right me-1" aria-hidden="true"></i>Manage UK government services
        </a>
    </div>
</div>

<!-- ====================================================================== -->
<!-- 6️⃣e The Adventist church organisation list (D-298)                      -->
<!-- ====================================================================== -->
<?php
// ⛪ Shown to churches only, from the one class that decides.
$clWhy = \Portal\Core\ChurchList::whyNotAllowed(App::db(), Site::id());
if ($clWhy !== \Portal\Core\ChurchList::WHY_NOT_CHURCH):
?>
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0"><i class="fa-solid fa-church me-2" aria-hidden="true"></i>Adventist church organisation list</h5>
        <span class="badge bg-<?php echo $clWhy === null ? 'success' : 'secondary'; ?>" data-church-list-on="<?php echo $clWhy === null ? '1' : '0'; ?>"><?php echo $clWhy === null ? 'Switched on' : 'Off'; ?></span>
    </div>
    <div class="card-body">
        <p class="text-secondary small mb-3">
            Show your members which union and conference your organisation belongs to, from the Seventh-day
            Adventist Church&rsquo;s published list. It is off until you switch it on, and nothing about any
            person is sent.
        </p>
        <a href="<?php echo htmlspecialchars(Site::url('admin/integrations/church-list'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary btn-sm">
            <i class="fa-solid fa-arrow-right me-1" aria-hidden="true"></i>Manage the church list
        </a>
    </div>
</div>
<?php endif; ?>

<!-- ====================================================================== -->
<!-- 7️⃣ Webhooks — Outbound Event Notifications (#324)                      -->
<!-- ====================================================================== -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0"><i class="fa-solid fa-tower-broadcast me-2" aria-hidden="true"></i>Webhooks</h5>
        <?php if ($webhookCount > 0): ?>
            <span class="badge bg-success"><i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i><?php echo (int) $webhookCount; ?> configured</span>
        <?php else: ?>
            <span class="badge bg-secondary"><i class="fa-solid fa-circle-minus me-1" aria-hidden="true"></i>None configured</span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <p class="text-secondary small mb-3">
            POST a signed JSON payload to an external URL whenever a subscribed portal event fires
            (e.g. <code>prayer-requests.created</code>, <code>expenses.approved</code>, or <code>all</code>).
            Create, pause, and delete webhooks — the signing secret is shown once at creation.
        </p>
        <a href="<?php echo htmlspecialchars(Site::url('admin/integrations/webhooks'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary btn-sm">
            <i class="fa-solid fa-arrow-right me-1" aria-hidden="true"></i>Manage Webhooks
        </a>
    </div>
</div>

<!-- ====================================================================== -->
<!-- 8️⃣ Web Push — "We're live now" + service reminders (#322)              -->
<!-- ====================================================================== -->
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h5 class="mb-0"><i class="fa-solid fa-bell me-2" aria-hidden="true"></i>Web Push</h5>
        <?php
        $pushConfigured = WebPush::isConfigured();
        ?>
        <?php if ($pushConfigured === true): ?>
            <span class="badge bg-success"><i class="fa-solid fa-circle-check me-1" aria-hidden="true"></i>Configured</span>
        <?php else: ?>
            <span class="badge bg-secondary"><i class="fa-solid fa-circle-minus me-1" aria-hidden="true"></i>Inert — not configured</span>
        <?php endif; ?>
    </div>
    <div class="card-body">
        <p class="text-secondary small mb-3">
            Browser push notifications for "we're live now" and upcoming-service reminders — VAPID
            (RFC 8292) signed, RFC 8291 end-to-end encrypted. No third-party account needed.
        </p>
        <a href="<?php echo htmlspecialchars(Site::url('admin/integrations/push'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-primary btn-sm">
            <i class="fa-solid fa-arrow-right me-1" aria-hidden="true"></i>Manage Web Push
        </a>
    </div>
</div>

<!-- 📋 Permissions Reference -->
<div class="card border-0 bg-body-tertiary">
    <div class="card-body">
        <h6><i class="fa-solid fa-info-circle me-2" aria-hidden="true"></i>Azure AD &amp; Google Workspace Permissions Reference</h6>
        <div class="small text-secondary">
            <p class="mb-2">For <strong>end-user OAuth login</strong>, the Azure AD app registration needs:</p>
            <ul class="mb-3">
                <li>API Permissions: <code>openid</code>, <code>email</code>, <code>profile</code>, <code>offline_access</code>, <code>User.Read</code> (Delegated)</li>
                <li>Redirect URI configured to match <?php echo \Portal\Core\SettingLabels::mention('auth.ms365.enduser.redirectURI'); ?></li>
            </ul>
            <p class="mb-2">For <strong>app-level Graph API email</strong> (#234 — direct or shared-mailbox), the Azure AD app needs:</p>
            <ul class="mb-3">
                <li>API Permissions: <code>Mail.Send</code> (Application — not Delegated)</li>
                <li>Admin consent granted for the <code>Mail.Send</code> permission</li>
                <li>No Exchange "Send As" / "Full Access" grant is required on the mailbox itself — application
                    <code>Mail.Send</code> lets the app send as ANY mailbox in the tenant. That breadth is why an
                    <a href="https://learn.microsoft.com/en-us/graph/auth-limit-mailbox-access" target="_blank" rel="noopener">
                        Application Access Policy</a> (or its RBAC-for-Applications successor) scoped to the shared
                    mailbox is strongly recommended once one is configured below</li>
                <li>Set the <strong>Shared-Mailbox Sending</strong> fields above (in the MS365 Graph API card) to
                    route through a dedicated shared mailbox instead of <?php echo \Portal\Core\SettingLabels::mention('mail.defaultFromAddress'); ?> — see
                    <a href="<?php echo htmlspecialchars(Site::url('help/admin'), ENT_QUOTES, 'UTF-8'); ?>#ms365-shared-mailbox">the admin guide</a> for the full owner runbook</li>
            </ul>
            <p class="mb-2">For <strong>Google Workspace email sending</strong> (Gmail API via service account):</p>
            <ul class="mb-0">
                <li>Create a service account in Google Cloud Console with a JSON key</li>
                <li>Enable the Gmail API in the project</li>
                <li>Enable domain-wide delegation on the service account</li>
                <li>In Google Workspace Admin Console, authorise the service account client ID with scope: <code>https://www.googleapis.com/auth/gmail.send</code></li>
                <li>Upload the JSON key file to <code>_auth_keys/</code> on the server</li>
                <li>Set <?php echo \Portal\Core\SettingLabels::mention('mail.google.serviceAccountKeyFile'); ?> to the filename and <?php echo \Portal\Core\SettingLabels::mention('mail.google.delegateUser'); ?> to the sender address</li>
            </ul>
        </div>
    </div>
</div>

<?php
// 📄 Include footer
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';

// ============================================================================
// 🔧 Helper functions (defined after output to keep template clean)
// ============================================================================

/**
 * 🔑 Test acquiring an app-level access token from Microsoft Graph.
 *
 * Uses the client-credentials flow (same as Mailer::accessToken) but returns
 * diagnostic information instead of throwing on failure.
 *
 * @return array{success: bool, message: string, details: string}
 */
function testGraphToken(): array
{
    global $SETTINGS;

    $cid    = $SETTINGS['auth']['ms365']['appwide']['clientID'] ?? '';
    $sec    = $SETTINGS['auth']['ms365']['appwide']['clientSecret'] ?? '';
    $tenant = $SETTINGS['auth']['ms365']['tenantID'] ?? '';

    if ($cid === '' || $sec === '' || $tenant === '') {
        return ['success' => false, 'message' => 'Required settings missing.', 'details' => ''];
    }

    $url  = 'https://login.microsoftonline.com/' . $tenant . '/oauth2/v2.0/token';
    $post = [
        'client_id'     => $cid,
        'client_secret' => $sec,
        'grant_type'    => 'client_credentials',
        'scope'         => 'https://graph.microsoft.com/.default',
    ];

    $ch = curl_init($url);
    if ($ch === false) {
        Logger::activity('IntegrationTest', 'Graph token test failed — curl_init() returned false');
        return ['success' => false, 'message' => 'curl_init() failed.', 'details' => ''];
    }

    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($post),
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $resp     = curl_exec($ch);
    $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlErr  = curl_error($ch);
    // No curl_close() here: the handle has been an object since PHP 8.0 and is
    // freed when it goes out of scope. The call has done nothing since then,
    // and PHP 8.5 raises a "deprecated" notice every time it runs (#673).

    if ($resp === false) {
        // #990: a fixed sentence in the activity log; cURL's own words go to
        //    the Errors page (any e-mail address removed, D-174).
        Logger::activity('IntegrationTest', 'Graph token test failed: the request did not complete; the reason is on the Errors page');
        Logger::errorPlatform('Microsoft', 'Warning', 'GRAPH_TOKEN_TEST_FAIL', 'Graph token test failed', $curlErr);
        return ['success' => false, 'message' => 'cURL request failed.', 'details' => $curlErr];
    }

    $data = json_decode((string) $resp, true);

    if ($httpCode >= 200 && $httpCode < 300 && isset($data['access_token']) === true) {
        $expiresIn = (int) ($data['expires_in'] ?? 0);
        $expiryStr = ($expiresIn > 0) ? gmdate('H:i:s', $expiresIn) : 'unknown';
        Logger::activity('IntegrationTest', 'Graph token test succeeded (expires in ' . $expiresIn . 's)');
        return [
            'success' => true,
            'message' => 'Token acquired successfully. Expires in ' . $expiryStr . ' (' . $expiresIn . ' seconds).',
            'details' => 'Token type: ' . ($data['token_type'] ?? 'unknown'),
        ];
    }

    // 🔍 Extract error details from the response
    $errCode = $data['error'] ?? 'unknown';
    $errDesc = $data['error_description'] ?? 'No description provided.';
    // #990: the activity log keeps the HTTP status and the OAuth error CODE,
    //    which is a word from the standard's fixed list (invalid_client and
    //    so on) - never the description beside it, and never anything that
    //    is not shaped like such a code.
    $codeWord = is_string($errCode) === true && preg_match('/^[a-z_]{1,64}$/', $errCode) === 1 ? $errCode : 'another error';
    Logger::activity('IntegrationTest', 'Graph token test failed — HTTP ' . $httpCode . ': ' . $codeWord);

    return [
        'success' => false,
        'message' => 'HTTP ' . $httpCode . ' — ' . $errCode,
        'details' => $errDesc,
    ];
}

/**
 * 📧 Send a test email through the REAL production path — `Mailer::send()`
 * (#234 §6.1 / plan Q8). This used to duplicate the token+sendMail cURL
 * flow inline, which meant the test could pass while the real path (with
 * its own from/sender shape, error handling, shared-mailbox routing) had
 * silently drifted. Routing through Mailer::send() removes that drift
 * risk permanently — whatever this button proves also proves the real
 * send path, including the new shared-mailbox mode and its tblEmailLog
 * row. The standalone Token Acquisition Test above keeps its own
 * diagnostic value regardless.
 *
 * @param string $recipient The email address to send the test to
 *
 * @return array{success: bool, message: string, details: string}
 */
function sendTestEmail(string $recipient): array
{
    global $SETTINGS, $mysqli;

    $siteName  = htmlspecialchars($SETTINGS['site']['name'] ?? 'Portal', ENT_QUOTES, 'UTF-8');
    $timestamp = date('Y-m-d H:i:s T');

    $htmlBody = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"></head>'
        . '<body style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;font-size:14px;color:#212529;background:#f8f9fa;margin:0;padding:20px;">'
        . '<div style="max-width:600px;margin:0 auto;background:#fff;border-radius:8px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,.1);">'
        . '<div style="background:#0d6efd;color:#fff;padding:16px 24px;">'
        . '<h2 style="margin:0;font-size:18px;">Integration Test Email</h2>'
        . '</div>'
        . '<div style="padding:24px;">'
        . '<p>This is a <strong>test email</strong> sent from the ' . $siteName . ' Integration Diagnostics page, via <code>Portal\\Core\\Mailer::send()</code> — the same path every other portal email takes.</p>'
        . '<p style="color:#6c757d;font-size:12px;">If you received this email, the configured MS365 Graph identity (direct or shared-mailbox) is working correctly.</p>'
        . '</div>'
        . '<div style="padding:16px 24px;background:#f8f9fa;border-top:1px solid #dee2e6;font-size:12px;color:#6c757d;text-align:center;">'
        . 'Sent by ' . $siteName . ' Integration Diagnostics &mdash; ' . $timestamp
        . '</div>'
        . '</div></body></html>';

    $subject = '[' . ($SETTINGS['site']['name'] ?? 'Portal') . '] Integration Test Email — ' . $timestamp;

    $ok = false;
    $exceptionMsg = '';
    try {
        $ok = \Portal\Core\Mailer::send($recipient, $subject, $htmlBody);
    } catch (\Throwable $ex) {
        $exceptionMsg = $ex->getMessage();
    }

    // 🔍 Surface the just-written tblEmailLog row as the diagnostic detail
    //    — provider/mode, HTTP code, and Graph's own error code, never a
    //    token or secret (Mailer::logSend() never records either).
    $detail = '';
    $lsStmt = $mysqli->prepare('SELECT provider, httpCode, errorCode, errorDetail FROM tblEmailLog ORDER BY emailLogID DESC LIMIT 1');
    if ($lsStmt !== false) {
        $lsStmt->execute();
        $row = $lsStmt->get_result()->fetch_assoc();
        $lsStmt->close();
        if ($row !== null) {
            $detail = 'Provider: ' . $row['provider']
                . ' | HTTP ' . ($row['httpCode'] ?? '—')
                . ((string) $row['errorCode'] !== '' ? ' | ' . $row['errorCode'] : '')
                . ((string) $row['errorDetail'] !== '' ? ' — ' . $row['errorDetail'] : '');
        }
    }
    if ($exceptionMsg !== '') {
        $detail = trim('Exception: ' . $exceptionMsg . ($detail !== '' ? ' | ' . $detail : ''));
    }

    // ⏳ THE MAIL QUEUE (#592). send() also answers true for a message it has
    //    only KEPT to send later (the hourly limit has no room, or a fault
    //    with the mail route is on record). That is not a test that passed,
    //    and this used to report it as "Email sent".
    if ($ok === true && \Portal\Core\Mailer::lastIsWaiting() === true) {
        // #933: the address a test went to is NOT written into the log's words.
        //    It is somebody's e-mail address — often a member's own — and words
        //    are the one part of a record an erasure cannot empty. The page that
        //    pressed the button shows it to the administrator at the time.
        Logger::activity('IntegrationTest', 'Test email was not sent: it is waiting in the mail queue');
        return [
            'success' => false,
            'message' => 'The test e-mail was NOT sent: the portal kept it in the mail queue to send later. The detail below says why, and the health page says whether waiting mail is being sent.',
            'details' => $detail,
        ];
    }

    if ($ok === true) {
        // #933: no address in the words (see above).
        Logger::activity('IntegrationTest', 'Test email sent successfully');
        return [
            'success' => true,
            'message' => 'Email sent to ' . $recipient . '.',
            'details' => $detail,
        ];
    }

    // #933: no address in the words (see above).
    Logger::activity('IntegrationTest', 'Test email failed');
    return [
        'success' => false,
        'message' => $exceptionMsg !== '' ? 'Mailer threw an exception — see detail below.' : 'Mailer returned false — see detail below.',
        'details' => $detail,
    ];
}

/**
 * 📧 Send a test email via the Gmail API using service account delegation.
 *
 * @param string $recipient The email address to send the test to
 *
 * @return array{success: bool, message: string, details: string}
 */
function sendGoogleTestEmail(string $recipient): array
{
    global $SETTINGS;

    $delegateUser = $SETTINGS['mail']['google']['delegateUser'] ?? '';
    $fromName     = $SETTINGS['mail']['defaultFromName'] ?? 'Portal';
    $siteName     = htmlspecialchars($SETTINGS['site']['name'] ?? 'Portal', ENT_QUOTES, 'UTF-8');
    $timestamp    = date('Y-m-d H:i:s T');

    if ($delegateUser === '') {
        return ['success' => false, 'message' => 'Delegate user not configured.', 'details' => ''];
    }

    $htmlBody = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"></head>'
        . '<body style="font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;font-size:14px;color:#212529;background:#f8f9fa;margin:0;padding:20px;">'
        . '<div style="max-width:600px;margin:0 auto;background:#fff;border-radius:8px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,.1);">'
        . '<div style="background:#ea4335;color:#fff;padding:16px 24px;">'
        . '<h2 style="margin:0;font-size:18px;">Google Email Integration Test</h2>'
        . '</div>'
        . '<div style="padding:24px;">'
        . '<p>This is a <strong>test email</strong> sent from the ' . $siteName . ' Integration Diagnostics page.</p>'
        . '<table style="border-collapse:collapse;margin:1em 0;width:100%;max-width:500px;">'
        . '<tr><td style="padding:6px 12px;border:1px solid #dee2e6;font-weight:bold;">From (Delegate User)</td>'
        . '<td style="padding:6px 12px;border:1px solid #dee2e6;">' . htmlspecialchars($delegateUser, ENT_QUOTES, 'UTF-8') . '</td></tr>'
        . '<tr><td style="padding:6px 12px;border:1px solid #dee2e6;font-weight:bold;">Display Name</td>'
        . '<td style="padding:6px 12px;border:1px solid #dee2e6;">' . htmlspecialchars($fromName, ENT_QUOTES, 'UTF-8') . '</td></tr>'
        . '<tr><td style="padding:6px 12px;border:1px solid #dee2e6;font-weight:bold;">Sent At</td>'
        . '<td style="padding:6px 12px;border:1px solid #dee2e6;">' . $timestamp . '</td></tr>'
        . '<tr><td style="padding:6px 12px;border:1px solid #dee2e6;font-weight:bold;">API Method</td>'
        . '<td style="padding:6px 12px;border:1px solid #dee2e6;">Gmail API — service account delegation + users.messages.send</td></tr>'
        . '</table>'
        . '<p style="color:#6c757d;font-size:12px;">If you received this email, Gmail API service account delegation is working correctly.</p>'
        . '</div>'
        . '<div style="padding:16px 24px;background:#f8f9fa;border-top:1px solid #dee2e6;font-size:12px;color:#6c757d;text-align:center;">'
        . 'Sent by ' . $siteName . ' Integration Diagnostics &mdash; ' . $timestamp
        . '</div>'
        . '</div></body></html>';

    $subject = '[' . ($SETTINGS['site']['name'] ?? 'Portal') . '] Google Email Integration Test — ' . $timestamp;

    try {
        $result = MailerGoogle::send([$recipient], $subject, $htmlBody);

        if ($result === true) {
            // #933: neither address in the words — the recipient and the
            //    mailbox the portal sends as are both somebody's e-mail
            //    address. The answer below shows them at the time.
            Logger::activity('IntegrationTest', 'Google test email sent successfully');
            return [
                'success' => true,
                'message' => 'Email sent to ' . $recipient . ' from delegate user ' . $delegateUser . '.',
                'details' => '',
            ];
        }

        return [
            'success' => false,
            'message' => 'Gmail API returned failure.',
            'details' => 'Check the error log for details.',
        ];
    } catch (\RuntimeException $ex) {
        // #990: a fixed sentence in the activity log, never the error's own
        //    words - Google's refusal can quote the recipient's or the
        //    mailbox's address, and the activity log keeps it beyond every
        //    erasure. The error goes to the Errors page, where any address in
        //    it is taken out as it is written (D-174), and the administrator
        //    pressing the button is shown it below, at the time.
        Logger::activity('IntegrationTest', 'Google test email failed; the reason is on the Errors page');
        Logger::errorPlatform('Google', 'Warning', 'TEST_EMAIL_FAIL', 'Google test email failed', $ex->getMessage());
        return [
            'success' => false,
            'message' => 'Exception: ' . $ex->getMessage(),
            'details' => '',
        ];
    }
}
?>
