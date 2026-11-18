#!/usr/bin/env python3
r"""
-------------------------------------------------------------------------------
 File:        tools/audit-checks/check_php86_compat.py
 Description: Refuses the PHP 8.6 (and late 8.5) deprecations that nothing else
              here can see, under web/ and tools/, and pins the two lines that
              keep argument values out of PHP 8.6's warning text.
 Package:     Portal\\Tools\\AuditChecks
 Author:      MWBM Partners Ltd (t/a MWservices)
 Copyright:   2026-present MWBM Partners Ltd (t/a MWservices) - All Rights Reserved
 Version:     1.0.0
-------------------------------------------------------------------------------

WHY THIS EXISTS
    PHP 8.6 turns a number of things into "Deprecated" notices: a function or
    class named `is` or `let`, a `return` inside `finally`, a value returned
    from a constructor, a three-argument `define()`, the constant
    SORT_LOCALE_STRING, `setAccessible()` and a handful of others. Each one
    writes a line into the error log EVERY TIME it runs, and the portal sends
    every warning's text to `tblErrors`. Three facts make a dedicated check
    necessary rather than "just run php -l":
      * `php -l` on 8.6 PRINTS the compile-time ones but EXITS 0, so a lint
        that judges by exit code (the pre-push hook does) is blind to them.
      * It does not report the run-time ones at all (`define()`'s third
        argument, SORT_LOCALE_STRING, `setAccessible()`).
      * The machines that block a push today run PHP 8.4 or 8.5, where lint
        prints nothing for any 8.6 rule. A fault can therefore be written,
        pushed and merged on every machine we own and surface only on a
        customer's 8.6.
    `check_no_deprecated_php_functions.py` covers deprecated FUNCTIONS only
    (`ReflectionFunction::isDeprecated()`); every rule below is about a
    declaration, a constant, a method or an argument, which it cannot ask.

RULES (each report reads `file:line RULE what to do`)
    R1  A name PHP 8.6 reserves: a class, interface, trait, enum or FUNCTION
        called `is` or `let`; a global `const is|let|_`; `define('is'|'let'|'_')`
        with a literal name; a top-level `function readonly`; a class constant
        called `namespace`; `use ... as is|let|_`; `class_alias(..., 'is'|'let')`.
        NOT reported, measured on 8.6.0RC4 to give no notice: a METHOD named
        `is`/`let`/`readonly` (`Router::is()` is one), a class constant or enum
        case with those names, a property, a variable.
    R2  `return` lexically inside a `finally { }` block (a nested function or
        closure body inside it is its own scope and is not reported).
    R3  `return <value>` or `yield` inside `__construct` / `__destruct`
        (a bare `return;` is fine and is not reported).
    R4  `__debugInfo()` declared with return type `?array` or `array|null`.
    R5  `define()` with three or more arguments.
    R6  The constants SORT_LOCALE_STRING and MB_ONIGURUMA_VERSION.
    R7  Deprecated METHODS by name after `->` or `?->`: setAccessible (8.5),
        get_charset, stmt_init, fgetcsv, fputcsv, setCsvControl, getCsvControl
        (8.6); and `new mysqli_stmt(` with exactly one argument.
    R8  A class that `implements SessionHandlerInterface` (and does not
        `extends SessionHandler`) but declares neither `validateId` nor
        `create_sid` (8.6 warns when it is registered).
    R9  `is_a()` / `is_subclass_of()` whose third argument is the literal
        `false` (deprecated in 8.6).
    R10 PIN, presence and order only (D-065): `web/_core/bootstrap.php` must
        hold a live (tokenised, so never a comment or a string)
        `ini_set('error_include_args', '0')` BEFORE its first database
        connection token, and `web/_install/index.php` must hold both
        `ini_set('error_include_args', '0')` and
        `ini_set('zend.exception_ignore_args', '1')` before ITS first
        connection token. The connection tokens are: `DbServer::connect(`,
        `new mysqli`, `mysqli_init(` / `mysqli_connect(` / `mysqli_real_connect(`,
        `->real_connect(`, and a CALL (not the declaration) of `installGetDb(`.
        Why: with `error_include_args` on (the 8.6 default is off, but the
        pin is the portal's own, and 8.6 hosts may set it), a warning's text
        carries the first characters of each argument, so a database password
        or a stored secret could reach `tblErrors`; `zend.exception_ignore_args`
        does NOT stop that. On 8.4/8.5 the setting does not exist and
        `ini_set()` returns false quietly, so the pin needs no version test.

HOW IT READS THE CODE
    With PHP's own tokeniser, never by searching text: this repository's
    comments quote old faults all the time (a text search finds the comment
    that records a fix). The PHP program below is deliberately plain PHP 8.3:
    the required "Static security checks" job uses the runner image's PHP,
    which is 8.3 today, so nothing from 8.4 or later may be used in it.
    Python only judges what it returns. A check that cannot run never passes
    (#646): no `php`, an empty answer, or no PHP file read is exit 2.

WHAT IT CANNOT SEE (left to the full suite being run on 8.6 with notices on)
    * An OBJECT passed to `http_build_query()`, `array_walk()` or
      `mb_convert_variables()` (a type question; no tokeniser answers it).
    * `ArrayIterator`'s deprecated sort methods: same names as `ArrayObject`'s,
      which are NOT deprecated, so a name rule would cry wolf.
    * `ReflectionMethod::invoke($object)` on a static method.
    * A name built at run time (`$f = 'is_a'; $f($a, $b, false);`,
      `define($name, ...)`, `class_alias($a, $b)`).
    * The `__isset` / `??` behaviour change.
    * R3/R2 inside code whose braces the tokeniser cannot pair (a file that
      does not parse): such a file is still read, and `php -l` judges it.
    * R8: a parent class of the user's own that implements the interface.
    * R10 proves the line is PRESENT and EARLIER, not that the code around it
      runs: `if (false) { ini_set(...); }` above the connection satisfies it.
      The behaviour is the 8.6 suite run printing any notice.

    Run `--self-test` to prove every rule still refuses its fault and stays
    quiet beside its neighbour.
"""

