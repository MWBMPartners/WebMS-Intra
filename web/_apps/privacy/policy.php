<?php
// Path: public_html/privacy/policy.php
/**
 * Public — Privacy policy page surfacing the GDPR erasure policy.
 *
 * @package   Portal\Privacy
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/235
 */

declare(strict_types=1);

use Portal\Core\ActivityLogRetention;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\GeocodeCacheRetention;
use Portal\Core\GivingRetention;
use Portal\Core\Site;

Auth::ensureSession();

$settings = App::settings();
$portalName = (string) ($settings['site']['name'] ?? 'Portal');
$contact    = (string) ($settings['privacy']['erasureContact'] ?? '');

// 🧾 How long THIS organisation keeps a donor's name on giving records
//    (roll-out package A2b). This used to read one installation-wide number,
//    `privacy.financialRetentionYears`, and print it beside "to comply with
//    HMRC requirements": one country's tax office, stated as fact to every
//    member of every customer. Each organisation now has its own figure, and
//    until it has confirmed one the page says so instead of naming a number
//    as a rule. A database not yet upgraded has no such settings and falls
//    back to the same cautious wording.
try {
    $givingRule = GivingRetention::ruleForSite(Site::id());
} catch (\Throwable $e) {
    $givingRule = null;
}

// #703 round 12: whether this organisation keeps the giver's name on every
// gift, for the "Financial records" sentence. (The exception's two branches
// below test the rule themselves, and a coverage check counts those two.)
$everyGiftKept = ($givingRule['scope'] ?? '') === GivingRetention::SCOPE_ALL;
// 🧾 #939 / D-167: "tax receipt" appears only where THIS organisation says it issues them.
//    With no rule readable the wording that is true of every organisation is used.
$receiptedWords = GivingRetention::receiptedGiftWords(($givingRule['issuesReceipts'] ?? false) === true);

// 📜 #940 (D-117, D-118): how long THIS organisation's activity log is kept, for
// the "Records kept for security" sentence. A failed read is its own answer
// and names no figure (ActivityLogRetention::memberFactsForSite()).
$activityLogFacts = ActivityLogRetention::memberFactsForSite($mysqli, Site::id());

$pageTitle   = 'Privacy policy';
$pageSection = 'privacy';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Privacy policy' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-shield-halved me-2"></i>Privacy policy</h1>

<p>This portal is operated by <strong><?php echo htmlspecialchars($portalName, ENT_QUOTES, 'UTF-8'); ?></strong>.
We handle personal data under the UK GDPR and the Data Protection Act 2018.</p>

<h3>Your rights</h3>
<ul>
    <?php // 🗣️ #703 round 7: this said you could "download everything we hold about you" from My data.
          //    Untrue: My data's download holds only its inventory (each kind of record, how many, and what
          //    an erasure would do with it). The copy of the data itself is Data Export.
          // 🗣️ #1012: still true, but no longer complete since #929 - both pages also show the records that
          //    carry the member's name because they MADE them (GdprEraser::recordsCarryingYourName(), D-142),
          //    listed by kind, day and organisation (none for a DBS check: tblDbsChecks has no organisation
          //    column), and only counted in an organisation the member cannot open (D-151). Pinned as rendered ("privacy policy, your rights") by section P of
          //    tools/erasure-pages-selftest.php. ?>
    <li><strong>Article 15 — Right of access</strong>: download a copy of your data from <a href="<?php echo htmlspecialchars(Site::url('account/data-export'), ENT_QUOTES, 'UTF-8'); ?>">/account/data-export</a>; <a href="<?php echo htmlspecialchars(Site::url('account/my-data'), ENT_QUOTES, 'UTF-8'); ?>">/account/my-data</a> lists each kind of record we hold about you and what an erasure would do with it. Both also show the records that carry your name because you made them, such as a pastoral visit, or a DBS check you recorded for somebody else. Those are usually about somebody else, so each is listed only by its kind, the day it was made and the organisation that holds it (a DBS check is not recorded against any one organisation, so none is given for it), and one held by an organisation you cannot open here is only counted.</li>
    <li><strong>Article 17 — Right to erasure</strong>: file a request at <a href="<?php echo htmlspecialchars(Site::url('account/erasure-request'), ENT_QUOTES, 'UTF-8'); ?>">/account/erasure-request</a>. We respond within one month.</li>
    <li><strong>Article 16 — Right to rectification</strong>: edit your profile via <a href="<?php echo htmlspecialchars(Site::url('account'), ENT_QUOTES, 'UTF-8'); ?>">/account</a>.</li>
    <li><strong>Article 21 — Right to object</strong>: unsubscribe from any newsletter via the link in its footer.</li>
</ul>

<h3>Data we hold</h3>
<p>Sign in to see the exact inventory at <a href="<?php echo htmlspecialchars(Site::url('account/my-data'), ENT_QUOTES, 'UTF-8'); ?>">/account/my-data</a>. In summary we hold: profile information (name, email), authentication tokens, app-specific records (attendance, expenses, giving, etc.), and audit logs.</p>
<?php // 🏠 #1037, D-183: remembered map positions of homes are personal data, worded in ONE place
      //    (GeocodeCacheRetention::privacyWords()). Its own paragraph here, deliberately OUTSIDE the
      //    "Retention policy" list, whose rendered text is pinned whole by the erasure-pages test. ?>
