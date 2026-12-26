<?php
// Path: web/_core/churchlist/autoload.php
/**
 * -----------------------------------------------------------------------------
 * Church list library — class loader ⛪
 * -----------------------------------------------------------------------------
 * Teaches PHP where the classes of `MWBM\ChurchList\` (this folder's `src/`) and
 * of `MWBM\Connections\` (the neighbouring `web/_core/connections/src/`) are.
 * It loads classes and nothing else: no setting, database or portal class.
 * Lifting the library out means copying this folder AND `connections/`.
 *
 * @package   MWBM\ChurchList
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
        'MWBM\\ChurchList\\'  => __DIR__ . $sep . 'src' . $sep,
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
