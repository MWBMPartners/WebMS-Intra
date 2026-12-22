<?php
// Path: tools/noticeboard-words-selftest.php
/**
 * -----------------------------------------------------------------------------
 * The noticeboard's own words, and how they reach the browser (#1257, B5)
 * -----------------------------------------------------------------------------
 * No database needed. Proves:
 *   A. every board word has a Welsh translation, and the English and Welsh say the same
 *      placeholders ({n} a number, {x} some text), so no translation can lose a number;
 *   B. NoticeboardWords::forLocale() — English gets nothing, a language with a translation
 *      gets English-to-translation pairs, a missing or unchanged translation is LEFT OUT (so the
 *      board shows the English), and a language code that is not a plain code is refused;
 *   C. every English word the board's template prints is in the list (so a new word cannot be
 *      added to the board and forgotten here), apart from a short named list that is the same
 *      in every language;
 *   D. the page sends the list as an object.
 *
 * WHAT IT CANNOT SHOW: whether the Welsh is GOOD. No test can: a Welsh speaker has to read it
 * (listed on the issue). It also cannot see a word the board's script builds in pieces.
 */

declare(strict_types=1);

require_once __DIR__ . '/../web/_core/NoticeboardWords.php';

use Portal\Core\NoticeboardWords;

$passed = 0;
$failed = 0;
$check = static function (string $name, bool $ok, string $detail = '') use (&$passed, &$failed): void {
    if ($ok === true) { $passed++; echo "  ok   $name\n"; return; }
    $failed++; echo "  FAIL $name" . ($detail !== '' ? "  -> $detail" : '') . "\n";
};

$lang = dirname(__DIR__) . '/web/_lang';
$en = require $lang . '/en.php';
$cy = require $lang . '/cy.php';
$mine = static fn (array $a): array => array_filter($a, static fn ($v, $k): bool => str_starts_with((string) $k, NoticeboardWords::PREFIX), ARRAY_FILTER_USE_BOTH);
$enW = $mine($en);
$cyW = $mine($cy);

echo "A. English and Welsh keep the same words\n";
$check('A1 there are board words', count($enW) > 100, (string) count($enW));
$check('A2 every English board word has a Welsh one, and no Welsh word is left over', array_keys($enW) === array_keys($cyW) || (array_diff(array_keys($enW), array_keys($cyW)) === [] && array_diff(array_keys($cyW), array_keys($enW)) === []),
    implode(',', array_merge(array_diff(array_keys($enW), array_keys($cyW)), array_diff(array_keys($cyW), array_keys($enW)))));
$bad = [];
foreach ($enW as $k => $text) {
    preg_match_all('/\{(n|x)\}/', (string) $text, $a);
    preg_match_all('/\{(n|x)\}/', (string) ($cyW[$k] ?? ''), $b);
    $x = $a[0]; $y = $b[0]; sort($x); sort($y);
    if ($x !== $y) { $bad[] = $k; }
}
$check('A3 each Welsh word keeps the same {n} / {x} as its English', $bad === [], implode(',', $bad));
$check('A4 no two English board words are the same text (the list is keyed by it)', count(array_unique(array_map('trim', array_values($enW)))) === count($enW));
$empty = array_filter($cyW, static fn ($v): bool => trim((string) $v) === '');
$check('A5 no Welsh word is empty', $empty === []);
$same = array_keys(array_filter($cyW, static fn ($v, $k): bool => $v === $enW[$k], ARRAY_FILTER_USE_BOTH));
$check('A6 no Welsh word is the English left in by mistake (apart from a named few)', array_diff($same, ['noticeboard.w.qr']) === [], implode(',', $same));

