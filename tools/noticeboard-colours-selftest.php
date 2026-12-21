<?php
/**
 * -----------------------------------------------------------------------------
 * Path: tools/noticeboard-colours-selftest.php
 *
 * A board's own colours (#1257, P6): `Portal\Core\NoticeboardColours`.
 * No database is needed; the class takes a board row as an array.
 *
 * WHAT IT PROVES
 *   A  the ONE colour test: exactly `#` and six lower-case hex digits. The
 *      plants that would break out of a style (`#fff;}body{`, `red`, `url(`,
 *      `expression(`, upper case, over-long, a trailing newline, a non-string)
 *      are all refused, so a colour can never become a style rule or a script.
 *   B  fromInput(): '' = nothing chosen (null), trimming and lower-casing, and
 *      anything else false.
 *   C  contrast(): known values (black on white 21:1, same colour 1:1).
 *   D  judge(): below 3:1 is refused whatever the tick says; 3:1 up to (not
 *      including) 4.5:1 needs the tick; 4.5:1 and over passes; found by
 *      search around the boundary, so a change of `<` to `<=` is caught.
 *   E  a STORED bad value is never used: chosen(), effective(), propsFor(),
 *      foyerCss() and doorAccent() all re-check, so a row written by hand
 *      cannot reach a stylesheet or the board's script.
 *   F  no colour chosen = today's colours (the owner's decision: no brand-colour
 *      fallback), hasAny() false, an empty CSS block.
 *
 * Usage: php tools/noticeboard-colours-selftest.php
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1257
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$coreDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . '_core' . DIRECTORY_SEPARATOR;
require_once $coreDir . 'NoticeboardColours.php';

use Portal\Core\NoticeboardColours as C;

$pass = 0;
$fail = 0;
function nc_check(string $what, mixed $got, mixed $want = true): void
{
    global $pass, $fail;
    if ($got === $want) {
        $pass++;
        echo "  ✓ {$what}\n";
        return;
    }
    $fail++;
    echo "  ✗ {$what}\n      wanted: " . var_export($want, true) . "\n      got:    " . var_export($got, true) . "\n";
}
function nc_section(string $s): void
{
    echo "\n── {$s}\n";
}

nc_section('A. the one colour test');
nc_check('a plain colour is valid', C::isValid('#1a2b3c'));
nc_check('all zero is valid', C::isValid('#000000'));
$bad = [
    'a style breakout' => '#fff;}body{',
    'a colour name'    => 'red',
    'a url'            => 'url(https://x.example/a.png)',
    'an expression'    => 'expression(alert(1))',
    'upper case'       => '#ABCDEF',
    'mixed case'       => '#AbCdEf',
    'too long'         => '#1234567',
    'too short'        => '#12345',
    'three digits'     => '#fff',
    'no hash'          => '1a2b3c',
    'a trailing newline' => "#1a2b3c\n",
    'a leading space'  => ' #1a2b3c',
    'not hex'          => '#12345g',
    'a closing tag'    => '#</style>',
    'empty'            => '',
    'an integer'       => 123456,
    'null'             => null,
    'an array'         => ['#1a2b3c'],
];
foreach ($bad as $label => $value) {
    nc_check('refused: ' . $label, C::isValid($value), false);
}

nc_section('B. fromInput');
nc_check('empty means nothing chosen', C::fromInput(''), null);
nc_check('blank means nothing chosen', C::fromInput('   '), null);
nc_check('upper case is put in lower case', C::fromInput(' #ABCDEF '), '#abcdef');
nc_check('a breakout is false', C::fromInput('#fff;}body{'), false);
nc_check('a colour name is false', C::fromInput('red'), false);
nc_check('a non-string is false', C::fromInput(['x']), false);

nc_section('C. contrast');
nc_check('black on white is 21 to 1', round(C::contrast('#000000', '#ffffff'), 2), 21.0);
nc_check('the same colour is 1 to 1', round(C::contrast('#336699', '#336699'), 2), 1.0);
nc_check('the order does not matter', C::contrast('#102030', '#e0d0c0') === C::contrast('#e0d0c0', '#102030'));
nc_check('a bad colour counts as no contrast at all', C::contrast('red', '#ffffff'), 0.0);

nc_section('D. judge: the boundaries, found by search');
/** The grey (on a black wall) with the lowest contrast that is still at or above $limit, and the one just under it. */
function nc_edge(float $limit): array
{
    $under = null;
    $over  = null;
    for ($g = 0; $g <= 255; $g++) {
        $hex = sprintf('#%02x%02x%02x', $g, $g, $g);
        $ratio = C::contrast($hex, '#000000');
        if ($ratio < $limit) {
            $under = $hex;
        } elseif ($over === null) {
            $over = $hex;
        }
    }
    return [$under, $over];
}
[$under3, $over3]   = nc_edge(3.0);
[$under45, $over45] = nc_edge(4.5);
// The wall is black; the other two colours stay at today's, which read well on it.
$withHeading = static fn (string $h): array => ['wall' => '#000000', 'heading' => $h];
$r = C::judge($withHeading($under3), true);
nc_check('just under 3 to 1 is refused', $r['ok'], false);
nc_check('just under 3 to 1 is refused even with the tick', $r['needsTick'], false);
nc_check('just under 3 to 1 says why', $r['problems'] !== [], true);
$r = C::judge($withHeading($over3), false);
nc_check('3 to 1 or a little over needs the tick', [$r['ok'], $r['needsTick']], [false, true]);
$r = C::judge($withHeading($over3), true);
nc_check('3 to 1 or a little over passes with the tick', $r['ok'], true);
nc_check('and the weak colour is named', $r['weak'] !== [], true);
$r = C::judge($withHeading($under45), false);
nc_check('just under 4.5 to 1 needs the tick', [$r['ok'], $r['needsTick']], [false, true]);
$r = C::judge($withHeading($over45), false);
nc_check('4.5 to 1 or over passes with no tick', [$r['ok'], $r['needsTick'], $r['weak']], [true, false, []]);
$r = C::judge(['wall' => '#102030', 'heading' => '#102030'], true);
nc_check('the wall colour as the heading is refused with the tick', $r['ok'], false);
$r = C::judge(['wall' => '#fff;}body{'], true);
nc_check('a breakout is refused outright', [$r['ok'], count($r['problems'])], [false, 1]);
nc_check('nothing chosen at all passes (today\'s colours)', C::judge([], false)['ok'], true);
nc_check('today\'s own colours pass without a tick', C::judge(['wall' => '#241c14', 'heading' => '#f1e7d4', 'accent' => '#e8c98a', 'text' => '#caa980'], false)['weak'], []);

