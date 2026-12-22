<?php
// Path: _core/DocumentLinks.php
/**
 * -----------------------------------------------------------------------------
 * Document links: a document that lives in SharePoint, OneDrive or Google Drive 🔗
 * -----------------------------------------------------------------------------
 * The ONE place that decides whether an address typed into the Documents
 * "Link to a file" form is a genuine share address of one of those services,
 * what its tidy stored form is, what the service is called and which icon it
 * gets. Nothing else under web/ may judge such an address.
 *
 * LINK ONLY, BY DESIGN. The portal never fetches the address, never calls
 * Microsoft or Google, never copies the file and never changes who may open it
 * over there. A person's browser contacts the service only when somebody
 * clicks the link. That is why this class takes text and returns text and
 * touches no network, no database and no setting.
 *
 * WHO MAY SEE A LINKED DOCUMENT inside the portal is exactly who may see an
 * uploaded one: a linked row is an ordinary `tblDocuments` row, so every query
 * that lists documents (library, event page, volunteering page, API list)
 * already applies the same organisation / published / not-deleted rules to it.
 * Seeing the row in the portal does NOT give anybody access in SharePoint or
 * Drive: the service decides that, which the form and the library say plainly.
 *
 * WHAT IS ACCEPTED (and why it is strict). The address must be https, have no
 * "user:password@" part, no backslash (browsers treat `\` like `/`, so
 * `https://evil.example\@drive.google.com` reads differently to a parser and a
 * browser), no non-ASCII or punycode host (look-alike letters), no odd port,
 * and a host that is exactly one of the listed services, or a tenant under
 * `.sharepoint.com`. A look-alike such as `drive.google.com.evil.example`,
 * `evil-sharepoint.com` or `notdrive.google.com` fails because the match is on
 * WHOLE labels at the END of the host, never "contains". The stored address
 * is rebuilt from the parsed parts, never the typed text, with the fragment
 * dropped.
 *
 * Because a stored address is shown as a clickable link, openAddress() judges
 * it AGAIN every time it is read, so a row changed by hand in the database can
 * never turn into a `javascript:` link.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

namespace Portal\Core;

final class DocumentLinks
{
    /** Longest address stored (the column is VARCHAR(1000)). */
    public const MAX_LENGTH = 1000;

    /**
     * The services, keyed by what is stored in `tblDocuments.linkService`.
     * `title` is the default title; `icon` a Font Awesome class pair.
     *
     * @var array<string, array{name:string, title:string, icon:string}>
     */
    public const SERVICES = [
        'sharepoint'  => ['name' => 'SharePoint',    'title' => 'File in SharePoint',    'icon' => 'fa-brands fa-microsoft text-primary'],
        'onedrive'    => ['name' => 'OneDrive',      'title' => 'File in OneDrive',      'icon' => 'fa-brands fa-microsoft text-primary'],
        'googledrive' => ['name' => 'Google Drive',  'title' => 'File in Google Drive',  'icon' => 'fa-brands fa-google-drive text-success'],
        'googledocs'  => ['name' => 'Google Docs, Sheets or Slides', 'title' => 'Google file', 'icon' => 'fa-brands fa-google-drive text-success'],
        // 🇬🇧 A public page on the GOV.UK website (D-291, package U3). Unlike the four above it is open to
        //    everybody, so no "you also need access there" note is true of it.
        'govuk'       => ['name' => 'GOV.UK website','title' => 'GOV.UK page',           'icon' => 'fa-landmark text-primary'],
    ];

    /** The one GOV.UK host. Matched WHOLE, like every other host here: never by its ending. */
    public const GOVUK_HOST = 'www.gov.uk';

    /** Hosts matched whole, mapped to the service they mean. */
    private const EXACT_HOSTS = [
        '1drv.ms'             => 'onedrive',
        'onedrive.live.com'   => 'onedrive',
        'drive.google.com'    => 'googledrive',
        'docs.google.com'     => 'googledocs',
        self::GOVUK_HOST      => 'govuk',
    ];

    /** A SharePoint tenant is `<name>.sharepoint.com` (or `<name>-my.sharepoint.com` for OneDrive for work). */
    private const SHAREPOINT_SUFFIX = '.sharepoint.com';

    /**
     * Judge a typed address.
     *
     * @return array{ok:true, url:string, service:string}|array{ok:false, why:string}
     */
    public static function check(string $typed): array
    {
        $raw = trim($typed);
        if ($raw === '') {
            return ['ok' => false, 'why' => 'Paste the share link of the file or folder.'];
        }
        if (strlen($raw) > self::MAX_LENGTH) {
            return ['ok' => false, 'why' => 'That address is too long to store.'];
        }
        // Printable ASCII only: no spaces, no control characters, no backslash, no accents.
        if (preg_match('/^[\x21-\x7E]+$/', $raw) !== 1 || str_contains($raw, '\\') === true) {
            return ['ok' => false, 'why' => 'That does not look like a share link. Copy it again from SharePoint, OneDrive or Google Drive.'];
        }
        $parts = parse_url($raw);
        if ($parts === false || isset($parts['scheme'], $parts['host']) === false) {
            return ['ok' => false, 'why' => 'That does not look like a web address starting with https://.'];
        }
        if (strtolower((string) $parts['scheme']) !== 'https') {
            return ['ok' => false, 'why' => 'Only secure (https://) share links are accepted.'];
        }
        if (isset($parts['user']) === true || isset($parts['pass']) === true || str_contains((string) strtok(substr($raw, 8), '/?#'), '@') === true) {
            return ['ok' => false, 'why' => 'A share link never contains a user name or password.'];
        }
        if (isset($parts['port']) === true && (int) $parts['port'] !== 443) {
            return ['ok' => false, 'why' => 'That address uses an unusual port, so it was not accepted.'];
        }
        // Google's own redirector (/url?q=...) would pass a member on to any
        // address at all, so it is never a share link.
        $googlePath = strtolower((string) ($parts['path'] ?? ''));
        if (in_array(self::EXACT_HOSTS[strtolower((string) $parts['host'])] ?? '', ['googledrive', 'googledocs'], true) === true
            && ($googlePath === '/url' || str_starts_with($googlePath, '/url/') === true || str_starts_with($googlePath, '/accounts') === true)) {
            return ['ok' => false, 'why' => 'That is not a share link. Copy the link from the Share button in Google Drive.'];
        }
        $host = strtolower((string) $parts['host']);
        if (preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host) !== 1
            || str_contains($host, '..') === true
            || str_contains($host, 'xn--') === true) {
            return ['ok' => false, 'why' => 'That address is not one of the supported services.'];
        }
        $service = self::serviceForHost($host);
        if ($service === null) {
            return ['ok' => false, 'why' => 'Only SharePoint, OneDrive, Google Drive and GOV.UK links can be added here.'];
        }
        $path  = (string) ($parts['path'] ?? '');
        $query = (string) ($parts['query'] ?? '');
        if (($path === '' || $path === '/') && $query === '') {
            return ['ok' => false, 'why' => 'That is the front page of the service, not a file or folder. Copy the share link of the file itself.'];
        }
        $url = 'https://' . $host . $path . ($query !== '' ? '?' . $query : '');
        if (strlen($url) > self::MAX_LENGTH) {
            return ['ok' => false, 'why' => 'That address is too long to store.'];
        }
        return ['ok' => true, 'url' => $url, 'service' => $service];
    }

    /** The service a (lower-case) host belongs to, or null. Whole-label match at the END only. */
    public static function serviceForHost(string $host): ?string
    {
        if (isset(self::EXACT_HOSTS[$host]) === true) {
            return self::EXACT_HOSTS[$host];
        }
        $suffix = self::SHAREPOINT_SUFFIX;
        if (strlen($host) > strlen($suffix) + 1 && str_ends_with($host, $suffix) === true) {
            $tenant = substr($host, 0, -strlen($suffix));
            // Exactly one label in front (`contoso` or `contoso-my`), never a dotted look-alike prefix.
            if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $tenant) === 1) {
                return 'sharepoint';
            }
        }
        return null;
    }

    /**
     * The address to put in a link for a STORED value, or null when it no longer
     * passes the rules (a hand-edited row never becomes a dangerous link).
     */
    public static function openAddress(?string $stored): ?string
    {
        if ($stored === null || $stored === '') {
            return null;
        }
        $r = self::check($stored);
        return $r['ok'] === true ? $r['url'] : null;
    }

    /** Name of a stored service key, or '' when unknown. */
    public static function serviceName(?string $service): string
    {
        return self::SERVICES[(string) $service]['name'] ?? '';
    }

    /** Font Awesome classes for a stored service key. */
    public static function icon(?string $service): string
    {
        return self::SERVICES[(string) $service]['icon'] ?? 'fa-solid fa-link text-muted';
    }

    /** Title used when the person typed none. Never fetched from outside. */
    public static function defaultTitle(string $service): string
    {
        return self::SERVICES[$service]['title'] ?? 'Linked file';
    }

    /**
     * The stored address of a GOV.UK page, built from a path only GovUkPath::isSafe() has passed.
     * The ONE place a GOV.UK address is written, so the host is never taken from anything typed or fetched.
     */
    public static function govUkAddress(string $path): string
    {
        return 'https://' . self::GOVUK_HOST . $path;
    }

    /**
     * The GOV.UK path inside a stored address, or null when it is not a plain GOV.UK page address
     * (another service, a query string, or a path the library would not ask for).
     */
    public static function govUkPathOf(?string $stored): ?string
    {
        $open = self::openAddress($stored);
        if ($open === null || self::serviceForHost((string) parse_url($open, PHP_URL_HOST)) !== 'govuk') {
            return null;
        }
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'ukgov' . DIRECTORY_SEPARATOR . 'autoload.php';
        $path = (string) parse_url($open, PHP_URL_PATH);

        return str_contains($open, '?') === false && \MWBM\UkServices\GovUkPath::isSafe($path) === true ? $path : null;
    }

    /** One plain sentence shown beside every link, so nobody thinks the portal grants access. */
    public const ACCESS_NOTE = 'Opens in another service. You also need access there; being able to see this link in the portal does not give it.';

    /** The same, for a GOV.UK page, which anybody can open. */
    public const GOVUK_NOTE = 'Opens the public GOV.UK website, in your own browser. Anybody can read it; it is not kept in this portal.';
}
