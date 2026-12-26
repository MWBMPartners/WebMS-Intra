<?php
// Path: tools/holiday-source-stub.php
/**
 * -----------------------------------------------------------------------------
 * A stand-in for the public-holiday lists, for tests only 🎭 (D-288, D-290)
 * -----------------------------------------------------------------------------
 * `tools/public-holidays-selftest.php` starts this as the ROUTER of a small PHP
 * web server on 127.0.0.1 (`php -S 127.0.0.1:PORT tools/holiday-source-stub.php`)
 * and tells the portal to ask it instead of the real services.
 *
 * WHAT IT DOES. For the path asked (`uk`, `general`, `ics`, `service`) it sends
 * the body, status and delay the test last wrote into its work folder
 * (`body.<path>`, `status.<path>`, `delay.<path>`), and appends one line per
 * request to `requests.log`: the path, the query, the host name asked for, and
 * WHICH headers that could identify somebody arrived (cookie, authorization,
 * referer, forwarded-for). The test reads that log to prove "nothing was
 * asked" and "nothing about a person was sent".
 *
 * WHY IT IS PLAIN HTTP, NOT HTTPS. The plan asked for an HTTPS stand-in with a
 * throwaway certificate authority. The portal reaches the stub through two
 * test-only hooks that already exist (`HolidaySources::$selfTestUrls`, which
 * lets a `selftest_` database use an `http://` address, and
 * `SafeFetch::$testResolverOverride`, which points a made-up name at this
 * port). So what IS driven is: the real pages, the real importer, the real
 * `SafeFetch::get()` code path including its size, time and redirect limits.
 * What is NOT driven: the certificate check and the `https`-only rule, which
 * a plain stub cannot exercise (`tools/safefetch-selftest.php` covers those on
 * their own), and, of course, the real services themselves.
 *
 * SAFE BY CONSTRUCTION. It listens on 127.0.0.1 only (the test chooses the
 * address), writes only inside the folder named by `HOLIDAY_STUB_DIR`, and
 * refuses to run without it.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$dir = (string) getenv('HOLIDAY_STUB_DIR');
if ($dir === '' || is_dir($dir) === false) {
    http_response_code(500);
    exit('HOLIDAY_STUB_DIR is not set to a folder.');
}

$uri   = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path  = trim((string) parse_url($uri, PHP_URL_PATH), '/');
$query = (string) parse_url($uri, PHP_URL_QUERY);
// Only the four names the test serves; anything else is a plain 404 (and still logged).
$known = in_array($path, ['uk', 'general', 'ics', 'service'], true);

$seen = [];
foreach (['HTTP_COOKIE' => 'cookie', 'HTTP_AUTHORIZATION' => 'authorization', 'HTTP_REFERER' => 'referer', 'HTTP_X_FORWARDED_FOR' => 'forwarded-for', 'HTTP_FROM' => 'from'] as $server => $name) {
    if (isset($_SERVER[$server]) === true && (string) $_SERVER[$server] !== '') {
        $seen[] = $name;
    }
}
$line = json_encode([
    'path'    => $path,
    'query'   => $query,
    'host'    => (string) ($_SERVER['HTTP_HOST'] ?? ''),
    'agent'   => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
    'sent'    => $seen,
    'method'  => (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
], JSON_UNESCAPED_SLASHES);
file_put_contents($dir . '/requests.log', $line . "\n", FILE_APPEND | LOCK_EX);

if ($known === false) {
    http_response_code(404);
    exit('not found');
}
$status = (int) @file_get_contents($dir . '/status.' . $path);
$delay  = (int) @file_get_contents($dir . '/delay.' . $path);
if ($delay > 0) {
    sleep($delay);
}
http_response_code($status > 0 ? $status : 404);
$body = @file_get_contents($dir . '/body.' . $path);
header('Content-Type: ' . ($path === 'ics' ? 'text/calendar' : 'application/json'));
echo $body === false ? '' : $body;
