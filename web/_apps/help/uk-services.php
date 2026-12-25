<?php
// Path: apps/help/uk-services.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- UK Government Services
 * -----------------------------------------------------------------------------
 * Administrator guide to Admin, Integrations, UK government services (D-291,
 * D-292): the three families (GOV.UK, Ordnance Survey, the Scottish Government),
 * what is switched off until somebody chooses, the paid Ordnance Survey Places
 * look-up, how an installation withholds a service, the GOV.UK page in
 * Documents, what is sent to whom, and what has not been tried against the real
 * services. Every sentence describes what the pages do: when they change,
 * change the matching sentence here in the same commit. Nothing on this page is
 * a count of anything. Shown to administrators only (see the gate below).
 * -----------------------------------------------------------------------------
 * @package    Portal\Help
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2026-present MWBM Partners Ltd (t/a MWservices)
 * @license    All Rights Reserved
 * @version    1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$pageTitle   = 'Help - UK Government Services';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Help' => Site::url('help'), 'UK Government Services' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 🪞 A guide to an administrator screen: a member who opens the address is pointed at
//    the everyday guide instead. (The screens themselves refuse non-administrators too.)
if (App::isAdmin() === false): ?>
    <div class="alert alert-info">
        This guide is for portal administrators. The <a href="<?php echo htmlspecialchars(Site::url('help/getting-started'), ENT_QUOTES, 'UTF-8'); ?>">Getting Started guide</a> is the right page for you.
    </div>
<?php
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
    return;
endif;

$link = static fn (string $path): string => htmlspecialchars(Site::url($path), ENT_QUOTES, 'UTF-8');
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-landmark me-2"></i>UK Government Services</h1>
        <p class="text-secondary mb-0">Bank holidays, GOV.UK pages and Ordnance Survey postcode look-ups: what each one does, what it costs and what it sends.</p>
    </div>
    <a href="<?php echo $link('help'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <a href="#overview" class="badge text-bg-secondary text-decoration-none">What this is</a>
            <a href="#switching-on" class="badge text-bg-secondary text-decoration-none">Switching a service on</a>
            <a href="#families" class="badge text-bg-secondary text-decoration-none">The three families</a>
            <a href="#os-key" class="badge text-bg-secondary text-decoration-none">The Ordnance Survey key and the paid look-up</a>
            <a href="#withholding" class="badge text-bg-secondary text-decoration-none">Withholding a service</a>
            <a href="#documents" class="badge text-bg-secondary text-decoration-none">A GOV.UK page in Documents</a>
            <a href="#sent" class="badge text-bg-secondary text-decoration-none">What is sent, and to whom</a>
            <a href="#not-tested" class="badge text-bg-secondary text-decoration-none">What has not been tested</a>
        </div>
    </div>
</div>

<div class="portal-card p-4 mb-4" id="overview">
    <h2 class="h4 mb-3"><i class="fa-solid fa-circle-info me-2 text-primary"></i>What this is</h2>
    <p>
        <a href="<?php echo $link('admin/integrations/uk-services'); ?>">Admin, Integrations, UK government services</a> lists the
        UK government services the portal knows how to ask, in three groups: <strong>GOV.UK</strong>, <strong>Ordnance Survey</strong>
        (the national mapping agency) and the <strong>Scottish Government</strong>. Each service has a card saying what it does here,
        what it costs, what it sends and what its limits are.
    </p>
    <p class="mb-0">
        The portal is not part of the government, and nothing here is needed for the portal to work. <strong>Opening the page, or
        reading this guide, contacts nobody.</strong> Only a service you have switched on, and only when it is used, ever asks
        anything of the outside world.
    </p>
</div>

<div class="portal-card p-4 mb-4" id="switching-on">
    <h2 class="h4 mb-3"><i class="fa-solid fa-toggle-on me-2 text-primary"></i>Switching a service on</h2>
    <ul>
        <li><strong>Everything is off by default.</strong> A new installation, and every organisation on it, starts with every service off.</li>
        <li>An administrator of an organisation switches a service on for <strong>that organisation only</strong>. There is no
            way to switch one on for everybody at once, and a setting made for the whole installation does not count as a switch.</li>
        <li>Each card says in words where the service stands: <em>Off</em>, <em>On</em>, <em>On, but there is no key</em>,
            <em>Withheld by whoever runs this installation</em>, or <em>Not available</em> with the reason.</li>
        <li>Turning on public holidays for the UK also switches the bank holidays service on, and says so. Switching that service
            off again pauses the checking of the UK list; the dates already copied stay, and both pages say why.</li>
        <li><strong>Try it</strong> on a card sends one test request and shows a sentence. It says first exactly what it will send:
            a fixed public example postcode, never your organisation's. The result is not kept. It works only while that service is switched on for your organisation and not withheld, so nothing is sent to an outside company before you have chosen it.</li>
        <li>The page is for administrators. The parts that belong to whoever runs the installation (withholding, sharing a key)
            need a global administrator.</li>
    </ul>
