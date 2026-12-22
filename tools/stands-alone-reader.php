<?php
// Path: tools/stands-alone-reader.php
/**
 * -----------------------------------------------------------------------------
 * The shared reader for "this library reaches for nothing outside itself" 🧱
 * -----------------------------------------------------------------------------
 * Two libraries under `web/_core/` are written so that they can be lifted out
 * and used in other applications: the mail library (`maillib/`) and the
 * connections libraries (`connections/` and `ukgov/`). Each has its own
 * stand-alone check, and each check is a short file that hands this reader its
 * OWN list of what the library may use. The reading is done once, here, so the
 * checks cannot drift apart (a copy of 561 lines would be fixed in one and
 * forgotten in the other).
 *
 *   tools/maillib/tests/stands-alone.php   the mail library
 *   tools/ukgov/tests/stands-alone.php     the connections and UK-services libraries
 *
 * HOW IT READS: PHP'S OWN TOKENS, AND AN ALLOW-LIST. PHP can cut a file into
 * its "tokens" (each name, string, variable and symbol) without running it.
 * This reader reads those, so a comment is exactly a comment and a string is
 * exactly a string. And it does not hunt for a list of bad words. It demands
 * that EVERYTHING the library names is accounted for:
 *   - every function it calls is on that library's list (`allowedFunctions`);
 *   - every class it names is the library's own, or on `allowedClasses`;
 *   - every other bare name is a type, or a constant PHP itself defines;
 *   - and nothing is reached by a name worked out while the program runs:
 *     no call through a variable (`$f()`), no `new $class`, no `$class::x`,
 *     no `$object->$name`, no `$$name`, and a function that takes a callback
 *     (`array_map` and the like) must be given a closure written on the spot.
 * With those four held, a name built up from pieces of text has nothing to be
 * handed to, which is what makes the list of functions mean something.
 *
 * WHAT STAYS SHARED, AND WHAT EACH LIBRARY CHOOSES. Shared (below): the rules,
 * the words that are only types, the request variables, and `SA_NEVER_ALLOW`,
 * the functions no library may ever be given because each is a way round the
 * whole check. Chosen by each check (its `$config`): the folders to read, the
 * namespaces that count as "own", the one loader file allowed a `require`, and
 * the lists of functions, classes and callback-taking functions.
 *
 * WHAT IT STILL CANNOT SEE (said so that a pass is not read as more):
 *   - It does not follow what a value IS. If a library is allowed
 *     `file_get_contents` it cannot stop that reading a file whose path it was
 *     handed, or built; and it allows `require $file;` once, in a loader,
 *     without proving how the loader arrives at `$file`.
 *   - It trusts the lists it is given. The functions that must never be added
 *     are in `SA_NEVER_ALLOW`, and a check fails if one of them is on a list.
 *   - It checks what is written, not what an object handed in by the
 *     application does.
 *
 * IT PROVES ITSELF FIRST. Before the real scan it reads the planted files of
 * the check's fixtures folder: each `planted_<rule>--<what>.php` must set off
 * that rule, `clean.php` must set off none, and every rule must have a planted
 * file. If that fails, the check fails, whatever the library holds. Those
 * files quote what the check hunts for on purpose and are never run.
 *
 * `$config` (the array every check passes to `standsAloneMain()`):
 *   label             words for messages, e.g. "mail library"
 *   roots             the folders to read (every file under each is read)
 *   loaders           the files allowed ONE `require $file;` (the autoloaders)
 *   namespaces        own namespace => the folder holding its classes (one file per class)
 *   proofNamespaces   (optional) the same, for judging the planted files; default: namespaces
 *   allowedFunctions  lower-case names of PHP functions the library may call
 *   takesACallback    those among them whose first argument is a callback
 *   allowedClasses    classes of PHP itself the library may name
 *   fixtures          the folder of planted files
 *   hint              the sentence printed after findings: what to hand in instead
 *
 * Exit code (from standsAloneMain): 0 only when the check proved itself AND found nothing.
 *
 * @package   MWBM\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

/**
 * Never to be allowed, whatever the reason given: each is a way round this
 * whole check, or a way to reach the application or the machine.
 */