import json
import pathlib
import subprocess
import sys
import tempfile

REPO = pathlib.Path(__file__).resolve().parents[2]

# The two files whose ini_set() lines are pinned (R10). Relative to the base.
BOOTSTRAP = "web/_core/bootstrap.php"
INSTALLER = "web/_install/index.php"

# One PHP program; plain PHP 8.3 (no 8.4+ function or syntax). argv[1] is the
# base directory; it scans base/web and base/tools and also reads the two
# pinned files by name. It returns JSON {scanned, hits:[{file,line,rule,msg}]}.
PHP_SCAN = r"""
// ---- token helpers -------------------------------------------------------
function sigTokens(string $code): array {
    $out = [];
    foreach (token_get_all($code) as $t) {
        if (is_array($t)) {
            if (in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) { continue; }
            $out[] = ['i' => $t[0], 's' => $t[1], 'l' => $t[2]];
        } else {
            $out[] = ['i' => 0, 's' => $t, 'l' => 0];
        }
    }
    // single-character tokens carry no line; borrow the last known one
    $line = 1;
    foreach ($out as $k => $t) {
        if ($t['l'] > 0) { $line = $t['l'] + substr_count($t['s'], "\n"); $out[$k]['l'] = $t['l']; }
        else { $out[$k]['l'] = $line; }
    }
    return $out;
}
function isName(array $t): bool {
    return $t['i'] === T_STRING || $t['i'] === T_NAME_FULLY_QUALIFIED || $t['i'] === T_NAME_QUALIFIED;
}
function lastSeg(string $s): string {
    $p = strrpos($s, '\\');
    return strtolower($p === false ? $s : substr($s, $p + 1));
}
function isOpen(array $t): bool {
    return in_array($t['s'], ['(', '[', '{'], true) || in_array($t['i'], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES, T_ATTRIBUTE], true);
}
function isClose(array $t): bool {
    return in_array($t['s'], [')', ']', '}'], true);
}
// Arguments of the call whose '(' is at $open: list of token lists, and the
// index of the closing ')'. A trailing comma does not add an argument.
function callArgs(array $sig, int $open): array {
    $args = []; $cur = []; $depth = 0; $n = count($sig);
    for ($k = $open; $k < $n; $k++) {
        $t = $sig[$k];
        if (isOpen($t)) { $depth++; if ($depth === 1) { continue; } }
        elseif (isClose($t)) {
            $depth--;
            if ($depth === 0) { if (count($cur) > 0) { $args[] = $cur; } return [$args, $k]; }
        } elseif ($t['s'] === ',' && $depth === 1) { $args[] = $cur; $cur = []; continue; }
        $cur[] = $t;
    }
    return [$args, $n - 1];
}
function strLit(array $arg): ?string {
    if (count($arg) === 1 && $arg[0]['i'] === T_CONSTANT_ENCAPSED_STRING) {
        return strtolower(substr($arg[0]['s'], 1, -1));
    }
    return null;
}
// A real function CALL named $name at index $k (not a method, not a declaration).
function callAt(array $sig, int $k): bool {
    $n = count($sig);
    if ($k + 1 >= $n || $sig[$k + 1]['s'] !== '(') { return false; }
    if ($k > 0) {
        $p = $sig[$k - 1];
        if (in_array($p['i'], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) { return false; }
        if ($p['s'] === '&' && $k > 1 && $sig[$k - 2]['i'] === T_FUNCTION) { return false; }
    }
    return true;
}

$GLOBALS['HITS'] = [];
function hit(string $file, int $line, string $rule, string $msg): void {
    $GLOBALS['HITS'][] = ['file' => $file, 'line' => $line, 'rule' => $rule, 'msg' => $msg];
}

// ---- the per-file scan: R1-R9 -------------------------------------------
function scanFile(string $path, string $shown): void {
    $sig = sigTokens((string) file_get_contents($path));
    $n = count($sig);
    $stack = [];            // each: ['k' => class|func|finally|other, 'name' => string, 'method' => bool]
    $pending = null;        // class | func | finally, waiting for its '{'
    $pendName = ''; $pendMethod = false;
    $reservedDecl = ['is' => true, 'let' => true];
    $reservedConst = ['is' => true, 'let' => true, '_' => true];

    $inClassTop = function () use (&$stack): bool {
        return count($stack) > 0 && $stack[count($stack) - 1]['k'] === 'class';
    };

    for ($i = 0; $i < $n; $i++) {
        $t = $sig[$i];
        $prev = $i > 0 ? $sig[$i - 1] : null;
        $next = $i + 1 < $n ? $sig[$i + 1] : null;

        // --- brace context --------------------------------------------------
        if ($t['s'] === '{' && $t['i'] === 0) {
            if ($pending !== null) {
                $stack[] = ['k' => $pending, 'name' => $pendName, 'method' => $pendMethod];
                $pending = null;
            } else { $stack[] = ['k' => 'other', 'name' => '', 'method' => false]; }
            continue;
        }
        if ($t['i'] === T_CURLY_OPEN || $t['i'] === T_DOLLAR_OPEN_CURLY_BRACES) {
            $stack[] = ['k' => 'other', 'name' => '', 'method' => false];
            continue;
        }
        if ($t['s'] === '}' && $t['i'] === 0) { array_pop($stack); continue; }
        if ($t['s'] === ';' && $t['i'] === 0 && $pending !== null) { $pending = null; }

        // --- class-like declarations ---------------------------------------
        $isClassKw = in_array($t['i'], [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)
            && ($prev === null || $prev['i'] !== T_DOUBLE_COLON);
        if ($isClassKw === true) {
            $pending = 'class'; $pendName = ''; $pendMethod = false;
            if ($next !== null && $next['i'] === T_STRING && isset($reservedDecl[strtolower($next['s'])])) {
                hit($shown, $t['l'], 'R1', "a " . strtolower($t['s']) . " named '" . $next['s'] . "' is reserved in PHP 8.6; rename it");
            }
            // R8: a session handler written as a bare interface implementation.
            if ($t['i'] === T_CLASS) {
                $impl = false; $ext = false; $j = $i + 1;
                $mode = '';
                while ($j < $n && $sig[$j]['s'] !== '{') {
                    if ($sig[$j]['i'] === T_IMPLEMENTS) { $mode = 'i'; }
                    elseif ($sig[$j]['i'] === T_EXTENDS) { $mode = 'e'; }
                    elseif (isName($sig[$j])) {
                        $seg = lastSeg($sig[$j]['s']);
                        if ($mode === 'i' && $seg === 'sessionhandlerinterface') { $impl = true; }
                        if ($mode === 'e' && $seg === 'sessionhandler') { $ext = true; }
                    }
                    $j++;
                }
                if ($impl === true && $ext === false && $j < $n) {
                    $depth = 0; $has = false;
                    for ($k = $j; $k < $n; $k++) {
                        if (isOpen($sig[$k])) { $depth++; }
                        elseif (isClose($sig[$k])) { $depth--; if ($depth === 0) { break; } }
                        elseif ($sig[$k]['i'] === T_FUNCTION && $k + 1 < $n
                            && in_array(strtolower($sig[$k + 1]['s']), ['validateid', 'create_sid'], true)) { $has = true; }
                    }
                    if ($has === false) {
                        hit($shown, $t['l'], 'R8', 'a class implementing SessionHandlerInterface needs validateId() or create_sid(), or PHP 8.6 warns when it is registered');
                    }
                }
            }
            continue;
        }

        // --- functions and methods ----------------------------------------
        if ($t['i'] === T_FUNCTION) {
            $j = $i + 1;
            if ($j < $n && $sig[$j]['s'] === '&') { $j++; }
            $name = ($j < $n && $sig[$j]['s'] !== '(') ? $sig[$j] : null;
            $isUse = $prev !== null && ($prev['i'] === T_USE || $prev['s'] === ',');
            $isMethod = $inClassTop();
            $pending = 'func';
            $pendName = $name === null ? '' : strtolower($name['s']);
            $pendMethod = $isMethod;
            if ($name !== null && $isUse === false) {
                $lname = strtolower($name['s']);
                if ($isMethod === false && ($lname === 'is' || $lname === 'let' || $lname === 'readonly')) {
                    hit($shown, $t['l'], 'R1', "a function named '" . $name['s'] . "' is reserved in PHP 8.6; rename it (a METHOD of that name is fine)");
                }
                if ($lname === '__debuginfo') {
                    // parameters, then ':' and a return type up to '{' or ';'
                    $k = $j + 1;
                    if ($k < $n && $sig[$k]['s'] === '(') { [$a, $close] = callArgs($sig, $k); $k = $close + 1; }
                    if ($k < $n && $sig[$k]['s'] === ':') {
                        $ty = '';
                        for ($m = $k + 1; $m < $n && $sig[$m]['s'] !== '{' && $sig[$m]['s'] !== ';'; $m++) { $ty .= strtolower($sig[$m]['s']); }
                        if ($ty === '?array' || $ty === 'array|null' || $ty === 'null|array') {
                            hit($shown, $t['l'], 'R4', "__debugInfo() must return plain 'array', not '" . $ty . "' (deprecated in PHP 8.6)");
                        }
                    }
                }
            }
            continue;
        }
        if ($t['i'] === T_FINALLY) { $pending = 'finally'; $pendName = ''; $pendMethod = false; continue; }

        // --- R2 / R3: return and yield ------------------------------------
        if ($t['i'] === T_RETURN || $t['i'] === T_YIELD || $t['i'] === T_YIELD_FROM) {
            for ($k = count($stack) - 1; $k >= 0; $k--) {
                if ($stack[$k]['k'] === 'finally' && $t['i'] === T_RETURN) {
                    hit($shown, $t['l'], 'R2', "'return' inside 'finally' is deprecated in PHP 8.6; move it after the try statement");
                    break;
                }
                if ($stack[$k]['k'] === 'func') { break; }
            }
            // R3: nearest function scope is a constructor or destructor.
            for ($k = count($stack) - 1; $k >= 0; $k--) {
                if ($stack[$k]['k'] === 'func') {
                    if ($stack[$k]['method'] === true && in_array($stack[$k]['name'], ['__construct', '__destruct'], true)) {
                        $bare = $t['i'] === T_RETURN && $next !== null && $next['s'] === ';';
                        if ($bare === false) {
                            hit($shown, $t['l'], 'R3', "a value returned (or a yield) in " . $stack[$k]['name'] . "() is deprecated in PHP 8.6; a constructor returns nothing");
                        }
                    }
                    break;
                }
            }
            continue;
        }

        // --- const declarations (R1) --------------------------------------
        if ($t['i'] === T_CONST) {
            $classCtx = $inClassTop();
            $depth = 0;
            for ($k = $i + 1; $k < $n; $k++) {
                if (isOpen($sig[$k])) { $depth++; }
                elseif (isClose($sig[$k])) { $depth--; }
                elseif ($sig[$k]['s'] === ';' && $depth <= 0) { break; }
                elseif ($sig[$k]['s'] === '=' && $depth === 0) {
                    $nm = strtolower($sig[$k - 1]['s']);
                    if ($classCtx === true && $nm === 'namespace') {
                        hit($shown, $sig[$k - 1]['l'], 'R1', "a class constant named 'namespace' is reserved in PHP 8.6; rename it");
                    }
                    if ($classCtx === false && isset($reservedConst[$nm])) {
                        hit($shown, $sig[$k - 1]['l'], 'R1', "a global constant named '" . $sig[$k - 1]['s'] . "' is reserved in PHP 8.6; rename it");
                    }
                }
            }
            continue;
        }

        // --- use ... as is (R1) -------------------------------------------
        if ($t['i'] === T_USE && $inClassTop() === false && $next !== null && $next['s'] !== '(') {
            for ($k = $i + 1; $k < $n && $sig[$k]['s'] !== ';'; $k++) {
                if ($sig[$k]['i'] === T_AS && $k + 1 < $n && isset($reservedConst[strtolower($sig[$k + 1]['s'])])) {
                    hit($shown, $sig[$k + 1]['l'], 'R1', "an import alias '" . $sig[$k + 1]['s'] . "' is reserved in PHP 8.6; pick another alias");
                }
            }
            continue;
        }

        // --- R6: constants ------------------------------------------------
        if (isName($t) === true) {
            $bare = ltrim($t['s'], '\\');
            $up = strtoupper($bare);
            if (($up === 'SORT_LOCALE_STRING' || $up === 'MB_ONIGURUMA_VERSION')
                && $bare === $up
                && ($next === null || $next['s'] !== '(')
                && ($prev === null || in_array($prev['i'], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST, T_NEW], true) === false)) {
                hit($shown, $t['l'], 'R6', $up . ' is deprecated in PHP 8.6; do not use it');
            }
        }

        // --- calls --------------------------------------------------------
        if ($t['i'] === T_STRING || $t['i'] === T_NAME_FULLY_QUALIFIED) {
            $fn = strtolower(ltrim($t['s'], '\\'));
            if (callAt($sig, $i) === true) {
                if ($fn === 'define') {
                    [$a] = callArgs($sig, $i + 1);
                    if (count($a) >= 3) { hit($shown, $t['l'], 'R5', 'define() with a third argument is deprecated in PHP 8.6; pass only the name and value'); }
                    if (count($a) >= 1) {
                        $lit = strLit($a[0]);
                        if ($lit !== null && isset($reservedConst[$lit])) { hit($shown, $t['l'], 'R1', "define('" . $lit . "') names a constant that is reserved in PHP 8.6"); }
                    }
                } elseif ($fn === 'class_alias') {
                    [$a] = callArgs($sig, $i + 1);
                    if (count($a) >= 2) {
                        $lit = strLit($a[1]);
                        if ($lit !== null) {
                            $seg = lastSeg($lit);
                            if (isset($reservedDecl[$seg])) { hit($shown, $t['l'], 'R1', "class_alias() creating '" . $lit . "' names a class that is reserved in PHP 8.6"); }
                        }
                    }
                } elseif ($fn === 'is_a' || $fn === 'is_subclass_of') {
                    [$a] = callArgs($sig, $i + 1);
                    if (count($a) >= 3 && count($a[2]) === 1 && strtolower($a[2][0]['s']) === 'false') {
                        hit($shown, $t['l'], 'R9', $fn . '() with a literal false third argument is deprecated in PHP 8.6; drop it');
                    }
                }
            }
        }
        // R7: deprecated methods after -> or ?->
        if ($t['i'] === T_STRING && $prev !== null && ($prev['i'] === T_OBJECT_OPERATOR || $prev['i'] === T_NULLSAFE_OBJECT_OPERATOR)
            && $next !== null && $next['s'] === '(') {
            $m = strtolower($t['s']);
            if (in_array($m, ['setaccessible', 'get_charset', 'stmt_init', 'fgetcsv', 'fputcsv', 'setcsvcontrol', 'getcsvcontrol'], true)) {
                hit($shown, $t['l'], 'R7', '->' . $t['s'] . '() is deprecated (setAccessible since 8.5, the rest in 8.6); delete or replace the call');
            }
        }
        // R7: new mysqli_stmt($link) with exactly one argument
        if ($t['i'] === T_NEW && $next !== null && isName($next) && lastSeg($next['s']) === 'mysqli_stmt'
            && $i + 2 < $n && $sig[$i + 2]['s'] === '(') {
            [$a] = callArgs($sig, $i + 2);
            if (count($a) === 1) { hit($shown, $t['l'], 'R7', 'new mysqli_stmt() with one argument is deprecated in PHP 8.6; pass the query too or use $mysqli->prepare()'); }
        }
    }
}

// ---- R10: the pinned ini_set lines --------------------------------------
function connectionIndex(array $sig): int {
    $n = count($sig);
    for ($i = 0; $i < $n; $i++) {
        $t = $sig[$i];
        if (isName($t) === true) {
            $seg = lastSeg($t['s']);
            if ($seg === 'dbserver' && $i + 3 < $n && $sig[$i + 1]['i'] === T_DOUBLE_COLON
                && strtolower($sig[$i + 2]['s']) === 'connect' && $sig[$i + 3]['s'] === '(') { return $i; }
            if (in_array($seg, ['mysqli_init', 'mysqli_connect', 'mysqli_real_connect', 'installgetdb'], true) && callAt($sig, $i) === true) { return $i; }
        }
        if ($t['i'] === T_NEW && $i + 1 < $n && isName($sig[$i + 1]) && lastSeg($sig[$i + 1]['s']) === 'mysqli') { return $i; }
        if ($t['i'] === T_OBJECT_OPERATOR && $i + 2 < $n && strtolower($sig[$i + 1]['s']) === 'real_connect' && $sig[$i + 2]['s'] === '(') { return $i; }
    }
    return -1;
}
function iniSetIndex(array $sig, string $key, array $values): int {
    $n = count($sig);
    for ($i = 0; $i < $n; $i++) {
        if ($sig[$i]['i'] === T_STRING && strtolower($sig[$i]['s']) === 'ini_set' && callAt($sig, $i) === true) {
            [$a] = callArgs($sig, $i + 1);
            if (count($a) === 2 && strLit($a[0]) === $key) {
                $v = $a[1];
                if (count($v) === 1 && ($v[0]['i'] === T_CONSTANT_ENCAPSED_STRING || $v[0]['i'] === T_LNUMBER)) {
                    $val = $v[0]['i'] === T_LNUMBER ? $v[0]['s'] : substr($v[0]['s'], 1, -1);
                    if (in_array($val, $values, true)) { return $i; }
                }
            }
        }
    }
    return -1;
}
function checkPin(string $base, string $rel, array $need): void {
    $path = $base . '/' . $rel;
    if (is_file($path) === false) { hit($rel, 0, 'R10', 'the pinned file is missing, so its ini_set lines cannot be checked'); return; }
    $sig = sigTokens((string) file_get_contents($path));
    $conn = connectionIndex($sig);
    foreach ($need as $key => $values) {
        $idx = iniSetIndex($sig, $key, $values);
        if ($idx < 0) {
            hit($rel, 0, 'R10', "no live ini_set('" . $key . "', '" . $values[0] . "') (a comment or string does not count)");
        } elseif ($conn >= 0 && $idx > $conn) {
            hit($rel, $sig[$idx]['l'], 'R10', "ini_set('" . $key . "') comes AFTER the first database connection (line " . $sig[$conn]['l'] . "); it must come before");
        }
    }
    if ($conn < 0) { hit($rel, 0, 'R10', 'no database connection token found, so the order cannot be judged; update the connection list in this check'); }
}

$base = rtrim($argv[1], '/');
$scanned = 0;
foreach (['web', 'tools'] as $sub) {
    $root = $base . '/' . $sub;
    if (is_dir($root) === false) { continue; }
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() === false || strtolower($f->getExtension()) !== 'php') { continue; }
        $scanned++;
        $shown = substr($f->getPathname(), strlen($base) + 1);
        scanFile($f->getPathname(), $shown);
    }
}
if ($scanned > 0) {
    checkPin($base, $argv[2], ['error_include_args' => ['0']]);
    checkPin($base, $argv[3], ['error_include_args' => ['0'], 'zend.exception_ignore_args' => ['1']]);
}
echo json_encode(['scanned' => $scanned, 'hits' => $GLOBALS['HITS']]);
"""