nc_section('E. a stored bad value is never used');
$hostile = ['colourWall' => '#fff;}body{', 'colourHeading' => 'red', 'colourAccent' => 'url(x)', 'colourText' => '#ABCDEF'];
nc_check('chosen() keeps none of them', C::chosen($hostile), ['wall' => null, 'heading' => null, 'accent' => null, 'text' => null]);
$eff = C::effective($hostile);
nc_check('effective() falls back to today\'s colours', $eff, C::DEFAULTS);
nc_check('propsFor() carries no hostile text', str_contains(json_encode(C::propsFor($hostile)), '}') || str_contains(json_encode(C::propsFor($hostile)), 'url'), false);
nc_check('foyerCss() carries no hostile text', preg_match('/[<>{}]\s*body|url\(|red/', C::foyerCss($hostile)), 0);
nc_check('doorAccent() refuses a hostile accent', C::doorAccent($hostile), null);

nc_section('F. nothing chosen is today\'s look');
nc_check('hasAny() is false for no board', C::hasAny(null), false);
nc_check('hasAny() is false for a board with no colours', C::hasAny(['colourWall' => null, 'colourHeading' => null, 'colourAccent' => null, 'colourText' => null]), false);
nc_check('effective() is exactly today\'s four', C::effective(null), ['wall' => '#241c14', 'heading' => '#f1e7d4', 'accent' => '#e8c98a', 'text' => '#caa980']);
nc_check('propsFor() has no colour of its own for no board', array_diff_key(C::propsFor(null), ['accentOn' => 1]), []);
nc_check('doorAccent() is null for no colour', C::doorAccent(null), null);
$one = ['colourAccent' => '#2255aa'];
nc_check('one chosen colour is kept and the rest stay usual', [C::chosen($one)['accent'], C::chosen($one)['wall'], C::effective($one)['wall']], ['#2255aa', null, '#241c14']);
nc_check('a chosen accent that reads on white and near-black is offered to the door', C::doorAccent(['colourAccent' => '#2f7fd0']), '#2f7fd0');
nc_check('a very light accent is not (it would vanish on white)', C::doorAccent(['colourAccent' => '#f5f5f5']), null);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