const SA_NEVER_ALLOW = [
    // call or name something by text
    'call_user_func', 'call_user_func_array', 'forward_static_call', 'forward_static_call_array', 'func_get_arg',
    'func_get_args', 'constant', 'define', 'defined', 'class_exists', 'get_defined_vars', 'extract', 'compact',
    'create_function', 'assert', 'unserialize', 'register_shutdown_function', 'ob_start',
    // the environment, the request and the response
    'getenv', 'putenv', 'ini_set', 'header', 'headers_sent', 'setcookie', 'session_start', 'error_log',
    'trigger_error', 'syslog', 'php_sapi_name', 'get_included_files',
    // writing files, and other ways to the network or the machine
    'file_put_contents', 'fopen', 'unlink', 'mkdir', 'rename', 'copy', 'tempnam', 'tmpfile', 'mail', 'exec',
    'shell_exec', 'system', 'passthru', 'proc_open', 'popen', 'fsockopen', 'pfsockopen', 'curl_init',
    'curl_exec', 'mysqli_connect', 'stream_socket_server', 'dl',
];

/** Words that stand where a class name could, and name no class. */
const SA_TYPE_WORDS = [
    'int', 'string', 'bool', 'float', 'array', 'mixed', 'void', 'never', 'null', 'true', 'false', 'callable',
    'iterable', 'object', 'self', 'static', 'parent',
];

/** Variables that hold the request, the session, the environment or every global. */
const SA_REQUEST_VARIABLES = ['$_SERVER', '$_GET', '$_POST', '$_COOKIE', '$_SESSION', '$_ENV', '$_FILES', '$_REQUEST', '$GLOBALS'];

/** Every rule, with what it means. Each must have a planted file that sets it off. */
const SA_RULES = [
    'function-not-allowed' => 'a call to a function that is not on the list of allowed functions',
    'class-not-allowed' => "a class that is neither the library's own nor on the list of allowed classes",
    'unknown-name' => 'a bare name that is not a type, a class of the library or a constant PHP itself defines',
    'call-by-variable' => 'a call through a variable, which can hold the NAME of any function',
    'class-by-variable' => 'a class or member reached through a variable or a built-up name',
    'variable-by-name' => 'a variable reached by a built-up name ($$name)',
    'callback-not-a-closure' => 'a function that takes a callback, given something other than a closure written on the spot',
    'request-variable' => 'a variable holding the request, the session, the environment or every global',
    'settings-variable' => 'the $SETTINGS of an application',
    'global-keyword' => 'the global keyword',
    'eval' => 'eval, or a command in backticks',
    'include' => 'a file loaded from anywhere but the one line in autoload.php',
    'output' => 'echo, print, text outside PHP tags, or exit',
    'outside-namespace' => 'something declared or imported outside the library\'s own namespace',
    'name-in-a-string' => "a piece of text naming something of an application (Portal\\, PORTAL_ or mysqli)",
    'stray-file' => 'a file that is not PHP (the library folder holds only PHP)',
];


/**
 * Run a whole stand-alone check. The caller's file builds `$config` (see above)
 * and returns this function's answer as its exit code.
 *
 * @param array<string,mixed> $config
 * @param list<string>        $arguments The command-line words after the script's name.
 */
