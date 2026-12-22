<?php
// Path: _apps/noticeboard/foyer.php
/**
 * -----------------------------------------------------------------------------
 * The noticeboard's foyer slideshow 📺 (#493, package P2b; D-086)
 * -----------------------------------------------------------------------------
 * A screen in the building plays the organisation's posters full-screen, one
 * after another, with no sign-in. Address: /noticeboard/foyer?token=<the secret>.
 *
 * THE PARAMETER IS CALLED `token` ON PURPOSE (round 1 of the check):
 * `Logger::withoutJobToken()` blanks a parameter of that name before an
 * address is written to the error log, an alert e-mail or the outside error
 * service. Under any other name a fault on this page would record the secret.
 *
 * WHICH ORGANISATION, AND WHICH POSTERS
 * --------------------------------------
 * The organisation is taken from the secret ALONE (`NoticeboardFoyer::
 * siteForToken()`), never from the address the request arrived at, so one
 * organisation's screen can never show another's posters. Which posters is
 * `NoticeboardFoyer::posters()`: public posters only (decided by
 * `PublicWebsite::posterWhere()` and nothing else) unless the installation
 * permits and the organisation chose every poster (D-086).
 *
 * WHAT THIS PAGE SENDS, AND WHY
 * -----------------------------
 * It draws its own <head> (no menus, nothing of the portal around it), so it
 * sends its own rules, because a page that writes its own head gets none from
 * header.php (#623):
 *   - a script rule allowing only this page's own nonce'd script;
 *   - `Referrer-Policy: no-referrer`, because the secret is in this page's
 *     address and a poster's picture may come from another website, which
 *     would otherwise be told the address in the Referer header;
 *   - `X-Robots-Tag: noindex, nofollow` and the same in a meta tag, so a
 *     search engine that ever met the address does not list it;
 *   - `Cache-Control: no-store, private`. The `private` is load-bearing (round
 *     3 of the check, measured in a real browser): the portal's service
 *     worker keeps a copy of a signed-out page whatever `no-store` says, and
 *     refuses only `private`. A kept copy carries `X-Portal-Foyer: 1`, so
 *     during an outage the reload check below got the copy, reloaded into it,
 *     and dropped whatever the slides had loaded — and the copy outlived a
 *     replaced link.
 * An unknown, replaced or malformed secret answers a plain 404 with nothing
 * that says whether any foyer link exists — and so does a link whose
 * organisation has switched the Noticeboard off. That switch is asked HERE,
 * for the organisation the secret names (`AppRegistry::isEnabledForSite()`),
 * because the router's own test reads the organisation of the ADDRESS, which
 * for a signed-out screen is always the default one (round 1 of the check;
 * `AppRegistry::ROUTES_JUDGING_THEIR_OWN_ORGANISATION`).
 *
 * THE RELOAD ASKS FIRST. The page reloads itself every thirty minutes so
 * changes appear. It used to reload blindly, so one reload that met the
 * upgrade page (503), an error page or no connection left the screen on that
 * page for good. It now fetches its own address first, and reloads only on
 * an answer from THIS page — marked `X-Portal-Foyer: 1`, which every answer
 * this file gives carries, the 404 included — with status 200 or 404 (a
 * replaced link, or the noticeboard switched off, so the screen stops
 * showing posters as it should). Anything else — the upgrade page, an error,
 * the router's own 404, no answer, or the portal's offline page, which the
 * portal's service worker answers with status 200 when the network is down
 * (round 2 of the check) — keeps the slides playing and asks again a minute
 * later. The check sends the same cookies the reload will, so the two get
 * the same answer.
 *
 * @package   Portal\Apps\Noticeboard
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright All Rights Reserved — MWBM Partners Ltd (t/a MWservices)
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\AppRegistry;
use Portal\Core\NoticeboardColours;
use Portal\Core\NoticeboardFoyer;
use Portal\Core\NoticeboardMedia;
use Portal\Core\NoticeboardPosters;
use Portal\Core\NoticeboardSchedule;
use Portal\Core\NoticeboardVideo;
use Portal\Core\PublicDoor;
use Portal\Core\Qr;

header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
// Marks every answer this page gives, so the screen's reload can tell its own
// page from anything else answering at the same address (see above).
header('X-Portal-Foyer: 1');

// 📌 #1257 (P5): the secret names an organisation AND a board (the default board where the link has none).
//    A link whose board is archived, off the door or no longer open to every member is an unknown link.
$target = NoticeboardFoyer::boardForToken($mysqli, $_GET['token'] ?? null);
$siteId = $target === null ? null : $target['siteId'];
if ($siteId === null || AppRegistry::isEnabledForSite('noticeboard', $siteId) === false) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Not found.\n";
    return;
}

$posters = NoticeboardFoyer::posters($mysqli, $siteId, $target['board']);
// 🎞️ #1257 (B1, item 20): how THIS screen plays, from its own link's row: seconds per slide (6 to 30) and the corner QR code.
$screen = NoticeboardFoyer::screenSettings($mysqli, $_GET['token'] ?? null);
// 🔗 The QR code is drawn ONLY for a notice already on the public website today (the one rule, `publicTodayIds()`): a QR code
//    for a members-only notice would send a stranger to a sign-in page. Its address is the notice's own public page.
$publicIds = $screen['qr'] === true ? NoticeboardSchedule::publicTodayIds($mysqli, $siteId) : [];
// The organisation's name, for the page's title (a screen in a building says whose it is).
$nameStmt = $mysqli->prepare('SELECT `siteName` FROM `tblSites` WHERE `siteID` = ? LIMIT 1');
$nameStmt->bind_param('i', $siteId);
$nameStmt->execute();
$nameRow = $nameStmt->get_result()->fetch_assoc();
$nameStmt->close();
$orgName = trim((string) ($nameRow['siteName'] ?? ''));
// 🎨 #1257 (P6): the board's own colours as custom properties; '' for a board that chose none.
$boardCss = NoticeboardColours::foyerCss($target['board']);
$nonce   = App::cspNonce();
header("Content-Security-Policy: default-src 'none'; script-src 'nonce-" . $nonce . "'; style-src 'unsafe-inline'; connect-src 'self'; "
    . "img-src 'self' https: data:; media-src 'self' https:; frame-src https://www.canva.com; base-uri 'none'; form-action 'none'; frame-ancestors 'self'");

$esc      = static fn (?string $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
// Only addresses a poster's own save already accepted (http(s) absolute or
// root-relative) are drawn; anything else is left out rather than trusted.
$safe = static fn (string $u): string => preg_match('#^(https?://|/)#i', $u) === 1 ? $u : '';
// 🔑 D-285: the portal's own picture and video files are given only to a signed-in viewer of the board's audience, a share
//    link, or THIS screen's own secret. A screen has no sign-in, so an own-upload address carries the screen's secret in
//    the same `token` parameter (the one the logs blank). Only an address `extractStoredName()` recognises as the portal's
//    own upload gets it: an outside picture's address is never given the secret.
$screenToken = NoticeboardMedia::isTokenShape($_GET['token'] ?? null) === true ? (string) $_GET['token'] : '';
$withScreenToken = static function (string $u) use ($screenToken): string {
    if ($u === '' || $screenToken === '' || NoticeboardMedia::extractStoredName($u) === null) {
        return $u;
    }
    return $u . (str_contains($u, '?') === true ? '&' : '?') . 'token=' . rawurlencode($screenToken);
};
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title><?php echo $esc($orgName === '' ? 'Noticeboard' : $orgName . ' noticeboard'); ?></title>
    <link rel="icon" type="image/svg+xml" href="/assets/images/icon.svg">
    <style>
<?php if ($boardCss !== ''): ?>
        <?php echo $boardCss; // only # and hexadecimal digits inside fixed names: NoticeboardColours re-checks every value ?>

<?php endif; ?>
        html, body { margin: 0; height: 100%; background: var(--nb-wall, #0f1115); color: var(--nb-text, #e8eaf0); font-family: system-ui, -apple-system, sans-serif; overflow: hidden; }
        .slide { position: absolute; inset: 0; display: none; align-items: center; justify-content: center; flex-direction: column; text-align: center; padding: 4vh 4vw; box-sizing: border-box; }
        .slide.on { display: flex; animation: slide-fade .8s ease; }
        @keyframes slide-fade { from { opacity: 0; } to { opacity: 1; } }
        /* Reduced motion: no fade at all (a hard cut), as the visitor's own setting asks. */
        @media (prefers-reduced-motion: reduce) { .slide.on { animation: none; } }
        body.idle { cursor: none; }
        .slide .details { font-size: 2.6vh; margin-top: 1.5vh; max-width: 80vw; white-space: pre-line; }
        .slide .qr { position: absolute; right: 2vw; bottom: 2vh; width: 15vh; height: 15vh; background: #fff; padding: 1vh; border-radius: 1vh; box-sizing: border-box; }
        .slide img, .slide video { max-width: 100%; max-height: 82vh; object-fit: contain; }
        .slide iframe { width: 80vw; height: 80vh; border: 0; }
        .slide h1 { font-size: 5vh; margin: 2vh 0 1vh; color: var(--nb-heading, inherit); }
        .slide .kicker { font-size: 2.6vh; letter-spacing: .1em; text-transform: uppercase; opacity: .85; color: var(--nb-accent, inherit); }
        .slide .when { font-size: 3vh; margin-top: 1vh; }
        .slide .caption { font-size: 2.8vh; margin-top: 1.5vh; padding: 1vh 2vw; max-width: 100%; border-radius: 1vh; background: rgba(255, 255, 255, .1); }
        .empty { display: flex; height: 100%; align-items: center; justify-content: center; font-size: 3vh; }
    </style>
</head>
<body>
<?php if ($posters === []): ?>
    <div class="empty">There are no posters to show.</div>
<?php else: ?>
    <?php foreach ($posters as $i => $p): ?>
        <?php
        $when = is_string($p['_when'] ?? null) === true ? (string) $p['_when'] : NoticeboardPosters::whenWords($p);
        // A picture or video says nothing about when or where unless the artwork
        // happens to, so it gets the same words in a bar underneath.
        $caption = implode('  ·  ', array_filter([(string) $p['title'], $when, (string) ($p['location'] ?? '')],
            static fn (string $s): bool => $s !== ''));
        $media = $withScreenToken($safe((string) ($p['mediaUrl'] ?? '')));
        // 🎬 A YouTube or Vimeo notice is shown as its picture and words, never played: nobody at the
        //    screen can press anything, and a player would need the video company's frame allowed here (D-271).
        $video    = ($p['mediaType'] ?? '') === 'video' ? NoticeboardVideo::parse((string) ($p['mediaUrl'] ?? '')) : null;
        $videoPic = $video !== null ? $withScreenToken($safe((string) ($p['thumbUrl'] ?? ''))) : '';
        $canva = preg_match('#^https://www\.canva\.com/#i', (string) ($p['canvaUrl'] ?? '')) === 1 ? (string) $p['canvaUrl'] : '';
        ?>
        <?php
            // 🔗 The notice's own public page as a QR picture (B1), only when this screen shows QR codes and the notice is public.
            $qrSrc = '';
            if ($screen['qr'] === true && isset($publicIds[(int) $p['posterID']]) === true) {
                $ownPage = PublicDoor::noticeAddressFor($mysqli, $siteId, (int) $p['posterID']);
                // 🔢 #1257 (B3, D-279): the QR carries `?via=qr`, so the door counts a scan apart from a page view (a number only).
                $qrSrc   = $ownPage === '' ? '' : Qr::dataUri($ownPage . '?via=qr');
            }
            $picAlt  = trim((string) ($p['altText'] ?? '')) !== '' ? (string) $p['altText'] : (string) $p['title'];
            $details = trim((string) ($p['details'] ?? ''));
        ?>
        <section class="slide<?php echo $i === 0 ? ' on' : ''; ?>" data-slide>
            <?php if ($p['mediaType'] === 'canva' && $canva !== ''): ?>
                <iframe src="<?php echo $esc($canva); ?>" title="<?php echo $esc((string) $p['title']); ?>" loading="lazy" allowfullscreen></iframe>
                <div class="caption"><?php echo $esc($caption); ?></div>
            <?php elseif ($video !== null && $videoPic !== ''): ?>
                <img src="<?php echo $esc($videoPic); ?>" alt="<?php echo $esc($picAlt); ?>">
                <div class="caption"><?php echo $esc($caption); ?></div>
            <?php elseif ($video !== null): ?>
                <h1><?php echo $esc((string) $p['title']); ?></h1>
                <?php if ($when !== ''): ?><div class="when"><?php echo $esc($when); ?></div><?php endif; ?>
            <?php elseif ($p['mediaType'] === 'video' && $media !== ''): ?>
                <?php /* Plays to its END when there are other slides to move on to (it then starts the next); a lone video repeats. */ ?>
                <video src="<?php echo $esc($media); ?>" muted playsinline<?php echo count($posters) === 1 ? ' loop autoplay' : ''; ?> data-slide-video></video>
                <div class="caption"><?php echo $esc($caption); ?></div>
            <?php elseif ($p['mediaType'] === 'image' && $media !== ''): ?>
                <img src="<?php echo $esc($media); ?>" alt="<?php echo $esc($picAlt); ?>">
                <div class="caption"><?php echo $esc($caption); ?></div>
            <?php else: ?>
                <?php if ((string) ($p['kicker'] ?? '') !== ''): ?><div class="kicker"><?php echo $esc((string) $p['kicker']); ?></div><?php endif; ?>
                <h1><?php echo $esc((string) $p['title']); ?></h1>
                <?php if ($when !== ''): ?><div class="when"><?php echo $esc($when); ?></div><?php endif; ?>
                <?php if ((string) ($p['location'] ?? '') !== ''): ?><div class="when"><?php echo $esc((string) $p['location']); ?></div><?php endif; ?>
                <?php if ($details !== ''): ?><div class="details"><?php echo $esc($details); ?></div><?php endif; ?>
            <?php endif; ?>
            <?php if ($qrSrc !== ''): ?><img class="qr" src="<?php echo $esc($qrSrc); ?>" alt="Scan to open this notice on your phone" width="150" height="150"><?php endif; ?>
        </section>
    <?php endforeach; ?>
<?php endif; ?>
<script nonce="<?php echo $esc($nonce); ?>">
(function () {
    // One poster at a time, for the number of seconds this screen was set to (6 to 30; twelve when none was chosen).
    // A video slide plays to its END before the next one (or after a safety limit if it never ends or fails to play).
    // Every thirty minutes the page
    // asks its own address first and reloads only on a 200 or a 404 that this
    // page itself gave (see the file header): anything else keeps the slides and asks again in a minute,
    // so one bad moment never leaves the screen stuck on an error page.
    var slides = document.querySelectorAll('[data-slide]');
    var seconds = <?php echo (int) $screen['seconds']; ?>;
    var at = 0;
    var timer = null;
    function arm(ms) {
        clearTimeout(timer);
        timer = setTimeout(next, ms);
    }
    function show(i) {
        slides[at].classList.remove('on');
        var old = slides[at].querySelector('[data-slide-video]');
        if (old) { old.pause(); }
        at = i;
        slides[at].classList.add('on');
        var v = slides[at].querySelector('[data-slide-video]');
        if (v) {
            v.currentTime = 0;
            v.onended = next;
            v.onerror = next;
            var started = v.play();
            if (started && started.catch) {
                started.catch(function () { arm(seconds * 1000); });
            }
            arm(10 * 60 * 1000);
        } else {
            arm(seconds * 1000);
        }
    }
    function next() {
        show((at + 1) % slides.length);
    }
    if (slides.length > 1) {
        show(0);
    }
    // The pointer hides after three still seconds; the screen is asked not to sleep (where the browser allows it).
    var idle = null;
    function wake() {
        document.body.classList.remove('idle');
        clearTimeout(idle);
        idle = setTimeout(function () { document.body.classList.add('idle'); }, 3000);
    }
    document.addEventListener('mousemove', wake);
    wake();
    function keepAwake() {
        if ('wakeLock' in navigator) {
            navigator.wakeLock.request('screen').catch(function () {});
        }
    }
    document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') { keepAwake(); } });
    keepAwake();
    function tryReload() {
        fetch(window.location.href, { cache: 'no-store', credentials: 'same-origin' }).then(function (r) {
            if (r.headers.get('X-Portal-Foyer') === '1' && (r.status === 200 || r.status === 404)) {
                window.location.reload();
            } else {
                setTimeout(tryReload, 60 * 1000);
            }
        }).catch(function () {
            setTimeout(tryReload, 60 * 1000);
        });
    }
    setTimeout(tryReload, 30 * 60 * 1000);
})();
</script>
</body>
</html>
