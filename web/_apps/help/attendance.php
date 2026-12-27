<?php
// Path: apps/help/attendance.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Attendance Guide
 * -----------------------------------------------------------------------------
 * Setting up service types and classes, recording by class, finding records, the
 * API fields (B-6, D-295), and what the attendance reports page, its charts, the spreadsheet of totals, the
 * PDF report and the report formats page do, in plain words (D-296, D-297,
 * package R-6). Every sentence here was checked against the page it describes;
 * no test can judge whether help is TRUE (see tools/help-pages-selftest.php),
 * so when the report page changes, read this page again.
 * -----------------------------------------------------------------------------
 * @package    Portal\Help
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$pageTitle   = 'Help - Attendance';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'Attendance' => ''];

$helpLink = static fn (string $path): string => htmlspecialchars(\Portal\Core\Site::url($path), ENT_QUOTES, 'UTF-8');

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<!-- Attendance reports Guide -->
<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-chart-bar me-2"></i>Attendance Guide</h1>
        <p class="text-secondary mb-0">Service types and classes, recording attendance, finding records, charts, the spreadsheet of totals and the PDF report.</p>
    </div>
    <a href="<?php echo $helpLink('help'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="alert alert-info d-flex gap-2 mb-4" role="alert">
    <i class="fa-solid fa-user-shield mt-1"></i>
    <div>
        <strong>Who is this for?</strong> Setting up service types (Manage Types) is for your organisation's
        administrators. Recording and the list are for people who can record attendance. The reports and
        totals below are for administrators and anybody whose role holds the permission &ldquo;See the
        attendance totals&rdquo;; everybody else is told &ldquo;page not found&rdquo;, the same as for an
        address that does not exist.
    </div>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <a href="#setup" class="badge text-bg-secondary text-decoration-none">Setting up types and classes</a>
            <a href="#recording" class="badge text-bg-secondary text-decoration-none">Recording attendance</a>
            <a href="#finding" class="badge text-bg-secondary text-decoration-none">Finding records</a>
            <a href="#api" class="badge text-bg-secondary text-decoration-none">For developers: the API</a>
            <a href="#choosing" class="badge text-bg-secondary text-decoration-none">Choosing dates and grouping</a>
            <a href="#charts" class="badge text-bg-secondary text-decoration-none">Charts</a>
            <a href="#types" class="badge text-bg-secondary text-decoration-none">Service types and classes</a>
            <a href="#spreadsheet" class="badge text-bg-secondary text-decoration-none">The spreadsheet</a>
            <a href="#pdf" class="badge text-bg-secondary text-decoration-none">The PDF report</a>
            <a href="#formats" class="badge text-bg-secondary text-decoration-none">Report formats</a>
            <a href="#privacy" class="badge text-bg-secondary text-decoration-none">What is and is not included</a>
        </div>
    </div>
</div>

<div class="portal-card p-4 mb-4" id="setup">
    <h2 class="h4 mb-3"><i class="fa-solid fa-gear me-2 text-primary"></i>Setting up types and classes</h2>
    <p>
        Administrators set these up on <a href="<?php echo $helpLink('attendance/manage'); ?>">Attendance, Manage Types</a>.
        A <strong>service type</strong> is a kind of gathering (Morning Service, Sabbath School). Under a type you can
        add <strong>classes</strong>, using &ldquo;Sits under&rdquo;, and a class can have classes of its own, as far
        down as you need. For example Sabbath School can hold Children, which holds Kindergarten and Primary.
    </p>
    <ul>
        <li><strong>Short code</strong> &mdash; a few letters used to keep lists short (SS for Sabbath School). Leave it
            empty and the portal works one out from the first letters of the name.</li>
        <li><strong>Age group</strong> (classes only) &mdash; Children, Youth or Adults. Reports use it to group classes.</li>
        <li><strong>Count by who</strong> (classes only) &mdash; tick it if you want a class counted as children
            (or class members), teachers or leaders, and parents or helpers, each with its own number. Off means one
            number for the whole class. The three are always added up into the class total.</li>
        <li><strong>How it is recorded</strong> (types with classes) &mdash; either <em>one session, with a count for
            each class</em> or <em>a separate session for each class</em>. This only changes what the recording form
            offers from now on; records already made open, edit and report as they were made.</li>
        <li><strong>Order</strong> &mdash; use the Up and Down buttons to change the order within the same level.</li>
    </ul>
    <p class="mb-0">
        Renaming a type changes how it is shown everywhere; old records keep their meaning. A type that already has
        attendance recorded, or a class that does, cannot be moved under a different parent, because past totals would
        change. You can switch a type off instead; it then stops being offered for new records but old ones stay.
    </p>