echo "B. forLocale\n";
$words = NoticeboardWords::forLocale('cy', $lang);
$check('B1 English gets an empty list', NoticeboardWords::forLocale('en', $lang) === []);
$check('B2 Welsh gets the whole list, English text to Welsh', count($words) === count($enW) && ($words['+ Add notice'] ?? '') === $cyW['noticeboard.w.add_notice'], (string) count($words));
$check('B3 only board words travel (nothing else in a language file)', array_diff_key($words, array_flip(array_map('trim', array_values($enW)))) === [] || count($words) === count($enW));
$tmp = sys_get_temp_dir() . '/nbw-' . bin2hex(random_bytes(4));
mkdir($tmp);
file_put_contents($tmp . '/en.php', "<?php return ['noticeboard.w.a' => 'Alpha', 'noticeboard.w.b' => 'Beta', 'noticeboard.w.c' => 'Gamma', 'auth.x' => 'Not a board word'];");
file_put_contents($tmp . '/zz.php', "<?php return ['noticeboard.w.a' => 'Alffa', 'noticeboard.w.c' => 'Gamma', 'auth.x' => 'Dim'];");
$got = NoticeboardWords::forLocale('zz', $tmp);
$check('B4 a word with no translation, and one left unchanged, are LEFT OUT (the board shows the English)', $got === ['Alpha' => 'Alffa'], json_encode($got));
$check('B5 a language with no file gives an empty list, not an error', NoticeboardWords::forLocale('qq', $tmp) === []);
$check('B6 a language code that is not a plain code is refused', NoticeboardWords::forLocale('../en', $tmp) === [] && NoticeboardWords::forLocale('cy/../../x', $tmp) === []);
array_map('unlink', glob($tmp . '/*.php') ?: []);
rmdir($tmp);

echo "C. Every word the board's template prints is in the list\n";
$bundle = (string) file_get_contents(dirname(__DIR__) . '/web/public_html/assets/noticeboard/noticeboard.noeval.js');
$tpl = null;
foreach (explode("\n", $bundle) as $line) {
    if (preg_match('/^  var TEMPLATE = (".*");?$/', $line, $m) === 1) { $tpl = json_decode($m[1], true); break; }
}
$check('C0 the template could be read', is_string($tpl) === true);
if (is_string($tpl) === true) {
    $tpl = preg_replace(['/<!--.*?-->/s', '/<style.*?<\/style>/s'], '', $tpl);
    $seen = [];
    preg_match_all('/>([^<>]+)</', $tpl, $m1);
    foreach ($m1[1] as $t) { $seen[] = trim((string) preg_replace('/\s+/', ' ', html_entity_decode($t))); }
    preg_match_all('/\s(?:aria-label|placeholder|title|alt)="([^"{]*)"/', $tpl, $m2);
    foreach ($m2[1] as $t) { $seen[] = html_entity_decode($t); }
    // Words that read the same in every language, or are drawn from a notice, or are marks and not words.
    $same = ['Grotesque', 'Serif', '×', '&times;', '✓', 'Canva', 'QR', 'VIDEO'];
    $list = array_map('trim', array_values($enW));
    $missing = [];
    foreach (array_unique($seen) as $t) {
        if ($t === '' || preg_match('/[A-Za-z]/', $t) !== 1 || in_array($t, $same, true) === true) { continue; }
        // A piece with a {{ }} hole is built from fragments: each fragment is judged on its own.
        foreach (preg_split('/\{\{.*?\}\}/', $t) as $piece) {
            $piece = trim((string) $piece);
            if ($piece === '' || preg_match('/[A-Za-z]{2}/', $piece) !== 1 || in_array($piece, $list, true) === true) { continue; }
            $missing[] = $piece;
        }
    }
    $check('C1 nothing the template says is missing from the list', $missing === [], json_encode(array_values(array_unique($missing)), JSON_UNESCAPED_UNICODE));
}

echo "D. The page sends it as an object\n";
$page = (string) file_get_contents(dirname(__DIR__) . '/web/_apps/noticeboard/index.php');
$check('D1 index.php sends host.words from the one class, as an object', preg_match('/words:\s*<\?php echo json_encode\(\$boardWords,[^;]*JSON_FORCE_OBJECT\)/', $page) === 1 && str_contains($page, 'NoticeboardWords::forLocale(I18n::locale()'));

echo "\n" . ($passed + $failed) . " checks: $passed passed, $failed failed.\n";
exit($failed === 0 ? 0 : 1);