</div>

<div class="portal-card p-4 mb-4" id="families">
    <h2 class="h4 mb-3"><i class="fa-solid fa-sitemap me-2 text-primary"></i>The three families</h2>

    <h3 class="h5">GOV.UK</h3>
    <ul>
        <li><strong>Bank holidays.</strong> The government's published list of bank holidays for England and Wales, Scotland and
            Northern Ireland. The public holidays feature uses it as its UK source. Free, no key. It sends only the request for the
            published file; the portal asks about once a day.</li>
        <li><strong>GOV.UK search.</strong> Finds a public GOV.UK page by the words you type, for the "Add a GOV.UK page" screen
            in Documents. Free, no key. <strong>The search words leave the portal, so do not type anybody's name</strong>; the box says so.</li>
        <li><strong>GOV.UK pages.</strong> Reads a public page's title, when GOV.UK last changed it and whether it has been withdrawn.
            Free, no key. It sends only the path of a public page.</li>
    </ul>

    <h3 class="h5">Ordnance Survey</h3>
    <ul>
        <li><strong>Ordnance Survey Names.</strong> Says which nation a postcode is in. It needs a key, which Ordnance Survey says is
            free. It covers Great Britain only, so a Northern Ireland (BT) postcode is never sent to it: the portal knows that one from its first letters and asks nobody.</li>
        <li><strong>Ordnance Survey Places.</strong> The same question, asked of Ordnance Survey's address service, which <strong>costs money for every
            request</strong> (see below). It is asked only if the free one found nothing, or if the free one is not switched on. If the free one fails, that failure is reported and the paid one is not asked in its place.</li>
        <li>Both are used by the <em>Suggest my nation</em> button on the public holidays page (Admin, Calendar, Public holidays), shown beside
            the UK government's list. An administrator types the organisation's postcode and presses the button; the portal asks the free service
            first and the paid one only if the free one found nothing or is not switched on, then shows England, Scotland, Wales or Northern Ireland as a
            <strong>suggestion only</strong>. Nothing is chosen or saved for you: you still pick the nation yourself and confirm it. The button says why
            it cannot be used when the services are off, withheld, have no key, or today's limit is used up. The postcode is not kept anywhere,
            and the record of the press says only that a suggestion was asked for.</li>
        <li><strong>What they are sent:</strong> the organisation's postcode and the key, nothing else. <strong>If your organisation is run from
            somebody's home, that is the postcode of that home.</strong> Never a member's address, a house number or a name: anything that is
            not a full UK postcode is refused before any request is made.</li>
    </ul>

    <h3 class="h5">Scottish Government</h3>
    <p class="mb-0">Nothing in this group is built. The card says its data service is being replaced and that building on it now would be work to throw away.</p>

    <h3 class="h5 mt-3">Listed but not built</h3>
    <p class="mb-0">The page also lists other services in these families with the plain reason none is offered: some are only for public bodies
        (GOV.UK Notify and GOV.UK Pay, which a charity or church may not use), some would put a key where every visitor could see it, and some
        are for map-making and have no use in this portal. A service that is not built has no switch.</p>
</div>

<div class="portal-card p-4 mb-4" id="os-key">
    <h2 class="h4 mb-3"><i class="fa-solid fa-key me-2 text-primary"></i>The Ordnance Survey key and the paid look-up</h2>
    <ul>
        <li><strong>One key serves both Ordnance Survey services.</strong> You make an account and a project at Ordnance Survey's data hub and add the
            services to the project; a key works only for services added to its project, so "key refused" can mean the service is not yet added.</li>
        <li>The key is entered on <a href="<?php echo $link('admin/integrations/geocoding'); ?>">Admin, Integrations, Geocoding</a>, not on the UK government
            services page, which only says whose key would be used. It is kept sealed and is <strong>never shown again</strong>. Leaving the box empty keeps the stored key.
            <em>Remove this organisation's key</em> deletes the organisation's own, after which the installation's key (if there is one) is used again for the free service.</li>
        <li>The free Names service uses the organisation's own key, else the installation's. An organisation with no key of its own is told that the
            installation's key will be used, and never shown any part of it.</li>
        <li><strong>The paid Places look-up uses only the organisation's own key</strong>, because using the installation's would spend somebody
            else's money. Whoever runs the installation can choose to let organisations use the installation's key for it; that is off until they do.</li>
        <li>If an organisation's own key is damaged and cannot be opened, the page says so. It is <strong>never quietly replaced by the installation's key</strong>.</li>
        <li><strong>Cost and limit.</strong> At the time this was written Ordnance Survey charged about 3p for each Places request plus VAT, and its free
            allowance did not cover it. Check Ordnance Survey's own pricing page; the card names the price and its date. The portal therefore asks Places
            only when somebody presses a button, never in the background, and at most <strong>20 times a day for each organisation</strong>. A request that fails
            still counts, because Ordnance Survey may still charge for it. The count is exact even if two people press in the same moment.</li>
    </ul>
