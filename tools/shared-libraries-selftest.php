<?php
// Path: tools/shared-libraries-selftest.php
/** Self-test for SharedLibraries' judging (no database). Run: php tools/shared-libraries-selftest.php */
declare(strict_types=1);

$root = dirname(__DIR__);
eval('namespace Portal\\Core; final class Logger { public static function activity(...$a): void {} }');
require $root . '/web/_core/SharedLibraries.php';

use Portal\Core\SharedLibraries as L;

$pass = 0; $fail = 0;
$check = static function (string $label, bool $ok) use (&$pass, &$fail): void { if ($ok === true) { $pass++; } else { $fail++; echo "FAIL: {$label}\n"; } };

$check('M1 site address kept tidy', L::normaliseRef('microsoft', 'https://Contoso.SharePoint.com/sites/Team/') === 'https://contoso.sharepoint.com/sites/Team');
$check('M2 teams site', L::normaliseRef('microsoft', 'https://contoso.sharepoint.com/teams/Choir') === 'https://contoso.sharepoint.com/teams/Choir');
foreach (['http://contoso.sharepoint.com/sites/x', 'https://contoso-my.sharepoint.com/personal/a_b', 'https://contoso-my.sharepoint.com/sites/x',
          'https://contoso.sharepoint.com/sites/x/Shared%20Documents/f.docx', 'https://contoso.sharepoint.com/sites/x?a=1', 'https://contoso.sharepoint.com:8443/sites/x',
          'https://evil.com/contoso.sharepoint.com/sites/x', 'https://contoso.sharepoint.com.evil.com/sites/x', 'https://u:p@contoso.sharepoint.com/sites/x',
          'https://contoso.sharepoint.com/sites/x#f', 'https://contoso.sharepoint.com/sites/a b', '', 'javascript:alert(1)'] as $bad) {
    $check("M3 refused: {$bad}", L::normaliseRef('microsoft', $bad) === null);
}
$check('M4 personal OneDrive gets its own words', str_contains(L::refusalWords('microsoft', 'https://contoso-my.sharepoint.com/personal/a'), 'personal OneDrive'));
$check('G1 drive id', L::normaliseRef('google', '0AAbCdEfGhIjKlUk9PVA') === '0AAbCdEfGhIjKlUk9PVA');
$check('G2 folder address gives its id', L::normaliseRef('google', 'https://drive.google.com/drive/folders/0AAbCdEfGhIjKlUk9PVA') === '0AAbCdEfGhIjKlUk9PVA');
foreach (['short', 'has space1234567', 'https://drive.google.com.evil.com/drive/folders/0AAbCdEfGhIjKlUk9PVA', 'http://drive.google.com/drive/folders/0AAbCdEfGhIjKlUk9PVA', '../../etc/passwd'] as $bad) {
    $check("G3 refused: {$bad}", L::normaliseRef('google', $bad) === null);
}
$check('P1 unknown provider', L::normaliseRef('dropbox', 'https://contoso.sharepoint.com/sites/x') === null);
$check('N1 default library name', L::normaliseLibraryName('microsoft', '  ') === 'Documents');
$check('N2 name with a slash refused', L::normaliseLibraryName('microsoft', 'a/b') === null);
$check('N3 google has no library name', L::normaliseLibraryName('google', 'anything') === '');

// Static: every statement carries the organisation, and the handler is gated.
$src = (string) file_get_contents($root . '/web/_core/SharedLibraries.php');
$check('S1 remove is per organisation', str_contains($src, 'WHERE `libraryID` = ? AND `siteID` = ?'));
$check('S2 list is per organisation', str_contains($src, 'FROM `tblSharedLibrary` WHERE `siteID` = ?'));
$check('S3 add takes the organisation lock', str_contains($src, 'FROM `tblSites` WHERE `siteID` = ? FOR UPDATE'));
$h = (string) file_get_contents($root . '/web/_apps/admin/integrations/shared-libraries/save.php');
$check('S4 handler: administrators, POST, form token', str_contains($h, 'App::isAdmin() === false') && str_contains($h, "!== 'POST' || Auth::verifyCsrf("));
$page = (string) file_get_contents($root . '/web/_apps/admin/integrations/shared-libraries/index.php');
$check('S5 page: administrators only', str_contains($page, 'App::isAdmin() === false'));

echo "{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