</div>

<div class="portal-card p-4 mb-4" id="recording">
    <h2 class="h4 mb-3"><i class="fa-solid fa-clipboard-list me-2 text-primary"></i>Recording attendance</h2>
    <p>
        On <a href="<?php echo $helpLink('attendance/record'); ?>">Attendance, Record</a> choose the service type, the
        date and time, and enter the numbers. What the page offers depends on the type you choose:
    </p>
    <ul>
        <li><strong>A type with no classes</strong> &mdash; the usual groups (Adults, Children, Visitors). You can add,
            rename and remove groups. If you keep only one group it reads &ldquo;Total&rdquo;, so it is clear the
            number covers everybody.</li>
        <li><strong>A type recorded as one session with a count for each class</strong> &mdash; for example Sabbath School.
            You get one box for each class (and three boxes for a class counted by who). The page adds them up as you type.
            One record, one date; the number of people is the sum of all the boxes.</li>
        <li><strong>A type recorded as a separate session for each class</strong> &mdash; you pick the class itself as the
            service type and record it on its own. A class counted by who offers its three boxes.</li>
    </ul>
    <p>
        <strong>An empty box means that class was not counted and saves nothing. A typed 0 is saved as 0.</strong> If you
        change the service type, what you typed in the class boxes stays there while you look at another type, and comes
        back if you return. Use &ldquo;Add Group&rdquo; for anybody else, such as visitors.
    </p>
    <p>
        <strong>Other.</strong> When the type is Other, the Notes box is required and says what the gathering was.
    </p>
    <p>
        <strong>Copy from last.</strong> The buttons at the top of a new record pre-fill the group names (not the
        numbers) from the last session of that service type. Class boxes are always drawn from your service types, so
        they need no copying.
    </p>
    <p class="mb-0">
        <strong>Counted twice?</strong> If you record a class and a session for its service (or the same service twice) on
        the same date, the page first warns that people may be counted twice and nothing is refused; if they really are
        different people, press &ldquo;Record anyway&rdquo;. Editing a record keeps every class and kind of person on it. You
        cannot change a record that holds class counts to a service type those classes do not belong to. If somebody else
        saved the same record after you opened it, your save is refused: the page shows what is saved now (service type, event, date, time, notes
        and counts), and you enter yours again, so nobody&rsquo;s numbers are replaced without anyone seeing. The same message is shown if you press Save twice
        and the first press had already gone through. A record&rsquo;s linked event stays in the event list, even when
        it is far from today, and is kept unless you choose &ldquo;no event&rdquo;; but if the event has since been deleted, the next save drops the link. Programs that send changes without the record&rsquo;s version
        (older pages, or your own scripts) are not checked for this.
    </p>
</div>

<div class="portal-card p-4 mb-4" id="finding">
    <h2 class="h4 mb-3"><i class="fa-solid fa-filter me-2 text-primary"></i>Finding records in the list</h2>
    <p class="mb-0">
        On <a href="<?php echo $helpLink('attendance'); ?>">Attendance</a>, the <strong>Service Type</strong> filter lists your
        types nested as in Manage Types, with the ones switched off marked. Choose a type and the list shows everything in it
        and below it; choose a class and it shows only that class. A record also appears under a class when it holds a count
        for that class, even if it was recorded for the whole service. In that case the Headcount column still shows the
        total of the whole record, not only that class. In the list a class shows its parent's short code, as in
        &ldquo;SS: Youth / Young Adult&rdquo;.
    </p>
</div>

<div class="portal-card p-4 mb-4" id="api">
    <h2 class="h4 mb-3"><i class="fa-solid fa-code me-2 text-primary"></i>For developers: the API</h2>
    <p>
        The attendance API's <code>counts</code> lines can name a class and a kind of person. Full details are in the
        <a href="<?php echo $helpLink('api-docs'); ?>">API description</a> (for administrators and key holders).
    </p>
    <ul>
        <li><code>classTypeID</code> &mdash; the number of a class under the session's service type, at any depth.</li>
        <li><code>who</code> &mdash; <code>members</code>, <code>leaders</code> or <code>helpers</code>, only for a class
            with the split switched on. On a session recorded for the class itself, send <code>who</code> with no
            <code>classTypeID</code>.</li>
        <li><code>replaceClassLines</code> &mdash; on update, the list you send replaces the lot. If the session holds class
            counts and your list names none, the request is refused (409) unless you send <code>replaceClassLines: true</code>.
            <strong>A list that names only some of the classes is not refused: it removes the others.</strong> Always send
            back every class line you want to keep. A count by who that the session already holds is accepted back even if the
            class has since stopped counting by who, but only while the service type stays the same.</li>
        <li>A class or kind of person that is not allowed is refused (422) with a sentence saying which line and why.</li>
        <li>The list of sessions also tells you each service type's parent.</li>
    </ul>
