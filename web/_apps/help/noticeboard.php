<?php
// Path: apps/help/noticeboard.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre — Noticeboard Guide 📌
 * -----------------------------------------------------------------------------
 * Walkthrough of the Community Noticeboard poster wall: poster types (Canva
 * embed / image / video / text), once-vs-weekday scheduling, colour/aspect/
 * serif styling, the tap-to-expand + QR share flow, and the admin-only
 * management panel.
 * -----------------------------------------------------------------------------
 * @package    Portal\Help
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2025-present MWBM Partners Ltd (t/a MWservices)
 * @license    All Rights Reserved
 * @version    1.0.0
 * @link       https://github.com/MWBMPartners/WebMS-Intra/issues/362
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$pageTitle   = 'Help - Noticeboard';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'Noticeboard' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-thumbtack me-2"></i>Noticeboard Guide</h1>
        <p class="text-secondary mb-0">A visual poster wall for what's on — browse, tap for details, and (if you're an admin) pin up new notices.</p>
    </div>
    <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<!-- 🧭 Table of contents -->
<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <a href="#overview" class="badge text-bg-secondary text-decoration-none">What is the Noticeboard?</a>
            <a href="#poster-types" class="badge text-bg-secondary text-decoration-none">Poster Types</a>
            <a href="#scheduling" class="badge text-bg-secondary text-decoration-none">Scheduling</a>
            <a href="#styling" class="badge text-bg-secondary text-decoration-none">Styling a Poster</a>
            <a href="#viewing" class="badge text-bg-secondary text-decoration-none">Viewing &amp; QR Share</a>
            <a href="#admins" class="badge text-bg-secondary text-decoration-none">For Admins</a>
            <a href="#manage" class="badge text-bg-secondary text-decoration-none">Managing several noticeboards</a>
            <a href="#suggest" class="badge text-bg-secondary text-decoration-none">Suggesting a notice</a>
            <a href="#alerts" class="badge text-bg-secondary text-decoration-none">Alerts</a>
            <a href="#counts" class="badge text-bg-secondary text-decoration-none">Looked-at totals</a>
            <a href="#manager-video" class="badge text-bg-secondary text-decoration-none">A video's hidden details</a>
            <a href="#welsh" class="badge text-bg-secondary text-decoration-none">Welsh</a>
        </div>
    </div>
</div>

<!-- 1️⃣ Overview -->
<section id="overview" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-thumbtack me-2"></i>What is the Noticeboard?</h2>
    <p>
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('noticeboard'), ENT_QUOTES, 'UTF-8'); ?>">Noticeboard</a> is a visual "pinboard" of what's coming up at your
        site — think of a physical corkboard of posters, but shareable and always up to date.
        Each notice is a poster tile with a title, category, date/time, location, and (optionally)
        an image, video, Canva design, or plain text card.
    </p>
    <p>
        Unlike <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('announcements'), ENT_QUOTES, 'UTF-8'); ?>">Announcements</a> (which are short text notices in a list),
        the Noticeboard is designed to look and feel like a wall of real posters — full of colour,
        imagery, and variety.
    </p>
</section>

