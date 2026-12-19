<?php
// Path: _core/LinkedFiles.php
/**
 * -----------------------------------------------------------------------------
 * Linking a file kept at Microsoft or Google into Documents 🔗📎
 * -----------------------------------------------------------------------------
 * A person connects their OWN Microsoft account (OneDrive, and the SharePoint
 * behind a work or school OneDrive) or their OWN Google account (Drive), picks
 * one file, and the Documents library keeps ONLY the file's web address and a
 * title. The file is never downloaded, so nothing is copied and nothing can go
 * stale on this portal's side: whoever opens the link gets what is there now.
 *
 * WHAT IT WILL NEVER DO (and how that is kept true, not just promised)
 * -----------------------------------------------------------------------------
 *   - COPY THE FILE. No call here asks a company for a file's contents. The
 *     only things fetched are a name, a size, a type, the web address and who
 *     the file is shared with.
 *   - WIDEN SHARING. The only permissions asked for are read-only, so a
 *     company would refuse any attempt to change who can open a file:
 *         Microsoft   Files.Read  (and offline_access, which only lets the
 *                     portal renew the short-lived key without the person
 *                     there). NOT Files.ReadWrite, NOT Files.Read.All.
 *         Google      drive.file  (reaches only the files the person picks
 *                     in Google's own picker, and nothing else in their Drive).
 *     Every request made here is a GET, except the two that exchange or renew
 *     a sign-in key (a POST to the company's token address).
 *     `tools/linked-files-selftest.php` reads the stand-in's log and fails if
 *     any other kind of request appears.
 *   - TELL THE PERSON THE FILE IS SAFE TO SHARE WHEN IT IS NOT. Before a file is
 *     added the portal asks the company who can already open it and gives one
 *     of four answers, `anyone`, `organisation`, `people` or `unknown`. Anything
 *     but `anyone` puts a warning in front of the person, and they must tick a
 *     box to say they have read it. The portal cannot fix the sharing itself
 *     (see above); the warning says who can.
 *
 * WHAT THE FOUR ANSWERS ARE BASED ON, AND WHERE THEY ARE WEAK
 * -----------------------------------------------------------------------------
 * The Documents library is open to every signed-in member of the organisation.
 * So the question is "could any member open this?", and the portal can only
 * answer from what the company tells the connected person:
 *   - Microsoft: the file's list of permissions. A sharing link of scope
 *     `anonymous` is `anyone`; `organization` is `organisation`; anything else
 *     is `people`. If the company refuses to show the list, the answer is
 *     `unknown`.
 *   - Google: the file's `permissions`. A permission of type `anyone` is
 *     `anyone`; `domain` is `organisation`; the rest is `people`. Google shows
 *     the list only to somebody who may edit the file, so for a file the person
 *     can merely read, the answer is `unknown`.
 * It cannot see WHO the members are, so it cannot say "everyone in this
 * organisation is inside that company". That is why `organisation` still warns.
 * The answer is a snapshot of the moment it was asked, kept with the time, and
 * is asked again only when somebody presses "Check sharing again".
 * This could not be tried against the real companies from where this was
 * written; it is tested against stand-ins that answer in the shapes the
 * companies document. See the help page for what to check on first use.
 *
 * WHERE THE KEYS LIVE
 * -----------------------------------------------------------------------------
 * The sign-in keys the company hands over for a person are encrypted with the
 * portal's own secret routine (`encrypt_setting`) in `tblFileLinkAccount`, one
 * row per person, organisation and company, like `Zoom` does. The two companies'
 * app details (client number, secret, and for Google a picker key) are
 * installation-wide settings read through `InstallationSettings`, because an
 * organisation's administrator must not be able to point the whole installation
 * at an app of their own. Nothing here writes a key to any log.
 *
 * WHAT THIS CLASS DOES NOT DO
 * -----------------------------------------------------------------------------
 *   - It does not reach SharePoint document libraries that are not in the
 *     person's own OneDrive: that needs `Files.Read.All`, a wider permission
 *     than this feature asks for.
 *   - It cannot check that a person who opens the link is allowed to. The
 *     company decides that, every time.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://learn.microsoft.com/en-us/graph/api/driveitem-list-permissions
 * @link      https://developers.google.com/drive/api/guides/api-specific-auth
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

final class LinkedFiles
{
    // 🏷️ The two companies
    public const MICROSOFT = 'microsoft';
    public const GOOGLE    = 'google';
    public const PROVIDERS = [self::MICROSOFT, self::GOOGLE];

    // 🛡️ Who could open a file when it was last checked, widest first.
    public const ANYONE       = 'anyone';
    public const ORGANISATION = 'organisation';
    public const PEOPLE       = 'people';
    public const UNKNOWN      = 'unknown';
    public const VERDICTS     = [self::ANYONE, self::ORGANISATION, self::PEOPLE, self::UNKNOWN];

    /** Read-only, and no wider than needed. See the header: this list is pinned by the self-test. */
    public const SCOPES = [
        self::MICROSOFT => 'Files.Read offline_access',
        self::GOOGLE    => 'https://www.googleapis.com/auth/drive.file',
    ];

    /**
     * The WIDER read permissions asked for only in 'wide' mode (D-266). Each is
     * still read-only. Pinned by the self-test like SCOPES.
     */
    public const WIDE_SCOPES = [
        self::MICROSOFT => 'Files.Read.All Sites.Read.All offline_access',
        self::GOOGLE    => 'https://www.googleapis.com/auth/drive.readonly',
    ];

    /** The word in a stored scope list that shows the wider permission was really granted. */
    private const WIDE_MARKER = [
        self::MICROSOFT => 'files.read.all',
        self::GOOGLE    => 'drive.readonly',
    ];

    /** The three modes, narrowest first. A later one is wider than an earlier one. */
    public const MODES = ['links', 'named', 'wide'];

    private const MS_LOGIN_BASE = 'https://login.microsoftonline.com/';
    private const MS_GRAPH      = 'https://graph.microsoft.com/v1.0';
    private const G_AUTH        = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const G_TOKEN       = 'https://oauth2.googleapis.com/token';
    private const G_DRIVE       = 'https://www.googleapis.com/drive/v3';

    /** What the portal asks the company to describe about a file, and nothing else. */
    private const MS_ITEM_FIELDS = 'id,name,size,webUrl,file,folder,lastModifiedDateTime';
    private const G_FILE_FIELDS  = 'id,name,mimeType,size,webViewLink,shared,trashed,permissions(type,role)';

    /** The only web hosts a stored link may point at, per company (a dot first = that name and any ending in it). */
    private const LINK_HOSTS = [
        self::MICROSOFT => ['.sharepoint.com', '.sharepoint.us', '.sharepoint.de', '.sharepoint.cn', 'onedrive.live.com', '1drv.ms'],
        self::GOOGLE    => ['drive.google.com', 'docs.google.com'],
    ];

    // ⚙️ =========================================================================
    // Settings (installation-wide only)
    // ===========================================================================

    /**
     * One installation-wide setting, or '' when none. Never the open
     * organisation's own row: an organisation must not choose the app that
     * every organisation's members are sent to.
     */
    private static function setting(string $dotKey): string
    {
        $value = InstallationSettings::value($dotKey);

        return is_string($value) === true ? trim($value) : '';
    }

    /** Is linking switched on for this installation? Off until a global administrator says so. */
    public static function enabled(): bool
    {
        return self::setting('fileLinks.enabled') === '1';
    }

    /**
     * 🔒 The mode the INSTALLATION has chosen, and the only place it is read.
     * 'wide' counts only when a global administrator also ticked the warning
     * (`fileLinks.wideAcknowledged`); without that it is treated as 'named'.
     * Anything unreadable or unknown is 'named', the default.
     */
    public static function installationMode(): string
    {
        $mode = self::setting('fileLinks.mode');
        if (in_array($mode, self::MODES, true) === false) {
            return 'named';
        }
        if ($mode === 'wide' && self::setting('fileLinks.wideAcknowledged') !== '1') {
            return 'named';
        }

        return $mode;
    }

    /**
     * 🔒 The mode in force for ONE organisation: the installation's, or the
     * organisation's own when that is the same or NARROWER, never wider
     * (D-266, D-013). An organisation's own row that is unknown or wider is
     * ignored. The organisation's row is read here, not from the merged
     * settings, so the rule cannot be bypassed by the merge.
     */
    public static function modeFor(\mysqli $db, int $siteId): string
    {
        $installation = self::installationMode();
        $own          = '';
        $stmt         = $db->prepare('SELECT `settingValue` FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ? LIMIT 1');
        if ($stmt !== false) {
            $key = 'fileLinks.orgMode';
            $stmt->bind_param('si', $key, $siteId);
            $stmt->execute();
            $value = null;
            $stmt->bind_result($value);
            if ($stmt->fetch() === true && is_string($value) === true) {
                $own = trim($value);
            }
            $stmt->close();
        }
        if (in_array($own, self::MODES, true) === false) {
            return $installation;
        }

        return array_search($own, self::MODES, true) <= array_search($installation, self::MODES, true) ? $own : $installation;
    }

    /** The sign-in permission list asked for in this mode. */
    public static function scopeFor(string $provider, string $mode): string
    {
        if ($mode === 'wide' && isset(self::WIDE_SCOPES[$provider]) === true) {
            return self::WIDE_SCOPES[$provider];
        }

        return self::SCOPES[$provider] ?? '';
    }

    /** Has this stored connection really been given the wider permission? */
    public static function connectionIsWide(string $provider, string $storedScopes): bool
    {
        return isset(self::WIDE_MARKER[$provider]) === true
            && str_contains(strtolower($storedScopes), self::WIDE_MARKER[$provider]) === true;
    }

    /** Has the installation filled in everything that company needs? */
    public static function providerReady(string $provider): bool
    {
        if (self::enabled() === false) {
            return false;
        }
        if ($provider === self::MICROSOFT) {
            return self::setting('fileLinks.microsoft.clientID') !== ''
                && self::setting('fileLinks.microsoft.clientSecret') !== ''
                && self::tenant() !== '';
        }
        if ($provider === self::GOOGLE) {
            // The picker also needs a browser key and the project number.
            return self::setting('fileLinks.google.clientID') !== ''
                && self::setting('fileLinks.google.clientSecret') !== ''
                && self::setting('fileLinks.google.apiKey') !== ''
                && self::setting('fileLinks.google.appID') !== '';
        }

        return false;
    }

    /** @return list<string> The companies that are ready, in the order shown. */
    public static function readyProviders(?\mysqli $db = null, ?int $siteId = null): array
    {
        // 'links' mode: pasted addresses only, so no connected account is offered.
        if ($db !== null && $siteId !== null && self::modeFor($db, $siteId) === 'links') {
            return [];
        }

        return array_values(array_filter(self::PROVIDERS, static fn (string $p): bool => self::providerReady($p)));
    }

    /**
     * The Microsoft directory the app is registered in: `common` (any work,
     * school or personal account), `organizations`, `consumers`, a directory's
     * number or its domain name. Anything else is refused, because it goes
     * straight into an address.
     */
    public static function tenant(): string
    {
        $t = self::setting('fileLinks.microsoft.tenant');
        if ($t === '') {
            return 'common';
        }

        return preg_match('/^[A-Za-z0-9][A-Za-z0-9.\-]{0,252}$/', $t) === 1 ? $t : '';
    }

    /** What the Google picker needs in the page: a browser key and the project number. Never the secret. */
    public static function googlePickerSettings(): array
    {
        return [
            'apiKey' => self::setting('fileLinks.google.apiKey'),
            'appId'  => self::setting('fileLinks.google.appID'),
        ];
    }

    public static function providerName(string $provider): string
    {
        return $provider === self::MICROSOFT ? 'Microsoft (OneDrive and SharePoint)' : ($provider === self::GOOGLE ? 'Google Drive' : '');
    }

    // 🧾 =========================================================================
    // Plain checks on what comes back from outside
    // ===========================================================================

    /** Is this a number a company could have given for a file or folder of that company? */
    public static function idLooksValid(string $provider, string $id): bool
    {
        if ($provider === self::MICROSOFT) {
            return preg_match('/^[A-Za-z0-9!_\-.=]{1,200}$/', $id) === 1;
        }

        return $provider === self::GOOGLE && preg_match('/^[A-Za-z0-9_\-]{10,120}$/', $id) === 1;
    }

    /**
     * A web address fit to store and to send a member's browser to: https, no
     * user name or password, no control characters, at most 2000 bytes, and on
     * one of that company's own hosts. Anything else is null. Applied when a
     * link is stored AND again when it is shown or followed, so a row written
     * any other way is held to the same rule.
     */
    public static function acceptableLink(string $provider, string $url): ?string
    {
        if (isset(self::LINK_HOSTS[$provider]) === false || $url === '' || strlen($url) > 2000) {
            return null;
        }
        if (preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        if ($parts === false || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return null;
        }
        if (isset($parts['user']) === true || isset($parts['pass']) === true || isset($parts['port']) === true) {
            return null;
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '') {
            return null;
        }
        foreach (self::LINK_HOSTS[$provider] as $allowed) {
            if ($allowed[0] === '.' ? str_ends_with($host, $allowed) : $host === $allowed) {
                return $url;
            }
        }

        return null;
    }

    /**
     * Who could open the file, from Microsoft's list of permissions. PURE.
     *
     * @param array<int, mixed>|null $permissions null when the company would not say.
     */
    public static function verdictFromMicrosoft(?array $permissions): string
    {
        if ($permissions === null) {
            return self::UNKNOWN;
        }
        $rank = self::PEOPLE;
        foreach ($permissions as $permission) {
            if (is_array($permission) === false) {
                continue;
            }
            $link  = $permission['link'] ?? null;
            $scope = is_array($link) === true ? strtolower((string) ($link['scope'] ?? '')) : '';
            if ($scope === 'anonymous') {
                return self::ANYONE;
            }
            if ($scope === 'organization') {
                $rank = self::ORGANISATION;
            }
        }

        return $rank;
    }

    /**
     * Who could open the file, from Google's file description. PURE.
     *
     * @param array<string, mixed> $file
     */
    public static function verdictFromGoogle(array $file): string
    {
        $permissions = $file['permissions'] ?? null;
        if (is_array($permissions) === false) {
            // Google lists permissions only to somebody who may edit the file. A file it says is not
            // shared at all is only the owner's; anything else we cannot tell.
            return ($file['shared'] ?? null) === false ? self::PEOPLE : self::UNKNOWN;
        }
        $rank = self::PEOPLE;
        foreach ($permissions as $permission) {
            $type = is_array($permission) === true ? strtolower((string) ($permission['type'] ?? '')) : '';
            if ($type === 'anyone') {
                return self::ANYONE;
            }
            if ($type === 'domain') {
                $rank = self::ORGANISATION;
            }
        }

        return $rank;
    }

    /** The warning to put in front of the person, in plain words; '' when none is needed. */
    public static function warningFor(string $verdict): string
    {
        switch ($verdict) {
            case self::ANYONE:
                return '';
            case self::ORGANISATION:
                return 'Only people inside the company or school that owns this file can open it. A member of this '
                    . 'organisation who is not part of that company or school will be refused when they press the link. '
                    . 'This portal cannot change that: it never changes who can open a file.';
            case self::PEOPLE:
                return 'This file is shared only with named people, or with nobody but its owner. Most members will be '
                    . 'refused when they press the link. This portal cannot change that: it never changes who can open a file.';
            default:
                return 'The portal could not find out who can open this file, so it cannot say whether the members who '
                    . 'will see this link are able to open it. This portal never changes who can open a file.';
        }
    }

    /** A short label for a list of documents; '' for a file anybody with the link can open. */
    public static function shortLabelFor(string $verdict): string
    {
        return match ($verdict) {
            self::ORGANISATION => 'Opens only for people in the owner\'s company or school',
            self::PEOPLE       => 'Shared with named people only',
            self::UNKNOWN      => 'Who can open it is not known',
            default            => '',
        };
    }

    // 🔐 =========================================================================
    // Signing in (the person's own account)
    // ===========================================================================

    /** The company's sign-in page address for this person, or null when not set up. */
    public static function authorizeUrl(string $provider, string $redirectUri, string $state, string $mode = 'named'): ?string
    {
        if (self::providerReady($provider) === false || $redirectUri === '' || $mode === 'links') {
            return null;
        }
        if ($provider === self::MICROSOFT) {
            return self::MS_LOGIN_BASE . self::tenant() . '/oauth2/v2.0/authorize?' . http_build_query([
                'client_id'     => self::setting('fileLinks.microsoft.clientID'),
                'response_type' => 'code',
                'redirect_uri'  => $redirectUri,
                'response_mode' => 'query',
                'scope'         => self::scopeFor(self::MICROSOFT, $mode),
                'state'         => $state,
                // Always show the account picker: a person on a shared computer must not
                // be connected to whichever account the browser last used.
                'prompt'        => 'select_account',
            ], '', '&', PHP_QUERY_RFC3986);
        }

        return self::G_AUTH . '?' . http_build_query([
            'client_id'     => self::setting('fileLinks.google.clientID'),
            'response_type' => 'code',
            'redirect_uri'  => $redirectUri,
            'scope'         => self::scopeFor(self::GOOGLE, $mode),
            'state'         => $state,
            // offline + consent: without both Google gives no renewal key the second time.
            'access_type'   => 'offline',
            'prompt'        => 'consent select_account',
            // Deliberately NOT include_granted_scopes: it would add whatever this person once
            // agreed to for another app, and the point is to ask for nothing wider.
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Trade the one-time code for keys.
     *
     * @return array{access:string, refresh:string, expiresIn:int, scope:string}|null
     */
    public static function exchangeCode(string $provider, string $code, string $redirectUri): ?array
    {
        return self::tokenRequest($provider, [
            'grant_type'   => 'authorization_code',
            'code'         => $code,
            'redirect_uri' => $redirectUri,
        ]);
    }

    /** @return array{access:string, refresh:string, expiresIn:int, scope:string}|null */
    private static function tokenRequest(string $provider, array $params): ?array
    {
        if ($provider === self::MICROSOFT) {
            $url    = self::MS_LOGIN_BASE . self::tenant() . '/oauth2/v2.0/token';
            $params += ['client_id' => self::setting('fileLinks.microsoft.clientID'), 'client_secret' => self::setting('fileLinks.microsoft.clientSecret')];
            // Ask again for the same scope on renewal: it keeps the new key no wider.
            $params['scope'] = self::SCOPES[self::MICROSOFT];
        } elseif ($provider === self::GOOGLE) {
            $url    = self::G_TOKEN;
            $params += ['client_id' => self::setting('fileLinks.google.clientID'), 'client_secret' => self::setting('fileLinks.google.clientSecret')];
        } else {
            return null;
        }
        $reply = self::send('POST', $url, ['Content-Type: application/x-www-form-urlencoded'], http_build_query($params));
        if ($reply === null || $reply['status'] !== 200 || is_array($reply['json']) === false) {
            return null;
        }
        $access = (string) ($reply['json']['access_token'] ?? '');
        if ($access === '') {
            return null;
        }

        return [
            'access'    => $access,
            'refresh'   => (string) ($reply['json']['refresh_token'] ?? ''),
            'expiresIn' => max(60, (int) ($reply['json']['expires_in'] ?? 3599)),
            'scope'     => substr((string) ($reply['json']['scope'] ?? ''), 0, 500),
        ];
    }

    /** What to show a person to tell them which account is connected, and the company's number for it. @return array{label:string, id:string}|null */
    public static function whoAmI(string $provider, string $accessToken): ?array
    {
        if ($provider === self::MICROSOFT) {
            $reply = self::graph('/me/drive?$select=id,driveType,owner', $accessToken);
            if ($reply === null) {
                return null;
            }
            $user = $reply['owner']['user'] ?? [];
            $name = trim((string) ($user['displayName'] ?? ''));
            if ($name === '') {
                $name = trim((string) ($user['email'] ?? ''));
            }

            return ['label' => mb_substr($name !== '' ? $name : 'Microsoft account', 0, 255), 'id' => substr((string) ($reply['id'] ?? ''), 0, 190)];
        }
        $reply = self::send('GET', self::G_DRIVE . '/about?fields=' . rawurlencode('user(displayName,emailAddress,permissionId)'), ['Authorization: Bearer ' . $accessToken]);
        if ($reply === null || $reply['status'] !== 200 || is_array($reply['json']) === false) {
            return null;
        }
        $user  = is_array($reply['json']['user'] ?? null) === true ? $reply['json']['user'] : [];
        $label = trim((string) ($user['emailAddress'] ?? ''));
        if ($label === '') {
            $label = trim((string) ($user['displayName'] ?? ''));
        }

        return ['label' => mb_substr($label !== '' ? $label : 'Google account', 0, 255), 'id' => substr((string) ($user['permissionId'] ?? ''), 0, 190)];
    }

    // 💾 =========================================================================
    // A person's stored connection
    // ===========================================================================

    /** @return array<string, mixed>|null The row, or null when this person has not connected that company here. */
    public static function connection(\mysqli $db, int $siteId, int $userId, string $provider): ?array
    {
        $stmt = $db->prepare(
            'SELECT `accountID`, `providerAccountID`, `accountLabel`, `refreshTokenEnc`, `accessTokenEnc`, `accessTokenExpiresAtUtc`, `scopes`, `updatedAt` '
            . 'FROM `tblFileLinkAccount` WHERE `siteID` = ? AND `userID` = ? AND `provider` = ? LIMIT 1'
        );
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('iis', $siteId, $userId, $provider);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return $row === false ? null : $row;
    }

    /** Store (or replace) the person's connection. Keys are encrypted before they touch the database. */
    public static function saveConnection(\mysqli $db, int $siteId, int $userId, string $provider, array $tokens, string $label, string $providerAccountId): bool
    {
        $refresh = (string) $tokens['refresh'];
        if ($refresh === '') {
            return false; // Without a renewal key the connection would die within the hour.
        }
        $refreshEnc = encrypt_setting($refresh);
        $accessEnc  = encrypt_setting((string) $tokens['access']);
        $expires    = gmdate('Y-m-d H:i:s', time() + (int) $tokens['expiresIn']);
        $scope      = (string) $tokens['scope'];
        $stmt = $db->prepare(
            'INSERT INTO `tblFileLinkAccount` (`siteID`, `userID`, `provider`, `providerAccountID`, `accountLabel`, `refreshTokenEnc`, `accessTokenEnc`, `accessTokenExpiresAtUtc`, `scopes`) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE `providerAccountID` = VALUES(`providerAccountID`), `accountLabel` = VALUES(`accountLabel`), '
            . '`refreshTokenEnc` = VALUES(`refreshTokenEnc`), `accessTokenEnc` = VALUES(`accessTokenEnc`), '
            . '`accessTokenExpiresAtUtc` = VALUES(`accessTokenExpiresAtUtc`), `scopes` = VALUES(`scopes`)'
        );
        if ($stmt === false) {
            return false;
        }
        $stmt->bind_param('iisssssss', $siteId, $userId, $provider, $providerAccountId, $label, $refreshEnc, $accessEnc, $expires, $scope);
        $ok = $stmt->execute();
        $stmt->close();

        return $ok;
    }

    public static function disconnect(\mysqli $db, int $siteId, int $userId, string $provider): void
    {
        $stmt = $db->prepare('DELETE FROM `tblFileLinkAccount` WHERE `siteID` = ? AND `userID` = ? AND `provider` = ?');
        if ($stmt !== false) {
            $stmt->bind_param('iis', $siteId, $userId, $provider);
            $stmt->execute();
            $stmt->close();
        }
    }

    /**
     * A key good for the next minute, renewing it first if it is not. Null when
     * the person must connect again (the company refused the renewal, or the
     * installation no longer has the app details).
     */
    public static function accessToken(\mysqli $db, int $siteId, int $userId, string $provider): ?string
    {
        $row = self::connection($db, $siteId, $userId, $provider);
        if ($row === null || self::providerReady($provider) === false) {
            return null;
        }
        // 🔒 The mode decides whether a stored connection may be used at all
        //    (D-266): none in 'links' mode, and in 'wide' mode only one that
        //    was really given the wider permission, so a person who connected
        //    before the change must agree again.
        $mode = self::modeFor($db, $siteId);
        if ($mode === 'links' || ($mode === 'wide' && self::connectionIsWide($provider, (string) ($row['scopes'] ?? '')) === false)) {
            return null;
        }
        $access  = $row['accessTokenEnc'] !== null ? decrypt_setting((string) $row['accessTokenEnc']) : '';
        $expires = $row['accessTokenExpiresAtUtc'] !== null ? (int) strtotime((string) $row['accessTokenExpiresAtUtc'] . ' UTC') : 0;
        if ($access !== '' && $expires - time() >= 60) {
            return $access;
        }
        $refresh = decrypt_setting((string) $row['refreshTokenEnc']);
        if ($refresh === '') {
            return null;
        }
        $new = self::tokenRequest($provider, ['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
        if ($new === null) {
            return null;
        }
        // Microsoft rotates the renewal key on each use, Google keeps the old one: keep whichever is current.
        $keep       = $new['refresh'] !== '' ? $new['refresh'] : $refresh;
        $accessEnc  = encrypt_setting($new['access']);
        $refreshEnc = encrypt_setting($keep);
        $until      = gmdate('Y-m-d H:i:s', time() + $new['expiresIn']);
        $id         = (int) $row['accountID'];
        $stmt = $db->prepare('UPDATE `tblFileLinkAccount` SET `accessTokenEnc` = ?, `refreshTokenEnc` = ?, `accessTokenExpiresAtUtc` = ? WHERE `accountID` = ?');
        if ($stmt !== false) {
            $stmt->bind_param('sssi', $accessEnc, $refreshEnc, $until, $id);
            $stmt->execute();
            $stmt->close();
        }

        return $new['access'];
    }

    // 📂 =========================================================================
    // Microsoft: browsing the person's own OneDrive
    // ===========================================================================

    /**
     * One page of a folder (or of a search) in the person's OneDrive.
     *
     * @return array{items:list<array{id:string,name:string,isFolder:bool,size:int}>, hasMore:bool}|null
     */
    public static function microsoftList(string $accessToken, ?string $folderId, string $search): ?array
    {
        $select = '$select=' . rawurlencode(self::MS_ITEM_FIELDS) . '&$top=50';
        if ($search !== '') {
            $q    = str_replace("'", "''", mb_substr($search, 0, 100));
            $path = "/me/drive/root/search(q='" . rawurlencode($q) . "')?" . $select;
        } elseif ($folderId !== null && $folderId !== '') {
            $path = '/me/drive/items/' . rawurlencode($folderId) . '/children?' . $select . '&$orderby=name';
        } else {
            $path = '/me/drive/root/children?' . $select . '&$orderby=name';
        }
        $reply = self::graph($path, $accessToken);
        if ($reply === null || is_array($reply['value'] ?? null) === false) {
            return null;
        }
        $items = [];
        foreach ($reply['value'] as $item) {
            if (is_array($item) === false || is_string($item['id'] ?? null) === false || self::idLooksValid(self::MICROSOFT, $item['id']) === false) {
                continue;
            }
            $items[] = [
                'id'       => $item['id'],
                'name'     => mb_substr((string) ($item['name'] ?? ''), 0, 255),
                'isFolder' => isset($item['folder']) === true,
                'size'     => (int) ($item['size'] ?? 0),
            ];
        }

        return ['items' => $items, 'hasMore' => isset($reply['@odata.nextLink']) === true];
    }

    /**
     * Everything the portal keeps about one chosen file, read from the company
     * rather than from anything the person's browser sent, with who can open it.
     *
     * @return array{name:string, url:string, mime:string, size:int, verdict:string}|null null when the file cannot be linked
     */
    public static function describeFile(string $provider, string $accessToken, string $itemId): ?array
    {
        if (self::idLooksValid($provider, $itemId) === false) {
            return null;
        }
        if ($provider === self::MICROSOFT) {
            $item = self::graph('/me/drive/items/' . rawurlencode($itemId) . '?$select=' . rawurlencode(self::MS_ITEM_FIELDS), $accessToken);
            if ($item === null || isset($item['folder']) === true) {
                return null; // a folder is not a file
            }
            $url = self::acceptableLink(self::MICROSOFT, (string) ($item['webUrl'] ?? ''));
            if ($url === null) {
                return null;
            }
            $perms   = self::graph('/me/drive/items/' . rawurlencode($itemId) . '/permissions', $accessToken);
            $verdict = self::verdictFromMicrosoft($perms !== null && is_array($perms['value'] ?? null) === true ? $perms['value'] : null);

            return [
                'name'    => mb_substr((string) ($item['name'] ?? ''), 0, 255),
                'url'     => $url,
                'mime'    => mb_substr((string) ($item['file']['mimeType'] ?? ''), 0, 100),
                'size'    => (int) ($item['size'] ?? 0),
                'verdict' => $verdict,
            ];
        }
        if ($provider === self::GOOGLE) {
            $reply = self::send('GET', self::G_DRIVE . '/files/' . rawurlencode($itemId) . '?supportsAllDrives=true&fields=' . rawurlencode(self::G_FILE_FIELDS), ['Authorization: Bearer ' . $accessToken]);
            if ($reply === null || $reply['status'] !== 200 || is_array($reply['json']) === false) {
                return null;
            }
            $file = $reply['json'];
            if (($file['trashed'] ?? false) === true || strpos((string) ($file['mimeType'] ?? ''), 'application/vnd.google-apps.folder') === 0) {
                return null;
            }
            $url = self::acceptableLink(self::GOOGLE, (string) ($file['webViewLink'] ?? ''));
            if ($url === null) {
                return null;
            }

            return [
                'name'    => mb_substr((string) ($file['name'] ?? ''), 0, 255),
                'url'     => $url,
                'mime'    => mb_substr((string) ($file['mimeType'] ?? ''), 0, 100),
                'size'    => (int) ($file['size'] ?? 0),
                'verdict' => self::verdictFromGoogle($file),
            ];
        }

        return null;
    }

    // 🌐 =========================================================================
    // The only two ways this class talks to a company
    // ===========================================================================

    /** A GET to Microsoft Graph; the decoded answer, or null on any failure. @return array<string, mixed>|null */
    private static function graph(string $path, string $accessToken): ?array
    {
        $reply = self::send('GET', self::MS_GRAPH . $path, ['Authorization: Bearer ' . $accessToken]);
        if ($reply === null || $reply['status'] !== 200 || is_array($reply['json']) === false) {
            return null;
        }

        return $reply['json'];
    }

    /**
     * One request. GET, or POST for the token address only. Certificates are
     * checked (curl's default is left alone) and any proxy the server's own
     * settings name is honoured, which is how the self-test puts a stand-in
     * where the company is. A failure is null: the reply's words are never put in
     * a log, because an error body can echo the key it was sent.
     *
     * @param list<string> $headers
     *
     * @return array{status:int, json:mixed}|null
     */
    private static function send(string $method, string $url, array $headers, ?string $body = null): ?array
    {
        if (function_exists('curl_init') === false || ($method !== 'GET' && $method !== 'POST')) {
            return null;
        }
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array_merge(['Accept: application/json'], $headers));
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, (string) $body);
        }
        $raw    = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($raw === false) {
            return null;
        }

        return ['status' => $status, 'json' => json_decode((string) $raw, true)];
    }
}
