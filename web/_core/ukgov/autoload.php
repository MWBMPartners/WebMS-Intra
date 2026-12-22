<?php
// Path: web/_core/ukgov/autoload.php
/**
 * -----------------------------------------------------------------------------
 * UK government services library — class loader 🇬🇧
 * -----------------------------------------------------------------------------
 * The one file an application requires to use this library. It teaches PHP
 * where to find the classes of two namespaces:
 *   `MWBM\UkServices\`   this folder's `src/`
 *   `MWBM\Connections\`  the general part it is built on, in the neighbouring
 *                        folder `web/_core/connections/src/`
 * In both, the rest of the class name is the path under `src/`.
 *
 * LIFTING IT OUT means copying `web/_core/ukgov/` AND `web/_core/connections/`
 * (and `tools/ukgov/` for the tests), keeping their places beside each other.
 *
 * It loads classes and nothing else. It never reads a setting, a database or
 * anything belonging to the application that uses it.
 *
 * @package   MWBM\UkServices
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   0.1.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $sep = DIRECTORY_SEPARATOR;
    $folders = [
        'MWBM\\UkServices\\'  => __DIR__ . $sep . 'src' . $sep,
        'MWBM\\Connections\\' => __DIR__ . $sep . '..' . $sep . 'connections' . $sep . 'src' . $sep,
    ];
    foreach ($folders as $prefix => $folder) {
        if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
            continue;
        }
        $relative = substr($class, strlen($prefix));
        // Letters, digits, underscores and the namespace separator only, so a
        // class name can never walk out of `src/` with ".." or a slash.
        if (preg_match('/^[A-Za-z0-9_\\\\]+$/', $relative) !== 1) {
            return;
        }
        $file = $folder . str_replace('\\', $sep, $relative) . '.php';
        if (is_file($file) === true) {
            require $file;
        }
        return;
    }
});
