<?php
// Path: _core/OutsideServices.php
/**
 * -----------------------------------------------------------------------------
 * What a member's browser may tell an OUTSIDE COMPANY about them 🛂 (#778)
 * -----------------------------------------------------------------------------
 * Some pictures on a page are not fetched from this portal but from another
 * company's servers. Fetching one tells that company something about a member:
 *
 *   - a GRAVATAR picture is asked for at an address built from a scramble of
 *     the member's e-mail address. It is NOT anonymous: Gravatar's whole
 *     business is matching that scramble to a person, so the company learns who
 *     is looking, from which internet address, on what browser, and when;
 *   - the PHOTO A SIGN-IN PROVIDER supplied (Google's `picture`) is an address
 *     on that provider's servers that is unique to the person;
 *   - a MAP AROUND A MEMBER'S HOME (the member directory) asks OpenStreetMap for
 *     the map squares around where that member lives, together with the
 *     internet address of whoever is looking;
 *   - a MAP OF WHERE A SMALL GROUP MEETS (#809). A small group very often
 *     meets in somebody's home, so the owner decided (D-120) that this map is
 *     the HOST'S HOME on the same terms as the one above, and (D-124) that the
 *     host is a member NAMED for each place, whose agreement alone counts. See
 *     `allowsMeetingPlaceMap()`.
 *
 * Until #778 nothing let anybody switch any of these off.
 *
 * THE RULE (the owner, 5 November 2026 — D-058; maps added by D-072)
 * -----------------------------------------------------------------------------
 * The answer for a member is the STRICTEST of:
 *   1. the INSTALLATION's setting (what is allowed at all, and the default);
 *   2. EVERY ORGANISATION the member belongs to — not only the one whose page
 *      is open. A member reading organisation A's page is still a member of
 *      organisation B, and B's refusal is about THEM, not about A's content.
 *      Resolving this from the open organisation alone would quietly leak for
 *      exactly the people most likely to object;
 *   3. the member's OWN choice, which may tighten and never loosen.
 * An organisation may tighten the installation and never loosen it; the two
 * administrators may be different parties (D-013's rule for limits, applied to
 * a permission).
 *
 * Each level holds one of three values, in order of strictness:
 *     no   not allowed at all
 *     off  allowed, but OFF until a member switches it on for themselves
 *     on   allowed, and ON until a member switches it off
 * ANYTHING ELSE — empty, misspelt, missing, or a value that could not be read —
 * counts as `no`. A privacy permission that cannot be read must never read as
 * granted; the recoverable direction is the one that shows a silhouette.
 * "Default" follows the strictest level too: an organisation cannot make a
 * service ON by default when the installation ships it OFF.
 *
 * MAPS ARE NEVER ON BY DEFAULT (D-072). For `memberMap` a level may say only
 * `no` or `off`: a member's map appears only once THAT member has switched it
 * on. The pages do not offer `on`, both writers refuse it, and the reader
 * (`decide()`, through `capFor()`) reads a stored `on` as `off`. The pure
 * `effectiveFrom()` below knows nothing of services; `decide()` caps first.
 *
 * THE ONE SERVICE WITH TWO PEOPLE IN IT: MAPS (D-072)
 * -----------------------------------------------------------------------------
 * A map of member X's home, looked at by member Y, involves both of them: X's
 * home is what is sent, Y's internet address is who it is sent with. The
 * owner's words: "a member's map appears only when that member has switched it
 * on and the viewer has not switched it off". So for a person OTHER than the
 * viewer this class asks two DIFFERENT questions:
 *     the person shown — does the ordinary rule above say YES for them?
 *     the person looking — is it allowed for them at all, and have they NOT
 *                          switched it off?
 * The second is deliberately weaker than the first, because that is what the
 * decision says; a viewer who never opened their own page does not stop other
 * members' maps. `allows()` with a subject is the ONE place both are asked.
 *
 * WHAT IS THE ONE PLACE
 * -----------------------------------------------------------------------------
 * This class is the ONLY place the answer is worked out, and the ONLY file
 * under `web/` allowed to hold the Gravatar or Google-photo host names in code
 * (`tools/audit-checks/check_outside_services_gated.py` fails otherwise). An
 * outside address is BUILT here, after the decision, so it cannot exist
 * without one: `gravatarUrlIfAllowed()` and `providerPhotoIfAllowed()` answer
 * null rather than an address when the answer is no. The page rule's
 * `img-src` is widened from `cspImgSources()` alone, as a second defence.
 *
 * WHY `$SETTINGS` IS NEVER READ HERE
 * -----------------------------------------------------------------------------
 * `$SETTINGS` holds the OPEN organisation's values merged over the
 * installation's. It cannot answer point 2 (it knows nothing of the member's
 * other organisations) and it cannot tell "the organisation chose off" from
 * "the installation says off" (#674, #677). So the installation's value comes
 * from `InstallationSettings::layer()` and every organisation's from its OWN
 * row, read in one statement.
 *
 * WHAT THIS CANNOT DO, said plainly
 * -----------------------------------------------------------------------------
 *   - It DECIDES for the three services listed in SERVICES and nothing else.
 *     The other outside companies a page can reach -- what3words, the address
 *     look-up, videos and designs shown inside a page, the shared code
 *     libraries, the robot check on forms, maps of buildings and error
 *     monitoring -- are NAMED in `NAMED` below, and the companies an
 *     organisation may use to do a job for it in `USED_BY_ORGANISATION`
 *     (D-195). Both are listed on both privacy pages, but nothing switches
 *     them off yet. That is the owner's decision D-158 (12 November 2026):
 *     name them truthfully before the first install, put them under the three
 *     levels after it (#808). `NAMED` decides NOTHING; never read it as a
 *     permission.
 *   - It cannot stop a member's browser fetching something the member typed
 *     into a page themselves; it decides only what the PORTAL asks for.
 *   - The writers' checks give an honest refusal; the READER is the enforcement.
 *     A row written by hand in SQL, or brought back by a restore, is still held
 *     to the strictest level when the answer is worked out.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/778
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class OutsideServices
{
    // 📋 =========================================================================
    // The services
    // ===========================================================================

    /** Profile pictures from Gravatar. */
    public const GRAVATAR = 'gravatar';

    /** The photo a sign-in provider (Google) supplied, left on its servers. */
    public const PROVIDER_PHOTO = 'providerPhoto';

    /** A map around a member's home, on the member directory (D-072). */
    public const MEMBER_MAP = 'memberMap';

    /** The three values a level may hold, strictest first. */
    public const NO  = 'no';
    public const OFF = 'off';
    public const ON  = 'on';

    /** An organisation's "follow the installation": its own row is removed. */
    public const INHERIT = 'inherit';

    /** A member's "follow my organisations": their own row is removed. */
    public const FOLLOW = 'follow';

    /**
     * A member's "keep my earlier choice": leave this service alone. Offered
     * (and selected) only where a choice is stored but the service is not
     * allowed now, so an untouched Save cannot change a recorded choice.
     */
    public const KEEP = 'keep';

    /**
     * Everything the portal says about each service, in ONE place.
     *
     *   setting     the settings key, at the installation and per organisation
     *   name        what the service is called on the pages
     *   company     who receives the request
     *   sends       one plain sentence of what is sent
     *   imgSources  the page-rule sources a page needs to show it, and NOTHING
     *               wider. Gravatar is one exact host. The sign-in photo is
     *               Google's picture host family, because a provider chooses
     *               which of its machines serves a given photo. The map is
     *               OpenStreetMap's tile host family, for the same reason.
     *   maxLevel    the most permissive value ANY level may hold for it: `on`
     *               for the two pictures, `off` for maps (D-072 rules out a map
     *               that is on before its member has switched it on).
     *
     * ⚠️ ADDING A SERVICE HERE IS NOT ENOUGH. It also needs its setting seeded
     *    in `full_schema.sql` AND a migration, and the place that DRAWS it must
     *    ask this class before it builds the address. The audit check names the
     *    hosts it guards; add the new host there too.
     *
     * @var array<string, array{setting:string, name:string, company:string, sends:string, imgSources:list<string>, maxLevel:string}>
     */
    public const SERVICES = [
        self::GRAVATAR => [
            'setting'    => 'privacy.outside.gravatar',
            'name'       => 'Profile pictures from Gravatar',
            'company'    => 'Gravatar (run by Automattic)',
            'sends'      => 'A scramble of the e-mail address of the member whose picture is shown, which Gravatar '
                          . 'can match to that member, with the internet address and browser of whoever is looking, '
                          . 'this portal\'s web address and the time, every time a page shows that picture. A member\'s picture is fetched for somebody '
                          . 'else only when that member allows it and the person looking has not switched it off.',
            'imgSources' => ['https://www.gravatar.com'],
            'maxLevel'   => self::ON,
        ],
        self::PROVIDER_PHOTO => [
            'setting'    => 'privacy.outside.providerPhoto',
            'name'       => 'Your photo from the account you sign in with',
            'company'    => 'Google (the photo stays on its servers)',
            'sends'      => 'An address on Google\'s servers that belongs to the shown member\'s photo alone, with the '
                          . 'internet address and browser of whoever is looking, this portal\'s web address and the time, '
                          . 'every time a page shows that picture. A member\'s photo is fetched for somebody else only when that member allows '
                          . 'it and the person looking has not switched it off.',
            'imgSources' => ['https://*.googleusercontent.com'],
            'maxLevel'   => self::ON,
        ],
        self::MEMBER_MAP => [
            'setting'    => 'privacy.outside.memberMap',
            // 🗺️ #809, D-120: the same setting governs a map of where a small
            //    group meets, because the owner decided that place is to be
            //    treated as the host's home. The words say so, because a choice
            //    made on a page that described only the directory would not be
            //    an informed one.
            'name'       => 'Maps around a member\'s home, and of where a small group meets',
            'company'    => 'OpenStreetMap',
            'sends'      => 'Which map squares to draw, which tells OpenStreetMap roughly where the member lives '
                          . '(to about 110 metres), or exactly where a small group meets, together with the '
                          . 'internet address and browser of whoever is looking and this portal\'s web address. A map of a member\'s home is shown only when '
                          . 'BOTH the member shown and the person looking allow it; a map of a group\'s meeting '
                          . 'place only when that place\'s named host agreed to it, or it is marked as not '
                          . 'anybody\'s home, and the person looking allows it.',
            'imgSources' => ['https://*.tile.openstreetmap.org'],
            // 🗺️ NEVER ON BY DEFAULT (D-072): "a member's map appears only when
            //    THAT member has switched it on". So no level may say "on until a
            //    member switches it off" — the pages do not offer it, both writers
            //    refuse it, and the reader reads a stored "on" (hand-written, or
            //    brought back by a restore) as "off". See capFor().
            'maxLevel'   => self::OFF,
        ],
    ];

    /**
     * The outside companies a page can reach that are NOT yet decided here
     * (#808, the owner's decision D-158: "name them now, gate later").
     *
     * Each is listed on the two privacy pages, through
     * `templates/outside-services-notice.php`, which prints these words and
     * nothing else -- so this constant is the ONE place they are written. It
     * decides NOTHING: no page asks it whether something may be sent, and no
     * page may, because the answer today is always "yes, if it is set up".
     * Putting each under the installation, organisation and member levels is
     * the work D-158 moves to after the first install (#1085).
     *
     *   name       what the service is called on the privacy pages
     *   companies  who receives the request
     *   from       WHO contacts the company: `browser` (the reader's own browser,
     *              so the company learns their internet address and browser),
     *              `server` (this portal's own server only, so it does not,
     *              unless `sends` says the address is passed on), or `both`.
     *              The notice prints it, and the hard gate refuses a `server`
     *              company's host in a place a browser loads by itself.
     *   when       when it happens, and whether somebody has to set it up first
     *   sends      what the company receives, in plain words
     *   why        why the portal uses it
     *   hosts      the internet names of the company's machines as they are
     *              WRITTEN in the portal's code. This is the list the hard gate
     *              `tools/audit-checks/check_outside_hosts_named.py` reads: a
     *              host found in code must be here, in SERVICES above, in
     *              USED_BY_ORGANISATION below, or in that check's own list of
     *              hosts that send nobody's details; and a host listed here
     *              that no code outside this file names any more fails too.
     *              A host written with a leading dot stands for that name and
     *              every name ending in it. Error monitoring has none: the
     *              administrator types the monitor's address in.
     *
     * NEVER STATE WHAT A COMPANY DOES WITH WHAT IT RECEIVES (cookies, tracking,
     * recognising somebody) unless this code does it or the company's own
     * documentation says so, and then say it is the company's. The first
     * version asserted reCAPTCHA's cookies and Facebook's recognising people
     * from general knowledge, on a page whose own Cookies section said the
     * opposite (#808, round 1).
     *
     * The words were checked against the code on 16 November 2026: Asset.php
     * (the libraries, on every page), header.php's page rule, Captcha.php
     * (postVerify() sends `remoteip`), VideoEmbed.php, Livestream.php, the
     * noticeboard page, What3Words.php's request() and its callers,
     * Geocoder.php's google() and nominatim() (Google falls back to
     * OpenStreetMap), ErrorMonitor.php's buildPayload() (no internet address),
     * and the three building-map pages (calendar/event.php, venues/venue.php,
     * admin/settings/organisation/index.php). When one of those changes what it
     * sends, change the words here in the same commit.
     *
     * @var array<string, array{name:string, companies:string, from:string, when:string, sends:string, why:string, hosts:list<string>}>
     */
    public const NAMED = [
        'what3words' => [
            'name'      => 'what3words addresses',
            'companies' => 'what3words',
            'from'      => 'server',
            'when'      => 'Only if this portal has been set up with a what3words account. It happens when somebody types '
                         . 'a what3words address (three words that name one 3-metre square anywhere in the world) into a '
                         . 'form, while they type it and when they save it, for example on your own directory profile.',
            'sends'     => 'The three words typed. While you are still typing it receives the letters typed so far, and '
                         . 'the map position already on the form (if there is one) so that its suggestions are near it. '
                         . 'For a home, the three words name the home itself.',
            'why'       => 'To turn the three words into a position on a map, and to suggest the right words as you type.',
            'hosts'     => ['api.what3words.com'],
        ],
        'addressLookup' => [
            'name'      => 'Looking up an address on a map',
            'companies' => 'Google (Google Maps), or OpenStreetMap (its look-up service, called Nominatim). When the '
                         . 'portal is set up to use Google and Google cannot answer, it asks OpenStreetMap as well.',
            'from'      => 'server',
            'when'      => 'When somebody presses the button to find an address on the map, and when a form that is '
                         . 'set up to do it by itself is saved -- for example a small group\'s meeting place or a venue '
                         . '-- unless the answer for that address is already remembered.',
            'sends'     => 'The address that was typed and, where the form has one, its country. Every request to '
                         . 'OpenStreetMap also carries this portal\'s privacy contact e-mail address (or, if none is '
                         . 'set, the address the portal sends e-mail from), as OpenStreetMap asks: the organisation\'s '
                         . 'address, not yours. The answer is remembered for a while; for a home that is personal data, '
                         . 'described above.',
            'why'       => 'To find where the address is, so that a map can be drawn or directions given.',
            'hosts'     => ['maps.googleapis.com', 'nominatim.openstreetmap.org'],
        ],
        'addressSuggest' => [
            'name'      => 'Suggesting addresses while you type',
            'companies' => 'Photon (a look-up service run by komoot that uses OpenStreetMap data)',
            'from'      => 'server',
            'when'      => 'Unless a global administrator has switched address suggestions off. It happens while '
                         . 'somebody types an address into a form that has an address box, after the first few '
                         . 'letters, and the portal itself makes the request.',
            'sends'     => 'The letters of the address typed so far and, where the form has one, its country. The '
                         . 'request also carries this portal\'s privacy contact e-mail address (or, if none is set, '
                         . 'the address the portal sends e-mail from). Half-typed home addresses are sent too, '
                         . 'because the portal cannot tell a home from a public place until the form is saved. The '
                         . 'portal keeps nothing of what was typed.',
            'why'       => 'To offer matching addresses so they do not have to be typed in full.',
            'hosts'     => ['photon.komoot.io'],
        ],
        'placeMaps' => [
            'name'      => 'Maps of venues and of where events are held',
            'companies' => 'OpenStreetMap',
            'from'      => 'browser',
            'when'      => 'When you open a page that shows a map of a venue, of a place an event is held, or (for '
                         . 'this organisation\'s administrators) of the organisation\'s own address. A venue and the '
                         . 'organisation\'s address are buildings and their maps are drawn whenever the portal knows '
                         . 'the position, whatever anybody\'s maps choice says. A map of where an event is held is '
                         . 'drawn only when whoever set the event marked the place as not anybody\'s home, and only '
                         . 'if maps are allowed for the person looking: the installation, the organisation and, when '
                         . 'you are signed in, your own choice on Account, Outside services. An event page can be '
                         . 'open to visitors who have not signed in. A place not marked is treated as somebody\'s '
                         . 'home and gets no map.',
            'sends'     => 'Which map squares to draw, which tells OpenStreetMap the area around the place, together '
                         . 'with your internet address, your browser and this portal\'s web address.',
            'why'       => 'To show where the place is.',
            'hosts'     => ['.tile.openstreetmap.org'],
        ],
        // 📍 D-284: a board manager's "View this place on a map" link beside where a member's suggested video was
        //    filmed (noticeboard/manage/suggestions.php). Nothing is loaded when the page is drawn: it is a plain
        //    link, so OpenStreetMap hears from the manager's browser ONLY if the manager clicks it. The place is
        //    where a member filmed, which may be their home, so the coordinates ARE somebody's details.
        'videoPlaceLink' => [
            'name'      => 'A link to see where a suggested video was filmed',
            'companies' => 'OpenStreetMap',
            'from'      => 'browser',
            'when'      => 'Only when a manager of a noticeboard presses "View this place on a map" beside a video a '
                         . 'member suggested that holds a filming location. Nothing is loaded from OpenStreetMap when '
                         . 'the page is drawn, and the link is left out where maps are not allowed for that manager: '
                         . 'the installation, the organisation and the manager\'s own choice on Account, Outside services.',
            'sends'     => 'The latitude and longitude the video says it was filmed at, written into the address the '
                         . 'manager\'s browser opens, together with the manager\'s internet address and browser. '
                         . 'The member\'s name is not sent.',
            'why'       => 'So a manager can see where a video was filmed before deciding whether to make it public.',
            'hosts'     => ['www.openstreetmap.org'],
        ],
        // 🔗 Files linked into Documents from OneDrive, SharePoint or Google Drive. Checked against
        //    LinkedFiles.php, documents/link/*.php, account/integrations/files-*.php and the picker script
        //    on 17 December 2026. `from` is `both`: the administrator's BROWSER goes to the company's sign-in
        //    page, and (Google) loads Google's picker; the SERVER asks Microsoft Graph and Google Drive.
        //    A member opening a linked file is sent by their own browser to the company's address for it.
        'linkedFiles' => [
            'name'      => 'Files linked into Documents from OneDrive, SharePoint or Google Drive',
            'companies' => 'Microsoft (its sign-in service, and Microsoft Graph, which holds OneDrive and SharePoint files) or '
                         . 'Google (its sign-in service, Google Drive, and Google\'s file picker).',
            'from'      => 'both',
            'when'      => 'Only if a global administrator has switched this on and set it up. It happens when an administrator '
                         . 'connects their own account, when they choose a file to link, and when they ask for who can open a '
                         . 'linked file to be checked again. A member who simply opens a linked file is sent by their browser to '
                         . 'the company\'s own address for that file.',
            'sends'     => 'The company learns which of its accounts is connecting and which file is being looked at. For the '
                         . 'administrator, their browser is sent to the company\'s own sign-in page (and, for Google, loads '
                         . 'Google\'s picker), so the company receives their internet address, browser and this portal\'s web '
                         . 'address. This portal\'s server then collects from the company the account\'s name or e-mail address, '
                         . 'the file\'s name, size, type and web address, and a list of who the file is shared with. It keeps the '
                         . 'sign-in keys, encrypted, the account\'s name or e-mail address, and for each linked file its name, size, '
                         . 'type, web address and the answer to who can open it. It never copies the file\'s contents and never '
                         . 'changes who can open a file. A member who opens a linked file tells the company their internet '
                         . 'address and browser, as with any web address; whether they may open it is the company\'s decision.',
            'why'       => 'So that a document can be a link to a file that stays where its owner keeps it, instead of a copy that '
                         . 'goes out of date, and so that an administrator is warned when members may not be able to open it.',
            'hosts'     => ['login.microsoftonline.com', 'graph.microsoft.com', 'accounts.google.com', 'oauth2.googleapis.com',
                            'www.googleapis.com', 'apis.google.com', 'docs.google.com', 'www.gstatic.com',
                            // Where a stored link may point (LinkedFiles::LINK_HOSTS): a member's browser is sent there.
                            '.sharepoint.com', '.sharepoint.us', '.sharepoint.de', '.sharepoint.cn', 'onedrive.live.com',
                            // (1drv.ms, Microsoft's short-address host, is also accepted by LinkedFiles but this check's
                            //  reader does not recognise that ending as a host, so it cannot be listed here.)
                            'drive.google.com'],
        ],
        'embeddedContent' => [
            'name'      => 'Videos, designs and pictures shown inside a page',
            'companies' => 'Whichever company holds the video or design: YouTube (Google), Vimeo, Cloudflare (its '
                         . 'video service, Cloudflare Stream) or Canva. On the noticeboard, also any website a poster\'s '
                         . 'picture or video is taken from.',
            'from'      => 'browser',
            'when'      => 'When you open a page that shows one: an event\'s hub page (where its videos are kept), or '
                         . 'the noticeboard. A noticeboard notice that links to a YouTube or Vimeo video shows that '
                         . 'company\'s picture of the video on the board, and on the organisation\'s public website pages '
                         . 'if it shows its noticeboard there (so the company is contacted by everybody who sees '
                         . 'the board or that website page, whether or not they play the video), and loads its '
                         . 'player only when the notice is opened on the board. The portal\'s own server also asks Vimeo, once, for a video\'s picture '
                         . 'when such a notice is saved. The livestream page also puts the player of YouTube, Vimeo, Facebook (Meta) '
                         . 'or Twitch into the page, but the portal currently tells your browser not to load it there, '
                         . 'so nothing is fetched from that company on that page.',
            'sends'     => 'Your internet address, your browser, which video or design you are looking at, and this '
                         . 'portal\'s web address unless the page has been set to send none. The '
                         . 'video or design is drawn by that company\'s own player, from its own website, inside this '
                         . 'page, so your browser deals with that company directly, under your browser\'s own settings. '
                         . 'A YouTube video uses the address Google calls its "privacy-enhanced mode", and a Vimeo '
                         . 'video asks Vimeo not to track you. What each company does with what it receives is described in its own '
                         . 'privacy notice.',
            'why'       => 'The video or design is kept by that company, so your browser has to fetch it from there.',
            'hosts'     => ['www.youtube-nocookie.com', 'www.youtube.com', 'player.vimeo.com', 'www.facebook.com',
                            'player.twitch.tv', '.cloudflarestream.com', 'www.canva.com',
                            // A noticeboard notice's YouTube / Vimeo link (NoticeboardVideo): the page and player
                            // addresses it accepts, YouTube's picture host, and Vimeo's picture hosts and look-up.
                            'm.youtube.com', 'youtube-nocookie.com', 'i.ytimg.com',
                            'vimeo.com', 'www.vimeo.com', '.vimeocdn.com'],
        ],
        'sharedLibraries' => [
            'name'      => 'Shared code libraries',
            'companies' => 'jsDelivr, and cdnjs (which is run by Cloudflare): two services that hand out widely used code.',
            'from'      => 'browser',
            'when'      => 'On the portal\'s ordinary pages: your browser fetches the page\'s layout and icons from them, and on some '
                         . 'pages its maps. The API guide (the page describing how other programs can talk '
                         . 'to the portal) does too, unless this portal is set to use its own copy.',
            'sends'     => 'Your internet address, your browser, and this portal\'s web address. Nothing you type is sent.',
            'why'       => 'So that your browser can use a copy of the code it may already have, which makes pages faster.',
            'hosts'     => ['cdn.jsdelivr.net', 'cdnjs.cloudflare.com'],
        ],
        'robotCheck' => [
            'name'      => 'The check that you are not a robot',
            'companies' => 'Whichever one this portal has been set up with: Cloudflare (Turnstile), Google (reCAPTCHA) '
                         . 'or hCaptcha.',
            'from'      => 'both',
            'when'      => 'Only if it is switched on. It is shown on some forms, such as signing in, resetting a '
                         . 'password, and the forms anybody can fill in without an account.',
            'sends'     => 'Your browser fetches the check from the company and runs it inside the page, so the company '
                         . 'receives your internet address, your browser and this portal\'s web address; what the check '
                         . 'looks at in the page is described '
                         . 'in the company\'s own privacy notice. When you send the form, this portal\'s server sends the '
                         . 'company the check\'s answer and your internet address, to ask whether you passed.',
            'why'       => 'To stop automatic programs from flooding the forms or guessing passwords.',
            'hosts'     => ['challenges.cloudflare.com', 'www.google.com', 'www.gstatic.com', 'recaptcha.google.com', 'js.hcaptcha.com', 'hcaptcha.com'],
        ],
        'errorMonitoring' => [
            'name'      => 'Error reports',
            'companies' => 'Only if this portal\'s administrator has switched it on: a monitoring service of their '
                         . 'choosing, such as Sentry or GlitchTip.',
            'from'      => 'server',
            'when'      => 'When something goes wrong in the portal: while a page is being made, in a scheduled job, '
                         . 'or when an e-mail cannot be sent. The administrator can choose to send only a share of these '
                         . 'reports.',
            // 🔍 ErrorMonitor::currentUrl() cuts the address at the first "?" or "#" (#1094) and puts
            //    the rest through Logger::recordableAddress(), which takes e-mail addresses out of the
            //    path; anything else written in the path is sent. The
            //    account-number field is filled by exactly three callers, tokenised and pinned by V09
            //    of tools/outside-services-selftest.php: AccountGuard (twice) and ImportNotifier (once).
            'sends'     => 'The address of the page, without anything after a question mark, so nothing typed into '
                         . 'a search box is sent (an e-mail address written in the page\'s own address is taken '
                         . 'out first); the '
                         . 'description the asking browser or program gives of itself; and the fault\'s own message '
                         . 'with any e-mail addresses taken out. That message can include account numbers (of the '
                         . 'person acting, or of the person acted on), request numbers and other details of what was '
                         . 'being handled. Three kinds of report also carry, in a field of its own, the portal\'s own '
                         . 'account number for a person (a number, never a name): a refused attempt to change an '
                         . 'account, and a refused attempt to give an account an e-mail address another account '
                         . 'already has (the number of whoever tried); and a daily e-mail about imported events that '
                         . 'could not be sent (the number of the administrator it was for). Never your internet '
                         . 'address. For a fault on a form that promises not to name you, such as the anonymous '
                         . 'prayer form, the report leaves out the browser\'s description and that account-number '
                         . 'field.',
            'why'       => 'So that the people running this portal hear about faults and can fix them.',
            'hosts'     => [],
        ],
    ];

    /**
     * The companies an organisation may use to do a job for it (#808, the
     * owner's decision D-195): printed on the two privacy pages as a second
     * short list, headed "only if this organisation uses it", by the same
     * template, and checked by the same hard gate. Same fields as NAMED.
     *
     * `from` matters most here, because "a job done from the server" was the
     * first version's wording for ALL of them and it was untrue of three:
     * signing in with Microsoft or Google sends the member's own BROWSER to
     * that company's sign-in page (Auth.php's two authorise addresses), a
     * payment sends the payer's browser to Stripe's checkout or PayPal's
     * approval page (Payments.php returns the company's own address), and
     * connecting a Zoom account sends the administrator's browser to Zoom.
     *
     * Checked against the code on 16 November 2026: Auth.php (Microsoft and
     * Google sign-in), Mailer.php and MailerGoogle.php, Sms.php (Twilio,
     * MessageBird, Amazon SNS), Payments.php (Stripe, PayPal), Zoom.php and
     * calendar/zoom-create.php, Teams.php (Microsoft Teams, added December 2026), CloudflareStream.php and calendar/event-hub.php,
     * Transcription.php (AssemblyAI, OpenAI), Translation.php (Anthropic,
     * OpenAI, Google, DeepL, LibreTranslate) and WebPush.php with the push
     * allow-list seeded in full_schema.sql. ExchangeRates.php (the European Central
     * Bank's daily rate file, #993, added 16 November 2026) is a SafeFetch::get() call
     * to ONE fixed address that sends no query and nothing about anybody; it is
     * listed under the look-ups that carry nothing about you, and it runs whenever
     * the installation's `exchangeRates.fetch` switch is on, so the sentence has no
     * condition that could go untrue.
     *
     * Round 2 of the check (16 November 2026) found five more untruths or gaps,
     * each fixed against the code it names: a payment company's message to the
     * portal (Payments::ingestWebhook(), kept in tblWebhookEvent for
     * `webhooks.payload.retentionDays`) carries the payer's name, e-mail and
     * address; a MEMBER can connect their own Zoom account when `zoom.mode` is
     * `user` (account/integrations/zoom.php, admin/integrations/zoom/callback.php
     * keeps the account's e-mail and identifier); push-subscribe.js makes the
     * BROWSER register with its push service; and outgoing webhooks
     * (WebhookDispatcher::emit() callers), the off-site backup
     * (tools/offsite-backup), CueRCode (Qr::resolveContent()) and the look-ups
     * that carry nobody's details (FeedImporter, Hymnal, AssetRegister's GEPIR
     * look-up, PublicWebsiteSetup) were on no list. They were found by
     * enumerating every server call site:
     *     grep -rlE "curl_init\(|SafeFetch::(get|fetch|post|request)|stream_context_create|fsockopen\(|stream_socket_client\(|\bmail\(|proc_open\(|shell_exec\(|exec\(" web/ tools/offsite-backup
     * which answered 33 files on 16 November 2026 and 34 after round 2, because this
     * docblock quotes the pattern itself. Entries whose `hosts` is
     * empty reach an address somebody TYPES, so no host is in the code.
     *
     * `setUp` (#808 round 4) says WHO sets the service up, read from the level
     * each settings page writes: `installation` (the page writes the row with
     * `siteID IS NULL`, so it covers the members of EVERY organisation on the
     * installation, whether or not this one chose it: sign-in credentials,
     * the one mail route, texts, payments, Cloudflare Stream, transcription
     * and translation keys, push keys, the off-site backup, QR tracking),
     * `organisation` (outgoing webhooks: `tblWebhooks.siteID`), or `both`
     * (Zoom: the app's keys installation-wide, the connected accounts in
     * `tblZoomAccount` per organisation; the look-ups: outside calendars and
     * the website check per organisation, hymns and barcodes installation-
     * wide). The first heading said "used only if this organisation has set
     * it up", which was untrue of every installation-wide entry.
     *
     * @var array<string, array{name:string, companies:string, setUp:string, from:string, when:string, sends:string, why:string, hosts:list<string>}>
     */
    public const USED_BY_ORGANISATION = [
        'signIn' => [
            'name'      => 'Signing in with a Microsoft or Google account',
            'setUp'     => 'installation',
            'companies' => 'Microsoft, or Google',
            'from'      => 'both',
            'when'      => 'When you choose to sign in with that account.',
            'sends'     => 'Your browser is sent to the company\'s own sign-in page, so it receives your internet address, '
                         . 'your browser, this portal\'s web address and what you type there. Afterwards this portal\'s server collects from the '
                         . 'company your name, your e-mail address, the account\'s own identifier and, where the company '
                         . 'has one, the address of your photo on its servers.',
            'why'       => 'So that you can sign in with an account you already have.',
            'hosts'     => ['login.microsoftonline.com', 'accounts.google.com', 'oauth2.googleapis.com', 'www.googleapis.com'],
        ],
        'mailercloud' => [
            'name'      => 'Mailercloud newsletter list',
            'setUp'     => 'organisation',
            'companies' => 'Mailercloud, an online service for sending newsletters, if this organisation\'s administrator connected it.',
            'from'      => 'server',
            'when'      => 'When the mail job runs, for a member who ticked the newsletter choice, and again when they untick it, leave or have their details erased (then they are removed).',
            'sends'     => 'Only the member\'s e-mail address and which list to put it on. Never a name, a telephone number or anything else. '
                         . 'Members who have not ticked the newsletter choice are never sent. The organisation\'s key is kept scrambled on this server and is used only to send.',
            'why'       => 'So the organisation can send its newsletter from Mailercloud to the members who asked for it.',
            'hosts'     => ['cloudapi.mailercloud.com'],
        ],
        'email' => [
            'name'      => 'Sending e-mail',
            'setUp'     => 'installation',
            'companies' => 'The mail route this whole installation uses: Microsoft 365, Google, or a mail server its '
                         . 'administrator has set up. If the administrator has chosen it, a message Microsoft 365 fails '
                         . 'to send is then sent through Google instead. An alert about a fault, sent to the people who '
                         . 'run the portal, can also go out through the server\'s own mail program, which hands it to '
                         . 'the hosting company\'s mail service.',
            'from'      => 'server',
            'when'      => 'Whenever the portal sends an e-mail.',
            'sends'     => 'Each message whole: who it is to, the subject and what it says.',
            'why'       => 'To deliver the message.',
            'hosts'     => ['graph.microsoft.com', 'login.microsoftonline.com', 'gmail.googleapis.com', 'oauth2.googleapis.com'],
        ],
        'textMessages' => [
            'name'      => 'Sending text messages',
            'setUp'     => 'installation',
            'companies' => 'Twilio, MessageBird, or Amazon (its notification service, Amazon SNS)',
            'from'      => 'server',
            'when'      => 'When the portal sends a text message.',
            'sends'     => 'The telephone number it is sent to and the words of the message.',
            'why'       => 'To deliver the message.',
            'hosts'     => ['api.twilio.com', 'rest.messagebird.com', '.amazonaws.com'],
        ],
        'payments' => [
            'name'      => 'Taking payments',
            'setUp'     => 'installation',
            'companies' => 'Stripe, or PayPal',
            'from'      => 'both',
            'when'      => 'When you pay for something through the portal.',
            'sends'     => 'This portal\'s server tells the company the amount, the currency, a short description of '
                         . 'what is being paid for and this portal\'s own reference number. Your browser is then sent to '
                         . 'the company\'s own payment page, which receives your internet address, your browser, this '
                         . 'portal\'s web address and what you type there. The portal never sees your card details. Afterwards the company sends this '
                         . 'portal a message about the payment, which can carry the name, e-mail address and billing or '
                         . 'delivery address you gave it; the portal keeps that message whole for the period this '
                         . 'installation sets (90 days unless it is changed), and then the nightly clear-out empties it, '
                         . 'once that scheduled job has been set up, unless this installation has chosen to keep them for '
                         . 'ever. The message carries the portal\'s own payment '
                         . 'number, which links it to your payment record, and through that to your account until an '
                         . 'erasure removes the link. A gift paid this way that the organisation must keep for tax is '
                         . 'the exception: its record keeps that payment number with your account number and name '
                         . 'until its keep-until date, so until then the message can still be matched to you. An '
                         . 'erasure request does not reach the message itself; only the clear-out can empty it.',
            'why'       => 'To take the payment safely.',
            'hosts'     => ['api.stripe.com', 'api-m.paypal.com', 'api-m.sandbox.paypal.com'],
        ],
        'videoMeetings' => [
            'name'      => 'Video meetings',
            'setUp'     => 'both',
            'companies' => 'Zoom, or Microsoft (Microsoft Teams)',
            'from'      => 'both',
            'when'      => 'When a Zoom or Microsoft account is connected, and when a meeting is created for an event. Usually an '
                         . 'administrator connects the organisation\'s own Zoom account; where this installation is set '
                         . 'to let each person connect their own Zoom account, any signed-in member can connect theirs on '
                         . 'their own account page. A Microsoft Teams meeting is always made in the account of the person '
                         . 'who creates it, so each person who wants to create one connects their own Microsoft account on '
                         . 'their own account page. Either way, the browser of whoever connects is sent to Zoom or Microsoft '
                         . 'to agree, and the account is connected for one organisation.',
            'sends'     => 'For a meeting: the event\'s name, when it starts, and how long it lasts (to Zoom with its time '
                         . 'zone, to Microsoft as a start and an end). When an account is connected, the portal receives '
                         . 'and keeps that account\'s e-mail address and identifier, and the keys that let it act for the '
                         . 'account (stored scrambled). When a Zoom meeting\'s recording is ready, Zoom can tell the '
                         . 'portal where it is, if it has been set up to. Joining a meeting is between you and Zoom or '
                         . 'Microsoft.',
            'why'       => 'To set up the meeting.',
            'hosts'     => ['api.zoom.us', 'zoom.us', 'graph.microsoft.com', 'login.microsoftonline.com', 'teams.microsoft.com', 'teams.live.com'],
        ],
        'directorySync' => [
            'name'      => 'Comparing accounts with your company\'s people list (Microsoft or Google)',
            'setUp'     => 'organisation',
            'companies' => 'Microsoft (Microsoft Entra ID), or Google (Google Workspace): the one the organisation chose',
            'from'      => 'server',
            'when'      => 'When an administrator presses "Run now" on the Directory sync page of an organisation that has switched it on (preview or on), '
                         . 'and every night by itself for an organisation that has also left the nightly run ticked, once its host\'s scheduler is set up to call it.',
            'sends'     => 'The portal\'s server sends the company the identity and secret the organisation set up for it (Microsoft: the sign-in app\'s; Google: a read-only "service account" key, '
                         . 'acting as one named Workspace administrator), and asks for each person\'s e-mail address and whether their account is switched on. '
                         . 'Nothing about any member of this portal is sent. The e-mail addresses that come back are compared here and not kept.',
            'why'       => 'To show who is in the company\'s list without an account here, and to switch off the account of somebody the company has switched off.',
            'hosts'     => ['graph.microsoft.com', 'login.microsoftonline.com', 'admin.googleapis.com', 'oauth2.googleapis.com'],
        ],
        'googleGroups' => [
            'name'      => 'Roles from Google groups',
            'setUp'     => 'organisation',
            'companies' => 'Google (Google Workspace)',
            'from'      => 'server',
            'when'      => 'Each time somebody signs in with Google, and only for an organisation of theirs that has switched Google groups on (preview or on) and set up a Google service account.',
            'sends'     => 'The portal\'s server sends Google the organisation\'s read-only service account key (a signed request, acting as one named Workspace administrator) and '
                         . 'the e-mail address of the person who is signing in, which Google already knows, and asks which groups that person belongs to. '
                         . 'Nothing else about the person is sent, and the groups that come back are used to line up their roles and are not kept.',
            'why'       => 'To give people their roles from the Google groups they already belong to, instead of setting each person up by hand.',
            'hosts'     => ['admin.googleapis.com', 'oauth2.googleapis.com'],
        ],
        'documentLinks' => [
            'name'      => 'Links to files in SharePoint, OneDrive or Google Drive, and to GOV.UK pages',
            'setUp'     => 'organisation',
            'companies' => 'Microsoft (SharePoint, OneDrive), Google (Google Drive, Docs, Sheets, Slides), or the UK government (its GOV.UK website)',
            'from'      => 'browser',
            'when'      => 'Only when somebody clicks a document in the Documents library that an administrator added as a link '
                         . 'to a file in one of these services, or to a page on GOV.UK. The portal never contacts these companies itself for a link '
                         . 'to a file. (For a GOV.UK page it does ask GOV.UK when an administrator adds one or presses "Check for changes": that is '
                         . 'described under UK government information.)',
            'sends'     => 'Nothing from the portal\'s server. The address of the link is stored in the portal and is opened by '
                         . 'the clicker\'s own browser, which then sends the company that browser\'s usual details (their internet '
                         . 'address, browser and sign-in with that company) and that the link was followed; the portal\'s own '
                         . 'address is not sent along. Who may open the file is decided by the company, not the portal; a GOV.UK page is public and '
                         . 'anybody can open it.',
            'why'       => 'So the library can point to a file or an official page that is kept there instead of holding a copy.',
            'hosts'     => ['.sharepoint.com', '1drv.ms', 'onedrive.live.com', 'drive.google.com', 'docs.google.com', 'www.gov.uk'],
        ],
        'churchList' => [
            'name'      => 'The Adventist church\'s list of its organisations',
            'setUp'     => 'organisation',
            'companies' => 'The Seventh-day Adventist Church\'s own service (orgmast.adventist.info).',
            'from'      => 'server',
            'when'      => 'Only if an administrator of this organisation has switched it on: about once a month, and when an administrator '
                         . 'asks for a check.',
            'sends'     => 'Nothing about you or anybody else. Only the request for the published list, which carries this server\'s internet '
                         . 'address and the product\'s name.',
            'why'       => 'To show which conference and union this organisation belongs to, and to offer a change when one is renamed or moved.',
            'hosts'     => ['orgmast.adventist.info'],
        ],
        'liturgicalCalendar' => [
            'name'      => 'The Catholic liturgical calendar',
            'setUp'     => 'organisation',
            'companies' => 'The Liturgical Calendar API, a volunteer-run service (litcal.johnromanodorazio.com).',
            'from'      => 'server',
            'when'      => 'Only if an administrator of this organisation has switched it on, or asks to see the days first: at most about once a month for each year, and when an administrator asks for a check.',
            'sends'     => 'Nothing about you or anybody else. Only the request for the published calendar: the country, the year and, for Canada, the language. It carries this server\'s internet address and the product\'s name.',
            'why'       => 'To show the days of the Catholic year in the calendar.',
            'hosts'     => ['litcal.johnromanodorazio.com'],
        ],
        'videoUploads' => [
            'name'      => 'Uploading a video',
            'setUp'     => 'installation',
            'companies' => 'Cloudflare (its video service, Cloudflare Stream)',
            'from'      => 'both',
            'when'      => 'When somebody uploads a video to an event.',
            'sends'     => 'This portal\'s server asks Cloudflare for an upload address, sending no personal details; the '
                         . 'uploader\'s browser then sends the video file itself, with their internet address, their browser and this portal\'s web address.',
            'why'       => 'To keep and play the video.',
            'hosts'     => ['api.cloudflare.com', 'upload.videodelivery.net', 'upload.cloudflarestream.com'],
        ],
        'transcription' => [
            'name'      => 'Writing out what a recording says',
            'setUp'     => 'installation',
            'companies' => 'AssemblyAI, or OpenAI',
            'from'      => 'server',
            'when'      => 'When a recording that somebody asked to have written out is processed.',
            'sends'     => 'The recording itself: the whole audio or video file, so the pictures of everybody filmed as '
                         . 'well as the voices of whoever speaks.',
            'why'       => 'To turn the speech into text.',
            'hosts'     => ['api.assemblyai.com', 'api.openai.com'],
        ],
        'translation' => [
            'name'      => 'Translating',
            'setUp'     => 'installation',
            'companies' => 'Anthropic, OpenAI, Google, DeepL, or a LibreTranslate server (a translation program, '
                         . 'which anybody may run, at an address this installation\'s administrator typed in)',
            'from'      => 'server',
            'when'      => 'When somebody presses Translate on an announcement, a project or a project\'s update, '
                         . 'and no up-to-date translation of it is already stored.',
            'sends'     => 'The organisation\'s own published words being translated, and the language wanted. Not '
                         . 'who asked.',
            'why'       => 'To translate them.',
            'hosts'     => ['api.anthropic.com', 'api.openai.com', 'translation.googleapis.com', 'api.deepl.com',
                            'api-free.deepl.com', 'libretranslate.com'],
        ],
        'pushNotifications' => [
            'name'      => 'Notifications on your device',
            'setUp'     => 'installation',
            'companies' => 'The company that runs your browser\'s notification service, such as Google, Mozilla, '
                         . 'Apple or Microsoft.',
            'from'      => 'both',
            'when'      => 'Only if you have switched on notifications in your browser: when you switch them on, and '
                         . 'whenever one is sent to you.',
            'sends'     => 'Your browser registers with that company and stays in touch with it, so the company receives '
                         . 'your internet address and browser. This portal\'s server then sends it the address your '
                         . 'browser gave for notifications and each notification, scrambled so that only your browser '
                         . 'can read it. Each one the server sends also carries, in a signed header, the contact '
                         . 'address this installation gave for its notifications (an e-mail or web address), as the '
                         . 'notification standard asks, so the company can tell which portal is sending to your '
                         . 'device.',
            'why'       => 'To deliver the notification to your device.',
            'hosts'     => ['fcm.googleapis.com', 'push.services.mozilla.com', 'push.apple.com', 'notify.windows.com'],
        ],
        'webhooks' => [
            'name'      => 'Messages to another service (webhooks)',
            'setUp'     => 'organisation',
            'companies' => 'Whatever address this organisation\'s administrator has typed in, such as a booking or '
                         . 'church-management system.',
            'from'      => 'server',
            'when'      => 'When something the administrator chose happens, such as an event registration, a prayer '
                         . 'request, a suggested event or a filled-in form.',
            'sends'     => 'A short message about what happened, with the organisation\'s number and the time. What '
                         . 'else it holds depends on what happened. An event registration: the registered person\'s '
                         . 'full name and school year, which is often a child\'s. A suggested event: its name, which '
                         . 'may have been typed by a visitor, and the account number of whoever suggested it. A prayer '
                         . 'request: its subject, whether it was sent anonymously, and who may see it. A response card '
                         . '(the card somebody fills in after a service): the kind of step they ticked, such as '
                         . 'baptism or membership. A registration accepted, turned down or put on the waiting list: the '
                         . 'account number of '
                         . 'whoever decided. An event approved or rejected, a filled-in form, or a finished approval '
                         . 'process: reference numbers and the outcome only. The portal keeps a copy of each message. '
                         . 'Once it has been delivered, or given up on after six tries, the nightly clear-out empties '
                         . 'the copy after the period that applies to this organisation, once that scheduled job has '
                         . 'been set up. That period is this organisation\'s own figure where it has set one no longer '
                         . 'than the whole installation\'s, and otherwise the installation\'s. Copies are kept for ever '
                         . 'only if the whole installation keeps them for ever and this organisation has not set a '
                         . 'shorter period. A message still waiting to be tried again is kept until it is delivered or '
                         . 'given up on, and the further tries need the scheduled retry job.',
            'why'       => 'So that another system the organisation uses hears about it straight away.',
            'hosts'     => [],
        ],
        'chatAlerts' => [
            'name'      => 'Chat alerts (Microsoft Teams, Slack or Google Chat)',
            'setUp'     => 'organisation',
            'companies' => 'Microsoft (Teams), Slack, Google (Google Chat) or Meta (WhatsApp), whichever this organisation\'s '
                         . 'administrator connected a channel of.',
            'from'      => 'server',
            'when'      => 'When something the administrator chose happens, such as a new event, a prayer request shared '
                         . 'with everyone, an expense claim waiting for approval or a new visitor, and when the '
                         . 'administrator presses "Send a test message".',
            'sends'     => 'One short notice in fixed words, such as "A new event was published.", sometimes with a '
                         . 'number (how many visitors are waiting) and a link to a page of this portal. Never a name, a '
                         . 'title, an amount or anything a person typed, and never the words of a prayer request. The '
                         . 'channel\'s secret address is kept scrambled on this server and is used only to send.',
            'why'       => 'So that the people in a team chat hear about it without opening the portal.',
            'hosts'     => ['outlook.office.com', 'webhook.office.com', 'logic.azure.com', 'api.powerplatform.com', 'hooks.slack.com', 'chat.googleapis.com', 'graph.facebook.com'],
        ],
        'offsiteBackup' => [
            'name'      => 'Off-site backup',
            'setUp'     => 'installation',
            'companies' => 'The storage service this installation\'s administrator chose: an online storage '
                         . 'company reached through rclone (a program that copies files to online storage), online '
                         . 'storage that works like Amazon\'s storage service S3, or an SFTP server (a computer that '
                         . 'accepts files sent to it over a secure connection).',
            'from'      => 'server',
            'when'      => 'When the off-site copy runs, if it has been set up and switched on: on its schedule, or '
                         . 'when an administrator presses Run now.',
            'sends'     => 'A copy of the whole database, which holds everything the portal keeps about you, scrambled '
                         . 'first with a key that stays on this portal\'s server. Uploaded files are not sent.',
            'why'       => 'So that the portal can be restored if its own server is lost.',
            'hosts'     => [],
        ],
        'qrTracking' => [
            'name'      => 'QR codes that count scans',
            'setUp'     => 'installation',
            'companies' => 'CueRCode, at the address this installation\'s administrator typed in.',
            'from'      => 'both',
            'when'      => 'Only if this installation is set up with CueRCode, and only when somebody signed in asks '
                         . 'the portal\'s QR code address for a tracked code themselves. No page of the portal asks for '
                         . 'one.',
            'sends'     => 'This portal\'s server sends CueRCode the text that person asked to have in the code (up to '
                         . '500 characters). The code then holds CueRCode\'s own address, so the phone of anybody who '
                         . 'scans it goes to CueRCode first, which receives its internet address and browser.',
            'why'       => 'So that the organisation can see how often a code is scanned.',
            'hosts'     => [],
        ],
        'lookupsAboutNobody' => [
            'name'      => 'Look-ups that carry nothing about you',
            'setUp'     => 'both',
            'companies' => 'The outside calendars this organisation imports, the hymn service, the barcode registry '
                         . 'and the organisation\'s own website, each at an address an administrator typed in; and the '
                         . 'European Central Bank (its daily list of exchange rates).',
            'from'      => 'server',
            'when'      => 'When the portal fetches an outside calendar, searches for a hymn, looks up a barcode, or '
                         . 'checks the organisation\'s own website is set up; and, while the installation\'s '
                         . 'exchange-rate switch is on, it fetches the European Central Bank\'s list of exchange rates '
                         . 'once a day (tried again every hour after a failure), and whenever a global administrator '
                         . 'asks for it.',
            'sends'     => 'Only what is being looked up: the calendar\'s address, the hymn searched for, the barcode. '
                         . 'Nothing about you or anybody else. For the exchange rates, nothing about anybody: only '
                         . 'the request for the published list, which carries this server\'s internet address and the '
                         . 'product\'s name.',
            'why'       => 'To bring that information into the portal, and to compare spending with outside companies '
                         . 'against spending limits.',
            'hosts'     => ['www.ecb.europa.eu'],
        ],
        // 🎉 D-288, D-290: public holidays. A separate entry, not more words in
        //    `lookupsAboutNobody`, because several sentences of that entry are
        //    pinned whole by the privacy-page test and this has its own switch.
        'publicHolidays' => [
            'name'      => 'Public holidays',
            'setUp'     => 'organisation',
            'companies' => 'Where this organisation\'s administrator chose to get its public holidays from: the UK '
                         . 'government\'s bank holidays list (www.gov.uk), a general list of public holidays kept by '
                         . 'OpenHolidays (openholidaysapi.org) for the countries it covers, or an official calendar or data service at '
                         . 'an address the administrator typed in.',
            'from'      => 'server',
            'when'      => 'Only when an administrator has switched public holidays on for this organisation: about once '
                         . 'a day to bring in new years and corrections, when an administrator presses Check now, and '
                         . 'when they ask to see the dates before switching on.',
            'sends'     => 'Nothing about you or anybody else. Only the request for the published list, which carries '
                         . 'this server\'s internet address and the product\'s name. For the general list the request '
                         . 'also names the country and the years wanted.',
            'why'       => 'To fill the calendar with the days the nation or country has set as public holidays.',
            'hosts'     => ['www.gov.uk', 'openholidaysapi.org'],
        ],
        // 🇬🇧 D-291, D-292: the UK government services (the library in
        //    `web/_core/ukgov/`). Two entries, because they reach two different
        //    companies and the second can carry an organisation's postcode.
        //    None of it sends a member's details. Wording is for what an
        //    administrator CAN switch on; nothing is contacted until one does.
        'govUkInformation' => [
            'name'      => 'UK government information (GOV.UK)',
            'setUp'     => 'both',
            'companies' => 'The UK government\'s GOV.UK website, if an administrator has switched one of these on: its published '
                         . 'list of bank holidays, its search of GOV.UK pages, or the details it holds about one GOV.UK page.',
            'from'      => 'server',
            'when'      => 'Only when an administrator has switched the service on and uses it: the bank holidays list about once a day, '
                         . 'and a search or a page\'s details only when an administrator presses a button.',
            'sends'     => 'Nothing about you or anybody else. The bank holidays list: only the request for the published file. '
                         . 'A search: the words an administrator typed in the search box (the box says not to type anybody\'s name). '
                         . 'A page\'s details: the address of a public GOV.UK page. Each request also carries this server\'s internet '
                         . 'address and the product\'s name.',
            'why'       => 'To fill the calendar with bank holidays, and to link a page of official guidance (such as Gift Aid) '
                         . 'from the documents list.',
            'hosts'     => ['www.gov.uk'],
        ],
        'ordnanceSurvey' => [
            'name'      => 'Ordnance Survey postcode look-up',
            'setUp'     => 'both',
            'companies' => 'Ordnance Survey, the national mapping agency, if an administrator has switched on its place-name service '
                         . '(free) or its address service (paid) and entered a key for it.',
            'from'      => 'server',
            'when'      => 'Only when an administrator presses a button to suggest which nation the organisation is in, or to test the '
                         . 'connection. Never in the background.',
            'sends'     => 'The organisation\'s postcode and the key for the service, and nothing else. If the organisation is run from '
                         . 'somebody\'s home, that is the postcode of that home. Never a member\'s address, a house number or a name. '
                         . 'The test button sends a public example postcode instead. The request also carries this server\'s internet '
                         . 'address and the product\'s name.',
            'why'       => 'To suggest the nation an organisation is in, so that the right public holidays can be offered.',
            'hosts'     => ['api.os.uk'],
        ],
    ];

    /**
     * The words that refusing explains, written once so the general settings
     * editor and every page say the same thing.
     */
    public const LOCKED_MESSAGE = 'Outside services are set on Admin, Settings, Outside services, which holds each '
        . 'organisation to what the installation allows. They cannot be changed, added or deleted here.';

    /** Gravatar's address, used by nothing but gravatarUrlIfAllowed(). */
    private const GRAVATAR_BASE = 'https://www.gravatar.com/avatar/';

    /** The picture-host family a sign-in photo must come from to be drawn at all. */
    private const PROVIDER_PHOTO_HOST_SUFFIX = '.googleusercontent.com';

    // 🧠 =========================================================================
    // Per-request memory
    // ===========================================================================

    /** @var array<string, array<string,mixed>> Facts, keyed "user|site". */
    private static array $facts = [];

    /** Whether this request has already written its one line about a failed read. */
    private static bool $logged = false;

    // 📐 =========================================================================
    // The rule, on FACTS (#647): no connection, no clock, no session
    // ===========================================================================

    /**
     * How permissive one stored value is: 2 for on, 1 for off, 0 for anything
     * else. `no`, empty, null, misspelt and wrong-case text are all 0.
     */
    public static function rank(?string $value): int
    {
        if ($value === null) {
            return 0;
        }
        $value = trim($value);
        if ($value === self::ON) {
            return 2;
        }
        if ($value === self::OFF) {
            return 1;
        }

        return 0;
    }

    /** The word for a rank, for the pages. */
    public static function word(int $rank): string
    {
        if ($rank >= 2) {
            return self::ON;
        }
        if ($rank === 1) {
            return self::OFF;
        }

        return self::NO;
    }

    /**
     * 🧢 One stored level value, held to what the SERVICE allows at all.
     *
     * For maps (`maxLevel` off) a stored `on` reads as `off`: a row written by
     * hand, or brought back by a restore, must never put every member's home on
     * a map before that member chose it (D-072). Values are returned as words,
     * unchanged when within the service's limit, so the rest of the rule sees
     * exactly what was stored.
     */
    public static function capFor(string $service, ?string $value): ?string
    {
        if ($value === null || isset(self::SERVICES[$service]) === false) {
            return $value;
        }
        $max = self::rank(self::SERVICES[$service]['maxLevel']);
        if (self::rank($value) > $max) {
            return self::word($max);
        }

        return $value;
    }

    /**
     * The values a LEVEL (installation or organisation) may be set to for this
     * service, strictest first. The pages offer exactly these and both writers
     * refuse anything else.
     *
     * @return list<string>
     */
    public static function levelValuesFor(string $service): array
    {
        $max = isset(self::SERVICES[$service]) === true ? self::rank(self::SERVICES[$service]['maxLevel']) : 0;
        $out = [];
        foreach ([self::NO, self::OFF, self::ON] as $value) {
            if (self::rank($value) <= $max) {
                $out[] = $value;
            }
        }

        return $out;
    }

    /**
     * The strictest of the installation and every organisation.
     *
     * An organisation with NO ROW of its own (null) follows the installation, so
     * it adds nothing; an organisation WITH a row can only lower the answer,
     * because this is a minimum. That is the whole of "may tighten, never
     * loosen" (#668: the merged value is not used, so no layer can win over a
     * stricter one).
     *
     * @param list<?string> $organisationValues One entry per organisation; null = no row.
     */
    public static function ceilingFrom(?string $installation, array $organisationValues): int
    {
        $ceiling = self::rank($installation);
        foreach ($organisationValues as $value) {
            if ($value === null) {
                continue;
            }
            $ceiling = min($ceiling, self::rank($value));
        }

        return $ceiling;
    }

    /**
     * A member's own choice, cleaned: 'on', 'off', or null for "not chosen".
     * Anything else stored counts as 'off', the stricter of the two.
     */
    public static function choiceFrom(?string $stored): ?string
    {
        if ($stored === null) {
            return null;
        }
        $stored = trim($stored);
        if ($stored === self::ON) {
            return self::ON;
        }

        return self::OFF;
    }

    /**
     * ✅ THE RULE: is the service on for this member?
     *
     *   ceiling `no`               → no, whatever the member chose
     *   member chose off           → no
     *   member chose on            → yes (the ceiling is at least `off`)
     *   member chose nothing       → yes only if the ceiling is `on`
     *
     * @param list<?string> $organisationValues
     */
    public static function effectiveFrom(?string $installation, array $organisationValues, ?string $memberChoice): bool
    {
        $ceiling = self::ceilingFrom($installation, $organisationValues);
        if ($ceiling === 0) {
            return false;
        }
        $choice = self::choiceFrom($memberChoice);
        if ($choice === self::OFF) {
            return false;
        }
        if ($choice === self::ON) {
            return true;
        }

        return $ceiling >= 2;
    }

    /**
     * 👀 The weaker question D-072 asks of the person LOOKING at somebody else's
     * map: is it allowed for them at all, and have they NOT switched it off?
     *
     * @param list<?string> $organisationValues
     */
    public static function doesNotObjectFrom(?string $installation, array $organisationValues, ?string $memberChoice): bool
    {
        if (self::ceilingFrom($installation, $organisationValues) === 0) {
            return false;
        }

        return self::choiceFrom($memberChoice) !== self::OFF;
    }

    // 📖 =========================================================================
    // Reading the facts
    // ===========================================================================

    /**
     * Everything the rule needs about one person, read once per request.
     *
     * The organisations are the one whose page is OPEN plus every organisation
     * the person belongs to (`membershipsOf()`: every membership row still
     * switched on, whether or not the ACCOUNT or the organisation is, and every
     * organisation for a global administrator — so a global administrator's own
     * picture is held to the strictest organisation on the installation, which
     * is the conservative reading). A signed-out visitor (null) has only the
     * open organisation and no choice of their own.
     *
     * ANY READ THAT FAILS makes the whole answer "unreadable", and an unreadable
     * answer is `no` for every service — never "not chosen", which for a service
     * whose ceiling is `on` would mean yes. One line goes to PHP's error log per
     * request, so a broken table is visible without filling the log.
     *
     * @return array{readable:bool, installation:array<string,?string>,
     *               organisations:list<array{siteID:int, name:string, values:array<string,?string>}>,
     *               member:array<string,?string>}
     */
    public static function factsFor(\mysqli $db, ?int $userId, int $openSiteId): array
    {
        $cacheKey = (string) ($userId ?? 0) . '|' . $openSiteId;
        if (isset(self::$facts[$cacheKey]) === true) {
            return self::$facts[$cacheKey];
        }

        $empty = ['readable' => false, 'installation' => [], 'organisations' => [], 'member' => []];
        try {
            $facts = self::readFacts($db, $userId, $openSiteId, false);
        } catch (\Throwable $e) {
            self::logOnce('the outside-services settings could not be read, so every outside service is treated as '
                . 'not allowed for this request: ' . $e->getMessage());
            $facts = $empty;
        }
        self::$facts[$cacheKey] = $facts;

        return $facts;
    }

    /** Forget what this request has read: after a save, and between test cases. */
    public static function forget(): void
    {
        self::$facts  = [];
        self::$logged = false;
    }

    /**
     * The decision for one service and one person's facts, with the reason.
     *
     * @param array<string,mixed> $facts From factsFor().
     *
     * @return array{effective:bool, doesNotObject:bool, ceiling:int, choice:?string,
     *               installation:int, refusedBy:list<string>, readable:bool}
     */
    public static function decide(string $service, array $facts): array
    {
        if (isset(self::SERVICES[$service]) === false || ($facts['readable'] ?? false) !== true) {
            return ['effective' => false, 'doesNotObject' => false, 'ceiling' => 0, 'choice' => null,
                    'installation' => 0, 'refusedBy' => [], 'readable' => ($facts['readable'] ?? false) === true];
        }
        $installation = self::capFor($service, $facts['installation'][$service] ?? null);
        $values = [];
        $refusedBy = [];
        foreach ($facts['organisations'] as $organisation) {
            $value    = self::capFor($service, $organisation['values'][$service] ?? null);
            $values[] = $value;
            if ($value !== null && self::rank($value) === 0) {
                $refusedBy[] = (string) $organisation['name'];
            }
        }
        $choice = $facts['member'][$service] ?? null;

        return [
            'effective'     => self::effectiveFrom($installation, $values, $choice),
            'doesNotObject' => self::doesNotObjectFrom($installation, $values, $choice),
            'ceiling'       => self::ceilingFrom($installation, $values),
            'choice'        => self::choiceFrom($choice),
            'installation'  => self::rank($installation),
            'refusedBy'     => $refusedBy,
            'readable'      => true,
        ];
    }

    /**
     * 🚦 May the portal use this outside service on this request?
     *
     * With no subject, or the viewer as the subject, it is the ordinary rule for
     * the person signed in (or, signed out, for the open organisation alone).
     * With SOMEBODY ELSE as the subject, BOTH must allow it (D-072): the person
     * shown by the ordinary rule, and the person looking by "allowed and not
     * switched off". A subject that is not a positive account number is
     * refused — the portal does not know whose permission it would be using.
     */
    public static function allows(string $service, ?int $subjectUserId = null): bool
    {
        if (isset(self::SERVICES[$service]) === false) {
            return false;
        }
        try {
            $db = App::db();
        } catch (\Throwable $e) {
            self::logOnce('no database connection, so every outside service is treated as not allowed: ' . $e->getMessage());

            return false;
        }
        $viewer   = self::viewerId();
        $openSite = Site::id();
        $viewerDecision = self::decide($service, self::factsFor($db, $viewer, $openSite));

        if ($subjectUserId === null || ($viewer !== null && $subjectUserId === $viewer)) {
            return $viewerDecision['effective'];
        }
        if ($subjectUserId <= 0) {
            return false;
        }
        $subjectDecision = self::decide($service, self::factsFor($db, $subjectUserId, $openSite));

        return $subjectDecision['effective'] === true && $viewerDecision['doesNotObject'] === true;
    }

    // 🏗️ =========================================================================
    // Builders: an outside address exists only AFTER the decision
    // ===========================================================================

    /**
     * The Gravatar address for this person's picture, or null when it may not
     * be used. The person is `$user['userID']`; a row without one is refused,
     * because the portal would not know whose permission it was using.
     *
     * @param array<string,mixed> $user Needs userID and emailAddress.
     */
    public static function gravatarUrlIfAllowed(array $user, int $size): ?string
    {
        $subject = (int) ($user['userID'] ?? 0);
        $email   = trim((string) ($user['emailAddress'] ?? ''));
        if ($subject <= 0 || $email === '') {
            return null;
        }
        if (self::allows(self::GRAVATAR, $subject) === false) {
            return null;
        }
        $size = max(1, min(2048, $size));

        // Gravatar matches the MD5 of the lower-cased, trimmed address. `d=mp`
        // asks for its plain silhouette when the address has no picture there.
        return self::GRAVATAR_BASE . md5(strtolower($email)) . '?s=' . $size . '&d=mp';
    }

    /**
     * The sign-in provider's photo for this person, or null when it may not be
     * used OR is not an `https://` address on Google's picture hosts.
     *
     * The host test is not decoration: the page rule is widened only for that
     * family (SERVICES), so a photo stored from anywhere else would be refused
     * by the browser and draw a broken picture. Refusing it here draws the
     * silhouette instead. (An `http://` address is refused for the same reason
     * and because it would be sent unencrypted.)
     *
     * @param array<string,mixed> $user Needs userID and avatarPath.
     */
    public static function providerPhotoIfAllowed(array $user): ?string
    {
        $subject = (int) ($user['userID'] ?? 0);
        $path    = trim((string) ($user['avatarPath'] ?? ''));
        if ($subject <= 0 || self::isProviderPhotoAddress($path) === false) {
            return null;
        }
        if (self::allows(self::PROVIDER_PHOTO, $subject) === false) {
            return null;
        }

        return $path;
    }

    /** Whether a stored address is a sign-in photo this class knows how to permit. */
    public static function isProviderPhotoAddress(string $path): bool
    {
        if (str_starts_with($path, 'https://') === false) {
            return false;
        }
        $host = parse_url($path, PHP_URL_HOST);
        if (is_string($host) === false || $host === '') {
            return false;
        }
        $host = strtolower($host);

        return str_ends_with($host, self::PROVIDER_PHOTO_HOST_SUFFIX) === true
            && preg_match('/^[a-z0-9.-]+$/', $host) === 1;
    }

    /**
     * 🧱 The extra `img-src` sources the page rule needs for the person signed
     * in, as ' source source' (a leading space) or ''.
     *
     * Only the two picture services: those are drawn in the top bar on every
     * page, always of the viewer themselves. The map is not here — a map page
     * decides with `allows(MEMBER_MAP, $subject)` and asks `mapTileSource()`.
     * Signed out, nothing about a member is drawn, so the answer is ''.
     */
    public static function cspImgSources(): string
    {
        if (self::viewerId() === null) {
            return '';
        }
        $sources = [];
        foreach ([self::GRAVATAR, self::PROVIDER_PHOTO] as $service) {
            if (self::allows($service) === true) {
                foreach (self::SERVICES[$service]['imgSources'] as $source) {
                    $sources[] = $source;
                }
            }
        }

        return $sources === [] ? '' : ' ' . implode(' ', $sources);
    }

    /**
     * The tile source a member-map page widens `img-src` with, AFTER it has
     * asked `allows(MEMBER_MAP, $subject)`. Kept here so the directory pages
     * never hold the host themselves (the audit check counts it).
     */
    public static function mapTileSource(): string
    {
        return implode(' ', self::SERVICES[self::MEMBER_MAP]['imgSources']);
    }

    // 🏠 =========================================================================
    // A small group's meeting place (#809; D-120, D-123, D-124)
    // ===========================================================================

    /**
     * ✅ THE RULE for a map of where a small group meets, on FACTS (#647).
     *
     * The owner decided (D-120, 11 November 2026) that a meeting place is to be
     * treated as the HOST'S HOME, on the same terms as a member's own home map
     * (D-072, with the strictest-wins rule of D-058 and D-073). D-124 (which
     * supersedes D-120 in part) says WHO the host is: a MEMBER NAMED on the
     * form, not whoever typed the place in. A map is drawn only when ALL of these
     * hold:
     *
     *   1. a host is named, AND that host ticked "a map of this place may be
     *      shown" themselves. That tick is this place's "switched on"; a place
     *      with no host, or an old group nobody has named one for, has no
     *      agreement and gets no map (the safe reading — nobody agreed);
     *   2. the host is still somebody whose agreement can count: their account
     *      is switched on, they still belong to the group's organisation (or are
     *      a global administrator), AND they are still an active member of THE
     *      GROUP. A host who leaves the group, or whose account is switched off,
     *      takes the map away even though the row still carries the tick — and an
     *      ERASED account is switched off and loses its memberships;
     *   3. for the host, maps are allowed at all (the installation and EVERY
     *      organisation they belong to) and they have NOT switched maps off for
     *      themselves — the tick cannot loosen their own standing "off";
     *   4. for the person LOOKING, maps are allowed at all and they have not
     *      switched them off (D-072's question of the viewer).
     *
     * Point 3 is `doesNotObject` for the host, which is D-072's "effective" with
     * the tick standing in for "switched on": with the tick, the only ways to a
     * no are a level saying `no` or the host's own `off`.
     *
     * @param array<string,mixed> $hostDecision   From decide(MEMBER_MAP, …) for the host.
     * @param array<string,mixed> $viewerDecision From decide(MEMBER_MAP, …) for the viewer.
     */
    public static function meetingPlaceMapFrom(bool $agreed, bool $hostStillCounts, array $hostDecision, array $viewerDecision): bool
    {
        if ($agreed === false || $hostStillCounts === false) {
            return false;
        }
        if (($hostDecision['readable'] ?? false) !== true || ($viewerDecision['readable'] ?? false) !== true) {
            return false;
        }

        return ($hostDecision['doesNotObject'] ?? false) === true
            && ($viewerDecision['doesNotObject'] ?? false) === true;
    }

    /**
     * ✅ THE RULE for a place MARKED "not anybody's home" (the owner, D-128,
     * superseding D-120 in part), on FACTS. A church hall or a café has no host
     * to agree, so its map is decided by the tiers alone: the installation,
     * EVERY organisation the viewer belongs to, and the viewer's own switch —
     * the same `doesNotObject` question D-072 asks of a person looking at
     * somebody's home. Two things are never enough on their own:
     *
     *   - the mark on a place that ALSO has a host: that place is somebody's
     *     home, and only that host's agreement counts (a row holding both,
     *     written by hand or brought back by a restore, is read as a home);
     *   - a place with no host and NO mark: nobody has said it is not a home,
     *     so it is treated as one nobody has agreed for.
     *
     * @param array<string,mixed> $viewerDecision From decide(MEMBER_MAP, …) for the viewer.
     */
    public static function markedPlaceMapFrom(bool $notAHome, bool $hasHost, array $viewerDecision): bool
    {
        if ($notAHome === false || $hasHost === true) {
            return false;
        }

        return ($viewerDecision['readable'] ?? false) === true
            && ($viewerDecision['doesNotObject'] ?? false) === true;
    }

    /**
     * 🚦 May a small group's page draw a map of where the group meets?
     *
     * The ONE place this is decided (#809); `small-groups/group.php` and
     * `small-groups/meeting.php` ask it and then, only on a yes, widen the page
     * rule with `mapTileSource()`. Neither page names the tile host itself
     * (`tools/audit-checks/check_outside_services_gated.py`).
     *
     * ONE PLACE AT A TIME (D-123). A group may take turns meeting in several
     * hosts' homes; the caller passes THAT place's own row's host and agreement,
     * so one host's agreement never stands for another's home.
     *
     * @param int  $groupSiteId The organisation the GROUP belongs to.
     * @param int  $groupId     The group, so the host can be asked whether they still belong to it.
     * @param ?int $hostId      The place's `hostUserID`: the member whose home it is (D-124), or null.
     * @param bool $agreed      The place's `placeMapAgreed` = 1: THAT host ticked "a map may be shown".
     * @param bool $notAHome    The place's `notAHome` = 1: marked "not anybody's home" (D-128). Counts
     *                          ONLY when no host is named (`markedPlaceMapFrom()`).
     *
     * ANY read that fails is a no, as everywhere in this class: a permission
     * that cannot be read must never read as granted.
     */
    public static function allowsMeetingPlaceMap(int $groupSiteId, int $groupId, ?int $hostId, bool $agreed, bool $notAHome = false): bool
    {
        if ($groupSiteId <= 0 || $groupId <= 0) {
            return false;
        }
        $hasHost = $hostId !== null && $hostId > 0;
        if ($hasHost === false && $notAHome === false) {
            return false;
        }
        if ($hasHost === true && $agreed === false) {
            return false;
        }
        try {
            $db = App::db();
        } catch (\Throwable $e) {
            self::logOnce('no database connection, so every outside service is treated as not allowed: ' . $e->getMessage());

            return false;
        }
        if ($hasHost === false) {
            // 🏛️ D-128: a place marked "not anybody's home", with no host.
            $viewerDecision = self::decide(self::MEMBER_MAP, self::factsFor($db, self::viewerId(), Site::id()));

            return self::markedPlaceMapFrom($notAHome, false, $viewerDecision);
        }
        try {
            $stillCounts = self::hostStillCounts($db, $hostId, $groupSiteId, $groupId);
        } catch (\Throwable $e) {
            self::logOnce('whether a meeting place\'s host still counts could not be read, so no meeting-place map '
                . 'is drawn on this request: ' . $e->getMessage());

            return false;
        }
        $openSite = Site::id();
        $viewer   = self::viewerId();
        $hostDecision   = self::decide(self::MEMBER_MAP, self::factsFor($db, $hostId, $openSite));
        $viewerDecision = self::decide(self::MEMBER_MAP, self::factsFor($db, $viewer, $openSite));

        return self::meetingPlaceMapFrom($agreed, $stillCounts, $hostDecision, $viewerDecision);
    }

    /**
     * 🚦 May an event's page draw a map of where the event is held? (#1088)
     *
     * The ONE place this is decided; `calendar/event.php` asks it and then,
     * only on a yes, widens the page rule with `mapTileSource()`. The page
     * never names the tile host itself.
     *
     * An event names no host, so nobody can AGREE to a map of it (D-120). The
     * only way to a map is that whoever set the event's place marked it "not
     * anybody's home" (`tblEvents.locationNotAHome`, D-128, D-183): then the
     * viewer's own tiers decide, exactly as for a meeting place with no host.
     * An event that is not marked is treated as held at a home: no map, and
     * so nothing is sent to OpenStreetMap for any viewer, signed in or not.
     *
     * Any read that fails is a no, as everywhere in this class.
     *
     * @param bool $notAHome The event's `locationNotAHome` = 1.
     */
    public static function allowsEventPlaceMap(bool $notAHome): bool
    {
        if ($notAHome === false) {
            return false;
        }
        try {
            $db = App::db();
            $viewerDecision = self::decide(self::MEMBER_MAP, self::factsFor($db, self::viewerId(), Site::id()));
        } catch (\Throwable $e) {
            self::logOnce('whether an event place\'s map may be drawn could not be read, so no map is drawn: ' . $e->getMessage());

            return false;
        }

        return self::markedPlaceMapFrom($notAHome, false, $viewerDecision);
    }

    /**
     * 🚦 May a board manager be shown a link to see where a suggested video was filmed? (D-284)
     *
     * The ONE place this is decided; `noticeboard/manage/suggestions.php` asks it and
     * then, only on a yes, asks `videoPlacePageUrl()` for the address. The page never
     * names the map host. Where a video was filmed may be somebody's home, so the
     * ordinary maps rule applies to the MANAGER who would click: the installation,
     * every organisation they belong to and their own choice (D-072). A video's
     * maker has no choice recorded here, so only the viewer's tiers count -- the
     * same as a place marked "not anybody's home" (`markedPlaceMapFrom()`).
     * Nothing is sent when the page is drawn either way: the link is only a link.
     *
     * Any read that fails is a no, as everywhere in this class.
     */
    public static function allowsVideoPlaceLink(): bool
    {
        try {
            $db = App::db();
            $viewerDecision = self::decide(self::MEMBER_MAP, self::factsFor($db, self::viewerId(), Site::id()));
        } catch (\Throwable $e) {
            self::logOnce('whether a video place link may be shown could not be read, so none is shown: ' . $e->getMessage());

            return false;
        }

        return self::markedPlaceMapFrom(true, false, $viewerDecision);
    }

    /**
     * The address a manager's browser opens to see where a video was filmed (D-284),
     * or null when the numbers are not a real place. The ONLY place this host is
     * written for that use: a page calls this and never writes the host. Callers
     * ask `allowsVideoPlaceLink()` first; this builds an address and sends nothing.
     *
     * Both numbers must be real, finite and in range (latitude -90 to 90, longitude
     * -180 to 180) and are written to five decimal places (about a metre), so the
     * address holds nothing but two plain numbers.
     */
    public static function videoPlacePageUrl(float $latitude, float $longitude): ?string
    {
        if (is_finite($latitude) === false || is_finite($longitude) === false
            || $latitude < -90.0 || $latitude > 90.0 || $longitude < -180.0 || $longitude > 180.0) {
            return null;
        }
        $lat = number_format($latitude, 5, '.', '');
        $lon = number_format($longitude, 5, '.', '');

        return 'https://www.openstreetmap.org/?mlat=' . $lat . '&mlon=' . $lon . '#map=17/' . $lat . '/' . $lon;
    }

    /**
     * Point 2 of the meeting-place rule: is the place's host still somebody
     * whose agreement can count? Their account is switched on, they hold a
     * switched-on membership of the group's organisation or are a global
     * administrator (who counts as a member of every organisation, as
     * `membershipsOf()` counts them), AND they are an ACTIVE member of the group
     * itself. Throws on a failed read.
     */
    private static function hostStillCounts(\mysqli $db, int $userId, int $siteId, int $groupId): bool
    {
        $stmt = $db->prepare(
            'SELECT 1 FROM `tblUsers` `u` '
            . 'JOIN `tblSmallGroupMembers` `gm` ON `gm`.`userID` = `u`.`userID` AND `gm`.`groupID` = ? '
            . "AND `gm`.`siteID` = ? AND `gm`.`status` = 'active' "
            . 'LEFT JOIN `tblUserSites` `us` ON `us`.`userID` = `u`.`userID` AND `us`.`siteID` = ? AND `us`.`isActive` = 1 '
            . 'WHERE `u`.`userID` = ? AND `u`.`isActive` = 1 AND (`us`.`userSiteID` IS NOT NULL OR `u`.`isRootAdmin` = 1) '
            . 'LIMIT 1'
        );
        $stmt->bind_param('iiii', $groupId, $siteId, $siteId, $userId);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_assoc() !== null;
        $stmt->close();

        return $found;
    }

    /**
     * Why the person signed in could not give a meeting-place map by ticking
     * the box, in plain words — or '' when nothing in the tiers stands in the
     * way. For the host's own form, so a host is never told a tick will do
     * something the rule will then refuse.
     */
    public static function meetingPlaceTickBlockedFor(): string
    {
        $viewer = self::viewerId();
        if ($viewer === null) {
            return 'nobody is signed in.';
        }
        try {
            $db = App::db();
        } catch (\Throwable $e) {
            return 'the portal could not read the settings that decide this, so it is treated as not allowed.';
        }
        $decision = self::decide(self::MEMBER_MAP, self::factsFor($db, $viewer, Site::id()));
        if (($decision['readable'] ?? false) !== true || ($decision['ceiling'] ?? 0) === 0) {
            return self::refusalReason($decision);
        }
        if (($decision['choice'] ?? null) === self::OFF) {
            return 'you have switched maps off for yourself on your own Outside services page.';
        }

        return '';
    }

    // ✍️ =========================================================================
    // Writers
    // ===========================================================================

    /**
     * 🔒 May the GENERAL settings editor (/settings) change, add or delete this
     * key? No, for every `privacy.outside.` key: its own page holds an
     * organisation to what the installation allows and records the change, and
     * the general editor would do neither. Names are compared without regard to
     * capitals, as the database does.
     */
    public static function lockedInGeneralEditor(string $key): bool
    {
        return strncasecmp(trim($key), 'privacy.outside.', 16) === 0;
    }

    /**
     * Save the INSTALLATION's values. Only fields that ARRIVED are in
     * `$posted` (#677); each must be no, off or on, or nothing is saved.
     *
     * Asks `$globalAdmin` itself as well as the handler: the installation and
     * an organisation may be different parties, so the boundary is stated at
     * the writer too (the #687 precedent).
     *
     * Tightening the installation below what an organisation chose is NOT
     * refused: tightening is the safe direction, and the reader already holds
     * every organisation to the stricter value.
     *
     * @param array<string,string> $posted service => value
     *
     * @return array{saved:bool, type:string, message:string, changes:list<string>}
     */
    public static function saveForInstallation(\mysqli $db, array $posted, bool $globalAdmin): array
    {
        if ($globalAdmin === false) {
            return self::refusal('Only a global administrator can change what the whole installation allows. Nothing was saved.');
        }
        $wanted = self::validated($posted, [self::NO, self::OFF, self::ON]);
        if ($wanted === null) {
            return self::refusal('Each choice has to be "not allowed", "off until a member switches it on" or '
                . '"on until a member switches it off". Nothing was saved.');
        }
        if ($wanted === []) {
            return ['saved' => true, 'type' => 'info', 'message' => 'Nothing was sent to save, so nothing changed.', 'changes' => []];
        }
        $beyond = self::beyondServiceLimit($wanted);
        if ($beyond !== '') {
            return self::refusal($beyond . ' Nothing was saved.');
        }

        try {
            $db->begin_transaction();
            $before  = self::storedAt($db, null, true);
            $changes = [];
            foreach ($wanted as $service => $value) {
                $old = $before[$service] ?? null;
                // "Did it CHANGE" is asked of the value as the page SHOWS it —
                // through capFor(), as the card fills its box — so a stored map
                // "on" (hand-written; it reads as "off") is not rewritten by an
                // untouched Save (#778, round 2).
                if (self::capFor($service, $old) === $value) {
                    continue;
                }
                self::upsert($db, null, $service, $value);
                $changes[] = self::SERVICES[$service]['name'] . ': ' . self::shownStored($old) . ' → ' . $value;
            }
            $db->commit();
        } catch (\Throwable $e) {
            self::rollbackQuietly($db);
            error_log('[WebMS-Intra] OutsideServices: the installation\'s choices could not be saved: ' . $e->getMessage());

            return self::refusal('The database refused the change. Nothing was saved.');
        }
        self::forget();

        return [
            'saved'   => true,
            'type'    => 'success',
            'message' => $changes === [] ? 'Saved. Nothing was different.' : 'Saved for the whole installation.',
            'changes' => $changes,
        ];
    }

    /**
     * Save ONE organisation's values. Only fields that ARRIVED are in
     * `$posted`; each must be inherit, no, off or on.
     *
     *   inherit  DELETES the organisation's own row, so it follows the
     *            installation again (#677: a stored value always wins the merge,
     *            so "follow" can only mean "no row");
     *   a value LOOSER than the installation is REFUSED with the reason, never
     *            quietly lowered (#668) — and only when it CHANGED: a value the
     *            organisation already had, which the installation has since
     *            tightened below, is left as it is (#687's lesson) and the
     *            reader holds it down.
     *
     * The installation's rows are read LIVE and LOCKED inside the transaction
     * that writes (#647, #687), so a concurrent tightening of the installation
     * cannot be missed by the check.
     *
     * @param array<string,string> $posted service => value
     *
     * @return array{saved:bool, type:string, message:string, changes:list<string>}
     */
    public static function saveForOrganisation(\mysqli $db, int $siteId, array $posted): array
    {
        if ($siteId <= 0) {
            return self::refusal('No organisation is open. Nothing was saved.');
        }
        $wanted = self::validated($posted, [self::INHERIT, self::NO, self::OFF, self::ON]);
        if ($wanted === null) {
            return self::refusal('Each choice has to be "follow the installation", "not allowed", "off until a member '
                . 'switches it on" or "on until a member switches it off". Nothing was saved.');
        }
        if ($wanted === []) {
            return ['saved' => true, 'type' => 'info', 'message' => 'Nothing was sent to save, so nothing changed.', 'changes' => []];
        }
        $beyond = self::beyondServiceLimit($wanted);
        if ($beyond !== '') {
            return self::refusal($beyond . ' Nothing was saved.');
        }

        try {
            $db->begin_transaction();
            $installation = self::storedAt($db, null, true);
            $own          = self::storedAt($db, $siteId, true);

            $refusals = [];
            foreach ($wanted as $service => $value) {
                if ($value === self::INHERIT) {
                    continue;
                }
                // 🧾 "Did it CHANGE" (#687) is asked of the value as the CARD
                //    SHOWS it: through capFor(), exactly as the page fills its
                //    box. Comparing the RAW row instead made a stored map "on"
                //    (shown as "off") read as changed on an untouched Save, judged
                //    against an installation "no", and refused the WHOLE save —
                //    losing a picture change made on the same form (#778, round 2).
                if (self::capFor($service, $own[$service] ?? null) === $value) {
                    continue;
                }
                $allowed = self::rank(self::capFor($service, $installation[$service] ?? null));
                if (self::rank($value) > $allowed) {
                    $refusals[] = '"' . self::SERVICES[$service]['name'] . '" cannot be set to "' . self::longWord($value)
                        . '": the installation allows no more than "' . self::longWord(self::word($allowed)) . '"';
                }
            }
            if ($refusals !== []) {
                $db->rollback();

                return self::refusal('An organisation may hold itself to less than the installation allows, never to '
                    . 'more. ' . implode('; ', $refusals) . '. Nothing was saved.');
            }

            $changes = [];
            foreach ($wanted as $service => $value) {
                $old = $own[$service] ?? null;
                if ($value === self::INHERIT) {
                    if ($old === null) {
                        continue;
                    }
                    self::deleteOrganisationRow($db, $siteId, $service);
                    $changes[] = self::SERVICES[$service]['name'] . ': ' . self::shownStored($old) . ' → follow the installation';
                    continue;
                }
                if (self::capFor($service, $old) === $value) {
                    continue;
                }
                self::upsert($db, $siteId, $service, $value);
                $changes[] = self::SERVICES[$service]['name'] . ': '
                    . ($old === null ? 'follow the installation' : self::shownStored($old)) . ' → ' . $value;
            }
            $db->commit();
        } catch (\Throwable $e) {
            self::rollbackQuietly($db);
            error_log('[WebMS-Intra] OutsideServices: organisation #' . $siteId . '\'s choices could not be saved: ' . $e->getMessage());

            return self::refusal('The database refused the change. Nothing was saved.');
        }
        self::forget();

        return [
            'saved'   => true,
            'type'    => 'success',
            'message' => $changes === [] ? 'Saved. Nothing was different.' : 'Saved for this organisation.',
            'changes' => $changes,
        ];
    }

    /**
     * Save ONE member's own choices. Only services that ARRIVED are touched,
     * one row each — never a rebuilt list of all of them, which is how #667's
     * page wiped the choices it did not draw.
     *
     *   keep    "keep my earlier choice": the service is left alone;
     *   follow  DELETES the member's row, so the organisations decide;
     *   off     always applied;
     *   on      equal to the STORED choice: not a change, so neither refused nor
     *           written (#687); a real change to "on" is REFUSED where the
     *           member's ceiling is `no` (or cannot be read), naming who refuses.
     *
     * A WITHDRAWAL OF CONSENT IS NEVER LOST (the owner's stronger reading of
     * D-058, round 4 of the independent check). A press is not all-or-nothing
     * any more: every "off" and every CHANGED "follow" is applied, and only the
     * "on" changes that are above the ceiling are refused — those services are
     * left exactly as they were. (Since #815, also not written: a control sent
     * back exactly as the page drew it, and, in a post with no drawn value, an
     * "on" or a "follow" over a stored "off" — see "AN OLDER TAB" below.) The message says both what was saved and what was
     * refused and why. It used to refuse the whole press, so a real "on" made
     * stale by an organisation tightening while the page was open took an "off"
     * beside it down with it.
     *
     * "Is this a change?" is answered from the member's STORED choices, read on
     * their own (`memberChoices()`), so it is still answered when the ceiling
     * cannot be read. With the ceiling unreadable every withdrawal is applied,
     * every real "on" is refused, and the message says the settings could not be
     * read (round 4: reading the stored choice out of the ceiling's facts lost
     * it when that read failed, refused an untouched "on" and the "off" beside
     * it, with an untrue message). The ceiling is read LIVE from the database,
     * not from this request's memory.
     *
     * TWO SAVES AT ONCE ARE SERIALISED (round 5): one transaction, which first
     * locks the member's own `tblUsers` row and only then reads what is stored,
     * with an ORDINARY read whose snapshot is taken after that lock (round 6: a
     * locking read deadlocked two DIFFERENT members saving at once); and an
     * "off" is always written. A lock wait that runs out is rolled back and said
     * plainly ("another change to your account was being saved at the same
     * moment").
     *
     * AN OLDER TAB CANNOT UNDO A CHANGE MADE SINCE (#815; #875's shape, the
     * newsletter choice). The member page draws, beside each control, the value
     * it was DRAWN with (`drawnMarkerName()`), and the handler passes those in
     * `$drawn`. A control sent back exactly as drawn was not touched, so it is
     * left ALONE — even when the stored choice has changed since the page was
     * drawn. Before this, a member who switched a service OFF in one tab and
     * then pressed Save in an older tab still showing "On" wrote "on" again,
     * re-granting consent they had just withdrawn, with nothing to tell them.
     * Now the older tab writes nothing for that service and the message SAYS
     * it was changed after the page was opened and what is in force now. A
     * control the member CHANGED is saved as before — that is a decision made
     * on the page they are looking at.
     *   A value posted with NO drawn value beside it (a page drawn before this
     *   change, or a hand-made request) cannot be told apart from a stale one,
     *   so it is judged by its EFFECT, never by its word (round 2 of #815's
     *   check — the first version judged by word and lost a withdrawal):
     *     - APPLIED when it can only make LESS shared: every "off" (a
     *       withdrawal of consent is never lost, round 4's rule), and a
     *       "follow" over a stored "on". Dropping an explicit "on" can never
     *       widen sharing, now or later: where the organisations' default is
     *       off it IS a withdrawal (measured: stored "on", default off — the
     *       first version kept the member's photo going out and said the page
     *       was out of date), and where the default is on nothing changes.
     *     - HELD BACK, with "open the page again", when it could turn sharing
     *       ON: every "on", and a "follow" over a stored "off" — which, now or
     *       when an organisation's default later becomes "on", switches back
     *       on what the member switched off. A "follow" over nothing stored
     *       changes nothing and is passed over silently.
     *     - An "on" above the ceiling is still REFUSED with its reason, as
     *       before: the page draws no control there, so only a hand-made
     *       request sends one.
     * `$drawn` = null means "no page was involved" (a caller with no form, such
     * as a test or a future API): every posted value is treated as a change, as
     * it always was. The member page's handler always passes an array.
     *
     * @param array<string,string>      $posted service => value
     * @param array<string,string>|null $drawn  service => the value its control
     *                                          was drawn with; null = no page
     *
     * @return array{saved:bool, type:string, message:string, changes:list<string>, refused:list<string>}
     */
    public static function saveMemberChoice(\mysqli $db, int $userId, int $openSiteId, array $posted, ?array $drawn = null): array
    {
        if ($userId <= 0) {
            return self::refusal('You are not signed in. Nothing was saved.') + ['refused' => []];
        }
        // "Keep my earlier choice" means: this service was not touched.
        $posted = array_filter($posted, static fn ($value): bool => $value !== self::KEEP);
        $wanted = self::validated($posted, [self::FOLLOW, self::ON, self::OFF]);
        if ($wanted === null) {
            return self::refusal('Each choice has to be "follow my organisations", "on" or "off". Nothing was saved.') + ['refused' => []];
        }
        // 🪟 #815: which posted values were left exactly as the page drew them
        //    ($untouched, service => the value drawn) — taken out here and never
        //    written — and which came from a page with NO drawn value beside them
        //    ($unmarked, service => true). An unmarked "off" is applied as ever;
        //    an unmarked "on" or "follow" stays in the press so that one ABOVE the
        //    ceiling is still refused with its reason (the page draws no control
        //    there, so only a hand-made request sends one, and the refusal is the
        //    honest answer); step 3 then APPLIES one that can only make less
        //    shared and HOLDS BACK one that could turn sharing on. The sentences
        //    are worked out under the lock, from what is stored THEN.
        $untouched = [];
        $unmarked  = [];
        if ($drawn !== null) {
            foreach ($wanted as $service => $value) {
                $was = $drawn[$service] ?? null;
                if (is_string($was) === true && in_array($was, [self::FOLLOW, self::ON, self::OFF, self::KEEP], true) === true) {
                    if ($was === $value) {
                        $untouched[$service] = $was;
                        unset($wanted[$service]);
                    }
                    continue;
                }
                if ($value !== self::OFF) {
                    $unmarked[$service] = true;
                }
            }
        }
        if ($wanted === [] && $untouched === []) {
            return ['saved' => true, 'type' => 'info', 'message' => 'Nothing was sent to save, so nothing changed.', 'changes' => [], 'refused' => []];
        }

        // 🔒 ONE TRANSACTION, AND ITS FIRST ACT IS THE LOCK (#778 round 5; the
        //    #728 shape). Two saves at once used to read the stored choices
        //    OUTSIDE any transaction, each skip the "off" it believed was
        //    already stored, and so end with BOTH services on while each tab was
        //    told "saved" — a state neither asked for, and a lost withdrawal.
        //    The lock is on the member's own `tblUsers` row, the PARENT, because
        //    the preference rows being guarded may not exist yet. A lock outside
        //    a transaction is decoration (#697), so the transaction starts first;
        //    the stored choices are then read INSIDE it, after the lock (see
        //    step 1 for why an ordinary read is fresh there). A lock wait that
        //    runs out, or a deadlock, throws; it is caught below and ROLLED BACK
        //    with an honest message (#694 round 3: never leave the transaction
        //    open — `Logger::db()` shares this connection, so a refusal record
        //    written into an open transaction would be lost with it).
        $apply   = [];
        $refused = [];
        $changes = [];
        $stage   = 'lock';
        try {
            $db->begin_transaction();
            $lock = $db->prepare('SELECT `userID` FROM `tblUsers` WHERE `userID` = ? FOR UPDATE');
            $lock->bind_param('i', $userId);
            $lock->execute();
            $lock->get_result();
            $lock->close();

            // 1. What the member has STORED, read AFTER the lock with an ORDINARY
            //    read. It is fresh because of the ORDER, at both usual levels:
            //      REPEATABLE READ (the default): this is the transaction's first
            //        plain read, and InnoDB takes a transaction's snapshot at its
            //        first plain read — after the lock on the member's own row
            //        above (measured on MySQL 8.0/8.4 and MariaDB 11.4/12.3);
            //      READ COMMITTED: every plain read sees what is committed at
            //        that moment, and this one runs after the lock.
            //    Either way it sees every save of this member's that committed
            //    before we got the lock, and none can commit while we hold it.
            //    (Under SERIALIZABLE, which the portal promises nothing about,
            //    plain reads take shared locks; one neighbour deadlock in 60
            //    was measured on MySQL 8.0 there.) Round 5 used a LOCKING read here instead;
            //    that took gap locks reaching the next member's rows, and two
            //    DIFFERENT members saving at once deadlocked 36-40 times in 40
            //    (round 6, measured). Moving this read before the lock would
            //    silently lose that freshness — section T's T07 pins it.
            //    If this fails the writes would fail too, so nothing is attempted.
            $stage  = 'stored';
            $stored = self::memberChoices($db, $userId);

            // 🪟 #815: a control left as drawn whose stored choice has changed
            //    since the page was drawn — in another tab, or by anything else.
            //    Nothing is written for it; the member is told what is in force,
            //    so nobody believes the Save put back what the old page showed.
            //    "follow" was drawn for "nothing stored"; "keep" never comes
            //    here (it is filtered out above).
            $notes = [];
            foreach ($untouched as $service => $was) {
                $wasStored = $was === self::FOLLOW ? null : $was;
                $nowStored = $stored[$service] ?? null;
                if ($wasStored !== $nowStored) {
                    $notes[] = '"' . self::SERVICES[$service]['name'] . '" was changed after this page was opened, so it '
                        . 'was left as it is now: ' . ($nowStored === null ? 'follow my organisations' : $nowStored) . '.';
                }
            }

            // 2. The ceiling. A failed read counts as "not allowed": withdrawals
            //    need no ceiling; a real "on" cannot be granted on a failed read.
            $stage = 'ceiling';
            try {
                $facts = self::readFacts($db, $userId, $openSiteId, true);
            } catch (\Throwable $e) {
                error_log('[WebMS-Intra] OutsideServices: member #' . $userId . '\'s ceiling could not be read: ' . $e->getMessage());
                $facts = ['readable' => false, 'installation' => [], 'organisations' => [], 'member' => []];
            }

            // 3. Sort the press: what is applied, and which real "on" is refused.
            foreach ($wanted as $service => $value) {
                $old = $stored[$service] ?? null;
                if ($value === self::ON) {
                    if ($old === self::ON) {
                        continue; // not a change: neither refused nor written
                    }
                    $decision = self::decide($service, $facts);
                    if ($decision['ceiling'] === 0) {
                        $refused[] = '"' . self::SERVICES[$service]['name'] . '" was not switched on, because '
                            . self::refusalReason($decision);
                        continue; // left exactly as it was
                    }
                }
                // 🪟 #815: a value from a page that drew none beside it cannot be
                //    told from an older tab's, so it is judged by its EFFECT (see
                //    the docblock). A "follow" over a stored "on" can only make
                //    LESS shared — it drops an explicit grant — so it is applied
                //    like an "off". Anything that could turn sharing ON (an "on",
                //    or a "follow" over a stored "off") is held back and the
                //    member told to open the page again. ("follow" over nothing
                //    stored changes nothing, so it needs no sentence.)
                //    WHY BY STORED CHOICE AND NOT BY TODAY'S CEILING: a "follow"
                //    over "off" may share nothing today and start sharing the
                //    day an organisation's default becomes "on"; asking what is
                //    stored answers for later too.
                if (isset($unmarked[$service]) === true) {
                    if ($value === self::FOLLOW && $old === null) {
                        continue;
                    }
                    if ($value === self::FOLLOW && $old === self::ON) {
                        $apply[$service] = $value;
                        continue;
                    }
                    $notes[] = '"' . self::SERVICES[$service]['name'] . '" was not changed, because the page you saved '
                        . 'was out of date. Open it again and choose once more.';
                    continue;
                }
                $apply[$service] = $value;
            }

            // 4. Write what is applied.
            $stage = 'write';
            foreach ($apply as $service => $value) {
                $old = $stored[$service] ?? null;
                if ($value === self::FOLLOW) {
                    // Nothing stored: nothing to delete. The DELETE is skipped,
                    // not merely harmless — on a row that does not exist it
                    // takes a GAP lock reaching the NEXT member's rows, and two
                    // different members saving at once then deadlocked (round 6).
                    if ($old === null) {
                        continue;
                    }
                    $stmt = $db->prepare('DELETE FROM `tblUserOutsideServicePref` WHERE `userID` = ? AND `serviceKey` = ?');
                    $stmt->bind_param('is', $userId, $service);
                    $stmt->execute();
                    $gone = $stmt->affected_rows;
                    $stmt->close();
                    if ($gone > 0) {
                        $changes[] = self::SERVICES[$service]['name'] . ': follow my organisations';
                    }
                    continue;
                }
                // 🧷 A BELT AS WELL AS THE LOCK: an "off" is ALWAYS written, even
                //    when it is already stored, so no earlier read can make a
                //    withdrawal "not a change" and drop it. It is LISTED as a
                //    change only when it was not already stored, so an untouched
                //    "off" is no fresh consent record (H31).
                if ($old === $value && $value !== self::OFF) {
                    continue;
                }
                $stmt = $db->prepare(
                    'INSERT INTO `tblUserOutsideServicePref` (`userID`, `serviceKey`, `choice`) VALUES (?, ?, ?) '
                    . 'ON DUPLICATE KEY UPDATE `choice` = VALUES(`choice`)'
                );
                $stmt->bind_param('iss', $userId, $service, $value);
                $stmt->execute();
                $stmt->close();
                if ($old !== $value) {
                    $changes[] = self::SERVICES[$service]['name'] . ': ' . $value;
                }
            }
            $db->commit();
        } catch (\Throwable $e) {
            self::rollbackQuietly($db);
            error_log('[WebMS-Intra] OutsideServices: member #' . $userId . '\'s choices could not be saved (' . $stage . '): ' . $e->getMessage());
            $refusedLines = $refused === [] ? '' : ' ' . implode(' ', $refused);
            if ((int) $e->getCode() === 1205 || (int) $e->getCode() === 1213) {
                // "Another change to your ACCOUNT": the other writer may be a
                //    profile edit or anything else touching the member's row,
                //    not necessarily another save of these choices (round 6).
                return self::refusal('Another change to your account was being saved at the same moment, and this one '
                    . 'could not wait for it. Nothing was saved; please try again.' . $refusedLines) + ['refused' => $refused];
            }
            if ($stage === 'stored') {
                return self::refusal('Your choices could not be read, so nothing was saved. Please try again.') + ['refused' => []];
            }

            return self::refusal('The database refused the change. Nothing was saved.' . $refusedLines) + ['refused' => $refused];
        }
        self::forget();

        // 🪟 #815's sentences go at the end of whichever message is given, and
        //    make it a warning: something the member may have expected to
        //    happen did not.
        $noteWords = $notes === [] ? '' : ' ' . implode(' ', $notes);
        if ($refused === []) {
            return [
                'saved'   => true,
                'type'    => $notes === [] ? 'success' : 'warning',
                'message' => ($changes === [] ? 'Saved. Nothing was different.' : 'Your choices are saved.') . $noteWords,
                'changes' => $changes,
                'refused' => [],
            ];
        }

        $savedPart = $changes === []
            ? 'Nothing was saved.'
            : 'Saved: ' . implode('; ', $changes) . '.';

        return [
            'saved'   => $changes !== [],
            'type'    => 'warning',
            'message' => $savedPart . ' ' . implode(' ', $refused) . $noteWords,
            'changes' => $changes,
            'refused' => $refused,
        ];
    }

    /**
     * 🪟 The name of the hidden field carrying the value a member-page control
     * was DRAWN with (#815). The page writes it and the handler reads it from
     * this one name, so the two cannot drift apart.
     */
    public static function drawnMarkerName(string $service): string
    {
        return 'drawn_' . $service;
    }

    /**
     * How many LEVELS refuse a service: the installation (one, if it says no)
     * plus each organisation that says no. For "if that changed" / "if those
     * changed" on the member page.
     *
     * @param array<string,mixed> $decision From decide().
     */
    public static function refuserCount(array $decision): int
    {
        if (($decision['readable'] ?? false) !== true) {
            return 1;
        }

        return (($decision['installation'] ?? 0) === 0 ? 1 : 0) + count($decision['refusedBy'] ?? []);
    }

    /**
     * Why a service is not allowed for somebody, in plain words. Names the
     * organisations that refuse; the installation is named as "whoever runs this
     * portal", because the people running it may not be any organisation.
     *
     * @param array<string,mixed> $decision From decide().
     */
    public static function refusalReason(array $decision): string
    {
        if (($decision['readable'] ?? false) !== true) {
            return 'the portal could not read the settings that decide this, so it is treated as not allowed.';
        }
        // Every level that refuses is named — never only the first found, or a
        // member told "whoever runs this portal" would expect a change there to
        // be enough (#778, round 4).
        $parts = [];
        if (($decision['installation'] ?? 0) === 0) {
            $parts[] = 'whoever runs this portal does not allow it for anybody';
        }
        $by = $decision['refusedBy'] ?? [];
        if ($by !== []) {
            $parts[] = (count($by) === 1 ? 'an organisation you belong to, ' : 'organisations you belong to, ')
                . implode(', ', $by) . ', ' . (count($by) === 1 ? 'does' : 'do') . ' not allow it';
        }
        if ($parts === []) {
            return 'it is not allowed.';
        }

        return implode(', and ', $parts) . '.';
    }

    /** The longer words for a value, as the pages show them. */
    public static function longWord(string $value): string
    {
        return match ($value) {
            self::ON      => 'on until a member switches it off',
            self::OFF     => 'off until a member switches it on',
            self::NO      => 'not allowed',
            self::INHERIT => 'follow the installation',
            self::FOLLOW  => 'follow my organisations',
            default       => $value,
        };
    }

    /**
     * What one level stores for every service: the installation (null) or one
     * organisation's OWN rows. Values exactly as stored; a missing row is
     * absent from the answer. For the pages' prefill and the writers.
     *
     * @return array<string,string>
     */
    public static function storedAt(\mysqli $db, ?int $siteId, bool $lock = false): array
    {
        $keys   = self::settingKeys();
        $marks  = implode(', ', array_fill(0, count($keys), '?'));
        $where  = $siteId === null ? '`siteScope` = -1' : '`siteID` = ?';
        $stmt   = $db->prepare(
            'SELECT `settingKey`, `settingValue` FROM `tblSettings` WHERE `settingKey` IN (' . $marks . ') AND ' . $where
            . ($lock === true ? ' FOR UPDATE' : '')
        );
        $types  = str_repeat('s', count($keys));
        $params = $keys;
        if ($siteId !== null) {
            $types   .= 'i';
            $params[] = $siteId;
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        $found  = [];
        while ($row = $result->fetch_assoc()) {
            $service = self::serviceForKey((string) $row['settingKey']);
            if ($service !== null) {
                $found[$service] = (string) ($row['settingValue'] ?? '');
            }
        }
        $stmt->close();

        return $found;
    }

    /**
     * The member's own stored choices, cleaned ('on'/'off'). Read ONLY by
     * saveMemberChoice(), which asks it "is this a change?" (the member page
     * reads the choices through factsFor() and readFacts()' own query).
     *
     * An ORDINARY read, never a locking one, and there is deliberately no option
     * to make it one (round 8 removed a `$lock` parameter nothing used): a
     * locking read of "every row for this member" takes a gap lock reaching the
     * next member's rows, which deadlocked two members saving at once (round 6).
     * The writer relies on its parent-row lock and the read ORDER instead.
     *
     * @return array<string,string>
     */
    public static function memberChoices(\mysqli $db, int $userId): array
    {
        $stmt = $db->prepare('SELECT `serviceKey`, `choice` FROM `tblUserOutsideServicePref` WHERE `userID` = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        $found  = [];
        while ($row = $result->fetch_assoc()) {
            $service = (string) $row['serviceKey'];
            if (isset(self::SERVICES[$service]) === true) {
                $found[$service] = (string) self::choiceFrom((string) $row['choice']);
            }
        }
        $stmt->close();

        return $found;
    }

    // 🛠️ =========================================================================
    // Internal helpers
    // ===========================================================================

    /**
     * Read the facts. `$live` reads the installation from the DATABASE rather
     * than the request's settings layer (the writers want what is stored now).
     * Throws on any failure; factsFor() turns that into "unreadable".
     *
     * @return array<string,mixed>
     */
    private static function readFacts(\mysqli $db, ?int $userId, int $openSiteId, bool $live): array
    {
        // 1. The installation.
        $installation = [];
        if ($live === true) {
            $installation = self::storedAt($db, null);
        } else {
            $layer = InstallationSettings::layerOrNull();
            if ($layer === null) {
                throw new \RuntimeException('the installation-wide settings were not loaded at start-up');
            }
            foreach (self::SERVICES as $service => $about) {
                $value = self::layerValue($layer, $about['setting']);
                if ($value !== null) {
                    $installation[$service] = $value;
                }
            }
        }

        // 2. The organisations: the open one, and every one the person belongs to.
        $siteIds = [];
        if ($openSiteId > 0) {
            $siteIds[$openSiteId] = true;
        }
        if ($userId !== null && $userId > 0) {
            foreach (self::membershipsOf($db, $userId) as $own) {
                $siteIds[$own] = true;
            }
        }
        $organisations = [];
        if ($siteIds !== []) {
            $ids       = array_map('intval', array_keys($siteIds));
            $keys      = self::settingKeys();
            $siteMarks = implode(', ', array_fill(0, count($ids), '?'));
            $keyMarks  = implode(', ', array_fill(0, count($keys), '?'));
            $stmt = $db->prepare(
                'SELECT `s`.`siteID`, `s`.`siteName`, `st`.`settingKey`, `st`.`settingValue` '
                . 'FROM `tblSites` `s` '
                . 'LEFT JOIN `tblSettings` `st` ON `st`.`siteID` = `s`.`siteID` AND `st`.`settingKey` IN (' . $keyMarks . ') '
                . 'WHERE `s`.`siteID` IN (' . $siteMarks . ')'
            );
            $params = array_merge($keys, $ids);
            $stmt->bind_param(str_repeat('s', count($keys)) . str_repeat('i', count($ids)), ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            $bySite = [];
            while ($row = $result->fetch_assoc()) {
                $id = (int) $row['siteID'];
                if (isset($bySite[$id]) === false) {
                    $bySite[$id] = ['siteID' => $id, 'name' => (string) $row['siteName'], 'values' => []];
                }
                if ($row['settingKey'] !== null) {
                    $service = self::serviceForKey((string) $row['settingKey']);
                    if ($service !== null) {
                        $bySite[$id]['values'][$service] = (string) ($row['settingValue'] ?? '');
                    }
                }
            }
            $stmt->close();
            $organisations = array_values($bySite);
        }

        // 3. The person's own choices.
        $member = [];
        if ($userId !== null && $userId > 0) {
            $stmt = $db->prepare('SELECT `serviceKey`, `choice` FROM `tblUserOutsideServicePref` WHERE `userID` = ?');
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $member[(string) $row['serviceKey']] = (string) $row['choice'];
            }
            $stmt->close();
        }

        return ['readable' => true, 'installation' => $installation, 'organisations' => $organisations, 'member' => $member];
    }

    /**
     * 🏢 Every organisation a person belongs to, FOR THIS RULE.
     *
     * NOT `Site::organisationsFor()`, deliberately. That answers "which
     * organisations may this person use", so it returns nothing for an account
     * that has been switched off (`tblUsers.isActive = 0`) and skips an
     * organisation that is itself switched off. Both are right for choosing an
     * organisation and wrong here: a switched-off account keeps its memberships
     * (`admin/users/save.php` changes `isActive` alone), the directory still
     * shows such a person, and organisation B's "no" is about them whether or not
     * they can sign in today. Using that answer dropped B's "no" for exactly
     * such a person (#778, round 1 of the independent check).
     *
     * What still counts as "no longer a member" is a membership row switched off
     * (`tblUserSites.isActive = 0`): that is how a person is taken out of an
     * organisation. A global administrator counts as a member of every
     * organisation, as `organisationsFor()` counts them; the strictest of all of
     * them is the conservative reading.
     *
     * @return list<int>
     */
    private static function membershipsOf(\mysqli $db, int $userId): array
    {
        $stmt = $db->prepare(
            'SELECT `s`.`siteID` FROM `tblSites` `s` '
            . 'LEFT JOIN `tblUserSites` `us` ON `us`.`siteID` = `s`.`siteID` AND `us`.`userID` = ? AND `us`.`isActive` = 1 '
            . 'LEFT JOIN `tblUsers` `u` ON `u`.`userID` = ? '
            . 'WHERE `us`.`userSiteID` IS NOT NULL OR `u`.`isRootAdmin` = 1'
        );
        $stmt->bind_param('ii', $userId, $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        $ids    = [];
        while ($row = $result->fetch_assoc()) {
            $ids[] = (int) $row['siteID'];
        }
        $stmt->close();

        return $ids;
    }

    /** One value out of the nested settings layer, or null. */
    private static function layerValue(array $layer, string $dotKey): ?string
    {
        $node = $layer;
        foreach (explode('.', $dotKey) as $part) {
            if (is_array($node) === false || array_key_exists($part, $node) === false) {
                return null;
            }
            $node = $node[$part];
        }

        return is_scalar($node) === true ? (string) $node : null;
    }

    /** @return list<string> Every service's settings key. */
    private static function settingKeys(): array
    {
        return array_values(array_map(static fn (array $about): string => $about['setting'], self::SERVICES));
    }

    /** The service a settings key belongs to, ignoring capitals as the database does. */
    private static function serviceForKey(string $key): ?string
    {
        foreach (self::SERVICES as $service => $about) {
            if (strcasecmp($about['setting'], $key) === 0) {
                return $service;
            }
        }

        return null;
    }

    /**
     * Only known services, each with an allowed value; null if anything posted is
     * outside that, so a mistyped value refuses the whole save.
     *
     * @param array<string,mixed> $posted
     * @param list<string>        $allowed
     *
     * @return array<string,string>|null
     */
    private static function validated(array $posted, array $allowed): ?array
    {
        $out = [];
        foreach ($posted as $service => $value) {
            if (isset(self::SERVICES[$service]) === false || is_string($value) === false
                || in_array($value, $allowed, true) === false) {
                return null;
            }
            $out[(string) $service] = $value;
        }

        return $out;
    }

    /**
     * The refusal for a level value above what the SERVICE allows at all (a map
     * "on until a member switches it off", D-072), or '' when there is none.
     * Asked of every posted value, changed or not: the pages never offer such a
     * value, so only a hand-made request can carry one.
     *
     * @param array<string,string> $wanted
     */
    private static function beyondServiceLimit(array $wanted): string
    {
        $refusals = [];
        foreach ($wanted as $service => $value) {
            if (in_array($value, [self::NO, self::OFF, self::ON], true) === false) {
                continue;
            }
            if (in_array($value, self::levelValuesFor($service), true) === false) {
                $refusals[] = '"' . self::SERVICES[$service]['name'] . '" cannot be set to "' . self::longWord($value)
                    . '": a map of a member\'s home is drawn only once that member has switched it on themselves, so it '
                    . 'can be allowed ("off until a member switches it on") or not allowed, never on by default';
            }
        }

        return implode('; ', $refusals) === '' ? '' : implode('; ', $refusals) . '.';
    }

    /** Write one row at one level (null = the installation). */
    private static function upsert(\mysqli $db, ?int $siteId, string $service, string $value): void
    {
        $key  = self::SERVICES[$service]['setting'];
        $stmt = $db->prepare(
            'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`, `updatedAt`) '
            . 'VALUES (?, ?, ?, ?, 0, NOW()) '
            . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`), `updatedAt` = NOW()'
        );
        $default = self::OFF;
        $stmt->bind_param('isss', $siteId, $key, $value, $default);
        $stmt->execute();
        $stmt->close();
    }

    /** Remove an organisation's own row, so it follows the installation again. */
    private static function deleteOrganisationRow(\mysqli $db, int $siteId, string $service): void
    {
        $key  = self::SERVICES[$service]['setting'];
        $stmt = $db->prepare('DELETE FROM `tblSettings` WHERE `siteID` = ? AND `settingKey` = ?');
        $stmt->bind_param('is', $siteId, $key);
        $stmt->execute();
        $stmt->close();
    }

    /** The person signed in, or null. */
    private static function viewerId(): ?int
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return null;
        }
        $id = (int) ($_SESSION['user_id'] ?? 0);

        return $id > 0 ? $id : null;
    }

    /** How a stored value reads in a list of changes. */
    private static function shownStored(?string $stored): string
    {
        if ($stored === null) {
            return '(nothing stored)';
        }

        return self::word(self::rank($stored));
    }

    /** @return array{saved:bool, type:string, message:string, changes:list<string>} */
    private static function refusal(string $why): array
    {
        return ['saved' => false, 'type' => 'danger', 'message' => $why, 'changes' => []];
    }

    private static function rollbackQuietly(\mysqli $db): void
    {
        try {
            $db->rollback();
        } catch (\Throwable $ignored) {
            // Nothing more can be done; the caller reports the failure.
        }
    }

    private static function logOnce(string $line): void
    {
        if (self::$logged === true) {
            return;
        }
        self::$logged = true;
        error_log('[WebMS-Intra] OutsideServices: ' . $line);
    }
}
