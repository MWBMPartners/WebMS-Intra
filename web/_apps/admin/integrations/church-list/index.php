<?php
// Path: _apps/admin/integrations/church-list/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — the Adventist church's organisation list ⛪ (D-298)
 * -----------------------------------------------------------------------------
 * One organisation's choice of where it belongs: switch the list on, search it,
 * say "we belong to this one" or "this is us", and decide whether members see
 * it. Every decision is `ChurchList`'s; this page only draws it.
 *
 * WHO. An administrator of THIS organisation (`EventVisibility::isAdminOfSite`).
 * Withholding it for every organisation needs a global administrator.
 *
 * OPENING THIS PAGE CONTACTS NOBODY: it reads the portal's own stored copy.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.6.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/blob/main/docs/decisions/298-adventist-organisation-list-built-now-switched-off.md
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\ChurchList;
use Portal\Core\ConnectionSwitch;
use Portal\Core\EventVisibility;
use Portal\Core\I18n;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
$db     = $mysqli;
$siteId = Site::id();
if (EventVisibility::isAdminOfSite($db, (int) ($_SESSION['user_id'] ?? 0), $siteId) !== true) {
    Router::renderError(403);
    return;
}

$isRoot = App::isRootAdmin() === true;
$esc    = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$csrf   = $esc(Auth::csrfToken());
$saveTo = Site::url('admin/integrations/church-list/save');

/** A stored UTC time as a date in the organisation's own zone. */
$day = static function (?string $utc): string {
    if ($utc === null) {
        return 'never';
    }
    $local = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(Site::timezone()));

    return I18n::formatDate($local->format('Y-m-d'), 'long');
};
$problemWords = [
    'unreachable'    => 'The last check could not reach the church\'s service.',
    'too-many'       => 'The last check was told that too many requests had been made.',
    'too-slow'       => 'The church\'s service did not answer the last check in time.',
    'not-found'      => 'The church\'s service had nothing at the address the last check asked.',
    'not-understood' => 'The last check got an answer that could not be read safely.',
    'shrunk'         => 'The last check got a much shorter list than before, so it was not used.',
    'store-failed'   => 'The last check could not be saved.',
];
$kindWords = [
    'AG' => 'world church', 'AD' => 'division', 'ADB' => 'division office', 'AUC' => 'union conference',
    'AUM' => 'union mission', 'AUOCC' => 'union of churches', 'AUOCM' => 'union of churches',
    'ALC' => 'conference', 'ALM' => 'mission or field', 'ALR' => 'local region', 'ALF' => 'field station',
];
/** A button that posts one action. */
$button = static function (string $action, string $label, string $class, array $extra = []) use ($esc, $saveTo, $csrf): string {
    $html = '<form method="post" action="' . $esc($saveTo) . '" class="d-inline-block me-2 mb-2">'
        . '<input type="hidden" name="csrf_token" value="' . $csrf . '">'
        . '<input type="hidden" name="action" value="' . $esc($action) . '">';
    foreach ($extra as $name => $value) {
        $html .= '<input type="hidden" name="' . $esc((string) $name) . '" value="' . $esc((string) $value) . '">';
    }

    return $html . '<button type="submit" class="btn btn-sm ' . $esc($class) . '">' . $esc($label) . '</button></form>';
};
$chainHtml = static function (array $chain) use ($esc, $kindWords): string {
    $html = '<ol class="mb-2">';
    foreach ($chain as $step) {
        $kind  = $kindWords[$step['kind']] ?? '';
        $html .= '<li>' . $esc($step['name']) . ($kind !== '' ? ' <span class="text-secondary small">(' . $esc($kind) . ')</span>' : '') . '</li>';
    }

    return $html . '</ol>';
};

$why     = ChurchList::whyNotAllowed($db, $siteId);
$state   = ChurchList::state($db);
$match   = ChurchList::match($db, $siteId);
$words   = is_string($_GET['q'] ?? null) === true ? trim((string) $_GET['q']) : '';

