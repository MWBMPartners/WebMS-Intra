<?php
// Path: web/_apps/auth/2fa/verify.php
/**
 * -----------------------------------------------------------------------------
 * Auth — TOTP 2FA Verification (Post-Login Challenge)
 * -----------------------------------------------------------------------------
 * Shown after successful password/OAuth login when 2FA is enabled.
 * User must enter TOTP code or backup code to complete authentication.
 *
 * CHANGED FOR #613 (13 October 2026)
 * - A backup code works ONCE, and that is now enforced by the database, not
 *   assumed (see "Mark it used" below).
 * - Since #624 an authenticator code also works once
 *   (`Auth::claimAuthenticatorCode()`).
 * - A backup code typed in small letters is accepted. The codes are shown in
 *   capitals, and a phone's keyboard types small letters.
 * - The page loads its styles the way the sign-in page does. It used to
 *   name three files itself. The icons' file never exists under the name it
 *   used, so the icons never showed. The two Bootstrap files are added only
 *   when an installation package is built (tools/package/build.sh), so a
 *   portal put on its server any other way drew this page with no styling.
 *
 * @package   Portal\Auth
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.10.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/92
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/613
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\AddressFingerprint;
use Portal\Core\Asset;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\RateLimiter;
use Portal\Core\Site;

Auth::ensureSession();

// 🔍 Must have pending 2FA session
if (isset($_SESSION['2fa_user_id']) === false) {
    // 'login' is the sign-in page's ADDRESS. This used to say 'auth/login', which is the FOLDER the
    // page lives in and is not an address: a person sent here got "page not found" (found by the link
    // sweep's check of every address against the registered ones, 13 October 2026, #536).
    header('Location: ' . Site::url('login'));
    exit();
}

$pendingUserId = (int) $_SESSION['2fa_user_id'];

// 📋 Handle POST verification
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        $_SESSION['flash_msg']  = 'Invalid or expired form token.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('auth/2fa/verify'));
        exit();
    }

    // 🚦 Rate-limit TOTP/backup-code guesses (#B3). Unlike the password
    // login form and the OAuth callbacks, this challenge previously had NO
    // throttle at all — an attacker holding the password (or a hijacked
    // pending-2FA session) could brute-force the 6-digit code unthrottled.
    // Bucket is keyed on the pending userID + IP so one leaked/guessed
    // password doesn't let an attacker grind the code from anywhere, while
    // a legitimate user retrying from one browser isn't punished for other
    // users' failures. Reuses the generic sliding-window bucket API
    // (tblApiRateLimits) — same mechanism as the API rate limiter and the
    // Assets kiosk PIN throttle.
    // 🔒 THE ADDRESS IS FINGERPRINTED, NOT STORED (#712). The bucket name is
    //    the only thing kept, and it only has to be STABLE for the limit to
    //    work - it never has to be readable. Written raw, this row paired an
    //    ACCOUNT NUMBER with a network address and nothing ever removed it, so
    //    the portal held a record of which person signed in from where,
    //    indefinitely, outside every retention rule it has.
    //
    //    Counted, because a draft of this comment said "three other buckets
    //    already hashed" and that was wrong twice over: FOUR others hashed
    //    (`forms:public-submit`, both password-reset buckets and
    //    `attend:save:`), and hashing was not the same as being safe — they
    //    used a plain unsalted SHA-256, which for a 32-bit address is
    //    reversible in about fifteen minutes. All six now go through
    //    `AddressFingerprint::of()`, which salts with the installation's own
    //    key.
    $rateBucket = 'totp_verify:' . $pendingUserId . ':' . AddressFingerprint::of(RateLimiter::clientIp());
    $rateMax    = 5;
    $rateWindow = 900; // 15 minutes — mirrors the login form's default window
    // 🔒 IP-INDEPENDENT per-user tier (security-review follow-up). The client
    // IP above is derived from spoofable proxy headers (CF-Connecting-IP /
    // X-Forwarded-For), so an attacker holding the password could rotate that
    // header to land in a fresh per-IP bucket every request and grind the code
    // unthrottled. This second bucket is keyed on the pending userID ALONE, so
    // it survives IP rotation and caps TOTAL guesses per user regardless of
    // origin — the same per-username dimension the login limiter relies on.
    // 15 / 30 min never punishes a fumbling legitimate user (a real TOTP/backup
    // failure that often is vanishingly rare) but pins a rotating-IP attacker
    // to ~720 guesses/day against a 10^6 space (infeasible), and TOTP's own
    // 30-second rotation shrinks the effective window further.
    $userBucket     = 'totp_verify_user:' . $pendingUserId;
    $userRateMax    = 15;
    $userRateWindow = 1800; // 30 minutes
    if (RateLimiter::tooMany($rateBucket, $rateMax, $rateWindow) === true
        || RateLimiter::tooMany($userBucket, $userRateMax, $userRateWindow) === true
    ) {
        $retryAfter = max(
            RateLimiter::retryAfter($rateBucket, $rateMax, $rateWindow),
            RateLimiter::retryAfter($userBucket, $userRateMax, $userRateWindow)
        );
        $_SESSION['flash_msg']  = 'Too many attempts. Please try again in ' . (int) ceil($retryAfter / 60) . ' minute(s).';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('auth/2fa/verify'));
        exit();
    }

    // A list sent where text is expected (code[]=…) used to stop the page
    // with an error: trim() refuses a list. It is read as "no code" now.
    $code      = (is_string($_POST['code'] ?? null) === true) ? trim($_POST['code']) : '';
    $useBackup = isset($_POST['use_backup']) === true;

    // 🔡 Backup codes are made and shown in capitals (eight of 0-9 and A-F),
    //    and their fingerprints are of the capitals. A phone's keyboard types
    //    small letters, so "3fa9c2b1" used to be refused as a wrong code and
    //    counted against the limit. Text of exactly that shape is read in
    //    capitals. Anything else is left as typed.
    if ($useBackup === true && preg_match('/^[0-9A-Fa-f]{8}$/', $code) === 1) {
        $code = strtoupper($code);
    }

    if ($code === '') {
        $_SESSION['flash_msg']  = 'Please enter a code.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('auth/2fa/verify'));
        exit();
    }

    // 🔍 Fetch user's TOTP secret
    $uStmt = $mysqli->prepare('SELECT totpSecret FROM tblUsers WHERE userID = ? AND totpEnabled = 1 LIMIT 1');
    if ($uStmt === false) {
        $_SESSION['flash_msg']  = t('error.database');
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('auth/2fa/verify'));
        exit();
    }
    $uStmt->bind_param('i', $pendingUserId);
    $uStmt->execute();
    $uRow = $uStmt->get_result()->fetch_assoc();
    $uStmt->close();

    if ($uRow === null) {
        // TOTP was disabled between login and verify
        unset($_SESSION['2fa_user_id']);
        $_SESSION['flash_msg']  = 'Two-factor authentication is not configured. Please login again.';
        $_SESSION['flash_type'] = 'warning';
        // 'login' is the address; 'auth/login' was the folder and led to "page not found" (see above).
        header('Location: ' . Site::url('login'));
        exit();
    }

    $verified = false;
    $codeUsed = false; // #624: a right authenticator code that has been used already

    if ($useBackup === true) {
        // 🔍 Check backup codes
        $bcStmt = $mysqli->prepare(
            'SELECT codeID, codeHash FROM tblTotpBackupCodes WHERE userID = ? AND isUsed = 0'
        );
        if ($bcStmt !== false) {
            $bcStmt->bind_param('i', $pendingUserId);
            $bcStmt->execute();
            $bcResult = $bcStmt->get_result();
            while ($bcRow = $bcResult->fetch_assoc()) {
                if (password_verify($code, $bcRow['codeHash']) === true) {
                    // 📋 Mark it used, and let the person in ONLY if this
                    //    request is the one that marked it (#613).
                    //
                    //    This used to mark the row and then say "verified"
                    //    whatever had happened. Two requests carrying the
                    //    same code at the same moment both read the row as
                    //    unused, and both were let in: one code, two
                    //    sign-ins. "AND isUsed = 0" makes the database hand
                    //    the code to one of them; the other changes no row
                    //    and is refused like any wrong code.
                    $codeId   = (int) $bcRow['codeID'];
                    $markStmt = $mysqli->prepare(
                        'UPDATE tblTotpBackupCodes SET isUsed = 1, usedAt = NOW() WHERE codeID = ? AND isUsed = 0'
                    );
                    if ($markStmt !== false) {
                        $markStmt->bind_param('i', $codeId);
                        $markStmt->execute();
                        $verified = ($markStmt->affected_rows === 1);
                        $markStmt->close();
                    }
                    break;
                }
            }
            $bcStmt->close();
        }
    } else {
        // 🔍 Verify TOTP code. Auth::decrypt() mirrors decrypt_setting()'s
        // contract exactly — it returns '' (never false) on failure, so the
        // guard below checks for the empty string, not `false` (#B1).
        $secret = Auth::decrypt($uRow['totpSecret']);
        if ($secret !== '') {
            // #624: a code is accepted ONCE (the claim is the one place).
            $claim    = Auth::claimAuthenticatorCode($mysqli, $pendingUserId, $secret, $code);
            $verified = ($claim === 'ok');
            $codeUsed = ($claim === 'used');
        }
    }

    if ($codeUsed === true) {
        // Not counted against the guess limit: the digits are right, they are
        // just spent. The person waits up to 30 seconds for the next ones.
        Logger::activity('TotpVerifyFailed', 'Failed 2FA verification: code already used', $pendingUserId);
        $_SESSION['flash_msg']  = 'That code has already been used. Wait for your app to show the next one, then enter it.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('auth/2fa/verify'));
        exit();
    }

    if ($verified === false) {
        // 🚦 Count this guess against the rate-limit bucket opened above
        // (#B3) — covers both TOTP and backup-code attempts.
        // 🧹 The family prefix matters as much as the hashing (#712). Without
        //    it the opportunistic tidy-up matches only THIS exact bucket, and a
        //    bucket never used a second time - which is the normal case for a
        //    one-off code check - was never tidied at all. Its row stayed for
        //    ever. With the family, any later check tidies every stale
        //    `totp_verify:` bucket, whoever it belonged to.
        RateLimiter::recordHit($rateBucket, $rateWindow, 'totp_verify:');
        // 🔒 The per-user tier too — and WITH ITS OWN FAMILY (#712). This was
        //    missed when the per-IP bucket beside it was fixed, which made the
        //    personal-data catalogue's new sentence untrue: `totp_verify:%`
        //    cannot match `totp_verify_user:…`, so every failed code check
        //    left a row holding an account number that nothing deleted. An
        //    independent check found it. A fix applied to one tier of a
        //    two-tier limit is half a fix.
        RateLimiter::recordHit($userBucket, $userRateWindow, 'totp_verify_user:');
        Logger::activity('TotpVerifyFailed', 'Failed 2FA verification attempt', $pendingUserId);
        $_SESSION['flash_msg']  = 'Invalid code. Please try again.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('auth/2fa/verify'));
        exit();
    }

    // ✅ 2FA passed — complete login.
    //
    // 🔑 Through `Auth::beginSessionFor()`, the ONE place a sign-in decides what
    //    it keeps of the session before it (#900). Here the session already
    //    belongs to this person — the password, Microsoft, Google or passkey
    //    step put them in `2fa_user_id`, and that step is where somebody
    //    ELSE's entries were removed — so nothing is removed now. Everything
    //    written while the session was waiting for this person's code is kept,
    //    including their come-back address (`login_redirect`, read below) and
    //    their proof of a fresh sign-in (#731). What it adds is a new identifier at
    //    the moment the session becomes fully signed in: before #900 this step
    //    inherited the first step's rotation and made none of its own, so the
    //    identifier used while the code was being typed became the signed-in
    //    one.
    //
    // 🔢 AND IT KEEPS THE SIGN-IN VERSION THE FIRST STEP STORED (#598, D-104):
    //    that step read the password, so a password reset or change made while
    //    this code was being typed must still end this session. This is the
    //    only grant that keeps it; every other sign-in takes the number as it
    //    is now. See Auth::codeStepCompletesSignInOf().
    // 🔐 The wish to stay signed in (D-286), carried from the first step. Taken out here, only a real
    //    `true` counts, and the route is one of the four known words.
    $stayWish = ($_SESSION['stay_after_code'] ?? false) === true;
    $stayVia  = is_string($_SESSION['stay_via'] ?? null) === true ? $_SESSION['stay_via'] : '';
    unset($_SESSION['stay_after_code'], $_SESSION['stay_via']);

    Auth::codeStepCompletesSignInOf($pendingUserId);
    Auth::beginSessionFor($pendingUserId);
    $_SESSION['user_id']    = $pendingUserId;
    $_SESSION['2fa_passed'] = true;
    unset($_SESSION['2fa_user_id']);

    // 🔐 "Trust this device" — if the user opted in, issue a cookie that
    // bypasses 2FA on this browser for the configured window. Done AFTER
    // session promotion so it's only set on a successful verification.
    //
    // 🚫 NOT for a sign-in whose password step came before a reset or change
    //    (#598 check round 2). Such a session is ended on its next request
    //    anyway, but the reset has just CANCELLED every remembered device, and
    //    issuing one here would hand a fresh one back to whoever typed the old
    //    password. Auth::signInStillCurrentFor() compares this session's
    //    sign-in number with the account's.
    if (isset($_POST['trust_device']) === true && $_POST['trust_device'] === '1') {
        if (Auth::signInStillCurrentFor($pendingUserId) === true) {
            Auth::issueTrustedDevice($pendingUserId);
            Logger::activity('TotpDeviceTrusted', 'Device marked trusted (2FA bypass for the trust window)', $pendingUserId);
        } else {
            Logger::activity('TotpDeviceTrustRefused', 'Not marked trusted: this sign-in is no longer current (the password was reset, changed or set by an administrator, or the database was restored, after it began)', $pendingUserId);
        }
    }

    // 🔐 Stay signed in (D-286): only now the code is accepted, and only while this sign-in is still
    //    current (a password changed meanwhile must not leave a live row). `true`: a code passed.
    //    Never throws and never undoes the sign-in.
    if ($stayWish === true && Auth::signInStillCurrentFor($pendingUserId) === true) {
        Auth::staySignedInIfAsked($mysqli, $pendingUserId, $stayVia, true, true);
    }

    Logger::activity('TotpVerified', '2FA verification successful' . ($useBackup === true ? ' (backup code)' : ''), $pendingUserId);

    $redirect = $_SESSION['login_redirect'] ?? Site::url('dashboard');
    unset($_SESSION['login_redirect']);
    header('Location: ' . $redirect);
    exit();
}

// 📌 Page metadata
$pageTitle = 'Two-Factor Verification';

// 📄 Minimal page (no nav — user not fully authenticated)
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars(\Portal\Core\I18n::locale(), ENT_QUOTES, 'UTF-8'); ?>" dir="<?php echo \Portal\Core\I18n::dir(); ?>" data-bs-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8'); ?></title>
    <?php
    // 🔗 #569 — the description, canonical address and preview card.
    //    This page prints its own <head>, so it includes the shared
    //    file itself rather than inheriting it from header.php.
    $pageDescription = 'Enter your two-step code to finish signing in.';
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'head-meta.php';
    ?>


    <!-- 🎨 Stylesheets (CDN with local fallback), as on the sign-in page -->
    <?php echo Asset::bootstrapCss(\Portal\Core\I18n::isRtl()); ?>
    <?php echo Asset::fontAwesomeCss(); ?>
    <?php echo Asset::portalCss(); ?>

    <!-- 🌙 Prevent FOUC: apply saved theme before first paint -->
    <script>
    (function(){
        var t = localStorage.getItem('portal-theme');
        if (t === 'dark' || t === 'light') {
            document.documentElement.setAttribute('data-bs-theme', t);
        } else if (t === 'auto' || t === null) {
            var prefersDark = window.matchMedia
                && window.matchMedia('(prefers-color-scheme: dark)').matches;
            document.documentElement.setAttribute('data-bs-theme', prefersDark ? 'dark' : 'light');
        }
    })();
    </script>
</head>
<?php
// "bg-body-tertiary" is the same pale grey as the "bg-light" that was here.
// Unlike it, it turns dark with the dark theme, so the page is not pale behind
// a dark card. (Read from Bootstrap's own rules; not looked at in a browser.)
?>
<body class="bg-body-tertiary">
<div class="container">
    <div class="row justify-content-center mt-5">
        <div class="col-12 col-md-5">
            <div class="card shadow">
                <div class="card-body p-4">
                    <h3 class="text-center mb-4">
                        <i class="fa-solid fa-shield-halved me-2"></i>Two-Factor Verification
                    </h3>

                    <?php if (isset($_SESSION['flash_msg']) === true): ?>
                        <div class="alert alert-<?php echo htmlspecialchars($_SESSION['flash_type'] ?? 'info', ENT_QUOTES, 'UTF-8'); ?> alert-dismissible fade show" role="<?php echo ($_SESSION['flash_type'] ?? 'info') === 'danger' ? 'alert' : 'status'; ?>">
                            <?php echo htmlspecialchars($_SESSION['flash_msg'], ENT_QUOTES, 'UTF-8'); ?>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                        <?php unset($_SESSION['flash_msg'], $_SESSION['flash_type']); ?>
                    <?php endif; ?>

                    <p class="text-muted text-center">Enter the 6-digit code from your authenticator app.</p>

                    <form method="post" action="<?php echo htmlspecialchars(Site::url('auth/2fa/verify'), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <div class="mb-3">
                            <label for="code" class="form-label">Verification code</label>
                            <input type="text" class="form-control form-control-lg text-center" id="code" name="code"
                                   maxlength="8" pattern="[A-Za-z0-9]{6,8}" inputmode="numeric"
                                   autocomplete="one-time-code" placeholder="000000" required autofocus>
                        </div>
                        <?php
                        // 🔐 Trust-this-device opt-in (#v1.0). Default OFF — user opts in per session.
                        $trustDays = (int) (\Portal\Core\App::settings('auth.twoFactor.trustedDeviceDays') ?? '30');
                        if ($trustDays < 1) { $trustDays = 30; }
                        ?>
                        <div class="form-check mb-3">
                            <input class="form-check-input" type="checkbox" name="trust_device" value="1" id="trust_device">
                            <label class="form-check-label small" for="trust_device">
                                Trust this device for the next <?php echo (int) $trustDays; ?> days
                                <span class="text-muted d-block small">
                                    Don't tick this on shared or public computers.
                                </span>
                            </label>
                        </div>
                        <button type="submit" class="btn btn-primary w-100 mb-3">
                            <i class="fa-solid fa-check me-1"></i>Verify
                        </button>
                    </form>

                    <hr>

                    <p class="text-center small text-muted mb-2">Lost your authenticator?</p>
                    <form method="post" action="<?php echo htmlspecialchars(Site::url('auth/2fa/verify'), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                        <input type="hidden" name="use_backup" value="1">
                        <div class="mb-2">
                            <label for="backup_code" class="form-label">Backup code</label>
                            <input type="text" class="form-control text-center" id="backup_code" name="code"
                                   maxlength="8" placeholder="Backup code" required
                                   autocapitalize="none" autocorrect="off" spellcheck="false" autocomplete="off" inputmode="text">
                        </div>
                        <button type="submit" class="btn btn-outline-secondary w-100 btn-sm">
                            Use Backup Code
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>
<!-- 📦 JavaScript (CDN with local fallback); it closes the message box above -->
<?php echo Asset::bootstrapJs(); ?>
</body>
</html>