<p data-geocode-home-notice="1"><strong>Remembered map positions of homes.</strong> <?php echo htmlspecialchars(GeocodeCacheRetention::privacyWords($mysqli), ENT_QUOTES, 'UTF-8'); ?></p>

<?php // 🎞️ #1257 (B6, D-283): what a video sent with a suggestion keeps. Outside the "Retention policy" list on purpose. ?>
<p data-noticeboard-video-notice="1"><strong>Videos sent with a suggested notice.</strong> A video is stored exactly as you sent it, so details your phone saved in it, such as where and when it was filmed, stay inside it. Before a manager approves your notice they can see those details, and, where this organisation allows maps for them, a link they may click to see that place on a map: nothing is sent to the map company (OpenStreetMap) unless they click, and then only the place's latitude and longitude, not your name. Once approved, the video is public on the board, with whatever it holds.</p>
<?php // 📊 #1257 (B3, D-279): the noticeboard's view totals. Outside the "Retention policy" list on purpose, like the paragraph above. ?>
<p data-noticeboard-counts-notice="1"><strong>Looks at noticeboard notices.</strong> We count how many times each notice is looked at: opened on the board, its public page viewed, its QR code scanned, its event link followed and its calendar file or PDF downloaded. A count is a daily total for the notice and nothing else. It is not tied to you, your device, your address or your sign-in, and we record nothing about who looked. The board's managers see the totals as rough figures, and totals older than 13 months are deleted.</p>