$pageTitle   = 'Adventist church organisation list';
$pageSection = 'admin';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Integrations' => Site::url('admin/integrations'), $pageTitle => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-church me-2" aria-hidden="true"></i>Adventist church organisation list</h1>
<p class="text-secondary">
    The Seventh-day Adventist Church publishes a list of its organisations: the world church, its divisions,
    unions and conferences. This portal can use it to show your members where your organisation belongs.
    <strong>We found no terms of use for this list. You decide whether to use it.</strong>
    It is <strong>off</strong> until you switch it on. Opening this page contacts nobody.
</p>
<p class="small text-secondary">
    The list has no local churches, no addresses, no contacts and no schools, and this portal is not the church
    speaking. Only the request for the list leaves this server: nothing about your organisation or any person.
    Members see nothing until you choose where you belong and tick &ldquo;Show members this page&rdquo;.
</p>

<?php if ($state === null): ?>
    <div class="alert alert-warning">This needs the database upgrade first: run it at Admin, Upgrade, then come back.</div>
    <?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; return; ?>
<?php endif; ?>

<?php
$forms = [];
if ($why === null) {
    $forms[] = ['action' => $saveTo, 'fields' => ['action' => 'disable'], 'label' => 'Switch off', 'class' => 'btn-outline-secondary'];
} elseif ($why === ConnectionSwitch::WHY_OFF) {
    $forms[] = ['action' => $saveTo, 'fields' => ['action' => 'enable'], 'label' => 'Switch on for this organisation', 'class' => 'btn-primary'];
}
if ($isRoot === true) {
    $withheld = ConnectionSwitch::isWithheld($db, ChurchList::FAMILY, ChurchList::SERVICE) === true;
    $forms[]  = [
        'action' => $saveTo, 'fields' => ['action' => $withheld === true ? 'release' : 'withhold'],
        'label'  => $withheld === true ? 'Stop withholding (every organisation may choose)' : 'Withhold from every organisation',
        'class'  => 'btn-outline-danger',
    ];
}
[$badge, $stateWords] = match ($why) {
    null                             => ['success', 'On for this organisation'],
    ConnectionSwitch::WHY_OFF        => ['secondary', 'Off'],
    ConnectionSwitch::WHY_WITHHELD   => ['danger', 'Withheld by whoever runs this installation'],
    ChurchList::WHY_NOT_CHURCH       => ['secondary', 'For churches only'],
    default                          => ['warning text-dark', 'The portal could not read the switch, so it is off'],
};
$facts = [
    ['Copy held', $state['count'] > 0 ? $state['count'] . ' organisations' : 'none yet'],
    ['Last checked', $day($state['lastSuccessUtc'])],
    ['How often', 'About once a month, and when you press Check now (at most once an hour for the installation).'],
];
if ($state['problem'] !== '') {
    $facts[] = ['Problem', ($problemWords[$state['problem']] ?? 'The last check did not work.') . ' The earlier copy is kept.'];
}
if ($why === null) {
    $forms[] = ['action' => $saveTo, 'fields' => ['action' => 'check-now'], 'label' => 'Check now', 'class' => 'btn-outline-primary'];
}
$card = ['id' => 'church-list', 'name' => 'The list', 'badge' => $badge, 'state' => $stateWords, 'facts' => $facts, 'note' => '', 'forms' => $forms];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'connection-card.php';
?>