</div>

<div class="portal-card p-4 mb-4" id="choosing">
    <h2 class="h4 mb-3"><i class="fa-solid fa-calendar-days me-2 text-primary"></i>Choosing dates and grouping</h2>
    <p>
        Open <a href="<?php echo $helpLink('attendance/report'); ?>">Attendance, Reports</a>. At the top of the
        page you choose what the figures cover:
    </p>
    <ul>
        <li><strong>Shortcuts</strong> &mdash; This month, Last month, This year, Last year and Last 12 months.</li>
        <li><strong>Year and month</strong> &mdash; pick a year, and a month or &ldquo;Whole year&rdquo;.</li>
        <li><strong>From and To</strong> &mdash; any two dates of your own. There is a limit on how long a
            stretch can be; if you ask for more, the page says so and shows this year instead of quietly cutting it short.</li>
        <li><strong>Group by</strong> &mdash; Month, Week (Monday to Sunday) or Service type.</li>
        <li><strong>Break down by</strong> &mdash; Nothing, Service type, and, where your organisation has them,
            Class and Age group.</li>
        <li><strong>Who</strong> &mdash; Everyone, or &ldquo;Without teachers and parents&rdquo;. The second
            leaves those lines out of the figures; the record they belong to still counts as having happened.</li>
        <li><strong>Compare with</strong> &mdash; the period before, the same dates last year, or dates of your own.
            The page then shows the earlier figure and the change beside each one.</li>
    </ul>
    <p class="mb-0">
        A session is counted <strong>once</strong>. If one record holds ten classes, it is one record and one
        date; a parent type shows the total of everything below it, so adding a parent and its children
        together would count people twice.
    </p>
</div>

<div class="portal-card p-4 mb-4" id="charts">
    <h2 class="h4 mb-3"><i class="fa-solid fa-chart-column me-2 text-primary"></i>Charts</h2>
    <p>
        The chart sits under the figures. Hover over (or tap) a bar or point to see the exact number, and
        press a name in the key to hide or show that part. The chart is drawn by a copy of an open-source
        chart tool kept with the portal, so your browser asks no outside website for it.
    </p>
    <p>You can switch between Bar, Line, Area, Stacked, Pie and Doughnut. A type that does not suit the
        figures is greyed out and says why, for example:</p>
    <ul>
        <li>A <strong>line</strong> or <strong>area</strong> joins points in time, so it is offered only when
            you group by month or week (an area is not offered when comparing two periods).</li>
        <li><strong>Stacked</strong> needs a breakdown by class, age group or service type, and is not offered
            when you group by service type or compare two periods.</li>
        <li><strong>Pie</strong> and <strong>doughnut</strong> show the shares of one period, so they are not
            offered when comparing, and need figures grouped or broken down by something.</li>
        <li>With no attendance in the chosen dates there is nothing to draw, and every type is greyed out.</li>
    </ul>
</div>

<div class="portal-card p-4 mb-4" id="types">
    <h2 class="h4 mb-3"><i class="fa-solid fa-sitemap me-2 text-primary"></i>Service types and classes</h2>
    <p>
        Service types can sit inside one another (for example Youth / Young Adult inside Sabbath School). The
        &ldquo;By Service Type&rdquo; list shows that tree, each parent with the total of everything inside
        it and, where the parent has figures of its own, a separate &ldquo;not by class&rdquo; line.
    </p>
    <p>
        Every service type can have a <strong>short code</strong>, set where you manage the types. If you
        enter none, the portal works one out from the first letters of the name, so Sabbath School becomes
        SS. In the Attendance list a class under a parent shows the parent's code first, for example
        &ldquo;SS: Youth / Young Adult&rdquo;, with the full path when you hover.
    </p>
    <p class="mb-0">
        When the type of a session is <strong>Other</strong>, the Notes box is required (it says what the
        gathering was), and those Notes are what the Attendance list shows as the Event when no event is
        linked. Older &ldquo;Other&rdquo; sessions with empty Notes still show a dash until somebody edits them.
        Where a record has a single headcount with no breakdown, its group is labelled &ldquo;Total&rdquo;
        instead of &ldquo;Adults&rdquo;.
    </p>
</div>

