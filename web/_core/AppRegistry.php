<?php
// Path: _core/AppRegistry.php
/**
 * -----------------------------------------------------------------------------
 * WebMS Intra — App Registry 📦
 * -----------------------------------------------------------------------------
 * Single source of truth for installable apps. Each app declares itself via a
 * config file at `web/_core/apps/{slug}.php` returning a metadata array.
 *
 * Used by:
 *   • /admin/apps marketplace UI — list, enable, disable.
 *   • Router::dispatch() — gates routes whose owning app is disabled.
 *   • ApiRouter — refuses a data endpoint whose app is switched off (#478).
 *     Which app owns which `api` folder, and which pages sit outside their
 *     app's own address, are written out by hand in API_FOLDER_APPS and
 *     ROUTES_OUTSIDE_PREFIX below.
 *   • Dashboard — renders cards for enabled apps only.
 *   • Industry filter — apps tagged with industries (church, school, business,
 *     nonprofit) can be hidden from orgs whose `portal.industry` doesn't match.
 *
 * App metadata shape:
 *   [
 *     'slug'        => 'rota',
 *     'name'        => 'Duty Roster',
 *     'description' => 'Recurring shift / duty assignments…',
 *     'icon'        => 'fa-solid fa-calendar-week',  (Font Awesome class)
 *     'color'       => '#5e6ad2',                    (border-top accent)
 *     'category'    => 'community',
 *     'industries'  => ['church', 'community', 'small-business'],
 *     'route'       => 'rota',                       (matches tblRoutes.routeKey root)
 *     'settingKey'  => 'rota.enabled',
 *     'requires'    => [],                           (other app slugs)
 *     'version'     => '1.0.0',
 *     'isCore'      => false,                        (core apps can't be disabled)
 *     'comingSoon'  => false,                        (true = not built yet: shown as "Coming soon", can never be switched on)
 *   ]
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.1.0
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/255
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

class AppRegistry
{
    /**
     * 🔌 Which app each `web/_apps/{folder}/api` folder belongs to (#478).
     *
     * WHAT WAS WRONG: switching an app off in Admin → Apps hid its pages
     * and left every one of its data endpoints answering. The page gate is
     * in Router::dispatch(), and an `api/…` address never reaches it:
     * ApiRouter loads the handler file straight from the folder. So an
     * organisation that had switched Calendar off still handed out its
     * events through `/api/events/list`.
     *
     * WHY THIS IS WRITTEN OUT BY HAND and not worked out from the folder
     * names: five of the folders are not app names at all (`events`,
     * `livechat`, `push`, `tours`, `users`), and guessing wrong in either
     * direction is harmful: a wrong "no app" leaves data open, a wrong app
     * locks people out of something that should work.
     *
     * The value is the app's slug (the file name under `_core/apps/`), or
     * null for "belongs to the portal itself, so no app's switch applies".
     * The three nulls are decision 3 of the roll-out plan (11 October 2026),
     * built as that plan recommended; each line below says why.
     *
     * A NEW `api` FOLDER NEEDS A LINE HERE. Without one ApiRouter refuses
     * it (it cannot tell which switch applies, and refusing is the safe
     * direction). `tools/app-switch-selftest.php` fails for a folder on
     * disk that has no line, and for a line that names an app that is not
     * registered.
     *
     * WHAT THIS CANNOT DO: it covers the `api/…` addresses only. A
     * switched-off app's scheduled jobs, its personal pages under
     * `account/` and the router's short addresses (`/e/…`, `/f/…`, `/a/…`,
     * `/os/…`) are not covered by this map.
     *
     * @var array<string, string|null>
     */
    public const API_FOLDER_APPS = [
        // The fifteen folders named after the app they belong to.
        'announcements'   => 'announcements',
        'assets'          => 'assets',
        'attendance'      => 'attendance',
        'calendar'        => 'calendar',
        'documents'       => 'documents',
        'expenses'        => 'expenses',
        'leadership'      => 'leadership',
        'livestream'      => 'livestream',
        'noticeboard'     => 'noticeboard',
        'prayer-requests' => 'prayer-requests',
        'service-plans'   => 'service-plans',
        'tasks'           => 'tasks',
        // 🌐 Content translation follows its OWN app's switch, `translation.enabled`
        //    (D-075, #792; the owner, 7 November 2026). It spends the customer's
        //    money at an outside company, so an organisation must be able to
        //    turn the whole feature off in ONE place, and that place is the same
        //    switch every other app has: Admin → Apps.
        //
        //    ⚠️ IT USED TO BE `null` HERE ("belongs to the portal itself"), and
        //    D-075 rules that out. Be exact about what changed, because the
        //    switch itself is NOT new: `_core/apps/translation.php` has named
        //    `translation.enabled` as this app's switch since 8625b9e (#285), and
        //    the handler and the Translate control both asked it. What `null`
        //    meant was that THIS gate never asked it, so a press with the app
        //    switched off got past the router, had its form token REPLACED by
        //    `ApiAuth::requireWrite()`, and only then was refused by the
        //    handler. Now it is refused at the door with the same sentence as
        //    every other switched-off app, before the handler is even loaded.
        //    The handler's own test stays, as the second of two.
        //
        //    The shipped value is unchanged: `translation.enabled` is seeded '0',
        //    like every other app that can spend money (sms, payments, giving,
        //    zoom, transcription). So nothing that was off comes on, and an
        //    installation that had switched translation on keeps it on.
        'translation'     => 'translation',
        'venues'          => 'venues',
        'worship'         => 'worship',
        // Events is the Calendar app: there is no separate "events" app,
        // and these endpoints read and write the same tblEvents rows the
        // calendar pages show.
        'events'          => 'calendar',
        // Live chat's app is called `cop-live-chat` and its switch is the
        // setting `chat.enabled`, which these handlers already test for
        // themselves. Naming it here keeps the answer the same sentence as
        // every other switched-off app.
        'livechat'        => 'cop-live-chat',
        // Web push notifications belong to the portal itself (reminders
        // from several apps use them). Whether push is on at all is its own
        // setting, `push.enabled`, tested by the handlers.
        'push'            => null,
        // Guided tours are part of the portal's own interface, shown on
        // pages of every app.
        'tours'           => null,
        // Accounts belong to the portal, not to an app. These endpoints are
        // for administrators only and each has its own per-endpoint switch
        // (two of the three are seeded off).
        'users'           => null,
        // ⛔ Exactly THREE folders belong to no app: push, tours and users.
        //    `translation` was a fourth until D-075 (see its line above), which
        //    rules out adding it back here. `tools/app-switch-selftest.php`
        //    fails if the list of nulls is ever anything but those three.
    ];

    /**
     * 🧭 Pages that belong to an app but do NOT sit under its address (#478).
     *
     * appForRoute() finds a page's app by the start of its address:
     * `/calendar/…` belongs to Calendar. These pages live in an app's
     * folder but have an address of their own, so that test missed them
     * and they kept working with the app switched off. The key is the
     * address exactly as seeded in tblRoutes; the value is the app's slug.
     * appForRoute() looks here only when no app's own address matches.
     *
     * `unsubscribe` IS DELIBERATELY NOT LISTED, although its page lives in
     * the Newsletter app's folder. Somebody who is already receiving mail
     * must always be able to stop it, whatever the Newsletter switch says
     * (decision 3 of the roll-out plan, 11 October 2026, built as
     * recommended). `tools/app-switch-selftest.php` fails if it is ever
     * added.
     *
     * `visit` (the public "I'm new" form) is listed, and its page still
     * tests its own setting, `visitors.public_capture_enabled`, as well.
     *
     * @var array<string, string>
     */
    public const ROUTES_OUTSIDE_PREFIX = [
        'attend'                => 'calendar',   // the check-in page for somebody not signed in
        'attend/save'           => 'calendar',   // … and the handler its form posts to
        'calendar.ics'          => 'calendar',   // the calendar feed other programs subscribe to
        'account/calendar-feed' => 'calendar',   // the page that hands a member their feed link
        'recordings.rss'        => 'recordings', // the recordings feed
        'rota.ics'              => 'rota',       // a member's own duties as a calendar file
        'visit'                 => 'visitors',   // the public "I'm new" form
        // A member's own Microsoft Teams connection lives on their account
        // page, not under the Teams app's admin address. The two calendar
        // buttons (`calendar/teams-create`, `calendar/teams-remove`) are NOT
        // listed: their address starts `calendar/`, which the prefix test
        // gives to Calendar first, so each handler tests `teams.enabled` itself.
        'account/integrations/teams'            => 'teams',
        'account/integrations/teams/connect'    => 'teams',
        'account/integrations/teams/callback'   => 'teams',
        'account/integrations/teams/disconnect' => 'teams',
    ];

    /**
     * Pages that decide their OWN organisation and so ask its switch
     * THEMSELVES, with isEnabledForSite(). Router::dispatch() does not apply
     * its usual switch test to them.
     *
     * WHY (#493 P2b, round 1 of the check). The router's test reads the
     * organisation the ADDRESS resolves to, and a signed-out visitor always
     * resolves to the default organisation. The noticeboard's foyer screen is
     * always signed out and takes its organisation from the secret in its
     * address, so the router's test asked the wrong organisation: a screen
     * kept playing after its own organisation switched the noticeboard off,
     * and every screen stopped when the DEFAULT organisation did.
     *
     * A page listed here MUST call isEnabledForSite() for the organisation it
     * decided, before it shows anything; section S of
     * tools/public-website-tick-selftest.php drives that for the foyer (S11)
     * and plants each half out (P60, P61). The rota duties calendar does it
     * inside RotaFeed::resolve() (tools/rota-feed-selftest.php, section I).
     *
     * @var array<string, string>
     */
    public const ROUTES_JUDGING_THEIR_OWN_ORGANISATION = [
        'noticeboard/foyer' => 'noticeboard', // the foyer screen: its organisation is the one its secret names
        'rota.ics'          => 'rota',        // a member's duties calendar: its organisation is the one its secret names (RotaFeed::resolve() asks the switch)
    ];

    /** @var array<string, array<string, mixed>>|null Cached registry */
    private static ?array $registry = null;

    /**
     * @var bool True while all() is part way through reading the definition
     *      files. A call to all() that arrives during that time is answered
     *      without reading them again — see the note inside all().
     */
    private static bool $loading = false;

    /**
     * @var array<string, mixed> What each definition file returned, keyed by
     *      the file's full path, kept for the rest of the request. A file that
     *      failed to load is kept as null. Deliberately NOT emptied by
     *      invalidate() — see the note inside all() for why.
     */
    private static array $fileResults = [];

    /**
     * Return every registered app's metadata, keyed by slug.
     *
     * -------------------------------------------------------------------------
     * ONE BAD FILE USED TO TAKE THE WHOLE PORTAL DOWN
     * -------------------------------------------------------------------------
     * This reads every file in web/_core/apps/ in a loop. Until now the read
     * was a bare `require`, with nothing around it. A single one of those files
     * with a typo in it — a missing bracket, a half-finished edit, a file that
     * arrived truncated over a slow connection — stopped PHP dead.
     *
     * And it stopped it EVERYWHERE, because this list is consulted on nearly
     * every page: the router checks whether the owning app is switched on, the
     * dashboard draws a card per app, the menu is built from it. So one broken
     * file meant every page of the portal failed, for everybody.
     *
     * Worst of all, it included the page an administrator would go to in order
     * to fix it. There was no way back except editing files on the server by
     * hand.
     *
     * Now a file that cannot be read is skipped and the others carry on
     * working. The app in the broken file simply does not appear, and the
     * administrator sees one app missing from /admin/apps rather than a
     * portal that will not load at all.
     *
     * WHAT "DOES NOT APPEAR" MEANS, PLACE BY PLACE (corrected 12 October
     * 2026; this comment used to say such an app is "treated as switched
     * off", which is true of only three of the four):
     *   - the menu, the dashboard and the data endpoints (`/api/...`) treat
     *     it as switched off: isEnabled() answers false for an app that is
     *     not in the list;
     *   - its PAGES are the opposite. They stay reachable, WHATEVER its
     *     on/off switch says. Router::dispatch() asks appForRoute() which
     *     app owns an address, and the answer comes from each app's `route`
     *     line, which lives in the very file that could not be read. So the
     *     registry no longer knows those addresses belonged to an app at
     *     all, appForRoute() answers "no owning app", and the router lets
     *     every such address through as an ordinary page.
     * So a broken definition file is NOT a safe way to switch an app off,
     * and an app an organisation has switched off has its pages back for as
     * long as its definition file stays broken. Each page still makes its
     * own sign-in and rights tests; only the on/off gate is lost. Whether
     * pages should be refused instead is an open question for the owner,
     * not something this method decides.
     *
     * What this CANNOT do: it cannot rescue a file that breaks PHP before the
     * loop starts, and it cannot tell a deliberately removed app from a broken
     * one. That is why the failure is written to the error log as well —
     * silence would just move the puzzle somewhere else.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        if (self::$registry !== null) {
            return self::$registry;
        }

        // 🔁 A call that arrives WHILE the files below are still being read.
        //
        //    WHAT WAS WRONG: nothing is cached until every file has been read.
        //    So a definition file that itself asked for the app list — directly,
        //    or through something it calls — started the whole read again from
        //    the top, which reached the same file again, which asked again, and
        //    so on until PHP ran out of memory and the page died.
        //
        //    WHAT IT RETURNS NOW: an EMPTY list, straight away, and that empty
        //    list is NOT remembered. The outer call carries on, finishes, and
        //    caches the full list as normal, so every later caller sees every
        //    app.
        //
        //    Why empty, rather than "whatever has been read so far": a
        //    half-built list depends on the alphabetical order of the file
        //    names, so the same code would see different apps depending on what
        //    its own file happens to be called. Empty is the same every time,
        //    and isEnabled() reads a missing app as switched off (it returns
        //    false for it).
        //
        //    One consumer reads it the OTHER way: appForRoute() treats "no
        //    owning app" as "not an app, so always allowed", which is what
        //    the router uses for pages (see "WHAT DOES NOT APPEAR MEANS" in
        //    this method's own comment). Code running inside a definition
        //    file must therefore not use appForRoute() to make an access
        //    decision. Nothing does today; the router only calls it long
        //    after loading has finished.
        if (self::$loading === true) {
            return [];
        }

        $dir = PORTAL_CORE . DIRECTORY_SEPARATOR . 'apps';
        $registry = [];

        // 📝 Failures are collected here and reported only AFTER the cache
        //    below has been filled in. Reporting inside the loop would call
        //    the logger while this list is still half built, and the logger
        //    reaches other parts of the framework — if any of those ever asked
        //    for the app list, it would call back into this function, which
        //    would start the loop again, for ever. Collecting first removes
        //    that possibility rather than relying on nobody ever adding such a
        //    call.
        $failures = [];

        self::$loading = true;
        try {
            if (is_dir($dir) === true) {
                foreach ((array) glob($dir . DIRECTORY_SEPARATOR . '*.php') as $file) {
                    $path = (string) $file;

                    // 📦 Each file is read at most ONCE per request, and what it
                    //    gave back is kept.
                    //
                    //    WHAT WAS WRONG: invalidate() empties the cached list so
                    //    the next call rebuilds it (it is used after an app is
                    //    switched on or off). The rebuild used to `require`
                    //    every file again. A definition file that declares a
                    //    function or a class alongside its array then declared
                    //    it a second time, and PHP stops dead on that ("Cannot
                    //    redeclare") — it is not an error that can be caught
                    //    and skipped.
                    //
                    //    Why not simply require_once, which never reads a file
                    //    twice: the second time it does not give back the
                    //    file's array, it gives back `true`, meaning "already
                    //    done". Every app would then fail the is_array() test
                    //    below and silently vanish from the list after the
                    //    first invalidate().
                    //
                    //    What this means in practice: an edit to a definition
                    //    file is not seen until the next request (nothing edits
                    //    them part way through one). A file that is NEW since
                    //    the last read is picked up, because the folder is
                    //    listed again every time. A file that failed is kept as
                    //    null, so it is skipped without being read, or
                    //    reported, a second time.
                    if (array_key_exists($path, self::$fileResults) === false) {
                        try {
                            self::$fileResults[$path] = require $path;
                        } catch (\Throwable $problem) {
                            // 🛟 Skip this one file and keep going. \Throwable
                            //    catches both ordinary exceptions and the errors
                            //    PHP raises for things like a call to a function
                            //    that does not exist, which is what a
                            //    half-finished app file usually produces.
                            self::$fileResults[$path] = null;
                            $failures[] = [
                                'file'    => basename($path),
                                'message' => $problem->getMessage(),
                            ];
                        }
                    }
                    $meta = self::$fileResults[$path];

                    if (is_array($meta) === false || isset($meta['slug']) === false) {
                        continue;
                    }
                    $slug = (string) $meta['slug'];
                    // 🛡️ Apply defaults so consumers can rely on every key existing.
                    $registry[$slug] = $meta + [
                        'name'        => ucfirst($slug),
                        'description' => '',
                        'icon'        => 'fa-solid fa-cube',
                        'color'       => '#5e6ad2',
                        'category'    => 'other',
                        'industries'  => [],
                        'route'       => $slug,
                        'settingKey'  => $slug . '.enabled',
                        'requires'    => [],
                        'version'     => '1.0.0',
                        'isCore'      => false,
                        'comingSoon'  => false,
                    ];
                }
            }
            ksort($registry);
            self::$registry = $registry;
        } finally {
            // Always cleared, even if something unexpected is thrown part way
            // through, so one bad moment cannot leave every later call in this
            // request answered with an empty list.
            self::$loading = false;
        }

        // 🚨 Now that the list is safely cached, say what went wrong. Both
        //    routes are used on purpose: the portal's own error log is where an
        //    administrator will look, and PHP's error log is the one that still
        //    works when the database does not — which is exactly the kind of
        //    morning on which this happens.
        foreach ($failures as $failure) {
            error_log(
                'AppRegistry: skipped unreadable app definition '
                . $failure['file'] . ' — ' . $failure['message']
            );
            try {
                Logger::errorPlatform(
                    'PHP',
                    'Error',
                    'AppRegistryFileFailed',
                    'An app definition file could not be read: ' . $failure['file'],
                    'The app in this file is being treated as switched off so the rest '
                    . 'of the portal keeps working. Fix the file in web/_core/apps/ and '
                    . 'the app comes back on its own. Reported problem: '
                    . $failure['message']
                );
            } catch (\Throwable $ignored) {
                // Logging needs a database. Very early in a request, or during
                // a database outage, it will not be there — and a logger that
                // brings down the thing it is reporting on is worse than no
                // logger. The error_log() line above has already recorded it.
                error_log('AppRegistry: could not record the above in the portal error log: ' . $ignored->getMessage());
            }
        }

        return $registry;
    }

    /**
     * May the person looking be OFFERED this app — a menu entry or a dashboard
     * card?
     *
     * The top bar (templates/nav.php) and the dashboard cards both ask this.
     * They used to hold their own copies of the first two tests, and neither
     * had the last two, so every member was offered Invitations and Children's
     * Ministry and was refused when they pressed either.
     *
     * This decides what is DRAWN and nothing else. Every page keeps its own
     * gate; saying yes here opens nothing.
     *
     * WHAT IT DOES NOT KNOW: an app whose own page is gated by something not
     * listed below is still offered to everybody (Pastoral Care is one: its
     * page needs a capability and the app ships switched off for that reason).
     * A new gate on an app's front page belongs here too.
     *
     * @param string $key   The app's slug.
     * @param string $route The address its link would go to.
     */
    public static function mayOpen(string $key, string $route): bool
    {
        // ⛪ D-298: the members' page is offered only when it would answer, for
        //    administrators too (withheld, or not a church, means no menu line).
        //    Above the administrators' early yes on purpose.
        if ($key === 'our-place') {
            return ChurchList::memberPage(App::db(), Site::id()) !== null;
        }
        if (App::isAdmin() === true) {
            return true;
        }
        // An app whose front page is under admin/ is an administrator's (#569).
        if (str_starts_with($route, 'admin/') === true) {
            return false;
        }

        return match ($key) {
            // Front pages that answer administrators only.
            'invites', 'newsletter', 'offboarding', 'payments' => false,
            'visitors' => App::can(Capabilities::VISITORS_FOLLOW_UP),
            'kids'     => App::can(Capabilities::KIDS_CHECKIN),
            // 📚 The API documentation: only those who may open it (D-250), so
            //    the menu and the dashboard never offer a page that would 404.
            'api-docs' => App::can(Capabilities::API_DOCS),
            default    => true,
        };
    }

    /**
     * Is the app with the given slug enabled?
     * Core apps are always enabled. Non-core apps respect their settingKey.
     */
    public static function isEnabled(string $slug): bool
    {
        $all = self::all();
        if (isset($all[$slug]) === false) {
            return false;
        }
        $meta = $all[$slug];
        if (($meta['isCore'] ?? false) === true) {
            return true;
        }
        // 🚧 An app marked "coming soon" has no working pages yet, so it is
        //    off whatever a stored setting says (a row left by hand, or a
        //    restore, must not open a door onto nothing).
        if (($meta['comingSoon'] ?? false) === true) {
            return false;
        }
        // 🪞 Setting lookup honours the dot-notation path stored in
        //    `settingKey` — e.g. 'rota.enabled' → $SETTINGS['rota']['enabled'].
        $keyPath = explode('.', (string) $meta['settingKey']);
        $value   = App::settings();
        foreach ($keyPath as $part) {
            if (is_array($value) === false || isset($value[$part]) === false) {
                return false;
            }
            $value = $value[$part];
        }
        return (string) $value === '1' || (string) $value === 'true';
    }

    /**
     * Is the app switched on FOR ONE NAMED ORGANISATION? (#478)
     *
     * isEnabled() above reads the settings that were loaded for the
     * organisation the ADDRESS points at. That is right for a signed-in
     * person. An API key is different: it belongs to its own organisation,
     * whatever address it is sent to, and the handler then answers with
     * that organisation's data. So for a key the switch that counts is the
     * key's organisation's. Reading the address's settings instead would
     * let a key reach an app its own organisation had switched off, simply
     * by being sent to another organisation's address.
     *
     * This is the same reasoning, and the same lookup
     * (App::settingForSite(): the organisation's own value, else the
     * portal-wide one), as ApiRouter::resolveEnabledFlag() uses for the
     * per-endpoint switch.
     *
     * An app that is not registered reads as off, as in isEnabled(). A
     * core app is always on.
     *
     * @param string $slug   The app's slug.
     * @param int    $siteId The organisation to ask about.
     *
     * @return bool
     */
    public static function isEnabledForSite(string $slug, int $siteId): bool
    {
        $all = self::all();
        if (isset($all[$slug]) === false) {
            return false;
        }
        if (($all[$slug]['isCore'] ?? false) === true) {
            return true;
        }
        if (($all[$slug]['comingSoon'] ?? false) === true) {
            return false;
        }
        $value = App::settingForSite((string) $all[$slug]['settingKey'], $siteId);

        return $value === '1' || $value === 'true';
    }

    /**
     * Return only enabled apps.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function enabled(): array
    {
        return array_filter(
            self::all(),
            static fn (array $meta): bool => self::isEnabled((string) $meta['slug'])
        );
    }

    /**
     * Filter by industry. If the org's `portal.industry` is set and the
     * app's `industries` list is non-empty, the app must include that
     * industry to be visible. If either is empty, the app is shown.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function visibleForIndustry(): array
    {
        $orgIndustry = (string) (App::settings()['portal']['industry'] ?? '');
        if ($orgIndustry === '') {
            return self::all();
        }
        return array_filter(
            self::all(),
            static function (array $meta) use ($orgIndustry): bool {
                $industries = (array) ($meta['industries'] ?? []);
                if (count($industries) === 0) {
                    return true;
                }
                return in_array($orgIndustry, $industries, true);
            }
        );
    }

    /**
     * Resolve the owning app for a route. Returns the app metadata, or null
     * if the route doesn't belong to any registered app (assumed core / always
     * allowed in that case).
     *
     * Match strategy: the longest registered `route` prefix that the request
     * path starts with wins (so `prayer-requests` beats `prayer`).
     *
     * When no app's own address matches, the hand-written list
     * ROUTES_OUTSIDE_PREFIX is consulted (#478): a few pages live in an
     * app's folder under an address of their own, and used to count as
     * "no app, always allowed". An address that names an app there which is
     * not registered also comes back as null: the same answer as before
     * #478 for that page, rather than a new refusal nobody asked for.
     */
    public static function appForRoute(string $routeKey): ?array
    {
        $routeKey = ltrim($routeKey, '/');
        $all = self::all();
        $bestMatch = null;
        $bestLen = -1;
        foreach ($all as $meta) {
            $prefix = ltrim((string) $meta['route'], '/');
            if ($prefix === '') {
                continue;
            }
            if ($routeKey === $prefix || str_starts_with($routeKey, $prefix . '/')) {
                if (strlen($prefix) > $bestLen) {
                    $bestMatch = $meta;
                    $bestLen   = strlen($prefix);
                }
            }
        }
        if ($bestMatch === null && isset(self::ROUTES_OUTSIDE_PREFIX[$routeKey]) === true) {
            $bestMatch = $all[self::ROUTES_OUTSIDE_PREFIX[$routeKey]] ?? null;
        }
        return $bestMatch;
    }

    /**
     * Reset the in-memory cache. Used after enabling/disabling so the next
     * request picks up the new state without a full reload.
     */
    public static function invalidate(): void
    {
        self::$registry = null;
    }
}