<?php if ($match !== null): ?>
    <?php $cmp = ChurchList::comparison($db, $siteId); ?>
    <div class="card mb-3" data-church-choice>
        <div class="card-header"><strong>Your choice</strong></div>
        <div class="card-body">
            <p class="mb-2"><?php echo $esc($match['kind'] === 'self' ? 'This is us:' : 'We belong to:'); ?></p>
            <?php echo $chainHtml($match['chain']); ?>
            <p class="small text-secondary">
                <?php echo $match['showMembers'] === true ? 'Members can see this on the page &ldquo;Our place in the church&rdquo;.' : 'Members cannot see this yet.'; ?>
            </p>
            <?php if ($cmp !== null && $cmp['quiet'] === false): ?>
                <div class="alert alert-info" data-church-changed="<?php echo $esc($cmp['status']); ?>">
                    <?php if ($cmp['status'] === 'gone'): ?>
                        <p class="mb-2">The list no longer holds the organisation you chose. Members still see your accepted choice.</p>
                    <?php elseif ($cmp['status'] === 'number'): ?>
                        <p class="mb-2">The church has given your organisation a new code. The list now says:</p>
                    <?php else: ?>
                        <p class="mb-2">The list has changed. Members still see what you accepted. The list now says:</p>
                    <?php endif; ?>
                    <?php if ($cmp['chain'] !== null): ?>
                        <?php echo $chainHtml($cmp['chain']); ?>
                        <?php echo $why === null ? $button('accept', 'Accept the change', 'btn-primary', ['code' => $cmp['code'], 'kind' => $match['kind']]) : ''; ?>
                    <?php endif; ?>
                    <?php echo $why === null ? $button('keep-ours', 'Keep ours', 'btn-outline-secondary') : ''; ?>
                </div>
            <?php endif; ?>
            <?php echo $match['showMembers'] === true
                ? $button('hide-members', 'Stop showing members this page', 'btn-outline-secondary')
                : ($why === null ? $button('show-members', 'Show members this page', 'btn-primary') : ''); ?>
            <?php echo $button('remove', 'Remove our choice', 'btn-outline-danger'); ?>
        </div>
    </div>
<?php endif; ?>

<?php if ($why === null && $state['count'] > 0): ?>
    <div class="card mb-3">
        <div class="card-header"><strong>Find where you belong</strong></div>
        <div class="card-body">
            <form method="get" action="<?php echo $esc(Site::url('admin/integrations/church-list')); ?>" class="row g-2 mb-3">
                <div class="col-sm-8"><label class="form-label" for="church-q">Part of a name, for example your conference</label>
                    <input class="form-control" type="search" id="church-q" name="q" maxlength="100" value="<?php echo $esc($words); ?>"></div>
                <div class="col-sm-4 align-self-end"><button class="btn btn-outline-primary" type="submit">Search</button></div>
            </form>
            <?php if ($words !== ''): ?>
                <?php $found = ChurchList::search($db, $words); ?>
                <?php if ($found === []): ?>
                    <p>Nothing in the list matches that.</p>
                <?php else: ?>
                    <ul class="list-unstyled">
                        <?php foreach ($found as $body): ?>
                            <li class="mb-3" data-church-result="<?php echo $esc($body['code']); ?>">
                                <strong><?php echo $esc($body['name']); ?></strong>
                                <span class="text-secondary small">
                                    <?php echo $esc(($kindWords[$body['kind']] ?? '') !== '' ? '(' . $kindWords[$body['kind']] . ')' : ''); ?>
                                    <?php echo $body['parent'] !== '' ? $esc('in ' . $body['parent']) : ''; ?>
                                </span><br>
                                <?php echo $button('accept', 'We belong to this one', 'btn-outline-primary', ['code' => $body['code'], 'kind' => 'belongs']); ?>
                                <?php echo in_array($body['kind'], ChurchList::SELF_KINDS, true) === true
                                    ? $button('accept', 'This is us', 'btn-outline-primary', ['code' => $body['code'], 'kind' => 'self']) : ''; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<p><a href="<?php echo $esc(Site::url('help/church-list')); ?>">How this works</a></p>
<a href="<?php echo $esc(Site::url('admin/integrations')); ?>" class="btn btn-outline-secondary btn-sm"><i class="fa-solid fa-arrow-left me-1" aria-hidden="true"></i>Integrations</a>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