function standsAloneMain(array $config, array $arguments): int
{
    $list = false;
    foreach ($arguments as $argument) {
        if ($argument === '--list') {
            $list = true;
        } else {
            fwrite(STDERR, "usage: php stands-alone.php [--root=FOLDER] [--list]\n");
            return 1;
        }
    }

    // The planted files are judged against the real library's classes even when a
    // test points the scan at another folder (`proofNamespaces`).
    $proof = $config;
    $proof['namespaces'] = $config['proofNamespaces'] ?? $config['namespaces'];
    $problems = saProveTheCheck($proof, (string) $config['fixtures']);
    if ($problems !== []) {
        echo "The check failed its own proof, so its answer about the library cannot be trusted:\n";
        foreach ($problems as $problem) {
            echo "  - $problem\n";
        }
        return 1;
    }
    echo 'The check proved itself: each of its ' . count(SA_RULES) . " rules fires on a planted file, every planted file is caught, and clean.php sets off none.\n";

    $total = 0;
    $called = [];
    $read = 0;
    $phpCount = 0;
    foreach ($config['roots'] as $root) {
        $files = saFilesUnder($root);
        $php = array_filter($files, static fn (string $file): bool => substr($file, -4) === '.php');
        if ($php === []) {
            echo "No PHP files were found under $root. Nothing was checked, and that is a failure, not a pass.\n";
            return 1;
        }
        $read += count($files);
        $phpCount += count($php);
        foreach ($files as $file) {
            foreach (saFindingsIn($file, $config, $called) as [$rule, $line, $what]) {
                $total++;
                echo '  ' . substr($file, strlen($root) + 1) . ":$line: [$rule] $what\n";
            }
        }
    }
    if ($list === true) {
        ksort($called);
        echo 'Functions the library calls (' . count($called) . '): ' . implode(' ', array_keys($called)) . "\n";
    }
    echo "Read $read files under " . implode(', ', $config['roots']) . " ($phpCount PHP). Findings: $total.\n";
    if ($total > 0) {
        echo 'The ' . $config['label'] . " reaches for something outside itself. Hand it in through the library's own\n";
        echo $config['hint'] . "\n";
    }
    echo "the check reached its end\n";
    return $total === 0 ? 0 : 1;
}

/**
 * The file a class of the library lives in: its namespace's folder, then the
 * rest of the name as a path.
 *
 * @param array<string,mixed> $config
 */
function saFileOfOwnClass(string $full, array $config): string
{
    foreach ($config['namespaces'] as $own => $folder) {
        if (strncmp($full, $own . '\\', strlen($own) + 1) === 0) {
            return $folder . '/' . str_replace('\\', '/', substr($full, strlen($own) + 1)) . '.php';
        }
    }
    return '';
}

/**
 * Run the check over its planted files. Returns what is wrong with the check itself.
 *
 * @return list<string>
 */
function saProveTheCheck(array $config, string $fixtures): array
{
    $problems = [];
    foreach (array_intersect($config['allowedFunctions'], SA_NEVER_ALLOW) as $function) {
        $problems[] = "$function() is on the list of allowed functions, and it is one of those that must never be";
    }
    if (is_dir($fixtures) !== true) {
        return ["the planted files are missing: $fixtures"];
    }
    $proved = [];
    $called = [];
    foreach (saFilesUnder($fixtures) as $file) {
        $name = basename($file);
        $hit = array_unique(array_column(saFindingsIn($file, $config, $called), 0));
        if ($name === 'clean.php') {
            if ($hit !== []) {
                $problems[] = 'clean.php set off [' . implode(', ', $hit) . '] though it holds nothing forbidden';
            }
            continue;
        }
        if (preg_match('/\Aplanted_([a-z-]+?)(?:--[a-z0-9-]+)?\.[a-z]+\z/', $name, $found) !== 1 || isset(SA_RULES[$found[1]]) !== true) {
            $problems[] = "$name is neither clean.php nor a planted_<rule>--<what> file for a rule that exists";
            continue;
        }
        $proved[$found[1]] = true;
        if (in_array($found[1], $hit, true) !== true) {
            $problems[] = "$name did NOT set off the rule \"{$found[1]}\" (it set off [" . implode(', ', $hit) . '])';
        }
    }
    foreach (array_keys(SA_RULES) as $rule) {
        if (isset($proved[$rule]) !== true) {
            $problems[] = "no planted file proves the rule \"$rule\"";
        }
    }
    if (is_file($fixtures . '/clean.php') !== true) {
        $problems[] = 'clean.php is missing, so nothing shows the check can stay quiet';
    }
    return $problems;
}