<h3>Retention policy</h3>
<ul>
    <?php // 💳 #808 round 3: "On a payment ... your name and the link to you are removed" had no exception,
          //    while Payments::ingestWebhook() keeps the payment company's message (name, e-mail, address)
          //    in tblWebhookEvent, which no erasure reaches; only run_webhook_payload_sweep() empties it,
          //    after `webhooks.payload.retentionDays` (90 by default). Pinned whole by section F of
          //    tools/erasure-pages-selftest.php and by section V of tools/outside-services-selftest.php. ?>
    <li><strong>Financial records</strong> (expenses, giving, payments) are kept to meet tax and accounting law. On erasure they are kept, not deleted, and the amounts and dates stay. On a payment, and on a gift that is not kept for tax, your name and the link to you are removed. The one exception for a payment is the payment company's own message about it, which can hold the name, e-mail address and billing or delivery address you gave that company: an erasure does not reach it, and it is kept until the nightly clear-out empties it, after 90 days unless this installation has chosen another period or to keep them for ever, and only once that scheduled job has been set up (see Outside companies, below). An expense claim keeps your account number, because a claim must say who was paid; your account itself is emptied, but that number can still be matched back to you wherever a record keeps your name beside it: gifts kept for tax<?php echo $everyGiftKept === true ? ' (for this organisation, every gift)' : ''; ?> keep your name with your number until this organisation's keep-until date (see the exception below), and so do the records a worker or volunteer made (see the point about having worked or volunteered here).
        <?php if ($givingRule !== null && $givingRule['confirmed'] === true): ?>
            One exception: <?php echo htmlspecialchars($receiptedWords, ENT_QUOTES, 'UTF-8'); ?><?php echo $givingRule['scope'] === GivingRetention::SCOPE_ALL ? ' (for this organisation, every gift)' : ''; ?> keep your name and home address for <?php echo (int) $givingRule['years']; ?> <?php echo (int) $givingRule['years'] === 1 ? 'year' : 'years'; ?> after the end of the financial year of your last such gift, so that this organisation can show them to the tax authority if it is asked to. They are then cleared automatically, by the portal's clear-out job (which runs each night once it has been set up) - but never while a hold is on, which this organisation, or whoever runs this installation, can switch on during an audit or a tax enquiry.
        <?php else: ?>
            One exception: <?php echo htmlspecialchars($receiptedWords, ENT_QUOTES, 'UTF-8'); ?><?php echo $givingRule !== null && $givingRule['scope'] === GivingRetention::SCOPE_ALL ? ' (for this organisation, every gift)' : ''; ?> keep your name and home address for a number of years, so that this organisation can show them to the tax authority if it is asked to. This organisation has not yet confirmed how many years; until it has, they are kept. Once the period is set and has ended they are cleared automatically, by the portal's clear-out job (which runs each night once it has been set up) - but never while a hold is on, which this organisation, or whoever runs this installation, can switch on during an audit or a tax enquiry.
        <?php endif; ?>
        <?php // 🗣️ #703 round 12: "On a gift or a payment your name ... removed" was untrue of a gift
              //    kept for tax; "gifts kept for tax" left out "every gift" where the organisation keeps
              //    them all; and "They are then cleared automatically" left out the hold, and that the
              //    clearing is a scheduled job that has to be set up. The sentence still BEGINS "They are
              //    then cleared automatically", which an older check (section G) pins. ?>
    </li>
    <li><strong>Authentication artefacts</strong> (sessions, WebAuthn credentials, TOTP backup codes, OAuth tokens) are deleted on request.</li>
    <?php // 🗣️ #703 round 6: this said such content "is anonymised", and that "the body remains" -
          //    untrue on both counts: what it says can still mention you, the change history can hold
          //    your account number, and a prayer request's own words are emptied (#715).
          //    #1009 round 2: "a prayer request you made" was untrue of one sent through the
          //    anonymous form - it carries no account number, so the member's own erasure, which
          //    matches `submitterID`, never reaches it; only a visitor-address request does (D-176).
          //    #1009 round 3: "the name and e-mail address you typed" is gone from the account
          //    sentence - the members' form and the API store neither, so it described nothing. ?>
    <li><strong>User-generated content</strong> (announcements, recordings, etc.) is kept, with the link to you removed from it; what it says can still mention you, and the change history can still hold your account number (see below). A prayer request you made from your account has its subject, its body, the network address it was sent from, and any prayer partner's note about it emptied. A request sent through the anonymous prayer form is not linked to your account, so erasing your account does not reach it: it can be erased only if you ask the organisation, and only if you gave an e-mail address with it.</li>
    <li><strong>Your user row</strong> is emptied and marked with the tombstone <code>[Deleted User]</code> rather than deleted, so historical foreign-key links don't cascade-blow attribution we want to keep. Most records that point at it lose your account number, but some keep it on purpose: your expense claims, your own DBS checks, your tax declarations, an approval step given to you by name and the record of each giving statement issued to you. Some keep your name as well: gifts kept for tax, offering envelopes that will become such gifts, your tax declarations and a giving statement's file at this organisation, if it is keeping your name, where all the gifts on it are kept or its period cannot be told from it, with any home address held for you (see Financial records, above); and the pastoral visits, care cases, DBS checks or children's check-ins you made (see the next point).</li>
    <?php // 🧾 #703, the owner's decisions D-016, D-110, D-111 and D-113: say plainly
          //    what a worker cannot expect, and what keeping the number costs them. ?>
    <li><strong>If you worked or volunteered here</strong>, the pastoral visits you made, the care cases you opened, the DBS (safeguarding) checks you recorded and the children you checked in or out keep your <strong>name and account number</strong> as the person who did it, even after you are erased. A safeguarding record must still say who carried it out. Because your account number stays on them, anyone who can read the database or a backup could use them to tell which of your other kept records (an expense claim, for instance) were yours.</li>
    <?php // 🧾 #703 round 5: the records kept for security and as a history of changes. Each
          //    clearing rule is read from the code (see GdprEraser's tblUsers reason), and the
          //    sentence does not claim to be every place a number can be written.
          //    #940 (D-117, D-118): the activity log's clause is THIS organisation's real
          //    period - a number of days, or kept for ever by this organisation's choice or
          //    the whole portal's - worded in ONE place, ActivityLogRetention::
          //    privacyNoticeClause(), from the reader the clear-out uses. It used to say
          //    "a year unless changed", which stopped being enough when "never" became a
          //    choice. The last sentence is #933's: an erasure leaves what a log record SAYS,
          //    and some records give a full name or an e-mail address, so "kept for ever"
          //    keeps those too. "Some", not a list - no list of those writers is complete. ?>
    <li><strong>Records kept for security and as a history of changes</strong> can mention your account number, in what they describe or in a stored copy of a record that was changed: <span data-activity-log-retention="<?php echo htmlspecialchars($activityLogFacts['state'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(ActivityLogRetention::privacyNoticeClause($activityLogFacts), ENT_QUOTES, 'UTF-8'); ?></span>; the change history of records, which nothing clears; and rate-limit records, tidied away only when a later request of the same kind happens to trigger it, so one can stay for a long time. Neither of these lists is every place your number may be written: anything typed about you can mention it too. What a record in the activity log says is kept as it was written for as long as the record is, and some give a person's full name or e-mail address as well as an account number.</li>
</ul>

<?php // 🌐 #1019 (D-178): the privacy notice names network addresses and why they are kept. The
      //    same template as the Privacy & Data Protection page, under its own heading so the pinned
      //    "Retention policy" section above is unchanged. ?>
<h3>Network addresses</h3>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'network-addresses.php'; ?>

<?php // 🛂 #808 (D-158): every outside company a page can reach, named, through ONE template shared
      //    with the Privacy & Data Protection page; the words are OutsideServices::SERVICES, ::NAMED and ::USED_BY_ORGANISATION (D-195). ?>
<h3>Outside companies</h3>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'outside-services-notice.php'; ?>

<h3>Contact</h3>
<p>Data protection enquiries: <?php if ($contact !== ''): ?><a href="mailto:<?php echo htmlspecialchars($contact, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($contact, ENT_QUOTES, 'UTF-8'); ?></a><?php elseif (App::isAdmin() === true): ?><em>Only administrators see this: no erasure contact is set. <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('settings') . '?find=privacy.erasureContact', ENT_QUOTES, 'UTF-8'); ?>">Set it in Admin, Settings</a>.</em><?php else: ?>please ask the organisation that runs this portal.<?php endif; ?></p>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
