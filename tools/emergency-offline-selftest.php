<?php
// Path: tools/emergency-offline-selftest.php
/**
 * Test of the emergency shutdown's decision rule and its files-backup filter.
 * No database, no web server. Run: php tools/emergency-offline-selftest.php
 *
 * What it CANNOT show: that the real pages answer 503 or that nothing is sent;
 * those need a running portal (see the manual check in DEV_NOTES.md).
 */

declare(strict_types=1);

define('PORTAL_ROOT', sys_get_temp_dir());
require __DIR__ . '/../web/_core/Maintenance.php';
require __DIR__ . '/../web/_core/EmergencyFilesBackup.php';

use Portal\Core\EmergencyFilesBackup;
use Portal\Core\Maintenance;

$fail = 0;
$check = static function (string $label, bool $ok) use (&$fail): void {
    echo ($ok ? "PASS  " : "FAIL  ") . $label . "\n";
    if ($ok === false) {
        $fail++;
    }
};

$none = Maintenance::EMERGENCY_NONE;
$file = Maintenance::EMERGENCY_FILE_ON;
$btn  = Maintenance::EMERGENCY_BUTTON;

$check('nothing set: off', Maintenance::emergencyState(false, '0') === $none);
$check('no setting at all: off', Maintenance::emergencyState(false, null) === $none);
$check('button on: on, by the button', Maintenance::emergencyState(false, '1') === $btn);
$check('button on with spaces: on', Maintenance::emergencyState(false, ' 1 ') === $btn);
$check('file only: on, by the file', Maintenance::emergencyState(true, '0') === $file);
$check('both: the file is named, since only deleting it reopens', Maintenance::emergencyState(true, '1') === $file);
$check('a stray value is NOT on', Maintenance::emergencyState(false, 'yes') === $none);
$check('an empty value is NOT on', Maintenance::emergencyState(false, '') === $none);
$check('an array value is NOT on', Maintenance::emergencyState(false, ['1']) === $none);

$check('backup leaves out the keys folder', EmergencyFilesBackup::isSkipped('_auth_keys') === true);
$check('backup leaves out the backups folder', EmergencyFilesBackup::isSkipped('_backups') === true);
$check('backup keeps the code', EmergencyFilesBackup::isSkipped('_core') === false);
$check('backup keeps the uploads', EmergencyFilesBackup::isSkipped('_uploads') === false);
$check('a similar name is not skipped', EmergencyFilesBackup::isSkipped('_backups2') === false);
$check('the switch file name is .offline', Maintenance::EMERGENCY_FILE === '.offline');

// 🧹 The copies expire (#1252).
// The class reads PORTAL_ROOT, which this test sets to the temp folder, so the copies go under it.
$real = sys_get_temp_dir() . DIRECTORY_SEPARATOR . '_backups';
$hadFolder = is_dir($real);
@mkdir($real, 0700, true);
$old = $real . DIRECTORY_SEPARATOR . 'emergency-files-20200101-000000-aaaaaaaa.zip';
$new = $real . DIRECTORY_SEPARATOR . 'emergency-files-20200102-000000-bbbbbbbb.zip';
$odd = $real . DIRECTORY_SEPARATOR . 'emergency-files-notmine.zip';
foreach ([$old, $new, $odd] as $p) {
    file_put_contents($p, 'x');
}
touch($old, time() - (EmergencyFilesBackup::EXPIRES_AFTER_DAYS * 86400 + 60));
touch($new, time() - 3600);
touch($odd, time() - 90 * 86400);
$check('a name that is not exactly ours is not a copy', EmergencyFilesBackup::isCopyName('emergency-files-notmine.zip') === false && EmergencyFilesBackup::isCopyName('../x.zip') === false && EmergencyFilesBackup::isCopyName(['a']) === false);
$check('both our copies are listed, the odd file is not', count(EmergencyFilesBackup::listCopies()) === 2);
$check('pruning removes the old copy only', EmergencyFilesBackup::pruneExpired() === 1 && is_file($old) === false && is_file($new) === true && is_file($odd) === true);
$check('a copy can be deleted by name, and an odd file cannot', EmergencyFilesBackup::deleteCopy('emergency-files-20200102-000000-bbbbbbbb.zip') === true && is_file($new) === false && EmergencyFilesBackup::deleteCopy('emergency-files-notmine.zip') === false && is_file($odd) === true);
@unlink($old); @unlink($new); @unlink($odd);
if ($hadFolder === false) {
    @rmdir($real);
}

echo $fail === 0 ? "\nAll checks passed.\n" : "\n$fail check(s) FAILED.\n";
exit($fail === 0 ? 0 : 1);
