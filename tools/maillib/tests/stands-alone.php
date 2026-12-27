<?php
// Path: tools/maillib/tests/stands-alone.php
/**
 * -----------------------------------------------------------------------------
 * The stand-alone check: the mail library reaches for nothing outside itself 🧱
 * -----------------------------------------------------------------------------
 * `web/_core/maillib/` is written so that it can be lifted out and used in
 * other applications. That only works while NOTHING in it reaches for the
 * application around it: no class, constant or variable of the application, no
 * request data, no database, no environment, no output. Everything it needs
 * (settings, the clock, a log, the password) is handed to it.
 *
 *   php tools/maillib/tests/stands-alone.php                 check the library
 *   php tools/maillib/tests/stands-alone.php --root=FOLDER   check another folder (used when testing this check)
 *   php tools/maillib/tests/stands-alone.php --list          also print every function the library calls
 *
 * THE READING ITSELF MOVED (December 2026). It is now `tools/stands-alone-reader.php`,
 * shared with the connections libraries' check (`tools/ukgov/tests/stands-alone.php`),
 * because two copies of 561 lines would drift apart. THIS file keeps what is
 * the mail library's own: its folder, its namespace and its lists of what it
 * may use. Its planted files are unchanged and must give the same answers as
 * before the move. (A copy of the library's two folders now also needs that one
 * shared file, `tools/stands-alone-reader.php`, to run this check.)
 *
 * HOW IT READS: PHP'S OWN TOKENS, AND AN ALLOW-LIST. PHP can cut a file into
 * its "tokens" (each name, string, variable and symbol) without running it.
 * This check reads those, so a comment is exactly a comment and a string is
 * exactly a string. And it does not hunt for a list of bad words. It demands
 * that EVERYTHING the library names is accounted for:
 *   - every function it calls is on the short list below (`ALLOWED_FUNCTIONS`);
 *   - every class it names is the library's own, or on `ALLOWED_CLASSES`;
 *   - every other bare name is a type, or a constant PHP itself defines;
 *   - and nothing is reached by a name worked out while the program runs:
 *     no call through a variable (`$f()`), no `new $class`, no `$class::x`,
 *     no `$object->$name`, no `$$name`, and a function that takes a callback
 *     (`array_map` and the like) must be given a closure written on the spot.
 * With those four held, a name built up from pieces of text has nothing to be
 * handed to, which is what makes the list of functions mean something.
 *
 * WHY IT WAS REWRITTEN. The first version was a Python script that searched
 * each line of text for ten patterns and skipped any line that STARTED like a
 * comment. An independent check planted 27 ways of reaching outside; it caught
 * 7. It missed, among others, `getenv`, `error_log`, `header()`, a call
 * through a variable, a class named by a built-up string, `global` written
 * over two lines, and anything on a line that began with a short comment.
 *
 * WHAT IT STILL CANNOT SEE (said so that a pass is not read as more):
 *   - It does not follow what a value IS. It allows `file_get_contents`, so
 *     it cannot stop the library reading a file whose path it was handed, or
 *     built; and it allows `require $file;` once, in `autoload.php`, without
 *     proving how the loader arrives at `$file`.
 *   - It trusts the two lists. A function added to `ALLOWED_FUNCTIONS` is
 *     allowed. The functions that must never be added, because each is a way
 *     round the whole check, are named in `NEVER_ALLOW`, and the check fails
 *     if one of them is ever put on the list.
 *   - It checks what is written, not what an object handed in by the
 *     application does. The library calls methods on its `Clock` and
 *     `LogSink`; what those do is the application's own business.
 *
 * IT PROVES ITSELF FIRST. Before the real scan it reads the planted files in
 * `stands-alone-fixtures/`: each `planted_<rule>--<what>.php` must set off
 * that rule, `clean.php` must set off none, and every rule must have a planted
 * file. If that fails, the check fails, whatever the library holds. Those
 * files quote what the check hunts for on purpose and are never run.
 *
 * Exit code: 0 only when the check proved itself AND found nothing.
 *
 * @package   MWBM\Mail\Tests
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

/**
 * Every function of PHP the library may call. Each was looked at: none can
 * call a function by name, read the application's state, or write anywhere
 * but to the socket it was given. Add to it only after the same look.
 */
