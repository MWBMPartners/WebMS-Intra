<?php
// Path: _apps/admin/calendar/holidays.php
/**
 * -----------------------------------------------------------------------------
 * Admin — public holidays 🎉 (D-288, D-290)
 * -----------------------------------------------------------------------------
 * Where an administrator brings the national public holidays into the
 * organisation's calendar from an official source, topped up every year.
 *
 * THE STEPS ON THE PAGE, in the order the owner chose:
 *   1. Place. The portal SUGGESTS a country (and for the UK a nation) and says
 *      why, but the form starts EMPTY: nothing is chosen for anybody, and a
 *      box must be ticked to confirm the place (D-288).
 *   2. Source. An official source first: the built-in one where the portal has
 *      one for the country (today the UK government's list), else an official
 *      calendar address or a data service the administrator describes. A
 *      general list (OpenHolidays, about 36 countries — never called
 *      "worldwide") only where the administrator says they know of no official
 *      source, and never for a country that has a built-in one.
 *   3. Who sees them: members only (the starting choice, as for the
 *      organisation's own events) or everyone.
 *   4. "Show me the dates" (fetches and reads, writes nothing), then "Switch on".
 * After that the page shows the source, place, the last check in words, the
 * years held, how far the source reaches, and Check now / Change / pause /
 * remove.
 *
 * NOTHING ON THIS PAGE MAKES AN OUTSIDE REQUEST WHEN IT IS OPENED. Only a press
 * of "Show me the dates", "Switch on", "Change" or "Check now" does, and the
 * handler (`holidays-save`) carries the form token and the admission check.
 *
 * WHAT HAS NOT BEEN TESTED. No installation has made a live call. The portal's
 * readers were written from the published descriptions of each list and tested
 * on hand-made examples; real UK and OpenHolidays answers saved on 25 December
 * 2026 (#1272) were read once. A list that does not look as expected is refused as a whole and nothing is changed, so the worst
 * outcome is "nothing arrived", said on this page.
 *
 * @package   Portal\App\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\Countries;
use Portal\Core\EventVisibility;
use Portal\Core\FeedAdmin;
use Portal\Core\FeedResolver;
use Portal\Core\HolidayCalendar;
use Portal\Core\HolidayPlace;
use Portal\Core\HolidaySources;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\UkGovServices;

Auth::ensureSession();
Auth::requireLogin();

$siteId = Site::id();
$userId = (int) ($_SESSION['user_id'] ?? 0);

if (EventVisibility::isAdminOfSite($mysqli, $userId, $siteId) === false) {
    Router::renderError(403);
    return;
}

$esc      = static fn (mixed $s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
$saveUrl  = Site::url('admin/calendar/holidays/save');
$feedSave = Site::url('admin/calendar/feeds/save');
$feedsUrl = Site::url('admin/calendar/feeds');
$orgZone  = FeedResolver::organisationZone($siteId);

$ready   = HolidayCalendar::columnsExist($mysqli);
$status  = ($ready === true) ? HolidayCalendar::status($mysqli, $siteId) : null;
// 📍 Read only from this organisation's own rows; no outside request is made.
$suggest = ($ready === true) ? HolidayPlace::suggest($mysqli, $siteId) : ['country' => '', 'region' => null, 'why' => ''];

// What was typed last time (a refused or previewed press), once.
$typed   = is_array($_SESSION['holiday_form'] ?? null) === true ? $_SESSION['holiday_form'] : [];
$preview = is_array($_SESSION['holiday_preview'] ?? null) === true ? $_SESSION['holiday_preview'] : null;
$nationAnswer = is_array($_SESSION['holiday_nation'] ?? null) === true ? $_SESSION['holiday_nation'] : null;
unset($_SESSION['holiday_form'], $_SESSION['holiday_preview'], $_SESSION['holiday_nation']);

// ✏️ When public holidays are already on, the form starts from the saved choice
//    (it is a CONFIRMED choice, unlike the suggestion). The confirm box is still unticked.
$isOn = ($status !== null);
if ($isOn === true && $typed === []) {
    $kindOf = ['uk-official' => 'official', 'official-address' => 'address', 'data-service' => 'data', 'general-list' => 'general'];
    $typed  = [
        'country'  => (string) $status['holidayCountry'],
        'kind'     => $kindOf[(string) $status['holidaySource']] ?? '',
        'region'   => ((string) $status['holidaySource'] === 'uk-official') ? (string) ($status['holidayRegion'] ?? '') : '',
        'regionGeneral' => ((string) $status['holidaySource'] === 'general-list') ? (string) ($status['holidayRegion'] ?? '') : '',
        'audience' => (string) $status['audienceLevel'] === 'public' ? 'public' : 'members',
        'website'  => ((int) $status['websiteOptIn'] === 1) ? '1' : '',
    ];
}
// ✏️ Made only NOW, after the saved choice has been put in `$typed`: a short function keeps the copy it
//    was made with, so building it earlier meant the form never showed what is stored (a saved "everyone"
//    drew as "Members only", and a plain Save could quietly change who sees the dates).
$val = static fn (string $k, string $fallback = ''): string => is_string($typed[$k] ?? null) === true ? (string) $typed[$k] : $fallback;
$audienceNow = $val('audience', 'members');

// 🇬🇧 "Suggest my nation" (D-291/D-292). Shown only while the UK government's list is the chosen
//    source, or no source is chosen yet; hidden once another kind of source is chosen. Reading the
//    reason it cannot be used asks only this organisation's switches and today's count: no outside request.
$showNation    = in_array($val('kind'), ['', 'official'], true);
$nationRefusal = ($showNation === true) ? UkGovServices::nationSuggestionRefusal($mysqli, $siteId) : null;

$sourceWords = [
    'uk-official'      => 'The UK government\'s bank holidays list',
    'official-address' => 'An official calendar address',
    'data-service'     => 'A data service described by an administrator',
    'general-list'     => 'A general list (OpenHolidays)',
];

$pageTitle   = 'Public holidays';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Outside calendars' => $feedsUrl, 'Public holidays' => ''];
$csrf = $esc(Auth::csrfToken());
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>
<div class="container py-3" style="max-width:880px;">
    <h1 class="h4 mb-2"><i class="fa-solid fa-champagne-glasses me-2 text-primary" aria-hidden="true"></i>Public holidays</h1>
    <p class="text-muted small">
        Bring the national public holidays into the calendar from an official source. The portal checks the source
        once a day, so new years are added and a changed or withdrawn date is corrected. Days an organisation sets
        for itself (a city's own holiday, a closure) are not in these lists: add those yourself.
    </p>

    <?php if ($ready === false): ?>
        <div class="alert alert-warning small" data-holidays-not-ready="1">
            Public holidays need the database upgrade first. Run it at Admin, Upgrade, then come back to this page.
        </div>
    <?php else: ?>

    <?php if ($isOn === true): ?>
        <?php
        $years    = (array) $status['years'];
        $reaches  = ($years === []) ? 0 : (int) max(array_keys($years));
        $placeText = Countries::name((string) $status['holidayCountry'])
            . (($status['holidayRegion'] ?? '') !== '' ? ' — ' . HolidayCalendar::regionWords((string) $status['holidayCountry'], (string) $status['holidayRegion']) : '');
        $failed   = ((int) ($status['lastFetchOk'] ?? 0) !== 1);
        $lastTried = ($status['lastFetchedAt'] === null) ? '' : FeedAdmin::showMoment((string) $status['lastFetchedAt'], $orgZone);
        ?>
        <div class="card mb-3" id="holidays-status">
            <div class="card-body">
                <h2 class="h6">Switched on
                    <span class="badge <?php echo (int) $status['isActive'] === 1 ? 'bg-success' : 'bg-secondary'; ?> ms-1"><?php echo (int) $status['isActive'] === 1 ? 'On' : 'Paused'; ?></span>
                </h2>
                <dl class="row small mb-2">
                    <dt class="col-sm-4">Source</dt><dd class="col-sm-8"><?php echo $esc($sourceWords[(string) $status['holidaySource']] ?? ''); ?></dd>
                    <dt class="col-sm-4">Place</dt><dd class="col-sm-8"><?php echo $esc($placeText); ?></dd>
                    <dt class="col-sm-4">Who can see them</dt><dd class="col-sm-8"><?php echo (string) $status['audienceLevel'] === 'public' ? 'Everyone' : 'Members only'; ?></dd>
                    <dt class="col-sm-4">Last check</dt>
                    <dd class="col-sm-8 <?php echo $failed === true && $lastTried !== '' ? 'text-danger' : ''; ?>">
                        <?php echo $lastTried === '' ? 'Not checked yet' : $esc($lastTried . ': ' . (string) ($status['lastFetchMessage'] ?? '')); ?>
                    </dd>
                    <dt class="col-sm-4">Dates held</dt>
                    <dd class="col-sm-8">
                        <?php if ($years === []): ?>None yet.<?php else: foreach ($years as $y => $n): ?><span class="me-2"><?php echo (int) $y; ?>: <?php echo (int) $n; ?></span><?php endforeach; endif; ?>
                    </dd>
                    <?php if ($reaches > 0): ?>
                        <dt class="col-sm-4">The list reaches</dt>
                        <dd class="col-sm-8">
                            <?php echo $reaches; ?>. A list published only a year or two ahead cannot have later years
                            until its publisher adds them; the daily check picks them up when it does.
                        </dd>
                    <?php endif; ?>
                </dl>
                <?php if (($status['ukServiceNote'] ?? null) !== null): ?>
                    <div class="alert alert-warning small" data-uk-service-off="1">
                        <?php echo $esc((string) $status['ukServiceNote']); ?>
                    </div>
                <?php endif; ?>
                <?php if ($status['officialNowAvailable'] === true): ?>
                    <div class="alert alert-warning small" data-official-now="1">
                        An official list is now available for this country. The general list is no longer asked; what is
                        held was kept. Choose the official source below and confirm it.
                    </div>
                <?php endif; ?>
                <div class="d-flex flex-wrap gap-1">
                    <form method="post" action="<?php echo $esc($saveUrl); ?>" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <input type="hidden" name="action" value="check-now">
                        <button type="submit" class="btn btn-sm btn-outline-secondary">Check now</button>
                    </form>
                    <form method="post" action="<?php echo $esc($feedSave); ?>" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <input type="hidden" name="feedID" value="<?php echo (int) $status['feedID']; ?>">
                        <input type="hidden" name="action" value="<?php echo (int) $status['isActive'] === 1 ? 'pause' : 'resume'; ?>">
                        <input type="hidden" name="back" value="list">
                        <button type="submit" class="btn btn-sm btn-outline-secondary"><?php echo (int) $status['isActive'] === 1 ? 'Pause (hide, keep)' : 'Resume'; ?></button>
                    </form>
                    <form method="post" action="<?php echo $esc($feedSave); ?>" class="d-inline">
                        <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
                        <input type="hidden" name="feedID" value="<?php echo (int) $status['feedID']; ?>">
                        <input type="hidden" name="action" value="remove">
                        <input type="hidden" name="back" value="list">
                        <button type="submit" class="btn btn-sm btn-outline-danger"
                                data-confirm="Switch public holidays off and delete every holiday date it brought in?"
                                data-confirm-destructive="true">Switch off and delete</button>
                    </form>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($preview !== null): ?>
        <div class="card mb-3" id="preview">
            <div class="card-body">
                <h2 class="h6">What that list holds</h2>
                <?php if ($preview['ok'] === true): ?>
                    <p class="small mb-1">Dates per year:
                        <?php foreach ((array) $preview['years'] as $y => $n): ?><span class="me-2"><?php echo (int) $y; ?>: <?php echo (int) $n; ?></span><?php endforeach; ?>
                    </p>
                    <?php if (($preview['sample'] ?? []) !== []): ?>
                        <ul class="small mb-1">
                            <?php foreach ((array) $preview['sample'] as $line): ?><li><?php echo $esc($line); ?></li><?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                    <?php
                    // 📜 The credit people will see, beside the dates it covers.
                    $previewCredit = \Portal\Core\HolidaySources::creditFor(
                        ['official' => 'uk-official', 'general' => 'general-list'][(string) ($typed['kind'] ?? '')] ?? ''
                    );
                    if ($previewCredit !== null): ?>
                        <p class="small mb-1">If you switch these on, people who see them are shown: <?php echo $esc($previewCredit); ?></p>
                    <?php endif; ?>
                    <p class="small text-muted mb-0">Nothing has been saved. Press <em>Switch on</em> (or <em>Save the change</em>) below to use it.</p>
                <?php else: ?>
                    <p class="small text-danger mb-0"><?php echo $esc($preview['message']); ?></p>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <form method="post" action="<?php echo $esc($saveUrl); ?>" class="card mb-3" id="holidays-form">
        <div class="card-body">
            <h2 class="h6"><?php echo $isOn === true ? 'Change the place, source or who sees them' : 'Set up public holidays'; ?></h2>
            <input type="hidden" name="csrf_token" value="<?php echo $csrf; ?>">
            <?php // ⏎ The FIRST submit button in a form is the one Enter presses. "Suggest my nation" comes
                  //    before "Show me the dates", so this hidden twin keeps Enter doing what it always did (F5). ?>
            <button type="submit" name="action" value="preview" class="visually-hidden" tabindex="-1" aria-hidden="true" data-enter-default="1">Show me the dates</button>

            <h3 class="h6 mt-3">1. The place</h3>
            <p class="small" data-suggestion="1">
                <?php if ($suggest['country'] === ''): ?>
                    We cannot suggest a place: <?php echo $esc($suggest['why']); ?>.
                <?php else: ?>
                    We think: <strong><?php echo $esc(Countries::name($suggest['country'])); ?><?php echo $suggest['region'] !== null ? ' — ' . $esc(HolidayCalendar::regionWords($suggest['country'], $suggest['region'])) : ''; ?></strong>,
                    because <?php echo $esc($suggest['why']); ?>. This is only a suggestion: choose and confirm below.
                <?php endif; ?>
            </p>
            <div class="mb-2">
                <label class="form-label small" for="hol-country">Country</label>
                <select class="form-select form-select-sm" name="country" id="hol-country" required>
                    <option value="">Choose a country…</option>
                    <?php foreach (Countries::choices() as $code => $name): ?>
                        <option value="<?php echo $esc($code); ?>"<?php echo $val('country') === $code ? ' selected' : ''; ?>><?php echo $esc($name); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-check mb-2">
                <input class="form-check-input" type="checkbox" name="confirmPlace" value="1" id="hol-confirm">
                <label class="form-check-label small" for="hol-confirm">I confirm this is the right place for this organisation.</label>
            </div>

            <h3 class="h6 mt-3">2. Where the holidays come from</h3>
            <p class="small text-muted" data-holiday-whole-years>Whichever source you choose, it should list <strong>whole years</strong>. When a check finds a year with only some of its holidays listed, the ones it no longer lists are removed from that year, including dates that have already gone by. A year the source does not list at all is left exactly as it is, unless you have just changed the place: then the old place's dates from this year onwards are cleared and replaced by the new list. A list that holds only the dates still to come would therefore remove this year's past holidays.</p>
            <p class="small text-muted">An official source is always used first. For a country the portal has a built-in official list for (today the United Kingdom), that is the first choice.</p>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="kind" value="official" id="hol-kind-official"<?php echo $val('kind') === 'official' ? ' checked' : ''; ?>>
                <label class="form-check-label small" for="hol-kind-official">The built-in official list (the UK government's bank holidays)</label>
            </div>
            <div class="ms-4 mb-2">
                <label class="form-label small" for="hol-region">Which nation's list</label>
                <select class="form-select form-select-sm" name="region" id="hol-region">
                    <option value="">Choose…</option>
                    <?php foreach ((array) (HolidaySources::BUILT_IN['GB']['regions'] ?? []) as $key => $label): ?>
                        <option value="<?php echo $esc($key); ?>"<?php echo $val('region') === $key ? ' selected' : ''; ?>><?php echo $esc($label); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php if ($showNation === true): ?>
            <div class="ms-4 mb-2" id="nation-suggest" data-nation-suggest="1">
                <?php if ($nationAnswer !== null): ?>
                    <div class="alert alert-<?php echo ($nationAnswer['ok'] ?? false) === true ? 'info' : 'warning'; ?> small py-2 mb-2" data-nation-answer="<?php echo ($nationAnswer['ok'] ?? false) === true ? 'found' : 'none'; ?>">
                        <?php if (($nationAnswer['ok'] ?? false) === true): ?>
                            Suggestion: <strong><?php echo $esc($nationAnswer['nation']); ?></strong>.
                            <?php if (($nationAnswer['fromLetters'] ?? false) === true): ?>This is only a suggestion, from the BT letters of the postcode; nobody was asked:
                            <?php else: ?>This is only a suggestion from Ordnance Survey:
                            <?php endif; ?>nothing has been chosen or saved. Choose the nation in the box above yourself, then confirm it.
                        <?php else: ?>
                            <?php echo $esc($nationAnswer['sentence']); ?> Nothing has been chosen or saved.
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
                <?php if ($nationRefusal !== null): ?>
                    <p class="small text-muted mb-0" data-nation-unavailable="1">Suggest my nation is not available: <?php echo $esc($nationRefusal); ?></p>
                <?php else: ?>
                    <label class="form-label small" for="hol-nation-postcode">Not sure which nation? Type the organisation's postcode and we will ask Ordnance Survey</label>
                    <div class="input-group input-group-sm" style="max-width:24rem;">
                        <input class="form-control" type="text" name="nationPostcode" id="hol-nation-postcode" maxlength="10" value="" autocomplete="off" placeholder="for example SW1A 2AA">
                        <button type="submit" name="action" value="suggest-nation" formnovalidate class="btn btn-outline-secondary">Suggest my nation</button>
                    </div>
                    <div class="small text-muted mt-1">
                        Only the postcode is sent, to Ordnance Survey, and only when you press this button; it is not kept anywhere.
                        If the organisation is run from somebody's home, that is the postcode of that home. The answer is a suggestion:
                        you still choose and confirm the nation. A small charge from Ordnance Survey can apply to some requests.
                        What you have typed above is kept, except the tick that confirms the place.
                    </div>
                <?php endif; ?>
            </div>
            <?php endif; ?>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="kind" value="address" id="hol-kind-address"<?php echo $val('kind') === 'address' ? ' checked' : ''; ?>>
                <label class="form-check-label small" for="hol-kind-address">An official calendar address (a .ics file)</label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="kind" value="data" id="hol-kind-data"<?php echo $val('kind') === 'data' ? ' checked' : ''; ?>>
                <label class="form-check-label small" for="hol-kind-data">An official data service that I describe</label>
            </div>
            <div class="ms-4 mb-2">
                <label class="form-label small" for="hol-url">Web address (starts with https://) for either of those</label>
                <input class="form-control form-control-sm" type="url" name="url" id="hol-url" maxlength="2000" value="<?php echo $esc($val('url')); ?>" autocomplete="off">
                <div class="row g-2 mt-1">
                    <div class="col-sm-6"><label class="form-label small" for="hol-listpath">Where the list of holidays is in its answer (empty if the answer is the list)</label>
                        <input class="form-control form-control-sm" type="text" name="listPath" id="hol-listpath" maxlength="120" value="<?php echo $esc($val('listPath')); ?>" placeholder="for example events"></div>
                    <div class="col-sm-6"><label class="form-label small" for="hol-datepath">Where the date is, in each holiday</label>
                        <input class="form-control form-control-sm" type="text" name="datePath" id="hol-datepath" maxlength="120" value="<?php echo $esc($val('datePath')); ?>" placeholder="for example date"></div>
                    <div class="col-sm-6"><label class="form-label small" for="hol-titlepath">Where the name is</label>
                        <input class="form-control form-control-sm" type="text" name="titlePath" id="hol-titlepath" maxlength="120" value="<?php echo $esc($val('titlePath')); ?>" placeholder="for example title"></div>
                    <div class="col-sm-6"><label class="form-label small" for="hol-notespath">Where a note is (optional)</label>
                        <input class="form-control form-control-sm" type="text" name="notesPath" id="hol-notespath" maxlength="120" value="<?php echo $esc($val('notesPath')); ?>"></div>
                </div>
                <div class="small text-muted mt-1">Dates must be written like 2027-12-25. Names are plain words separated by dots, for example <code>data.items</code>.</div>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="kind" value="general" id="hol-kind-general"<?php echo $val('kind') === 'general' ? ' checked' : ''; ?>>
                <label class="form-check-label small" for="hol-kind-general">A general list (OpenHolidays), only where no official source is known</label>
            </div>
            <div class="ms-4 mb-2">
                <div class="small text-muted">It covers about 36 countries, not every country, and is never used for a country that has a built-in official list. Its data is under the Open Database License, so people who see these holidays are shown this line: <?php echo $esc(\Portal\Core\HolidaySources::GENERAL_CREDIT); ?></div>
                <div class="form-check mt-1">
                    <input class="form-check-input" type="checkbox" name="noOfficial" value="1" id="hol-noofficial"<?php echo $val('noOfficial') === '1' ? ' checked' : ''; ?>>
                    <label class="form-check-label small" for="hol-noofficial">I know of no official calendar address or data service for this place.</label>
                </div>
                <label class="form-label small mt-1" for="hol-regioncode">Region code, if the list names one (optional, for example DE-BY)</label>
                <input class="form-control form-control-sm" type="text" name="regionGeneral" id="hol-regioncode" maxlength="40" value="<?php echo $esc($val('regionGeneral')); ?>" autocomplete="off">
            </div>

            <h3 class="h6 mt-3">3. Who can see them</h3>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="audience" value="members" id="hol-aud-members"<?php echo $audienceNow !== 'public' ? ' checked' : ''; ?>>
                <label class="form-check-label small" for="hol-aud-members">Members only (the same as the organisation's own events start out)</label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="radio" name="audience" value="public" id="hol-aud-public"<?php echo $audienceNow === 'public' ? ' checked' : ''; ?>>
                <label class="form-check-label small" for="hol-aud-public">Everyone</label>
            </div>
            <div class="form-check ms-4">
                <input class="form-check-input" type="checkbox" name="website" value="1" id="hol-website"<?php echo $val('website') === '1' ? ' checked' : ''; ?>>
                <label class="form-check-label small" for="hol-website">Also on the public website (only with Everyone; the website's own rule decides whether this does anything)</label>
            </div>

            <div class="d-flex flex-wrap gap-2 mt-3">
                <button type="submit" name="action" value="preview" class="btn btn-sm btn-outline-primary">Show me the dates</button>
                <?php if ($isOn === true): ?>
                    <button type="submit" name="action" value="change" class="btn btn-sm btn-primary">Save the change</button>
                <?php else: ?>
                    <button type="submit" name="action" value="switch-on" class="btn btn-sm btn-primary">Switch on</button>
                <?php endif; ?>
            </div>
            <p class="small text-muted mt-2 mb-0">
                Pressing a button here asks the chosen source for its list. Nothing about any person is sent: see the
                privacy page for exactly what is. (The Suggest my nation button sends only the postcode you type, to Ordnance Survey.)
            </p>
        </div>
    </form>
    <?php endif; ?>
</div>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
