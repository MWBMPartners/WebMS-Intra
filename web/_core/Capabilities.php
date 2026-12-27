<?php
// Path: _core/Capabilities.php
/**
 * -----------------------------------------------------------------------------
 * What opens a door, and which roles open it 🚪 (#727)
 * -----------------------------------------------------------------------------
 * The ONE place a "capability" is declared, the ONE place an organisation's
 * chosen set of roles for one is read or written, and the ONE place the
 * question "may this person do this?" is answered. Nothing else may keep a
 * second copy of any of the three.
 *
 * WHY THIS EXISTS
 * -------------------------------------------------------------------------
 * Every gate in the portal is a line of PHP: `App::hasRole('treasurer')`.
 *
 * ⚠️ DO NOT COUNT THEM WITH `grep`, AND THE EARLIER VERSION OF THIS HEADER
 *    TOLD YOU TO. It recommended
 *        grep -rhoE "App::hasRole\(" web --include='*.php' | wc -l
 *    and called its answer "the real figure". That command counts every
 *    mention in a comment or a docblock as well as every call: it returned
 *    87 on commit `b12ff44` where the tokeniser found 65 calls, and it
 *    returns a smaller number on this working tree than it did before the
 *    gates were converted, because converting one leaves a comment behind
 *    naming the gate it replaced. Count the CALLS, with PHP's own tokeniser
 *    and comments dropped — `tools/role-gate-count.php` does exactly that
 *    and prints the literal / non-literal split as well. A customer on
 *    shared hosting cannot edit PHP,
 * so a role they created could RECORD that somebody holds a responsibility
 * and could never OPEN A DOOR. The owner asked for that on 3 November 2026:
 * "We need to avoid hardcoding gating of features, and should have
 * flexibility to have gating assigned to roles (single or many roles) as
 * needed in a flexible way."
 *
 * A CAPABILITY IS NOT A PAGE, AND IT IS COARSE ON PURPOSE
 * -------------------------------------------------------------------------
 * Gating by address would break the moment a page moved, and several gates
 * are inside a page (a button, a column). Worse, by far the largest group of
 * literal gates named ONE role — the asset register. Measured on commit
 * `b12ff44` with `tools/role-gate-count.php asset_manager`, before this
 * package converted them: 37 calls in 36 files, out of 61 literal calls
 * altogether, so one role accounted for well over half of every gate in the
 * portal. "Make each call site configurable" would therefore have offered a
 * customer dozens of switches with the same answer repeated down most of
 * them. A capability is instead a thing a person recognises ("manage the
 * asset register"), named here, and it may cover many call sites.
 * `assets.manage`'s own `askedAt` list is the proof of that: one capability,
 * and the audit check counts the paths so no number here can go stale.
 *
 * ⚠️ THAT GREP NO LONGER FINDS THE GATES, which is worth knowing before
 *    anybody re-runs it and concludes the work was not done.
 *    `grep -rn "App::hasRole('asset_manager')" web --include='*.php'` returns
 *    19 hits on this working tree and EVERY ONE IS A COMMENT — the line each
 *    converted file keeps, saying which gate the capability replaced. Zero
 *    are calls. Use the tokeniser.
 *
 * WHO GETS IN WITHOUT A ROLE (and do not count the capabilities here — this
 * heading said "THE SIX" and #739 made it twelve)
 * -------------------------------------------------------------------------
 * The owner settled this on 3 November 2026: "Five, plus #724's review. then
 * all remaining features pointable as gated features, all standard roles'
 * gates. with organisational global admin having automatic access to
 * everything, who can then re-assign later."
 *
 * So the five named that day — the asset register, the pastoral care
 * register, children's check-in, the expenses treasury and the livestream
 * chat — all declare `globalAdminFallsOpen => true`, which keeps each
 * converted gate answering EXACTLY what `App::hasRole()` answered before it.
 * `erasure.review` keeps FALSE, which is #724's deliberate exception and the
 * one place a global administrator is refused. The two answers are opposite,
 * which is why no field has a default: see `DECLARED_FIELDS`.
 *
 * ⚠️ #739 CONVERTED THE REST (4 November 2026), so the registry now holds
 *    twelve capabilities rather than six. Three `App::hasRole()` calls are
 *    left under `web/` and every one of them is named, with its reason, in
 *    `tools/audit-checks/check_no_new_role_gates.py` — two take their key
 *    from a row a customer filled in and so cannot be a capability at all,
 *    and the third is a no-op (see the `photos.staff` entry). That check is
 *    a hard gate and fails BOTH ways, so a NEW hard-coded gate cannot be
 *    added and a listed exception cannot quietly stop being true. A gate not
 *    named in an `askedAt` list below is still hard-coded, and
 *    `check_capability_registry.py` fails if a gate is converted without
 *    being written down.
 *
 * ANY-OF, NEVER ALL-OF
 * -------------------------------------------------------------------------
 * A capability holds zero or more role keys and holding ANY ONE of them opens
 * the door (the owner, 3 November 2026). All-of would be a different feature
 * — a two-person rule — and nothing asks for it. If it is ever wanted it is a
 * new flag on the entry, never a change of meaning here, because every
 * existing mapping would change meaning overnight.
 *
 * AN ORGANISATION THAT NEVER OPENS THE PAGE SEES NO CHANGE
 * -------------------------------------------------------------------------
 * With no stored choice, a capability's roles are the `standard` list in its
 * own entry below — the same key the hard-coded gate used. That is the only
 * way this could be shipped safely: #499's "fail closed" was built first and
 * locked members out.
 *
 * THE EMPTY SET IS A DECISION, AND THERE IS NO "CANNOT BE EMPTIED" FLAG
 * -------------------------------------------------------------------------
 * Zero roles is allowed, it means exactly what each entry's `emptyMeans`
 * says, and the page makes somebody confirm it in as many words before it is
 * written. There is deliberately NO flag refusing it, and the reason is a
 * fact about the repair route rather than an opinion: the page that changes a
 * mapping is `web/_apps/admin/roles/`, which is gated on `App::isAdmin()` and
 * on no capability at all, so an empty set is always recoverable by any
 * administrator. `tools/audit-checks/check_capability_registry.py` enforces
 * that fact — it fails if any capability is ever asked from a file under
 * `web/_apps/admin/roles/`, which is the one thing that would make an empty
 * set permanent. If a capability is ever added whose own management page is
 * gated on itself, THAT is when a refusal flag is needed, and it must come
 * with the branch exercised by a test: a flag nothing can reach is worse than
 * no flag, because it reads as a protection.
 *
 * ⚠️ A MAPPING CANNOT FALL OPEN FOR A GLOBAL ADMINISTRATOR UNLESS ITS ENTRY
 *    SAYS SO, and that property is the whole reason this class can be trusted
 *    with #724's gate. `App::hasRole()` answers TRUE for any global
 *    administrator who holds no role row — deliberate since #516 — so the
 *    erasure-review gate asked `Roles::has()` directly instead, and a
 *    registry that resolved everything through `App::hasRole()` would have
 *    silently undone the reason that role exists. `globalAdminFallsOpen` is a
 *    declaration on the capability, not a special case in one file, so the
 *    next one like it is a line in a list.
 *
 * WHAT THIS CLASS CANNOT DO, said plainly
 * -------------------------------------------------------------------------
 *   - It remembers one thing for the rest of ONE request: which roles open a
 *     door here. See `forgetMemo()` for exactly what that covers and what it
 *     deliberately does not — granting somebody a role still takes effect on
 *     the very next call, because a PERSON's answer is never remembered.
 *   - It cannot see the `App::hasRole()` call sites that work their key out
 *     at RUN TIME, and there are far fewer of those than an earlier version
 *     of this list implied. Run `tools/role-gate-count.php` for today's
 *     figure; on commit `b12ff44` it was 4 of 65, and TWO of those four
 *     passed a class constant (`ExpenseRules::EXPORT_ROLE`,
 *     `Giving::ROLE_KEY`) — a fixed key written once rather than a variable
 *     one, which is why #739 could convert both and why neither constant
 *     exists any more. Only two are genuinely worked out:
 *     `ReportRegistry::userPassesGates()`, which walks a report's own list
 *     of gate names, and `web/_apps/tours/api/active.php`, which walks a
 *     guided tour's comma-separated `forRoles` column. Both take the key
 *     from a row a customer filled in, so neither is a page gate and
 *     neither is a capability. (The three examples this list used to name — a workflow's
 *     assignee, a notification audience, a report filter — were not
 *     `App::hasRole()` call sites at all; they are SQL joins against
 *     `tblUserRoles`.)
 *   - It knows nothing about who may CHANGE a mapping. That is the page's
 *     `App::isAdmin()` gate, plus `whyNotChangeable()` for the two parties'
 *     boundary.
 *   - It cannot stop an organisation naming a role nobody holds. The page
 *     warns; refusing would block the ordinary two-step "make the mapping,
 *     then grant the role".
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/727
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

use mysqli;

final class Capabilities
{
    /**
     * #724's data-controller review — the first real consumer, and the
     * reason this class exists now rather than later. Named as a constant so
     * no page spells the key by hand.
     */
    public const ERASURE_REVIEW = 'erasure.review';

    /**
     * The five the owner named on 3 November 2026, offered since then. Each
     * is a constant for the same reason as the one above: a page that spells
     * a key by hand can mistype it, and a mistyped key throws from
     * `definition()` only when that page is next opened.
     */
    public const ASSETS_MANAGE      = 'assets.manage';
    public const CARE_REGISTER      = 'care.register';
    public const KIDS_CHECKIN       = 'kids.checkin';
    public const EXPENSES_TREASURY  = 'expenses.treasury';
    public const LIVESTREAM_CONSOLE = 'livestream.console';

    /**
     * The SIX added by #739, which finished the conversion: every remaining
     * gate that named a standard role by a fixed key is now one of these,
     * with one measured exception named below. The owner asked for exactly
     * that on 3 November 2026 — "all remaining features pointable as gated
     * features, all standard roles' gates" — and said in the same breath
     * that this is "the mechanism going forward for all new features", so a
     * new feature DECLARES one of these rather than writing `App::hasRole()`
     * again.
     *
     * ⚠️ SIX IS NOT "ONE PER CALL SITE", and the difference matters because a
     *    page of switches nobody can read is its own fault.
     *
     *    **The arithmetic, corrected — a first version of this comment said
     *    "12 remaining gates naming 6 different role keys", and both numbers
     *    were wrong while the bullets below them summed to thirteen.**
     *    Measured on HEAD with PHP's tokeniser: 16 `App::hasRole()` calls =
     *    12 passing a literal + 2 passing a class constant + 2 working the
     *    key out at run time. So **14 gates passed a FIXED key, naming SEVEN
     *    role keys, and 13 of the 14 became SIX capabilities**:
     *      • SIX were the SAME door (`groups_coordinator`: the five
     *        small-groups pages and `SmallGroups::canManage()`) — one
     *        capability.
     *      • THREE were the expense-approval door — two literal
     *        `App::hasRole('Approver')` gates plus
     *        `ExpenseRules::EXPORT_ROLE`, the same `approver` role asked
     *        through a constant. One capability.
     *      • `treasurer` (through `Giving::ROLE_KEY`), `prayer_team`,
     *        `venue_manager` and `staff` were one gate each — four
     *        capabilities. **That last one, the staff rung in `Photos.php`,
     *        was missing from the first version of this list altogether**,
     *        which is how twelve came to be written where fourteen belonged.
     *      • The fourteenth, `App::hasRole('volunteer')` in `Photos.php`, is
     *        DELIBERATELY NOT CONVERTED. It is a no-op — both branches return
     *        the same rank — so a switch for it would open nothing (#756).
     *        See the `photos.staff` entry, which explains it where somebody
     *        reading the photo tiers will find it.
     *    Count them with `count(Capabilities::CAPABILITIES)` or
     *    `php tools/role-gate-count.php`; do not trust a number in prose —
     *    including these.
     */
    public const EXPENSES_APPROVE = 'expenses.approve';
    public const GIVING_RECORDS   = 'giving.records';
    public const GROUPS_MANAGE    = 'groups.manage';
    public const PRAYER_MODERATE  = 'prayer.moderate';
    public const VENUES_MANAGE    = 'venues.manage';
    public const PHOTOS_STAFF     = 'photos.staff';
    public const PHOTOS_VOLUNTEER = 'photos.volunteer';
    public const PORTAL_CHECK     = 'portal.check';
    public const WHATSAPP_APPROVE = 'whatsapp.approve';

    /**
     * #493 package P1 (the owner, 7 November 2026 — D-077): who may turn an
     * event's "Show on the public website" switch and dates on or off. Asked
     * in ONE place, `PublicWebsite::mayPublish()`, which every writer that can
     * SET the switch or its dates asks: the Manage Events form and the events
     * API — and, since #493 P2a, Noticeboard, Public website for posters (the
     * board's own editor never sets a poster's switch; it only clears it when
     * it deletes one). Every other writer of an event — the CSV import, the series bulk
     * edit, moderation, the public submission form and the outside-calendar
     * importer — never names the three columns, so what it makes is off the
     * website; a series pattern change does name them, because it copies a
     * whole template row, and writes the switch off and both dates empty. ⚠️ Give any of them those columns (#844 asks
     * for one) and it must ask this too. (This said "which every writer of an
     * event asks" until round 5 of #493 P1's check.) Two kinds of administrator pass there BEFORE the capability
     * is asked: an administrator of the organisation (`isAdminOfSite()`), and
     * an active account holding the portal-wide `isAdmin` flag — what Admin →
     * Users sets — that belongs to this organisation (round 1 of #493's check:
     * leaving that one out refused every administrator after the first on a
     * single-organisation installation). So out of the box only administrators
     * publish — D-077's own words — and an organisation can add any role on the
     * Roles page. The role it ships pointing at, `website_editor`, is held by
     * nobody until somebody grants it (migration 258 seeds it and grants
     * nothing).
     */
    public const WEBSITE_PUBLISH  = 'website.publish';

    /**
     * #493 package P3 (the owner, 7 and 9 November 2026 — D-085, D-093):
     * who may set up the public website — Admin → Public website, its save
     * handler and its "Check my set-up" button. Asked in ONE place,
     * `PublicWebsiteSetup::maySetUp()`. A global administrator of the
     * installation or of the organisation passes there BEFORE this is asked;
     * an ORDINARY administrator does not, which is why this is the first
     * capability whose gate does not let every administrator in. It ships
     * pointing at `website_setup`, held by nobody (migration 262).
     *
     * ⚠️ D-093: only a global administrator may change which roles open this,
     *    or give or take away a role that opens it — asked of
     *    `PublicWebsiteSetup::whyMappingChangeRefused()` and
     *    `whyRoleChangeRefused()` on the Roles and Users pages. Without that an
     *    ordinary administrator could give the job to themselves.
     */
    public const WEBSITE_SETUP    = 'website.setup';

    /**
     * #529 (the owner, 10 November 2026 — D-106): who, beside the
     * organisation's administrators, sees its ATTENDANCE TOTALS — the
     * attendance reports page, this month's headcount on the attendance page,
     * and the attendance spreadsheet download. Asked in ONE place,
     * `AttendanceAccess::mayViewTotals()`. An administrator of the
     * organisation passes there BEFORE this is asked, and somebody who is not
     * a member of the organisation is refused before it is asked. It ships
     * pointing at `attendance_coordinator`, held by nobody (migration 271), so
     * out of the box only administrators see the totals — what the setting it
     * replaces was seeded to.
     */
    public const ATTENDANCE_REPORTS = 'attendance.reports';

    /**
     * #1064 (D-185, D-190, D-191): who may START a merge of two accounts that
     * belong to one person (the person completes it themselves, D-190). Asked on
     * Admin → Users → Merge two accounts, its start and cancel handlers and the
     * Users page that links to it; `AccountMerge::factsFor()` asks it again in
     * EVERY organisation either account belongs to. Ships with
     * `data_controller` and does NOT fall open for a global administrator: the
     * owner's decision (D-191).
     */
    public const ACCOUNTS_MERGE = 'accounts.merge';

    /**
     * #1151: who may see and change the first-time visitor list (names, e-mail
     * addresses, telephone numbers). Ships with `visitor_coordinator`. Asked by
     * every page and handler in `web/_apps/visitors/` except the public form.
     */
    public const VISITORS_FOLLOW_UP = 'visitors.followup';

    /**
     * Who, beside administrators, may create, change and publish a SERVICE
     * PLAN (the run sheet for a service, `tblServicePlan`, and its sections).
     * Until this existed every handler checked only that somebody was signed
     * in, so any member could rewrite any plan and put it on the public web
     * with presenters' names on it. Ships pointing at `service_plan_editor`,
     * which migration 315 seeds and grants to NOBODY, so out of the box only
     * administrators edit plans. The worship presentations (`tblServicePlans`,
     * plural) have their own rule and are not opened by this.
     */
    public const SERVICE_PLANS_EDIT = 'serviceplans.edit';

    /**
     * D-254: who, beside administrators, may link a file from their own
     * OneDrive or Google Drive into Documents. Ships pointing at
     * `document_linker`, which migration 338 seeds and grants to NOBODY, so out
     * of the box only administrators link files (as only they upload). The
     * installation's own client settings stay a global administrator's.
     */
    public const DOCUMENTS_LINK = 'documents.link';

    /**
     * #1221: who, beside administrators, service plan editors and the people
     * presenting in a plan, may watch a service's CONFIDENCE MONITOR (the
     * full-screen clock and the operator's messages). For sound, projection
     * and stage teams. Watching only: it gives no editing, no publishing and
     * no internal notes. Asked in ONE place,
     * `ServicePlanAccess::mayWatchMonitor()`. Ships pointing at
     * `service_plan_editor`, whose holders could already watch, so nobody's
     * access changes until an organisation points it at a role of its own.
     */
    public const SERVICE_CONFIDENCE = 'service.confidence';

    /**
     * #1240 step 2: changing the everyday settings on ONE topic page of the
     * Settings area, for somebody who is not an administrator. One capability
     * per topic that can be handed out; People and signing in, Privacy and
     * Advanced deliberately have none. Each ships with NO role, so nobody holds
     * one until an administrator hands it out, to roles or to named people.
     * WHICH settings a holder may change is a separate, shorter list:
     * `SettingSchema::delegableKeys()`. Asked only through
     * `Portal\Core\SettingsAccess`.
     */
    public const SETTINGS_CHURCH        = 'settings.topic.church';
    public const SETTINGS_CALENDAR      = 'settings.topic.calendar';
    public const SETTINGS_COMMUNICATION = 'settings.topic.communication';
    public const SETTINGS_VISITORS      = 'settings.topic.app.visitors';
    public const SETTINGS_SMALL_GROUPS  = 'settings.topic.app.smallgroups';
    public const SETTINGS_RECORDINGS    = 'settings.topic.app.recordings';
    public const SETTINGS_WORSHIP       = 'settings.topic.app.worship';

    /**
     * D-250 (the owner, 17 December 2026): who, beside administrators, may read
     * the API documentation: the browsable page at `/api-docs` and, signed in,
     * the description at `/openapi.json`. Asked in ONE place,
     * `ApiDescriptionAccess::enforce()`. Ships pointing at `api_user`, held by
     * nobody (migration 420), so out of the box nothing changes: administrators
     * and API key holders only, as D-215 said. It only reveals documentation —
     * the list of API addresses and fields, never anybody's data — so an
     * organisation's own administrator may hand it out like any other role.
     */
    public const API_DOCS               = 'api.docs';

    /**
     * #1257 (D-268): who may manage EVERY noticeboard of an organisation and
     * who may choose each board's managers. Asked in ONE place,
     * `NoticeboardBoards::mayManage()` / `mayManageBoards()`; an administrator
     * of the organisation passes there before this is asked. Like a page of
     * Settings it ships with NO role (no gate existed to carry over, so nobody's
     * access changes on upgrade) and is handed out by pointing it at a role on
     * the Roles page. It is NOT given to a named person: a board's named
     * managers are their own table (`tblNoticeboardManagers`), and a manager
     * cannot choose managers.
     */
    public const NOTICEBOARD_MANAGE     = 'noticeboard.manage';

    /**
     * #1257 (B4, D-274): who may SUGGEST a notice for a board's managers to approve, where the organisation's
     * rule (`noticeboard.suggestRule`) is "only holders of the suggest permission". Asked in ONE place,
     * `NoticeboardSuggestions::whyNotPropose()`, after the person is known to be able to see the board. Like
     * `noticeboard.manage` it ships with NO role (no gate existed, so nothing changes on upgrade) and is not
     * given to a named person.
     */
    public const NOTICEBOARD_SUGGEST    = 'noticeboard.suggest';

    /**
     * Every field an entry in either list MUST declare, in the order the
     * entries are written.
     *
     * ⚠️ THIS IS WHAT STOPS THE TWO DEFAULTS BEING CONFUSED, and it is the
     *    reason it exists. `globalAdminFallsOpen` is TRUE for every
     *    capability the owner asked for on 3 November 2026 and FALSE for
     *    `erasure.review` (#724). Those are opposite answers to the same
     *    question, so an entry that simply LEFT THE FIELD OUT would be the
     *    dangerous case: whichever way the code happened to read a missing
     *    value, half the registry would be wrong and nothing on any page
     *    would look different.
     *
     *    So there is no default anywhere. `definition()` refuses an
     *    incomplete entry by throwing, with the capability and the missing
     *    field named, and `whyEntryIncomplete()` is public so a test can ask
     *    it of an entry this file could not legally contain. The audit check
     *    `tools/audit-checks/check_capability_registry.py` refuses the same
     *    thing before anything runs (its check A), and it fails both ways —
     *    a missing field and an extra one.
     *
     * @var list<string>
     */
    private const DECLARED_FIELDS = [
        'label',
        'opens',
        'standard',
        'globalAdminFallsOpen',
        'organisationMayRepoint',
        'userGrantable',
        'emptyMeans',
        'askedAt',
    ];

    /**
     * Where an organisation's choice is kept: one row per (organisation,
     * capability) saying a choice HAS been made, and the role keys beside it
     * in the second table.
     *
     * ⚠️ TWO TABLES, AND THE SECOND IS NOT A TIDY-UP. "Chosen, and empty"
     *    must be distinguishable from "never touched", because the first
     *    means "nobody, deliberately" and the second means "the standard
     *    role, as shipped". One table cannot say both without a sentinel row,
     *    and a sentinel holding an empty `roleKey` could not carry the
     *    foreign key to `tblRoles` that makes a deleted role disappear from
     *    every set it was in.
     */
    public const MAP_TABLE      = 'tblCapabilityMap';
    public const MAP_ROLE_TABLE = 'tblCapabilityMapRole';

    /**
     * Where a capability given to a NAMED PERSON is kept (#1240, migration
     * 335): one row per (organisation, capability, person). Only a capability
     * declaring `userGrantable => true` can have rows that count, and today
     * those are the `settings.topic.*` ones and nothing else. Read and written
     * only by this class.
     */
    public const USER_GRANT_TABLE = 'tblCapabilityUserGrant';

    /**
     * The installation-wide settings key holding the capability keys an
     * organisation may NOT re-point, comma separated. Read ONLY through
     * `installationLocks()`; never read this key anywhere else.
     */
    public const LOCK_SETTING_KEY = 'capabilities.locked';

    /**
     * What somebody is told when they try to change the lock list in the
     * general settings editor.
     *
     * Worded like the other four locked keys' messages: it says where the
     * setting IS changed, and that nothing happened. A bare "forbidden" sends
     * somebody looking in the database.
     */
    public const LOCKED_MESSAGE = 'That setting records which capabilities an organisation may not re-point, and '
        . 'it is changed on the Roles page (Admin, Roles) and nowhere else. A global administrator opens that page, '
        . 'ticks the capabilities this installation reserves, and the change is recorded. It cannot be added, '
        . 'changed or deleted here. Nothing was changed.';

    /**
     * 🔒 Is this the lock list, which the general settings editor must refuse?
     *
     * WHY. `capabilities.locked` is an ordinary installation-wide
     * `tblSettings` row, so until 3 November 2026 a global administrator could
     * edit it in the general settings editor — which is a page of key/value
     * boxes with no idea what any key means. Doing it there skips all three
     * things `saveInstallationLocks()` does: it drops an unknown or mistyped
     * capability key instead of storing it, it writes an audit record, and it
     * writes an activity record. A row reading `capabilities.locked =
     * assets.manag` would then silently reserve nothing while reading as a
     * reservation.
     *
     * It is NOT a privilege question — the same global administrator is
     * entitled to set it either way, which is why there is no harm on record.
     * It is about the change going through the one writer, so the validation
     * and the two records happen. Every other key with a page of its own has
     * this refusal (`Site`, `MailRoutes`, `Maintenance`, `GivingRetention`),
     * and `Capabilities`' own class comment and migration 243's header both
     * already claimed the key was "written in exactly ONE place" — this is
     * what makes that true rather than aspirational.
     *
     * Asked in FOUR places, as the other four are: changing a row and adding
     * one (`web/_apps/settings/save.php`), deleting one and drawing the row
     * (`web/_apps/settings/index.php`).
     *
     * WHAT IT CANNOT DO: stop somebody changing the row straight in the
     * database, or restoring a backup that holds a different value.
     *
     * Names are compared ignoring capitals, as the database does.
     *
     * @param string $key The settings key being changed, added or deleted.
     *
     * @return bool
     */
    public static function lockedInGeneralEditor(string $key): bool
    {
        return strcasecmp($key, self::LOCK_SETTING_KEY) === 0;
    }

    /**
     * The capabilities a role may be pointed at, and everything true about
     * each one in ONE place.
     *
     * Each entry declares, in this order:
     *   label                  — what it is called on the page.
     *   opens                  — what it opens, in plain words, for somebody
     *                            who does not work on this system.
     *   standard               — the role key(s) it ships with. These are the
     *                            roles the hard-coded gate used, so an
     *                            organisation that never opens the page sees
     *                            no change. Must be keys in
     *                            `Roles::STANDARD`, or no organisation has
     *                            them (the #516 shape).
     *   globalAdminFallsOpen   — whether a global administrator passes
     *                            without holding any of the roles. TRUE
     *                            matches every ordinary gate in the portal
     *                            (`App::hasRole()`) and is what the owner
     *                            asked for on 3 November 2026: "with
     *                            organisational global admin having automatic
     *                            access to everything, who can then
     *                            re-assign later". FALSE is #724's exception
     *                            and is a privacy boundary between two
     *                            parties, not a preference. THERE IS NO
     *                            DEFAULT — see `DECLARED_FIELDS` above for
     *                            why an entry that omits it throws.
     *   organisationMayRepoint — whether an organisation may change the set
     *                            at all. The code's own answer; the
     *                            installation can refuse on top of it
     *                            (`installationLocks()`), never the other way
     *                            round.
     *   emptyMeans             — what zero roles does, in the words the page
     *                            shows before a confirmation. Never a hedge:
     *                            it is the sentence somebody accepts a loss
     *                            of access on.
     *   askedAt               — every file that asks this capability, as a
     *                            path under the repository root. The audit
     *                            check reads each one and fails BOTH ways: a
     *                            capability claiming to be asked where it is
     *                            not, and a capability asked somewhere it
     *                            does not name.
     *
     *   userGrantable          — whether it may ALSO be given to a named person
     *                            (`grantToUser()`), with no role involved. TRUE
     *                            only for the `settings.topic.*` entries. A
     *                            false here means a row in the grant table
     *                            opens nothing at all.
     *
     * @var array<string, array{label:string, opens:string, standard:list<string>, globalAdminFallsOpen:bool, organisationMayRepoint:bool, userGrantable:bool, emptyMeans:string, askedAt:list<string>}>
     */
    public const CAPABILITIES = [
        // 🧑‍⚖️ #724. The person answerable for personal data reads the free
        //    text an erasure rule cannot decide about and says what goes.
        self::ERASURE_REVIEW => [
            'label' => 'Decide the free text an erasure cannot',
            'opens' => 'Reading the lines of free text left over by an erasure request, and '
                . 'deciding for each one whether it is emptied or kept. A request cannot be '
                . 'completed while a line is undecided.',
            'standard' => ['data_controller'],
            // ⚠️ FALSE, AND IT IS THE POINT OF THE ROLE. An installation's
            //    administrator and an organisation's may be different parties
            //    (the standing rule of 29 October 2026). A hosting provider's
            //    administrator must not be able to read a member's own words
            //    to decide whether they must go. Changing this to true
            //    silently undoes #724.
            'globalAdminFallsOpen' => false,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'Nobody will be able to decide these lines, so no erasure request will '
                . 'be able to complete until a role is named here again. Any administrator can '
                . 'change it back on this page.',
            'askedAt' => [
                'web/_apps/admin/erasure/review.php',
                'web/_apps/admin/erasure/review-save.php',
            ],
        ],

        // 📦 THE ASSET REGISTER — the biggest single group of gates in the
        //    portal: 37 calls in 36 files, which is why the owner named it
        //    first. 34 of those files are pages and handlers under
        //    `web/_apps/assets/`; the other two places are NOT in that folder
        //    and were found by reading rather than by trusting the folder
        //    name, which is the whole reason the list below is written out:
        //      • `web/_core/AssetRegister.php` — `canApproveLoan()` and
        //        `canManageMaintenance()` each fold the manager bypass in
        //        themselves (#398). Leaving those two alone would have let a
        //        customer's own role open every asset PAGE and then be
        //        refused the one action on an individual asset.
        //      • `web/_apps/calendar/event.php` — draws the Unassign button
        //        beside an event's assets. `event-assign.php` is the handler
        //        and is converted, so leaving the button behind would have
        //        hidden a control from exactly the people the handler admits
        //        (#675's fault the other way up).
        self::ASSETS_MANAGE => [
            'label' => 'Manage the asset register',
            'opens' => 'The asset register: adding and editing equipment, lending it out, taking '
                . 'stock, printing labels, running the kiosk a steward uses, and seeing an asset '
                . 'marked confidential at all.',
            'standard' => ['asset_manager'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            // ⚠️ "ADMINISTRATORS STILL GET IN" IS NOT A HEDGE, IT IS THE FACT.
            //    Every one of these 37 gates reads "an administrator OR this
            //    capability", so an empty set shuts the ROLE out and nothing
            //    else. Saying "only a global administrator" — which an
            //    earlier draft of this entry did — is wrong twice over: an
            //    ordinary administrator of this organisation gets in through
            //    `App::isAdmin()`, and the people a particular asset names as
            //    responsible for it keep the access that is theirs on that
            //    asset.
            'emptyMeans' => 'No role will open the asset register. Administrators of this '
                . 'organisation will still be able to, because every one of these gates lets an '
                . 'administrator in as well, and anybody an individual asset names as responsible '
                . 'for it keeps the access that is theirs on that asset.',
            'askedAt' => [
                'web/_apps/assets/api/detail.php',
                'web/_apps/assets/api/list.php',
                'web/_apps/assets/api/qr.php',
                'web/_apps/assets/categories.php',
                'web/_apps/assets/delete.php',
                'web/_apps/assets/edit.php',
                'web/_apps/assets/event-assign.php',
                'web/_apps/assets/found-reports.php',
                'web/_apps/assets/identifier-verify.php',
                'web/_apps/assets/identifiers-save.php',
                'web/_apps/assets/import.php',
                'web/_apps/assets/index.php',
                'web/_apps/assets/item.php',
                'web/_apps/assets/kiosk-save.php',
                'web/_apps/assets/kiosks.php',
                'web/_apps/assets/kit-save.php',
                'web/_apps/assets/labels-pdf.php',
                'web/_apps/assets/labels.php',
                'web/_apps/assets/license-action.php',
                'web/_apps/assets/license-save.php',
                'web/_apps/assets/loan-save.php',
                'web/_apps/assets/loan.php',
                'web/_apps/assets/loans.php',
                'web/_apps/assets/locations.php',
                'web/_apps/assets/maintenance.php',
                'web/_apps/assets/orgs.php',
                'web/_apps/assets/owners-save.php',
                'web/_apps/assets/resource-download.php',
                'web/_apps/assets/resource-save.php',
                'web/_apps/assets/save.php',
                'web/_apps/assets/stocktake-save.php',
                'web/_apps/assets/stocktake.php',
                'web/_apps/assets/stocktakes.php',
                'web/_apps/assets/value-report.php',
                'web/_apps/calendar/event.php',
                'web/_core/AssetRegister.php',
            ],
        ],

        // 🫂 THE PASTORAL CARE REGISTER — the clearest case for a customer's
        //    own role, because the person who does this work is often called
        //    something else entirely (a safeguarding lead, a pastor, an elder).
        self::CARE_REGISTER => [
            'label' => 'Open the pastoral care register',
            'opens' => 'The confidential pastoral care register: who is being visited, by whom, '
                . 'and the notes of each visit.',
            'standard' => ['care_team'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will open the pastoral care register. Administrators of this '
                . 'organisation will still be able to, because the gate lets an administrator in '
                . 'as well.',
            'askedAt' => [
                'web/_apps/care/index.php',
                'web/_apps/care/case.php',
                'web/_apps/care/case-save.php',
                'web/_apps/care/visit-save.php',
            ],
        ],

        // 🧒 CHILDREN'S CHECK-IN.
        self::KIDS_CHECKIN => [
            'label' => "Run children's check-in",
            'opens' => 'Checking children in and out, printing labels, and the register of who '
                . 'collected whom.',
            'standard' => ['kids_team'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => "No role will run children's check-in. Administrators of this "
                . 'organisation will still be able to, because the gate lets an administrator in '
                . 'as well.',
            'askedAt' => [
                'web/_apps/kids/checkin.php',
                'web/_apps/kids/checkin-do.php',
                'web/_apps/kids/checkout.php',
                'web/_core/AppRegistry.php',
            ],
        ],

        // 💷 THE TREASURY SIDE OF EXPENSES, AND NOTHING ELSE THE TREASURER
        //    ROLE DOES. The `treasurer` role also opens the giving records,
        //    which since #739 is its OWN capability (`giving.records` below)
        //    and not this one — so a customer who points this capability at a
        //    finance officer has NOT thereby handed them the donor records.
        //    It is also read by three columns of the giving reports
        //    (`ReportRegistry`) and is the audience an expense notification
        //    goes to (`ExpenseMailer`); neither of those is a capability,
        //    because the first takes its gate name from a saved report — a
        //    row a customer filled in — and the second is a list of who is
        //    e-mailed rather than a decision about who may do something.
        //
        //    ⚠️ APPROVING A CLAIM IS A DIFFERENT DOOR AGAIN, and the
        //       distinction is one this repository has already paid for:
        //       `expenses.approve` below is the `approver` ROLE (the whole
        //       organisation) and `tblUserDepts.isApprover` is a flag on ONE
        //       department (#675). Neither is the treasury, and flattening
        //       them together would hand somebody every department's figures.
        self::EXPENSES_TREASURY => [
            'label' => 'Pay approved expense claims',
            // #648 / D-040: a treasurer opens ANY claim of the organisation on
            // the claim page (as before), and since D-040 may download the
            // claims spreadsheet, which for them holds every claim. Both are
            // decided in `Portal\Core\ExpenseRules` (`reachToSee()`,
            // `mayExportClaims()`), which is why that file is listed below.
            'opens' => 'The treasury side of expenses: seeing every approved claim, opening any '
                . 'claim to read it, recording a payment reference and marking a claim '
                . 'reimbursed, and downloading the spreadsheet of every claim.',
            'standard' => ['treasurer'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will reach the treasury side of expenses. Administrators of '
                . 'this organisation will still be able to, because the gate lets an administrator '
                . 'in as well. Approving a claim, and the giving records, are different doors and '
                . 'are not affected.',
            'askedAt' => [
                'web/_apps/expenses/treasury/index.php',
                'web/_apps/expenses/treasury/save.php',
                'web/_apps/expenses/view/index.php',
                'web/_core/ExpenseRules.php',
            ],
        ],

        // 📺 MODERATING THE LIVESTREAM CHAT.
        //
        //    ⚠️ ITS GATES ARE NOT IN `web/_apps/livestream/`, AND THE EARLIER
        //       NOTE IN THIS FILE SAID THEY WERE. Measured:
        //       `web/_apps/livestream/` holds one file, `api/ping.php`, which
        //       has no role gate at all, and `web/_apps/admin/livestream/` is
        //       gated on `App::isAdmin()` plus the "we are live" push's own
        //       coordinator rule (`Auth::isCoordinatorOf()`, #612) — which is
        //       about ONE event's coordinator rather than a standing
        //       responsibility, so it is deliberately NOT this capability. The
        //       two files that really ask for the moderator role are the ones
        //       named below, found with
        //       `grep -rn "stream_moderator" web --include='*.php'`.
        self::LIVESTREAM_CONSOLE => [
            'label' => 'Moderate the livestream chat',
            'opens' => 'The live chat moderation queue: approving, hiding and flagging messages '
                . 'people send during a livestream.',
            'standard' => ['stream_moderator'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will moderate the livestream chat. Administrators of this '
                . 'organisation will still be able to, because the gate lets an administrator in '
                . 'as well.',
            'askedAt' => [
                'web/_apps/admin/live/chat.php',
                'web/_apps/livechat/api/moderate.php',
            ],
        ],

        // =====================================================================
        // The six added by #739
        // =====================================================================

        // 💷 THE EXPENSE APPROVER ROLE — and since #648 (D-103) it is NOT the
        //    door to deciding a claim.
        //
        //    WHAT IT OPENS NOW: the claims SPREADSHEET, and in it only the
        //    claims of the departments the holder approves for. Nothing else.
        //    `ExpenseRules::mayExportClaims()` is the one place that asks it.
        //
        //    WHAT IT USED TO BE SAID TO OPEN, AND WHY EACH PART WENT.
        //      • "Approving or rejecting expense claims across the whole
        //        organisation" — never true. `expenses/approve/save.php` always
        //        asked for a lead, approver or required-approver flag in the
        //        claim's OWN department after this gate. Since #648/#915 that
        //        handler does not ask this capability at all: the role's only
        //        effect there had been to let a holder with no department reach
        //        the claim lookup and learn which claim numbers were real.
        //      • "Opening any claim to read it" — the fault #648 fixed. The
        //        claim page now asks `ExpenseRules::reachToSee()`, in which this
        //        capability plays no part.
        //      • "The same set of people and the same list of claims seen
        //        another way" — the reason this file once gave for the
        //        spreadsheet belonging to this door. False twice over now: the
        //        spreadsheet's people are not this set alone (D-040 added the
        //        treasurer, and administrators always had it), and the claims
        //        in it depend on who is asking (D-103). The spreadsheet stays
        //        on this door simply because the organisation-wide approver is
        //        who was given it, and a separate switch would change who holds
        //        it on every installation.
        //
        //    ⚠️ IT DOES NOT COVER THE PER-DEPARTMENT APPROVER FLAG.
        //       `tblUserDepts.isApprover` is a flag on ONE department, read by
        //       `Departments::approverDepts()`: a department lead with no role
        //       at all decides, and opens, their own department's claims.
        //       Pointing this capability at nobody therefore takes the
        //       spreadsheet away from role-holders and changes nothing else.
        //
        //    `expenses.treasury` above is PAYING a claim somebody else
        //    approved; the two stay separate doors (#675), even though one
        //    organisation may well point both at one role.
        self::EXPENSES_APPROVE => [
            'label' => 'Expense approver: download the claims spreadsheet',
            'opens' => 'Downloading the claims spreadsheet from the approvals page, holding the '
                . 'claims of the departments the person approves for. It does not, by itself, '
                . 'let anybody decide or open a claim: that comes from being marked as a lead, '
                . 'approver or required approver of the claim\'s own department, with or '
                . 'without this.',
            'standard' => ['approver'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will download the claims spreadsheet, except that administrators '
                . 'of this organisation and treasurers still can, because the gate lets them in as '
                . 'well. Anybody marked as a lead, approver or required approver of a department '
                . 'still decides and opens that department\'s claims. Paying an approved claim is '
                . 'a different door and is not affected.',
            // `view/index.php` and `approve/save.php` asked this until #648
            // and no longer do: who may open a claim is
            // `ExpenseRules::reachToSee()` and who may decide one is the
            // department rule, and this capability plays no part in either
            // (D-103, #915).
            'askedAt' => [
                'web/_core/ExpenseRules.php',
            ],
        ],

        // 🎁 THE GIVING RECORDS — donors' names, home addresses and every
        //    gift. #727's own note said this was "its own capability when
        //    somebody asks for one", and #739 is somebody asking.
        //
        //    ⚠️ KEEP IT APART FROM `expenses.treasury`. Both ship with the
        //       `treasurer` role, so it is tempting to fold them together —
        //       and folding them would mean that a customer who pointed the
        //       expenses treasury at a finance officer had handed that person
        //       the donor list without being told. The two doors protect
        //       quite different information.
        //
        //    It does NOT cover the three giving columns of the reports, which
        //    `ReportRegistry` gates from a saved report's own list of gate
        //    names — a row a customer filled in, not a gate in PHP, so it
        //    cannot be a capability. Nor the expense notification audience in
        //    `ExpenseMailer`, which is a list of who is e-mailed rather than
        //    a decision about who may do something.
        self::GIVING_RECORDS => [
            'label' => 'Open the giving records',
            'opens' => "Every donor's giving: their name, their home address where one is held, "
                . 'each gift, and recording a gift against somebody. Without it a member sees '
                . 'only their own giving.',
            'standard' => ['treasurer'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will open the giving records, and every member will see only '
                . 'their own giving. Administrators of this organisation will still be able to, '
                . 'because the gate lets an administrator in as well. Paying an approved expense '
                . 'claim is a different door and is not affected.',
            'askedAt' => [
                'web/_core/Giving.php',
            ],
        ],

        // 👥 SMALL GROUPS — six of the twelve remaining gates, and all six
        //    the same door: the five pages under `web/_apps/small-groups/`
        //    and `SmallGroups::canManage()`, which the group page and its
        //    handler ask about ONE group.
        //
        //    ⚠️ IT IS "EVERY GROUP", NOT "A GROUP". A group's own leaders and
        //       co-leaders keep what is theirs through
        //       `SmallGroups::isLeader()`, which reads the membership rows
        //       and asks no role at all. So an empty set takes the
        //       coordinator's view of every group away and changes nothing
        //       for a leader running their own group — which is also why this
        //       is not two capabilities.
        self::GROUPS_MANAGE => [
            'label' => 'Manage every small group',
            'opens' => 'Every small group at once: the full directory whether or not it is shown '
                . 'to members, creating and editing any group, the attendance reports, and the '
                . 'meeting place of a group whose location is otherwise hidden.',
            'standard' => ['groups_coordinator'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will manage every small group. Administrators of this '
                . 'organisation will still be able to, because every one of these gates lets an '
                . "administrator in as well, and each group's own leaders keep the running of "
                . 'their own group.',
            'askedAt' => [
                'web/_apps/small-groups/group.php',
                'web/_apps/small-groups/index.php',
                'web/_apps/small-groups/manage.php',
                'web/_apps/small-groups/report.php',
                'web/_apps/small-groups/save.php',
                'web/_core/SmallGroups.php',
            ],
        ],

        // 🙏 MODERATING PRAYER REQUESTS.
        //
        //    ⚠️ IT GATES THE SESSION ROUTE ONLY, and the file says so in as
        //       many words. A request carrying an API key is authorised by
        //       that key's `prayer-requests:write` scope instead, because an
        //       API key holds no roles — so an organisation that empties this
        //       set has NOT closed the key route. That is unchanged from
        //       before #739 and is not something this capability can decide.
        //
        //    The `prayer_team` role is also the pool a request can be
        //    ASSIGNED from (`PrayerChain`), which is a list of people rather
        //    than a gate, so it is deliberately not part of this door.
        self::PRAYER_MODERATE => [
            'label' => 'Moderate prayer requests',
            'opens' => 'Approving, rejecting and hiding the prayer requests people send in.',
            'standard' => ['prayer_team'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will moderate prayer requests from inside the portal. '
                . 'Administrators of this organisation will still be able to, because the gate '
                . 'lets an administrator in as well. A request sent by another system with its '
                . 'own API key is not affected, because a key holds no roles.',
            'askedAt' => [
                'web/_apps/prayer-requests/api/moderate.php',
            ],
        ],

        // 🏛️ MANAGING VENUE BOOKINGS. One gate serves every manager handler
        //    (`Venues::canManage()`, which that class's own comment calls
        //    "the ONE capability check every manager handler calls"), so one
        //    file covers the whole feature.
        //
        //    ⚠️ IT IS THE MANAGER'S DOOR, NOT THE READER'S. `Venues` has a
        //       separate "may this person see this organisation's bookings at
        //       all?" test that asks no role, so an empty set here leaves the
        //       read-only year schedule, the exports and the data endpoints
        //       exactly as they were.
        self::VENUES_MANAGE => [
            'label' => 'Manage venue bookings',
            'opens' => 'Creating, changing and cancelling venue bookings, and managing the venues, '
                . 'rooms and usage types behind them.',
            'standard' => ['venue_manager'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will change venue bookings. Administrators of this '
                . 'organisation will still be able to, because the gate lets an administrator in '
                . 'as well, and anybody who may already READ this organisation\'s bookings keeps '
                . 'that, because reading them asks no role.',
            'askedAt' => [
                'web/_core/Venues.php',
            ],
        ],

        // 📷 THE TWO PHOTO TIERS. There are two entries now, and until
        //    4 November 2026 there was one — because the volunteer rung was a
        //    NO-OP and offering a switch for it would have been #671's "a
        //    seeded setting that nothing reads is a lie with a Save button"
        //    wearing a capability's clothes.
        //
        //    ⚠️ WHAT CHANGED IS A PRODUCT DECISION, NOT A TIDY-UP (the owner,
        //       4 November 2026 — D-047; #756). `Photos::userTierRank()` is a
        //       ladder: administrator 3, staff 2, volunteer 1 — and the line
        //       after the volunteer branch used to return 1 for EVERY
        //       signed-in member as well, deliberately, "to keep portals where
        //       role rollout is partial functional". So the two branches
        //       returned the same number and holding the role changed nothing
        //       for anybody, which had been true since `8625b9e`. Worse, the
        //       comment beside it said access was granted "ONLY if you've
        //       explicitly granted them — the role check above gates that",
        //       which was untrue in the REASSURING direction.
        //
        //       Asked which of the two was intended, the owner chose the
        //       comment: **only volunteers reach the volunteer tier.** So the
        //       fall-through returns 0, the rung became real, and a real rung
        //       is a capability (D-017). A signed-in member with no tier now
        //       sees exactly what a stranger sees, because `canView()` lets a
        //       `public` photo through before it asks about rank at all.
        //
        //       **This takes photos away from people who can see them today.**
        //       It is the one change in the capability conversion that does, and
        //       the owner was told so before choosing.
        //
        //    ⚠️ THE ORDER IS LOAD-BEARING IN THE CODE, NOT HERE. The ranking
        //       asks staff FIRST, so somebody holding both lands on the
        //       higher tier. That is in `Photos::userTierRank()`; this list
        //       does not and cannot express it.
        self::PHOTOS_STAFF => [
            'label' => 'See photos shared with staff',
            'opens' => 'Photo albums an organisation has shared with its staff — the higher of the '
                . 'two photo tiers, which also includes everything shared with volunteers.',
            'standard' => ['staff'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will reach the albums shared with staff. Administrators of '
                . 'this organisation will still be able to, because the ranking puts an '
                . 'administrator at the top tier before it asks about any role. Albums shared with '
                . 'volunteers are reached through the separate "See photos shared with volunteers" '
                . 'setting and are not affected by this one; albums shared with every member are '
                . 'not affected either.',
            'askedAt' => [
                'web/_core/Photos.php',
            ],
        ],

        self::PHOTOS_VOLUNTEER => [
            'label' => 'See photos shared with volunteers',
            'opens' => 'Photo albums an organisation has shared with its volunteers — the lower '
                . 'of the two photo tiers. Albums shared with everybody are not affected: those '
                . 'are visible to anyone, signed in or not.',
            'standard' => ['volunteer'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will reach the albums shared with volunteers. Administrators '
                . 'of this organisation will still be able to, because the ranking puts an '
                . 'administrator at the top tier before it asks about any role, and so will '
                . 'anybody who reaches the higher staff tier. Albums shared with everybody are '
                . 'not affected.',
            'askedAt' => [
                'web/_core/Photos.php',
            ],
        ],

        // 🔎 "Check this portal" (#477). Read-only: it reports and never
        //    changes anything, which is why it ships to a wider role than the
        //    pages that act on what it finds.
        //
        //    ⚠️ IT IS NOT A SECRET, AND THAT IS DELIBERATE. What it shows —
        //       a menu link going nowhere, a help guide nobody can reach, a
        //       setting stored twice — is the kind of thing a TESTER is most
        //       likely to hit and least able to describe. Hiding it behind the
        //       narrowest possible role would reproduce the problem the page
        //       exists to end: the fault is visible to the people who cannot
        //       report it and invisible to the people who can.
        self::PORTAL_CHECK => [
            'label' => 'Check this portal',
            'opens' => 'The "Check this portal" page: a read-only list of anything inconsistent '
                . 'in how this installation is set up — addresses with no page behind them, '
                . 'settings stored twice, apps switched on that cannot be opened, help guides '
                . 'nobody can reach, and whether the recorded version matches the files.',
            'standard' => ['staff'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will open the check page. Administrators of this organisation '
                . 'will still be able to, because this gate lets an administrator in as well. '
                . 'Nothing stops working — the page only ever reports.',
            'askedAt' => [
                'web/_apps/admin/check/index.php',
            ],
        ],

        // 💬 WHATSAPP PUBLIC MESSAGES. A message meant for the public (a WhatsApp
        //    community or channel) must be approved by a person before it is
        //    shown ready to copy. The portal never sends it itself.
        self::WHATSAPP_APPROVE => [
            'label' => 'Approve public WhatsApp messages',
            'opens' => 'The list of public WhatsApp messages waiting for a decision, and the buttons that approve or '
                . 'turn down each one. Only an approved message is shown ready to copy.',
            'standard' => ['announcement_approver'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will approve public WhatsApp messages. Administrators of this organisation '
                . 'will still be able to, because this gate lets an administrator in as well. Nothing is sent '
                . 'either way: approval only makes a message available to copy by hand.',
            'askedAt' => [
                'web/_apps/admin/integrations/whatsapp-public/index.php',
                'web/_apps/admin/integrations/whatsapp-public/save.php',
            ],
        ],

        // 🌐 THE PUBLIC WEBSITE (#493, D-077). Putting an item in front of
        //    anybody on the internet is a different act from editing it, which
        //    is why it is its own permission and not "whoever may edit the
        //    event" (D-077 rules that out).
        //
        //    ⚠️ SAY PLAINLY WHAT IT DECIDES TODAY, because a switch that opens
        //       nothing is #671's "a lie with a Save button". Every page that
        //       writes an event is open to administrators only, and an
        //       administrator of the organisation already passes the gate in
        //       `PublicWebsite::mayPublish()` before this is asked — and so does
        //       an account holding the portal-wide `isAdmin` flag that belongs
        //       to the organisation. So in package P1 it refused only an API
        //       key. #493 P2a's Noticeboard, Public website is the first page
        //       a non-administrator can open that asks it: there it lets a
        //       Website Editor choose which posters are on the website, and
        //       refuses (and records) a signed-in member who does not hold it.
        self::WEBSITE_PUBLISH => [
            'label' => 'Choose what appears on the public website',
            // ⚠️ SAID AS IT IS TODAY. In P1 a role given this opened nothing (only
            //    administrators can open the pages that change an event). #493 P2a
            //    added the first page a non-administrator can open that asks it —
            //    Noticeboard, Public website — so the sentence now says what that
            //    page lets them do, and still says events need an administrator.
            'opens' => 'Choosing which noticeboard posters are on the public website, and for which days, on '
                . 'Noticeboard, Public website. It also turns an event\'s "Show on the public website" switch on '
                . 'or off, but only administrators can open the pages that change an event, so for events it '
                . 'adds nothing for anybody who is not an administrator.',
            'standard' => ['website_editor'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will be able to change what appears on the public website. '
                . 'Administrators of this organisation will still be able to, because the gate lets an '
                . 'administrator of the organisation in before it asks about any role. Nothing already on '
                . 'the website is taken off it.',
            'askedAt' => [
                'web/_core/PublicWebsite.php',
            ],
        ],

        // 🛠️ SETTING UP THE PUBLIC WEBSITE (#493 P3, D-085). The organisation's
        //    main website, an optional public address for the portal's public
        //    pages, and which outside websites may show those pages in a frame.
        //    That decides what other websites may do with the organisation's
        //    pages, so out of the box only a GLOBAL administrator holds it —
        //    not an ordinary administrator — and only a global administrator
        //    may hand it to somebody else (D-093).
        self::WEBSITE_SETUP => [
            'label' => 'Set up the public website',
            'opens' => 'Admin, Public website: recording the organisation\'s main website and an optional public address '
                . 'for its public pages, choosing which outside websites may show those pages in a frame, and the '
                . '"Check my set-up" button. It does not choose WHAT is on the public website; that is "Choose what '
                . 'appears on the public website".',
            'standard' => ['website_setup'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            // ⚠️ SAID AS IT IS: an ordinary administrator is NOT let in by this
            //    gate (unlike every other capability here), so an empty set
            //    leaves the page to the global administrators alone.
            'emptyMeans' => 'No role will open Admin, Public website. Only a global administrator of this organisation, '
                . 'or of the whole installation, will be able to — an ordinary administrator is not let in by this gate. '
                . 'Nothing already saved there is changed, and a global administrator can point it at a role again.',
            'askedAt' => [
                'web/_core/PublicWebsiteSetup.php',
            ],
        ],

        // 📊 THE ATTENDANCE TOTALS (#529, D-106). Headcounts by month, by
        //    service type and by headcount group: totals, never a named
        //    person. Administrators always see them; this decides who ELSE
        //    does. Members of the organisation are not given them, and
        //    somebody from another organisation is refused before this is
        //    asked — each gets the same "page not found" as an address that
        //    does not exist.
        self::ATTENDANCE_REPORTS => [
            'label' => 'See the attendance totals',
            // ⚠️ SAID AS IT IS (#529 round 1): the first version said "Totals only: none of it names
            //    a person", and the spreadsheet carries each session's NOTES — free text somebody typed
            //    when recording, which can name anybody. That was administrators-only until D-106.
            'opens' => 'The attendance reports page (headcounts by month, week or service type, by headcount '
                . 'group, with charts you can switch between and compare periods), the PDF report with its charts, '
                . 'and the spreadsheet of totals; each recorded session\'s headcount on the attendance page, this month\'s total '
                . 'there, and correcting or deleting any session already recorded (D-109, D-114; the member who '
                . 'recorded a session may also delete that one); and the attendance spreadsheet '
                . 'download, which also carries the notes typed when each session was recorded; and, through '
                . 'the attendance data address (api/attendance/list), those notes, who last changed each session, '
                . 'and deleted sessions. The figures '
                . 'name nobody, but those notes are free text and can. Recording a new session is not '
                . 'affected: any member may still do that.',
            'standard' => ['attendance_coordinator'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will see the attendance totals or any session\'s headcount, or correct a session '
                . 'already recorded. Administrators of this organisation still will, because those pages let an '
                . 'administrator in before they ask about any role. Nothing recorded is changed, and any member can '
                . 'still record a new session.',
            'askedAt' => [
                'web/_core/AttendanceAccess.php',
            ],
        ],

        // 🔀 MERGING TWO ACCOUNTS (#1064, D-185). A merge moves every record
        //    one account holds onto another, so whoever can do it can, by
        //    choosing an account they control as the one that stays, come to
        //    hold somebody else's records. That is why it ships with the role
        //    answerable for personal data, and why it is the SECOND capability
        //    that does not fall open for a global administrator.
        self::ACCOUNTS_MERGE => [
            'label' => 'Merge two accounts',
            'opens' => 'Admin, Users, Merge two accounts: choosing two accounts that belong to one person, seeing '
                . 'how many of each kind of record would move from the duplicate to the account that stays, and '
                . 'asking the person to agree. Only counts are shown, never what the records say. The merge '
                . 'happens only when the person signs in to both accounts and confirms. The permission is needed '
                . 'in every organisation either account belongs to.',
            'standard' => ['data_controller'],
            // ⚠️ FALSE, AND IT DEPARTS FROM D-017's DEFAULT ON PURPOSE: the owner
            //    decided it on 16 November 2026 (D-191). The installation's
            //    administrator and an organisation's may be different parties, and
            //    a merge exposes every record of both accounts, so — as with the
            //    erasure review (#724) — the organisation must give it.
            'globalAdminFallsOpen' => false,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'Nobody in this organisation will be able to open the merge page or see what a merge '
                . 'would move. No record is changed by this. Any administrator can name a role here again on this page.',
            'askedAt' => [
                'web/_apps/admin/users/merge.php',
                'web/_apps/admin/users/merge-start.php',
                'web/_apps/admin/users/merge-cancel.php',
                'web/_apps/admin/users/index.php',
                'web/_core/AccountMerge.php',
            ],
        ],

        // 👋 FIRST-TIME VISITOR FOLLOW-UP (#1151). The list holds strangers'
        //    names, e-mail addresses and telephone numbers, so it is not open
        //    to every signed-in member.
        self::VISITORS_FOLLOW_UP => [
            'label' => 'Follow up first-time visitors',
            'opens' => 'The first-time visitor board, each visitor\'s details, adding a visitor, '
                . 'recording a contact, and the "My visitor follow-ups" list.',
            'standard' => ['visitor_coordinator'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will open the visitor pages. Administrators of this organisation '
                . 'will still be able to, because the gate lets an administrator in as well. No visitor '
                . 'record is changed by this.',
            'askedAt' => [
                'web/_apps/visitors/index.php',
                'web/_apps/visitors/profile.php',
                'web/_apps/visitors/new.php',
                'web/_apps/visitors/save.php',
                'web/_apps/visitors/contact-save.php',
                'web/_apps/visitors/my-follow-ups.php',
                // The menu entry and the dashboard card both ask this one.
                'web/_core/AppRegistry.php',
            ],
        ],

        // 📋 Service plans: the run sheet for a service. `worship/plan.php` and
        //    `worship/plan-link.php` ask it too, because LINKING a worship
        //    presentation to a run sheet writes the run sheet's event.
        self::SERVICE_PLANS_EDIT => [
            'label' => 'Edit and publish service plans',
            'opens' => 'Creating a service plan, changing its title, date, status and sections, choosing '
                . 'who presents each section, linking it to a worship presentation, and putting it on the '
                . 'public web, and seeing a plan\'s internal notes and leader printout. Every member can '
                . 'still read a service plan and print the congregation copy.',
            'standard' => ['service_plan_editor'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will change service plans. Administrators of this organisation '
                . 'will still be able to, because the gate lets an administrator in as well, and every '
                . 'member can still read them and print the congregation copy.',
            'askedAt' => [
                'web/_core/ServicePlanAccess.php',
                'web/_apps/service-plans/index.php',
                'web/_apps/service-plans/new.php',
                'web/_apps/service-plans/edit.php',
                'web/_apps/service-plans/save.php',
                'web/_apps/service-plans/item-save.php',
                'web/_apps/service-plans/share.php',
                'web/_apps/worship/plan.php',
                'web/_apps/worship/plan-link.php',
            ],
        ],

        // 🔗 D-254: linking a file from OneDrive or Google Drive into Documents.
        self::DOCUMENTS_LINK => [
            'label' => 'Link files into Documents',
            'opens' => 'Connecting your own OneDrive or Google Drive, choosing a file there and adding a '
                . 'link to it in the Documents library, and checking again who can open a linked file. '
                . 'It stores only the link and the title, never the file. It does not allow uploading '
                . 'files, editing or deleting documents, or changing the installation\'s Microsoft and '
                . 'Google settings.',
            'standard' => ['document_linker'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will link files. Administrators of this organisation will still be '
                . 'able to, because the gate lets an administrator in as well. Everybody who can open '
                . 'Documents can still open files already linked.',
            'askedAt' => [
                'web/_apps/documents/link/_gate.php',
                'web/_apps/documents/index.php',
                'web/_apps/account/integrations/files.php',
                'web/_apps/account/integrations/files-connect.php',
                'web/_apps/account/integrations/files-callback.php',
            ],
        ],

        // #1221: the confidence monitor on its own, for sound, projection and
        // stage teams. See the constant's note: watching only.
        self::SERVICE_CONFIDENCE => [
            'label' => 'Watch the confidence monitor',
            'opens' => 'The full-screen confidence monitor for a service plan: the clock, how long the '
                . 'service has been running, and the messages the operator sends to it. Meant for sound, '
                . 'projection and stage teams. It does not allow changing or publishing a plan, sending a '
                . 'message, or reading a plan\'s internal notes.',
            'standard' => ['service_plan_editor'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will open the confidence monitor through this setting. Administrators '
                . 'of this organisation, anybody who may edit service plans, and anybody presenting in a '
                . 'plan will still be able to watch it.',
            'askedAt' => [
                'web/_core/ServicePlanAccess.php',
            ],
        ],

        // ⚙️ #1240 step 2: one topic of the Settings area each. `standard` is
        //    EMPTY on purpose and only these may be (the registry check holds
        //    both halves): nothing about who may change a setting changes on
        //    upgrade. See the note beside the constants.
        self::SETTINGS_CHURCH => [
            'label' => 'Change settings: Our church',
            'opens' => 'How dates, times and the foot of the page are shown. Not the name, search engines or anything on another administration page.',
            'standard' => [],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => true,
            'emptyMeans' => 'No role will change these settings. Administrators of this organisation '
                . 'still can, and so can anybody named on that page of Settings.',
            'askedAt' => [
                'web/_core/SettingsAccess.php',
            ],
        ],

        self::SETTINGS_CALENDAR => [
            'label' => 'Change settings: Calendar and rotas',
            'opens' => 'How the calendar opens, rota swaps and reminders, room booking suggestions and venue reminders. Not the form for visitors to suggest events.',
            'standard' => [],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => true,
            'emptyMeans' => 'No role will change these settings. Administrators of this organisation '
                . 'still can, and so can anybody named on that page of Settings.',
            'askedAt' => [
                'web/_core/SettingsAccess.php',
            ],
        ],

        self::SETTINGS_COMMUNICATION => [
            'label' => 'Change settings: E-mails and messages',
            'opens' => 'Task reminders, the e-mails sent for approvals and two prayer request choices. Not text messages, sharing prayer requests or who receives any list.',
            'standard' => [],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => true,
            'emptyMeans' => 'No role will change these settings. Administrators of this organisation '
                . 'still can, and so can anybody named on that page of Settings.',
            'askedAt' => [
                'web/_core/SettingsAccess.php',
            ],
        ],

        self::SETTINGS_VISITORS => [
            'label' => 'Change settings: Visitors',
            'opens' => 'When a visitor is shown as overdue for a follow-up. Not the form visitors fill in themselves.',
            'standard' => [],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => true,
            'emptyMeans' => 'No role will change these settings. Administrators of this organisation '
                . 'still can, and so can anybody named on that page of Settings.',
            'askedAt' => [
                'web/_core/SettingsAccess.php',
            ],
        ],

        self::SETTINGS_SMALL_GROUPS => [
            'label' => 'Change settings: Small groups',
            'opens' => 'Whether people may ask to join a group themselves, and whether group attendance is counted. Not who can see the list of groups.',
            'standard' => [],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => true,
            'emptyMeans' => 'No role will change these settings. Administrators of this organisation '
                . 'still can, and so can anybody named on that page of Settings.',
            'askedAt' => [
                'web/_core/SettingsAccess.php',
            ],
        ],

        self::SETTINGS_RECORDINGS => [
            'label' => 'Change settings: Recordings',
            'opens' => 'The name given as the author of the podcast.',
            'standard' => [],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => true,
            'emptyMeans' => 'No role will change these settings. Administrators of this organisation '
                . 'still can, and so can anybody named on that page of Settings.',
            'askedAt' => [
                'web/_core/SettingsAccess.php',
            ],
        ],

        self::SETTINGS_WORSHIP => [
            'label' => 'Change settings: Worship',
            'opens' => 'The CCLI licence number.',
            'standard' => [],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => true,
            'emptyMeans' => 'No role will change these settings. Administrators of this organisation '
                . 'still can, and so can anybody named on that page of Settings.',
            'askedAt' => [
                'web/_core/SettingsAccess.php',
            ],
        ],

        // 📚 THE API DOCUMENTATION (D-250). The Swagger UI page and the
        //    description of every API address and field. Administrators and
        //    API keys already reach it (D-215); this decides who ELSE does, so
        //    a developer working for the organisation can read how the API
        //    works without being made an administrator.
        self::API_DOCS => [
            'label' => 'Read the API documentation',
            'opens' => 'The API documentation page (Swagger UI), which lists every address and field of the '
                . 'portal\'s API and lets the reader try them out with their own sign-in, and the description of the API '
                . 'behind it. It never shows anybody\'s data, only how the API works. It does not make or show API keys. '
                . 'The app can also be switched off altogether in Admin, Apps.',
            'standard' => ['api_user'],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will open the API documentation through this setting. Administrators of this '
                . 'organisation will still be able to read it while the API documentation app is switched on, and so will a program that sends a valid API key '
                . 'to the description.',
            'askedAt' => [
                'web/_core/ApiDescriptionAccess.php',
                'web/_core/AppRegistry.php',
            ],
        ],

        // 📌 #1257 (D-268): every noticeboard and who manages each. `standard` is
        //    EMPTY on purpose, as for a page of Settings: no gate existed, so
        //    nothing about who manages a board changes on upgrade.
        self::NOTICEBOARD_MANAGE => [
            'label' => 'Manage every noticeboard',
            'opens' => 'Every noticeboard of this organisation: adding, changing, pinning and removing notices on any '
                . 'board, making and archiving boards, and choosing who manages each one.',
            'standard' => [],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will manage every noticeboard. Administrators of this organisation still can, '
                . 'and so can the people named as managers of a single board, for that board only.',
            'askedAt' => [
                'web/_core/NoticeboardBoards.php',
            ],
        ],

        // 📌 #1257 (B4, D-274): suggesting a notice. `standard` is EMPTY on purpose, as for the manager above.
        self::NOTICEBOARD_SUGGEST => [
            'label' => 'Suggest noticeboard notices',
            'opens' => 'Suggesting a notice for a noticeboard the person can see, for the board\'s managers to approve or '
                . 'send back. It matters only where the organisation has chosen "only people with the suggest permission".',
            'standard' => [],
            'globalAdminFallsOpen' => true,
            'organisationMayRepoint' => true,
            'userGrantable' => false,
            'emptyMeans' => 'No role will be able to suggest notices under the permission rule. Administrators of this '
                . 'organisation still can, and the organisation can switch to letting every member who sees a board suggest.',
            'askedAt' => [
                'web/_core/NoticeboardSuggestions.php',
            ],
        ],

    ];

    /**
     * Capabilities that are WRITTEN DOWN and deliberately NOT OFFERED,
     * because nothing in the portal asks them yet.
     *
     * 🫙 IT IS EMPTY TODAY, AND THAT IS A STATEMENT RATHER THAN A GAP. It
     *    held five entries until 3 November 2026 — the asset register, the
     *    care register, children's check-in, the expenses treasury and the
     *    livestream chat — because each of their gates was in a folder that
     *    package could not change, and offering a control that changes
     *    nothing anywhere is #671's "a seeded setting that nothing reads is a
     *    lie with a Save button". All five have had their gates converted and
     *    are in `CAPABILITIES` above, so there is nothing left to write down.
     *
     * ⚠️ DO NOT DELETE THIS LIST. It is where the NEXT capability goes while
     *    its gate is still hard-coded, and it is the only honest place to put
     *    one: a capability belongs here the moment somebody decides it should
     *    exist, and moves up the moment its gate asks for it. Keeping the two
     *    lists apart is what stops the roles page ever offering a door that
     *    opens nothing.
     *
     *    Because it is empty, the audit check's "a written-down capability
     *    must name no file" rule has nothing real to judge, so
     *    `tools/audit-checks/check_capability_registry.py` is proved on that
     *    half by PLANTING an entry here with a file named — never by reading
     *    this list and finding it agrees with itself.
     *
     * Same entry shape as `CAPABILITIES` with `askedAt` empty, plus a
     * `whyNotOffered` sentence. The audit check requires `askedAt` to be
     * empty here and non-empty there, so neither list can quietly become the
     * other.
     *
     * @var array<string, array{label:string, opens:string, standard:list<string>, globalAdminFallsOpen:bool, organisationMayRepoint:bool, userGrantable:bool, emptyMeans:string, askedAt:list<string>, whyNotOffered:string}>
     */
    public const NOT_YET_ASKED = [];

    // =========================================================================
    // 🧹 Pure helpers — no database, safe with nothing set up at all
    // =========================================================================

    /**
     * Is this a capability this portal knows and offers?
     *
     * `NOT_YET_ASKED` keys answer FALSE on purpose: they are written down,
     * not offered, so nothing can store a mapping for one.
     *
     * @param string $capability
     *
     * @return bool
     */
    public static function isKnown(string $capability): bool
    {
        return array_key_exists($capability, self::CAPABILITIES);
    }

    /**
     * Every capability key that is offered, in the order declared.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::CAPABILITIES);
    }

    /**
     * 🧾 Why this entry cannot be used — or '' when it declares everything.
     *
     * ⚠️ IT TAKES THE ENTRY RATHER THAN THE KEY ON PURPOSE, so that a test
     *    can ask it about an entry this file COULD NOT LEGALLY CONTAIN. An
     *    incomplete entry fails the hard gate, so it can never be committed
     *    here — and a guard whose fault can never be built is a guard nothing
     *    exercises, which is where a mistake sits unnoticed. Section Q of
     *    `tools/capabilities-selftest.php` hands it one entry per missing
     *    field.
     *
     * @param array<string,mixed> $entry One entry of `CAPABILITIES`.
     *
     * @return string '' when it is complete.
     */
    public static function whyEntryIncomplete(array $entry): string
    {
        foreach (self::DECLARED_FIELDS as $field) {
            if (array_key_exists($field, $entry) === false) {
                return 'it does not declare ' . $field;
            }
        }
        foreach (['globalAdminFallsOpen', 'organisationMayRepoint', 'userGrantable'] as $flag) {
            if (is_bool($entry[$flag]) === false) {
                return $flag . ' is not true or false';
            }
        }

        return '';
    }

    /**
     * One capability's declaration.
     *
     * @param string $capability
     *
     * @return array{label:string, opens:string, standard:list<string>, globalAdminFallsOpen:bool, organisationMayRepoint:bool, emptyMeans:string, askedAt:list<string>}
     *
     * @throws \InvalidArgumentException When the capability is not one this portal offers.
     * @throws \LogicException           When the entry leaves a field out — see `DECLARED_FIELDS`.
     */
    public static function definition(string $capability): array
    {
        if (self::isKnown($capability) === false) {
            throw new \InvalidArgumentException('Capabilities: no such capability: ' . $capability);
        }

        $entry = self::CAPABILITIES[$capability];

        // ⚠️ NO FIELD HAS A DEFAULT, AND THIS IS WHERE THAT IS ENFORCED.
        //    `globalAdminFallsOpen` is true for five capabilities and false
        //    for `erasure.review`, so a missing value could not be guessed in
        //    a direction that is right for both — and guessing it would be
        //    SILENT. Without this, PHP would warn about an undefined key, hand
        //    `null` to `globalAdminPasses()` and throw a TypeError naming that
        //    method instead of the capability, which is a loud failure in the
        //    wrong place. Throwing here names the capability and the field.
        $incomplete = self::whyEntryIncomplete($entry);
        if ($incomplete !== '') {
            throw new \LogicException(
                'Capabilities: the entry for ' . $capability . ' cannot be used because '
                . $incomplete . '. There is no default for any field: see DECLARED_FIELDS.'
            );
        }

        return $entry;
    }

    /**
     * The role keys a capability SHIPS with — what an organisation that has
     * never opened the page gets.
     *
     * @param string $capability
     *
     * @return list<string>
     */
    public static function standardRoleKeys(string $capability): array
    {
        return self::definition($capability)['standard'];
    }

    /**
     * Does a global administrator pass this capability without holding any of
     * its roles? See the class header: FALSE is a boundary between two
     * parties, not a preference.
     *
     * @param string $capability
     *
     * @return bool
     */
    public static function fallsOpenForGlobalAdmin(string $capability): bool
    {
        return self::definition($capability)['globalAdminFallsOpen'];
    }

    /**
     * 🔑 Does a global administrator get in on that ground alone?
     *
     * The whole rule, in one place, taking both facts as arguments: whether
     * the account is a global administrator, and whether this capability
     * falls open for one. `allows()` calls it UNCONDITIONALLY rather than
     * wrapping it in an `if`, so there is no branch here that nothing
     * reaches.
     *
     * ⚠️ WHY IT IS A NAMED METHOD AND NOT `$a && $b` INLINE, and the reason
     *    CHANGED on 3 November 2026 — the original sentence is kept here
     *    because it is the kind of justification somebody would act on.
     *    It read: "No capability the portal OFFERS today declares
     *    `globalAdminFallsOpen => true` — there is exactly one, #724's, and
     *    it declares false — so written inline the 'true' half would be a
     *    branch no test could reach." That was TRUE when part one of #727
     *    shipped `erasure.review` alone. **Part two made it false and did not
     *    revisit it.** And #739 repeated the mistake one paragraph below,
     *    writing "six offered capabilities and FIVE of them" while there were
     *    twelve and eleven — in the docblock whose own lesson is that a count
     *    written here goes stale. **So this sentence names no number.** There
     *    is more than one of each, so both halves of the rule are reached by
     *    ordinary pages; exactly one capability declares false (#724's), and
     *    the way to know the figures is to ask the registry, as the next
     *    paragraph says. Do not read a stale count as a reason to inline the
     *    rule or to delete the test section that exercises it.
     *
     *    Ask the registry rather than trusting any count written here:
     *        php -r 'require "web/_core/Capabilities.php";
     *            foreach (Portal\Core\Capabilities::CAPABILITIES as $k => $e) {
     *                printf("%-20s %s\n", $k, var_export($e["globalAdminFallsOpen"], true)); }'
     *    `tools/audit-checks/check_capability_registry.py` prints the same
     *    column on every run.
     *
     *    The reasons it stays a named method, both still true: the rule is
     *    written ONCE where two opposite answers meet, so a page cannot keep
     *    a second copy of it; and all four combinations are exercised
     *    directly by `tools/capabilities-selftest.php` rather than only
     *    through whichever capabilities happen to be declared today. It is
     *    also where an all-of rule would have to go if one is ever wanted.
     *
     * @param bool $isGlobalAdmin Whether the account is a global administrator.
     * @param bool $fallsOpen     The capability's own `globalAdminFallsOpen`.
     *
     * @return bool
     */
    public static function globalAdminPasses(bool $isGlobalAdmin, bool $fallsOpen): bool
    {
        return $isGlobalAdmin === true && $fallsOpen === true;
    }

    /**
     * What zero roles does, in the words the page shows before asking
     * somebody to confirm it.
     *
     * @param string $capability
     *
     * @return string
     */
    public static function emptyMeans(string $capability): string
    {
        return self::definition($capability)['emptyMeans'];
    }

    /**
     * The capability keys the INSTALLATION refuses to let an organisation
     * re-point.
     *
     * Takes the installation-wide settings layer rather than fetching one, so
     * this is pure and so a test can hand it any answer.
     *
     * ⚠️ A NULL LAYER MEANS "WE CANNOT TELL", AND THAT LOCKS EVERYTHING. The
     *    two levels may be different parties (the standing rule of 29 October
     *    2026), so when the installation's own answer has not been loaded we
     *    do not let an organisation change access. The direction matters:
     *    refusing a change is recoverable in one click once start-up is
     *    working again; allowing one that the installation forbids is not.
     *    In practice `bootstrap.php` always loads the layer for a web
     *    request, so no page reaches this.
     *
     *    An entry naming a capability this portal does not offer is IGNORED
     *    rather than an error — an installation may lock a capability ahead
     *    of it being built, or keep a lock for one that has been withdrawn,
     *    and neither should make the page refuse to draw.
     *
     * @param array<string,mixed>|null $installationLayer `InstallationSettings::layerOrNull()`.
     *
     * @return list<string> Capability keys, every one of them offered by this portal.
     */
    public static function installationLocks(?array $installationLayer): array
    {
        if ($installationLayer === null) {
            return self::keys();
        }

        // `capabilities.locked` nests as $layer['capabilities']['locked'].
        $parts = explode('.', self::LOCK_SETTING_KEY);
        $value = $installationLayer;
        foreach ($parts as $part) {
            if (is_array($value) === false || array_key_exists($part, $value) === false) {
                return [];
            }
            $value = $value[$part];
        }
        if (is_string($value) === false) {
            return [];
        }

        $locked = [];
        foreach (explode(',', $value) as $candidate) {
            $key = trim($candidate);
            if ($key !== '' && self::isKnown($key) === true && in_array($key, $locked, true) === false) {
                $locked[] = $key;
            }
        }

        return $locked;
    }

    /**
     * Why this organisation may NOT change this capability's roles — or '' if
     * it may.
     *
     * A sentence, because it is shown to somebody. Never a boolean with the
     * words worked out somewhere else.
     *
     * @param string                   $capability
     * @param array<string,mixed>|null $installationLayer `InstallationSettings::layerOrNull()`.
     *
     * @return string '' when it may be changed.
     */
    public static function whyNotChangeable(string $capability, ?array $installationLayer): string
    {
        if (self::isKnown($capability) === false) {
            return 'That is not something this portal can point at a role.';
        }
        if (self::CAPABILITIES[$capability]['organisationMayRepoint'] === false) {
            return 'This one is fixed in the portal itself and cannot be pointed at a different role.';
        }
        if (in_array($capability, self::installationLocks($installationLayer), true) === true) {
            return 'Whoever runs this installation has reserved this one, so it cannot be changed here. '
                . 'Ask them if you need it pointed at one of your own roles.';
        }

        return '';
    }

    /**
     * A plain, developer-written table name — checked before it is ever put
     * into a statement, because a table name cannot be a bound parameter.
     * The two names are constants in this file, so this can only ever fail if
     * somebody edits them to something odd.
     *
     * @param string $name
     *
     * @return bool
     */
    private static function isPlainName(string $name): bool
    {
        return preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/', $name) === 1;
    }

    // =========================================================================
    // 🗒️ What is remembered for the rest of ONE request, and what is not
    // =========================================================================

    /**
     * The roles in force, per "<organisation>|<capability>", for the rest of
     * this request only.
     *
     * ⚠️ WHAT IS REMEMBERED IS THE MAPPING, NEVER A PERSON'S ANSWER. Granting
     *    somebody a role, or ending their membership, changes what
     *    `allows()` answers on the VERY NEXT CALL, because
     *    `Roles::hasAnyOf()` is still asked every single time. Only the
     *    question "which roles open this door here" is remembered, and the
     *    one thing that changes it is `save()` or `forget()`, which both
     *    clear this.
     *
     *    WHY IT EXISTS: converting the asset register's gates (#727) put
     *    `App::can()` where `App::hasRole()` used to be, and two of those
     *    sites are INSIDE A LOOP — `assets/loans.php` asks per loan and
     *    `assets/maintenance.php` per due item, both through
     *    `AssetRegister::canApproveLoan()`/`canManageMaintenance()`. Without
     *    this, a fifty-row list went from one query per row to five, because
     *    `storageExists()` alone asks twice. Measured as a count of
     *    statements, not timed.
     *
     * ⚠️ THE ORGANISATION IN THAT KEY IS NOW GUARDED, and it was not until
     *    3 November 2026. An independent check dropped it — `$memoKey =
     *    $capability;` — with the hard gate green and this file's self-test
     *    199/199 green, and an organisation that had chosen nothing was then
     *    served another organisation's chosen set. The sentence above had
     *    always promised the scoping; nothing had ever checked it, and the
     *    self-test's two organisations happened only ever to be asked in an
     *    order where the two keys agree. Section R of
     *    `tools/capabilities-selftest.php` now asks them in both orders, and
     *    check Q of `tools/audit-checks/check_capability_registry.py` pins
     *    the key itself so the guard is in front of a PUSH and not only of a
     *    pull request. Nothing in `web/` reaches the fault today — `App::can()`
     *    always passes `Site::id()` — but `_apps/cron/asset-reminders.php`
     *    already loops organisations with `Site::forceContext()`, so a job
     *    that asks a capability would.
     *
     * @var array<string, list<string>>
     */
    private static array $inForceMemo = [];

    /** Whether the two storage tables are there; null until first asked. */
    private static ?bool $storageMemo = null;

    /**
     * Forget what was remembered above.
     *
     * Called by `save()` and `forget()` after a write, and by
     * `admin/roles/save.php` after it DELETES a role — the database's own
     * `ON DELETE CASCADE` takes that role out of every set it opened, and
     * nothing here would otherwise be told. Also by
     * `tools/capabilities-selftest.php`, whose section J hides the storage by
     * renaming both tables mid-run.
     *
     * ⚠️ WHAT THIS CANNOT DO: the memo is NOT keyed by connection, so a
     *    script holding two connections to two different databases would read
     *    the first one's answer on the second unless it calls this in
     *    between. A web request has exactly one connection
     *    (`DbServer::connect()` is the one place one is opened, #593), and
     *    nothing in `web/` opens a second — so no page reaches that. It is
     *    written down because a test harness can.
     */
    public static function forgetMemo(): void
    {
        self::$inForceMemo = [];
        self::$storageMemo = null;
    }

    // =========================================================================
    // 🔍 Reading
    // =========================================================================

    /**
     * Are both storage tables there?
     *
     * ⚠️ ASKED BEFORE ANYTHING IS READ, and a missing table means "no
     *    organisation has chosen anything", never an error. Files reach a
     *    server before anybody presses "Run migrations" (#694), and a gate
     *    that threw in that window would lock every door in the portal
     *    between the upload and the upgrade.
     *
     *    `SHOW TABLES LIKE` and not a comparison against a name typed here:
     *    a server with `lower_case_table_names = 1` reports lower-case names,
     *    and `LIKE` ignores case while `in_array(..., true)` does not (#697,
     *    where exactly that comparison made two safety nets inert).
     *
     * @param mysqli $db An open connection.
     *
     * @return bool
     */
    public static function storageExists(mysqli $db): bool
    {
        // Asked once per request: a table does not appear or disappear while
        // one is being served. `forgetMemo()` is what a test calls when it
        // makes that untrue on purpose.
        if (self::$storageMemo !== null) {
            return self::$storageMemo;
        }

        foreach ([self::MAP_TABLE, self::MAP_ROLE_TABLE] as $table) {
            if (self::isPlainName($table) === false) {
                self::$storageMemo = false;

                return false;
            }
            try {
                $result = $db->query("SHOW TABLES LIKE '" . $table . "'");
                if ($result === false) {
                    self::$storageMemo = false;

                    return false;
                }
                $found = $result->num_rows > 0;
                $result->free();
                if ($found === false) {
                    self::$storageMemo = false;

                    return false;
                }
            } catch (\Throwable $e) {
                self::$storageMemo = false;

                return false;
            }
        }

        self::$storageMemo = true;

        return true;
    }

    /**
     * The role keys this organisation has CHOSEN for this capability, or null
     * when it has chosen nothing.
     *
     * Null and the empty array are different answers and the difference is
     * the whole feature: null means "as shipped", and `[]` means "nobody,
     * deliberately".
     *
     * @param mysqli $db         An open connection.
     * @param int    $siteId     The organisation.
     * @param string $capability
     *
     * @return list<string>|null
     */
    public static function chosenRoleKeys(mysqli $db, int $siteId, string $capability): ?array
    {
        return self::readChosenRoleKeys($db, $siteId, $capability, false);
    }

    /**
     * `chosenRoleKeys()`, optionally as a LOCKING read (#866). The one body
     * both readings share, so that "what has this organisation chosen" can
     * never be answered two ways.
     *
     * With `$locking` true both statements end `FOR UPDATE`, which reads the
     * newest COMMITTED rows whatever the transaction's snapshot says, and
     * holds them until the transaction ends. Only `roleKeysInForceLocked()`
     * asks for that, inside a writer's transaction, after
     * `lockMappingOf()`.
     *
     * @return list<string>|null
     */
    private static function readChosenRoleKeys(mysqli $db, int $siteId, string $capability, bool $locking): ?array
    {
        if (self::isKnown($capability) === false) {
            return null;
        }
        if (self::storageExists($db) === false) {
            return null;
        }
        // `FOR UPDATE` and not `FOR SHARE`: MariaDB has no `FOR SHARE`, and
        // the convention here is SQL both engines run (.claude/rules/database.md).
        $lock = $locking === true ? ' FOR UPDATE' : '';

        $mapStmt = $db->prepare(
            'SELECT `mapID` FROM `' . self::MAP_TABLE . '` WHERE `siteID` = ? AND `capabilityKey` = ? LIMIT 1' . $lock
        );
        if ($mapStmt === false) {
            return null;
        }
        $mapStmt->bind_param('is', $siteId, $capability);
        $mapStmt->execute();
        $mapRow = $mapStmt->get_result()->fetch_assoc();
        $mapStmt->close();
        if ($mapRow === null) {
            return null;
        }
        $mapId = (int) $mapRow['mapID'];

        $keys = [];
        $roleStmt = $db->prepare(
            'SELECT `roleKey` FROM `' . self::MAP_ROLE_TABLE . '` WHERE `mapID` = ? ORDER BY `roleKey`' . $lock
        );
        if ($roleStmt === false) {
            return null;
        }
        $roleStmt->bind_param('i', $mapId);
        $roleStmt->execute();
        $result = $roleStmt->get_result();
        while (($row = $result->fetch_assoc()) !== null) {
            $keys[] = strtolower((string) $row['roleKey']);
        }
        $roleStmt->close();

        return $keys;
    }

    /**
     * The role keys that open this capability HERE, right now: the
     * organisation's chosen set where it has one, the shipped set where it
     * has not.
     *
     * @param mysqli $db         An open connection.
     * @param int    $siteId     The organisation.
     * @param string $capability
     *
     * @return list<string>
     */
    public static function roleKeysInForce(mysqli $db, int $siteId, string $capability): array
    {
        // ⚠️ `definition()` FIRST, so an unknown capability still THROWS
        //    rather than being remembered as an empty answer. Without this
        //    the memo would be reached before the only thing that refuses a
        //    mistyped key.
        $shipped = self::standardRoleKeys($capability);

        $memoKey = (string) $siteId . '|' . $capability;
        if (array_key_exists($memoKey, self::$inForceMemo) === true) {
            return self::$inForceMemo[$memoKey];
        }

        $chosen = self::chosenRoleKeys($db, $siteId, $capability);
        $answer = $chosen !== null ? $chosen : $shipped;

        self::$inForceMemo[$memoKey] = $answer;

        return $answer;
    }

    /**
     * 🔒 The role keys that open this capability here, read FRESH and LOCKED,
     * for a writer that is about to act on the answer (#866).
     *
     * Call it only inside a transaction, after `lockMappingOf()`. It is
     * `roleKeysInForce()` with two differences, and both are the point:
     *
     *   - it NEVER uses the request's memo. The memo is what the page asked
     *     before the transaction began; answering from it would judge the
     *     write on exactly the stale facts this method exists to replace.
     *   - it reads with `FOR UPDATE`, so it sees the newest committed mapping
     *     even when something earlier in the transaction fixed a snapshot.
     *
     * It does not write the memo either: what it saw is held only while the
     * lock is, and a later plain read in the same request should not inherit
     * it as if it were still true afterwards.
     *
     * @return list<string>
     */
    public static function roleKeysInForceLocked(mysqli $db, int $siteId, string $capability): array
    {
        // `standardRoleKeys()` first, so an unknown capability THROWS here
        // exactly as it does in `roleKeysInForce()`.
        $shipped = self::standardRoleKeys($capability);
        $chosen  = self::readChosenRoleKeys($db, $siteId, $capability, true);

        return $chosen !== null ? $chosen : $shipped;
    }

    /**
     * 🔒 THE ONE LOCK under which an organisation's mapping is changed, and
     * under which a role change is judged AGAINST that mapping (#866, D-093).
     *
     * It locks the organisation's own `tblSites` row, FOR UPDATE. Every
     * writer of the mapping (`save()`, `forget()`) takes it first inside its
     * transaction, and so does anybody who decides a write by asking which
     * roles open a capability (`PublicWebsiteSetup::whyRoleChangeRefusedUnderLock()`).
     * So the two cannot overlap: whoever is second waits, and then reads what
     * the first committed.
     *
     * A THIRD writer changes the mapping without calling either: deleting a
     * role on the Roles page (`admin/roles/save.php`), whose `ON DELETE
     * CASCADE` takes the role out of every set it opened. It takes this lock
     * too — through its second ask, `whyRoleChangeRefusedUnderLock()`, which
     * runs inside the delete's transaction before the DELETE — so it is
     * covered, but only because that ask comes first; a delete moved ahead of
     * it would change the mapping unlocked.
     *
     * NOT covered: deleting a whole ORGANISATION. Its `tblSites` row cascades
     * to every mapping row and takes no lock here first; with the organisation
     * itself gone there is nothing left to judge a role change against, so
     * this is recorded rather than fixed.
     *
     * WHY THE ORGANISATION'S ROW, and not the mapping's own rows: an
     * organisation that has never chosen anything for a capability HAS no
     * mapping row (that absence is how "as shipped" is stored), and a lock on
     * a row that does not exist is only a gap lock — which MySQL takes under
     * REPEATABLE READ and does NOT take under READ COMMITTED, and which two
     * transactions can both hold at once. The parent row always exists, and a
     * lock on it means the same thing on every isolation level and on both
     * engines. That is the same choice `Auth::storeHash()` makes for #728: lock
     * the PARENT, because the row being guarded against may not exist yet.
     *
     * ⚠️ A LOCK OUTSIDE A TRANSACTION IS DECORATION (#697): under autocommit
     *    it is released the moment this statement ends. Call it only after
     *    `begin_transaction()`. It cannot check that for you: MySQL offers no
     *    variable saying whether a transaction is open (MariaDB's
     *    `@@in_transaction` is not in MySQL).
     *
     * @throws \RuntimeException When the organisation's row is not there: there
     *         is nothing to lock, and a change judged without the lock is
     *         exactly what this exists to stop.
     */
    public static function lockMappingOf(mysqli $db, int $siteId): void
    {
        $stmt = $db->prepare('SELECT `siteID` FROM `tblSites` WHERE `siteID` = ? FOR UPDATE');
        if ($stmt === false) {
            throw new \RuntimeException('The organisation\'s permissions could not be locked.');
        }
        $stmt->bind_param('i', $siteId);
        $stmt->execute();
        $found = $stmt->get_result()->fetch_row();
        $stmt->close();
        if ($found === null) {
            throw new \RuntimeException('The organisation could not be found, so its permissions could not be locked.');
        }
    }

    /**
     * 🚪 May this person do this, in this organisation?
     *
     * The ONE answer. A page asks `App::can()`, which supplies the global
     * administrator flag from the signed-in account; this method takes it as
     * an argument so that it can be answered with no session at all.
     *
     * ⚠️ THE GLOBAL ADMINISTRATOR SHORTCUT IS ASKED OF THE CAPABILITY, NEVER
     *    TAKEN FOR GRANTED. `App::hasRole()` returns true for any global
     *    administrator with no role row, and #724's whole point is a gate
     *    that does not. So the flag is only honoured when the capability's
     *    own entry says `globalAdminFallsOpen`.
     *
     * @param mysqli $db            An open connection.
     * @param int    $userId        The account.
     * @param int    $siteId        The organisation.
     * @param string $capability
     * @param bool   $isGlobalAdmin Whether the account is a global administrator (`isRootAdmin`).
     *
     * @return bool
     *
     * @throws \InvalidArgumentException When the capability is not one this portal offers.
     */
    public static function allows(
        mysqli $db,
        int $userId,
        int $siteId,
        string $capability,
        bool $isGlobalAdmin
    ): bool {
        // Throws on an unknown capability rather than answering false: a
        // mistyped key must be a fault at the moment it is written, not a
        // door that is quietly shut for everybody.
        $definition = self::definition($capability);

        if (self::globalAdminPasses($isGlobalAdmin, $definition['globalAdminFallsOpen']) === true) {
            return true;
        }
        if ($userId <= 0) {
            return false;
        }

        $keys = self::roleKeysInForce($db, $siteId, $capability);
        if (Roles::hasAnyOf($db, $userId, $siteId, $keys) === true) {
            return true;
        }

        // 🙋 #1240: given to this person by name. Only asked of a capability
        //    that declares it may be.
        return $definition['userGrantable'] === true
            && self::userHolds($db, $userId, $siteId, $capability) === true;
    }

    // =========================================================================
    // 🙋 Given to a named person (#1240, migration 335)
    // =========================================================================

    /**
     * Has this person been given this capability by name, here, and do they
     * still have a switched-on account and an active membership? False when
     * the table is not there yet (files arrive before "Run migrations") or
     * cannot be read: nothing is opened on a doubt.
     */
    private static function userHolds(mysqli $db, int $userId, int $siteId, string $capability): bool
    {
        try {
            $stmt = $db->prepare(
                'SELECT 1 FROM `' . self::USER_GRANT_TABLE . '` g '
                . 'JOIN `tblUserSites` us ON us.`userID` = g.`userID` AND us.`siteID` = g.`siteID` AND us.`isActive` = 1 '
                . 'JOIN `tblUsers` u ON u.`userID` = g.`userID` AND u.`isActive` = 1 '
                . 'WHERE g.`siteID` = ? AND g.`capabilityKey` = ? AND g.`userID` = ? LIMIT 1'
            );
            if ($stmt === false) {
                return false;
            }
            $stmt->bind_param('isi', $siteId, $capability, $userId);
            $stmt->execute();
            $found = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();

            return $found;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Has this organisation handed out ANY capability that ships with no
     * role? One query, for the top menu, which would otherwise ask seven
     * capabilities on every page every member opens. It can only ever save
     * work: a "yes" is still followed by allows() for each one. A "no" is
     * safe because such a capability has no shipped role, so with no stored
     * role and no named person nobody can hold it.
     */
    public static function anyHandedOut(mysqli $db, int $siteId): bool
    {
        try {
            $stmt = $db->prepare(
                'SELECT EXISTS (SELECT 1 FROM `' . self::MAP_TABLE . '` m '
                . 'JOIN `' . self::MAP_ROLE_TABLE . '` mr ON mr.`mapID` = m.`mapID` '
                . "WHERE m.`siteID` = ? AND m.`capabilityKey` LIKE 'settings.topic.%') "
                . 'OR EXISTS (SELECT 1 FROM `' . self::USER_GRANT_TABLE . '` WHERE `siteID` = ?) AS found'
            );
            $stmt->bind_param('ii', $siteId, $siteId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            return (int) ($row['found'] ?? 0) === 1;
        } catch (\Throwable $e) {
            // Migration 335 has not run, or the read failed. Roles may still
            // have been ticked, so say "maybe" and let allows() decide.
            return true;
        }
    }

    /**
     * Everybody given this capability by name in this organisation, whether or
     * not their membership is still active, so an administrator can see and
     * remove every one.
     *
     * @return list<array{userID:int, fullName:string, active:bool}>
     */
    public static function userHolders(mysqli $db, int $siteId, string $capability): array
    {
        try {
            $stmt = $db->prepare(
                'SELECT g.`userID`, u.`fullName`, (u.`isActive` = 1 AND COALESCE(us.`isActive`, 0) = 1) AS active '
                . 'FROM `' . self::USER_GRANT_TABLE . '` g '
                . 'JOIN `tblUsers` u ON u.`userID` = g.`userID` '
                . 'LEFT JOIN `tblUserSites` us ON us.`userID` = g.`userID` AND us.`siteID` = g.`siteID` '
                . 'WHERE g.`siteID` = ? AND g.`capabilityKey` = ? ORDER BY u.`fullName`'
            );
            $stmt->bind_param('is', $siteId, $capability);
            $stmt->execute();
            $people = [];
            foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
                $people[] = [
                    'userID'   => (int) $row['userID'],
                    'fullName' => (string) $row['fullName'],
                    'active'   => (int) $row['active'] === 1,
                ];
            }
            $stmt->close();

            return $people;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Give one capability to one named person, in one organisation. The ONE
     * writer of a new grant. Who may ask is the caller's decision
     * (`settings/topic-access.php`: administrators only). The installation's
     * reservation is judged here, from the layer the caller passes; a caller
     * acting for a global administrator passes a layer with no reservation.
     *
     * @param array<string,mixed>|null $installationLayer
     *
     * @return string 'ok' | 'unchanged' | 'unknown' | 'not_allowed' | 'not_a_member' | 'failed'
     */
    public static function grantToUser(
        mysqli $db,
        int $siteId,
        string $capability,
        int $userId,
        ?int $actorId,
        ?array $installationLayer
    ): string {
        if (self::isKnown($capability) === false || self::definition($capability)['userGrantable'] !== true) {
            return 'unknown';
        }
        if (self::whyNotChangeable($capability, $installationLayer) !== '') {
            return 'not_allowed';
        }
        try {
            $member = $db->prepare(
                'SELECT 1 FROM `tblUserSites` us JOIN `tblUsers` u ON u.`userID` = us.`userID` AND u.`isActive` = 1 '
                . 'WHERE us.`userID` = ? AND us.`siteID` = ? AND us.`isActive` = 1 LIMIT 1'
            );
            $member->bind_param('ii', $userId, $siteId);
            $member->execute();
            $isMember = $member->get_result()->fetch_row() !== null;
            $member->close();
            if ($isMember === false) {
                return 'not_a_member';
            }

            $stmt = $db->prepare(
                'INSERT IGNORE INTO `' . self::USER_GRANT_TABLE . '` (`siteID`, `capabilityKey`, `userID`, `grantedByID`, `grantedAtUtc`) '
                . 'VALUES (?, ?, ?, ?, UTC_TIMESTAMP())'
            );
            $stmt->bind_param('isii', $siteId, $capability, $userId, $actorId);
            $stmt->execute();
            $added  = $stmt->affected_rows === 1;
            $newId  = (int) $db->insert_id;
            $stmt->close();
            if ($added === false) {
                return 'unchanged';
            }
        } catch (\Throwable $e) {
            return 'failed';
        }

        Logger::audit(self::USER_GRANT_TABLE, $newId, 'create', null, ['capabilityKey' => $capability], $actorId);
        Logger::activity(
            'CapabilityPersonGrant',
            'Capability "' . $capability . '" in organisation #' . (string) $siteId . ' was given to account #' . (string) $userId,
            $actorId
        );

        return 'ok';
    }

    /**
     * Take a capability away from a named person. A role they hold may still
     * open it.
     *
     * @param array<string,mixed>|null $installationLayer
     *
     * @return string 'ok' | 'unchanged' | 'unknown' | 'not_allowed' | 'failed'
     */
    public static function revokeFromUser(
        mysqli $db,
        int $siteId,
        string $capability,
        int $userId,
        ?int $actorId,
        ?array $installationLayer
    ): string {
        if (self::isKnown($capability) === false || self::definition($capability)['userGrantable'] !== true) {
            return 'unknown';
        }
        if (self::whyNotChangeable($capability, $installationLayer) !== '') {
            return 'not_allowed';
        }
        try {
            $stmt = $db->prepare(
                'DELETE FROM `' . self::USER_GRANT_TABLE . '` WHERE `siteID` = ? AND `capabilityKey` = ? AND `userID` = ?'
            );
            $stmt->bind_param('isi', $siteId, $capability, $userId);
            $stmt->execute();
            $removed = $stmt->affected_rows > 0;
            $stmt->close();
        } catch (\Throwable $e) {
            return 'failed';
        }
        if ($removed === false) {
            return 'unchanged';
        }

        Logger::audit(self::USER_GRANT_TABLE, 0, 'delete', ['capabilityKey' => $capability], null, $actorId);
        Logger::activity(
            'CapabilityPersonRevoke',
            'Capability "' . $capability . '" in organisation #' . (string) $siteId . ' was taken away from account #' . (string) $userId,
            $actorId
        );

        return 'ok';
    }

    /**
     * How many ACTIVE members of this organisation hold at least one of these
     * role keys. Counts PEOPLE, not holdings — somebody holding two of them
     * counts once.
     *
     * The page uses it to warn that a set nobody holds opens the door for
     * nobody. It is a warning and not a refusal: making the mapping and then
     * granting the role is the ordinary order of work.
     *
     * @param mysqli        $db       An open connection.
     * @param int           $siteId   The organisation.
     * @param list<string>  $roleKeys Role keys; an empty list answers 0.
     *
     * @return int
     */
    public static function holderCount(mysqli $db, int $siteId, array $roleKeys): int
    {
        if (count($roleKeys) === 0) {
            return 0;
        }
        $keys = [];
        foreach ($roleKeys as $key) {
            $keys[] = Roles::normaliseKey((string) $key);
        }

        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $stmt = $db->prepare(
            'SELECT COUNT(DISTINCT ur.`userID`) AS cnt FROM `tblUserRoles` ur '
            . 'JOIN `tblRoles` r ON r.`roleID` = ur.`roleID` AND r.`siteID` = ur.`siteID` '
            . 'JOIN `tblUserSites` us ON us.`userID` = ur.`userID` AND us.`siteID` = ur.`siteID` '
            . 'AND us.`isActive` = 1 '
            . 'WHERE ur.`siteID` = ? AND r.`roleKey` IN (' . $placeholders . ')'
        );
        if ($stmt === false) {
            return 0;
        }
        $types  = 'i' . str_repeat('s', count($keys));
        $params = array_merge([$siteId], $keys);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return (int) ($row['cnt'] ?? 0);
    }

    /**
     * The people who hold a capability in one organisation, through the roles
     * it is pointed at there: active accounts, with an active membership.
     *
     * For a page that has to LIST or E-MAIL those people (who can a visitor be
     * assigned to, who is told that one arrived). It is not a gate: "may this
     * person?" is App::can(), which also knows about the global
     * administrator's automatic access. That access is deliberately not
     * listed here, so a hosting provider's administrator is not offered as a
     * church's visitor coordinator or e-mailed about its visitors.
     *
     * @return list<array{userID:int, fullName:string, emailAddress:string}>
     */
    public static function holders(mysqli $db, int $siteId, string $capability): array
    {
        $keys = [];
        foreach (self::roleKeysInForce($db, $siteId, $capability) as $key) {
            $keys[] = Roles::normaliseKey((string) $key);
        }
        if (count($keys) === 0) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, count($keys), '?'));
        $stmt = $db->prepare(
            'SELECT DISTINCT u.`userID`, u.`fullName`, u.`emailAddress` FROM `tblUsers` u '
            . 'JOIN `tblUserRoles` ur ON ur.`userID` = u.`userID` '
            . 'JOIN `tblRoles` r ON r.`roleID` = ur.`roleID` AND r.`siteID` = ur.`siteID` '
            . 'JOIN `tblUserSites` us ON us.`userID` = ur.`userID` AND us.`siteID` = ur.`siteID` AND us.`isActive` = 1 '
            . 'WHERE u.`isActive` = 1 AND ur.`siteID` = ? AND r.`roleKey` IN (' . $placeholders . ') '
            . 'ORDER BY u.`fullName`'
        );
        if ($stmt === false) {
            return [];
        }
        $types  = 'i' . str_repeat('s', count($keys));
        $params = array_merge([$siteId], $keys);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $people = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $people[] = [
                'userID'       => (int) $row['userID'],
                'fullName'     => (string) $row['fullName'],
                'emailAddress' => (string) ($row['emailAddress'] ?? ''),
            ];
        }
        $stmt->close();

        return $people;
    }

    /**
     * Which capabilities would be left with NO roles at all if this role were
     * deleted from this organisation.
     *
     * Why this exists: the storage's foreign key removes a deleted role from
     * every set it was in, which is right — a set naming a role that no
     * longer exists would be a door nobody can see is shut. But if it was the
     * LAST role in a set, the organisation would silently end up with an
     * empty set it never confirmed, which is the one thing the page makes
     * somebody confirm in as many words. So the roles page refuses the delete
     * and says which capability to point elsewhere first.
     *
     * A capability the organisation has NOT chosen anything for cannot be
     * affected: its roles are the shipped list, and deleting an
     * organisation's role does not change that list. (A standard role cannot
     * be deleted at all, which is what makes that true.)
     *
     * @param mysqli $db      An open connection.
     * @param int    $siteId  The organisation.
     * @param string $roleKey The role about to be deleted.
     *
     * @return list<string> Capability keys, possibly empty.
     */
    public static function capabilitiesLeftEmptyByRemoving(mysqli $db, int $siteId, string $roleKey): array
    {
        $key  = Roles::normaliseKey($roleKey);
        $left = [];
        foreach (self::keys() as $capability) {
            $chosen = self::chosenRoleKeys($db, $siteId, $capability);
            if ($chosen === null || count($chosen) === 0) {
                continue;
            }
            // #1240: a capability that ships with no role at all is back where
            // it started when its last role goes. There is nothing to confirm.
            if (self::CAPABILITIES[$capability]['standard'] === []) {
                continue;
            }
            $without = [];
            foreach ($chosen as $existing) {
                if ($existing !== $key) {
                    $without[] = $existing;
                }
            }
            if (count($without) === 0) {
                $left[] = $capability;
            }
        }

        return $left;
    }

    // =========================================================================
    // ✏️ Writing
    // =========================================================================

    /**
     * Record this organisation's set of roles for one capability. The ONE
     * writer; `admin/roles/save.php` is its only caller.
     *
     * Everything that can go wrong is answered as a word rather than thrown,
     * because every one of them is something an administrator can put right
     * on the page they are already looking at:
     *
     *   'ok'            — written.
     *   'unchanged'     — the set was already exactly this.
     *   'unknown'       — not a capability this portal offers.
     *   'not_allowed'   — the code or the installation refuses the change.
     *   'no_storage'    — the database has not had migration 243 yet.
     *   'bad_role'      — a role key that is not one of this organisation's.
     *   'failed'        — the database refused the write.
     *
     * ⚠️ THE WHOLE SET IS REPLACED, inside ONE transaction, and the map row
     *    is written FIRST so that "a choice was made" and "these are the
     *    roles" can never be half true. An organisation choosing an EMPTY set
     *    therefore ends with a map row and no role rows, which is exactly how
     *    "nobody, deliberately" is told apart from "never touched".
     *
     * @param mysqli       $db         An open connection.
     * @param int          $siteId     The organisation.
     * @param string       $capability
     * @param list<string> $roleKeys   The new set; may be empty.
     * @param int|null     $actorId    Who changed it, for the audit trail.
     * @param array<string,mixed>|null $installationLayer `InstallationSettings::layerOrNull()`.
     *
     * @return string One of the words above.
     */
    public static function save(
        mysqli $db,
        int $siteId,
        string $capability,
        array $roleKeys,
        ?int $actorId,
        ?array $installationLayer
    ): string {
        if (self::isKnown($capability) === false) {
            return 'unknown';
        }
        if (self::whyNotChangeable($capability, $installationLayer) !== '') {
            return 'not_allowed';
        }
        if (self::storageExists($db) === false) {
            return 'no_storage';
        }

        // Normalise, drop duplicates, and keep a stable order so an
        // "unchanged" answer is about the SET and not about the order
        // somebody happened to tick the boxes in.
        $wanted = [];
        foreach ($roleKeys as $raw) {
            $key = Roles::normaliseKey((string) $raw);
            if ($key !== '' && in_array($key, $wanted, true) === false) {
                $wanted[] = $key;
            }
        }
        sort($wanted);

        // Every key must be a role THIS organisation has. The storage's
        // foreign key would refuse anything else anyway, but a refusal that
        // says which key was wrong is worth more than an exception, and this
        // also refuses another organisation's role rather than letting the
        // database decide.
        $own = [];
        foreach (Roles::forSite($db, $siteId) as $role) {
            $own[] = strtolower($role['roleKey']);
        }
        foreach ($wanted as $key) {
            if (in_array($key, $own, true) === false) {
                return 'bad_role';
            }
        }

        $before = self::chosenRoleKeys($db, $siteId, $capability);
        if ($before !== null) {
            $sortedBefore = $before;
            sort($sortedBefore);
            if ($sortedBefore === $wanted) {
                return 'unchanged';
            }
        }

        $db->begin_transaction();
        try {
            // 🔒 #866: the organisation's row FIRST, so a role being given or
            //    taken away at this same moment, and judged against this
            //    mapping (D-093), is judged either wholly before this change
            //    or wholly after it — never on the set as it was a moment ago.
            self::lockMappingOf($db, $siteId);

            $mapStmt = $db->prepare(
                'INSERT INTO `' . self::MAP_TABLE . '` (`siteID`, `capabilityKey`, `decidedAtUtc`, `decidedByID`) '
                . 'VALUES (?, ?, UTC_TIMESTAMP(), ?) '
                . 'ON DUPLICATE KEY UPDATE `decidedAtUtc` = UTC_TIMESTAMP(), `decidedByID` = VALUES(`decidedByID`)'
            );
            $mapStmt->bind_param('isi', $siteId, $capability, $actorId);
            $mapStmt->execute();
            $mapStmt->close();

            // The map row's own number, read back rather than taken from
            // `insert_id`: on the second save `ON DUPLICATE KEY UPDATE`
            // leaves `insert_id` holding the number of a row that was never
            // inserted on some versions, and the row already has a number.
            $idStmt = $db->prepare(
                'SELECT `mapID` FROM `' . self::MAP_TABLE . '` WHERE `siteID` = ? AND `capabilityKey` = ? LIMIT 1'
            );
            $idStmt->bind_param('is', $siteId, $capability);
            $idStmt->execute();
            $idRow = $idStmt->get_result()->fetch_assoc();
            $idStmt->close();
            if ($idRow === null) {
                $db->rollback();

                return 'failed';
            }
            $mapId = (int) $idRow['mapID'];

            $wipe = $db->prepare('DELETE FROM `' . self::MAP_ROLE_TABLE . '` WHERE `mapID` = ?');
            $wipe->bind_param('i', $mapId);
            $wipe->execute();
            $wipe->close();

            if (count($wanted) > 0) {
                $add = $db->prepare(
                    'INSERT INTO `' . self::MAP_ROLE_TABLE . '` (`mapID`, `siteID`, `roleKey`) VALUES (?, ?, ?)'
                );
                foreach ($wanted as $key) {
                    $add->bind_param('iis', $mapId, $siteId, $key);
                    $add->execute();
                }
                $add->close();
            }

            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();

            return 'failed';
        }

        // 🗒️ The mapping has changed, so what this request remembered about
        //    it is wrong. Without this the roles page's own success message,
        //    which asks `roleKeysInForce()` immediately afterwards, would
        //    report the set as it was BEFORE the save.
        self::forgetMemo();

        // 🧾 Audited: the capability, what it was and what it is now. Role
        //    KEYS and capability keys only — no account names and no member's
        //    details, exactly as `Roles::grant()` records numbers rather than
        //    names.
        Logger::audit(
            self::MAP_TABLE,
            $mapId,
            $before === null ? 'create' : 'update',
            $before === null ? null : ['capabilityKey' => $capability, 'roleKeys' => implode(',', $before)],
            ['capabilityKey' => $capability, 'roleKeys' => implode(',', $wanted)],
            $actorId
        );
        Logger::activity(
            'CapabilityRolesChange',
            'Capability "' . $capability . '" in organisation #' . (string) $siteId
            . ' is now opened by: ' . (count($wanted) > 0 ? implode(', ', $wanted) : 'nobody by role'),
            $actorId
        );

        return 'ok';
    }

    /**
     * Write the capability keys the INSTALLATION reserves to itself. The ONE
     * writer of `capabilities.locked`; `admin/roles/save.php` is its only
     * caller, and only for a global administrator.
     *
     * ⚠️ IT WRITES THE INSTALLATION-WIDE ROW (`siteID` IS NULL) AND READS
     *    BACK FROM THE INSTALLATION-WIDE ROW, never from the merged
     *    `$SETTINGS`. #674's fault is exactly this shape the other way up: a
     *    form that saves installation-wide while showing the OPEN
     *    ORGANISATION's value lets somebody press Save without touching
     *    anything and make their own value everybody's. There is no
     *    per-organisation row for this key and nothing may ever create one —
     *    an organisation deciding what the installation reserves would be the
     *    whole point inverted.
     *
     * Only keys this portal OFFERS are stored, so a lock cannot be written
     * for a capability that does not exist; `installationLocks()` ignores
     * unknown keys on the way out too, which is what lets an installation
     * keep a lock for a capability that has been withdrawn.
     *
     * @param mysqli       $db      An open connection.
     * @param list<string> $keys    Capability keys to reserve; an empty list reserves nothing.
     * @param int|null     $actorId Who changed it, for the audit trail.
     *
     * @return string 'ok' | 'unchanged' | 'failed'
     */
    public static function saveInstallationLocks(mysqli $db, array $keys, ?int $actorId): string
    {
        $wanted = [];
        foreach ($keys as $raw) {
            $key = trim((string) $raw);
            if (self::isKnown($key) === true && in_array($key, $wanted, true) === false) {
                $wanted[] = $key;
            }
        }
        sort($wanted);
        $value = implode(',', $wanted);

        try {
            $read = $db->prepare(
                'SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL LIMIT 1'
            );
            $key  = self::LOCK_SETTING_KEY;
            $read->bind_param('s', $key);
            $read->execute();
            $row = $read->get_result()->fetch_assoc();
            $read->close();
            $before = $row === null ? '' : (string) ($row['settingValue'] ?? '');

            if ($before === $value) {
                return 'unchanged';
            }

            $write = $db->prepare(
                'INSERT INTO `tblSettings` (`siteID`, `settingKey`, `settingValue`, `defaultValue`, `isSensitive`) '
                . "VALUES (NULL, ?, ?, '', 0) "
                . 'ON DUPLICATE KEY UPDATE `settingValue` = VALUES(`settingValue`)'
            );
            $write->bind_param('ss', $key, $value);
            $write->execute();
            $write->close();
        } catch (\Throwable $e) {
            return 'failed';
        }

        Logger::audit(
            'tblSettings',
            0,
            'update',
            ['settingKey' => self::LOCK_SETTING_KEY, 'settingValue' => $before],
            ['settingKey' => self::LOCK_SETTING_KEY, 'settingValue' => $value],
            $actorId
        );
        Logger::activity(
            'CapabilityLocksChange',
            'The installation now reserves these capabilities: '
            . ($value !== '' ? $value : 'none'),
            $actorId
        );

        return 'ok';
    }

    /**
     * Put a capability's roles back to the shipped set by FORGETTING the
     * organisation's choice — so it becomes "as shipped" again rather than "a
     * chosen set that happens to match".
     *
     * The difference is visible on the page and matters: an organisation that
     * has made no choice follows the portal if the shipped set ever changes,
     * and one that has chosen does not.
     *
     * @param mysqli   $db         An open connection.
     * @param int      $siteId     The organisation.
     * @param string   $capability
     * @param int|null $actorId
     * @param array<string,mixed>|null $installationLayer
     *
     * @return string 'ok' | 'unchanged' | 'unknown' | 'not_allowed' | 'no_storage' | 'failed'
     */
    public static function forget(
        mysqli $db,
        int $siteId,
        string $capability,
        ?int $actorId,
        ?array $installationLayer
    ): string {
        if (self::isKnown($capability) === false) {
            return 'unknown';
        }
        if (self::whyNotChangeable($capability, $installationLayer) !== '') {
            return 'not_allowed';
        }
        if (self::storageExists($db) === false) {
            return 'no_storage';
        }

        $before = self::chosenRoleKeys($db, $siteId, $capability);
        if ($before === null) {
            return 'unchanged';
        }

        // 🔒 #866: forgetting a choice CHANGES which roles open the door —
        //    back to the shipped one — so it takes the same lock as `save()`,
        //    inside a transaction (it used to be one bare statement, which
        //    took no lock anybody else could wait on). Without it, somebody
        //    giving themselves the shipped role at this same moment was
        //    judged on the chosen set, which did not include it.
        $db->begin_transaction();
        try {
            self::lockMappingOf($db, $siteId);
            // The role rows go with it through `ON DELETE CASCADE`.
            $stmt = $db->prepare(
                'DELETE FROM `' . self::MAP_TABLE . '` WHERE `siteID` = ? AND `capabilityKey` = ?'
            );
            $stmt->bind_param('is', $siteId, $capability);
            $stmt->execute();
            $stmt->close();
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollback();

            return 'failed';
        }

        // 🗒️ Same reason as in `save()`: the door is back to the shipped
        //    roles now, and this request remembered the chosen set.
        self::forgetMemo();

        Logger::audit(
            self::MAP_TABLE,
            0,
            'delete',
            ['capabilityKey' => $capability, 'roleKeys' => implode(',', $before)],
            null,
            $actorId
        );
        Logger::activity(
            'CapabilityRolesReset',
            'Capability "' . $capability . '" in organisation #' . (string) $siteId
            . ' is back to the roles it ships with',
            $actorId
        );

        return 'ok';
    }
}