</div>

<div class="portal-card p-4 mb-4" id="withholding">
    <h2 class="h4 mb-3"><i class="fa-solid fa-ban me-2 text-primary"></i>Withholding a service</h2>
    <p>
        Whoever runs the installation (a global administrator) can <strong>withhold</strong> any service from every organisation on it. This is for a
        hosting company or a diocese that wants none of its organisations to contact an outside service at all.
    </p>
    <ul class="mb-0">
        <li>Withheld beats switched on: the stricter choice always wins. An organisation's administrator sees "Withheld by whoever runs this installation"
            and cannot change it, and the test button is refused too.</li>
        <li>The features that use the service stop asking it, and say why.</li>
        <li>An organisation's administrator cannot withhold anything for others, and the general Settings page refuses every setting of this kind, so
            these rules cannot be walked round.</li>
        <li>Withholding does not delete anything already copied: bank holidays already in the calendar and GOV.UK pages already added to Documents stay.</li>
    </ul>
</div>

<div class="portal-card p-4 mb-4" id="documents">
    <h2 class="h4 mb-3"><i class="fa-solid fa-file-lines me-2 text-primary"></i>A GOV.UK page in Documents</h2>
    <p>
        With <strong>GOV.UK search</strong> and <strong>GOV.UK pages</strong> both switched on, an administrator sees <strong>Add a GOV.UK page</strong>
        on the <a href="<?php echo $link('documents'); ?>">Documents</a> page. Search, choose a result and save it as an ordinary link document.
    </p>
    <ul class="mb-0">
        <li>The title, description and date come from GOV.UK's own answer, never from what is typed in the form. A page GOV.UK has withdrawn or moved is refused at that point.</li>
        <li>The link keeps <strong>when GOV.UK says the page last changed</strong> and <strong>when the portal last asked</strong>. Members see the title, "GOV.UK" and the date, and
            their own browser goes straight to GOV.UK when they click, so GOV.UK sees that visit as it would any visit.</li>
        <li><strong>Check for changes</strong>, beside the document, asks GOV.UK again. It may say the page has changed, moved, been withdrawn or is no longer there.
            A page GOV.UK has not put in its content service also reads "no longer there". A check that fails to reach GOV.UK keeps the old facts. Each organisation may make at most <strong>200 of these checks a day</strong> (a check that fails still counts); after that the button says so and asks nothing until the count has room again.</li>
        <li><strong>Nothing is checked by itself.</strong> Only a press of that button asks.</li>
    </ul>
</div>

<div class="portal-card p-4 mb-4" id="sent">
    <h2 class="h4 mb-3"><i class="fa-solid fa-paper-plane me-2 text-primary"></i>What is sent, and to whom</h2>
    <p>All of these are asked by the portal's server, not by anybody's browser, except a member opening a GOV.UK link, which is their own visit.</p>
    <ul>
        <li><strong>Nothing about any member is ever sent</strong> by these services: no name, e-mail address, telephone number or home address.</li>
        <li><strong>GOV.UK (www.gov.uk):</strong> the request for the bank holidays file; the words an administrator typed into the search box; the path of a public page.</li>
        <li><strong>Ordnance Survey (api.os.uk):</strong> the organisation's postcode and the key, when an administrator presses a button.</li>
        <li>Every request also carries this server's internet address and the product's name, as any request does.</li>
        <li><strong>Not kept anywhere:</strong> the key (only sealed in settings), the postcode asked about, the search words, and the full answers. The activity log records
            the service's name, on or off, and one outcome word such as "ok" or "key refused".</li>
        <li>Your portal's Privacy page names both outside parties for members to read. Your hosting must allow the server to reach <code>www.gov.uk</code> and
            <code>api.os.uk</code> over https; see the installation guide.</li>
    </ul>
</div>

<div class="portal-card p-4 mb-4" id="not-tested">
    <h2 class="h4 mb-3"><i class="fa-solid fa-flask me-2 text-primary"></i>What has not been tested</h2>
    <div class="alert alert-warning mb-0">
        <strong>No installation has yet made a live call to any of these services.</strong> Real answers from GOV.UK were saved and checked on
        25 December 2026, but no successful Ordnance Survey answer has ever been seen (there was no key) and no GOV.UK "no longer there" page
        has been seen. The rest was built from the services' published guides and tested against hand-made sample answers and a stand-in server.
        If a real answer differs, the portal says it did not understand the answer, rather than guessing. Please use <strong>Try it</strong> on each
        service you switch on, and tell us what the card says if it fails.
        The prices and limits written here and on the cards were found in Ordnance Survey's and GOV.UK's own pages and may have changed: check them there.
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
