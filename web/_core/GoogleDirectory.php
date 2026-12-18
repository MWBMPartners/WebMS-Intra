<?php
// Path: _core/GoogleDirectory.php
/**
 * -----------------------------------------------------------------------------
 * Google Workspace directory: who is in which group, and who is switched on 🗂️🔑
 * -----------------------------------------------------------------------------
 * The ONE place that talks to Google's "Admin SDK Directory" service (D-260).
 * Two things use it, and nothing else may:
 *   - `SsoGroupRoles` asks "which groups is this person in?" when somebody signs
 *     in with Google, so roles can follow Google groups the way they follow
 *     Microsoft groups.
 *   - `DirectorySync` asks "who is in the company's people list, and who is
 *     switched off?" so a leaver does not keep their access.
 *
 * HOW THE PORTAL IS LET IN. Google's sign-in token carries no list of groups,
 * so the portal needs a "service account": a robot login that belongs to a
 * Google Cloud project and has its own private key. A Google Workspace
 * administrator creates it and then, in the Workspace admin console, gives it
 * "domain-wide delegation" for exactly three READ-ONLY permissions:
 *     admin.directory.group.readonly
 *     admin.directory.group.member.readonly
 *     admin.directory.user.readonly
 * The robot then acts "as" one named Workspace administrator (the `sub` of the
 * signed request) for those reads only. The portal can read; it cannot add,
 * change or remove anybody in Google.
 *
 * THE KEY. The JSON key file is pasted on Admin, Integrations, Google directory
 * and stored ONLY as a secret setting (`auth.google.directory.serviceKey`,
 * sealed by `SecretSettings::seal()`, never written to a file, never shown
 * again, never logged). Nothing here prints, logs or returns the private key or
 * any part of a reply's body.
 *
 * HOW IT TALKS TO GOOGLE. Two fixed hosts only (`oauth2.googleapis.com` for the
 * short-lived access token, `admin.googleapis.com` for the reads), https only,
 * redirects off, proxies off, short timeouts and a ceiling on how much of a
 * reply is read: the same protections `DirectorySync` applies to Microsoft. No
 * address anybody typed is fetched here, so it does not go through `SafeFetch`
 * (which guards typed addresses and cannot carry a bearer token). The reads are
 * all GET; the one POST is Google's own token exchange.
 *
 * TESTABLE WITHOUT GOOGLE. Every read takes an optional `$send` function with
 * the shape of `transport()`. A self-test hands in a fake and checks the whole
 * flow (the signed request, paging, every refusal) with no network.
 *
 * WHAT IT CANNOT DO, said plainly:
 *   - A person's groups are the groups they are a DIRECT member of (Google's
 *     own `groups.list` with a user key); a group that is only inside another
 *     group does not count, so map the group people are really put in.
 *   - It matches a group by its e-mail address (or one of its alias
 *     addresses), because that is the name an administrator can see and copy.
 *   - It cannot tell the person who changed their address in Google from one
 *     who left (the same limit the Microsoft sync has).
 *   - It has never been run against a real Google Workspace from this
 *     repository, because there is no Workspace to run it against here: the
 *     request signing is proved against a locally made key and the flow
 *     against a fake Google, and the first real use is a person's first test.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class GoogleDirectory
{
    /** The setting holding the pasted key file (a secret). */
    public const KEY_SERVICE_KEY = 'auth.google.directory.serviceKey';

    /** The setting holding the Workspace administrator the robot acts as. */
    public const KEY_ADMIN_EMAIL = 'auth.google.directory.adminEmail';

    /** The three read-only permissions the administrator grants the robot. */
    public const SCOPE_GROUPS  = 'https://www.googleapis.com/auth/admin.directory.group.readonly';
    public const SCOPE_MEMBERS = 'https://www.googleapis.com/auth/admin.directory.group.member.readonly';
    public const SCOPE_USERS   = 'https://www.googleapis.com/auth/admin.directory.user.readonly';

    /** Google's two fixed addresses. */
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const API_BASE = 'https://admin.googleapis.com/admin/directory/v1/';

    /** The most a pasted key file may hold (a real one is about 2.5 kilobytes). */
    public const MAX_KEY_BYTES = 8192;

    /** Page and size ceilings, as for the Microsoft read. */
    public const MAX_PAGES        = 60;
    public const MAX_GROUP_PAGES  = 10;

    /**
     * The most time, in seconds, one person's group look-up may take across all
     * its pages. It runs INSIDE a sign-in, so a slow Google must not hold a
     * person at the sign-in screen for ten pages of 25 seconds each; past this
     * it answers "unreachable", and `SsoGroupRoles` then changes nothing.
     */
    public const GROUPS_DEADLINE_SECONDS = 20;
    public const DEADLINE_SECONDS = 120;
    public const MAX_REPLY_BYTES  = 8388608;

    // The words an answer is described by. Equal to DirectorySync's own so one
    // sentence list serves both providers.
    public const OUT_DONE          = 'done';
    public const OUT_NOT_SET_UP    = 'not_set_up';
    public const OUT_NO_TOKEN      = 'no_token';
    public const OUT_NO_PERMISSION = 'no_permission';
    public const OUT_UNREACHABLE   = 'unreachable';
    public const OUT_BAD_ANSWER    = 'bad_answer';
    /** The person is not in this Google Workspace at all (a groups read only). */
    public const OUT_NOT_FOUND     = 'not_found';

    // =========================================================================
    // 🧩 Pure parts (no network, no database)
    // =========================================================================

    /**
     * Read a pasted key file. Answers its three useful parts, or null when it
     * is not a Google service-account key. Never returns or logs the text.
     *
     * @return array{clientEmail: string, privateKey: string, clientId: string}|null
     */
    public static function parseKey(#[\SensitiveParameter] string $json): ?array
    {
        if ($json === '' || strlen($json) > self::MAX_KEY_BYTES) {
            return null;
        }
        $data = json_decode($json, true);
        if (is_array($data) === false || ($data['type'] ?? '') !== 'service_account') {
            return null;
        }
        $email = DirectorySync::normaliseEmail((string) ($data['client_email'] ?? ''));
        $pem   = $data['private_key'] ?? '';
        if ($email === '' || is_string($pem) === false) {
            return null;
        }
        if (preg_match('/^-----BEGIN (RSA )?PRIVATE KEY-----[A-Za-z0-9+\/=\s]{100,6000}-----END (RSA )?PRIVATE KEY-----\s*$/', $pem) !== 1) {
            return null;
        }
        $clientId = is_string($data['client_id'] ?? null) === true ? (string) $data['client_id'] : '';
        if ($clientId !== '' && preg_match('/^[0-9]{5,30}$/', $clientId) !== 1) {
            $clientId = '';
        }

        return ['clientEmail' => $email, 'privateKey' => $pem, 'clientId' => $clientId];
    }

    /** Does this key text really load as a private key? (One local check; nothing leaves the machine.) */
    public static function keyLoads(#[\SensitiveParameter] string $pem): bool
    {
        if (function_exists('openssl_pkey_get_private') === false) {
            return false;
        }

        return openssl_pkey_get_private($pem) !== false;
    }

    /**
     * What a run needs, from the merged settings, or null when anything is
     * missing or unusable. Pure: it asks nothing.
     *
     * @param array<string, mixed> $settings Merged settings (App::settings()) or the installation layer.
     *
     * @return array{clientEmail: string, privateKey: string, adminEmail: string}|null
     */
    public static function credentials(array $settings): ?array
    {
        $g   = $settings['auth']['google']['directory'] ?? [];
        $g   = is_array($g) === true ? $g : [];
        $key = self::parseKey((string) ($g['serviceKey'] ?? ''));
        $adm = DirectorySync::normaliseEmail((string) ($g['adminEmail'] ?? ''));
        if ($key === null || $adm === '') {
            return null;
        }

        return ['clientEmail' => $key['clientEmail'], 'privateKey' => $key['privateKey'], 'adminEmail' => $adm];
    }

    /**
     * Whose Google details would a run use? Same rule, same reason as
     * `DirectorySync::credentialSource()` (D-013): an organisation with none
     * of its own silently inherits the INSTALLATION's key, and the people list
     * it opens is not the organisation's to read.
     *
     * @param array<string, mixed> $merged
     * @param array<string, mixed> $layer
     *
     * @return string DirectorySync::CREDS_OWN, ::CREDS_SHARED or ::CREDS_NONE
     */
    public static function credentialSource(array $merged, array $layer): string
    {
        if (self::credentials($merged) === null) {
            return DirectorySync::CREDS_NONE;
        }
        $mineKey   = (string) ($merged['auth']['google']['directory']['serviceKey'] ?? '');
        $theirKey  = (string) ($layer['auth']['google']['directory']['serviceKey'] ?? '');
        if ($theirKey !== '' && $theirKey === $mineKey) {
            return DirectorySync::CREDS_SHARED;
        }

        return DirectorySync::CREDS_OWN;
    }

    /**
     * A group name as the portal keeps it: the group's e-mail address in lower
     * case, or '' when what was typed is not one.
     */
    public static function normaliseGroupRef(string $typed): string
    {
        return DirectorySync::normaliseEmail($typed);
    }

    /** Base64 in the URL-safe form a signed request needs. */
    private static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /**
     * The signed request the robot sends Google to be given an access token
     * (RFC 7523, "JWT bearer"). Answers null when the key will not sign.
     *
     * @param array{clientEmail: string, privateKey: string, adminEmail: string} $creds
     * @param list<string> $scopes
     */
    public static function buildAssertion(array $creds, array $scopes, int $now): ?string
    {
        $header = self::b64url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = self::b64url((string) json_encode([
            'iss'   => $creds['clientEmail'],
            'sub'   => $creds['adminEmail'],
            'scope' => implode(' ', $scopes),
            'aud'   => self::TOKEN_URL,
            'iat'   => $now,
            'exp'   => $now + 3000,
        ]));
        $input = $header . '.' . $claims;
        $key   = openssl_pkey_get_private($creds['privateKey']);
        if ($key === false) {
            return null;
        }
        $signature = '';
        if (openssl_sign($input, $signature, $key, OPENSSL_ALGO_SHA256) !== true) {
            return null;
        }

        return $input . '.' . self::b64url($signature);
    }

    /** Is this a page token Google could have made? (It goes into the next address.) */
    public static function pageTokenIsSafe(string $t): bool
    {
        return preg_match('/^[A-Za-z0-9_\-=.\/+]{1,2000}$/', $t) === 1;
    }

    /**
     * One page of the people list. A page with no `users` is an empty list
     * (Google leaves the field out for none); a `users` that is not a list is
     * refused. Only an explicit `true` for `suspended` or `archived` reads as
     * switched off.
     *
     * @param array<string, mixed> $decoded
     *
     * @return array{ok: bool, next: ?string, people: int, addresses: array<string, bool>}
     */
    public static function parseUsersPage(array $decoded): array
    {
        $bad  = ['ok' => false, 'next' => null, 'people' => 0, 'addresses' => []];
        $rows = $decoded['users'] ?? [];
        if (is_array($rows) === false || array_key_exists('error', $decoded) === true) {
            return $bad;
        }
        $next = null;
        if (array_key_exists('nextPageToken', $decoded) === true && $decoded['nextPageToken'] !== '' && $decoded['nextPageToken'] !== null) {
            if (is_string($decoded['nextPageToken']) === false || self::pageTokenIsSafe($decoded['nextPageToken']) === false) {
                return $bad;
            }
            $next = $decoded['nextPageToken'];
        }
        $addresses = [];
        $primaries = []; // ONE address per switched-on person: the primary one (never an alias)
        $people    = 0;
        foreach ($rows as $row) {
            if (is_array($row) === false) {
                continue;
            }
            $enabled = ($row['suspended'] ?? false) !== true && ($row['archived'] ?? false) !== true;
            $emails  = [];
            $primary = DirectorySync::normaliseEmail((string) ($row['primaryEmail'] ?? ''));
            if ($primary !== '') {
                $emails[] = $primary;
            }
            $aliases = $row['aliases'] ?? [];
            if (is_array($aliases) === true) {
                foreach ($aliases as $a) {
                    $n = is_string($a) === true ? DirectorySync::normaliseEmail($a) : '';
                    if ($n !== '') {
                        $emails[] = $n;
                    }
                }
            }
            if ($emails === []) {
                continue;
            }
            $people++;
            if ($enabled === true && $primary !== '') {
                $primaries[$primary] = true;
            }
            foreach ($emails as $em) {
                // A repeat keeps the ON reading: somebody switched on under any
                // of their addresses is switched on.
                $addresses[$em] = ($addresses[$em] ?? false) || $enabled;
            }
        }

        return ['ok' => true, 'next' => $next, 'people' => $people, 'addresses' => $addresses, 'primaries' => $primaries];
    }

    /**
     * One page of a person's groups: every group address, and its aliases, in
     * lower case.
     *
     * @param array<string, mixed> $decoded
     *
     * @return array{ok: bool, next: ?string, groups: list<string>}
     */
    public static function parseGroupsPage(array $decoded): array
    {
        $bad  = ['ok' => false, 'next' => null, 'groups' => []];
        $rows = $decoded['groups'] ?? [];
        if (is_array($rows) === false || array_key_exists('error', $decoded) === true) {
            return $bad;
        }
        $next = null;
        if (array_key_exists('nextPageToken', $decoded) === true && $decoded['nextPageToken'] !== '' && $decoded['nextPageToken'] !== null) {
            if (is_string($decoded['nextPageToken']) === false || self::pageTokenIsSafe($decoded['nextPageToken']) === false) {
                return $bad;
            }
            $next = $decoded['nextPageToken'];
        }
        $out = [];
        foreach ($rows as $row) {
            if (is_array($row) === false) {
                continue;
            }
            $all = [(string) ($row['email'] ?? '')];
            foreach (['aliases', 'nonEditableAliases'] as $f) {
                if (is_array($row[$f] ?? null) === true) {
                    foreach ($row[$f] as $a) {
                        $all[] = is_string($a) === true ? $a : '';
                    }
                }
            }
            foreach ($all as $a) {
                $n = DirectorySync::normaliseEmail($a);
                if ($n !== '') {
                    $out[$n] = true;
                }
            }
        }

        return ['ok' => true, 'next' => $next, 'groups' => array_keys($out)];
    }

    // =========================================================================
    // 🌐 Talking to Google
    // =========================================================================

    /**
     * The real transport: one HTTPS request to one of Google's two fixed
     * addresses. Status 0 means nothing usable came back. Never logs.
     *
     * @return callable(string, string, list<string>, ?string): array{status: int, body: string}
     */
    public static function transport(): callable
    {
        return static function (string $method, string $url, array $headers, ?string $body): array {
            if (str_starts_with($url, self::TOKEN_URL) === false && str_starts_with($url, self::API_BASE) === false) {
                return ['status' => 0, 'body' => ''];
            }
            if (function_exists('curl_init') === false) {
                return ['status' => 0, 'body' => ''];
            }
            $received = '';
            $tooBig   = false;
            $ch       = curl_init($url);
            if ($ch === false) {
                return ['status' => 0, 'body' => ''];
            }
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST  => $method,
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROXY          => '',
                CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT        => 25,
                CURLOPT_WRITEFUNCTION  => static function ($h, string $chunk) use (&$received, &$tooBig): int {
                    if (strlen($received) + strlen($chunk) > self::MAX_REPLY_BYTES) {
                        $tooBig = true;

                        return 0;
                    }
                    $received .= $chunk;

                    return strlen($chunk);
                },
            ]);
            if ($body !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
            curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errno  = curl_errno($ch);
            unset($ch);
            if ($tooBig === true || $errno !== 0) {
                return ['status' => 0, 'body' => ''];
            }

            return ['status' => $status, 'body' => $received];
        };
    }

    /**
     * Ask Google for a short-lived access token for the given read-only
     * permissions. Answers the token, or an outcome word.
     *
     * @param array{clientEmail: string, privateKey: string, adminEmail: string} $creds
     * @param list<string> $scopes
     * @param callable(string, string, list<string>, ?string): array{status: int, body: string} $send
     *
     * @return array{outcome: string, token: string}
     */
    public static function accessToken(array $creds, array $scopes, callable $send, int $now): array
    {
        $jwt = self::buildAssertion($creds, $scopes, $now);
        if ($jwt === null) {
            return ['outcome' => self::OUT_NOT_SET_UP, 'token' => ''];
        }
        $reply = $send(
            'POST',
            self::TOKEN_URL,
            ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt])
        );
        if ($reply['status'] === 0 || $reply['status'] >= 500 || $reply['status'] === 429) {
            return ['outcome' => self::OUT_UNREACHABLE, 'token' => ''];
        }
        $json  = json_decode($reply['body'], true);
        $token = is_array($json) === true && is_string($json['access_token'] ?? null) === true ? $json['access_token'] : '';
        if ($reply['status'] !== 200 || $token === '' || preg_match('/^[A-Za-z0-9._~+\/=\-]{20,6000}$/', $token) !== 1) {
            // 400 and 401 both mean "Google would not give a key": the robot
            // has not been given delegation, or the administrator's address
            // is not one, or the key was disabled.
            return ['outcome' => self::OUT_NO_TOKEN, 'token' => ''];
        }

        return ['outcome' => self::OUT_DONE, 'token' => $token];
    }

    /**
     * Read the whole people list (paged). Nothing is logged.
     *
     * @param array{clientEmail: string, privateKey: string, adminEmail: string} $creds
     * @param (callable(string, string, list<string>, ?string): array{status: int, body: string})|null $send
     *
     * @return array{outcome: string, people: int, addresses: array<string, bool>}
     */
    public static function fetchDirectory(array $creds, ?callable $send = null, ?int $now = null): array
    {
        $fail = static fn (string $word): array => ['outcome' => $word, 'people' => 0, 'addresses' => [], 'primaries' => []];
        $send ??= self::transport();
        $now  ??= time();
        if (function_exists('openssl_sign') === false) {
            return $fail(self::OUT_NOT_SET_UP);
        }
        $deadline = microtime(true) + self::DEADLINE_SECONDS;
        TimeLimit::atLeast(self::DEADLINE_SECONDS + 30);

        $t = self::accessToken($creds, [self::SCOPE_USERS], $send, $now);
        if ($t['outcome'] !== self::OUT_DONE) {
            return $fail($t['outcome']);
        }
        $addresses = [];
        $primaries = [];
        $people    = 0;
        $pageToken = null;
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            if (microtime(true) > $deadline) {
                return $fail(self::OUT_UNREACHABLE);
            }
            $url = self::API_BASE . 'users?customer=my_customer&maxResults=500&viewType=admin_view'
                . '&fields=' . rawurlencode('nextPageToken,users(primaryEmail,suspended,archived,aliases)')
                . ($pageToken !== null ? '&pageToken=' . rawurlencode($pageToken) : '');
            $reply = $send('GET', $url, ['Authorization: Bearer ' . $t['token'], 'Accept: application/json'], null);
            if ($reply['status'] === 0 || $reply['status'] === 429 || $reply['status'] >= 500) {
                return $fail(self::OUT_UNREACHABLE);
            }
            if ($reply['status'] === 401 || $reply['status'] === 403) {
                return $fail(self::OUT_NO_PERMISSION);
            }
            $decoded = json_decode($reply['body'], true);
            if ($reply['status'] !== 200 || is_array($decoded) === false) {
                return $fail(self::OUT_BAD_ANSWER);
            }
            $parsed = self::parseUsersPage($decoded);
            if ($parsed['ok'] === false) {
                return $fail(self::OUT_BAD_ANSWER);
            }
            $people += $parsed['people'];
            foreach ($parsed['addresses'] as $email => $enabled) {
                $addresses[$email] = ($addresses[$email] ?? false) || $enabled;
            }
            $primaries += $parsed['primaries'];
            if ($parsed['next'] === null) {
                return ['outcome' => self::OUT_DONE, 'people' => $people, 'addresses' => $addresses, 'primaries' => $primaries];
            }
            $pageToken = $parsed['next'];
        }

        // More pages than we will read: a partial list is never acted on.
        return $fail(self::OUT_BAD_ANSWER);
    }

    /**
     * The groups one person is a direct member of. Outcome `done` carries the
     * list; `not_found` means Google answered 404 for the person (which
     * addresses get a 404 rather than an empty list has not been measured), which
     * is NOT the same as "in no group".
     *
     * @param array{clientEmail: string, privateKey: string, adminEmail: string} $creds
     * @param (callable(string, string, list<string>, ?string): array{status: int, body: string})|null $send
     *
     * @return array{outcome: string, groups: list<string>}
     */
    public static function groupsOfPerson(array $creds, string $email, ?callable $send = null, ?int $now = null): array
    {
        $fail  = static fn (string $word): array => ['outcome' => $word, 'groups' => []];
        $email = DirectorySync::normaliseEmail($email);
        if ($email === '' || function_exists('openssl_sign') === false) {
            return $fail(self::OUT_NOT_SET_UP);
        }
        $send ??= self::transport();
        $now  ??= time();
        $groupsDeadline = microtime(true) + self::GROUPS_DEADLINE_SECONDS;
        $t = self::accessToken($creds, [self::SCOPE_GROUPS, self::SCOPE_MEMBERS], $send, $now);
        if ($t['outcome'] !== self::OUT_DONE) {
            return $fail($t['outcome']);
        }
        $groups    = [];
        $pageToken = null;
        for ($page = 0; $page < self::MAX_GROUP_PAGES; $page++) {
            if (microtime(true) > $groupsDeadline) {
                return $fail(self::OUT_UNREACHABLE);
            }
            $url = self::API_BASE . 'groups?userKey=' . rawurlencode($email) . '&maxResults=200'
                . '&fields=' . rawurlencode('nextPageToken,groups(email,aliases,nonEditableAliases)')
                . ($pageToken !== null ? '&pageToken=' . rawurlencode($pageToken) : '');
            $reply = $send('GET', $url, ['Authorization: Bearer ' . $t['token'], 'Accept: application/json'], null);
            if ($reply['status'] === 0 || $reply['status'] === 429 || $reply['status'] >= 500) {
                return $fail(self::OUT_UNREACHABLE);
            }
            if ($reply['status'] === 404) {
                return $fail(self::OUT_NOT_FOUND);
            }
            if ($reply['status'] === 401 || $reply['status'] === 403) {
                return $fail(self::OUT_NO_PERMISSION);
            }
            $decoded = json_decode($reply['body'], true);
            if ($reply['status'] !== 200 || is_array($decoded) === false) {
                return $fail(self::OUT_BAD_ANSWER);
            }
            $parsed = self::parseGroupsPage($decoded);
            if ($parsed['ok'] === false) {
                return $fail(self::OUT_BAD_ANSWER);
            }
            foreach ($parsed['groups'] as $g) {
                $groups[$g] = true;
            }
            if ($parsed['next'] === null) {
                return ['outcome' => self::OUT_DONE, 'groups' => array_keys($groups)];
            }
            $pageToken = $parsed['next'];
        }

        // A list too long to read safely is not a list: nothing may change on it.
        return $fail(self::OUT_BAD_ANSWER);
    }
}
