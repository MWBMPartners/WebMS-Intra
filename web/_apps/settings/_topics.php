<?php
/**
 * web/_apps/settings/_topics.php
 *
 * The plain-English topic pages of the Settings area (#1240): a menu of
 * topics (a list on a desktop, a dropdown on a phone), each with its
 * settings as questions and one Save button. Included by index.php, for an
 * administrator or for somebody who has been handed at least one of these
 * pages (SettingsAccess); the second sees only their pages, and on them only
 * the questions on the hand-out list. Saving is settings/topic-save
 * (topic-save.php); "Who can change these?" is settings/topic-access.
 *
 * Inherits $askedTopic from index.php.
 *
 * What is drawn for each question is the row a Save would write: this
 * organisation's own row where it has one, otherwise the whole
 * installation's. Never the merged value from App::settings() on its own,
 * which would let one Save turn one organisation's answer into everybody's
 * (#674).
 *
 * @package Portal
 * @author  MWBM Partners Ltd
 * @copyright All Rights Reserved
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\AppRegistry;
use Portal\Core\Auth;
use Portal\Core\I18n;
use Portal\Core\Router;
use Portal\Core\SecretSettings;
use Portal\Core\SettingSchema;
use Portal\Core\SettingsAccess;
use Portal\Core\Site;

$h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$settingsUrl = Site::url('settings');
$topicUrl = static fn (string $slug): string => $settingsUrl . '?topic=' . rawurlencode($slug);

$isAdmin = App::isAdmin();
$query   = is_string($_GET['q'] ?? null) === true ? trim(mb_substr($_GET['q'], 0, 100)) : '';
if ($isAdmin === true) {
    $topics  = SettingSchema::topics();
    $current = SettingSchema::page($askedTopic) !== null && $askedTopic !== 'advanced' ? $askedTopic : 'church';
} else {
    $topics = [];
    foreach (SettingsAccess::handedToViewer() as $handedSlug) {
        $handedPage = SettingSchema::page($handedSlug);
        if ($handedPage !== null) {
            $topics[$handedSlug] = $handedPage;
        }
    }
    $current = $askedTopic === '' ? (string) array_key_first($topics) : $askedTopic;
    if (isset($topics[$current]) === false || isset($_GET['find']) === true) {
        Router::renderError(403);
        return;
    }
    $breadcrumbs = ['Dashboard' => Site::url(''), 'Settings' => ''];
}
$topic = SettingSchema::page($current);
// One app's own page is not in the administrator's menu; "Apps" lights up for it.
$menuCurrent = isset($topics[$current]) === true ? $current : 'apps';

// Sections this person sees: a section belonging to an app that is switched
// off is left out, fields and links both.
$visible = static function (string $slug, array $t) use ($isAdmin): array {
    $out = [];
    foreach ($t['sections'] as $section) {
        $app = (string) ($section['app'] ?? '');
        if ($app !== '' && AppRegistry::isEnabled($app) === false) {
            continue;
        }
        if ($isAdmin === false) {
            // Only the questions that were handed over, and none of the links
            // to administration pages.
            $section['fields'] = array_values(array_filter(
                $section['fields'] ?? [],
                static fn (array $f): bool => SettingsAccess::mayAnswer($slug, (string) $f['key'])
            ));
            $section['links'] = [];
            if ($section['fields'] === []) {
                continue;
            }
        }
        $out[] = $section;
    }
    return $out;
};
$sections = $visible($current, $topic);

// 🔒 Topics this person cannot open. Somebody who was handed only a page or two
//    used to see just those and nothing else, so they could not tell whether
//    the rest did not exist or was kept from them. They are listed now, greyed
//    and marked with a padlock, with the reason in plain words. Names only: no
//    answer is shown, and the page itself still refuses (403) if its address
//    is typed in. An administrator opens every topic, so the list is empty.
$lockedTopics = [];
if ($isAdmin === false) {
    foreach (SettingSchema::topics() as $lockedSlug => $lockedPage) {
        if (isset($topics[$lockedSlug]) === false && $lockedSlug !== 'advanced') {
            $lockedTopics[$lockedSlug] = $lockedPage;
        }
    }
}

// The stored rows behind this topic's questions.
$siteId  = Site::id();
$wanted  = [];
foreach ($sections as $section) {
    foreach (($section['fields'] ?? []) as $field) {
        $wanted[strtolower((string) $field['key'])] = (string) $field['key'];
    }
}
$rows = [];
if ($wanted !== []) {
    $stmt = $mysqli->prepare(
        'SELECT `settingKey`, `settingValue`, `isSensitive`, `siteID` FROM `tblSettings` '
        . 'WHERE `siteID` = ? OR `siteID` IS NULL'
    );
    $stmt->bind_param('i', $siteId);
    $stmt->execute();
    $result = $stmt->get_result();
    while ($r = $result->fetch_assoc()) {
        $lower = strtolower((string) $r['settingKey']);
        if (isset($wanted[$lower]) === false || SecretSettings::isMarked($r['isSensitive']) === true) {
            continue;
        }
        $rows[$lower][$r['siteID'] === null ? 'all' : 'own'] = (string) $r['settingValue'];
    }
    $stmt->close();
}

$isRoot    = App::isRootAdmin();
$multisite = Site::isMultisiteEnabled();

// What a refused Save sent back, so nothing the person typed is lost.
$posted = [];
$errors = [];
if (is_array($_SESSION['settings_topic_retry'] ?? null) === true && ($_SESSION['settings_topic_retry']['topic'] ?? '') === $current) {
    $posted = (array) $_SESSION['settings_topic_retry']['values'];
    $errors = (array) $_SESSION['settings_topic_retry']['errors'];
}
unset($_SESSION['settings_topic_retry']);

$flashMsg  = (string) ($_SESSION['flash_msg'] ?? '');
$flashType = (string) ($_SESSION['flash_type'] ?? 'info');
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);

$words = static function (string $key, string $value): string {
    $choices = SettingSchema::choicesFor($key);
    foreach ($choices ?? [] as [$stored, $label]) {
        if ($stored === $value) {
            return $label;
        }
    }
    return $value === '' ? 'Nothing' : $value;
};

$editable = false;
$pageTitle = 'Settings: ' . (string) $topic['title'];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php // No justify-content-end on the search form: its hidden label is positioned
      // absolutely, and there it would sit 1px past the right-hand edge. ?>
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h1 class="mb-0"><i class="fa-solid fa-gear me-2" aria-hidden="true"></i>Settings</h1>
    <form method="get" action="<?php echo $h($settingsUrl); ?>" role="search" class="d-flex gap-2 flex-grow-1 portal-settings-search">
        <label class="visually-hidden" for="settings-q">Search the settings</label>
        <input type="search" class="form-control" id="settings-q" name="q" value="<?php echo $h($query); ?>" placeholder="Search, for example password">
        <button type="submit" class="btn btn-outline-primary">Search</button>
    </form>
</div>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo $h($flashType); ?>" role="alert"><?php echo $h($flashMsg); ?></div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-md-3">
        <nav class="list-group d-none d-md-flex" aria-label="Settings topics">
            <?php foreach ($topics as $slug => $t): ?>
                <a class="list-group-item list-group-item-action<?php echo $slug === $menuCurrent && $query === '' ? ' active' : ''; ?>"
                   <?php echo $slug === $menuCurrent && $query === '' ? 'aria-current="page"' : ''; ?>
                   href="<?php echo $h($topicUrl((string) $slug)); ?>">
                    <i class="<?php echo $h((string) $t['icon']); ?> fa-fw me-2" aria-hidden="true"></i><?php echo $h((string) $t['title']); ?>
                </a>
            <?php endforeach; ?>
            <?php foreach ($lockedTopics as $t): ?>
                <span class="list-group-item portal-settings-locked-topic" aria-disabled="true"
                      title="Your role does not include this part of Settings. Ask an administrator if you need it.">
                    <i class="fa-solid fa-lock fa-fw me-2" aria-hidden="true"></i><?php echo $h((string) $t['title']); ?>
                    <span class="visually-hidden"> (locked: your role does not include this part of Settings)</span>
                </span>
            <?php endforeach; ?>
        </nav>
        <form method="get" action="<?php echo $h($settingsUrl); ?>" class="d-flex d-md-none gap-2">
            <label class="visually-hidden" for="settings-topic">Choose a topic</label>
            <select class="form-select" id="settings-topic" name="topic" data-portal-submit-on-change>
                <?php foreach ($topics as $slug => $t): ?>
                    <option value="<?php echo $h((string) $slug); ?>"<?php echo $slug === $menuCurrent ? ' selected' : ''; ?>><?php echo $h((string) $t['title']); ?></option>
                <?php endforeach; ?>
                <?php foreach ($lockedTopics as $t): ?>
                    <option disabled>&#128274; <?php echo $h((string) $t['title']); ?> (locked)</option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="btn btn-outline-secondary">Go</button>
        </form>
    </div>

    <div class="col-md-9 min-w-0">
    <?php if ($query !== ''):
        // 🔍 Search every topic the person can see. Answered on the server,
        //    so it works with scripts switched off.
        $hits = [];
        $needle = mb_strtolower($query);
        foreach ($topics as $slug => $t) {
            foreach ($visible((string) $slug, $t) as $section) {
                foreach (($section['fields'] ?? []) as $field) {
                    $hay = mb_strtolower($field['q'] . ' ' . $field['help'] . ' ' . $section['title'] . ' ' . \Portal\Core\SettingLabels::name((string) $field['key']));
                    if (str_contains($hay, $needle) === true) {
                        $hits[] = [$topicUrl((string) $slug) . '#f-' . preg_replace('/[^a-zA-Z0-9]/', '-', (string) $field['key']), (string) $field['q'], (string) $t['title']];
                    }
                }
                foreach (($section['links'] ?? []) as $link) {
                    if (str_contains(mb_strtolower($link['label'] . ' ' . $link['help']), $needle) === true) {
                        $hits[] = [Site::url((string) $link['route']), (string) $link['label'], (string) $t['title']];
                    }
                }
            }
        }
        ?>
        <h2 class="h4">Results for &ldquo;<?php echo $h($query); ?>&rdquo;</h2>
        <?php if ($hits === []): ?>
            <p>Nothing on these pages matches. Try another word<?php echo $isAdmin === true ? ', or look in Advanced' : ''; ?>.</p>
        <?php else: ?>
            <div class="list-group mb-3">
                <?php foreach ($hits as [$url, $label, $where]): ?>
                    <a class="list-group-item list-group-item-action" href="<?php echo $h($url); ?>">
                        <?php echo $h($label); ?><span class="d-block small text-body-secondary"><?php echo $h($where); ?></span>
                    </a>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
        <?php if ($isAdmin === true): ?>
        <a class="btn btn-outline-secondary" href="<?php echo $h($settingsUrl . '?find=' . rawurlencode($query)); ?>">Search every setting in Advanced</a>
        <?php endif; ?>
    <?php else: ?>
        <h2 class="h4"><?php echo $h((string) $topic['title']); ?></h2>
        <p class="text-body-secondary"><?php echo $h((string) $topic['intro']); ?></p>
        <?php if ($isAdmin === false): ?>
            <p class="text-body-secondary">You have been asked to look after the settings below. The rest of this page stays with the administrators.</p>
        <?php endif; ?>
        <?php if ($sections === []): ?>
            <p>There is nothing to change here at the moment, because this part of the portal is switched off.</p>
        <?php endif; ?>

        <form method="post" action="<?php echo $h(Site::url('settings/topic-save')); ?>" novalidate>
            <input type="hidden" name="csrf_token" value="<?php echo $h(Auth::csrfToken()); ?>">
            <input type="hidden" name="topic" value="<?php echo $h($current); ?>">
            <?php foreach ($sections as $si => $section):
                $fields = $section['fields'] ?? [];
                $links  = $section['links'] ?? [];
                // 🔒 A section where EVERY question is read-only for this person
                //    (a whole-installation answer an organisation cannot change)
                //    wears a padlock in its heading, so nobody opens it hoping
                //    to change something.
                $sectionLocked = $fields !== [];
                foreach ($fields as $lf) {
                    $lk  = (string) $lf['key'];
                    $lh  = $rows[strtolower($lk)] ?? [];
                    if ($isRoot === true || array_key_exists('own', $lh) === true || SettingsAccess::mayAnswer($current, $lk) === true) {
                        $sectionLocked = false;
                        break;
                    }
                }
                ?>
                <details class="card mb-3 portal-settings-section<?php echo $sectionLocked === true ? ' portal-settings-locked' : ''; ?>" open>
                    <summary class="card-header fw-semibold">
                        <?php echo $h((string) $section['title']); ?>
                        <?php if ($sectionLocked === true): ?>
                            <span class="badge text-bg-secondary ms-2"><i class="fa-solid fa-lock me-1" aria-hidden="true"></i>Locked for you</span>
                        <?php endif; ?>
                    </summary>
                    <div class="card-body">
                    <?php foreach ($fields as $field):
                        $key   = (string) $field['key'];
                        $lower = strtolower($key);
                        $id    = 'f-' . preg_replace('/[^a-zA-Z0-9]/', '-', $key);
                        $has   = $rows[$lower] ?? [];
                        $own   = array_key_exists('own', $has);
                        $drawn = $own === true ? $has['own'] : ($has['all'] ?? '');
                        $value = array_key_exists($key, $posted) === true ? (string) $posted[$key] : $drawn;
                        $mayEdit = $isRoot === true || $own === true || SettingsAccess::mayAnswer($current, $key) === true;
                        $editable = $editable || $mayEdit;
                        $spec  = SettingSchema::spec($key) ?? ['t' => 'text'];
                        $choices = SettingSchema::choicesFor($key);
                        $name  = 'v[' . $key . ']';
                        $err   = (string) ($errors[$key] ?? '');
                        $bad   = $err !== '' ? ' is-invalid' : '';
                        $help  = (string) $field['help'];
                        ?>
                        <div class="mb-4" id="<?php echo $h($id); ?>">
                        <?php if ($mayEdit === false): ?>
                            <div class="portal-settings-locked-field">
                                <div class="fw-medium"><i class="fa-solid fa-lock me-1 text-body-secondary" aria-hidden="true"></i><?php echo $h((string) $field['q']); ?>
                                    <span class="badge text-bg-secondary ms-1">Locked for you</span></div>
                                <div><?php echo $h($words($key, $drawn)); ?></div>
                                <div class="form-text">This is set for the whole installation by its administrator, so it cannot be changed from here.</div>
                            </div>
                        <?php else: ?>
                            <input type="hidden" name="was[<?php echo $h($key); ?>]" value="<?php echo $h($drawn); ?>">
                            <?php if (($spec['t'] ?? '') === 'bool' && ($value === $spec['spell'][0] || $value === $spec['spell'][1])): ?>
                                <label class="form-label fw-medium d-block" for="<?php echo $h($id); ?>-i"><?php echo $h((string) $field['q']); ?></label>
                                <input type="hidden" name="<?php echo $h($name); ?>" value="<?php echo $h((string) $spec['spell'][1]); ?>">
                                <div class="form-check form-switch portal-settings-switch">
                                    <input class="form-check-input<?php echo $bad; ?>" type="checkbox" role="switch" id="<?php echo $h($id); ?>-i"
                                           name="<?php echo $h($name); ?>" value="<?php echo $h((string) $spec['spell'][0]); ?>"<?php echo $value === $spec['spell'][0] ? ' checked' : ''; ?>>
                                </div>
                            <?php elseif (\Portal\Core\SettingPickers::forKey($key) !== null):
                                // 🔎 A setting that really names roles, people or a venue: an
                                //    auto-suggest box (the server still checks the value on Save).
                                $pickSpec = \Portal\Core\SettingPickers::forKey($key);
                                $suggestControl = [
                                    'id' => $id . '-i', 'name' => $name, 'value' => $value,
                                    'kind' => $pickSpec['kind'], 'multi' => $pickSpec['multi'], 'invalid' => $err !== '',
                                ];
                                ?>
                                <label class="form-label fw-medium" for="<?php echo $h($id); ?>-i"><?php echo $h((string) $field['q']); ?></label>
                                <?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'suggest-control.php'; ?>
                            <?php elseif ($choices !== null || ($spec['t'] ?? '') === 'locale'):
                                if ($choices === null) {
                                    $choices = [];
                                    foreach (I18n::enabledLocales() as $code => $info) {
                                        $code = is_string($code) === true ? $code : (string) $info;
                                        $label = is_array($info) === true ? (string) ($info['name'] ?? $code) : (string) $info;
                                        $choices[] = [$code, $label];
                                    }
                                }
                                $known = false;
                                foreach ($choices as [$stored]) {
                                    $known = $known || $stored === $value;
                                }
                                ?>
                                <label class="form-label fw-medium" for="<?php echo $h($id); ?>-i"><?php echo $h((string) $field['q']); ?></label>
                                <select class="form-select<?php echo $bad; ?>" id="<?php echo $h($id); ?>-i" name="<?php echo $h($name); ?>">
                                    <?php if ($known === false): ?>
                                        <option value="<?php echo $h($value); ?>" selected>Current value isn't one of the choices: <?php echo $h($value === '' ? '(empty)' : $value); ?></option>
                                    <?php endif; ?>
                                    <?php foreach ($choices as [$stored, $label]): ?>
                                        <option value="<?php echo $h($stored); ?>"<?php echo $stored === $value ? ' selected' : ''; ?>><?php echo $h($label); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            <?php elseif (($spec['t'] ?? '') === 'int'): ?>
                                <label class="form-label fw-medium" for="<?php echo $h($id); ?>-i"><?php echo $h((string) $field['q']); ?></label>
                                <div class="input-group portal-settings-number">
                                    <input type="number" class="form-control<?php echo $bad; ?>" id="<?php echo $h($id); ?>-i" name="<?php echo $h($name); ?>"
                                           value="<?php echo $h($value); ?>" min="<?php echo (int) $spec['min']; ?>" max="<?php echo (int) $spec['max']; ?>" step="1" inputmode="numeric">
                                    <?php if ((string) ($spec['unit'] ?? '') !== ''): ?>
                                        <span class="input-group-text"><?php echo $h((string) $spec['unit']); ?></span>
                                    <?php endif; ?>
                                </div>
                            <?php elseif (($spec['t'] ?? '') === 'textarea'): ?>
                                <label class="form-label fw-medium" for="<?php echo $h($id); ?>-i"><?php echo $h((string) $field['q']); ?></label>
                                <textarea class="form-control<?php echo $bad; ?>" id="<?php echo $h($id); ?>-i" name="<?php echo $h($name); ?>" rows="3"><?php echo $h($value); ?></textarea>
                            <?php else: ?>
                                <label class="form-label fw-medium" for="<?php echo $h($id); ?>-i"><?php echo $h((string) $field['q']); ?></label>
                                <input type="<?php echo ($spec['t'] ?? '') === 'email' ? 'email' : 'text'; ?>" class="form-control<?php echo $bad; ?>"
                                       id="<?php echo $h($id); ?>-i" name="<?php echo $h($name); ?>" value="<?php echo $h($value); ?>">
                            <?php endif; ?>
                            <?php if ($err !== ''): ?>
                                <div class="invalid-feedback d-block"><?php echo $h($err); ?></div>
                            <?php endif; ?>
                            <?php if ($help !== ''): ?>
                                <div class="form-text"><?php echo $h($help); ?></div>
                            <?php endif; ?>
                            <?php if ($own === true && $multisite === true): ?>
                                <div class="form-text">This organisation has its own answer.</div>
                                <?php if ($isRoot === true && array_key_exists('all', $has) === true): ?>
                                    <div class="form-check mt-1">
                                        <input class="form-check-input" type="checkbox" id="<?php echo $h($id); ?>-same" name="same[<?php echo $h($key); ?>]" value="1">
                                        <label class="form-check-label small" for="<?php echo $h($id); ?>-same">Use the same answer as the whole installation (currently <?php echo $h($words($key, $has['all'])); ?>)</label>
                                    </div>
                                <?php endif; ?>
                            <?php endif; ?>
                        <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <?php foreach ($links as $link): ?>
                        <p class="mb-2">
                            <a href="<?php echo $h(Site::url((string) $link['route'])); ?>"><?php echo $h((string) $link['label']); ?> <i class="fa-solid fa-arrow-right ms-1" aria-hidden="true"></i></a>
                            <?php if ((string) $link['help'] !== ''): ?><span class="d-block small text-body-secondary"><?php echo $h((string) $link['help']); ?></span><?php endif; ?>
                        </p>
                    <?php endforeach; ?>
                    <?php if ($isAdmin === true && $current === 'apps' && isset(SettingsAccess::CAPABILITY['app-' . (string) ($section['app'] ?? '')]) === true): ?>
                        <p class="mb-0">
                            <a href="<?php echo $h($topicUrl('app-' . (string) $section['app']) . '#who-can-change'); ?>"><i class="fa-solid fa-user-check me-1" aria-hidden="true"></i>Who can change these?<span class="visually-hidden"> (<?php echo $h((string) $section['title']); ?>)</span></a>
                        </p>
                    <?php endif; ?>
                    </div>
                </details>
            <?php endforeach; ?>
            <?php if ($editable === true): ?>
                <button type="submit" class="btn btn-primary mb-4"><i class="fa-solid fa-floppy-disk me-1" aria-hidden="true"></i>Save</button>
            <?php endif; ?>
        </form>
        <?php if ($isAdmin === true) {
            require __DIR__ . DIRECTORY_SEPARATOR . '_topic-access-card.php';
        } ?>
    <?php endif; ?>
    </div>
</div>

<style nonce="<?php echo $h(App::cspNonce()); ?>">
    .min-w-0 { min-width: 0; }
    .portal-settings-search { max-width: 28rem; min-width: 0; }
    .portal-settings-search .form-control { min-width: 0; }
    .portal-settings-section > summary { cursor: pointer; }
    .portal-settings-section:not([open]) > summary { border-bottom: 0; }
    .portal-settings-number { max-width: 16rem; }
    .portal-settings-switch .form-check-input { width: 2.75em; height: 1.5em; }
    .portal-settings-locked-topic { color: var(--bs-secondary-color); background: var(--bs-tertiary-bg); cursor: not-allowed; }
    .portal-settings-locked-field { opacity: .8; padding: .5rem .75rem; border-left: .25rem solid var(--bs-secondary-border-subtle); background: var(--bs-tertiary-bg); border-radius: .25rem; }
    .portal-settings-locked > .card-header { background: var(--bs-tertiary-bg); }
</style>

<?php
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php';