/**
 * Every file under a folder, sorted.
 *
 * @return list<string>
 */
function saFilesUnder(string $folder): array
{
    $files = [];
    if (is_dir($folder) === true) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() === true) {
                $files[] = $file->getPathname();
            }
        }
    }
    sort($files);
    return $files;
}

/**
 * Everything one file reaches for that it may not.
 *
 * @param array<string,mixed> $config  The check's settings (see standsAloneMain()).
 * @param array<string,true> $called  Filled with every function the file calls, allowed or not.
 *
 * @return list<array{0:string,1:int,2:string}> Each finding as [rule, line, what was found].
 */
function saFindingsIn(string $file, array $config, array &$called): array
{
    if (substr($file, -4) !== '.php') {
        return [['stray-file', 0, 'only PHP files belong in the library folder']];
    }
    // The pieces that carry no meaning are dropped; what is left is the program.
    $tokens = [];
    foreach (PhpToken::tokenize((string) file_get_contents($file)) as $token) {
        if (in_array($token->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true) !== true) {
            $tokens[] = $token;
        }
    }
    $found = [];
    $add = static function (string $rule, PhpToken $at, string $what = '') use (&$found): void {
        $found[] = [$rule, $at->line, $what === '' ? $at->text : $what];
    };
    $isLoader = in_array($file, $config['loaders'], true);
    $constants = get_defined_constants(true);
    unset($constants['user']);
    $builtIn = array_merge(...array_values($constants));

    $namespace = '';
    $imports = [];     // the short name a file uses => the full name it stands for
    $inConstant = false;
    $count = count($tokens);
    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        $before = $tokens[$i - 1] ?? null;
        $after = $tokens[$i + 1] ?? null;
        $text = $token->text;

        if ($token->id === T_CONST) {
            $inConstant = true;
        } elseif ($text === ';') {
            $inConstant = false;
        }

        switch ($token->id) {
            case T_INLINE_HTML:
            case T_CLOSE_TAG:
            case T_ECHO:
            case T_PRINT:
            case T_EXIT:
            case T_HALT_COMPILER:
                $add('output', $token);
                continue 2;
            case T_GLOBAL:
                $add('global-keyword', $token);
                continue 2;
            case T_EVAL:
                $add('eval', $token);
                continue 2;
            case T_INCLUDE:
            case T_INCLUDE_ONCE:
            case T_REQUIRE:
            case T_REQUIRE_ONCE:
                // The one load allowed: `require $file;` in the library's own loader.
                $isTheOne = $isLoader === true && $token->id === T_REQUIRE && ($after->text ?? '') === '$file' && ($tokens[$i + 2]->text ?? '') === ';';
                if ($isTheOne !== true) {
                    $add('include', $token);
                }
                continue 2;
            case T_DOLLAR_OPEN_CURLY_BRACES:
                $add('variable-by-name', $token);
                continue 2;
            case T_CONSTANT_ENCAPSED_STRING:
            case T_ENCAPSED_AND_WHITESPACE:
                if (preg_match('/Portal\\\\|PORTAL_|mysqli/i', $text) === 1) {
                    $add('name-in-a-string', $token);
                }
                continue 2;
            case T_OBJECT_OPERATOR:
            case T_NULLSAFE_OBJECT_OPERATOR:
                if ($after !== null && ($after->id === T_VARIABLE || $after->text === '{')) {
                    $add('class-by-variable', $token, $text . $after->text);
                }
                continue 2;
            case T_NEW:
            case T_INSTANCEOF:
                if ($after !== null && ($after->id === T_VARIABLE || $after->text === '(')) {
                    $add('class-by-variable', $token, $text . ' ' . $after->text);
                }
                continue 2;
            case T_VARIABLE:
                if (in_array($text, SA_REQUEST_VARIABLES, true) === true) {
                    $add('request-variable', $token);
                } elseif ($text === '$SETTINGS') {
                    $add('settings-variable', $token);
                }
                // `X::$name` alone is a class's own stored value; `X::$name(` is a call by a built-up name.
                if ($after !== null && $after->text === '(') {
                    $add('call-by-variable', $token, $text . '(');
                }
                if ($after !== null && $after->id === T_DOUBLE_COLON && $text !== '$this') {
                    $add('class-by-variable', $token, $text . '::');
                }
                continue 2;
            case T_NAMESPACE:
                $namespace = ($after->text ?? '');
                if ($namespace === '' || saIsOwn($namespace . '\\x', $config) !== true) {
                    $add('outside-namespace', $token, 'namespace ' . $namespace);
                }
                $i++;
                continue 2;
            case T_CLASS:
            case T_INTERFACE:
            case T_TRAIT:
            case T_ENUM:
                // A declaration (not `X::class`, and not an anonymous `new class`).
                if ($before !== null && ($before->id === T_DOUBLE_COLON || $before->id === T_NEW)) {
                    continue 2;
                }
                if ($namespace === '') {
                    $add('outside-namespace', $token, $text . ' ' . ($after->text ?? '') . ' is declared in no namespace');
                }
                $i++;
                continue 2;
            case T_USE:
                if ($after !== null && $after->text === '(') {
                    continue 2; // a closure taking variables in: `function () use ($x)`
                }
                // An import, or a trait taken into a class: read to the end of the statement.
                $statement = [];
                for ($i++; $i < $count && $tokens[$i]->text !== ';'; $i++) {
                    $statement[] = $tokens[$i];
                }
                foreach (saImportsOf($statement) as $short => $full) {
                    $imports[$short] = $full;
                    if (saIsOwn($full, $config) !== true && in_array($full, $config['allowedClasses'], true) !== true) {
                        $add('outside-namespace', $token, 'use ' . $full);
                    }
                }
                continue 2;
        }
        if ($text === '`') {
            $add('eval', $token, 'a command in backticks');
            continue;
        }
        if ($text === '$') {
            $add('variable-by-name', $token, '$$ or ${...}');
            continue;
        }
        if (in_array($token->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true) !== true) {
            continue;
        }

        // ---- A name. What is it the name OF? ----
        $beforeId = $before->id ?? 0;
        if (in_array($beforeId, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST], true) === true) {
            continue; // a member of something already accounted for, or a name being declared
        }
        if ($inConstant === true && ($after->text ?? '') === '=') {
            continue; // a second constant declared in one statement
        }
        if (($tokens[$i - 2]->id ?? 0) === T_DECLARE) {
            continue; // declare(strict_types=1)
        }
        $afterText = $after->text ?? '';
        $isClass = in_array($beforeId, [T_NEW, T_INSTANCEOF, T_ATTRIBUTE, T_EXTENDS, T_IMPLEMENTS], true) === true
            || ($after->id ?? 0) === T_DOUBLE_COLON;
        if ($afterText === '(' && $isClass !== true) {
            // A call to a function.
            $function = strtolower(ltrim($text, '\\'));
            $called[$function] = true;
            if (in_array($function, $config['allowedFunctions'], true) !== true) {
                $add('function-not-allowed', $token, $text . '()');
            } elseif (in_array($function, $config['takesACallback'], true) === true && saGivenAClosure($tokens, $i + 1, $config) !== true) {
                $add('callback-not-a-closure', $token, $text . '() is not given a closure written on the spot');
            }
            continue;
        }
        if (in_array(strtolower($text), SA_TYPE_WORDS, true) === true) {
            continue;
        }
        if ($isClass !== true && $afterText === ':' && in_array($before->text ?? '', ['(', ','], true) === true) {
            continue; // the name of an argument in a call: f(name: value)
        }
        if ($isClass !== true && $token->id !== T_NAME_QUALIFIED && isset($builtIn[ltrim($text, '\\')]) === true) {
            continue; // a constant PHP itself defines
        }
        // A class: written in full, imported, or in the file's own namespace.
        if ($token->id === T_NAME_FULLY_QUALIFIED) {
            $full = substr($text, 1);
        } else {
            $first = (string) strtok($text, '\\');
            $rest = (string) substr($text, strlen($first));
            $full = isset($imports[$first]) === true ? $imports[$first] . $rest : ($namespace === '' ? $text : $namespace . '\\' . $text);
        }
        if (in_array($full, $config['allowedClasses'], true) === true) {
            continue;
        }
        if (saIsOwn($full, $config) === true && is_file(saFileOfOwnClass($full, $config)) === true) {
            continue;
        }
        $add($isClass === true || strpos($text, '\\') !== false ? 'class-not-allowed' : 'unknown-name', $token);
    }
    return $found;
}

