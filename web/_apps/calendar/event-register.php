<?php
// Path: _apps/calendar/event-register.php
/**
 * -----------------------------------------------------------------------------
 * Calendar — Public event registration form 📝 (#347)
 * -----------------------------------------------------------------------------
 * GET. Public, no-login. Validates that the event has registration enabled
 * AND is within the open/close window. Renders the VBS-relevant fixed
 * field set: participant info + grade + shirt size + allergies + medical
 * notes + parent details + consent + emergency contact.
 *
 * POST goes to /calendar/event/register/save.
 *
 * @link https://github.com/MWBMPartners/webMS-Intra/issues/347
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\Captcha;
use Portal\Core\EventSuggestions;
use Portal\Core\Events;
use Portal\Core\EventVisibility;
use Portal\Core\I18n;
use Portal\Core\Router;
use Portal\Core\Site;

$slug = trim((string) ($_GET['slug'] ?? ''));
if ($slug === '' || preg_match('/^[a-z0-9][a-z0-9\-]{0,79}$/i', $slug) !== 1) {
    http_response_code(400); exit('Invalid event.');
}

// 🛡️ #532 (20 September 2026): WHAT WAS WRONG BEFORE. The lookup above
//    tested only "published, not deleted", and the sign-in decision ran
//    AFTERWARDS, in PHP, once the row was already known to exist. That let a
//    signed-out visitor tell a REAL internal event apart from a MADE-UP
//    slug: a real one sent them to sign in (302), a made-up one said "Event
//    not found." (404). Event slugs are made from event names — often
//    guessable ("staff-meeting-march", "safeguarding-review") — so that
//    difference alone told a stranger which internal events exist, even
//    though the same visitor could never actually open one. #503 and #519
//    already closed this exact shape of leak on four other calendar
//    handlers; this is the same fix applied here.
//
//    THE RULE NOW. The viewer test moves INSIDE the WHERE clause, so a
//    refused row and a genuinely missing one cost the database exactly the
//    same work and come back as exactly the same "no row" — nothing is
//    decided in PHP afterwards. Until #514 part P2 this WHERE clause was
//    written out by hand in the same shape as `calendar/anon-checkin.php`'s
//    (after #533 removed that page's single-organisation branch), so that
//    #514 could replace such call sites with one shared method without any of
//    them behaving differently first. Part P2 has now done that here (see
//    the last paragraph of this comment).
//
//    A public, published event: open to everyone, exactly as before.
//    An internal event: a member of THAT event's own organisation, or a
//    global root administrator (or, since #514 part P2, that organisation's
//    own site administrator — see below). Everybody else — a signed-in member of a
//    DIFFERENT organisation, an account holding only the older portal-wide
//    `isAdmin` flag with no membership row here, or a signed-out visitor —
//    gets refused. The older `isAdmin` flag is deliberately NOT tested here,
//    for the same reason anon-checkin.php does not test it: any site
//    administrator can switch it on for any account in any organisation, so
//    it proves nothing about which organisation somebody actually belongs
//    to (#511, #514 finding 3).
//
//    ONE PAGE FOR BOTH CASES — changed again, 20 September 2026. This used
//    to send a signed-out visitor to sign in (302) for anything that was
//    not a public published event, so a real internal slug and a made-up
//    one looked the same until AFTER signing in. The owner's answer: that
//    still asked somebody with a DEAD registration link (the event since
//    deleted, or the link simply mistyped) to sign in for something that
//    no longer exists. Both cases now answer with the SAME page —
//    `Router::renderEventUnavailable()`, 404 underneath, with a sign-in
//    link for anybody who does have an account — and cost the same
//    database work either way, because the viewer test is inside the WHERE
//    clause below, not decided afterwards in PHP. A SIGNED-IN visitor who
//    may not see the event gets the same page too, just without the
//    sign-in link (they are already signed in).
//
//    WHAT THIS CANNOT DO. Inside MySQL, a slug that matches a real internal
//    row still costs reading that row before the WHERE clause rejects it —
//    microseconds, the same limit `rsvp.php`'s own comment already accepts
//    for the same reason.
//
//    #514 part P2 (21 September 2026): THE RULE NOW LIVES IN ONE PLACE. The
//    hand-written block that used to sit in this WHERE clause (public, or a
//    global administrator, or a member of THIS organisation) is replaced by
//    the shared rule, EventVisibility::where() in "session" mode — the same
//    test in meaning for the portal's own events, now also covering events
//    copied in from outside calendars by their own level, and written once
//    for every page instead of copied into each. The rule also has an
//    administrator branch for an active site administrator of the event's
//    own organisation. For the portal's own events that admits nobody new:
//    such a person needs an active account and an active membership row
//    there, which the old block's member test already accepted. The
//    reasoning above still holds; only where the rule is written changed. It is appended LAST, after this page's own
//    literal conditions (tools/audit-checks/check_sql_columns.py reads only
//    those; the fragment's own column names are checked by
//    tools/event-visibility-selftest.php), and its values are bound after
//    the slug and the organisation.
$viewerId   = EventVisibility::sessionViewerId(); // 0 when signed out — the rule then admits public events only
$siteId     = Site::id();
$visibility = EventVisibility::where('e', EventVisibility::MODE_SESSION, $viewerId, date('Y-m-d'));
$stmt = $mysqli->prepare(
    'SELECT e.eventID, e.eventName, e.eventSlug, e.startDateTime, e.endDateTime, e.isAllDay, e.registrationEnabled, '
    . '       e.registrationOpensAt, e.registrationClosesAt, e.isPublic, e.timezone '
    . 'FROM tblEvents e '
    . 'WHERE e.eventSlug = ? AND e.siteID = ? AND e.isDeleted = 0 '
    . "  AND e.status = 'published'"
    . $visibility['sql'] . ' LIMIT 1'
);
$stmt->bind_param('si' . $visibility['types'], $slug, $siteId, ...$visibility['params']);
$stmt->execute();
$event = $stmt->get_result()->fetch_assoc() ?: null;
$stmt->close();

if ($event === null) {
    Router::renderEventUnavailable();
    return;
}

// The times are readings on the EVENT's clock, as the event form saves them,
// so they are compared with that clock's "now" as text (#777). An event that
// is over is closed whatever its closing time says: most have none set, and
// the form used to stay open for ever.
$registrationRefusal = null;
$nowThere = I18n::wallClockNow(Site::zoneFor((string) $event['timezone']));
if ((int) $event['registrationEnabled'] !== 1) {
    $registrationRefusal = 'off';
} elseif (Events::isOver((string) $event['startDateTime'], $event['endDateTime'] !== null ? (string) $event['endDateTime'] : null, (int) $event['isAllDay'] === 1, (string) $event['timezone']) === true) {
    $registrationRefusal = 'closed';
} elseif ($event['registrationOpensAt'] !== null && (string) $event['registrationOpensAt'] > $nowThere) {
    $registrationRefusal = 'not-yet';
} elseif ($event['registrationClosesAt'] !== null && (string) $event['registrationClosesAt'] < $nowThere) {
    $registrationRefusal = 'closed';
}
// Members only until an anti-robot check is set up and working (D-240). The
// save handler asks again; not drawing the form stops nobody by itself.
if ($registrationRefusal === null
    && EventSuggestions::mayUseForm($mysqli, $siteId, (int) ($_SESSION['user_id'] ?? 0)) === false
) {
    $registrationRefusal = 'members-only';
}
if ($registrationRefusal !== null) {
    require __DIR__ . DIRECTORY_SEPARATOR . '_registration_closed.php';
    return;
}

$pageTitle = 'Register — ' . (string) $event['eventName'];
$csrf = htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8');
$captchaConfigured = class_exists(Captcha::class) === true && Captcha::isConfigured() === true;

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
if ($captchaConfigured === true) {
    echo Captcha::scriptTag();
}
?>

<div class="container py-4" style="max-width:720px;">
    <h1 class="h3 mb-1"><i class="fa-solid fa-user-plus me-2 text-primary"></i>Register for <?php echo htmlspecialchars((string) $event['eventName'], ENT_QUOTES, 'UTF-8'); ?></h1>
    <p class="text-muted small mb-4">Please fill in the details below. Required fields are marked with <span class="text-danger">*</span>.</p>

    <form method="post" action="<?php echo htmlspecialchars(Site::url('calendar/event/register/save'), ENT_QUOTES, 'UTF-8'); ?>" class="needs-validation">
        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
        <input type="hidden" name="slug" value="<?php echo htmlspecialchars($slug, ENT_QUOTES, 'UTF-8'); ?>">

        <?php
        // 👤 WHO IS THIS REGISTRATION FOR? (#492 part 3, the owner, 3 November
        //    2026.) Only a signed-in person is asked, because only they have
        //    an account to attach the registration to.
        //
        //    WHY THE QUESTION EXISTS. A registration is DELETED, not merely
        //    unnamed, when the person it belongs to asks to be forgotten —
        //    rightly, because it holds the registered person's name, date of
        //    birth, allergies and medical notes. Until now the portal recorded
        //    only who TYPED the form in, so erasing a volunteer who had
        //    registered somebody else's child deleted that child's
        //    registration, and that child's family had asked for nothing.
        //    There was no way for the volunteer to say so. This is it.
        //
        //    NEITHER ANSWER IS PRE-SELECTED, on purpose. A default would
        //    decide for somebody who did not read the question, and both
        //    defaults are wrong in a way that matters: "me" put the old fault
        //    back whenever a volunteer did not notice, and "somebody else"
        //    would quietly leave a member's own registration beyond the reach
        //    of their own erasure request. `required` makes a browser ask.
        //
        //    AND THE HANDLER DOES NOT REFUSE A REQUEST THAT ANSWERS NEITHER,
        //    which is said here rather than left to be discovered: this form
        //    can be posted to directly, and `required` is a courtesy to
        //    somebody filling the form in, never a boundary. An unanswered
        //    request is treated as "somebody else" — the registration stays
        //    and nobody else's record is destroyed, which is the safe
        //    direction of the two.
        if (isset($_SESSION['user_id']) === true && (int) $_SESSION['user_id'] > 0) {
            ?>
        <fieldset class="mb-4">
            <legend class="h6">Whose registration is this?</legend>
            <p class="text-muted small mb-2">
                You are signed in, so please tell us whether this registration is your own. It
                decides whose it is if either of you later asks us to delete everything we hold
                about them.
            </p>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="registeredFor" id="registeredForMe" value="me" required>
                <label class="form-check-label" for="registeredForMe">
                    It is for <strong>me</strong>
                </label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="registeredFor" id="registeredForOther" value="other" required>
                <label class="form-check-label" for="registeredForOther">
                    It is for <strong>somebody else</strong> &mdash; my child, or someone I am
                    filling this in on behalf of
                </label>
            </div>
        </fieldset>
            <?php
        }
        ?>

        <fieldset class="mb-4">
            <legend class="h6">Participant</legend>
            <div class="row g-2">
                <div class="col-md-6">
                    <label class="form-label small">Full name <span class="text-danger">*</span></label>
                    <input type="text" name="fullName" required maxlength="120" class="form-control">
                </div>
                <div class="col-md-3">
                    <label class="form-label small">Date of birth</label>
                    <input type="date" name="dateOfBirth" class="form-control">
                </div>
                <div class="col-md-3">
                    <label class="form-label small">Grade / year</label>
                    <input type="text" name="grade" maxlength="10" class="form-control" placeholder="e.g. 5">
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Gender</label>
                    <select name="gender" class="form-select">
                        <option value="">Prefer not to say</option>
                        <option value="male">Male</option>
                        <option value="female">Female</option>
                        <option value="other">Other</option>
                    </select>
                </div>
                <div class="col-md-6">
                    <label class="form-label small">Shirt size</label>
                    <select name="shirtSize" class="form-select">
                        <option value="">Choose…</option>
                        <option>YS</option><option>YM</option><option>YL</option>
                        <option>XS</option><option>S</option><option>M</option>
                        <option>L</option><option>XL</option><option>XXL</option>
                    </select>
                </div>
            </div>
        </fieldset>

        <fieldset class="mb-4">
            <legend class="h6">Health &amp; safety</legend>
            <div class="mb-2">
                <label class="form-label small">Allergies (food, environmental, medication)</label>
                <textarea name="allergies" rows="2" maxlength="500" class="form-control"></textarea>
            </div>
            <div class="mb-2">
                <label class="form-label small">Medical notes (asthma, anxiety triggers, etc.)</label>
                <textarea name="medicalNotes" rows="3" maxlength="1000" class="form-control"></textarea>
            </div>
        </fieldset>

        <fieldset class="mb-4">
            <legend class="h6">Parent / guardian (for under-18s)</legend>
            <div class="row g-2">
                <div class="col-md-6"><label class="form-label small">Parent / guardian name</label><input type="text" name="parentName" maxlength="120" class="form-control"></div>
                <div class="col-md-3"><label class="form-label small">Parent phone</label><input type="tel" name="parentPhone" maxlength="40" class="form-control"></div>
                <div class="col-md-3"><label class="form-label small">Parent email</label><input type="email" name="parentEmail" maxlength="255" class="form-control"></div>
            </div>
        </fieldset>

        <fieldset class="mb-4">
            <legend class="h6">Emergency contact</legend>
            <div class="row g-2">
                <div class="col-md-7"><label class="form-label small">Name</label><input type="text" name="emergencyContactName" maxlength="120" class="form-control"></div>
                <div class="col-md-5"><label class="form-label small">Phone</label><input type="tel" name="emergencyContactPhone" maxlength="40" class="form-control"></div>
            </div>
        </fieldset>

        <div class="form-check mb-4">
            <input class="form-check-input" type="checkbox" id="photoConsent" name="photoConsent" value="1">
            <label class="form-check-label small" for="photoConsent">
                I consent to photos of the participant being used in event-related materials.
            </label>
        </div>

        <?php if ($captchaConfigured === true): ?>
            <div class="mb-3"><?php echo Captcha::widget(); ?></div>
        <?php endif; ?>

        <button type="submit" class="btn btn-primary btn-lg"><i class="fa-solid fa-paper-plane me-1"></i>Submit registration</button>
        <a href="<?php echo htmlspecialchars(Site::url('calendar/event'), ENT_QUOTES, 'UTF-8'); ?>?slug=<?php echo htmlspecialchars($slug, ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-link">Cancel</a>
    </form>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
