<?php
// Path: _apps/admin/calendar/liturgical.php
/**
 * -----------------------------------------------------------------------------
 * Admin — the Catholic liturgical calendar ✝️ (D-299)
 * -----------------------------------------------------------------------------
 * Where an administrator of a church-type organisation chooses one of the five
 * national calendars the service has, looks at the days, and switches it on.
 * Nothing is chosen for them; the page says what is not covered before the
 * button. Every decision is `LiturgicalCalendar`'s.
 *
 * OPENING THIS PAGE CONTACTS NOBODY: it reads the portal's own stored answers.
 *
 * @package   Portal\App\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.6.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/blob/main/docs/decisions/299-catholic-calendar-for-the-five-countries-the-service-has.md
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\ConnectionSwitch;
use Portal\Core\Countries;
use Portal\Core\EventVisibility;
use Portal\Core\FeedAdmin;
use Portal\Core\FeedResolver;
use Portal\Core\LiturgicalCalendar;
use Portal\Core\LiturgicalSource;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);

if (EventVisibility::isAdminOfSite($mysqli, $userId, $siteId) === false) {
    Router::renderError(403);
    return;
}

$esc      = static fn (mixed $s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$saveUrl  = Site::url('admin/calendar/liturgical/save');
$feedSave = Site::url('admin/calendar/feeds/save');
$feedsUrl = Site::url('admin/calendar/feeds');
$orgZone  = FeedResolver::organisationZone($siteId);
$isRoot   = App::isRootAdmin() === true;

$ready  = LiturgicalCalendar::columnsExist($mysqli);
$why    = LiturgicalCalendar::whyNotAllowed($mysqli, $siteId);
$status = $ready === true ? LiturgicalCalendar::status($mysqli, $siteId) : null;
$isOn   = $status !== null;

$typed   = is_array($_SESSION['litcal_form'] ?? null) === true ? $_SESSION['litcal_form'] : [];
$preview = is_array($_SESSION['litcal_preview'] ?? null) === true ? $_SESSION['litcal_preview'] : null;
unset($_SESSION['litcal_form'], $_SESSION['litcal_preview']);

$country = Countries::ofOrganisation($siteId);
if ($isOn === true && $typed === []) {
    $typed = [
        'nation'   => (string) $status['litcalNation'],
        'locale'   => (string) $status['litcalLocale'],
        'feasts'   => (string) $status['litcalDetail'] === 'feasts' ? '1' : '',
        'audience' => (string) $status['audienceLevel'] === 'public' ? 'public' : 'members',
        'website'  => (int) $status['websiteOptIn'] === 1 ? '1' : '',
    ];
}
// Made after the stored choice is in `$typed` (a short function keeps the copy it was made with).
$val = static fn (string $k, string $fallback = ''): string => is_string($typed[$k] ?? null) === true ? (string) $typed[$k] : $fallback;
// 📍 Suggested only when the organisation's country is one of the five; otherwise nothing is chosen.
$nationNow = $val('nation', isset(LiturgicalSource::NATIONS[$country]) === true ? (string) $country : '');

$pageTitle   = 'Catholic liturgical calendar';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Outside calendars' => $feedsUrl, $pageTitle => ''];
$csrf = $esc(Auth::csrfToken());
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width:880px;">
    <h1 class="h4 mb-2"><i class="fa-solid fa-cross me-2 text-primary" aria-hidden="true"></i>Catholic liturgical calendar</h1>
    <p class="text-muted small">
        Bring the main days of a national Catholic calendar into the organisation's calendar: Sundays by name,
        solemnities, feasts of the Lord, Holy Week, the Easter octave and holy days of obligation.
    </p>
    <ul class="small text-muted" data-litcal-before>
        <li>The days come from the Liturgical Calendar API, <strong>a service run by one volunteer project</strong>.
            We found <strong>no terms of use</strong> for it. You decide whether to use it. If it stops, the days already
            listed stay and no later years arrive.</li>
        <li>There is a calendar for <strong>Canada, Italy, the Netherlands, the United States and the Vatican only</strong>.
            There is none for the United Kingdom or Ireland.</li>
        <li>Names come in the calendar's own language: the Vatican in Latin, Italy in Italian, the Netherlands in Dutch,
            the United States in English, Canada in English or French. There is no Welsh.</li>
        <li><strong>Your diocese may keep some days differently. Check with it.</strong></li>
        <li>Only the request for the published calendar is sent: the country, the year and, for Canada, the language. Nothing about your organisation or any person.</li>
    </ul>

    <?php if ($ready === false): ?>
        <div class="alert alert-warning small" data-litcal-not-ready="1">
            The Catholic calendar needs the database upgrade first. Run it at Admin, Upgrade, then come back to this page.
        </div>
    <?php else: ?>

    <?php if ($why !== null && $isOn === false): ?>
        <div class="alert alert-warning small" data-litcal-refused="<?php echo $esc($why); ?>"><?php echo $esc(LiturgicalCalendar::refusalWords($why)); ?></div>
    <?php endif; ?>

    <?php if ($isOn === true): ?>
        <?php
        $lastTried = $status['lastFetchedAt'] === null ? '' : FeedAdmin::showMoment((string) $status['lastFetchedAt'], $orgZone);
        $failed    = (int) ($status['lastFetchOk'] ?? 0) !== 1;
        ?>
        <div class="card mb-3" id="litcal-status">
            <div class="card-body">
                <h2 class="h6">Switched on
                    <span class="badge <?php echo (int) $status['isActive'] === 1 ? 'bg-success' : 'bg-secondary'; ?> ms-1"><?php echo (int) $status['isActive'] === 1 ? 'On' : 'Paused'; ?></span>
                </h2>
                <dl class="row small mb-2">
                    <dt class="col-sm-4">Calendar</dt><dd class="col-sm-8"><?php echo $esc(LiturgicalSource::NATIONS[(string) $status['litcalNation']] ?? ''); ?><?php echo (string) $status['litcalLocale'] === 'fr_CA' ? ', in French' : ''; ?></dd>
                    <dt class="col-sm-4">What is listed</dt><dd class="col-sm-8"><?php echo (string) $status['litcalDetail'] === 'feasts' ? 'Main days, feasts and memorials' : 'Main days'; ?></dd>
                    <dt class="col-sm-4">Who can see them</dt><dd class="col-sm-8"><?php echo (string) $status['audienceLevel'] === 'public' ? 'Everyone' : 'Members only'; ?></dd>
                    <dt class="col-sm-4">Last check</dt>
                    <dd class="col-sm-8 <?php echo $failed === true && $lastTried !== '' ? 'text-danger' : ''; ?>"><?php echo $lastTried === '' ? 'Not checked yet' : $esc($lastTried . ': ' . (string) ($status['lastFetchMessage'] ?? '')); ?></dd>
                    <dt class="col-sm-4">Days listed</dt>
                    <dd class="col-sm-8">
                        <?php if ($status['years'] === []): ?>None yet.<?php else: foreach ($status['years'] as $y => $n): ?><span class="me-2"><?php echo (int) $y; ?>: <?php echo (int) $n; ?></span><?php endforeach; endif; ?>
                    </dd>
                    <?php foreach ($status['answered'] as $y => $at): ?>
                        <dt class="col-sm-4">Service last answered for <?php echo (int) $y; ?></dt>
                        <dd class="col-sm-8"><?php echo $esc(FeedAdmin::showMoment((string) $at, $orgZone)); ?></dd>
                    <?php endforeach; ?>
                </dl>
                <?php if ($status['pausedNote'] !== null): ?>
                    <div class="alert alert-warning small" data-litcal-paused="1"><?php echo $esc($status['pausedNote']); ?></div>
                <?php endif; ?>
                <div class="d-flex flex-wrap gap-1">
                    <?php if ($why === null): ?>
                    <form method="post" action="<?php echo $esc($saveUrl); ?>" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <input type="hidden" name="action" value="check-now">
                        <button type="submit" class="btn btn-sm btn-outline-secondary">Check now</button>
                    </form>
                    <?php endif; ?>
                    <?php foreach ([[(int) $status['isActive'] === 1 ? 'pause' : 'resume', (int) $status['isActive'] === 1 ? 'Pause (hide, keep)' : 'Resume', 'btn-outline-secondary', ''], ['remove', 'Switch off and delete', 'btn-outline-danger', 'Switch the Catholic calendar off and delete every day it brought in?']] as [$act, $label, $class, $confirm]): ?>
                    <form method="post" action="<?php echo $esc($feedSave); ?>" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <input type="hidden" name="feedID" value="<?php echo (int) $status['feedID']; ?>">
                        <input type="hidden" name="action" value="<?php echo $esc($act); ?>">
                        <input type="hidden" name="back" value="list">
                        <button type="submit" class="btn btn-sm <?php echo $class; ?>"<?php echo $confirm !== '' ? ' data-confirm="' . $esc($confirm) . '" data-confirm-destructive="true"' : ''; ?>><?php echo $esc($label); ?></button>
                    </form>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($preview !== null): ?>
        <div class="card mb-3" id="preview">
            <div class="card-body">
                <h2 class="h6">What that calendar holds</h2>
                <?php if ($preview['ok'] === true): ?>
                    <p class="small mb-1">Days per year:
                        <?php foreach ((array) $preview['years'] as $y => $n): ?><span class="me-2"><?php echo (int) $y; ?>: <?php echo (int) $n; ?></span><?php endforeach; ?>
                    </p>
                    <ul class="small mb-1">
                        <?php foreach ((array) $preview['sample'] as $line): ?><li><?php echo $esc($line); ?></li><?php endforeach; ?>
                    </ul>
                    <?php if ($preview['fetched'] !== null): ?>
                        <p class="small text-muted mb-0">Fetched <?php echo $esc(FeedAdmin::showMoment((string) $preview['fetched'], $orgZone)); ?>.</p>
                    <?php endif; ?>
                <?php else: ?>
                    <p class="small text-danger mb-0"><?php echo $esc($preview['message']); ?></p>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($why === null): ?>
    <form method="post" action="<?php echo $esc($saveUrl); ?>" class="card mb-3" id="litcal-form">
        <div class="card-body">
            <h2 class="h6"><?php echo $isOn === true ? 'Change it' : 'Set it up'; ?></h2>
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <?php // ⏎ Enter presses the first submit button: keep that "Show me the days". ?>
            <button type="submit" name="action" value="preview" class="visually-hidden" tabindex="-1" aria-hidden="true">Show me the days</button>
            <div class="mb-2">
                <label class="form-label small" for="lit-nation">National calendar</label>
                <select class="form-select form-select-sm" name="nation" id="lit-nation" required>
                    <option value="">Choose a calendar…</option>
                    <?php foreach (LiturgicalSource::NATIONS as $code => $name): ?>
                        <option value="<?php echo $esc($code); ?>"<?php echo $nationNow === $code ? ' selected' : ''; ?>><?php echo $esc($name); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="mb-2">
                <label class="form-label small" for="lit-locale">Language</label>
                <select class="form-select form-select-sm" name="locale" id="lit-locale">
                    <option value="">The calendar's own language</option>
                    <option value="fr_CA"<?php echo $val('locale') === 'fr_CA' ? ' selected' : ''; ?>>French (Canada only)</option>
                </select>
            </div>
            <div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" name="otherCountry" value="1" id="lit-other">
                <label class="form-check-label small" for="lit-other">I know this is another country's calendar and may differ from ours. (Needed only when it is not your organisation's country.)</label>
            </div>
            <div class="form-check mb-3">
                <input class="form-check-input" type="checkbox" name="feasts" value="1" id="lit-feasts"<?php echo $val('feasts') === '1' ? ' checked' : ''; ?>>
                <label class="form-check-label small" for="lit-feasts">Also list the other feasts and memorials</label>
            </div>
            <h3 class="h6">Who can see them</h3>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="audience" value="members" id="lit-aud-members"<?php echo $val('audience', 'members') !== 'public' ? ' checked' : ''; ?>>
                <label class="form-check-label small" for="lit-aud-members">Members only</label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="audience" value="public" id="lit-aud-public"<?php echo $val('audience') === 'public' ? ' checked' : ''; ?>>
                <label class="form-check-label small" for="lit-aud-public">Everyone</label>
            </div>
            <div class="form-check ms-4">
                <input class="form-check-input" type="checkbox" name="website" value="1" id="lit-website"<?php echo $val('website') === '1' ? ' checked' : ''; ?>>
                <label class="form-check-label small" for="lit-website">Also on the public website (only with Everyone; the website's own rule decides whether this does anything)</label>
            </div>
            <div class="d-flex flex-wrap gap-2 mt-3">
                <button type="submit" name="action" value="preview" class="btn btn-sm btn-outline-primary">Show me the days</button>
                <?php if ($isOn === true): ?>
                    <button type="submit" name="action" value="change" class="btn btn-sm btn-primary">Save the change</button>
                <?php else: ?>
                    <button type="submit" name="action" value="switch-on" class="btn btn-sm btn-primary">Switch on</button>
                <?php endif; ?>
            </div>
        </div>
    </form>
    <?php endif; ?>

    <?php if ($isRoot === true): ?>
        <?php $withheld = ConnectionSwitch::isWithheld($mysqli, LiturgicalCalendar::FAMILY, LiturgicalCalendar::SERVICE) === true; ?>
        <form method="post" action="<?php echo $esc($saveUrl); ?>" class="mb-3">
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <input type="hidden" name="action" value="<?php echo $withheld === true ? 'release' : 'withhold'; ?>">
            <button type="submit" class="btn btn-sm btn-outline-danger"><?php echo $withheld === true ? 'Stop withholding (every organisation may choose)' : 'Withhold from every organisation'; ?></button>
        </form>
    <?php endif; ?>
    <?php endif; ?>
    <a href="<?php echo $esc($feedsUrl); ?>" class="btn btn-outline-secondary btn-sm"><i class="fa-solid fa-arrow-left me-1" aria-hidden="true"></i>Outside calendars</a>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