<div class="portal-card p-4 mb-4" id="spreadsheet">
    <h2 class="h4 mb-3"><i class="fa-solid fa-file-csv me-2 text-primary"></i>The spreadsheet of totals</h2>
    <p>
        <strong>Spreadsheet (CSV)</strong> gives the service type tree for the dates and choices on the page:
        the level, the full path, the short code, the kind of row, the number of records, the number of
        different dates and the headcount (and, when comparing, the earlier headcount and the change).
    </p>
    <p class="mb-0">
        The &ldquo;kind of row&rdquo; column matters: &ldquo;total with everything under it&rdquo; rows already
        include their children, so add up only one kind of row, never both. This is not the same file as the
        older attendance download, which has one line for each record and carries the Notes typed at the time.
    </p>
</div>

<div class="portal-card p-4 mb-4" id="pdf">
    <h2 class="h4 mb-3"><i class="fa-solid fa-file-pdf me-2 text-primary"></i>The PDF report</h2>
    <p>
        The <strong>PDF report</strong> button makes a document with the charts drawn as pictures and the
        table of figures beneath, ready to print or send. The charts in a PDF are drawn by the server, so
        they are not interactive.
    </p>
    <p>
        On the report page, pick a format beside <strong>Download PDF</strong>. Tick
        <em>Use the dates chosen above</em> (it is ticked to begin with) and the PDF covers the dates you have on the page,
        whichever format you pick (the grouping, split and comparison are the format's own, except for
        <em>As on screen</em>, which also follows the page's). Untick it and a format with usual dates, such as
        <em>Monthly summary</em> (last month) or <em>Year at a glance</em> (this year), uses those instead. The
        formats an administrator has switched off are not in the list, and <em>As on screen</em> appears only once
        an administrator switches it on. Administrators can try each format on the Report formats page with
        <em>Try it</em>, which uses that format's own dates. If the PDF tool is not working on
        your server, the button shows the same report as an ordinary page instead, with a note saying so; use
        your browser's Print button and choose &ldquo;Save as PDF&rdquo;. If only the charts cannot be drawn,
        the report is made without them.
    </p>
    <p class="mb-0 small text-secondary">
        Page numbers show as &ldquo;Page N&rdquo; without a total, because the PDF tool cannot count pages.
        A headcount list is limited in length, and the report says so if yours is too long.
    </p>
</div>

<div class="portal-card p-4 mb-4" id="formats">
    <h2 class="h4 mb-3"><i class="fa-solid fa-sliders me-2 text-primary"></i>Report formats and designing your own</h2>
    <p>
        A <strong>format</strong> is the design of a PDF report: its title, an optional short introduction, paper
        (A4 or Letter), direction (portrait or landscape), the dates it usually covers, and a list of
        sections. Administrators manage them under <strong>Report formats</strong> on the report page
        (<a href="<?php echo $helpLink('attendance/report/formats'); ?>">Attendance, Report formats</a>).
    </p>
    <ul>
        <li><strong>Ready-made formats</strong> &mdash; Monthly summary, Year at a glance, Several years, By
            service type, By class and age group (only where you have classes), Two periods side by side and
            Headcount list. Each can be switched off for your organisation, and each can be copied.</li>
        <li><strong>As on screen</strong> &mdash; makes a PDF of what the page shows: its dates, grouping, split and comparison, the
            chart type you chose, and without the parts you switched off in the chart (the table keeps every figure). It is off until an administrator switches it on.</li>
        <li><strong>Your own formats</strong> &mdash; copy one or start your own, then add, move and remove
            sections (cards, charts over time or by type, the tree, classes, age groups, a comparison, headcount
            groups, or a list of every record). Nothing is saved until you press Save. If somebody else saved
            while you were editing, your save is refused and your typing is kept, so you can decide.</li>
        <li><strong>Earlier versions</strong> &mdash; each save keeps the one before, and an earlier version can
            be put back. There is a limit on how many formats and versions are kept.</li>
    </ul>
</div>

<div class="portal-card p-4 mb-4" id="privacy">
    <h2 class="h4 mb-3"><i class="fa-solid fa-lock me-2 text-primary"></i>What is and is not included</h2>
    <ul class="mb-0">
        <li>The report page, the spreadsheet of totals and the PDF report are all shown only to people allowed
            to see the totals (see above). Report formats are for administrators only.</li>
        <li>These figures are totals and name nobody. <strong>The Notes typed when a session was recorded are
            never included</strong>, in the charts, the spreadsheet of totals or the PDF. Event names are not
            included either.</li>
        <li>People checked in anonymously are never part of the figures; their own section on the report
            page follows the dates you chose.</li>
        <li>Who holds the permission &ldquo;See the attendance totals&rdquo; is set on
            <a href="<?php echo $helpLink('admin/roles'); ?>">Admin, Roles</a>; see also the Calendar guide.</li>
    </ul>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
