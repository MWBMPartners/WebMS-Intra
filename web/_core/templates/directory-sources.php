<?php
// Path: web/_core/templates/directory-sources.php
/**
 * -----------------------------------------------------------------------------
 * "Where the portal reads it from" 🔎
 * -----------------------------------------------------------------------------
 * The ONE place that says, field by field, what the portal takes from
 * Microsoft 365 / Entra ID (and the on-site Active Directory behind it) and
 * from Google Workspace, so an administrator whose roles or accounts come out
 * wrong knows exactly which record to correct at the source. Included by the
 * Sign-in groups page, both sign-in guides and the in-app help guide.
 *
 * Set `$dsWhich` before including: 'microsoft', 'google' or 'both' (the default).
 *
 * Every line states what the code reads today (`Auth.php`, `SsoGroupRoles`,
 * `DirectorySync`, `GoogleDirectory`). If one of those changes what it reads,
 * change the matching line here in the same commit. What is NOT read is listed
 * too, because "why did my job title not give a role?" is the usual question.
 *
 * @package   Portal\Core\Templates
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$dsWhich = $dsWhich ?? 'both';
$dsRow = static function (string $what, string $where): void {
    echo '<div class="list-group-item"><strong>' . htmlspecialchars($what, ENT_QUOTES, 'UTF-8') . '</strong>'
        . '<div class="small text-secondary">' . $where . '</div></div>';
};
?>
<div class="card mb-4" id="where-it-comes-from">
    <div class="card-header"><strong>Where the portal reads it from, so you can correct it at the source</strong></div>
    <div class="card-body">
        <p class="small mb-3">If a person gets the wrong roles, or the wrong account is found, change the record in your directory (the left-hand words are what the portal uses; the line under it says where to find it). The portal only reads these: it never changes anything in your directory.</p>

<?php if ($dsWhich === 'microsoft' || $dsWhich === 'both'): ?>
        <h3 class="h6 text-uppercase text-secondary">Microsoft 365 / Entra ID (and on-site Active Directory)</h3>
        <div class="list-group mb-3">
<?php
$dsRow('Roles: the person\'s group membership', 'Microsoft puts the <em>Object ID</em> of each group the person is in into the sign-in (the "groups" claim). In Entra admin centre: <em>Groups</em>, open the group, <em>Members</em> to add or remove the person; the <em>Object ID</em> on the group\'s Overview page is what you paste into a rule here. Nothing else decides a role: not job title, department, office, Entra roles or app roles.');
$dsRow('Which groups are sent', 'Set on the app registration: <em>Token configuration</em>, <em>Add groups claim</em>, type <em>Group ID</em>. With "Groups assigned to the application", only groups added under <em>Enterprise applications</em>, <em>Users and groups</em> are sent. A person in too many groups (about 200) gets no list at all, and then the portal changes nothing for them.');
$dsRow('On-site Active Directory groups', 'Reach the portal only after <em>Entra Connect</em> has copied the group up to Entra. Fix the group in Active Directory (Active Directory Users and Computers, the group\'s <em>Members</em> tab), wait for the next sync, then the person signs in again. The portal never talks to Active Directory itself.');
$dsRow('Who the person is: e-mail address', 'The token\'s <em>preferred_username</em> (their sign-in name, normally the user principal name), else <em>email</em>. In Entra: the user\'s <em>User principal name</em> and <em>E-mail</em> (the "mail" field). The portal finds the account by this address, so it must match the e-mail address on the portal account.');
$dsRow('Name and picture', '<em>name</em> (Entra: <em>Display name</em>) and <em>picture</em>. Both are refreshed at each Microsoft sign-in.');
$dsRow('Directory sync (Admin, Integrations, Directory sync)', 'Reads only <em>mail</em>, <em>userPrincipalName</em> and <em>accountEnabled</em> for every user. A person is switched off here when their Entra account is blocked from signing in (<em>Account enabled</em> = No) or they are deleted from Entra. Names, phone numbers and job titles are never read.');
?>
        </div>
<?php endif; ?>

<?php if ($dsWhich === 'google' || $dsWhich === 'both'): ?>
        <h3 class="h6 text-uppercase text-secondary">Google Workspace</h3>
        <div class="list-group mb-3">
<?php
$dsRow('Roles: the person\'s group membership', 'Google\'s sign-in does not carry groups, so at each Google sign-in the portal asks the Google directory (the read-only service account you set up) which groups the person is a direct member of. In the Google Admin console: <em>Directory</em>, <em>Groups</em>, open the group, <em>Members</em>. A rule names the group by its <em>group e-mail address</em> (shown at the top of the group\'s page; an alias of the group works too). Nothing else decides a role: not organisational unit, job title or department.');
$dsRow('Direct members only', 'A person who is only in a group because a group they belong to is itself a member of the rule\'s group is not counted. Add them to the group directly, or make a rule for the other group.');
$dsRow('If Google cannot say', 'If the directory cannot be reached, refuses, or says it does not know the person, the portal changes nobody\'s roles. It never reads a failed or missing answer as "in no group". (An address outside your Workspace, such as a personal Gmail account, may simply come back as an empty list: that holds no roles to lose.)');
$dsRow('Who the person is: e-mail address', 'The sign-in\'s <em>email</em>, which Google must say is verified. In the Admin console: the user\'s <em>Primary email</em>. The portal finds the account by it, and the optional "hosted domain" setting is compared with the sign-in\'s <em>hd</em> (the Workspace domain).');
$dsRow('Name and picture', '<em>name</em> and <em>picture</em> (Admin console: the user\'s name and photo), refreshed at each Google sign-in.');
$dsRow('Directory sync (Admin, Integrations, Directory sync)', 'Reads only each user\'s <em>primaryEmail</em>, <em>aliases</em>, <em>suspended</em> and <em>archived</em>. A person is switched off here when their Google account is suspended or archived, or they are deleted. Names, phone numbers and job titles are never read.');
?>
        </div>
<?php endif; ?>

        <p class="small mb-0 text-secondary">Changes in Microsoft or Google reach the portal at the person's next sign-in (roles) or the next directory sync (switching off); it is not instant.</p>
    </div>
</div>
