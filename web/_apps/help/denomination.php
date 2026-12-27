<?php
// Path: apps/help/denomination.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- Choosing your denomination
 * -----------------------------------------------------------------------------
 * What Admin, Settings, Denomination does, what each choice can set up, and the
 * three places that listen to the choice (D-294, D-295, packages A-1 to A-3).
 * Written from the pages themselves; no test can judge whether help is TRUE
 * (see tools/help-pages-selftest.php), so when those pages change, read this
 * page again.
 * -----------------------------------------------------------------------------
 * @package    Portal\Help
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$pageTitle   = 'Help - Choosing your denomination';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => \Portal\Core\Site::url(''), 'Help' => \Portal\Core\Site::url('help'), 'Denomination' => ''];

$helpLink = static fn (string $path): string => htmlspecialchars(\Portal\Core\Site::url($path), ENT_QUOTES, 'UTF-8');

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-church me-2"></i>Choosing your denomination</h1>
        <p class="text-secondary mb-0">Telling the portal what kind of church you are, so it can offer to set a few things up.</p>
    </div>
    <a href="<?php echo $helpLink('help'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="alert alert-info d-flex gap-2 mb-4" role="alert">
    <i class="fa-solid fa-user-shield mt-1"></i>
    <div>
        <strong>Who is this for?</strong> Your organisation's administrators. The choice belongs to your organisation
        alone: another organisation on the same portal keeps its own choice, or none.
    </div>
</div>

<div class="portal-card p-4 mb-4">
    <h2 class="h4 mb-3"><i class="fa-solid fa-list-check me-2 text-primary"></i>Making the choice</h2>
    <p>
        Open <a href="<?php echo $helpLink('admin/settings/denomination'); ?>">Admin, Settings, Denomination</a>. It is
        shown only when your portal is set up for a church. You can pick <em>Not specified</em>, <em>Seventh-day
        Adventist</em>, <em>Roman Catholic</em> or <em>Another church</em>.
    </p>
    <ul>
        <li><strong>Choosing changes nothing by itself.</strong> It only remembers the answer. Under
            &ldquo;What we can set up for you&rdquo; every item has its own tick box, and none is ticked.</li>
        <li><strong>You see it before it happens.</strong> The first press lists what is <em>already there</em> and what
            <em>will be added</em>. Nothing is added until you press the second button.</li>
        <li><strong>It only ever adds what is missing.</strong> Anything you already have, including something you
            switched off or renamed, is left exactly as it is. Pressing again adds nothing new.</li>
        <li><strong>Changing or clearing the choice later removes nothing</strong> that an offer added.</li>
        <li>The Sabbath quiet hours (no messages from Friday to Saturday sunset) are one switch for the whole portal, so
            choosing Adventist never switches them on. They are set at
            <a href="<?php echo $helpLink('admin/settings/sabbath'); ?>">Admin, Settings, Sabbath</a>.</li>
    </ul>
</div>

<div class="portal-card p-4 mb-4">
    <h2 class="h4 mb-3"><i class="fa-solid fa-plug me-2 text-primary"></i>Where your choice is used</h2>
    <ul>
        <li><strong>Day of worship.</strong> If you take the day-of-worship offer, the
            <a href="<?php echo $helpLink('service-plans/new'); ?>">New service plan</a> form starts on the next
            occurrence of that day and says &ldquo;Standard service&rdquo;. If your organisation has not set a day, that form
            is exactly as it has always been, starting on the next Saturday with &ldquo;Standard Sabbath service&rdquo;.
            Plans you have already saved are never changed.</li>
        <li><strong>Attendance classes.</strong> For an Adventist church,
            <a href="<?php echo $helpLink('attendance/manage'); ?>">Attendance, Manage Types</a> shows a box listing the
            Sabbath School classes that are missing, with a button to add them. It disappears when none is missing.
            See the <a href="<?php echo $helpLink('help/attendance'); ?>">Attendance guide</a>.</li>
        <li><strong>Small groups.</strong> On the New Group form, a link such as &ldquo;Start from the Sabbath School class
            template&rdquo; (Adventist) or &ldquo;Start from the sacramental preparation group template&rdquo; (Roman Catholic)
            fills in the type and description boxes. Nothing is saved until you save the group, and the link does not
            appear when you edit a group that already exists.</li>
    </ul>
</div>

<div class="portal-card p-4 mb-4">
    <h2 class="h4 mb-3"><i class="fa-solid fa-circle-info me-2 text-primary"></i>What this does not do</h2>
    <ul>
        <li>Choosing a denomination does not connect to any outside service or calendar by itself. A Roman Catholic church
            can separately switch on a <a href="<?php echo $helpLink('help/calendar-imports'); ?>">Catholic calendar of feast days</a>,
            and an Adventist church the <a href="<?php echo $helpLink('help/church-list'); ?>">church organisation list</a>.
            Both stay off until an administrator chooses them.</li>
        <li>It does not rename, move, switch on or delete anything you already have.</li>
        <li>Only the four answers above are offered for now. Other churches can choose &ldquo;Another church&rdquo;.</li>
    </ul>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
