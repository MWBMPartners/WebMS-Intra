<?php
/**
 * =============================================================================
 * The fingerprint on the portal's stylesheet and script addresses (#1249)
 * =============================================================================
 * Path: tools/asset-version-selftest.php
 *
 * Drives Portal\Core\Asset::url() and Asset::serviceWorkerUrl() against a
 * throwaway web folder. No database, no server, nothing installed. Each
 * question that depends on a file CHANGING runs in a fresh PHP process,
 * because url() keeps its answers for the length of one request.
 *
 *     php tools/asset-version-selftest.php
 *
 * WHAT IT CANNOT SHOW: that a browser fetches the new file. That is
 * tools/asset-cache-busting-selftest.mjs.
 *
 * @package   Portal
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * =============================================================================
 */

declare(strict_types=1);

$web  = dirname(__DIR__) . '/web';
$root = sys_get_temp_dir() . '/asset-version-selftest-' . bin2hex(random_bytes(6));
foreach (['/assets/css', '/assets/js', '/assets/images', '/offline'] as $folder) {
    if (mkdir($root . $folder, 0700, true) === false) {
        fwrite(STDERR, "REFUSED: could not make a folder under the temporary folder.\n");
        exit(2);
    }
}
register_shutdown_function(static function () use ($root): void {
    $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($all as $one) {
        $one->isDir() === true ? rmdir($one->getPathname()) : unlink($one->getPathname());
    }
    rmdir($root);
});

/** One answer from a fresh PHP process, so nothing is remembered between asks. */
$ask = static function (string $expression) use ($web, $root): string {
    $code = 'define("PORTAL_WEBROOT", ' . var_export($root, true) . ');'
        . 'require ' . var_export($web . '/_core/Asset.php', true) . ';'
        . 'echo \Portal\Core\Asset::' . $expression . ';';
    $out = [];
    $status = 1;
    exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $out, $status);
    return $status === 0 ? implode("\n", $out) : 'PHP FAILED: ' . implode("\n", $out);
};

$failed = 0;
$passed = 0;
$check = static function (bool $ok, string $label, string $got = '') use (&$failed, &$passed): void {
    if ($ok === true) {
        $passed++;
        echo "  ✓ {$label}\n";
        return;
    }
    $failed++;
    echo "  ✗ {$label}" . ($got !== '' ? "\n      got: {$got}" : '') . "\n";
};

file_put_contents($root . '/assets/css/portal.css', 'body { color: red; }');
file_put_contents($root . '/assets/js/portal.js', '1;');
file_put_contents($root . '/sw.js', '// worker one');
file_put_contents($root . '/offline/index.php', 'offline one');

echo "A. A file's address\n";
$css = '/assets/css/portal.css';
$first = $ask("url('{$css}')");
$check($first === $css . '?v=' . substr(hash('xxh3', 'body { color: red; }'), 0, 12), 'A1 it is the address plus 12 characters of the xxh3 of the contents', $first);
$check($ask("url('{$css}')") === $first, 'A2 the same file gives the same address');
touch($root . $css, time() - 86400);
$check($ask("url('{$css}')") === $first, 'A3 a different modification time and the same contents give the same address');
file_put_contents($root . $css, 'body { color: blue; }');
$second = $ask("url('{$css}')");
$check($second !== $first && str_starts_with($second, $css . '?v=') === true, 'A4 different contents give a different address', $second);
$check($ask("url('/assets/css/not-there.css')") === '/assets/css/not-there.css', 'A5 a file that is not there keeps its address');
$check($ask("url('/assets/../sw.js')") === '/assets/../sw.js', 'A6 an address that climbs out is left alone');
$check($ask("url('')") === '', 'A7 an empty address stays empty');

echo "B. The tags the class prints\n";
$check(str_contains($ask('portalCss()'), 'href="' . $second . '"'), 'B1 the portal stylesheet tag carries the fingerprint');
$check(str_contains($ask('portalJs()'), '/assets/js/portal.js?v='), 'B2 the portal script tag carries the fingerprint');

echo "C. The service worker's address\n";
$worker = $ask('serviceWorkerUrl()');
$check(preg_match('~^/sw\.js\?v=[0-9a-f]{12}$~', $worker) === 1, 'C1 it is /sw.js?v=<12 characters>', $worker);
$check($ask('serviceWorkerUrl()') === $worker, 'C2 nothing changed, so the address is the same');
file_put_contents($root . '/sw.js', '// worker two');
$afterWorker = $ask('serviceWorkerUrl()');
$check($afterWorker !== $worker, 'C3 a change to sw.js changes it');
file_put_contents($root . $css, 'body { color: green; }');
$afterCss = $ask('serviceWorkerUrl()');
$check($afterCss !== $afterWorker, 'C4 a change to a file the worker stores changes it');
file_put_contents($root . '/offline/index.php', 'offline two');
$check($ask('serviceWorkerUrl()') !== $afterCss, 'C5 a change to the offline page changes it');
unlink($root . '/sw.js');
$check($ask('serviceWorkerUrl()') === '/sw.js', 'C6 with no sw.js to read, the plain address is given');

echo "D. The list of stored files is the worker's own\n";
$sw = (string) file_get_contents($web . '/public_html/sw.js');
$asset = (string) file_get_contents($web . '/_core/Asset.php');
preg_match('/var PRECACHE_ASSETS = \[(.*?)\];/s', $sw, $block);
preg_match_all("~'(/assets/[^']+)'~", $block[1] ?? '', $stored);
$check(count($stored[1]) > 0, 'D1 premise: sw.js names files under /assets/ to store');
foreach ($stored[1] as $path) {
    $check(str_contains($asset, "'" . $path . "',"), "D2 {$path} is part of the worker's fingerprint");
}

echo "\n" . ($passed + $failed) . " checks: {$passed} passed, {$failed} failed.\n";
exit($failed === 0 ? 0 : 1);
