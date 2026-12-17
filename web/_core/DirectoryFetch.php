<?php
// Path: web/_core/DirectoryFetch.php
/**
 * -----------------------------------------------------------------------------
 * DirectoryFetch: read the people in a Microsoft 365 or Google directory 📇
 * -----------------------------------------------------------------------------
 * Reads every person in an organisation's directory and hands back ONE shape
 * whichever company it came from. It decides nothing and changes nothing; the
 * rules about who is created or switched off are `DirectorySyncPlan`'s.
 *
 *   Microsoft 365  Microsoft Graph, `GET /v1.0/users`, with an APPLICATION
 *                  permission (`User.Read.All`) and the client-credentials
 *                  token. No signed-in person is involved.
 *   Google         The Admin SDK Directory API, `GET /admin/directory/v1/users`,
 *                  with a service account that has domain-wide delegation and
 *                  acts as an administrator (read-only users scope).
 *
 * THE SHAPE: a list of `['id' => string, 'email' => string, 'name' => string,
 * 'active' => bool]`. `email` is lower case and a valid address (a person with
 * none is left out: nothing can be matched or created without one). `active` is
 * false for a disabled Microsoft account and a suspended or archived Google one.
 *
 * WHICH MICROSOFT ADDRESS: the user principal name. It is what a Microsoft
 * sign-in hands the portal (`preferred_username`, Auth.php), so an account
 * made from it is found again at sign-in. `mail` is returned as `altEmail` so
 * an account an administrator invited by the person's mail address is still
 * matched. Guests (`userType` Guest) are left out: they are outside people.
 *
 * ⚠️ A FAILED OR PARTIAL READ MUST NEVER LOOK LIKE "EVERYBODY LEFT". Every
 * problem — no token, a refused request, a bad answer, more pages than the cap,
 * a directory with nobody in it — THROWS `DirectoryFetchException` carrying one
 * fixed word from `DirectorySync::REASONS`, and the caller changes nothing. The
 * exception never carries the provider's own message (it can quote a secret or
 * a person).
 *
 * THE TRANSPORT IS A PARAMETER so the rules can be tested without the internet:
 * `callable(string $method, string $url, array $headers, ?string $body):
 * array{0:int,1:string}` returning [HTTP status, body]. `curlTransport()` is the
 * real one.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class DirectoryFetch
{
    /** Most pages read from one directory. 500 pages of 999 is far more than any organisation here. */
    public const MAX_PAGES = 500;

    /** The only address a Microsoft "next page" link may point at: the token is sent to it. */
    private const GRAPH_HOST = 'graph.microsoft.com';

    /**
     * @param array<string,string>  $config    tenantID, clientID, clientSecret.
     * @param callable|null         $transport See the class note. Null means curlTransport().
     *
     * @return list<array{id:string,email:string,altEmail:string,name:string,active:bool}>
     *
     * @throws DirectoryFetchException
     */
    public static function microsoft(array $config, ?callable $transport = null): array
    {
        $transport ??= self::curlTransport();
        $tenant = trim((string) ($config['tenantID'] ?? ''));
        $client = trim((string) ($config['clientID'] ?? ''));
        $secret = (string) ($config['clientSecret'] ?? '');
        // The tenant goes into an address: letters, digits, dots and hyphens only (a GUID or a domain).
        if ($tenant === '' || $client === '' || $secret === '' || preg_match('/^[A-Za-z0-9.\-]+$/', $tenant) !== 1) {
            throw new DirectoryFetchException('not_configured');
        }

        [$status, $body] = $transport(
            'POST',
            'https://login.microsoftonline.com/' . $tenant . '/oauth2/v2.0/token',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query([
                'client_id'     => $client,
                'client_secret' => $secret,
                'grant_type'    => 'client_credentials',
                'scope'         => 'https://graph.microsoft.com/.default',
            ])
        );
        $token = self::field(self::json($body), 'access_token');
        if ($status < 200 || $status >= 300 || is_string($token) === false || $token === '') {
            throw new DirectoryFetchException('sign_in_refused');
        }

        $url = 'https://graph.microsoft.com/v1.0/users?%24select=id,displayName,mail,userPrincipalName,accountEnabled,userType&%24top=999';
        $out = [];
        for ($page = 0; $url !== ''; $page++) {
            if ($page >= self::MAX_PAGES) {
                throw new DirectoryFetchException('too_many_pages');
            }
            [$status, $body] = $transport('GET', $url, ['Authorization: Bearer ' . $token, 'Accept: application/json'], null);
            $data = self::json($body);
            if ($status < 200 || $status >= 300 || is_array($data['value'] ?? null) === false) {
                throw new DirectoryFetchException($status === 403 || $status === 401 ? 'not_allowed' : 'read_failed');
            }
            foreach ($data['value'] as $row) {
                if (is_array($row) === false) {
                    continue;
                }
                if (strcasecmp((string) ($row['userType'] ?? 'Member'), 'Guest') === 0) {
                    continue;
                }
                $upn  = self::address((string) ($row['userPrincipalName'] ?? ''));
                $mail = self::address((string) ($row['mail'] ?? ''));
                $id   = (string) ($row['id'] ?? '');
                $email = $upn !== '' ? $upn : $mail;
                if ($id === '' || $email === '') {
                    continue;
                }
                $out[] = [
                    'id'       => $id,
                    'email'    => $email,
                    'altEmail' => $mail !== $email ? $mail : '',
                    'name'     => self::name((string) ($row['displayName'] ?? '')),
                    'active'   => ($row['accountEnabled'] ?? true) !== false,
                ];
            }
            $next = $data['@odata.nextLink'] ?? '';
            $url  = '';
            if (is_string($next) === true && $next !== '') {
                // The token is sent to whatever this says, so it must be Graph and nothing else.
                $parts = parse_url($next);
                if (is_array($parts) === false || ($parts['scheme'] ?? '') !== 'https'
                    || strtolower((string) ($parts['host'] ?? '')) !== self::GRAPH_HOST
                    || isset($parts['user']) === true || isset($parts['port']) === true) {
                    throw new DirectoryFetchException('read_failed');
                }
                $url = $next;
            }
        }
        if ($out === []) {
            throw new DirectoryFetchException('empty_directory');
        }

        return $out;
    }

    /**
     * @param array<string,string> $config adminEmail, serviceAccountJson.
     *
     * @return list<array{id:string,email:string,altEmail:string,name:string,active:bool}>
     *
     * @throws DirectoryFetchException
     */
    public static function google(array $config, ?callable $transport = null): array
    {
        $transport ??= self::curlTransport();
        $admin = self::address((string) ($config['adminEmail'] ?? ''));
        $key   = json_decode((string) ($config['serviceAccountJson'] ?? ''), true);
        if ($admin === '' || is_array($key) === false
            || is_string($key['client_email'] ?? null) === false || $key['client_email'] === ''
            || is_string($key['private_key'] ?? null) === false || $key['private_key'] === '') {
            throw new DirectoryFetchException('not_configured');
        }

        $now    = time();
        $header = self::b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $claims = self::b64(json_encode([
            'iss'   => $key['client_email'],
            'sub'   => $admin,
            'scope' => 'https://www.googleapis.com/auth/admin.directory.user.readonly',
            'aud'   => 'https://oauth2.googleapis.com/token',
            'iat'   => $now,
            'exp'   => $now + 3600,
        ], JSON_THROW_ON_ERROR));
        $private = @openssl_pkey_get_private($key['private_key']);
        $signature = '';
        if ($private === false || openssl_sign($header . '.' . $claims, $signature, $private, OPENSSL_ALGO_SHA256) === false) {
            throw new DirectoryFetchException('not_configured');
        }
        $assertion = $header . '.' . $claims . '.' . self::b64($signature);

        [$status, $body] = $transport(
            'POST',
            'https://oauth2.googleapis.com/token',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $assertion])
        );
        $token = self::field(self::json($body), 'access_token');
        if ($status < 200 || $status >= 300 || is_string($token) === false || $token === '') {
            throw new DirectoryFetchException('sign_in_refused');
        }

        $out       = [];
        $pageToken = '';
        for ($page = 0; ; $page++) {
            if ($page >= self::MAX_PAGES) {
                throw new DirectoryFetchException('too_many_pages');
            }
            $query = ['customer' => 'my_customer', 'maxResults' => '500', 'showDeleted' => 'false',
                'fields' => 'nextPageToken,users(id,primaryEmail,name/fullName,suspended,archived)'];
            if ($pageToken !== '') {
                $query['pageToken'] = $pageToken;
            }
            [$status, $body] = $transport(
                'GET',
                'https://admin.googleapis.com/admin/directory/v1/users?' . http_build_query($query),
                ['Authorization: Bearer ' . $token, 'Accept: application/json'],
                null
            );
            $data = self::json($body);
            if ($status < 200 || $status >= 300 || (isset($data['users']) === true && is_array($data['users']) === false)) {
                throw new DirectoryFetchException($status === 403 || $status === 401 ? 'not_allowed' : 'read_failed');
            }
            foreach (($data['users'] ?? []) as $row) {
                if (is_array($row) === false) {
                    continue;
                }
                $email = self::address((string) ($row['primaryEmail'] ?? ''));
                $id    = (string) ($row['id'] ?? '');
                if ($id === '' || $email === '') {
                    continue;
                }
                $out[] = [
                    'id'       => $id,
                    'email'    => $email,
                    'altEmail' => '',
                    'name'     => self::name((string) (is_array($row['name'] ?? null) ? ($row['name']['fullName'] ?? '') : '')),
                    'active'   => ($row['suspended'] ?? false) !== true && ($row['archived'] ?? false) !== true,
                ];
            }
            $pageToken = is_string($data['nextPageToken'] ?? null) ? (string) $data['nextPageToken'] : '';
            if ($pageToken === '') {
                break;
            }
        }
        if ($out === []) {
            throw new DirectoryFetchException('empty_directory');
        }

        return $out;
    }

    /** The real transport: cURL with certificate checking on and short timeouts. */
    public static function curlTransport(): callable
    {
        return static function (string $method, string $url, array $headers, ?string $body): array {
            $ch = curl_init($url);
            if ($ch === false) {
                throw new DirectoryFetchException('read_failed');
            }
            $opts = [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 30,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_HTTPHEADER     => $headers,
            ];
            if ($method === 'POST') {
                $opts[CURLOPT_POST]       = true;
                $opts[CURLOPT_POSTFIELDS] = (string) $body;
            }
            curl_setopt_array($ch, $opts);
            $resp = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($resp === false) {
                throw new DirectoryFetchException('read_failed');
            }

            return [$code, (string) $resp];
        };
    }

    /** A valid, lower-case address, or ''. */
    private static function address(string $value): string
    {
        $value = strtolower(trim($value));

        return ($value !== '' && strlen($value) <= 255 && filter_var($value, FILTER_VALIDATE_EMAIL) !== false) ? $value : '';
    }

    private static function name(string $value): string
    {
        return mb_substr(trim($value), 0, 255);
    }

    /** @return array<string,mixed> */
    private static function json(string $body): array
    {
        $data = json_decode($body, true);

        return is_array($data) === true ? $data : [];
    }

    private static function field(array $data, string $key): mixed
    {
        return $data[$key] ?? null;
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
