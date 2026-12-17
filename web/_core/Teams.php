<?php
// Path: _core/Teams.php
/**
 * -----------------------------------------------------------------------------
 * Microsoft Teams online meetings for calendar events 🟪
 * -----------------------------------------------------------------------------
 * The ONE place that knows how the portal talks to Microsoft about a Teams
 * meeting: building the "agree" address, swapping the answer for keys,
 * keeping those keys fresh, and asking Microsoft Graph (Microsoft's web
 * interface for Microsoft 365) to create or delete a meeting.
 *
 * WHOSE ACCOUNT. The owner decided (December 2026) that a Teams meeting
 * belongs to THE PERSON WHO PRESSES THE BUTTON: each person connects their
 * own Microsoft account once, on their own account page, and every meeting
 * they create is made in that account. There is deliberately no
 * organisation-wide Teams account (Zoom has one; Teams does not), so nothing
 * here acts for anybody but the person signed in.
 *
 * WHOSE APP REGISTRATION. Teams reuses the Microsoft app this installation
 * already registered for "Sign in with Microsoft" (`auth.ms365.tenantID`,
 * `auth.ms365.enduser.clientID`, `auth.ms365.enduser.clientSecret`). Its
 * administrator adds one more return address and one more permission in
 * Microsoft Entra (the admin page lists the steps). Those values are read
 * from the merged settings, which already hold the REAL secret: this class
 * never decrypts a value taken from the settings and never prints one.
 *
 * THE KEYS MICROSOFT GIVES BACK are sealed with `SecretSettings::seal()`
 * before they are stored, and opened with `SecretSettings::open()`. A key
 * that cannot be sealed is never stored in plain text: the connection is
 * refused instead.
 *
 * TIMES. An event's start and end are readings on the EVENT's own clock
 * (`tblEvents.timezone`). Graph's `onlineMeeting` takes a real moment with
 * its offset (`2027-03-28T10:30:00+01:00`), not a reading plus a zone name,
 * so meetingPayload() turns each reading into a moment ON THE EVENT'S CLOCK
 * with `I18n::wallClockInstant()` and writes it with its own offset. It never
 * uses strtotime(), which would read the text on PHP's default zone.
 *
 * WHAT IT CANNOT DO, said plainly: it cannot tell whether a tenant allows
 * its people to create Teams meetings (that is a Microsoft 365 policy), so a
 * refusal from Microsoft is reported as a refusal, without a guess at why.
 *
 * Pure parts (no network, no database) are public so
 * `tools/teams-meetings-selftest.php` can test them without either.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://learn.microsoft.com/en-us/entra/identity-platform/v2-oauth2-auth-code-flow
 * @link      https://learn.microsoft.com/en-us/graph/api/application-post-onlinemeetings
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

class Teams
{
    private const LOGIN_BASE = 'https://login.microsoftonline.com/';
    private const GRAPH_BASE = 'https://graph.microsoft.com/v1.0';

    /**
     * What the portal asks Microsoft to let it do, and nothing more:
     * keep working without the person present (`offline_access`), create
     * and delete their own online meetings, and read who they are.
     */
    public const SCOPES = 'offline_access OnlineMeetings.ReadWrite User.Read';

    /** The address Microsoft sends the person back to, as Site::url() takes it. */
    public const CALLBACK_ROUTE = 'account/integrations/teams/callback';

    /** A key this close to running out is refreshed first (seconds). */
    public const REFRESH_MARGIN = 60;

    /** The length a meeting is given when its event has no usable end (minutes). */
    public const DEFAULT_MINUTES = 60;

    /** Graph refuses a subject longer than this; we cut rather than fail. */
    public const SUBJECT_MAX = 255;

    // =========================================================================
    // 🧩 Pure parts
    // =========================================================================

    /**
     * The Microsoft app's details, from the merged settings, or null when
     * any of the three is missing. A missing tenant is NOT replaced with
     * "common": a Teams meeting needs a work or school account, and the
     * sign-in app's own tenant is the one its administrator chose.
     *
     * @param array<string, mixed> $settings The merged settings (App::settings()).
     *
     * @return array{clientId: string, clientSecret: string, tenantId: string}|null
     */
    public static function appCredentials(array $settings): ?array
    {
        $ms = $settings['auth']['ms365'] ?? [];
        $ms = is_array($ms) === true ? $ms : [];
        $enduser = $ms['enduser'] ?? [];
        $enduser = is_array($enduser) === true ? $enduser : [];

        $clientId     = trim((string) ($enduser['clientID'] ?? ''));
        $clientSecret = (string) ($enduser['clientSecret'] ?? '');
        $tenantId     = trim((string) ($ms['tenantID'] ?? ''));

        if ($clientId === '' || $clientSecret === '' || self::tenantIsUsable($tenantId) === false) {
            return null;
        }

        return ['clientId' => $clientId, 'clientSecret' => $clientSecret, 'tenantId' => $tenantId];
    }

    /**
     * Is this tenant text safe to put inside Microsoft's address? A tenant is
     * a GUID or a domain name; anything else (a slash, a space, a `?`) would
     * change WHICH address the person is sent to, so it is refused.
     */
    public static function tenantIsUsable(string $tenantId): bool
    {
        return $tenantId !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9.\-]{0,99}$/', $tenantId) === 1;
    }

    /**
     * Why Teams meetings cannot be used on this installation yet, in words
     * an administrator can act on, or '' when nothing stands in the way.
     *
     * @param array<string, mixed> $settings The merged settings.
     */
    public static function whyNotReady(array $settings, string $callbackAddress): string
    {
        if ((string) ($settings['teams']['enabled'] ?? '0') !== '1') {
            return 'Microsoft Teams meetings are switched off for this organisation. An administrator can switch them on in Admin, Apps.';
        }
        if (self::appCredentials($settings) === null) {
            return 'The Microsoft app this portal uses for "Sign in with Microsoft" is not fully set up (its tenant, client ID or client secret is missing), and Teams meetings use the same app. An administrator needs to finish it first.';
        }
        if ($callbackAddress === '') {
            return 'The portal does not know its own web address yet, so Microsoft would have nowhere to send you back to. An administrator can set it on Admin, Settings, Organisation.';
        }

        return '';
    }

    /** The address the person's browser is sent to, to agree. */
    public static function authorizeUrl(string $tenantId, string $clientId, string $redirectUri, string $state): string
    {
        return self::LOGIN_BASE . rawurlencode($tenantId) . '/oauth2/v2.0/authorize?' . http_build_query([
            'client_id'     => $clientId,
            'response_type' => 'code',
            'redirect_uri'  => $redirectUri,
            'response_mode' => 'query',
            'scope'         => self::SCOPES,
            'state'         => $state,
            // Always show the account picker: a member signed in to Microsoft
            // with a personal account must be able to choose their work one.
            'prompt'        => 'select_account',
        ]);
    }

    /**
     * The form fields for swapping the code Microsoft sent back for keys.
     *
     * @return array<string, string>
     */
    public static function codeExchangeFields(string $clientId, string $clientSecret, string $code, string $redirectUri): array
    {
        return [
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'grant_type'    => 'authorization_code',
            'code'          => $code,
            'redirect_uri'  => $redirectUri,
            'scope'         => self::SCOPES,
        ];
    }

    /**
     * The form fields for getting a fresh key from the long-lived one.
     *
     * @return array<string, string>
     */
    public static function refreshFields(string $clientId, string $clientSecret, string $refreshToken): array
    {
        return [
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refreshToken,
            'scope'         => self::SCOPES,
        ];
    }

    /**
     * The moment (Unix time) a key Microsoft just gave stops working.
     * `expires_in` missing, not a number, or below a minute is treated as one
     * minute — so a strange answer makes the portal ask again SOONER, never
     * trust a key for longer than Microsoft said.
     *
     * @param array<string, mixed> $tokenBody Microsoft's decoded answer.
     */
    public static function expiresAtFrom(array $tokenBody, int $now): int
    {
        $raw = $tokenBody['expires_in'] ?? null;
        $seconds = (is_int($raw) === true || (is_string($raw) === true && ctype_digit($raw) === true)) ? (int) $raw : 60;

        return $now + max(60, $seconds);
    }

    /** Does the stored key need refreshing before it is used? */
    public static function needsRefresh(string $accessToken, int $expiresAt, int $now): bool
    {
        return $accessToken === '' || ($expiresAt - $now) < self::REFRESH_MARGIN;
    }

    /**
     * What Graph is sent to create a meeting for an event, or null when the
     * event's start cannot be read.
     *
     * The end: the event's own when it is a real reading AFTER the start;
     * otherwise the start plus DEFAULT_MINUTES, added as an exact length.
     * The length is measured between two MOMENTS, so a meeting from 01:00 to
     * 03:00 on the morning the clocks go forward is the hour it really is.
     *
     * @param string        $subject The event's name.
     * @param string        $start   The stored start reading (`Y-m-d H:i:s`).
     * @param string|null   $end     The stored end reading, or null.
     * @param \DateTimeZone $zone    The EVENT's own clock (Site::zoneFor()).
     *
     * @return array{subject: string, startDateTime: string, endDateTime: string}|null
     */
    public static function meetingPayload(string $subject, string $start, ?string $end, \DateTimeZone $zone): ?array
    {
        $startMoment = I18n::wallClockInstant($start, $zone);
        if ($startMoment === null) {
            return null;
        }
        $endMoment = ($end !== null && trim($end) !== '') ? I18n::wallClockInstant($end, $zone) : null;
        if ($endMoment === null || $endMoment->getTimestamp() <= $startMoment->getTimestamp()) {
            // A length in minutes is EXACT: added to the moment as seconds so
            // a meeting that crosses the clock change keeps its length.
            $endMoment = (new \DateTimeImmutable('@' . ($startMoment->getTimestamp() + self::DEFAULT_MINUTES * 60)))->setTimezone($zone);
        }

        $subject = trim($subject) !== '' ? trim($subject) : 'Event';
        if (mb_strlen($subject) > self::SUBJECT_MAX) {
            $subject = mb_substr($subject, 0, self::SUBJECT_MAX);
        }

        return [
            'subject'       => $subject,
            'startDateTime' => $startMoment->format('Y-m-d\TH:i:sP'),
            'endDateTime'   => $endMoment->format('Y-m-d\TH:i:sP'),
        ];
    }

    /**
     * The join address from Graph's answer, or '' when there is none we can
     * trust. Only an https address on a Microsoft Teams host is accepted:
     * it is shown to members as a link, so an answer that is not one is
     * treated as no answer.
     *
     * @param array<string, mixed> $meeting Graph's decoded answer.
     */
    public static function joinUrlFrom(array $meeting): string
    {
        $url = (string) ($meeting['joinWebUrl'] ?? ($meeting['joinUrl'] ?? ''));
        if ($url === '' || strlen($url) > 1000) {
            return '';
        }
        $parts = parse_url($url);
        if (is_array($parts) === false || ($parts['scheme'] ?? '') !== 'https') {
            return '';
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        // Microsoft's commercial join hosts only. (The US government clouds use
        // their own Graph address too, which this class does not call, so their
        // join hosts cannot arrive here.)
        if ($host === 'teams.microsoft.com' || $host === 'teams.live.com') {
            return $url;
        }

        return '';
    }

    // =========================================================================
    // 🌐 Talking to Microsoft
    // =========================================================================

    /**
     * Swap the code for keys. Null on any failure; the caller says so.
     *
     * @return array<string, mixed>|null
     */
    public static function exchangeCode(array $app, string $code, string $redirectUri): ?array
    {
        return self::tokenRequest(
            (string) $app['tenantId'],
            self::codeExchangeFields((string) $app['clientId'], (string) $app['clientSecret'], $code, $redirectUri)
        );
    }

    /**
     * Who the connected account is (`id`, `mail`, `userPrincipalName`).
     *
     * @return array<string, mixed>|null
     */
    public static function fetchMe(string $accessToken): ?array
    {
        $answer = self::graph('GET', '/me?$select=id,mail,userPrincipalName', $accessToken, null);

        return ($answer !== null && $answer['code'] === 200) ? $answer['body'] : null;
    }

    /**
     * Create a meeting in the connected person's own account.
     *
     * @param array<string, string> $payload From meetingPayload().
     *
     * @return array<string, mixed>|null Graph's answer, or null on failure.
     */
    public static function createMeeting(string $accessToken, array $payload): ?array
    {
        $answer = self::graph('POST', '/me/onlineMeetings', $accessToken, $payload);
        if ($answer === null || $answer['code'] < 200 || $answer['code'] >= 300) {
            return null;
        }

        return $answer['body'];
    }

    /**
     * Ask Microsoft to delete a meeting from the connected person's account.
     * True only when Microsoft said it did (or that it was already gone).
     */
    public static function deleteMeeting(string $accessToken, string $meetingId): bool
    {
        $answer = self::graph('DELETE', '/me/onlineMeetings/' . rawurlencode($meetingId), $accessToken, null);

        return $answer !== null && (($answer['code'] >= 200 && $answer['code'] < 300) || $answer['code'] === 404);
    }

    /**
     * The person's connection, with a key that is fresh enough to use, or
     * null when they have none or it can no longer be used (Microsoft
     * refused the refresh, or the stored key cannot be opened). A refreshed
     * key is stored again, sealed, with its new expiry.
     *
     * @return array{accountID: int, accessToken: string, teamsUserId: string}|null
     */
    public static function loadValidAccount(\mysqli $db, int $siteId, int $userId): ?array
    {
        $stmt = $db->prepare(
            'SELECT `accountID`, `teamsUserId`, `refreshTokenEnc`, `accessTokenEnc`, `accessTokenExpiresAt` '
            . 'FROM `tblTeamsAccount` WHERE `siteID` = ? AND `userID` = ? LIMIT 1'
        );
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('ii', $siteId, $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row === null) {
            return null;
        }

        $access    = $row['accessTokenEnc'] !== null ? (string) (SecretSettings::open((string) $row['accessTokenEnc']) ?? '') : '';
        $expiresAt = (int) (I18n::momentTimestamp($row['accessTokenExpiresAt'] !== null ? (string) $row['accessTokenExpiresAt'] : null) ?? 0);
        $now       = time();

        if (self::needsRefresh($access, $expiresAt, $now) === true) {
            $app = self::appCredentials(App::settings());
            $refresh = (string) (SecretSettings::open((string) $row['refreshTokenEnc']) ?? '');
            if ($app === null || $refresh === '') {
                return null;
            }
            $body = self::tokenRequest($app['tenantId'], self::refreshFields($app['clientId'], $app['clientSecret'], $refresh));
            if ($body === null || is_string($body['access_token'] ?? null) === false || $body['access_token'] === '') {
                return null;
            }
            $access     = (string) $body['access_token'];
            $newRefresh = is_string($body['refresh_token'] ?? null) === true && $body['refresh_token'] !== '' ? (string) $body['refresh_token'] : $refresh;
            $expiresAt  = self::expiresAtFrom($body, $now);

            $accessSealed  = SecretSettings::seal($access);
            $refreshSealed = SecretSettings::seal($newRefresh);
            if ($accessSealed !== null && $refreshSealed !== null) {
                $expiresUtc = gmdate('Y-m-d H:i:s', $expiresAt);
                $accountId  = (int) $row['accountID'];
                $u = $db->prepare(
                    'UPDATE `tblTeamsAccount` SET `accessTokenEnc` = ?, `refreshTokenEnc` = ?, `accessTokenExpiresAt` = ? WHERE `accountID` = ?'
                );
                if ($u !== false) {
                    $u->bind_param('sssi', $accessSealed, $refreshSealed, $expiresUtc, $accountId);
                    $u->execute();
                    $u->close();
                }
            }
            // A key that could not be sealed is still used for THIS request
            // and simply not stored; the next request refreshes again.
        }

        return [
            'accountID'   => (int) $row['accountID'],
            'accessToken' => $access,
            'teamsUserId' => (string) $row['teamsUserId'],
        ];
    }

    /**
     * POST a form to Microsoft's key address for this tenant.
     *
     * @param array<string, string> $fields
     *
     * @return array<string, mixed>|null
     */
    private static function tokenRequest(string $tenantId, array $fields): ?array
    {
        if (self::tenantIsUsable($tenantId) === false) {
            return null;
        }
        $ch = curl_init(self::LOGIN_BASE . rawurlencode($tenantId) . '/oauth2/v2.0/token');
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($fields));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/x-www-form-urlencoded']);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // No curl_close(): the handle is an object freed when it goes out of scope (#673).
        if ($body === false || $code !== 200) {
            return null;
        }
        $decoded = json_decode((string) $body, true);

        return is_array($decoded) === true ? $decoded : null;
    }

    /**
     * One request to Graph. Answers the status code and the decoded body
     * (an empty array when there is none), or null when nothing came back.
     *
     * @param array<string, mixed>|null $json
     *
     * @return array{code: int, body: array<string, mixed>}|null
     */
    private static function graph(string $method, string $path, string $accessToken, ?array $json): ?array
    {
        $ch = curl_init(self::GRAPH_BASE . $path);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        $headers = ['Authorization: Bearer ' . $accessToken, 'Accept: application/json'];
        if ($json !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) json_encode($json));
            $headers[] = 'Content-Type: application/json';
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($body === false || $code === 0) {
            return null;
        }
        $decoded = json_decode((string) $body, true);

        return ['code' => $code, 'body' => is_array($decoded) === true ? $decoded : []];
    }
}