class ScanFailed(Exception):
    """The tokeniser could not answer, so nothing was checked."""


def scan(base, program=PHP_SCAN):
    try:
        proc = subprocess.run(
            ["php", "-r", program, "--", str(base), BOOTSTRAP, INSTALLER],
            capture_output=True, text=True, timeout=300,
        )
    except FileNotFoundError:
        raise ScanFailed("php is not on PATH")
    except subprocess.TimeoutExpired:
        raise ScanFailed("the tokeniser did not finish within 300 seconds")
    if proc.returncode != 0 or proc.stdout.strip() == "":
        said = proc.stderr.strip().splitlines()[0] if proc.stderr.strip() != "" else "nothing"
        raise ScanFailed("the tokeniser produced no answer (php said: %s)" % said)
    try:
        return json.loads(proc.stdout)
    except ValueError:
        raise ScanFailed("the tokeniser's answer was not JSON")


def run(base, program=PHP_SCAN, quiet=False):
    """Returns (exit code, set of rule ids reported, files read)."""
    say = (lambda *a: None) if quiet is True else print
    if (pathlib.Path(base) / "web").is_dir() is False and (pathlib.Path(base) / "tools").is_dir() is False:
        say("FAIL: neither web/ nor tools/ exists under %s, so nothing was checked." % base)
        return 2, set(), 0
    try:
        data = scan(base, program)
    except ScanFailed as e:
        say("FAIL: %s. A check that cannot run must never report success (#646)." % e)
        return 2, set(), 0
    if data["scanned"] == 0:
        say("FAIL: no PHP file was read, so this check proved nothing.")
        return 2, set(), 0
    hits = data["hits"]
    rules = {h["rule"] for h in hits}
    if len(hits) == 0:
        say("✓ no PHP 8.6 compatibility fault (%d PHP files read, rules R1-R10)" % data["scanned"])
        return 0, rules, data["scanned"]
    say("✗ %d PHP 8.6 compatibility fault(s) (%d PHP files read):" % (len(hits), data["scanned"]))
    for h in sorted(hits, key=lambda h: (h["file"], h["line"], h["rule"])):
        say("    %s:%d  %s  %s" % (h["file"], h["line"], h["rule"], h["msg"]))
    say("")
    say("  Each of these prints a 'Deprecated' line into the error log on PHP 8.6, and")
    say("  `php -l` exits 0 on them, so only this check stops them reaching a customer.")
    return 1, rules, data["scanned"]


