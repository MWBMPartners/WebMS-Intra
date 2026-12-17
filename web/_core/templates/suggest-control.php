<?php
/**
 * web/_core/templates/suggest-control.php
 *
 * The ONE place the auto-suggest box for a setting that points at roles,
 * people or a venue is drawn. Included by a page; it expects:
 *
 *   $suggestControl = [
 *       'id'      => 'f-milestones-digest_recipients-i',   // the box's id (the page's <label for>)
 *       'name'    => 'v[milestones.digest_recipients]',    // what the form posts
 *       'value'   => 'treasurer, care_team',               // what is stored now
 *       'kind'    => 'role' | 'person' | 'venue',
 *       'multi'   => true | false,
 *       'invalid' => true | false,                         // draw the red border
 *   ];
 *
 * What is drawn is an ordinary text box holding the stored value, so with
 * JavaScript off, or if the script fails to load, the page works exactly as it
 * did. assets/js/portal-suggest.js then replaces it on screen with a box that
 * offers real records. The server asks SettingPickers::whyRefused() again on
 * every save; this box is a courtesy and refuses nothing itself.
 *
 * Nothing but ids, stored values and the words to show is written into the
 * page. The lookup address is built by Site::url().
 *
 * @package Portal
 * @author  MWBM Partners Ltd
 * @copyright All Rights Reserved
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\SettingPickers;
use Portal\Core\Site;

$sc = $suggestControl;
$scH = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$scParts = SettingPickers::parts((string) $sc['value'], (bool) $sc['multi']);
$scInitial = SettingPickers::describe(App::db(), (string) $sc['kind'], Site::id(), $scParts);
$scNote = [
    'role'   => 'Start typing, then choose a role from the list with the arrow keys and Enter, or click it.',
    'venue'  => 'Start typing, then choose a venue from the list with the arrow keys and Enter, or click it.',
    'person' => 'Start typing a name (at least two letters), then choose from the list.',
][(string) $sc['kind']] ?? '';
?>
<div class="portal-suggest" data-portal-suggest
     data-kind="<?php echo $scH((string) $sc['kind']); ?>"
     data-multi="<?php echo $sc['multi'] === true ? '1' : '0'; ?>"
     data-endpoint="<?php echo $scH(Site::url('api/users/suggest')); ?>"
     data-initial="<?php echo $scH((string) json_encode($scInitial, JSON_UNESCAPED_UNICODE)); ?>">
    <input type="text" class="form-control<?php echo $sc['invalid'] === true ? ' is-invalid' : ''; ?>"
           id="<?php echo $scH((string) $sc['id']); ?>" name="<?php echo $scH((string) $sc['name']); ?>"
           value="<?php echo $scH((string) $sc['value']); ?>" data-suggest-store>
    <noscript><div class="form-text"><?php echo $scH($sc['multi'] === true ? 'Type each one exactly as it is written, with a comma between them.' : 'Type it exactly as it is written.'); ?></div></noscript>
</div>
<div class="form-text portal-suggest-note" hidden><?php echo $scH($scNote); ?></div>
<?php if (isset($GLOBALS['portalSuggestAssets']) === false): $GLOBALS['portalSuggestAssets'] = true; ?>
<style nonce="<?php echo $scH(App::cspNonce()); ?>">
    .portal-suggest-chips { display: contents; }
    .portal-suggest-box { min-height: 2.4rem; height: auto; }
    .portal-suggest-input { outline: 0; background: transparent; min-width: 8rem; }
    .portal-suggest-box:focus-within { border-color: var(--portal-focus, var(--portal-primary)); outline: 3px solid var(--portal-focus, var(--portal-primary)); outline-offset: 2px; }
    .portal-suggest-list { z-index: 1050; max-height: 14rem; overflow-y: auto; margin: 0; padding: 0; }
    .portal-suggest-list li { cursor: pointer; }
</style>
<script defer src="<?php echo htmlspecialchars(\Portal\Core\Asset::url('/assets/js/portal-suggest.js'), ENT_QUOTES, 'UTF-8'); ?>"></script>
<?php endif; ?>