<!-- 2️⃣ Poster types -->
<section id="poster-types" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-images me-2"></i>Poster Types</h2>
    <p>Every poster uses one of four media types:</p>

    <div class="portal-data-list">
        <div class="portal-data-row">
            <div class="col-12 col-md-3"><strong><i class="fa-brands fa-canva me-1"></i>Canva embed</strong></div>
            <div class="col-12 col-md-9">Paste a Canva design's share link and it renders live on the tile, so any updates you make in Canva show up on the board automatically.</div>
        </div>
        <div class="portal-data-row">
            <div class="col-12 col-md-3"><strong><i class="fa-solid fa-image me-1"></i>Image</strong></div>
            <div class="col-12 col-md-9">A single photo or graphic as the poster's background.</div>
        </div>
        <div class="portal-data-row">
            <div class="col-12 col-md-3"><strong><i class="fa-solid fa-video me-1"></i>Video</strong></div>
            <div class="col-12 col-md-9">A short looping video clip in place of a static image.</div>
        </div>
        <div class="portal-data-row">
            <div class="col-12 col-md-3"><strong><i class="fa-brands fa-youtube me-1"></i>YouTube or Vimeo link</strong></div>
            <div class="col-12 col-md-9">Paste the link to a video on YouTube or Vimeo (for example <code>https://www.youtube.com/watch?v=wFhlwVMb9wY</code>) in the same box as a picture address. The card shows the video's own picture; when someone opens the notice, the video plays in the company's player. Everyone who sees the board, or the posters on your public website, loads that picture from the video company, whether or not they play the video, and the portal's privacy pages say so. A Vimeo picture is asked for once, when you save the notice: if Vimeo gives none, the notice is still saved without one. The foyer screen shows the picture only, and the public website shows the picture with a link to watch the video.</div>
        </div>
        <div class="portal-data-row">
            <div class="col-12 col-md-3"><strong><i class="fa-solid fa-font me-1"></i>Text</strong></div>
            <div class="col-12 col-md-9">No media at all — a styled colour card carrying just the title, kicker, and details. The simplest option when you don't have artwork ready.</div>
        </div>
    </div>
    <p class="text-muted small mt-3 mb-0">
        Every poster also carries a short <strong>kicker</strong> (a small eyebrow line above the
        title, e.g. "Live Music" or "Fundraiser") and a <strong>category</strong> used for the
        filter pills at the top of the board.
    </p>
</section>

<!-- 3️⃣ Scheduling -->
<section id="scheduling" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-calendar-check me-2"></i>Scheduling</h2>
    <p>Each poster is scheduled one of two ways:</p>
    <ul>
        <li>
            <span class="badge bg-primary-subtle text-primary-emphasis">
                <i class="fa-solid fa-calendar-day me-1"></i>Once
            </span>
            — a single fixed date (and optional time). Best for one-off events, fairs, and
            performances. The poster stays up for the whole of its day and drops off the board,
            the foyer screen and the public website the day after.
        </li>
        <li>
            <span class="badge bg-info-subtle text-info-emphasis">
                <i class="fa-solid fa-repeat me-1"></i>Weekly
            </span>
            — recurs on a chosen day of the week (e.g. every Saturday) with an optional time,
            for regular fixtures like a market, a class, or a weekly group. There's no end date
            to set — it simply keeps recurring until the poster is edited or removed.
        </li>
    </ul>
    <p class="text-muted small mb-0">
        Every poster can also carry an optional <strong>location</strong> and a <strong>link</strong>
        through to the official event page — see <a href="#viewing">Viewing &amp; QR Share</a> below
        for how the link is opened.
    </p>
</section>

<!-- 4️⃣ Styling -->
<section id="styling" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-palette me-2"></i>Styling a Poster</h2>
    <p>Three independent style choices control how a poster looks on the wall:</p>
    <ul>
        <li><strong>Colour</strong> — pick an accent swatch from the board's built-in palette; it tints the poster's card and text.</li>
        <li><strong>Aspect ratio</strong> — choose the tile's shape (square, portrait, or a taller poster-like ratio) so it best fits your artwork.</li>
        <li><strong>Serif toggle</strong> — switch the title between a bold sans-serif look and a more editorial serif typeface, depending on the tone you want (playful vs. formal).</li>
    </ul>
    <p class="text-muted small mb-0">
        Picking a Canva design's share link automatically carries over its own aspect ratio, so
        you usually won't need to set that manually for Canva posters.
    </p>
</section>

<!-- 🌐 Posters on the public website (#493 P2a) -->
<section id="public-website" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-globe me-2"></i>Posters on the public website</h2>
    <p>
        A poster can also appear on your organisation's public website, which anybody can read without signing in.
        Nothing goes there until somebody ticks it: every poster starts off the website, including new ones. Choose
        which posters show on <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('noticeboard/website'), ENT_QUOTES, 'UTF-8'); ?>">Noticeboard, Public website</a>:
        tick <strong>Show on the public website</strong>, and if you like give a first and a last day (both days count,
        an empty date means no limit, and the dates follow your organisation's calendar). A one-off poster also
        comes off the website once its own date has passed.
    </p>
    <p class="text-muted small">
        Your organisation's administrators can change this; the permission &ldquo;Choose what appears on the public
        website&rdquo; on the Roles page can be given to other roles too (the Website Editor role exists for it).
        Editing a poster on the board never puts it on the public website. Removing one takes it off the website
        and the foyer screen. A poster's picture or video can
        be opened by anybody who has its link (that is how the QR code works), whether or not it is ticked.
    </p>
</section>

<!-- 📺 The foyer screen (#493 P2b, D-086) -->
<section id="foyer-screen" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-tv me-2"></i>The foyer screen</h2>
    <p>
        A screen in your building can play the posters full-screen, one after another, with nobody signed in.
        An administrator opens <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('noticeboard/foyer/setup'), ENT_QUOTES, 'UTF-8'); ?>">Noticeboard, Foyer screen</a>,
        makes a link, and opens it on the screen (or scans its QR code with it). The same page has <strong>Preview the screen</strong>
        and <strong>Copy link</strong> buttons, and a box for how many seconds each slide shows (from 6 to 30; twelve if you
        never choose). A video slide always plays to its end before the next one. You can also tick a small
        <strong>QR code in the corner</strong>: it appears only for notices that are already on the public website, so
        people in the foyer can open that notice on their phone, and never for a members-only notice. Slides fade into
        each other, unless the screen's own setting asks for reduced motion, when they simply change. The screen asks
        the browser to keep itself awake (not every screen's browser allows that) and hides the mouse pointer when it is
        still. Notices come in order of their next date, soonest first. Every thirty minutes the screen checks for changes and shows them; if the portal is closed for an
        upgrade or cannot be reached at that moment, it keeps showing what it has and tries again a minute later.
    </p>
    <p class="text-muted small">
        Anybody who has the link can see the screen, so keep it to the screens it is for. If it reaches somebody it
        should not, press <strong>Make a new link</strong> and confirm: the old one stops working, and a screen still showing it
        stops within half an hour. (Restoring a backup taken before that brings the old link back, so make a new link
        again after such a restore. A whole restore likewise brings back any notice share links that were switched off after the backup was taken, so check them too.) Switching the Noticeboard off for your organisation stops the screen too. A
        stopped screen shows &ldquo;Not found&rdquo; and does not start again by itself: open the link on it again
        when it should. Unless you choose otherwise, the screen shows only
        posters on the public website. Your installation may let your organisation's global administrator choose to
        show every poster on the board instead; that choice is on the same page, and it is worth remembering that
        anybody walking into the building can read the screen.
    </p>
</section>

<!-- 5️⃣ Viewing & QR share -->
<section id="viewing" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-qrcode me-2"></i>Viewing &amp; QR Share</h2>
    <p>
        Tap any poster on the board to open it full-size. From there:
    </p>
    <ul>
        <li>If the poster has a <strong>link</strong>, tapping the enlarged poster again opens the official event page in a new tab.</li>
        <li>Tapping outside the enlarged poster closes it and returns you to the board.</li>
        <li>A <strong>Share</strong> button on the enlarged view shares or copies a link to that notice.</li>
        <li>A <strong>QR</strong> button shows a <strong>QR code</strong> that points straight back to that notice — handy for printed flyers, noticeboards in other rooms, or a slide at the front of a meeting.</li>
    </ul>
</section>

<!-- 📅 Calendar files, printing, PDFs and how times are written (#1257 B1; D-279, D-280) -->
<section id="files" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-calendar-plus me-2"></i>Calendar files, printing and PDFs</h2>
    <p>
        A notice that has a coming date can be added to anybody's calendar, printed, or downloaded as a one-page PDF.
        A notice that is on the <strong>public website</strong> offers these on its own public page (the page its QR code opens):
        <em>Add to calendar</em> and <em>Download as a PDF</em>. That page is also laid out for printing on A4 paper, and it prints
        well on A5 too; use your browser's own Print, or print the PDF. A notice that is <strong>not</strong> public offers its
        calendar file and PDF only to a signed-in member who is allowed to see it. Anybody else, and a notice that has
        ended or been taken down, simply gets &ldquo;not found&rdquo;.
    </p>
    <p>
        The calendar file names your organisation's time zone, so the time is right wherever the person's phone is. It
        carries the notice's real end time (a notice with a start time and no end time lasts one hour in the calendar;
        a notice with no time is an all-day entry) and its real repeat, with the days it skips left out, and a run of
        days with some weekdays left out is repeated on the other weekdays only. The PDF holds the title, when, where,
        the details, the picture (a JPEG or PNG; other kinds are left out) and a QR code and address for the notice.
    </p>
    <p>
        <strong>How times are written.</strong> Every time on the noticeboard (the board, the foyer screen, the public website
        and the public pages) is written in the time style your organisation chose in its settings under
        <em>How should times be written?</em>, the same style the calendar uses. If your organisation has not chosen,
        that is the 24-hour clock, for example 19:30.
    </p>
    <p>
        <strong>The order of notices.</strong> The public website, its notice pages and the foyer screen list notices by their
        next date, soonest first, after taking away notices that have ended. A website that shows five notices shows the five
        that come first. A website snippet can show one kind of notice only: add <code>data-category="Family"</code> (the
        category's name, capitals do not matter) to the pasted script line. A notice's longer <em>details</em> and its
        description of the picture (read aloud to people who cannot see it) are plain text on every one of these.
    </p>
</section>

<!-- 6️⃣ Admins -->
<section id="admins" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-gauge-high me-2"></i>For Admins</h2>
    <p>
        Site admins see an <em>Add notice</em> button and a <em>Manage</em> button on the Noticeboard page. From there
        you can:
    </p>
    <ul>
        <li><strong>Pin a new notice</strong> — fill in the title, kicker, category, media, schedule, styling, and optional link, then save it straight to the board.</li>
        <li><strong>Edit an existing notice</strong> — open <em>Manage</em> and choose Edit beside the notice in the list.</li>
        <li><strong>Remove a notice</strong> — open <em>Manage</em> and choose Remove. You are asked first, and it comes off the foyer screen and the public website as well.</li>
    </ul>
    <p class="text-muted small mb-0">
        Each notice is saved on its own, and straight away — there's no separate publish step. If somebody else has
        changed the same notice since you opened the board, you are told, and nothing of theirs is overwritten. Only site admins can make changes; everyone else sees a read-only board.
    </p>
</section>

<!-- 7️⃣ The manage section (#1257) -->
<section id="manage" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-sliders me-2"></i>Managing several noticeboards</h2>
    <p>
        Your organisation can have more than one noticeboard, for example one for the whole community and one for the youth group.
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('noticeboard/manage'), ENT_QUOTES, 'UTF-8'); ?>">Manage noticeboards</a>
        (also on the Admin menu) lists the boards you look after. Everybody else sees nothing there.
    </p>
    <h3 class="h6">Who can do what</h3>
    <ul>
        <li><strong>Administrators</strong>, and anybody given the permission <em>Manage every noticeboard</em>, can make a noticeboard, change its settings, choose its managers and archive it.</li>
        <li><strong>A manager</strong> is a person an administrator has named for <em>one</em> board. They can add, change, pin and remove that board's notices and its categories. They cannot change who sees the board or who manages it, and they cannot reach any other board.</li>
        <li>A board with no named managers is still managed by administrators.</li>
    </ul>
    <h3 class="h6">The notices of a board</h3>
    <ul>
        <li><strong>Pin</strong> a notice to list it first. Use the arrows to put pinned notices in your order; the others follow their dates.</li>
        <li><strong>Show from / Show until</strong> keeps a notice off the board before its first day and takes it off after its last day. Managers still see it here.</li>
        <li><strong>Draft</strong> hides a notice from everybody except managers until you untick it.</li>
        <li><strong>Fallback poster</strong> is shown only when nothing else is on the board, so the board is never empty.</li>
        <li><strong>Offer to the combined board</strong> lets a combined noticeboard show the notice.</li>
        <li><strong>On the public website</strong> appears only for people allowed to choose what is on the website.</li>
        <li><strong>Remove</strong> asks you first. It takes the notice off the board and the public website. For 30 days you can put it back from "Recently removed" on the notices page (it returns off the public website); the board also offers "Undo" straight after a removal.</li>
        <li>A notice whose last date has passed comes off the board by itself. It stays in the list, marked <em>Ended</em>.</li>
    </ul>
    <h3 class="h6">Events on a noticeboard</h3>
    <p>
        <strong>Send to noticeboard</strong>, on an event, puts the event on a board as a notice. The notice follows the event: change the event and the notice changes with it, a cancelled event shows as <em>Cancelled</em>, and the notice ends when the event ends. Its title, date, time and place can only be changed on the event. Taking the notice off the board never deletes the event. An event with no picture gets a plain card of its name, date, time and place, if your organisation allows that.
        Only people who can see an event see its notice, and an event is on the public website only if the event itself is.
    </p>
    <p>
        Who may press the button is chosen by an administrator of your organisation under
        <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('noticeboard/manage/events'), ENT_QUOTES, 'UTF-8'); ?>">Events on noticeboards</a>:
        an event manager who also manages the board (the usual choice), anyone who can change the event, or administrators only. The person who runs the whole installation can limit which of these an organisation may choose. A board can also carry events of chosen categories by itself.
    </p>
    <h3 class="h6">Categories</h3>
    <p class="mb-0">Each board has its own list of categories. Renaming one changes it on every notice that uses it. A category that a notice still uses cannot be archived.</p>
</section>

<!-- 💡 Members suggest a notice (#1257 B4; D-274, D-281, D-283) -->
<section id="suggest" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-lightbulb me-2"></i>Suggesting a notice</h2>
    <p>
        Where your organisation allows it, any member can suggest a notice for a board. You will see a
        <strong>Suggest a notice</strong> link under the board. Fill in the same details as a manager would
        (title, when, where, and a picture, a video file or a YouTube or Vimeo link) and send it. It does not
        appear on the board yet: the managers of that board look at it and either approve it, which puts it on the
        board, or send it back to you with a note saying what to change.
    </p>
    <ul>
        <li><strong>Your picture or video stays private until it is approved.</strong> Only you and that board's managers can open it while it waits. Nobody else, and nobody on the public website, can reach it.</li>
        <li><strong>Hidden details are taken out of pictures.</strong> A photo carries details your phone saved inside it, such as where it was taken. The portal removes these from the pictures it can process before they are used; a few kinds, such as animated GIFs or a file it cannot read, are kept as sent. <strong>A video file is different:</strong> it is stored exactly as you sent it, so where and when it was filmed stay inside it. The managers can see those details before they decide, and once approved the video is public on the board with whatever it holds. If that matters to you, send a YouTube or Vimeo link instead.</li>
        <li>You can withdraw a suggestion that is still waiting.</li>
    </ul>
</section>

<!-- 🔔 Opt-in alerts (#1257 B4; D-275) -->
<section id="alerts" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-bell me-2"></i>Alerts for new notices</h2>
    <p>
        Nothing is sent to you unless you ask. Under a board you can tick a pop-up message for each new notice
        and a weekly e-mail round-up, board by board, and save. Depending on the option your administrators have chosen, pop-ups may be held back overnight (from 9 in the evening
        to 8 in the morning on your organisation's clock) and arrive the next morning. Administrators choose when the round-up
        goes, from three options, under Manage noticeboards, Suggestions and alerts. Untick a box and save to stop.
    </p>
</section>

<!-- 📊 Looked-at totals (#1257 B3; D-279) -->
<section id="counts" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-chart-simple me-2"></i>Looked-at totals</h2>
    <p>
        The portal keeps a daily total of how often each notice is looked at: opened on the board, its public page,
        a QR code scanned, its event link, and its calendar file or PDF. <strong>Nobody is recorded</strong> &mdash;
        no name, address or device, only a number for the day. The same person looking again within a minute is not
        counted twice. Managers see rough figures on the manage page; members see none. Daily totals older than
        13 months are deleted.
    </p>
</section>

<!-- 🎥 A video's hidden details, for managers (#1257 B6, B7; D-283, D-284) -->
<section id="manager-video" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-film me-2"></i>A suggested video's hidden details (managers)</h2>
    <p>
        When you decide on a suggested notice that carries an uploaded video, a box called <strong>Hidden details in this video</strong>
        shows what the file itself holds: where it was filmed (as latitude and longitude), when, the make and model of the
        phone, and how long it is. Only common MP4 and MOV files can be read; for others the box says nothing was read,
        which is not the same as nothing being there.
    </p>
    <ul>
        <li>If a filming place is found, a warning says that <strong>approving makes it public</strong>, and Approve will not work until you tick <strong>I understand the filming location will be public</strong>.</li>
        <li>Beside the figures there may be a <strong>View this place on a map</strong> link. Nothing is loaded from the map company (OpenStreetMap) when the page is drawn: your browser contacts it only if you click, and then only the latitude and longitude are sent. The link is left out where maps are not allowed for you (the installation, your organisation or your own choice).</li>
        <li>Nothing about the video's hidden details is stored by the portal; it reads the file again when you press Approve.</li>
    </ul>
</section>

<!-- 🌐 Welsh -->
<section id="welsh" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-language me-2"></i>Welsh</h2>
    <p class="mb-0">
        The board's own words (buttons, labels, messages) follow your language, and there is a first Welsh translation.
        It has not yet been read by a Welsh speaker. Words a manager typed into a notice, dates, and some error messages from the portal itself stay as they were written.
    </p>
</section>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
