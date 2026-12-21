<?php
// Path: tools/audit-checks/shared-flash-probe.php
declare(strict_types=1);

/**
 * -----------------------------------------------------------------------------
 * Helper for check_shared_flash.py: which files take the saved message out of
 * the session themselves? 💬🔎
 * -----------------------------------------------------------------------------
 * It asks PHP's own tokeniser, because a docblock in nearly every page quotes
 * the very words this looks for, and a text search would find the prose.
 *
 * Usage:  php shared-flash-probe.php <file> [<file> ...]
 * Prints: one line per file: "<file>\t<answer>", where the answer is
 *           reads   the code reads or removes `$_SESSION['flash_msg']` itself
 *                   (an unset, a `??`, or a value used in an expression);
 *           none    it does not (it may still WRITE one, which is fine);
 *           broken  the file does not parse.
 *
 * What counts as reading, in code only (comments are dropped):
 *   - `unset(` with the key inside it;
 *   - the key followed by `??`;
 *   - the key on the right of `=`, or inside a call's brackets, that is not
 *     `isset(` or `empty(` (those only ask whether one is waiting).
 * What does not: the key followed by `=` (a handler leaving a message), the key
 * inside `isset(`/`empty(`, and the key as the first thing of a list on the
 * left of `=` (`[$_SESSION['flash_msg'], ...] = f();`, a handler too).
 *
 * WHAT IT CANNOT SEE: a message read through a variable key
 * (`$_SESSION[$name]`) or through another name for the session array.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

/**
 * @param list<PhpToken> $t
 * @return list<PhpToken> only the tokens that are code (no comments, no spaces)
 */
function sf_code(array $t): array
{
    $out = [];
    foreach ($t as $tok) {
        if (in_array($tok->id, [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE, T_INLINE_HTML, T_OPEN_TAG, T_CLOSE_TAG, T_OPEN_TAG_WITH_ECHO], true) === true) {
            continue;
        }
        $out[] = $tok;
    }

    return $out;
}

function sf_reads(string $source): bool
{
    $c = sf_code(PhpToken::tokenize($source));
    $n = count($c);
    for ($i = 0; $i + 3 < $n; $i++) {
        // $_SESSION [ 'flash_msg' ]
        if ($c[$i]->text !== '$_SESSION' || $c[$i + 1]->text !== '[' || $c[$i + 3]->text !== ']') {
            continue;
        }
        $key = trim($c[$i + 2]->text, '\'"');
        if ($key !== 'flash_msg') {
            continue;
        }
        $next = $c[$i + 4]->text ?? '';
        $prev = $c[$i - 1]->text ?? '';
        $prev2 = $c[$i - 2]->text ?? '';
        // Left of an assignment: a handler leaving a message.
        if (in_array($next, ['=', '.=', '??='], true) === true) {
            continue;
        }
        // First of a list written to: [$_SESSION['flash_msg'], ...] = ...
        if ($prev === '[' && $next === ',') {
            continue;
        }
        // Only asking whether one is waiting.
        if ($prev === '(' && in_array(strtolower($prev2), ['isset', 'empty'], true) === true) {
            continue;
        }

        return true;
    }

    return false;
}

$argvFiles = array_slice($argv, 1);
foreach ($argvFiles as $file) {
    $source = is_file($file) === true ? (string) file_get_contents($file) : '';
    $answer = 'none';
    try {
        $answer = sf_reads($source) === true ? 'reads' : 'none';
    } catch (Throwable $e) {
        $answer = 'broken';
    }
    echo $file . "\t" . $answer . "\n";
}