const ALLOWED_FUNCTIONS = [
    // text and lists
    'addcslashes', 'array_column', 'array_keys', 'array_map', 'array_merge', 'array_push', 'array_slice',
    'base64_encode', 'bin2hex', 'ceil', 'chunk_split', 'count', 'explode', 'floor', 'get_class', 'implode',
    'in_array', 'is_array', 'is_int', 'is_resource', 'is_scalar', 'is_string', 'max', 'min', 'preg_match',
    'preg_match_all', 'preg_replace', 'preg_split', 'rawurlencode', 'rtrim', 'str_repeat', 'str_replace',
    'stripos', 'strlen', 'strncmp', 'strpos', 'strrpos', 'strtolower', 'strtoupper', 'substr',
    'substr_replace', 'trim',
    // time, chance and comparing
    'gmdate', 'hash_equals', 'hrtime', 'random_bytes', 'time', 'usleep',
    // addresses and names ("function_exists" only ever asks whether PHP can convert a non-English domain)
    'filter_var', 'function_exists', 'idn_to_ascii', 'inet_pton',
    // an attachment's file, by the path the application handed in
    'file_get_contents', 'filesize', 'is_file', 'is_readable',
    // how much memory is left
    'ini_get', 'memory_get_usage',
    // certificates
    'openssl_pkey_get_details', 'openssl_pkey_get_public', 'openssl_x509_fingerprint', 'openssl_x509_parse',
    'openssl_x509_verify',
    // the socket
    'fclose', 'feof', 'fread', 'fwrite', 'stream_context_create', 'stream_context_get_params',
    'stream_get_meta_data', 'stream_select', 'stream_set_blocking', 'stream_socket_client',
    'stream_socket_enable_crypto',
    // catching PHP's own warnings, and loading the library's own classes
    'restore_error_handler', 'set_error_handler', 'spl_autoload_register',
];

/**
 * Functions on the list above that take a callback, which for each of them is
 * the FIRST thing in its brackets. It must be a closure written on the spot.
 * A function that takes a callback may be allowed only if it is listed here
 * too: given a piece of text instead, it would call whatever that text names.
 */
const TAKES_A_CALLBACK = ['array_map', 'set_error_handler', 'spl_autoload_register'];

/** Classes of PHP itself the library may name. */
const ALLOWED_CLASSES = [
    'Throwable', 'LogicException', 'InvalidArgumentException', 'Closure', 'WeakMap', 'SensitiveParameter',
    'OpenSSLCertificate', 'OpenSSLAsymmetricKey',
];

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require dirname(__DIR__, 2) . '/stands-alone-reader.php';

$root = dirname(__DIR__, 3) . '/web/_core/maillib';
$arguments = [];
foreach (array_slice($argv, 1) as $argument) {
    if (strncmp($argument, '--root=', 7) === 0) {
        $root = substr($argument, 7); // used when testing this check
    } else {
        $arguments[] = $argument;
    }
}

exit(standsAloneMain([
    'label'            => 'mail library',
    'hint'             => 'interfaces (its settings objects, Clock, LogSink, Secret) instead.',
    'roots'            => [$root],
    'loaders'          => [$root . DIRECTORY_SEPARATOR . 'autoload.php'],
    // Every class the library declares or names must be in this namespace, or on the list above.
    'namespaces'       => ['MWBM\\Mail' => $root . '/src'],
    'proofNamespaces'  => ['MWBM\\Mail' => dirname(__DIR__, 3) . '/web/_core/maillib/src'],
    'allowedFunctions' => ALLOWED_FUNCTIONS,
    'takesACallback'   => TAKES_A_CALLBACK,
    'allowedClasses'   => ALLOWED_CLASSES,
    // The planted files are checked against the real library's loader and classes, as before.
    'fixtures'         => __DIR__ . '/stands-alone-fixtures',
], $arguments));
