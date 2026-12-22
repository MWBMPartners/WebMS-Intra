<?php
// Path: tools/https-source-stub.php
/**
 * -----------------------------------------------------------------------------
 * A stand-in for the UK government services, for tests only 🎭 (D-291, plan U2)
 * -----------------------------------------------------------------------------
 * `tools/ukgov-services-selftest.php` starts this as the ROUTER of a small PHP
 * web server on 127.0.0.1 (`php -S 127.0.0.1:PORT tools/https-source-stub.php`)
 * and points the portal's UK services fetcher at it, so the real pages, the real
 * classes and the real `SafeFetch::get()` run against a server the test controls.
 *
 * THE NAME SAYS "HTTPS" AND IT IS PLAIN HTTP. The plan asked for a real HTTPS
 * server with a certificate from a throwaway authority; `php -S` cannot speak
 * TLS, and nothing here proves the two can be combined. What IS driven: the
 * real pages, the real library, the real `SafeFetch::get()` path with its size,
 * time and redirect limits. What is NOT: the certificate check and the https-only
 * rule (covered alone by `tools/safefetch-selftest.php`), and of course the real
 * services. The file keeps the plan's name so later packages find it; a real TLS
 * stand-in would replace its listener, not its log or its way of choosing answers.
 *
 * WHAT IT DOES. For each request it works out a name from the path (every run of
 * characters that is not a letter or digit becomes one underscore, so
 * `/search/names/v1/find` is `search_names_v1_find`) and sends what the test last
 * wrote into its work folder for that name: `body.<name>`, `status.<name>`,
 * `delay.<name>` (seconds) and `location.<name>` (for a redirect). It appends one
 * line to `requests.log` per request: the path, the query (a test reads the key
 * from it, on purpose), the host asked for, the time, and WHICH headers that
 * could identify somebody arrived (cookie, authorization, referer,
 * forwarded-for). The test reads the log to prove "nothing was asked", "only the
 * postcode was sent" and "the key was not sent on after a redirect".
 *
 * SAFE BY CONSTRUCTION. It listens only where the test says (127.0.0.1), writes
 * only inside the folder named by `UKGOV_STUB_DIR`, and refuses to run without it.
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

$dir = (string) getenv('UKGOV_STUB_DIR');
if ($dir === '' || is_dir($dir) === false) {
    http_response_code(500);
    exit('UKGOV_STUB_DIR is not set to a folder.');
}

$uri   = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path  = (string) parse_url($uri, PHP_URL_PATH);
$query = (string) parse_url($uri, PHP_URL_QUERY);
$name  = trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', $path), '_');

$seen = [];
foreach (['HTTP_COOKIE' => 'cookie', 'HTTP_AUTHORIZATION' => 'authorization', 'HTTP_REFERER' => 'referer', 'HTTP_X_FORWARDED_FOR' => 'forwarded-for', 'HTTP_FROM' => 'from'] as $server => $header) {
    if (isset($_SERVER[$server]) === true && (string) $_SERVER[$server] !== '') {
        $seen[] = $header;
    }
}
file_put_contents($dir . '/requests.log', json_encode([
    'name'   => $name,
    'path'   => $path,
    'query'  => $query,
    'host'   => (string) ($_SERVER['HTTP_HOST'] ?? ''),
    'agent'  => (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''),
    'sent'   => $seen,
    'method' => (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
    'at'     => microtime(true),
], JSON_UNESCAPED_SLASHES) . "\n", FILE_APPEND | LOCK_EX);

if ($name === '' || is_file($dir . '/status.' . $name) === false) {
    http_response_code(404);
    exit('not found');
}
$status = (int) @file_get_contents($dir . '/status.' . $name);
$delay  = (int) @file_get_contents($dir . '/delay.' . $name);
if ($delay > 0) {
    sleep($delay);
}
http_response_code($status > 0 ? $status : 404);
$location = @file_get_contents($dir . '/location.' . $name);
if ($location !== false && $location !== '') {
    header('Location: ' . trim($location));
}
header('Content-Type: application/json');
$body = @file_get_contents($dir . '/body.' . $name);
echo $body === false ? '' : $body;
