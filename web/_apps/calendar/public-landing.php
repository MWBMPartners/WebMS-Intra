<?php
// Path: _apps/calendar/public-landing.php
/**
 * -----------------------------------------------------------------------------
 * Calendar — Per-event public landing page 📣 (#346)
 * -----------------------------------------------------------------------------
 * Brand-aware short URL /e/<slug>. Renders a single-purpose marketing page:
 *   • Hero with event name + tagline + brand background
 *   • Live countdown widget (CSS + a tiny JS tick)
 *   • Date / time / location
 *   • Big "Register / RSVP" CTA (deep-link to /calendar/event?slug=…)
 *   • QR code, drawn HERE by Portal\Core\Qr and written into the page as a
 *     data: URI. This line used to say "via Google Charts QR API for v1;
 *     self-hosted in v1.1" and was left behind when #623 made Qr the one
 *     place a QR picture is made. Nothing here asks another website to draw
 *     one, and nothing may: the text being encoded would travel in that
 *     address, and this page writes its own <head> so it sends no page rule
 *     to stop the request. Guarded by
 *     tools/audit-checks/check_no_outside_qr_service.py.
 *   • Brand attribution footer
 *
 * Different from /calendar/event?slug=… (which is the data-rich detail
 * page inside the portal chrome). This one has NO portal nav — it's a
 * standalone landing target you can print on a flyer or share in WhatsApp.
 *
 * @package   Portal\Calendar
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/346
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\EventVisibility;
use Portal\Core\Qr;
use Portal\Core\Settings;
use Portal\Core\Site;

$slug = (string) ($_GET['slug'] ?? '');
if ($slug === '' || preg_match('/^[a-z0-9][a-z0-9\-]{0,79}$/i', $slug) !== 1) {
    http_response_code(400); exit('Invalid slug.');
}

$siteId = Site::id();

// 🔒 Only an event the whole world may see. This page needs no sign-in, so
//    without a test here an INTERNAL event - a leadership meeting, a pastoral
//    visit - would be shown in full to anybody who guessed or was given its
//    address.
//
//    This page was unreachable until 11 September 2026, because the part of
//    the router that loads it was never handing it a database connection.
//    Fixing that made the page work, and in the same moment would have made
//    this gap live. The identical gap was found in the calendar widget the day
//    before: a page nobody can open is a page nobody has checked, so making one
//    reachable is a security change, not a repair.
//
// 👁️ #514 part P2: the test used to be the literal `isPublic = 1`. It is now
//    the one shared rule, EventVisibility::where(), in "anonymous" mode: this
//    page never uses a session, so the rule looks as NOBODY (viewer 0) — the
//    portal's own events only when marked public, and an event copied in from
//    an outside calendar only at its public level. The rule's fragment goes
//    LAST, after the page's own literal conditions, where
//    tools/audit-checks/check_sql_columns.py can still read them; the
//    fragment's own column names are checked by
//    tools/event-visibility-selftest.php. canSeeFull (1 = full details, 0 =
//    title, date and time only) is selected beside the row, and its values
//    are bound first because the SELECT list comes before the WHERE.
$today      = date('Y-m-d');
$visibility = EventVisibility::where('e', EventVisibility::MODE_ANONYMOUS, 0, $today);
$fullDetail = EventVisibility::fullDetailSelect('e', EventVisibility::MODE_ANONYMOUS, 0, $today, 'canSeeFull');
// 🧩 The canSeeFull expression goes in through sprintf()'s `%s`, not by
//    joining it in with `.`: tools/audit-checks/check_sql_columns.py does
//    not recognise a statement at all when PHP code sits between SELECT
//    and FROM, which would hide this whole statement — the page's own
//    column names included — from it (measured while building #514 part
//    P2). The text sprintf() puts in is SQL built by EventVisibility
//    itself, never anything a visitor sent; every value is still bound.
$stmt = $mysqli->prepare(sprintf(
    'SELECT e.eventID, e.eventName, e.eventSlug, e.description, e.startDateTime, e.endDateTime, '
    // The event's own zone (#777 part two): the countdown below needs the
    // instant the event starts, and that depends on the clock it was written on.
    . '       `e`.`timezone`, '
    . '       e.locationName, e.locationAddress, e.status, e.capacityCount, %s '
    . 'FROM tblEvents e WHERE e.eventSlug = ? AND e.siteID = ? AND e.isDeleted = 0 AND e.status = "published"',
    $fullDetail['sql']
) . $visibility['sql'] . ' LIMIT 1');
$stmt->bind_param(
    $fullDetail['types'] . 'si' . $visibility['types'],
    ...array_merge($fullDetail['params'], [$slug, $siteId], $visibility['params'])
);
$stmt->execute();
$event = $stmt->get_result()->fetch_assoc() ?: null;
$stmt->close();

// 📭 Not found. Deliberately NOT changed to the shared "not available" page
//    (Router::renderEventUnavailable()) by #514 part P2: that change was not
//    asked of this page. It shows only events the whole world may see, so an
//    event the rule refuses and a slug that matches nothing already reach
//    this same line through the same single query and get this same answer —
//    "refused" and "missing" already look alike here.
if ($event === null) { http_response_code(404); exit('Event not found.'); }

// 👁️ At "title, date and time only" (canSeeFull 0 — an imported event whose
//    details are limited) the description, the location and the address are
//    emptied here, so neither the page, its meta description nor anything
//    else below can show them. The number comes back as 1 or 0, never
//    true/false.
$canSeeFull = (int) $event['canSeeFull'] === 1;
$event      = EventVisibility::redact($event, $canSeeFull);

$showQr        = ((string) Settings::get('public_landing.show_qr',        '1')) === '1';
$showCountdown = ((string) Settings::get('public_landing.show_countdown', '1')) === '1';
$brandName     = method_exists(Site::class, 'productName') === true ? (string) Site::productName() : 'Portal';
// 🛑 These two used to call Site::name() and Site::branding() with no
//    argument. Neither exists. Site has no name() method at all, and
//    branding() takes one required argument and returns a single piece of
//    text, not a list.
//
//    Both throw, and because they sit AFTER the lookup that handles a bad
//    request, the failure only happened on the SUCCESS path: a wrong address
//    correctly showed "not found", while a perfectly good one returned an
//    error page. So the page never worked for anybody, and nothing in the
//    error log distinguished it from an ordinary missing page.
//
//    Left as ordinary text with a sensible fallback, because branding()
//    returns nothing at all when no site has been loaded.
$siteName      = (string) (Site::branding('name')  ?? 'Portal');
$primaryColor  = (string) (Site::branding('color') ?? '#5e6ad2');
// 🎨 D-091: this page draws its own head, so it does not get header.php's
//    style block. It asks the same class for readable values: the words on
//    the colour (white, or dark on a pale colour), a deeper shade for the
//    hero's gradient that moves AWAY from those words (the old 30% black made
//    dark words on a pale colour worse), and the colour as words on white.
$brand         = \Portal\Core\BrandColour::tokens($primaryColor);
// The countdown boxes tint the hero AWAY from its words too (round 2 of the
// check: a 15% white panel under white words took the labels below 4.5:1).
$boxTint       = ($brand['textOnPrimary'] === '#ffffff') ? 'rgba(0,0,0,.18)' : 'rgba(255,255,255,.35)';

// 🕰️ #777 part two. `startDateTime` is a reading on the EVENT's own clock
//    (`tblEvents.timezone`), and this used to be `strtotime()` of it -- which
//    reads it on PHP's default zone, the organisation's. So an event in
//    another zone counted down to the wrong instant, and on the morning the
//    clocks go forward a start inside the missing hour was SHOWN an hour late
//    ("01:30" printed as "02:30"). The words now come from the reading itself
//    and only the countdown, which genuinely needs an instant, is given one,
//    on the event's own clock.
$startReading = (string) $event['startDateTime'];
$startInstant = \Portal\Core\I18n::wallClockInstant($startReading, Site::zoneFor((string) ($event['timezone'] ?? '')));
$startTs   = $startInstant !== null ? $startInstant->getTimestamp() : 0;
$startIso  = $startInstant !== null ? $startInstant->format('c') : '';
$startNice = \Portal\Core\I18n::formatClockDateTime($startReading, 'l j F Y, H:i');

// 🔗 #636: `PortalAddress` is the ONE place that decides this address, so the
//    configured portal address wins over whatever host name a visitor sent.
$publicUrl = \Portal\Core\PortalAddress::forPage('e/' . urlencode((string) $event['eventSlug']));
$rsvpUrl   = Site::url('calendar/event') . '?slug=' . urlencode((string) $event['eventSlug']);
// 📱 THE PICTURE IS DRAWN HERE, BY THE PORTAL (#623).
//    This line used to build a chart.googleapis.com address and show it in
//    an <img>. That sent this event's public address, and the IP address of
//    every single visitor, to Google -- on a page that needs no sign-in, so
//    for anybody who opened the link. Unlike the two-step set-up page, where
//    the same mistake was hidden because the portal's page rule refused the
//    image, THIS page writes its own <head> and sends no such rule, so the
//    picture really did load and the request really was made.
//    Qr draws it instead, written straight into the page. Nothing leaves the
//    server. Found by the independent check of #623.
//    If the drawing fails, the PICTURE is left out and the address is still
//    printed underneath in words, so nobody loses anything they cannot copy
//    (see the block itself). Only the kind of fault is logged, never the
//    address: a fault's own words can quote it, and a visitor chooses part
//    of it.
//    DRAWN ONLY IF THE PAGE WILL SHOW IT. With the setting switched off the
//    portal used to draw a picture and throw it away on every single
//    request, and a visitor sending a very long Host header could make it
//    attempt one, and write a line in the log, on a page that was not going
//    to show a picture at all. Both found by the check of the fix round.
$qrSrc = '';
if ($showQr === true) {
    try {
        $qrSrc = Qr::dataUri($publicUrl, ['size' => 200, 'ecc' => 'M']);
    } catch (\Throwable $problem) {
        error_log('public-landing: the event QR picture could not be drawn: ' . get_class($problem));
        $qrSrc = '';
    }
}

$eventNameSafe = htmlspecialchars((string) $event['eventName'], ENT_QUOTES, 'UTF-8');
?><!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo $eventNameSafe; ?> &middot; <?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?></title>
    <?php
    // 🔗 #569 — the description, canonical address and preview card, from the
    //    ONE shared file. This page prints its own <head>, so it includes that
    //    file itself rather than inheriting it from header.php.
    //
    // 👁️ AND #514 part P2 still decides WHAT IT MAY SAY. At "title, date and
    //    time only" a link preview must show no more than the page itself
    //    does, so the description is the event's NAME, which is already in the
    //    <title> and discloses nothing further. Only a viewer who may see the
    //    whole event gets the event's own words.
    //
    //    THIS USED TO WRITE A SECOND SET OF TAGS of its own, below the shared
    //    file's, and an independent check caught it: two `og:title` lines, and
    //    when the viewer could see everything, a second `description`, an
    //    `og:type` of `event` contradicting the shared file's `website`, and a
    //    second `og:url` that could differ from the canonical address. Its
    //    comment then claimed there was "no meta description" in the limited
    //    case, which the shared file had already made untrue. One place writes
    //    these tags now.
    //
    //    WHAT IS GIVEN UP, said plainly: `og:type` is `website` rather than
    //    `event` for everybody. Nothing reads it here that would behave
    //    differently, and one honest set of tags beats two contradictory ones.
    $pageTitle       = (string) $event['eventName'];
    $pageDescription = $canSeeFull === true
        ? mb_substr((string) ($event['description'] ?? ''), 0, 160)
        : (string) $event['eventName'];
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'head-meta.php';
    ?>
    <link rel="stylesheet" href="<?php echo htmlspecialchars(\Portal\Core\Asset::url('/assets/css/portal.css'), ENT_QUOTES, 'UTF-8'); ?>">
    <style>
        body { margin: 0; font-family: system-ui, -apple-system, sans-serif; background: #f8f9fa; }
        .landing-hero {
            background: linear-gradient(135deg, <?php echo htmlspecialchars($brand['primary'], ENT_QUOTES, 'UTF-8'); ?> 0%,
                        <?php echo htmlspecialchars($brand['active'], ENT_QUOTES, 'UTF-8'); ?> 100%);
            color: <?php echo htmlspecialchars($brand['textOnPrimary'], ENT_QUOTES, 'UTF-8'); ?>; padding: 4rem 1rem; text-align: center;
        }
        .landing-hero h1 { font-size: clamp(2rem, 6vw, 4rem); margin: 0 0 .5rem; font-weight: 800; }
        .landing-hero p.tagline { font-size: 1.25rem; margin: 0 0 2rem; } /* full strength: faded, the words on the colour fell below 4.5:1 (D-091) */
        .countdown { display: flex; gap: 1rem; justify-content: center; margin: 2rem 0; flex-wrap: wrap; }
        .countdown .box { background: <?php echo htmlspecialchars($boxTint, ENT_QUOTES, 'UTF-8'); ?>; padding: 1rem 1.5rem; border-radius: 8px; min-width: 80px; }
        .countdown .num { font-size: 2.5rem; font-weight: 800; display: block; line-height: 1; }
        .countdown .label { font-size: .75rem; text-transform: uppercase; letter-spacing: 1px; }
        .cta-btn {
            display: inline-block; background: #fff;
            color: <?php echo htmlspecialchars($brand['light']['primaryText'], ENT_QUOTES, 'UTF-8'); ?>;
            padding: 1rem 2.5rem; border-radius: 50px; text-decoration: none;
            font-size: 1.25rem; font-weight: 700; margin-top: 1.5rem;
            box-shadow: 0 4px 12px rgba(0,0,0,.15);
        }
        .cta-btn:hover { transform: translateY(-2px); transition: transform .15s; }
        .landing-body { max-width: 720px; margin: 2rem auto; padding: 0 1rem; }
        .info-card { background: #fff; padding: 1.5rem; border-radius: 8px; margin-bottom: 1rem; box-shadow: 0 1px 4px rgba(0,0,0,.05); }
        .info-card h2 { margin-top: 0; font-size: 1.1rem; color: <?php echo htmlspecialchars($brand['light']['primaryText'], ENT_QUOTES, 'UTF-8'); ?>; }
        .qr-block { text-align: center; padding: 2rem; }
        .qr-block img { width: 180px; height: 180px; }
        .landing-footer { text-align: center; padding: 2rem 1rem; color: #6c757d; font-size: .85rem; }
    </style>
</head>
<body>

<section class="landing-hero">
    <h1><?php echo $eventNameSafe; ?></h1>
    <p class="tagline"><?php echo htmlspecialchars($startNice, ENT_QUOTES, 'UTF-8'); ?></p>

    <?php if ($showCountdown === true && $startTs > time()): ?>
    <div class="countdown" data-target="<?php echo htmlspecialchars($startIso, ENT_QUOTES, 'UTF-8'); ?>">
        <div class="box"><span class="num" data-unit="days">--</span><span class="label">Days</span></div>
        <div class="box"><span class="num" data-unit="hours">--</span><span class="label">Hours</span></div>
        <div class="box"><span class="num" data-unit="mins">--</span><span class="label">Mins</span></div>
        <div class="box"><span class="num" data-unit="secs">--</span><span class="label">Secs</span></div>
    </div>
    <?php endif; ?>

    <a href="<?php echo htmlspecialchars($rsvpUrl, ENT_QUOTES, 'UTF-8'); ?>" class="cta-btn">
        <i class="fa-solid fa-arrow-right"></i> Register now
    </a>
</section>

<main class="landing-body">
    <?php if (!empty($event['description'])): ?>
        <div class="info-card">
            <h2>About</h2>
            <p><?php echo nl2br(htmlspecialchars((string) $event['description'], ENT_QUOTES, 'UTF-8')); ?></p>
        </div>
    <?php else: ?>
        <?php
        // 📜 A holiday shown as title and date only has no description to carry
        //    its source's licence credit, so it is printed here.
        echo \Portal\Core\HolidayEventFacts::creditHtml(
            \Portal\Core\HolidayEventFacts::creditsForEvent($mysqli, (int) $event['eventID'], $siteId)
        );
        ?>
    <?php endif; ?>

    <?php if (!empty($event['locationName'])): ?>
        <div class="info-card">
            <h2><i class="fa-solid fa-location-dot me-1"></i>Where</h2>
            <p>
                <strong><?php echo htmlspecialchars((string) $event['locationName'], ENT_QUOTES, 'UTF-8'); ?></strong>
                <?php if (!empty($event['locationAddress'])): ?>
                    <br><?php echo nl2br(htmlspecialchars((string) $event['locationAddress'], ENT_QUOTES, 'UTF-8')); ?>
                <?php endif; ?>
            </p>
        </div>
    <?php endif; ?>

    <?php if ($showQr === true): ?>
        <div class="info-card qr-block">
            <h2>Share this event</h2>
            <?php if ($qrSrc !== ''): ?>
                <p class="small">Anyone with a phone camera can scan to open this page.</p>
                <img src="<?php echo htmlspecialchars($qrSrc, ENT_QUOTES, 'UTF-8'); ?>" alt="QR code linking to <?php echo $eventNameSafe; ?>">
            <?php endif; ?>
            <?php
            // 📋 THE ADDRESS IS PRINTED WHETHER OR NOT THERE IS A PICTURE.
            //    It used to sit inside the test for the picture, so when the
            //    drawing failed the address went with it and the block said
            //    "Share this event" and nothing else -- while the comment by
            //    the drawing promised the address was there "either way".
            //    That was an untrue comment of exactly the kind this work is
            //    about, and the independent check of the fix round caught it.
            //    A visitor who cannot scan can still copy the address.
            ?>
            <p class="small" style="word-break:break-all; margin-top:1rem;"><?php echo htmlspecialchars($publicUrl, ENT_QUOTES, 'UTF-8'); ?></p>
        </div>
    <?php endif; ?>
</main>

<footer class="landing-footer">
    <p>Hosted by <strong><?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?></strong>
       &middot; Powered by <?php echo htmlspecialchars($brandName, ENT_QUOTES, 'UTF-8'); ?></p>
</footer>

<?php if ($showCountdown === true && $startTs > time()): ?>
<script>
(function() {
    const el = document.querySelector('.countdown');
    if (!el) return;
    const target = new Date(el.dataset.target).getTime();
    function tick() {
        const diff = Math.max(0, target - Date.now());
        const s = Math.floor(diff / 1000);
        const d = Math.floor(s / 86400);
        const h = Math.floor((s % 86400) / 3600);
        const m = Math.floor((s % 3600) / 60);
        const sec = s % 60;
        el.querySelector('[data-unit=days]').textContent  = String(d).padStart(2, '0');
        el.querySelector('[data-unit=hours]').textContent = String(h).padStart(2, '0');
        el.querySelector('[data-unit=mins]').textContent  = String(m).padStart(2, '0');
        el.querySelector('[data-unit=secs]').textContent  = String(sec).padStart(2, '0');
    }
    tick();
    setInterval(tick, 1000);
})();
</script>
<?php endif; ?>

</body>
</html>
