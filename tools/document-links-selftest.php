<?php
// Path: tools/document-links-selftest.php
/**
 * Self-test for document links (SharePoint / OneDrive / Google Drive).
 * Needs no database and no network.
 *
 *   A. Genuine share addresses are accepted and tidied (fragment dropped, host
 *      lower-cased, port 443 dropped, rebuilt from parts).
 *   B. Attack and look-alike addresses are refused: other schemes, userinfo,
 *      backslash tricks, look-alike hosts, punycode, odd ports, bare fronts.
 *   C. A stored address is judged again on read (openAddress), so a row changed
 *      by hand never becomes a dangerous link.
 *   D. Visibility parity, read from the code: every query that lists documents
 *      keeps the same organisation / published / not-deleted rule and never
 *      narrows on `kind`, so a linked row obeys exactly what an upload obeys.
 *   E. A linked row never reaches the disk: download.php redirects before any
 *      file call and refuses an empty file path; the link branch of upload.php
 *      calls no move_uploaded_file / file function.
 *   F. Schema and migration agree on the three columns, and default existing
 *      rows to 'file'.
 *
 * What it CANNOT prove: a real round trip through a database and a browser
 * (no MySQL here), or that SharePoint / Google accept the link for a viewer.
 *
 * Run: php tools/document-links-selftest.php   (exit 0 = all passed)
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

$root = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR;
require_once $root . '_core' . DIRECTORY_SEPARATOR . 'DocumentLinks.php';

use Portal\Core\DocumentLinks;

$pass = 0;
$fail = 0;
$check = static function (string $label, bool $ok) use (&$pass, &$fail): void {
    if ($ok === true) {
        $pass++;
        echo "  ok   $label\n";
    } else {
        $fail++;
        echo "  FAIL $label\n";
    }
};

// ---------------------------------------------------------------- A
echo "A. accepted\n";
$good = [
    'https://contoso.sharepoint.com/:w:/s/team/EabcDEF?e=xyz'                    => ['sharepoint', 'https://contoso.sharepoint.com/:w:/s/team/EabcDEF?e=xyz'],
    'https://contoso-my.sharepoint.com/:b:/g/personal/a_b_c/Exyz'               => ['sharepoint', null],
    'https://1drv.ms/w/s!AbCdEf'                                               => ['onedrive', null],
    'https://onedrive.live.com/redir?resid=ABC&authkey=!x'                      => ['onedrive', null],
    'https://drive.google.com/file/d/1AbC/view?usp=sharing'                     => ['googledrive', null],
    'https://drive.google.com/drive/folders/1AbC?usp=sharing'                   => ['googledrive', null],
    'https://docs.google.com/document/d/1AbC/edit?usp=sharing'                  => ['googledocs', null],
    '  HTTPS://Drive.Google.COM/file/d/1AbC/view  '                             => ['googledrive', 'https://drive.google.com/file/d/1AbC/view'],
    'https://drive.google.com:443/file/d/1AbC/view#heading=h.x'                 => ['googledrive', 'https://drive.google.com/file/d/1AbC/view'],
];
foreach ($good as $in => [$svc, $out]) {
    $r = DocumentLinks::check($in);
    $check('accepts ' . trim($in), $r['ok'] === true && $r['service'] === $svc && ($out === null || $r['url'] === $out));
}

// ---------------------------------------------------------------- B
echo "B. refused\n";
$bad = [
    '', '   ',
    'javascript:alert(1)', 'data:text/html,<script>alert(1)</script>', 'file:///etc/passwd', 'ftp://drive.google.com/x',
    'http://drive.google.com/file/d/1', 'drive.google.com/file/d/1', '//drive.google.com/file/d/1',
    'https://user:pw@drive.google.com/file/d/1', 'https://drive.google.com@evil.example/file/d/1',
    'https://evil.example\\@drive.google.com/file/d/1', 'https://drive.google.com\\.evil.example/x',
    'https://drive.google.com.evil.example/file/d/1', 'https://evil.example/drive.google.com/file/d/1',
    'https://notdrive.google.com/file/d/1', 'https://evil-sharepoint.com/x', 'https://sharepoint.com/x',
    'https://x.y.sharepoint.com/x', 'https://sharepoint.com.evil.example/x', 'https://.sharepoint.com/x',
    'https://evilsharepoint.com/x', 'https://contoso.sharepoint.com.evil.example/x',
    'https://xn--drve-google-xyz.com/x', 'https://drive.google.com:8443/file/d/1', 'https://drive.google.com:abc/x',
    'https://drive.google.com', 'https://drive.google.com/', 'https://docs.google.com/#top',
    "https://drive.google.com/file/\nd/1", "https://drive.google.com/file/ d/1", "https://drive.google.com/fi\x00le",
    'https://drive.google.com/ü', 'https://127.0.0.1/x', 'https://[::1]/x', 'https://google.com/x', 'https://www.google.com/x',
    'https://mail.google.com/x', 'https://onedrive.live.com.evil.example/x', 'https://1drv.ms.evil.example/x',
    'https://' . str_repeat('a', 1100) . '.sharepoint.com/x',
    'https://drive.google.com/' . str_repeat('a', 1100),
    // Google's own redirector would pass a member on to any address.
    'https://docs.google.com/url?q=https://evil.example/', 'https://drive.google.com/url?q=https://evil.example/', 'https://docs.google.com/URL?q=x',
];
foreach ($bad as $in) {
    $r = DocumentLinks::check($in);
    $check('refuses ' . substr(addcslashes($in, "\0..\37"), 0, 60), $r['ok'] === false && ($r['why'] ?? '') !== '');
}

// ---------------------------------------------------------------- C
echo "C. stored address judged again\n";
$check('openAddress passes a good one through', DocumentLinks::openAddress('https://drive.google.com/file/d/1/view') === 'https://drive.google.com/file/d/1/view');
foreach ([null, '', 'javascript:alert(1)', 'https://evil.example/x', 'http://drive.google.com/x'] as $bad2) {
    $check('openAddress refuses ' . var_export($bad2, true), DocumentLinks::openAddress($bad2) === null);
}
$check('every service has a name, icon and title', (static function (): bool {
    foreach (array_keys(DocumentLinks::SERVICES) as $k) {
        if (DocumentLinks::serviceName($k) === '' || DocumentLinks::icon($k) === '' || DocumentLinks::defaultTitle($k) === '') {
            return false;
        }
    }
    return true;
})());
$check('unknown service falls back safely', DocumentLinks::serviceName('nope') === '' && str_contains(DocumentLinks::icon('nope'), 'fa-link'));
$check('the access note says people also need access over there', str_contains(DocumentLinks::ACCESS_NOTE, 'You also need access there'));

// ---------------------------------------------------------------- D
echo "D. same visibility as an upload (read from the code)\n";
$read = static fn (string $rel): string => (string) file_get_contents($root . $rel);
foreach (['_apps/documents/index.php', '_apps/documents/download.php', '_apps/calendar/event.php', '_apps/account/my-volunteering.php'] as $rel) {
    $src = $read($rel);
    $check("$rel keeps isPublished = 1 AND isDeleted = 0", preg_match('/FROM tblDocuments[\s\S]{0,400}isPublished = 1 AND (d\.)?isDeleted = 0/', $src) === 1
        || preg_match('/isPublished = 1 AND isDeleted = 0/', $src) === 1);
    $check("$rel does not narrow the list on kind", preg_match('/\bkind\s*(=|<>|!=|IN)\s*[\'"(]?(file|link)/i', $src) !== 1 || $rel === '_apps/documents/download.php');
}
$check('library and download both filter by organisation', substr_count($read('_apps/documents/index.php') . $read('_apps/documents/download.php'), 'siteID = ?') >= 3);
$check('the library re-judges the stored address', str_contains($read('_apps/documents/index.php'), 'DocumentLinks::openAddress'));
$check('links open with rel noopener noreferrer in a new tab', str_contains($read('_apps/documents/index.php'), 'target="_blank" rel="noopener noreferrer"'));

// ---------------------------------------------------------------- E
echo "E. a linked row never touches the disk\n";
$dl = $read('_apps/documents/download.php');
$posLink = strpos($dl, "=== 'link'");
$posFile = strpos($dl, 'is_readable(');
$check('download.php handles a link before any file call', $posLink !== false && $posFile !== false && $posLink < $posFile);
$check('download.php refuses an empty file path (would be the folder)', str_contains($dl, "(string) \$doc['filePath'] === ''"));
$check('download.php redirects only through openAddress', str_contains($dl, 'DocumentLinks::openAddress') && str_contains($dl, 'Location: '));
$up = $read('_apps/documents/upload.php');
$linkStart = strpos($up, "=== 'link'");
$linkEnd = strpos($up, '// 🔍 Validate file');
$branch = ($linkStart !== false && $linkEnd !== false) ? substr($up, $linkStart, $linkEnd - $linkStart) : '';
$check('upload.php has a link branch', $branch !== '');
$check('the link branch uses no file function', preg_match('/move_uploaded_file|file_put_contents|fopen|mkdir|curl_|SafeFetch|file_get_contents|\$_FILES/', $branch) !== 1);
$check('the link branch judges through DocumentLinks::check', str_contains($branch, 'DocumentLinks::check'));
$check('the link branch never logs the address or title', preg_match('/Logger::activity\([^;]*(\$linkUrl|\$title|\$judged\[.url.\])/', $branch) !== 1);
$check('the upload form carries a CSP nonce on its script', str_contains($up, 'App::cspNonce()'));
$check('the form explains people also need access over there', str_contains($up, 'People also need access in SharePoint or Google Drive itself'));
$check('the form says how to copy a link in each service', str_contains($up, 'Copy link') && str_contains($up, 'SharePoint or OneDrive:') && str_contains($up, 'Google Drive:'));

// ---------------------------------------------------------------- F
echo "F. schema and migration\n";
$schema = $read('_sql/full_schema.sql');
$mig = (string) file_get_contents($root . '_sql/390_document_links.sql');
foreach (['kind', 'linkUrl', 'linkService'] as $col) {
    $check("full_schema.sql has $col on tblDocuments", preg_match('/CREATE TABLE IF NOT EXISTS `tblDocuments`[\s\S]*?`' . $col . '`[\s\S]*?ENGINE=InnoDB/', $schema) === 1);
    $check("migration 390 adds $col only when missing", str_contains($mig, "COLUMN_NAME = '$col'"));
}
$check("existing rows default to 'file'", str_contains($mig, "NOT NULL DEFAULT ''file''") && str_contains($schema, "ENUM('file','link') NOT NULL DEFAULT 'file'"));
$check('both record the migration', str_contains($schema, "'390_document_links.sql'") && str_contains($mig, "'390_document_links.sql'"));
$check('the API list names the new columns', str_contains($read('_apps/documents/api/list.php'), 'd.kind, d.linkUrl, d.linkService'));
$check('privacy pages name the hosts (documentLinks entry)', str_contains($read('_core/OutsideServices.php'), "'documentLinks' =>"));

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
