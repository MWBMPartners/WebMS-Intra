<?php
// Path: web/_core/connections/autoload.php
/**
 * -----------------------------------------------------------------------------
 * Connections library — class loader 🔌
 * -----------------------------------------------------------------------------
 * The one file an application requires to use the connections library. It
 * teaches PHP where to find any class whose name starts with
 * `MWBM\Connections\`: the rest of the name is the path under `src/`.
 *
 * WHAT THE LIBRARY IS. The small, general part that every "ask an outside
 * service a question" connection shares: how to say "fetch this address" (the
 * `Fetcher` the application supplies), what came back (`Answer`), what we make
 * of it (`Outcome`, with a fixed set of plain words) and how a failed fetch is
 * turned into one of those words (`Reading`). The UK government services
 * (`web/_core/ukgov/`) and any later connection sit on top. It opens no
 * connection itself: the application's fetcher does, which is what lets it be
 * lifted out and reused.
 *
 * It never reads a setting, a database, a key store or anything of the
 * application that uses it. A copy of this folder, `web/_core/ukgov/` and
 * `tools/ukgov/` is all another product needs.
 *
 * @package   MWBM\Connections
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'MWBM\\Connections\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    // Letters, digits, underscores and the namespace separator only, so a class
    // name can never walk out of `src/` with ".." or a slash.
    if (preg_match('/^[A-Za-z0-9_\\\\]+$/', $relative) !== 1) {
        return;
    }
    $file = __DIR__ . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR
        . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
    if (is_file($file) === true) {
        require $file;
    }
});