# A minimal bootstrap and installer that satisfy R10, used as the neighbours
# of every plant so that a case fails ONLY for the rule it is about.
GOOD_BOOTSTRAP = "<?php\nini_set('error_include_args', '0');\n$m = \\Portal\\Core\\DbServer::connect(1);\n"
GOOD_INSTALLER = (
    "<?php\nini_set('zend.exception_ignore_args', '1');\nini_set('error_include_args', '0');\n"
    "function installGetDb() { return \\Portal\\Core\\DbServer::connect(1); }\n$d = installGetDb();\n"
)

# (name, {relative file: body}, rule it must report, or None for must-stay-green)
# The pinned totals below are asserted, so deleting a case cannot go unnoticed.
CASES = [
    # R1
    ("R1 function is()",              {"web/a.php": "<?php function is($x) { return $x; }"}, "R1"),
    ("R1 function let() namespaced",  {"web/a.php": "<?php namespace A { function Let() {} }"}, "R1"),
    ("R1 class is",                   {"web/a.php": "<?php class Is {}"}, "R1"),
    ("R1 enum let",                   {"web/a.php": "<?php enum Let { case A; }"}, "R1"),
    ("R1 global const _",             {"web/a.php": "<?php const _ = 1;"}, "R1"),
    ("R1 define('is')",               {"web/a.php": "<?php define('is', 1);"}, "R1"),
    ("R1 function readonly",          {"web/a.php": "<?php function readonly() {}"}, "R1"),
    ("R1 class const namespace",      {"web/a.php": "<?php class A { const namespace = 1; }"}, "R1"),
    ("R1 use as is",                  {"web/a.php": "<?php use Foo\\Bar as is;"}, "R1"),
    ("R1 class_alias to let",         {"web/a.php": "<?php class_alias('Foo', 'Ns\\let');"}, "R1"),
    ("R1 ok: method is() (Router::is)", {"web/a.php": "<?php class Router { public static function is(string $p): bool { return true; } public function let() {} public function readonly() {} }"}, None),
    ("R1 ok: const is in a class",    {"web/a.php": "<?php class A { const is = 1; const let = 2; }"}, None),
    ("R1 ok: enum case is",           {"web/a.php": "<?php enum E { case is; case let; }"}, None),
    ("R1 ok: calls and variables",    {"web/a.php": "<?php $is = 1; $let = 2; Router::is('x'); $r->is(); echo A::is;"}, None),
    ("R1 ok: the word in a comment",  {"web/a.php": "<?php // function is() {}\n/* class let {} */ $x = 'function is() {}';"}, None),
    ("R1 ok: use as another alias",   {"web/a.php": "<?php use Foo\\Bar as Baz;"}, None),
    ("R1 ok: trait method alias is",  {"web/a.php": "<?php class A { use T { go as is; } }"}, None),
    ("R1 ok: SomeClass::class",       {"web/a.php": "<?php $c = Foo::class; $d = Bar::class;"}, None),
    # R2
    ("R2 return in finally",          {"web/a.php": "<?php function f() { try { g(); } finally { return 1; } }"}, "R2"),
    ("R2 bare return in finally",     {"web/a.php": "<?php function f() { try { g(); } finally { cleanup(); return; } }"}, "R2"),
    ("R2 ok: return in try, finally after", {"web/a.php": "<?php function f() { try { return g(); } finally { cleanup(); } }"}, None),
    ("R2 ok: return in a closure inside finally", {"web/a.php": "<?php function f() { try { g(); } finally { $h = function () { return 1; }; $h(); } }"}, None),
    ("R2 ok: return in a method of an anonymous class in finally", {"web/a.php": "<?php function f() { try { g(); } finally { $o = new class { function m() { return 2; } }; } }"}, None),
    # R3
    ("R3 return 5 in __construct",    {"web/a.php": "<?php class A { function __construct() { return 5; } }"}, "R3"),
    ("R3 yield in __destruct",        {"web/a.php": "<?php class A { function __destruct() { yield 1; } }"}, "R3"),
    ("R3 return inside an if in __construct", {"web/a.php": "<?php class A { function __construct($x) { if ($x) { return $x; } } }"}, "R3"),
    ("R3 ok: return; in __construct", {"web/a.php": "<?php class A { function __construct($x) { if ($x) { return; } $this->x = 1; } }"}, None),
    ("R3 ok: closure in __construct returns", {"web/a.php": "<?php class A { function __construct() { $this->f = function () { return 5; }; } }"}, None),
    ("R3 ok: ordinary method returns", {"web/a.php": "<?php class A { function build() { return 5; } function __toString(): string { return 'x'; } }"}, None),
    # R4
    ("R4 ?array __debugInfo",         {"web/a.php": "<?php class A { public function __debugInfo(): ?array { return []; } }"}, "R4"),
    ("R4 array|null __debugInfo",     {"web/a.php": "<?php class A { public function __debugInfo(): array|null { return []; } }"}, "R4"),
    ("R4 ok: array __debugInfo",      {"web/a.php": "<?php class A { public function __debugInfo(): array { return []; } }"}, None),
    ("R4 ok: ?array on another method", {"web/a.php": "<?php class A { public function info(): ?array { return null; } }"}, None),
    # R5
    ("R5 define three arguments",     {"web/a.php": "<?php define('X', 1, true);"}, "R5"),
    ("R5 ok: define two arguments",   {"web/a.php": "<?php define('X', 1); define('Y', [1, 2, 3]);"}, None),
    ("R5 ok: a method called define", {"web/a.php": "<?php $o->define('X', 1, true); A::define('X', 1, true);"}, None),
    # R6
    ("R6 SORT_LOCALE_STRING",         {"web/a.php": "<?php sort($a, SORT_LOCALE_STRING);"}, "R6"),
    ("R6 MB_ONIGURUMA_VERSION",       {"web/a.php": "<?php echo \\MB_ONIGURUMA_VERSION;"}, "R6"),
    ("R6 ok: SORT_STRING",            {"web/a.php": "<?php sort($a, SORT_STRING); sort($a, SORT_NATURAL);"}, None),
    ("R6 ok: in a comment and a string", {"web/a.php": "<?php // SORT_LOCALE_STRING\n$s = 'SORT_LOCALE_STRING';"}, None),
    ("R6 ok: class constant of that name", {"web/a.php": "<?php echo Foo::SORT_LOCALE_STRING;"}, None),
    # R7
    ("R7 setAccessible call",         {"web/a.php": "<?php $m = new ReflectionMethod('A', 'b'); $m->setAccessible(true);"}, "R7"),
    ("R7 nullsafe fgetcsv",           {"web/a.php": "<?php $row = $file?->fgetcsv();"}, "R7"),
    ("R7 get_charset",                {"web/a.php": "<?php $c = $db->get_charset();"}, "R7"),
    ("R7 new mysqli_stmt one argument", {"web/a.php": "<?php $s = new mysqli_stmt($link);"}, "R7"),
    ("R7 ok: setAccessible in a comment and a string", {"web/a.php": "<?php // $m->setAccessible(true);\n$s = '->setAccessible(true)';"}, None),
    ("R7 ok: a function declaration named setAccessible", {"web/a.php": "<?php class A { function setAccessible($b) {} }"}, None),
    ("R7 ok: new mysqli_stmt two arguments", {"web/a.php": "<?php $s = new mysqli_stmt($link, 'SELECT 1');"}, None),
    ("R7 ok: another method",         {"web/a.php": "<?php $m->invoke($o); $f->fgets();"}, None),
    # R8
    ("R8 bare SessionHandlerInterface", {"web/a.php": "<?php class H implements SessionHandlerInterface { function open($p, $n): bool { return true; } function close(): bool { return true; } function read($i): string|false { return ''; } function write($i, $d): bool { return true; } function destroy($i): bool { return true; } function gc($m): int|false { return 0; } }"}, "R8"),
    ("R8 ok: extends SessionHandler",   {"web/a.php": "<?php class H extends SessionHandler { function read($i): string|false { return ''; } }"}, None),
    ("R8 ok: implements with validateId", {"web/a.php": "<?php class H implements SessionHandlerInterface { function read($i): string|false { return ''; } function validateId($i): bool { return true; } }"}, None),
    ("R8 ok: implements with create_sid", {"web/a.php": "<?php class H implements \\SessionHandlerInterface { function create_sid(): string { return 'x'; } }"}, None),
    ("R8 ok: an unrelated interface",   {"web/a.php": "<?php class H implements Countable { function count(): int { return 0; } }"}, None),
    # R9
    ("R9 is_a third argument false",  {"web/a.php": "<?php if (is_a($x, 'Foo', false)) { }"}, "R9"),
    ("R9 is_subclass_of false",       {"web/a.php": "<?php is_subclass_of($x, 'Foo', FALSE);"}, "R9"),
    ("R9 ok: is_a with true or two arguments", {"web/a.php": "<?php is_a($x, 'Foo', true); is_a($x, 'Foo'); is_subclass_of($x, 'Foo');"}, None),
    ("R9 ok: a method named is_a",    {"web/a.php": "<?php $o->is_a($x, 'Foo', false);"}, None),
    # R10
    ("R10 bootstrap line deleted",    {BOOTSTRAP: "<?php\n$m = \\Portal\\Core\\DbServer::connect(1);\n"}, "R10"),
    ("R10 bootstrap line only in a comment", {BOOTSTRAP: "<?php\n// ini_set('error_include_args', '0');\n$m = \\Portal\\Core\\DbServer::connect(1);\n"}, "R10"),
    ("R10 bootstrap line only in a string", {BOOTSTRAP: "<?php\n$s = \"ini_set('error_include_args', '0');\";\n$m = \\Portal\\Core\\DbServer::connect(1);\n"}, "R10"),
    ("R10 bootstrap line after the connection", {BOOTSTRAP: "<?php\n$m = \\Portal\\Core\\DbServer::connect(1);\nini_set('error_include_args', '0');\n"}, "R10"),
    ("R10 bootstrap wrong value",     {BOOTSTRAP: "<?php\nini_set('error_include_args', '1');\n$m = \\Portal\\Core\\DbServer::connect(1);\n"}, "R10"),
    ("R10 installer lacks exception_ignore_args", {INSTALLER: "<?php\nini_set('error_include_args', '0');\n$d = installGetDb();\n"}, "R10"),
    ("R10 installer lacks error_include_args", {INSTALLER: "<?php\nini_set('zend.exception_ignore_args', '1');\n$d = installGetDb();\n"}, "R10"),
    ("R10 installer lines after first new mysqli", {INSTALLER: "<?php\n$c = new mysqli('h', 'u', 'p');\nini_set('zend.exception_ignore_args', '1');\nini_set('error_include_args', '0');\n"}, "R10"),
    ("R10 installer lines after first installGetDb call", {INSTALLER: "<?php\nfunction installGetDb() { return null; }\n$d = installGetDb();\nini_set('zend.exception_ignore_args', '1');\nini_set('error_include_args', '0');\n"}, "R10"),
    ("R10 ok: both pinned files correct", {}, None),
    ("R10 installer lines after a connection inside installGetDb()", {INSTALLER: "<?php\nfunction installGetDb() { return \\Portal\\Core\\DbServer::connect(1); }\nini_set('zend.exception_ignore_args', '1');\nini_set('error_include_args', '0');\n"}, "R10"),
]


