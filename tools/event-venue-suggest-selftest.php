<?php
/**
 * tools/event-venue-suggest-selftest.php
 *
 * Venue-name suggestions on the event form, and "add this place to the venue list".
 * No database needed: it reads the form and the save handler as text (comments
 * removed by PHP's tokeniser, so a note that quotes a condition cannot satisfy a
 * check). What it cannot do is press the buttons; the order of the conditions is
 * what keeps a member's home from ever becoming a venue, so that is what it pins.
 *
 *   php tools/event-venue-suggest-selftest.php
 */

declare(strict_types=1);

$root = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_apps' . DIRECTORY_SEPARATOR . 'calendar' . DIRECTORY_SEPARATOR . 'manage' . DIRECTORY_SEPARATOR;
$failed = 0;
$total = 0;
$check = static function (string $label, bool $ok) use (&$failed, &$total): void {
    $total++;
    if ($ok === false) {
        $failed++;
    }
    echo ($ok ? "  ok   " : "  FAIL ") . $label . "\n";
};
$code = static function (string $file): string {
    $out = '';
    foreach (token_get_all((string) file_get_contents($file)) as $t) {
        if (is_array($t) === true) {
            if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) {
                continue;
            }
            $out .= $t[1];
        } else {
            $out .= $t;
        }
    }
    return $out;
};

$save = $code($root . 'save.php');
$form = file_get_contents($root . '_event_form.php');

// The block that may add a venue: found by its own marker, judged as one piece.
$at = strpos($save, "(\$_POST['rememberVenue'] ?? '') === '1'");
$check('save handler reads the tick-box', $at !== false);
$block = $at === false ? '' : substr($save, $at, 2600);
$check('only a PUBLIC place may become a venue (a home never does)', str_contains($block, '$notAHomeFlag === 1'));
$check('only somebody who may manage venues adds one', str_contains($block, 'Venues::canManage() === true'));
$check('nothing is added when a venue was already chosen', str_contains(substr($save, max(0, ($at ?: 0) - 120), 160), '$eventVenueID === null'));
$check('a name already on the list is linked, not added twice', str_contains($block, 'mb_strtolower') && str_contains($block, 'knownVenue'));
$check('the new venue is saved through Venues::saveVenue', str_contains($block, 'Venues::saveVenue($siteId, 0,'));
$check('a refused venue is reported, never silent', str_contains($block, 'could not be added'));
$check('the event itself is never refused for it (no exit in the block)', str_contains($block, 'exit') === false || strpos($block, 'exit') > 2400);

$check('form: venue-name box offers the list', str_contains($form, 'list="venueNameList-'));
$check('form: suggestions only when the venue app is on', str_contains($form, 'if ($hasVenueCheck === true): ?>' ) );
$check('form: tick-box shown only to venue managers', str_contains($form, 'Venues::canManage() === true'));
$check('form: choosing a name never overwrites a typed address', str_contains($form, "address.value.trim() === ''"));
$check('form: no element handlers added (nonce rule)', preg_match('/\son(click|change|input)=/i', (string) $form) === 0);

// Venues page: the name box suggests existing venues and warns about a duplicate.
$manage = file_get_contents(dirname($root, 2) . '/venues/manage.php');
$check('venues page: name box offers the existing venues', is_string($manage) && str_contains($manage, 'list="venueNameList"') && str_contains($manage, '<datalist id="venueNameList">'));
$check('venues page: duplicate notice links to editing the existing venue', is_string($manage) && str_contains($manage, 'id="venueNameDup"') && str_contains($manage, 'Edit that one instead'));
$check('venues page: the venue being edited is not called its own duplicate', is_string($manage) && str_contains($manage, 'venues[i].id !== editing'));
$check('venues page: script carries the nonce, no element handlers', is_string($manage) && str_contains($manage, '<script nonce=') && preg_match('/\son(click|change|input)=/i', $manage) === 0);
$saveVenue = file_get_contents(dirname($root, 2) . '/venues/venue-save.php');
$check('venue save: an exact same name needs the confirm tick', is_string($saveVenue) && str_contains($saveVenue, "(\$_POST['confirmDuplicateName'] ?? '') !== '1'") && str_contains($saveVenue, 'mb_strtolower'));
$check('venue save: the check comes before the first write', is_string($saveVenue) && strpos($saveVenue, "confirmDuplicateName") < strpos($saveVenue, 'THE FIRST WRITE.'));
$check('venue save: the venue being edited is not its own duplicate', is_string($saveVenue) && str_contains($saveVenue, "(int) \$listedVenue['venueID'] !== \$venueId"));
$check('venues page: tick-box appears only for a matching name', is_string($manage) && str_contains($manage, 'id="venueNameDupConfirm" hidden') && str_contains($manage, 'confirmRow.hidden = false'));

echo "\n" . ($total - $failed) . " of $total checks passed.\n";
exit($failed === 0 ? 0 : 1);