/** True for a name inside one of the library's own namespaces. */
function saIsOwn(string $full, array $config): bool
{
    foreach (array_keys($config['namespaces']) as $own) {
        if (strncmp($full, $own . '\\', strlen($own) + 1) === 0) {
            return true;
        }
    }
    return false;
}

/**
 * The names a `use` statement brings in: short name => full name.
 * Handles `use A\B;`, `use A\B as C;`, `use A\{B, C};` and several separated by commas.
 * `use function` and `use const` are reported by giving them a name nothing allows.
 *
 * @param list<PhpToken> $statement The tokens between `use` and the `;`.
 *
 * @return array<string,string>
 */
function saImportsOf(array $statement): array
{
    $text = '';
    foreach ($statement as $token) {
        $text .= in_array($token->id, [T_AS, T_FUNCTION, T_CONST], true) === true ? ' ' . $token->text . ' ' : $token->text;
    }
    if (preg_match('/\A\s*(function|const)\s/', $text) === 1) {
        return ['(use function or const)' => trim($text)];
    }
    $prefix = '';
    if (preg_match('/\A(.*)\{(.*)\}\z/s', $text, $found) === 1) {
        [$prefix, $text] = [$found[1], $found[2]];
    }
    $imports = [];
    foreach (explode(',', $text) as $entry) {
        $parts = preg_split('/\s+as\s+/', trim($entry));
        $full = ltrim($prefix . trim((string) ($parts[0] ?? '')), '\\');
        if ($full === '') {
            continue;
        }
        $short = isset($parts[1]) === true ? trim($parts[1]) : (string) substr((string) strrchr('\\' . $full, '\\'), 1);
        $imports[$short] = $full;
    }
    return $imports;
}

/**
 * Is the call whose opening bracket is at `$open` given, as the FIRST thing
 * in its brackets, a closure written on the spot: `function`, `fn` (either
 * may have `static` before it), or an allowed function turned into a closure
 * with `name(...)`? A piece of text, a list or a variable there is not one.
 *
 * @param list<PhpToken> $tokens
 */
function saGivenAClosure(array $tokens, int $open, array $config): bool
{
    $first = $tokens[$open + 1] ?? null;
    if ($first !== null && $first->id === T_STATIC) {
        $first = $tokens[$open + 2] ?? null;
    }
    if ($first === null) {
        return false;
    }
    if ($first->id === T_FUNCTION || $first->id === T_FN) {
        return true;
    }
    return $first->id === T_STRING
        && in_array(strtolower($first->text), $config['allowedFunctions'], true) === true
        && ($tokens[$open + 2]->text ?? '') === '('
        && ($tokens[$open + 3]->id ?? 0) === T_ELLIPSIS
        && ($tokens[$open + 4]->text ?? '') === ')';
}