# The pinned totals. The last R10 case is a REFUSE on purpose: the
# installGetDb() declaration holds a DbServer::connect( token, which counts as
# a connection, so lines placed after it are late.
PINNED_REFUSE = 37
PINNED_GREEN = 32
# Plus the exit-2 behaviours, counted separately: empty tree, missing tree,
# a PHP program that prints nothing.
PINNED_EXIT2 = 3


def _write_tree(base, files):
    for rel, body in files.items():
        p = pathlib.Path(base) / rel
        p.parent.mkdir(parents=True, exist_ok=True)
        p.write_text(body)


def selftest() -> int:
    refuse = green = failures = 0
    with tempfile.TemporaryDirectory() as tmp:
        for idx, (name, files, rule) in enumerate(CASES):
            base = pathlib.Path(tmp) / ("c%d" % idx)
            tree = {BOOTSTRAP: GOOD_BOOTSTRAP, INSTALLER: GOOD_INSTALLER}
            tree.update(files)
            _write_tree(base, tree)
            code, rules, _ = run(base, quiet=True)
            if rule is None:
                green += 1
                ok = code == 0
                want = "exit 0, no rule"
            else:
                refuse += 1
                # The plant must fail for ITS rule and for no other.
                ok = code == 1 and rules == {rule}
                want = "exit 1, rule %s only" % rule
            failures += 0 if ok else 1
            print("%s %-62s %s%s" % ("✓" if ok else "✗", name, want, "" if ok else " (got exit %d, rules %s)" % (code, sorted(rules))))

        exit2 = 0
        # Nothing to read, a missing tree, and a tokeniser that answers nothing.
        for name, make, program in [
            ("an empty tree", lambda b: b.mkdir(), PHP_SCAN),
            ("a missing tree", lambda b: None, PHP_SCAN),
            ("a tokeniser that prints nothing", lambda b: _write_tree(b, {BOOTSTRAP: GOOD_BOOTSTRAP, INSTALLER: GOOD_INSTALLER}), "// prints nothing"),
        ]:
            base = pathlib.Path(tmp) / ("x%d" % exit2)
            make(base)
            code, _, _ = run(base, program=program, quiet=True)
            exit2 += 1
            ok = code == 2
            failures += 0 if ok else 1
            print("%s %-62s exit 2%s" % ("✓" if ok else "✗", name, "" if ok else " (got %d)" % code))

    # The totals are written as literals and asserted, so a deleted case
    # cannot leave the self-test quietly weaker.
    for label, got, want in [("refuse cases", refuse, PINNED_REFUSE), ("green cases", green, PINNED_GREEN), ("exit-2 cases", exit2, PINNED_EXIT2)]:
        ok = got == want
        failures += 0 if ok else 1
        print("%s pinned total of %s: %d (expected %d)" % ("✓" if ok else "✗", label, got, want))
    print()
    if failures == 0:
        print("✓ self-test: all %d cases behaved as expected" % (refuse + green + exit2))
        return 0
    print("✗ self-test: %d check(s) did not behave as expected" % failures)
    return 1


if __name__ == "__main__":
    if "--self-test" in sys.argv:
        sys.exit(selftest())
    sys.exit(run(REPO)[0])
