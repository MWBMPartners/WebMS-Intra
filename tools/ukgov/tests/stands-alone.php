<?php
// Path: tools/ukgov/tests/stands-alone.php
/**
 * -----------------------------------------------------------------------------
 * The stand-alone check: the UK services libraries reach for nothing outside themselves 🧱
 * -----------------------------------------------------------------------------
 * `web/_core/ukgov/` (namespace `MWBM\UkServices`) and `web/_core/connections/`
 * (namespace `MWBM\Connections`) are written so that they can be lifted out and
 * used by another product. That only works while NOTHING in them reaches for
 * the portal around them: no portal class, setting or constant, no database, no
 * session, no log, no clock, no request data, no environment, no output. Every
 * key, address and limit is handed in or written in the library's own files.
 *
 *   php tools/ukgov/tests/stands-alone.php                 check both libraries
 *   php tools/ukgov/tests/stands-alone.php --root=FOLDER   FOLDER holds `ukgov/` and `connections/` (used when testing this check)
 *   php tools/ukgov/tests/stands-alone.php --list          also print every function the libraries call
 *
 * The reading is done by `tools/stands-alone-reader.php`, which the mail
 * library's own check shares. This file holds only what is THESE libraries':
 * where they are, what they may call, and the planted files that prove the
 * check still catches each way of reaching out. The reader's header says how
 * it reads, what it cannot see, and how it proves itself first.
 *
 * The list of allowed functions below is shorter than the mail library's:
 * these libraries open no connection, read no file but their own classes, and
 * keep no clock. Each name was looked at. Add to the list only after the same
 * look, and never one of the reader's `SA_NEVER_ALLOW` (the check fails if so).
 *
 * @package   MWBM\UkServices\Tests
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require dirname(__DIR__, 2) . '/stands-alone-reader.php';

/** Every function of PHP these libraries may call. */
const UKGOV_ALLOWED_FUNCTIONS = [
    // text and lists
    // 'explode', 'is_int' added for the church list reader (D-298): pure text and list work.
    'explode', 'is_int',
    'array_is_list', 'array_keys', 'array_map', 'array_unique', 'array_values', 'count', 'implode', 'in_array', 'is_array', 'is_string',
    'max', 'min', 'preg_match', 'preg_replace', 'rawurlencode', 'str_replace', 'strlen', 'strncmp', 'strpos',
    'strtolower', 'strtoupper', 'substr', 'trim',
    // text that may hold more than one byte to a letter
    'mb_check_encoding', 'mb_strlen', 'mb_substr',
    // reading an answer, and building the question
    'checkdate', 'http_build_query', 'json_decode',
    // loading the libraries' own classes
    'is_file', 'spl_autoload_register',
];

$core = dirname(__DIR__, 3) . '/web/_core';
$arguments = [];
foreach (array_slice($argv, 1) as $argument) {
    if (strncmp($argument, '--root=', 7) === 0) {
        $core = substr($argument, 7); // used when testing this check
    } else {
        $arguments[] = $argument;
    }
}
$realCore = dirname(__DIR__, 3) . '/web/_core';

exit(standsAloneMain([
    'label'            => 'UK services and church list libraries',
    'hint'             => 'interfaces (its Fetcher, the key and the address it is handed) instead.',
    'roots'            => [$core . '/ukgov', $core . '/churchlist', $core . '/connections'],
    'loaders'          => [$core . '/ukgov/autoload.php', $core . '/churchlist/autoload.php', $core . '/connections/autoload.php'],
    'namespaces'       => ['MWBM\\UkServices' => $core . '/ukgov/src', 'MWBM\\ChurchList' => $core . '/churchlist/src', 'MWBM\\Connections' => $core . '/connections/src'],
    'proofNamespaces'  => ['MWBM\\UkServices' => $realCore . '/ukgov/src', 'MWBM\\ChurchList' => $realCore . '/churchlist/src', 'MWBM\\Connections' => $realCore . '/connections/src'],
    'allowedFunctions' => UKGOV_ALLOWED_FUNCTIONS,
    'takesACallback'   => ['array_map', 'spl_autoload_register'],
    'allowedClasses'   => ['Throwable', 'LogicException', 'InvalidArgumentException', 'Closure', 'WeakMap', 'SensitiveParameter'],
    'fixtures'         => __DIR__ . '/stands-alone-fixtures',
], $arguments));
