<?php
// Path: _apps/calendar/submit.php
/**
 * -----------------------------------------------------------------------------
 * Calendar — Public "Submit an Event" Form 📅✏️ (#326)
 * -----------------------------------------------------------------------------
 * Public form letting any visitor (logged-in OR anonymous) propose an event.
 * Submissions land in `tblEvents` with `submissionStatus='pending'`,
 * `isPublic=0`, `status='draft'` and require admin approval before going live.
 * Mirrors the moderation pattern shipped for Prayer Requests (PR #129).
 *
 * @package   Portal\Calendar
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/326
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Captcha;
use Portal\Core\EventDateRange;
use Portal\Core\EventSuggestions;
use Portal\Core\FormKeep;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();

if ((App::settings('calendar.publicSubmit.enabled') ?? 'true') !== 'true') {
    Router::renderError(404);
    return;
}

$isLoggedIn   = isset($_SESSION['user_id']) === true && (int) $_SESSION['user_id'] > 0;
$allowAnon    = (App::settings('calendar.publicSubmit.allowAnonymous') ?? 'true') === 'true';
$requireCap   = (App::settings('calendar.publicSubmit.requireCaptcha')  ?? 'true') === 'true';

// 🤖 Is there actually a working anti-robot check to show?
//
//    Three things have to be true: an administrator asked for one, the class is
//    present, and a provider has genuinely been set up. The last one matters -
//    without it the box would render with nothing behind it.
//
//    This page used to test only that the CLASS existed, which it always does,
//    and then call a method on it that does not exist. See the note further
//    down at the point of use.
$captchaOn = $requireCap === true
    && class_exists(Captcha::class) === true
    && Captcha::isConfigured() === true;

if ($isLoggedIn === false && $allowAnon === false) {
    header('Location: ' . Site::url('login') . '?redirect=' . urlencode(Site::url('calendar/submit')), true, 302);
    exit();
}

$siteId = Site::id();

// 📂 Categories the public form can select from (admin restricts via setting).
$categories = [];
$stmt = $mysqli->prepare(
    'SELECT categoryID, categoryName FROM tblEventCategories WHERE siteID = ? OR siteID IS NULL ORDER BY categoryName ASC'
);
if ($stmt !== false) {
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $categories[] = $r;
    }
    $stmt->close();
}

$pageTitle   = 'Submit an Event';
$pageSection = 'calendar';
$csrf        = htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8');
$success     = isset($_GET['submitted']) === true;

// 💬 WHY THE REFUSAL IS SHOWN AT ALL (#777 round 6).
//    `submit-save.php` redirects back here with `?err=<code>` for EIGHT (nine since #885 added `category`)
//    different refusals, and this page read only `?submitted` -- so every one
//    of them was a bounce to a blank form with no message and everything the
//    visitor had typed gone. On a form reachable without signing in, that is
//    worse than most of the faults it refuses for.
//
//    Seven of the eight were already silent before #777; the eighth (`date`)
//    was effectively unreachable from a real browser, because a
//    `datetime-local` value never made `strtotime()` return false. Round 5
//    added range checking and an end-before-start test, which made `date`
//    reachable by ordinary user error -- so the silence stopped being
//    theoretical, and that is why this is fixed here rather than left.
//
//    ⚠️ THE LIST IS AN ALLOW-LIST, not the posted value. `$_GET` is the
//       visitor's, so printing it back would be their text on our page.
$errorCodes = [
    'required' => 'Please give the event a name and a start date and time.',
    'date'     => 'Please check the dates. Give a real date and time, and make sure the end is not before the start.',
    // #859: "what happens to your event" promised word of a rejection too, and
    //    only an approval is e-mailed (D-134).
    'contact'  => 'Please give your name and email address so we can e-mail you if your event is approved.',
    'email'    => 'That email address does not look right. Please check it.',
    // #885: a category that is not one of this calendar's (the form offers
    //    only its own, so this is reached by an edited post or a stale page).
    'category' => 'Please choose one of the categories offered, or leave the category empty.',
    // #1045 (D-181): a date outside the range events may be stored on. The
    //    words come from the ONE place that applies the range, so they name
    //    the same last year the handler refused against.
    'range'    => EventDateRange::refusalWords(),
    'captcha'  => 'The anti-robot check did not pass. Please try again.',
    'csrf'     => 'The form expired while you were filling it in. Please try again.',
    'db'       => 'Something went wrong at our end and the event was not saved. Please try again.',
    'save'     => 'Something went wrong at our end and the event was not saved. Please try again.',
];
$errorCode   = isset($_GET['err']) === true && is_string($_GET['err']) === true ? $_GET['err'] : '';
$errorText   = $errorCodes[$errorCode] ?? '';

// 🚪 Members only until an anti-robot check is set up (owner, 16 December
//    2026). calendar/submit-save asks the same question before it saves.
$mayUseForm = EventSuggestions::mayUseForm($mysqli, $siteId, $isLoggedIn === true ? (int) $_SESSION['user_id'] : 0, $requireCap);

// 💾 What this person typed last time, if that attempt was sent back (#1263 M13).
//    Handed back ONCE, to the same person (a visitor is account 0), in this
//    organisation, within fifteen minutes. Read BEFORE the header so it is gone
//    even if the page is not drawn.
$kept = FormKeep::takeNow('suggest-event', $siteId) ?? [];
$keptText = static fn (string $name): string => htmlspecialchars((string) ($kept[$name] ?? ''), ENT_QUOTES, 'UTF-8');

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 📦 The anti-robot provider's own script. Missing entirely until now, so
//    even once the box below is drawn correctly there would be nothing behind
//    it. Goes after the page header and before the form, matching
//    calendar/event-register and forms/public.
if ($captchaOn === true) {
    echo Captcha::scriptTag();
}
?>

<div class="container py-4" style="max-width: 720px;">
    <h1 class="h3 mb-2"><i class="fa-solid fa-calendar-plus me-2 text-primary"></i>Submit an Event</h1>
    <p class="text-muted">
        Propose an event for the
        <?php echo htmlspecialchars(Site::productName(), ENT_QUOTES, 'UTF-8'); ?>
        calendar. Submissions are reviewed by an admin before going live.
    </p>

    <?php if ($errorText !== ''): ?>
        <div class="alert alert-warning">
            <i class="fa-solid fa-triangle-exclamation me-1"></i>
            <?php echo htmlspecialchars($errorText, ENT_QUOTES, 'UTF-8'); ?>
        </div>
    <?php endif; ?>
    <?php if ($success === true): ?>
        <div class="alert alert-success">
            <i class="fa-solid fa-check-circle me-1"></i>
            Thank you — your event has been submitted. We'll review it shortly.
            <?php
            // ✉️ #859, D-134. This promised an e-mail on approval for years
            //    and nothing sent one. Approving now e-mails the address given
            //    here (`EventSuggestions::tellSuggesterApproved()`), once, and
            //    nothing on a rejection, so the sentence says exactly that.
            //    Shown only to somebody not signed in: a member gives no
            //    address and is not e-mailed.
            if ($isLoggedIn === false): ?>
                If it is approved, we will e-mail you at the address you gave to say so. We will not e-mail you if it is not approved.
            <?php endif; ?>
        </div>
        <a href="<?php echo htmlspecialchars(Site::url('calendar'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary"><i class="fa-solid fa-arrow-left me-1"></i> Back to calendar</a>
    <?php elseif ($mayUseForm === false): ?>
        <div class="alert alert-info" data-suggest-members-only>
            Only members can suggest an event at the moment.
            <?php if ($isLoggedIn === false): ?>
                If you are a member, please sign in first.
            <?php endif; ?>
        </div>
        <?php if ($isLoggedIn === false): ?>
            <a href="<?php echo htmlspecialchars(Site::url('login') . '?redirect=' . urlencode(Site::url('calendar/submit')), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-primary">Sign in</a>
        <?php endif; ?>
        <a href="<?php echo htmlspecialchars(Site::url('calendar'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">Back to calendar</a>
    <?php else: ?>
        <form method="post" action="<?php echo htmlspecialchars(Site::url('calendar/submit-save'), ENT_QUOTES, 'UTF-8'); ?>" autocomplete="off" data-portal-warn-unsaved>
<p class="small text-muted mb-3"><span class="text-danger" aria-hidden="true">*</span> means the box must be filled in.</p>

            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">

            <div class="row g-3">
                <div class="col-md-12">
                    <label for="eventName" class="form-label">Event title <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden">(required)</span></label>
                    <input type="text" id="eventName" name="eventName" required maxlength="255" class="form-control" value="<?php echo $keptText('eventName'); ?>">
                </div>

                <div class="col-md-6">
                    <label for="startDateTime" class="form-label">Starts <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden">(required)</span></label>
                    <input type="datetime-local" id="startDateTime" name="startDateTime" required class="form-control" value="<?php echo $keptText('startDateTime'); ?>">
                </div>
                <div class="col-md-6">
                    <label for="endDateTime" class="form-label">Ends</label>
                    <input type="datetime-local" id="endDateTime" name="endDateTime" class="form-control" value="<?php echo $keptText('endDateTime'); ?>">
                </div>

                <div class="col-md-6">
                    <label for="categoryID" class="form-label">Category</label>
                    <select id="categoryID" name="categoryID" class="form-select">
                        <option value="">— pick a category —</option>
                        <?php foreach ($categories as $c): ?>
                            <option value="<?php echo (int) $c['categoryID']; ?>"<?php echo $keptText('categoryID') === (string) (int) $c['categoryID'] ? ' selected' : ''; ?>><?php echo htmlspecialchars((string) $c['categoryName'], ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-6">
                    <label for="locationName" class="form-label">Location</label>
                    <input type="text" id="locationName" name="locationName" maxlength="255" class="form-control" placeholder="e.g. Church Hall" value="<?php echo $keptText('locationName'); ?>">
                </div>

                <div class="col-12">
                    <label for="description" class="form-label">Description</label>
                    <textarea id="description" name="description" rows="6" class="form-control" placeholder="What's happening? Who's it for? Anything attendees should bring?"><?php echo $keptText('description'); ?></textarea>
                </div>

                <?php if ($isLoggedIn === false): ?>
                    <div class="col-md-6">
                        <label for="submitterName" class="form-label">Your name <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden">(required)</span></label>
                        <input type="text" id="submitterName" name="submitterName" required maxlength="120" class="form-control" value="<?php echo $keptText('submitterName'); ?>">
                    </div>
                    <div class="col-md-6">
                        <label for="submitterEmail" class="form-label">Your email <span class="text-danger" aria-hidden="true">*</span><span class="visually-hidden">(required)</span></label>
                        <input type="email" id="submitterEmail" name="submitterEmail" required maxlength="255" class="form-control" value="<?php echo $keptText('submitterEmail'); ?>">
                        <div class="form-text">We'll email you at this address once, if your event is approved, and not otherwise.</div>
                    </div>

                    <?php
                    /*
                     * 🛑 This called Captcha::renderWidget(), which does not exist.
                     *    The class offers widget() and verify(). Because this page is
                     *    PUBLIC and the setting that switches it on is seeded "true",
                     *    an ordinary visitor opening /calendar/submit hit a fatal
                     *    error while the page was still drawing - not on pressing
                     *    Send, but on simply arriving.
                     *
                     *    The guard above it tested class_exists(), which is always
                     *    true, so it gave every appearance of being careful while
                     *    checking nothing that could fail.
                     *
                     *    Written to match the working pages (calendar/event-register
                     *    and forms/public): the provider's script goes in once, near
                     *    the top, and the box itself goes here.
                     */
                    ?>
                    <?php if ($captchaOn === true): ?>
                        <div class="col-12">
                            <?php echo Captcha::widget(); ?>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

                <div class="col-12">
                    <button type="submit" class="btn btn-primary"><i class="fa-solid fa-paper-plane me-1"></i> Submit for review</button>
                    <a href="<?php echo htmlspecialchars(Site::url('calendar'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary ms-2">Cancel</a>
                </div>
            </div>
        </form>
    <?php endif; ?>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
