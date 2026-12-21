<?php
// Path: _core/templates/nav.php
/**
 * -----------------------------------------------------------------------------
 * Navigation Bar Component 🧭
 * -----------------------------------------------------------------------------
 * Bootstrap 5 responsive navbar with:
 *   - Site logo and brand name
 *   - Navigation links with active state highlighting
 *   - User avatar (cascade), name, and logout dropdown
 *   - One "Display" menu: dark mode, colour-blind colours, easy-read text
 *   - Language switcher (when multiple locales enabled)
 *
 * Included by header.php. Uses $pageSection to determine which nav item
 * is active. User information comes from App::user() and the session.
 *
 * EVERY LINK HERE IS BUILT BY Site::url() (#536). Twenty of them used to be
 * written out bare: the logo, the dashboard, the whole administration menu,
 * "My account", "Sign out" and "Sign in". Where organisations are told apart
 * by the first part of the address ("/north/calendar"), a bare "/admin" is
 * the DEFAULT organisation's, so one click on the menu took a person out of
 * the organisation they were working in, and nothing on the page they
 * arrived at said so. Site::url() adds the organisation's part, and adds
 * nothing when none is in use, so an ordinary installation gets exactly the
 * addresses it always had.
 *
 * The two `href="#"` are not addresses: Bootstrap needs them on the buttons
 * that open a drop-down menu. The logo and the placeholder picture are files
 * in the web folder, the same for every organisation, and stay as they are.
 * `tools/audit-checks/check_site_aware_addresses.py` fails if a bare address
 * comes back, and `tools/site-addresses-selftest.php` reads the real menu.
 *
 * @package   Portal\Core\Templates
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.8.1
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\AppRegistry;
use Portal\Core\Auth;
use Portal\Core\Avatar;
use Portal\Core\I18n;
use Portal\Core\Router;
use Portal\Core\Site;

// 📌 Get current user and section for nav state
$navUser    = App::user();
$navSection = $pageSection ?? (defined('PORTAL_CURRENT_APP') ? PORTAL_CURRENT_APP : '');
$isLoggedIn = Auth::check();

// 🏷️ Site branding — use Site::branding() for multi-site, fallback to settings
$navSiteName = Site::branding('name') ?? App::settings('site.name') ?? 'Portal';
$navLogoOnly = Site::headerShowsLogoOnly();

// 🌐 The organisation switcher: shown when several organisations are on and
//    the person has two or more. The list is Site::organisationsFor(), the
//    same list the chooser page and the members-only gate use. It used to be
//    Site::userSites(), membership rows only, so a global administrator with
//    no row of their own never saw a switcher (#502). If the list cannot be
//    read the switcher is simply left out; a menu must not fail the page.
$navShowSiteSwitcher = false;
$navUserSites        = [];
$navSiteMode         = Site::detectionMode();
if ($isLoggedIn === true && Site::isMultisiteEnabled() === true && $navUser !== null) {
    try {
        $navUserSites = Site::organisationsFor((int) $navUser['userID'], App::db());
    } catch (\Throwable) {
        $navUserSites = [];
    }
    $navShowSiteSwitcher = (count($navUserSites) > 1);
}
?>

<nav class="navbar navbar-expand-lg portal-navbar bg-body-tertiary">
    <div class="container">
        <?php
        // 🏠 Brand / Logo.
        //    A LONG ORGANISATION NAME IS CUT SHORT WITH "…", NEVER ALLOWED TO
        //    WIDEN THE PAGE (#822). Bootstrap's brand is `white-space: nowrap`,
        //    so a name such as "The Very Long Named Community Organisation of
        //    Saint Somewhere-on-the-Marsh" drew an 814px brand and every phone
        //    scrolled sideways (measured: 826px of page on a 320px screen). The
        //    cut is made by `.portal-navbar-name` in portal.css, which is visual
        //    only: a screen reader still reads the whole name, and `title`
        //    shows it whole to anybody who points at it.
        //    WHEN THE ORGANISATION SWITCHER IS SHOWING, the name is left out of
        //    the brand on a wide screen (`.portal-navbar-name-beside-switcher`):
        //    the switcher a few centimetres to the right already shows the same
        //    name, and on a full bar the brand's copy was squeezed to a 0-4px
        //    sliver of text beside the logo between 992 and 1439px, which reads
        //    as a stray mark. On a phone the switcher is inside the closed menu
        //    button, so there the brand keeps the name.
        //    (A PHP comment on purpose: an HTML one would be sent to every
        //    browser.)
        ?>
        <a class="navbar-brand d-flex align-items-center gap-2<?php echo ($navLogoOnly === true) ? ' portal-navbar-brand-logo-only' : ''; ?>" href="<?php echo htmlspecialchars(Site::url(''), ENT_QUOTES, 'UTF-8'); ?>" title="<?php echo htmlspecialchars($navSiteName, ENT_QUOTES, 'UTF-8'); ?>">
            <?php if ($navLogoOnly === true): ?>
            <?php echo Site::logoImages($navSiteName, ' data-fallback-src="' . htmlspecialchars(Site::brandIconPath(), ENT_QUOTES, 'UTF-8') . '"'); ?>
            <?php elseif (Site::hasOwnLogo() === true): ?>
            <?php echo Site::logoImages('', '', 'portal-navbar-logo-own'); ?>
            <?php else: ?>
            <img src="<?php echo htmlspecialchars(Site::brandIconPath(), ENT_QUOTES, 'UTF-8'); ?>" alt="" width="28" height="28">
            <?php endif; ?>
            <span class="portal-navbar-name<?php echo ($navShowSiteSwitcher === true) ? ' portal-navbar-name-beside-switcher' : ''; ?>"<?php echo ($navLogoOnly === true) ? ' hidden' : ''; ?>><?php echo htmlspecialchars($navSiteName, ENT_QUOTES, 'UTF-8'); ?></span>
        </a>
        <?php if ($navLogoOnly === true): ?>
        <script nonce="<?php echo htmlspecialchars(App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
        // "Logo only", and the picture does not load: put the bar back to the
        // standard logo and the name. The name is `hidden` until then, so a
        // screen reader hears it once, from the picture's alt text.
        (function () {
            var brand = document.querySelector('.portal-navbar-brand-logo-only');
            var img = brand && brand.querySelector('img');
            if (!img) { return; }
            var dark = brand.querySelector('img.portal-logo-dark');
            var done = false;
            function showName() {
                if (done) { return; }
                done = true;
                brand.classList.remove('portal-navbar-brand-logo-only');
                // The product's square emblem, which suits both themes.
                if (dark) { dark.remove(); dark = null; }
                img.className = '';
                img.alt = '';
                img.width = 28;
                img.height = 28;
                img.src = img.getAttribute('data-fallback-src');
                brand.querySelector('.portal-navbar-name').hidden = false;
            }
            // Only the dark-background picture is unusable: the ordinary one
            // is shown in both themes, on the light backing.
            function darkFailed() {
                if (!dark) { return; }
                dark.remove();
                dark = null;
                img.classList.remove('portal-logo-light');
                img.classList.add('portal-logo-backing');
            }
            function watch(el, then) {
                el.addEventListener('error', then, { once: true });
                // It may have failed before this script ran.
                if (el.complete && el.naturalWidth === 0 && el.decode) { el.decode().catch(then); }
            }
            watch(img, showName);
            if (dark) { watch(dark, darkFailed); }
        })();
        </script>
        <?php endif; ?>

        <?php
        // 📅 Calendar and Noticeboard get buttons on the bar itself (#1238), the
        //    two places members open most. OUTSIDE the collapsed menu on purpose:
        //    on a phone the menu is behind a button, and these must not be.
        //    Each is drawn only while its app is on, its page exists and this
        //    person may open it - the same three questions the Apps menu asks.
        $navQuick = [];
        if ($isLoggedIn === true) {
            $navQuickApps = [
                'calendar'    => ['Calendar', 'fa-solid fa-calendar-days'],
                'noticeboard' => ['Noticeboard', 'fa-solid fa-thumbtack'],
            ];
            foreach ($navQuickApps as $navQuickKey => [$navQuickLabel, $navQuickIcon]) {
                if (AppRegistry::isEnabled($navQuickKey) !== true) {
                    continue;
                }
                $navQuickMeta  = AppRegistry::all()[$navQuickKey];
                $navQuickRoute = (string) ($navQuickMeta['landing'] ?? $navQuickMeta['route']);
                if (Router::routeExists($navQuickRoute) === false
                    || AppRegistry::mayOpen($navQuickKey, $navQuickRoute) === false) {
                    continue;
                }
                $navQuick[] = [
                    'href'   => Router::url($navQuickRoute),
                    'label'  => $navQuickLabel,
                    'icon'   => $navQuickIcon,
                    'active' => ($navSection === $navQuickKey),
                ];
            }
        }
        if ($navQuick !== []): ?>
        <ul class="navbar-nav portal-navbar-quick" data-portal-quick-links>
            <?php foreach ($navQuick as $navQuickLink): ?>
            <li class="nav-item">
                <a class="nav-link<?php echo ($navQuickLink['active'] === true) ? ' active' : ''; ?>"
                   href="<?php echo htmlspecialchars($navQuickLink['href'], ENT_QUOTES, 'UTF-8'); ?>" title="<?php echo htmlspecialchars($navQuickLink['label'], ENT_QUOTES, 'UTF-8'); ?>"<?php echo ($navQuickLink['active'] === true) ? ' aria-current="page"' : ''; ?>>
                    <i class="<?php echo htmlspecialchars($navQuickLink['icon'], ENT_QUOTES, 'UTF-8'); ?>" aria-hidden="true"></i>
                    <span><?php echo htmlspecialchars($navQuickLink['label'], ENT_QUOTES, 'UTF-8'); ?></span>
                </a>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>

        <!-- 📱 Mobile toggle -->
        <button class="navbar-toggler" type="button"
                data-bs-toggle="collapse" data-bs-target="#portalNav"
                aria-controls="portalNav" aria-expanded="false" aria-label="<?php echo htmlspecialchars(t('nav.toggle_navigation'), ENT_QUOTES, 'UTF-8'); ?>">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse" id="portalNav">
            <?php if ($isLoggedIn === true): ?>
            <!-- 🔗 Main navigation links -->
            <ul class="navbar-nav me-auto mb-2 mb-lg-0">
                <li class="nav-item">
                    <a class="nav-link<?php echo ($navSection === 'dashboard' || $navSection === '') ? ' active' : ''; ?>"
                       href="<?php echo htmlspecialchars(Site::url(''), ENT_QUOTES, 'UTF-8'); ?>"
                       <?php echo ($navSection === 'dashboard' || $navSection === '') ? 'aria-current="page"' : ''; ?>>
                        <i class="fa-solid fa-house-chimney me-1"></i> <?php echo htmlspecialchars(t('nav.dashboard'), ENT_QUOTES, 'UTF-8'); ?>
                    </a>
                </li>

                <?php
                // 📋 One menu entry per app that is switched on, gathered here
                //    and drawn below as ONE "Apps" menu (#822).
                //
                //    WHY ONE MENU: every app used to be its own entry on the
                //    bar itself. With every app switched on that is 41 entries
                //    for a root administrator and 35 for an ordinary member
                //    (measured in Edge, 7 November 2026), and the bar does not
                //    wrap, so it was 5,091px wide on a 1024px screen and every
                //    page scrolled sideways. Earlier audits missed it because
                //    they ran signed out, or as an account with few apps.
                //    Collapsing the bar at wider screens alone could not cure
                //    that: 35 entries do not fit at 1440 either. So the apps
                //    go into a menu whatever their number, which also keeps
                //    the bar the same shape for everybody — a menu that is
                //    sometimes there and sometimes not is harder to learn.
                //    Nothing is taken away: every entry that used to be drawn
                //    is in the menu, chosen by exactly the same tests below
                //    (measured: the same 62 links in the bar for a root
                //    administrator and 41 for a member, before and after).
                //
                //    Two things used to go wrong here, both fixed below.
                //
                //    First, this only accepted the exact word 'true'. But the
                //    "Apps" screen at /admin/apps writes '1' when you switch an
                //    app on, and AppRegistry::isEnabled() has always accepted
                //    either. So an app switched on through that screen worked
                //    if you typed its address, but never appeared in this menu.
                //    Whether an app was visible depended on HOW it was switched
                //    on, which is not something anyone could have guessed.
                //
                //    Second, this linked to "/" plus the setting's name, with
                //    nothing checking that a page exists there. Several apps
                //    keep their entry page somewhere else — Decision Card is at
                //    /decision-card, Reports at /admin/reports, Kids has no
                //    front page at all, only /kids/checkin — so those menu
                //    entries led straight to "page not found". A few settings
                //    groups in that list, such as "webhooks", are not apps at
                //    all and never had a page.
                //
                //    Now the real address comes from the app registry, which is
                //    the list that actually knows it, and any entry whose
                //    address does not exist is left out rather than drawn as a
                //    dead link.
                $navApps     = [];
                $allSettings = App::settings();
                if (is_array($allSettings) === true) {
                    $registry = AppRegistry::all();
                    foreach ($allSettings as $appKey => $appConf) {
                        if (is_array($appConf) === false) {
                            continue;
                        }
                        $enabledValue = (string) ($appConf['enabled'] ?? '');
                        if ($enabledValue !== 'true' && $enabledValue !== '1') {
                            continue;
                        }
                        // Skip meta-settings that aren't real apps
                        if (in_array($appKey, ['site', 'auth', 'portal', 'features', 'api', 'email', 'i18n'], true) === true) {
                            continue;
                        }

                        // 🎯 The registry knows the real address. 'landing' is
                        //    the page to open; 'route' is only a prefix used to
                        //    work out which app owns a page, and for a few apps
                        //    that prefix is not a page at all (Expenses, Kids,
                        //    Worship). Fall back to the setting's own name when
                        //    there is no registry entry.
                        $appRoute = (string) (
                            $registry[$appKey]['landing']
                            ?? $registry[$appKey]['route']
                            ?? $appKey
                        );

                        // 🚧 Never draw a link to a page that does not exist.
                        if (Router::routeExists($appRoute) === false) {
                            continue;
                        }

                        // 🛡️ Nor a link to a page this person would be refused
                        //    (#569, #1151). One rule, shared with the dashboard
                        //    cards: AppRegistry::mayOpen().
                        if (AppRegistry::mayOpen((string) $appKey, $appRoute) === false) {
                            continue;
                        }

                        $appName = $appConf['displayName'] ?? ($registry[$appKey]['name'] ?? ucfirst($appKey));
                        $appIcon = $appConf['displayIcon'] ?? ($registry[$appKey]['icon'] ?? 'fa-solid fa-cube');
                        $navApps[] = [
                            'href'   => Router::url($appRoute),
                            'name'   => (string) $appName,
                            'icon'   => (string) $appIcon,
                            'active' => ($navSection === $appKey),
                        ];
                    }
                }

                // 🔤 In the order a person looks for them: by name. The old
                //    order was whatever order the settings happened to load
                //    in, which nobody could predict. `strnatcasecmp` so that
                //    capitals do not decide it.
                usort($navApps, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
                $navAppsActive = in_array(true, array_column($navApps, 'active'), true);
                ?>

                <?php
                // 🧩 The "Apps" menu (#822). A real <button>, not `href="#"`:
                //    it opens a menu and goes nowhere, and Bootstrap's dropdown
                //    gives it `aria-expanded`, Enter/Space to open, the arrow
                //    keys to move through the entries and Escape to close —
                //    the same keyboard and screen-reader behaviour as the Admin
                //    menu beside it. The entry for the page you are on carries
                //    `aria-current="page"`; the button only LOOKS active, because
                //    the button itself is not the current page.
                //    Its layout — a grid of columns, centred under the bar on a
                //    wide screen and scrolling inside itself when it is taller
                //    than the window — is `.portal-nav-apps-menu` in portal.css.
                //    Left out entirely when there is no app to list, rather than
                //    drawn as an empty menu.
                if ($navApps !== []): ?>
                <li class="nav-item dropdown portal-nav-apps">
                    <button type="button" id="portalNavApps"
                            class="nav-link dropdown-toggle<?php echo ($navAppsActive === true) ? ' active' : ''; ?>"
                            data-bs-toggle="dropdown" aria-expanded="false">
                        <i class="fa-solid fa-grip me-1" aria-hidden="true"></i> <?php echo htmlspecialchars(t('nav.apps_menu'), ENT_QUOTES, 'UTF-8'); ?>
                    </button>
                    <ul class="dropdown-menu portal-nav-apps-menu" aria-labelledby="portalNavApps">
                        <?php foreach ($navApps as $navApp): ?>
                        <li>
                            <a class="dropdown-item<?php echo ($navApp['active'] === true) ? ' active' : ''; ?>"
                               href="<?php echo htmlspecialchars($navApp['href'], ENT_QUOTES, 'UTF-8'); ?>"<?php echo ($navApp['active'] === true) ? ' aria-current="page"' : ''; ?>>
                                <i class="<?php echo htmlspecialchars($navApp['icon'], ENT_QUOTES, 'UTF-8'); ?>" aria-hidden="true"></i>
                                <span><?php echo htmlspecialchars($navApp['name'], ENT_QUOTES, 'UTF-8'); ?></span>
                            </a>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </li>
                <?php endif; ?>

                <?php
                // 🌐 #493 P3: Admin → Public website is for whoever may set up the
                //    public website (`PublicWebsiteSetup::maySetUp()`, D-085) —
                //    a global administrator, or somebody given "Set up the public
                //    website". That is NOT every administrator, so it is asked on
                //    its own; and somebody holding it who is not an administrator
                //    has no Admin menu, so they get a link of their own beside it.
                //    `maySetUpHere()` never throws and remembers its answer.
                $navMaySetUpWebsite = \Portal\Core\PublicWebsiteSetup::maySetUpHere();
                ?>
                <?php if (App::isAdmin() !== true && $navMaySetUpWebsite === true): ?>
                <li class="nav-item">
                    <a class="nav-link" href="<?php echo htmlspecialchars(Site::url('admin/public-website'), ENT_QUOTES, 'UTF-8'); ?>">
                        <i class="fa-solid fa-globe me-1" aria-hidden="true"></i> <?php echo htmlspecialchars(t('nav.public_website'), ENT_QUOTES, 'UTF-8'); ?>
                    </a>
                </li>
                <?php endif; ?>

                <?php // #1240: somebody handed a page of Settings has no Admin menu, so they get a link of their own. ?>
                <?php if (App::isAdmin() !== true && \Portal\Core\SettingsAccess::handedToViewer() !== []): ?>
                <li class="nav-item">
                    <a class="nav-link" href="<?php echo htmlspecialchars(Site::url('settings'), ENT_QUOTES, 'UTF-8'); ?>">
                        <i class="fa-solid fa-gear me-1" aria-hidden="true"></i> <?php echo htmlspecialchars(t('nav.settings'), ENT_QUOTES, 'UTF-8'); ?>
                    </a>
                </li>
                <?php endif; ?>

                <?php if (App::isAdmin() === true): ?>
                <?php
                // 🛡️ The Admin menu (#1238): people first, then setting the portal
                //    up, then records, then the pages of apps, with the technical
                //    pages folded away at the bottom. `data-bs-auto-close="outside"`
                //    is what lets the "Technical" fold open: without it Bootstrap
                //    closes the menu on any click inside it, the fold's own
                //    included. A link still leaves the page, so nothing sticks.
                //    An app's entry is drawn only while the app is on. That hides a
                //    link; it is not the permission check, which each page makes.
                $navAdminItem = static function (string $path, string $icon, string $label): void {
                    echo '<li><a class="dropdown-item" href="' . htmlspecialchars(Site::url($path), ENT_QUOTES, 'UTF-8') . '">'
                        . '<i class="' . $icon . ' me-1" aria-hidden="true"></i> ' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . "</a></li>\n";
                };
                // Is the app that owns this address on? An address no app owns is always shown.
                $navAdminAppOn = static function (string $path): bool {
                    $owner = AppRegistry::appForRoute($path);

                    return $owner === null || AppRegistry::isEnabled((string) ($owner['slug'] ?? '')) === true;
                };
                ?>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle<?php echo ($navSection === 'admin' || $navSection === 'settings') ? ' active' : ''; ?>"
                       href="#" role="button" data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false"
                       <?php echo ($navSection === 'admin' || $navSection === 'settings') ? 'aria-current="page"' : ''; ?>>
                        <i class="fa-solid fa-shield-halved me-1"></i> <?php echo htmlspecialchars(t('nav.admin'), ENT_QUOTES, 'UTF-8'); ?>
                    </a>
                    <ul class="dropdown-menu portal-nav-admin-menu">
                        <?php
                        $navAdminItem('admin', 'fa-solid fa-gauge', t('nav.admin_dashboard'));
                        echo '<li><hr class="dropdown-divider"></li>';
                        // 👥 People. Erasure requests (#1136): a request waits there
                        //    under a one-month deadline, so the way to it must be on the menu.
                        $navAdminItem('admin/users', 'fa-solid fa-users', t('nav.user_management'));
                        $navAdminItem('admin/erasure-requests', 'fa-solid fa-eraser', t('nav.erasure_requests'));
                        $navAdminItem('admin/safeguarding/dbs', 'fa-solid fa-user-shield', t('nav.safeguarding'));
                        echo '<li><hr class="dropdown-divider"></li>';
                        // ⚙️ Setting the portal up.
                        $navAdminItem('settings', 'fa-solid fa-gear', t('nav.settings'));
                        $navAdminItem('admin/apps', 'fa-solid fa-cubes', t('nav.apps'));
                        if ($navMaySetUpWebsite === true) {
                            $navAdminItem('admin/public-website', 'fa-solid fa-globe', t('nav.public_website'));
                        }
                        if (App::isUmbrellaAdmin() === true) {
                            $navAdminItem('admin/sites', 'fa-solid fa-sitemap', t('nav.sites'));
                        }
                        echo '<li><hr class="dropdown-divider"></li>';
                        // 📜 Records. "History" is ONE entry for both pages: the activity
                        //    log and the audit trail are its two tabs.
                        $navAdminItem('admin/activity', 'fa-solid fa-clock-rotate-left', 'History');
                        $navAdminItem('admin/reports', 'fa-solid fa-chart-bar', t('nav.reports'));
                        $navAdminItem('admin/workflows', 'fa-solid fa-diagram-project', t('nav.workflows'));

                        // 🧩 Pages that belong to an app, only while the app is on.
                        $navAdminApps = [];
                        if (AppRegistry::isEnabled('calendar') === true) {
                            // Suggested events: this whole menu is for administrators, which is who the moderation page admits.
                            $navAdminApps[] = ['admin/calendar/moderation', 'fa-solid fa-inbox', 'Event suggestions'];
                        }
                        // Outside calendars (#619): shown to whoever the page itself lets in, asked through FeedAdmin::menuEntryShown().
                        if (\Portal\Core\FeedAdmin::menuEntryShown() === true) {
                            $navAdminApps[] = ['admin/calendar/feeds', 'fa-solid fa-calendar-plus', t('nav.outside_calendars')];
                        }
                        // 📌 #1257 P3: the noticeboard manage section (the page itself lets in only managers).
                        if (AppRegistry::isEnabled('noticeboard') === true) {
                            $navAdminApps[] = ['noticeboard/manage', 'fa-solid fa-thumbtack', t('nav.noticeboards')];
                        }
                        if ($navAdminAppOn('admin/sms') === true) {
                            $navAdminApps[] = ['admin/sms', 'fa-solid fa-comment-sms', t('nav.sms')];
                        }
                        if ($navAdminAppOn('admin/transcription') === true) {
                            $navAdminApps[] = ['admin/transcription', 'fa-solid fa-closed-captioning', t('nav.transcription')];
                        }
                        // Decision cards belong to the Salvation app, whose own address is `decision-card`.
                        if (AppRegistry::isEnabled('salvation') === true) {
                            $navAdminApps[] = ['admin/decision-cards', 'fa-solid fa-hand-holding-heart', t('nav.decision_cards')];
                        }
                        if ($navAdminApps !== []) {
                            echo '<li><hr class="dropdown-divider"></li>';
                            foreach ($navAdminApps as [$navAdminPath, $navAdminIcon, $navAdminLabel]) {
                                $navAdminItem($navAdminPath, $navAdminIcon, $navAdminLabel);
                            }
                        }
                        ?>
                        <li><hr class="dropdown-divider"></li>
                        <li>
                            <details class="portal-nav-technical">
                                <summary class="dropdown-item">
                                    <i class="fa-solid fa-screwdriver-wrench me-1" aria-hidden="true"></i> Technical
                                </summary>
                                <ul class="list-unstyled mb-0">
                                    <?php
                                    $navAdminItem('admin/errors', 'fa-solid fa-triangle-exclamation', t('nav.error_log'));
                                    // Migrations is for a global administrator only (#499): the page refuses everybody else, so nobody else is shown the way to it.
                                    if (App::isUmbrellaAdmin() === true) {
                                        $navAdminItem('admin/migrations', 'fa-solid fa-database', t('nav.migrations'));
                                    }
                                    ?>
                                </ul>
                            </details>
                        </li>
                    </ul>
                </li>
                <?php endif; ?>
            </ul>

            <?php
            // 👤 User area (right side). `flex-wrap` so that, inside the opened
            //    menu button on a phone, the language menu, the Display menu
            //    and the avatar go onto a second line rather than off
            //    the side of the screen: in one line they are 332px, and a
            //    320px phone has 296px inside the bar (measured, #822).
            ?>
            <div class="d-flex flex-wrap align-items-center gap-2">
                <!-- 🌐 Language switcher -->
                <?php echo I18n::languageSwitcher(); ?>

                <?php
                // 🌐 The organisation switcher (#502). Three shapes, one per way of
                //    telling organisations apart: a form that posts to /site/switch
                //    (sign-in session), or a plain link to the other organisation's
                //    own prefix or own address. It used to post to /site/switch in
                //    every way, which in the two address ways changed nothing the
                //    person could see.
                //    The current organisation's name is shown at EVERY screen width.
                //    It was hidden below desktop width, so on a phone nothing said
                //    which organisation you were in. A long name is cut short with
                //    "…" (at most 10rem, and at most 30% of a narrow screen) rather
                //    than pushing the other buttons off the bar.
                //    (A PHP comment on purpose: an HTML one would be sent to every
                //    browser.)
                if ($navShowSiteSwitcher === true): ?>
                <!-- 🌐 Organisation switcher -->
                <div class="dropdown">
                    <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button"
                            data-bs-toggle="dropdown" aria-expanded="false" aria-label="<?php echo htmlspecialchars(t('nav.switch_organisation'), ENT_QUOTES, 'UTF-8'); ?>">
                        <i class="fa-solid fa-building me-1"></i>
                        <span class="d-inline-block text-truncate align-bottom" style="max-width: min(10rem, 30vw);"><?php echo htmlspecialchars($navSiteName, ENT_QUOTES, 'UTF-8'); ?></span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <?php foreach ($navUserSites as $navSiteItem): ?>
                        <?php
                        $navSiteIsCurrent = ((int) $navSiteItem['siteID'] === Site::id());
                        $navSiteAddress   = Site::addressOf($navSiteItem);
                        $navSiteColour    = htmlspecialchars((string) ($navSiteItem['primaryColor'] ?? '#0d6efd'), ENT_QUOTES, 'UTF-8');
                        ?>
                        <li>
                            <?php if ($navSiteMode === Site::MODE_SESSION): ?>
                            <form method="post" action="<?php echo htmlspecialchars(Site::url('site/switch'), ENT_QUOTES, 'UTF-8'); ?>" class="d-inline w-100">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="site_id" value="<?php echo (int) $navSiteItem['siteID']; ?>">
                                <button type="submit" class="dropdown-item<?php echo ($navSiteIsCurrent === true) ? ' active' : ''; ?>"<?php echo ($navSiteIsCurrent === true) ? ' aria-current="true"' : ''; ?>>
                                    <i class="fa-solid fa-building me-1" style="color:<?php echo $navSiteColour; ?>"></i>
                                    <?php echo htmlspecialchars($navSiteItem['siteName'], ENT_QUOTES, 'UTF-8'); ?>
                                    <?php if ($navSiteIsCurrent === true): ?>
                                    <i class="fa-solid fa-check ms-2 text-success"></i>
                                    <?php endif; ?>
                                </button>
                            </form>
                            <?php elseif ($navSiteIsCurrent === true || $navSiteAddress !== ''): ?>
                            <a class="dropdown-item<?php echo ($navSiteIsCurrent === true) ? ' active' : ''; ?>"<?php echo ($navSiteIsCurrent === true) ? ' aria-current="true"' : ''; ?>
                               href="<?php echo htmlspecialchars($navSiteIsCurrent === true ? Site::url('') : $navSiteAddress, ENT_QUOTES, 'UTF-8'); ?>">
                                <i class="fa-solid fa-building me-1" style="color:<?php echo $navSiteColour; ?>"></i>
                                <?php echo htmlspecialchars($navSiteItem['siteName'], ENT_QUOTES, 'UTF-8'); ?>
                                <?php if ($navSiteIsCurrent === true): ?>
                                <i class="fa-solid fa-check ms-2 text-success"></i>
                                <?php elseif ($navSiteMode === Site::MODE_HOST): ?>
                                <span class="d-block small text-secondary">You will sign in again there</span>
                                <?php endif; ?>
                            </a>
                            <?php else: ?>
                            <span class="dropdown-item disabled" aria-disabled="true">
                                <i class="fa-solid fa-building me-1" style="color:<?php echo $navSiteColour; ?>"></i>
                                <?php echo htmlspecialchars($navSiteItem['siteName'], ENT_QUOTES, 'UTF-8'); ?>
                                <span class="d-block small">No address set yet</span>
                            </span>
                            <?php endif; ?>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>

                <!-- 🖥️ Display: dark mode, colour-blind colours, easy-read text (#1238). portal.js binds to the three classes and writes each label. -->
                <div class="dropdown" data-portal-display>
                    <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle portal-display-toggle"
                            data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
                        <i class="fa-solid fa-circle-half-stroke me-1" aria-hidden="true"></i> <?php echo htmlspecialchars(t('display.menu'), ENT_QUOTES, 'UTF-8'); ?>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end portal-display-menu">
                        <li>
                            <button type="button" class="dropdown-item portal-theme-toggle">
                                <i class="fa-solid fa-circle-half-stroke" aria-hidden="true"></i>
                                <span data-portal-label data-label-name="<?php echo htmlspecialchars(t('display.dark_mode'), ENT_QUOTES, 'UTF-8'); ?>" data-label-on="<?php echo htmlspecialchars(t('display.on'), ENT_QUOTES, 'UTF-8'); ?>" data-label-off="<?php echo htmlspecialchars(t('display.off'), ENT_QUOTES, 'UTF-8'); ?>" data-label-auto="<?php echo htmlspecialchars(t('display.auto'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(t('display.dark_mode') . ': ' . t('display.auto'), ENT_QUOTES, 'UTF-8'); ?></span>
                            </button>
                        </li>
                        <li>
                            <button type="button" class="dropdown-item portal-cb-toggle" aria-pressed="false">
                                <i class="fa-solid fa-eye-low-vision" aria-hidden="true"></i>
                                <span data-portal-label data-label-name="<?php echo htmlspecialchars(t('display.colour_blind'), ENT_QUOTES, 'UTF-8'); ?>" data-label-on="<?php echo htmlspecialchars(t('display.on'), ENT_QUOTES, 'UTF-8'); ?>" data-label-off="<?php echo htmlspecialchars(t('display.off'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(t('display.colour_blind') . ': ' . t('display.off'), ENT_QUOTES, 'UTF-8'); ?></span>
                            </button>
                        </li>
                        <li>
                            <button type="button" class="dropdown-item portal-read-toggle" aria-pressed="false">
                                <i class="fa-solid fa-book-open-reader" aria-hidden="true"></i>
                                <span data-portal-label data-label-name="<?php echo htmlspecialchars(t('display.easy_read'), ENT_QUOTES, 'UTF-8'); ?>" data-label-on="<?php echo htmlspecialchars(t('display.on'), ENT_QUOTES, 'UTF-8'); ?>" data-label-off="<?php echo htmlspecialchars(t('display.off'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(t('display.easy_read') . ': ' . t('display.off'), ENT_QUOTES, 'UTF-8'); ?></span>
                            </button>
                        </li>
                    </ul>
                </div>

                <!-- 👤 User dropdown -->
                <div class="dropdown">
                    <a class="d-flex align-items-center gap-2 text-decoration-none dropdown-toggle"
                       href="#" role="button" data-bs-toggle="dropdown" aria-expanded="false"
                       aria-label="<?php echo htmlspecialchars(t('nav.account_menu_of', ['name' => (string) ($_SESSION['user_name'] ?? 'User')]), ENT_QUOTES, 'UTF-8'); ?>">
                        <?php
                        if ($navUser !== null) {
                            echo Avatar::img($navUser, 32, 'portal-avatar');
                        } else {
                            echo '<img src="/assets/images/avatar-placeholder.svg" class="portal-avatar" alt="" width="32" height="32">';
                        }
                        ?>
                        <?php
                        // The person's own name shows from 1200px up, and is cut with "…" by
                        // `.portal-navbar-user` when long (#822). Between 992 and 1199 it used
                        // to show too, and on a full bar it took the room the ORGANISATION's
                        // name needed — measured at 1024, the brand was squeezed to "The …".
                        // Nothing is lost by hiding it there: the picture beside it carries
                        // the person's name as its alternative text, so a screen reader
                        // still announces whose menu this is.
                        ?>
                        <span class="d-none d-xl-inline portal-navbar-user">
                            <?php echo htmlspecialchars($_SESSION['user_name'] ?? 'User', ENT_QUOTES, 'UTF-8'); ?>
                        </span>
                    </a>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li><span class="dropdown-item-text small text-muted">
                            <?php echo htmlspecialchars($_SESSION['user_email'] ?? '', ENT_QUOTES, 'UTF-8'); ?>
                        </span></li>
                        <li><hr class="dropdown-divider"></li>
                        <li>
                            <a class="dropdown-item" href="<?php echo htmlspecialchars(Site::url('account'), ENT_QUOTES, 'UTF-8'); ?>">
                                <i class="fa-solid fa-user-gear me-1"></i> <?php echo htmlspecialchars(t('nav.my_account'), ENT_QUOTES, 'UTF-8'); ?>
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="<?php echo htmlspecialchars(Site::url('account/notifications'), ENT_QUOTES, 'UTF-8'); ?>">
                                <i class="fa-solid fa-bell me-1"></i> <?php echo htmlspecialchars(t('nav.notification_preferences'), ENT_QUOTES, 'UTF-8'); ?>
                            </a>
                        </li>
                        <li><hr class="dropdown-divider"></li>
                        <li>
                            <?php // A form, not a link: signing out needs the form token (Auth::logout()). Portal.writeCsrf() keeps the hidden field fresh. ?>
                            <form method="post" action="<?php echo htmlspecialchars(Site::url('logout'), ENT_QUOTES, 'UTF-8'); ?>" class="m-0">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars(\Portal\Core\Auth::csrfToken(), ENT_QUOTES, 'UTF-8'); ?>">
                                <button type="submit" class="dropdown-item" data-sign-out>
                                    <i class="fa-solid fa-right-from-bracket me-1"></i> <?php echo htmlspecialchars(t('nav.sign_out'), ENT_QUOTES, 'UTF-8'); ?>
                                </button>
                            </form>
                        </li>
                    </ul>
                </div>
            </div>
            <?php else: ?>
            <!-- 🔑 Login link for unauthenticated users -->
            <ul class="navbar-nav ms-auto">
                <li class="nav-item">
                    <a class="nav-link" href="<?php echo htmlspecialchars(Site::url('login'), ENT_QUOTES, 'UTF-8'); ?>">
                        <i class="fa-solid fa-right-to-bracket me-1"></i> <?php echo htmlspecialchars(t('nav.sign_in'), ENT_QUOTES, 'UTF-8'); ?>
                    </a>
                </li>
                <li class="nav-item d-flex align-items-center">
                    <!-- 🌐 Language switcher (unauthenticated) -->
                    <?php echo I18n::languageSwitcher(); ?>
                </li>
                <li class="nav-item dropdown" data-portal-display>
                    <button type="button" class="nav-link dropdown-toggle portal-display-toggle"
                            data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">
                        <i class="fa-solid fa-circle-half-stroke me-1" aria-hidden="true"></i> <?php echo htmlspecialchars(t('display.menu'), ENT_QUOTES, 'UTF-8'); ?>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end portal-display-menu">
                        <li>
                            <button type="button" class="dropdown-item portal-theme-toggle">
                                <i class="fa-solid fa-circle-half-stroke" aria-hidden="true"></i>
                                <span data-portal-label data-label-name="<?php echo htmlspecialchars(t('display.dark_mode'), ENT_QUOTES, 'UTF-8'); ?>" data-label-on="<?php echo htmlspecialchars(t('display.on'), ENT_QUOTES, 'UTF-8'); ?>" data-label-off="<?php echo htmlspecialchars(t('display.off'), ENT_QUOTES, 'UTF-8'); ?>" data-label-auto="<?php echo htmlspecialchars(t('display.auto'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(t('display.dark_mode') . ': ' . t('display.auto'), ENT_QUOTES, 'UTF-8'); ?></span>
                            </button>
                        </li>
                        <li>
                            <button type="button" class="dropdown-item portal-cb-toggle" aria-pressed="false">
                                <i class="fa-solid fa-eye-low-vision" aria-hidden="true"></i>
                                <span data-portal-label data-label-name="<?php echo htmlspecialchars(t('display.colour_blind'), ENT_QUOTES, 'UTF-8'); ?>" data-label-on="<?php echo htmlspecialchars(t('display.on'), ENT_QUOTES, 'UTF-8'); ?>" data-label-off="<?php echo htmlspecialchars(t('display.off'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(t('display.colour_blind') . ': ' . t('display.off'), ENT_QUOTES, 'UTF-8'); ?></span>
                            </button>
                        </li>
                        <li>
                            <button type="button" class="dropdown-item portal-read-toggle" aria-pressed="false">
                                <i class="fa-solid fa-book-open-reader" aria-hidden="true"></i>
                                <span data-portal-label data-label-name="<?php echo htmlspecialchars(t('display.easy_read'), ENT_QUOTES, 'UTF-8'); ?>" data-label-on="<?php echo htmlspecialchars(t('display.on'), ENT_QUOTES, 'UTF-8'); ?>" data-label-off="<?php echo htmlspecialchars(t('display.off'), ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(t('display.easy_read') . ': ' . t('display.off'), ENT_QUOTES, 'UTF-8'); ?></span>
                            </button>
                        </li>
                    </ul>
                </li>
            </ul>
            <?php endif; ?>
        </div>
    </div>
</nav>
