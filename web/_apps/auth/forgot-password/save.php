<?php
// Path: apps/auth/forgot-password/save.php
/**
 * -----------------------------------------------------------------------------
 * Forgot Password – Save Handler 🔓
 * -----------------------------------------------------------------------------
 * Generates a cryptographically secure reset token, stores its SHA-256 hash in
 * tblPasswordResets, and emails the plaintext link to the user (when the Mailer
 * is configured).
 *
 * Security:
 *   - Always shows the same generic message to prevent email enumeration.
 *   - The answer is sent BEFORE the address is looked up (section 3), so how
 *     long it takes does not depend on whether the address has an account.
 *     The comment on $answerNow in section 2 says how, and on which hosts
 *     that cannot be promised.
 *   - The link is stored only as a fingerprint (SHA-256), so reading
 *     tblPasswordResets does not give anybody a link they can use. (This
 *     used to say "a DB breach never exposes valid tokens". That was untrue:
 *     the activity log kept whole links, in the address the browser said it
 *     came from. Logger::redactSensitiveHeaders() now cuts that off, #580.)
 *   - Existing unused tokens for the same user are invalidated, in the same
 *     transaction that stores the new one, after locking the person's own
 *     account row, so requests at one moment leave one working link (#598).
 *   - One PERSON gets at most three reset e-mails an hour, whoever asks and
 *     from wherever (#598); the visitor's answer does not change.
 *   - A limit of its own: 5 requests from one address in 15 minutes (#580).
 *     It is separate from the sign-in limit on purpose, so that somebody
 *     blocked from signing in can still ask for a link. See section 2.
 *
 * WHAT THIS CANNOT DO
 *   - While the portal's own web address has NOT been set (Admin, Settings,
 *     Organisation), the link in the e-mail carries whatever host name the
 *     request named, made-up or not. Once it is set, the link carries the
 *     set address whatever the request says. See section 6 and
 *     web/_core/PortalAddress.php (#500).
 *   - On a host where the answer cannot be sent early, the e-mail is not
 *     sent inside the request at all: it is kept for the mail queue's job
 *     (section 6). So on such a host a reset e-mail waits until that job next
 *     runs, and the wait a stranger can measure no longer includes the mail
 *     server. What is left is the few database writes a known address
 *     causes (storing the link and the waiting message), which an unknown
 *     address does not.
 *   - "Sent" on screen is not proof of delivery. Mailer::canSend() reads
 *     settings; only the provider knows whether a message arrived.
 *   - Activity records written before #580 may still hold a whole link, for
 *     the rest of that link's hour.
 *
 * @see https://cheatsheetseries.owasp.org/cheatsheets/Forgot_Password_Cheat_Sheet.html
 * -----------------------------------------------------------------------------
 * @package    Portal\Auth
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2025-2026 MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version    0.2.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR . 'bootstrap.php';

use Portal\Core\AddressFingerprint;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Captcha;
use Portal\Core\Logger;
use Portal\Core\Mailer;
use Portal\Core\MailQueue;
use Portal\Core\PortalAddress;
use Portal\Core\RateLimiter;
use Portal\Core\Site;

// -----------------------------------------------------------------------------
// 1. 🛡️ Only accept POST
// -----------------------------------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ' . Site::url('forgot-password'), true, 302);
    exit();
}

// -----------------------------------------------------------------------------
// 2. 🔒 Security checks (CSRF, captcha, rate limit)
// -----------------------------------------------------------------------------

Auth::ensureSession();

// 🧵 A form field is text or it is nothing (#580). A request written by hand
//    can send a LIST where text is expected ("email[]=x"), which stopped this
//    page with an error 500. Anything that is not text is read as empty, and
//    answered like any other address that is not valid.
$text = static fn (mixed $value): string => is_string($value) === true ? $value : '';

if (Auth::verifyCsrf($text($_POST['csrf_token'] ?? '')) === false) {
    Logger::activity('PasswordResetFailed', 'Invalid CSRF token on forgot-password');
    // 💬 A fixed code (never free text) so the page can say the form went
    //    stale instead of silently showing a blank form again (#1263 F1).
    //    It says nothing about any address, so it cannot reveal accounts.
    header('Location: ' . Site::url('forgot-password') . '?err=expired', true, 302);
    exit();
}

if (Captcha::verify($_POST, Captcha::FOR_PASSWORD_RESET) === false) {
    Logger::activity('PasswordResetFailed', 'Captcha failed on forgot-password');
    header('Location: ' . Site::url('forgot-password') . '?err=captcha', true, 302);
    exit();
}

// 📮 ANSWER FIRST, WORK AFTERWARDS: the one function that answers this page.
//
// ⏱️ WHAT WAS WRONG (#580). The answer was sent last. For an address with an
//    account the page first stored a link and called the mail provider; for
//    any other address it did neither. The words were the same, the wait was
//    not: 86 ms against 45 ms with a stand-in mail service on the same
//    machine (12 October 2026), and far more through a real provider across
//    the internet. A comment here called that "timing-safe". It was not: the
//    wait told a stranger which addresses have accounts.
//
//    NOW every request that passes the form's own checks is answered by this
//    one function, in the same words, and the person's browser is let go.
//    Only then does the page look the address up, store a link and send the
//    e-mail. Nothing after that can change the answer or when it arrived. A
//    request over the limit is answered by the same function, so it cannot
//    be told from any other.
//
//    The session is saved and closed first. PHP lets one request at a time
//    use a session, so otherwise the page the browser goes to next would
//    wait for the e-mail to be sent, and its wait would give the same thing
//    away. Nothing below writes to the session.
//
//    HOW THE BROWSER IS LET GO, AND WHERE THAT CANNOT BE PROMISED
//    - fastcgi_finish_request() where PHP has it (PHP-FPM), or
//      litespeed_finish_request() on LiteSpeed: the answer is complete and
//      sent, and this script carries on unseen.
//    - Anywhere else: the answer is given its exact length (it has no body)
//      and the connection is marked to be closed, then pushed out. A browser
//      that has the whole answer does not wait for more.
//      ignore_user_abort() keeps the script going after the browser has left.
//      That is how PHP's built-in server, used by the self-tests, behaves.
//    - WHAT THIS CANNOT GUARANTEE: a web server that holds PHP's output back
//      until the script has ended. Apache running PHP through mod_fcgid or as
//      a CGI program can do that, and so can anything in front that
//      compresses or buffers. There the person still gets the same words,
//      but only after the e-mail has gone, so the wait still differs. A host
//      like that needs PHP-FPM to close the gap; nothing in this page can.
//
//    REJECTED: sleeping for a fixed or random time. It slows everybody down
//    and only blurs the difference; enough tries average it away.
$answerNow = static function (): void {
    header('Location: ' . Site::url('forgot-password') . '?sent=1', true, 302);
    session_write_close();
    ignore_user_abort(true);
    if (function_exists('fastcgi_finish_request') === true) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request') === true) {
        litespeed_finish_request();
    } else {
        header('Content-Length: 0');
        header('Connection: close');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        flush();
    }
};

// 🚦 This page's OWN limit: 5 requests from one address in 15 minutes (#580).
//
//    WHAT WAS WRONG. This used to ask RateLimiter::isBlocked(), which is the
//    SIGN-IN tally: five failed sign-ins from this address in 15 minutes. That
//    was wrong in both directions.
//      - Somebody who had just been blocked for typing the wrong password was
//        told "sent" here and sent nothing. "Forgot password" is the only way
//        back in without an administrator, and it was closed to exactly the
//        people who needed it.
//      - Somebody who only ever asked for reset links never added to that
//        tally, so nothing slowed a flood of reset e-mails to one mailbox.
//
//    NOW it counts its own requests, through the limiter's general counter
//    (the one the two-step code page uses). A reset link is no use to somebody
//    who cannot read the mailbox, so letting a blocked person ask for one
//    gives a password-guesser nothing. Decided by the owner (Salem874) on
//    12 October 2026.
//
//    Every request that gets this far is counted, whether or not the address
//    turns out to belong to anybody: counting only real accounts would let the
//    limit itself say which addresses exist. A request refused here is NOT
//    counted, so the wait ends 15 minutes after the first of the five and
//    asking again does not make it longer.
//
//    The address is stored as a fingerprint (SHA-256), as the public forms do.
//    The third argument lets the counter clear out old rows for every address,
//    not only this one; every bucket with this prefix uses the same window.
$resetAskFamily = 'pwreset:ask:';
// 🔒 SALTED (#712). This was a plain `hash('sha256', …)` of the address.
//    An address is 32 bits and this machine does 4.87 million SHA-256 a
//    second, so the whole IPv4 space takes about fifteen minutes - an
//    independent check reversed such a value in under a second. The salt
//    is the installation's own key, which is not in the database, so a
//    database copy on its own no longer tells anybody which addresses
//    the portal has seen. `AddressFingerprint::of()` is the one place.
$resetAskBucket = $resetAskFamily . AddressFingerprint::of(RateLimiter::clientIp());
$resetAskMax    = 5;
$resetAskWindow = 900; // 15 minutes, in seconds

if (RateLimiter::tooMany($resetAskBucket, $resetAskMax, $resetAskWindow) === true) {
    // 🛡️ The same answer as always, sent the same way (section 3), so that
    //    being over the limit cannot be told from an ordinary request.
    $answerNow();
    Logger::activity('PasswordResetBlocked', 'Rate-limited forgot-password request');
    exit();
}
RateLimiter::recordHit($resetAskBucket, $resetAskWindow, $resetAskFamily);

// -----------------------------------------------------------------------------
// 3. 📮 Answer the browser NOW, before anything is looked up
// -----------------------------------------------------------------------------

$email = strtolower(trim($text($_POST['email'] ?? '')));

// Every request that gets this far is answered here, whatever the address
// turns out to be. $answerNow is written out above the limit in section 2,
// with the reasons.
$answerNow();

// =============================================================================
// From here on the browser has its answer. Do NOT send a header or print
// anything below: it would go nowhere, and PHP would log a warning.
// =============================================================================

if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
    // 🛡️ Not an e-mail address: nothing to look up.
    exit();
}

try {
    // -------------------------------------------------------------------------
    // 4. 📧 Look up user by email (must have a local account, switched on)
    // -------------------------------------------------------------------------
    $stmt = $mysqli->prepare(
        'SELECT U.userID, U.fullName, U.emailAddress '
        . 'FROM tblUsers U '
        . 'JOIN tblLocalAccounts LA ON LA.userID = U.userID '
        . 'WHERE U.emailAddress = ? AND U.isActive = 1 '
        . 'LIMIT 1'
    );
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // 🛡️ No such account, or one that is switched off: nothing is stored and
    //    nothing is sent. The person has already been given the usual answer.
    if ($user === null) {
        Logger::activity('PasswordResetNoUser', 'Reset requested for unknown email');
        exit();
    }

    // -------------------------------------------------------------------------
    // 5. 🔑 Generate token and store its fingerprint in tblPasswordResets
    // -------------------------------------------------------------------------
    $userId = (int) $user['userID'];

    // 🔒 ONE TRANSACTION, AFTER LOCKING THIS PERSON'S OWN ACCOUNT ROW
    //    (#598 items 3 and 8). Everything from here to the commit — the
    //    per-person limit, cancelling the older links and storing the new
    //    one — is done by one request for this person at a time.
    //
    //    WHAT WAS WRONG (item 8). Cancelling the older links and storing the
    //    new one were two separate writes with nothing holding them together,
    //    so three requests for one person at the same moment could each
    //    cancel what was there and then each store their own: measured, FOUR
    //    links left usable from one run of three. Now a second request waits
    //    at the lock until the first has committed, and then cancels the
    //    first one's link.
    //
    //    WHY THE tblUsers ROW. It is the PARENT, the row every one of these
    //    requests is about, and it exists before any of them starts; the
    //    #728 pattern (Auth::setPassword() locks the same row for the same
    //    reason). A lock outside a transaction is decoration (#697), so the
    //    transaction begins first.
    //
    //    WHAT WAS WRONG (item 3). The only limit was per ADDRESS (five in 15
    //    minutes, section 2), so forty requests from forty addresses sent the
    //    same person forty e-mails, each cancelling the link before it. Now
    //    one person gets at most THREE reset e-mails an hour, whoever asks and
    //    from wherever. A request over that makes no link and sends nothing.
    //    The visitor cannot tell: their answer went in section 3, before the
    //    address was even looked up, and it is the same for every address
    //    (#521). Counted only when a link is really made, inside the lock, so
    //    simultaneous requests cannot all slip under it.
    $personFamily = 'pwreset:person:';
    $personMax    = 3;
    $personWindow = 3600; // one hour, in seconds

    $mysqli->begin_transaction();
    try {
        $lockStmt = $mysqli->prepare('SELECT `userID` FROM `tblUsers` WHERE `userID` = ? FOR UPDATE');
        $lockStmt->bind_param('i', $userId);
        $lockStmt->execute();
        $lockStmt->get_result()->free();
        $lockStmt->close();

        if (RateLimiter::tooMany($personFamily . $userId, $personMax, $personWindow) === true) {
            $mysqli->rollback();
            Logger::activity(
                'PasswordResetBlocked',
                'Too many reset e-mails asked for one account in an hour; no link was made and nothing was sent',
                $userId
            );
            exit();
        }
        RateLimiter::recordHit($personFamily . $userId, $personWindow, $personFamily);

        // 🧹 Invalidate any existing unused tokens for this user
        $invalidateStmt = $mysqli->prepare(
            'UPDATE tblPasswordResets SET usedAt = NOW() WHERE userID = ? AND usedAt IS NULL'
        );
        $invalidateStmt->bind_param('i', $userId);
        $invalidateStmt->execute();
        $invalidateStmt->close();

        // 🧹 And take this person's OLDER reset e-mails out of the mail queue, if
        //    any are still waiting (#592). The statement above has just made
        //    their links stop working. Three resets asked for while the mail
        //    server was down used to arrive together, two of them with dead
        //    links. A failure here (a database not yet upgraded to hold the
        //    queue) must not stop the new link being made, so it has a catch of
        //    its own; an older message that stays is still stopped by its own
        //    use-by moment at the latest.
        try {
            MailQueue::removeWaitingFrom($mysqli, 'reset:' . $userId);
        } catch (\Throwable $ex) {
            error_log('Forgot password: older waiting reset e-mails could not be looked for: ' . get_class($ex));
        }

        // 🔐 Generate a cryptographically secure plaintext token (64-char hex)
        $plaintextToken = bin2hex(random_bytes(32));

        // 🕐 How long the link is good for (a setting; 60 minutes unless changed).
        //    The expiry itself is worked out by the database, in UTC: see
        //    Auth::storeResetLink() for why it is no longer worked out here.
        $expiryMinutes = (int) (App::settings('auth.passwordReset.tokenExpiry') ?? '60');

        // 🌐 The requester's address, for the audit record.
        // 🛑 This used to read the Cloudflare and X-Forwarded-For headers directly and
        //    believe them. Anybody can send those headers, so anybody could claim any
        //    address they liked. RateLimiter::clientIp() is now the ONE place in the
        //    portal that decides which address to believe: it trusts those headers only
        //    when the request really arrived through a proxy listed in the
        //    portal.trustedProxies setting, and otherwise uses the address the
        //    connection actually came from. Delegating means a fix to that rule reaches
        //    this code too, instead of this copy quietly drifting out of step - which is
        //    exactly how it went wrong. Here the address is written into the
        //    password-reset request's audit record, a record that is only worth keeping
        //    if it is true.
        Auth::storeResetLink($mysqli, $userId, $plaintextToken, $expiryMinutes, RateLimiter::clientIp());

        $mysqli->commit();
    } catch (\Throwable $inLock) {
        // Nothing half-done survives: the count, the cancelled links and the
        // new one go back together. The outer catch records the error.
        $mysqli->rollback();
        throw $inLock;
    }

    // #933: the account's NUMBER, in the words and in its own column, never
    //    the e-mail address. Nobody is signed in here, so without the third
    //    argument these records named nobody in their column and held the
    //    address in their words, which no erasure can reach.
    Logger::activity('PasswordResetRequested', 'Password reset token created for account #' . $userId, $userId);
} catch (\Throwable $ex) {
    // 📝 The database refused. The person already has the usual answer; the
    //    administrator gets the error.
    Logger::errorPlatform('MySQL', 'Error', 'RESET_STORE_FAIL', $ex->getMessage(), '');
    exit();
}

// -----------------------------------------------------------------------------
// 6. 📨 Send reset email (if a mail route is set up)
// -----------------------------------------------------------------------------

// 🔗 The reset link. PortalAddress is the ONE place that decides the address
//    in a link the portal sends out (#500).
//
//    WHAT WAS WRONG. The link was built from the request's own Host header,
//    which the visitor chooses. Anybody could ask for a reset for somebody
//    else's e-mail address with a made-up host name, and the portal mailed
//    that person a WORKING link pointing at the made-up host (shown by a
//    check on 12 October 2026). Whoever ran that host only had to wait for
//    the click to have the link.
//
//    NOW the link carries the address an administrator set (the `site.url`
//    setting), whatever the request says. Only while none is set does it
//    still use the request's host name; the admin dashboard asks for the
//    address to be set until it is. Do not build this link from $_SERVER
//    again.
$resetLink = PortalAddress::absolute('reset-password?token=' . urlencode($plaintextToken));

// 🧭 Mailer::canSend() is the one place that knows whether mail can go out.
//
//    WHAT WAS WRONG (#580). This page used to test for a Microsoft 365 client
//    ID and a "from" address itself. An organisation that sends through Google
//    has neither, so it was told "sent" and nothing was sent, although the
//    Google route worked. Do not put a test of a provider's settings back
//    here: a new mail route is taught to Mailer, and this page then follows.
if ($resetLink === '') {
    // 📝 No address to give: none is set and the request named no usable
    //    host, or the setting could not be read. A link to nowhere is worse
    //    than no e-mail, so nothing is sent. The person has had the usual
    //    answer; the administrator gets the reason. (The link stored in
    //    section 5 is simply never used and runs out by itself.)
    Logger::errorPlatform(
        'Mailer',
        'Error',
        'RESET_NO_ADDRESS',
        'A password reset e-mail was not sent, because the portal does not know its own web address. Set it at Admin, Settings, Organisation.',
        ''
    );
    Logger::activity('PasswordResetMailFailed', 'Reset email not sent (the portal\'s web address is not known) for account #' . $userId, $userId);
} elseif (Mailer::canSend() === true) {
    $siteName = App::settings('site.name') ?? 'Portal';
    $userName = htmlspecialchars($user['fullName'] ?? 'User', ENT_QUOTES, 'UTF-8');

    $htmlBody = '<!DOCTYPE html><html><body style="font-family:system-ui,sans-serif;color:#333;">'
        . '<h2 style="color:#0d6efd;">Password Reset Request</h2>'
        . '<p>Hi ' . $userName . ',</p>'
        . '<p>We received a request to reset your password for your '
        . htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') . ' account.</p>'
        . '<p style="margin:24px 0;">'
        . '<a href="' . htmlspecialchars($resetLink, ENT_QUOTES, 'UTF-8') . '" '
        . 'style="background:#198754;color:#fff;padding:12px 24px;text-decoration:none;border-radius:6px;display:inline-block;">'
        . 'Reset My Password</a></p>'
        . '<p>Or copy and paste this link into your browser:</p>'
        . '<p style="word-break:break-all;color:#6c757d;font-size:0.875rem;">'
        . htmlspecialchars($resetLink, ENT_QUOTES, 'UTF-8') . '</p>'
        . '<p style="color:#6c757d;font-size:0.875rem;">This link expires in '
        . $expiryMinutes . ' minutes. If you did not request this, you can safely ignore this email.</p>'
        . '<hr style="border:none;border-top:1px solid #dee2e6;margin:24px 0;">'
        . '<p style="color:#999;font-size:0.75rem;">'
        . htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') . '</p>'
        . '</body></html>';

    try {
        // ✉️ WHAT THE MAIL QUEUE IS TOLD ABOUT THIS MESSAGE (#592, part 3).
        //
        //    urgent     it goes before everything else, and may use the part
        //               of the hourly limit kept back for mail like this.
        //    expiresAt  the moment the LINK stops working: the very value
        //               stored for it in section 5, read back here. A
        //               message that has waited past it is never sent: a
        //               dead link is worse than no e-mail. If it cannot be
        //               read, the text below is not a moment, and the queue
        //               then refuses to keep the message at all.
        //    repeatSafe a second copy of the same link does no harm.
        //    sendNow    FALSE ONLY WHERE THIS PAGE CANNOT ANSWER BEFORE IT
        //               SENDS (MailQueue::pageCanAnswerFirst() says which
        //               web servers those are) AND THE SCHEDULED JOB IS
        //               RUNNING (MailQueue::jobIsRunning()). The message is
        //               then kept for the job and not sent in this request,
        //               so how long the answer takes does not depend on a
        //               mail server; it goes at the job's next run, within
        //               five minutes.
        //               WHAT WAS WRONG: the second half was missing. On PHP
        //               run by Apache (its own module, FastCGI or CGI) with
        //               no job added yet, which is every such installation
        //               on the morning after upgrading, NO reset e-mail went
        //               out at all and nobody was told. With no job running
        //               the e-mail is sent in the request, as it was before
        //               there was a queue. THE COST, accepted: on such a
        //               server, until the job is added, the answer takes a
        //               little longer for an address that has an account.
        //    origin     this person's reset: a newer request finds this
        //               message by it and removes it (section 5).
        $expiryStmt = $mysqli->prepare('SELECT expiresAt FROM tblPasswordResets WHERE userID = ? AND usedAt IS NULL ORDER BY resetID DESC LIMIT 1');
        $expiryStmt->bind_param('i', $userId);
        $expiryStmt->execute();
        $linkExpiresAt = (string) ($expiryStmt->get_result()->fetch_assoc()['expiresAt'] ?? 'not known');
        $expiryStmt->close();

        Mailer::send(
            [$user['emailAddress']],
            'Password Reset Request – ' . $siteName,
            $htmlBody,
            [],
            [
                'priority' => 'urgent', 'expiresAt' => $linkExpiresAt, 'repeatSafe' => true, 'origin' => 'reset:' . $userId,
                'sendNow'  => MailQueue::pageCanAnswerFirst() === true || MailQueue::jobIsRunning($mysqli) === false,
            ]
        );
        // 📝 Say what really became of it. This used to write
        //    'PasswordResetEmailed' whatever send() answered, so the record
        //    said an e-mail had gone when the provider had refused it. With
        //    the mail queue there is a third ending: it is waiting.
        $became = Mailer::lastOutcome();
        if ($became === Mailer::OUTCOME_SENT) {
            Logger::activity('PasswordResetEmailed', 'Reset email sent for account #' . $userId, $userId);
        } elseif ($became === Mailer::OUTCOME_QUEUED || $became === Mailer::OUTCOME_HELD) {
            Logger::activity('PasswordResetMailWaiting', 'Reset email is waiting in the mail queue (' . $became . ') for account #' . $userId, $userId);
        } else {
            Logger::activity('PasswordResetMailFailed', 'Reset email was not sent and is not waiting (' . $became . ') for account #' . $userId, $userId);
        }
    } catch (\Throwable $ex) {
        // 📝 Log the error but don't expose it to the user
        Logger::errorPlatform('Mailer', 'Error', 'RESET_MAIL_FAIL', $ex->getMessage(), '');
    }
} else {
    // 📝 No mail route is set up, so nothing can be sent and an administrator
    //    must reset the password by hand. The person asking is told the same as
    //    always. The health page counts these records, so the administrator
    //    learns that people are asking and getting nothing.
    Logger::activity('PasswordResetNoMailer', 'Reset requested but mailer not configured for account #' . $userId, $userId);
}

// The browser was answered in section 3; there is nothing left to send.
exit();
