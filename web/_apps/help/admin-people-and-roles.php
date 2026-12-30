<?php
// Path: apps/help/admin-people-and-roles.php
/**
 * -----------------------------------------------------------------------------
 * Help Centre -- People, Roles and Access
 * -----------------------------------------------------------------------------
 * Administrator guide: accounts, invitations, roles and "Who can open what", merging duplicate accounts, and leavers.
 * Written for administrators, in ordinary words. A section is drawn only while
 * the app it describes is switched on for this portal. Every sentence describes
 * what the pages do; if a page changes, change the matching sentence here in the
 * same commit. Shown to administrators only (see the gate below).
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

$pageTitle   = 'Help - People, Roles and Access';
$pageSection = 'help';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Help' => Site::url('help'), 'People, Roles and Access' => ''];

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';

// 🪞 These guides describe administrator screens, so a member who opens the address
//    is pointed at the everyday guides instead. (The screens themselves refuse
//    non-administrators too: this is courtesy, not the lock.)
if (App::isAdmin() === false): ?>
    <div class="alert alert-info">
        This guide is for portal administrators. The <a href="<?php echo htmlspecialchars(Site::url('help/getting-started'), ENT_QUOTES, 'UTF-8'); ?>">Getting Started guide</a> is the right page for you.
    </div>
<?php
    require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
    return;
endif;

// 🔌 Is this app switched on for this portal? A section about an app that is off is left out.
$on = static fn (string $slug): bool => \Portal\Core\AppRegistry::isEnabled($slug) === true;
$show = [
    'invites' => $on('invites'),
    'offboarding' => $on('offboarding'),
];
?>

<div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center mb-4">
    <div>
        <h1 class="mb-1"><i class="fa-solid fa-users-gear me-2"></i>People, Roles and Access</h1>
        <p class="text-secondary mb-0">Adding people, choosing what each person can do, and what happens when someone leaves.</p>
    </div>
    <a href="<?php echo htmlspecialchars(Site::url('help'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm mt-2 mt-md-0">
        <i class="fa-solid fa-arrow-left me-1"></i>Back to Help Centre
    </a>
</div>

<div class="card mb-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="card-title mb-2"><i class="fa-solid fa-list me-1"></i>On this page</h6>
        <div class="d-flex flex-wrap gap-2">
            <a href="#accounts" class="badge text-bg-secondary text-decoration-none">People and their accounts</a>
            <?php if ($show['invites'] === true): ?><a href="#invitations" class="badge text-bg-secondary text-decoration-none">Invitations</a><?php endif; ?>
            <a href="#roles" class="badge text-bg-secondary text-decoration-none">Roles, and who can open what</a>
            <a href="#groups" class="badge text-bg-secondary text-decoration-none">Groups and departments</a>
            <?php if ($show['offboarding'] === true): ?><a href="#leavers" class="badge text-bg-secondary text-decoration-none">When someone leaves, and bringing them back</a><?php endif; ?>
            <a href="#merge" class="badge text-bg-secondary text-decoration-none">Two accounts for one person</a>
            <a href="#unplaced" class="badge text-bg-secondary text-decoration-none">Accounts that belong to no organisation</a>
        </div>
    </div>
</div>

<section id="accounts" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-user-plus me-2 text-primary"></i>People and their accounts</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator. A few things (making someone a global administrator, changing a global administrator's account, placing homeless accounts) are for a global administrator only, and are said so below.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>The Users page is the list of everybody who has an account here. You add people, change their details, switch an account off, and choose which roles they hold.</p>
    <p>One thing to know about being kept signed in: an administrator whose own browser was kept signed in (the "Stay signed in" tick) can still change another person's e-mail address or password on this page without signing in again first. The sign-in-again check is for the changes a member makes to their own account. If that matters to you, leave the tick off for administrators, or ask them to sign out and in before working here.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/users'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Users</a>. You can search by name or e-mail address and filter by Active or Inactive.</li>
        <li><strong>Administrator</strong> and <strong>global administrator</strong> are different. An administrator made with the "Admin" tick on this page is an administrator in every organisation they can open. A global administrator (the "Root Admin" tick) looks after the whole installation, every organisation on it. An administrator of one organisation only is set up on Admin, Organisations. Only a global administrator can tick "Admin" or "Root Admin".</li>
    </ul>
    <h3 class="h5 mt-4">How to add someone without sending an e-mail</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open Admin, Users and press "Add without e-mail"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type their full name and e-mail address (a phone number is optional)</strong><p class="mb-0 small text-secondary">Their e-mail address must not already be used by another account.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Decide whether they get a password sign-in</strong><p class="mb-0 small text-secondary">Type a "Username (for local login)" and a password to give them one. Leave the username empty if they will sign in with Microsoft or Google instead; in that case do not type a password either, the page refuses a password with no username.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Tick "Active", and "Admin" only if they should be an administrator, then press "Create User"</strong><p class="mb-0 small text-secondary">The password box shows how strong the password is and what the password rules are.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to change a person's details or switch them off</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Find them in the list and press "Edit"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Change the name, e-mail address or phone number. To set a new password, type one in "New Password"</strong><p class="mb-0 small text-secondary">Leave it empty to keep their present password.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Untick "Active" to switch the account off, or tick it to switch it back on</strong><p class="mb-0 small text-secondary">An inactive person cannot sign in. Nothing of theirs is deleted.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press "Save Changes"</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to choose a person's roles</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Find them in the list and press "Roles"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Tick the roles they should hold and press "Save Roles"</strong><p class="mb-0 small text-secondary">A role you cannot hand out is shown with the reason, for example "Only a global administrator can give or take away this role".</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to add many people from a spreadsheet</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open Admin, Users and press the import button, or open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/users/import'), ENT_QUOTES, 'UTF-8'); ?>">Import Users</a></strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Choose a CSV file (up to 2 MB) with the columns <code>fullName</code>, <code>emailAddress</code> and, if you like, <code>isAdmin</code> (1 or 0)</strong><p class="mb-0 small text-secondary">A CSV file is a spreadsheet saved as plain text. In Excel use "Save as", "CSV".</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press "Preview / Validate" and read the list</strong><p class="mb-0 small text-secondary">Rows that cannot be used say why. Nothing has been created yet.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press "Import User(s)" when the preview looks right</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to get a copy of the list</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Press the green Export CSV button on Admin, Users</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Active</strong></div><div class="col-12 col-md-8">Whether the person can sign in at all.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Admin</strong></div><div class="col-12 col-md-8">An administrator in every organisation they can open. Only a global administrator can tick this.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Root Admin</strong></div><div class="col-12 col-md-8">A global administrator: the whole installation. Only another global administrator can tick this.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>An account marked "Changed by a global administrator" can only be changed by a global administrator. This stops an organisation's administrator editing the account of whoever runs the whole installation.</li>
        <li>An account marked "Erased on request, cannot be changed" or "Merged into another account, cannot be changed" stays as it is for good.</li>
        <li>Passwords are never shown to anybody. If a person forgets theirs, they can use "Forgot password" on the sign-in page; if your portal cannot send e-mail yet, set a new password for them here.</li>
        <li>A switched-off account stays in the list, so you can tick Active again if you made a mistake.</li>
        <li>Somebody switched back on, in any way, returns without administrator powers over the whole portal (the "Admin" and "Root Admin" ticks), even if you tick them in the same save. Somebody with full control gives them back with a second, separate save.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>I cannot see a person who should be here</strong> - An organisation's administrator sees only people who belong to that organisation. A global administrator sees an extra list of accounts that belong to no organisation (see below).</li>
        <li><strong>The page says my password does not meet the rules</strong> - The rules (length, capital letters, numbers, symbols) are on the Settings page "People and signing in". See <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-settings'), ENT_QUOTES, 'UTF-8'); ?>">Settings</a>.</li>
    </ul>
</section>

<?php if ($show['invites'] === true): ?>
<section id="invitations" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-envelope-open-text me-2 text-primary"></i>Invitations</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator, while the Invitations app is switched on.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Instead of creating accounts yourself, you send people a single-use link. They follow it, set themselves up, and arrive with the role you chose.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>The portal must know its own web address, or an invitation e-mail could not carry a working link. If it does not, the page says so and nothing is sent until a global administrator sets the address at <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/settings/organisation'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Settings, Organisation</a>.</li>
    </ul>
    <h3 class="h5 mt-4">How to invite people</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('invites'), ENT_QUOTES, 'UTF-8'); ?>">Invitations</a> and press "New invitation"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type one e-mail address on each line</strong><p class="mb-0 small text-secondary">One invitation is made for each address. If somebody already has a live invitation, theirs is skipped.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Choose the role they get on accepting</strong><p class="mb-0 small text-secondary">Only roles you are allowed to hand out are listed. The two roles "volunteer" and "staff" are offered only if you may give them.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Choose how many days the invitation lasts, and write a welcome message if you like</strong><p class="mb-0 small text-secondary">The usual number of days is set on Settings, "People and signing in", Invitations.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">5</span>
            <div><strong>Press "Send invitations"</strong><p class="mb-0 small text-secondary">If an e-mail cannot be sent, the page shows you each link once. Copy them then: they are not shown again.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to send one again, or cancel it</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open Invitations and find the person</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press "Send again" to e-mail a fresh copy, or "Revoke" to stop the link working</strong></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>An invitation link works once, for the person it names.</li>
        <li>The invitation list shows whether each one has been accepted, and when it runs out.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>The invitation says "Invitations cannot be sent yet"</strong> - The portal does not know its web address. A global administrator fixes it at Admin, Settings, Organisation.</li>
        <li><strong>The person says the link no longer works</strong> - It has expired, been used or been revoked. Send a new one.</li>
    </ul>
</section>
<?php endif; ?>

<section id="roles" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-id-badge me-2 text-primary"></i>Roles, and who can open what</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator for the list of roles. Choosing which roles open which parts of the portal is for administrators; what an installation reserves is for a global administrator.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>A role is a name for a job someone does, such as Treasurer or Care Team. Roles decide who can open certain parts of the portal. People hold roles; the parts of the portal are opened by roles.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/roles'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Roles</a>. A new organisation starts with standard roles already there (Treasurer, Expense Approver, Care Team, Kids Team, Prayer Team, Asset Manager, Venue Manager, Announcement Approver, Small Groups Coordinator, Stream Moderator, Staff, Volunteer, Visitor Coordinator, Event Coordinator, API User and others). Each says in its description what it opens.</li>
    </ul>
    <h3 class="h5 mt-4">How to add your own role</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Press "Add Role"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type a short key, a label and, if you like, a description</strong><p class="mb-0 small text-secondary">The key is 2 to 50 letters, digits and underscores, starting with a letter, and never changes once made. The label is what people see and can be changed.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Press "Add Role". Then give it to people from Admin, Users, "Roles"</strong></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to rename or remove a role</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Press "Edit" beside it to change its label or description</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press "Delete" to remove one you made</strong><p class="mb-0 small text-secondary">A standard role cannot be deleted, only renamed. A role is also refused if it is the only one that opens something under "Who can open what": point that at another role first.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to choose which roles open which doors</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Scroll to "Who can open what" on the Roles page</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Find the door you want, such as "Open the pastoral care register" or "Pay approved expense claims"</strong><p class="mb-0 small text-secondary">Next to each one you see the role it came with, and whom it opens for now.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Tick the roles that should open it</strong><p class="mb-0 small text-secondary">Holding any one of the ticked roles is enough.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press "Save who opens this"</strong><p class="mb-0 small text-secondary">To undo your choice press "Back to the role it came with".</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Key</strong></div><div class="col-12 col-md-8">The short, fixed name the portal uses internally. It cannot be changed afterwards.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Label and description</strong></div><div class="col-12 col-md-8">What people read. Change them whenever you like.</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Who can open what</strong></div><div class="col-12 col-md-8">The list of doors and the roles that open each. A door you never touch keeps the role it came with, so people lose nothing by you not opening this page.</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>Leaving every box on a door unticked means only administrators can use it. The page then asks you to tick one more box to say you mean it, and explains what will happen.</li>
        <li>A global administrator can open every door, with one deliberate exception: deciding what an erasure keeps (the free text) opens only for the roles ticked, because whoever runs the installation may not be the person who should read members' own words.</li>
        <li>A global administrator also sees a card "Reserved by this installation": a door ticked there cannot be changed by any organisation. Nothing is ticked to begin with.</li>
        <li>Leadership posts such as elder or deacon are not roles. They live under Leadership.</li>
        <li>Where a person gets a role from a Microsoft group (see <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-sign-in'), ENT_QUOTES, 'UTF-8'); ?>">Sign-in</a>), a role you gave by hand is never changed by the group.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>"This part of the database has not been upgraded yet"</strong> - A global administrator needs to run the upgrade at <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/upgrade'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Upgrade</a> first. Until then every door keeps the role it came with.</li>
        <li><strong>Nobody can open a door any more</strong> - The page warns you when no one holds the roles you ticked. Give one of those roles to somebody on Admin, Users, or tick another role.</li>
    </ul>
</section>

<section id="groups" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-people-group me-2 text-primary"></i>Groups and departments</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>User groups and departments gather people together, for example for who may see an album or who approves a department's expense claims. They are different from roles: a role says what you can open, a group or department says who you are with.</p>
    <h3 class="h5 mt-4">Where to manage them</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/groups'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Groups</a> for groups and <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/departments'), ENT_QUOTES, 'UTF-8'); ?>">Admin, Departments</a> for departments</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Create one, then open it and add or remove members</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Read the <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin#groups-departments'), ENT_QUOTES, 'UTF-8'); ?>">Groups and Departments section of the Admin Guide</a> for the full walk-through</strong><p class="mb-0 small text-secondary">It also says how a department's lead and approvers are chosen.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>An account that belongs to no organisation cannot be seen by an organisation's administrator until a global administrator places it (see below).</li>
    </ul>
</section>

<?php if ($show['offboarding'] === true): ?>
<section id="leavers" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-door-open me-2 text-primary"></i>When someone leaves, and bringing them back</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Any administrator, while the Offboarding app is switched on. It ships switched off.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Offboarding is the one tidy way to remove a person's access: it switches the account off and ends everything that let them in, in one step, and records why.</p>
    <h3 class="h6 text-uppercase text-secondary">Before you start</h3>
    <ul class="mb-3">
        <li>Switching an account off with the Active tick is not the same. That only stops them signing in. Offboarding also removes passwords, passkeys, roles, group places and notifications.</li>
        <li>You cannot offboard your own account, and the portal refuses if it would leave the organisation with no administrator.</li>
    </ul>
    <h3 class="h5 mt-4">How to offboard someone</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open Admin, Users and press "Offboard" on their line</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Read the list of what will happen</strong><p class="mb-0 small text-secondary">It switches the account off, deletes every passkey, removes their password, ends their place in every organisation, their leadership posts and small-group places, takes their home off any small group that meets there, removes roles, user groups and departments, removes their Microsoft and Google links, forgets trusted devices and stops notifications to their devices.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Type the reason</strong><p class="mb-0 small text-secondary">It is kept in the record and the activity log.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Choose "Keep their records" or "Erase their personal details"</strong><p class="mb-0 small text-secondary">Choosing to erase files a formal erasure request. Nothing is erased at that moment. Depending on the installation it is carried out automatically once the undo window has passed, or it waits on Admin, Erasure requests for somebody to carry it out.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">5</span>
            <div><strong>Choose the effective date and press "Offboard user"</strong><p class="mb-0 small text-secondary">If a step fails the page says so, and the others have still been done.</p></div>
        </div>
    </div>
    <h3 class="h5 mt-4">How to bring them back (rehire)</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('offboarding'), ENT_QUOTES, 'UTF-8'); ?>">Offboarding</a>, which lists recent offboardings</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Press "Rehire" on their line</strong><p class="mb-0 small text-secondary">This works only until that many days, counted as 24-hour periods, have passed since the offboarding, and only if their details have not been erased. If the number of days is 0, Rehire is not offered. Rehiring switches the account back on, and restores their organisation memberships. It also cancels any erasure request still waiting, even one the person made themselves. If they still want it, they must ask again.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Settings and choices</h3>
    <div class="portal-data-list mb-3">
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>Undo window</strong></div><div class="col-12 col-md-8">How many days someone can still be brought back. Set on Settings, "Apps", Leavers: "For how many days can we undo marking someone as having left?"</div></div>
        <div class="portal-data-row"><div class="col-12 col-md-4"><strong>When erasure happens</strong></div><div class="col-12 col-md-8">Whether an erasure asked for at offboarding waits for an administrator or happens by itself after the window. An installation choice that a global administrator sets in Settings, Advanced (<code>offboarding.erasureMode</code>).</div></div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>A rehire does not bring back their password, passkeys, Microsoft or Google links, roles, user groups or departments: offboarding removed those for good. After a rehire, choose their roles again on Admin, Users, and let them use "Forgot password" or set a password for them.</li>
        <li>Somebody who comes back returns as an ordinary member. Administrator powers, for one organisation or the whole portal, have to be given back by hand: for an organisation on Admin, Organisations, under that organisation's users; for the whole portal by a global administrator on Admin, Users. Switching an account off and on with the Active tick, without offboarding, keeps organisation powers (their membership never ended) but still removes whole-portal ones.</li>
        <li>Records of agreeing to the privacy notice and cookie choices are deleted once the organisation's keeping period has passed after offboarding.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>The Offboard button is not there</strong> - The Offboarding app is switched off (ask a global administrator, see <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-apps'), ENT_QUOTES, 'UTF-8'); ?>">Apps</a>) or the account may not be offboarded here, for example an erased or merged one.</li>
        <li><strong>"Window passed" beside a name</strong> - The undo window is over. Invite them again instead.</li>
    </ul>
</section>
<?php endif; ?>

<section id="merge" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-code-merge me-2 text-primary"></i>Two accounts for one person</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>An administrator who has been given "Merge two accounts" (a global administrator always has it).</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Signing in with Microsoft or Google can make a second, empty account for somebody who already had one. Merging joins them into the one that stays.</p>
    <h3 class="h5 mt-4">How to ask for a merge</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/users/merge'), ENT_QUOTES, 'UTF-8'); ?>">Merge two accounts</a> (a button on Admin, Users)</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>Type the number of the account that stays and the number of the duplicate, then press "Show what would happen"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Read the counts of each kind of record and what the merge does with each</strong><p class="mb-0 small text-secondary">It moves only current things such as roles, groups and memberships. Records of who did or was told something stay where they are.</p></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">4</span>
            <div><strong>Press "Ask the person to agree"</strong><p class="mb-0 small text-secondary">You cannot complete a merge yourself.</p></div>
        </div>
    </div>
    <h3 class="h6 text-uppercase text-secondary mt-4">Good to know</h3>
    <ul class="mb-3">
        <li>The person is e-mailed at both accounts' addresses. The merge happens only when they sign in to both accounts, one after the other in the same browser, and confirm, and not sooner than 7 days after the notice.</li>
        <li>Once it has happened it cannot be undone. Until then you can cancel the request from the "Requests waiting for the person" list.</li>
    </ul>
    <h3 class="h6 text-uppercase text-secondary mt-4">If something goes wrong</h3>
    <ul class="mb-3">
        <li><strong>The person never completes it</strong> - Check that both addresses are right and that they are able to sign in to both accounts. Cancel and start again if not.</li>
    </ul>
</section>

<section id="unplaced" class="mb-5">
    <h2 class="h4 mb-3"><i class="fa-solid fa-compass me-2 text-primary"></i>Accounts that belong to no organisation</h2>
    <p class="small mb-3"><span class="badge text-bg-warning me-2">Who can do this</span>Global administrators only.</p>
    <h3 class="h6 text-uppercase text-secondary">What this is for</h3>
    <p>Very old accounts, or ones left by "Remove from organisation", may belong to no organisation. They are invisible to every organisation's administrator and cannot do some things (a calendar subscription gives "Invalid token", they cannot check in at an event door).</p>
    <h3 class="h5 mt-4">How to put them right</h3>
    <div class="list-group list-group-flush mb-3">
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">1</span>
            <div><strong>Open <a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('admin/users/unplaced'), ENT_QUOTES, 'UTF-8'); ?>">Accounts that belong to no organisation</a> (it appears on Admin, Users only for a global administrator when there are some)</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">2</span>
            <div><strong>For each account choose the right organisation and press "Add to organisation"</strong></div>
        </div>
        <div class="list-group-item d-flex gap-3 align-items-start">
            <span class="badge text-bg-primary rounded-pill mt-1">3</span>
            <div><strong>Do the same for roles and groups that are waiting to be placed, if the page lists any</strong><p class="mb-0 small text-secondary">Accounts formally offboarded are not listed: they belong nowhere on purpose.</p></div>
        </div>
    </div>
</section>

<div class="card mt-4 border-0 bg-body-tertiary">
    <div class="card-body">
        <h6 class="mb-1">Related guides</h6>
        <ul class="mb-2 small"><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-settings'), ENT_QUOTES, 'UTF-8'); ?>">Settings: how the Settings pages work</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-sign-in'), ENT_QUOTES, 'UTF-8'); ?>">Sign-in: Microsoft 365, Google and giving roles from groups</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin-privacy'), ENT_QUOTES, 'UTF-8'); ?>">Privacy: erasure requests and how long things are kept</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin#roles'), ENT_QUOTES, 'UTF-8'); ?>">Admin Guide: user roles in more detail</a></li><li><a href="<?php echo htmlspecialchars(\Portal\Core\Site::url('help/admin#groups-departments'), ENT_QUOTES, 'UTF-8'); ?>">Admin Guide: groups and departments</a></li></ul>
        <p class="mb-0 small text-secondary">Still stuck? See <a href="<?php echo htmlspecialchars(Site::url('help/support'), ENT_QUOTES, 'UTF-8'); ?>">Getting Support</a> and the <a href="<?php echo htmlspecialchars(Site::url('help/faq'), ENT_QUOTES, 'UTF-8'); ?>">FAQ</a>.</p>
    </div>
</div>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
