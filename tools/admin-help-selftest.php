<?php
// Path: tools/admin-help-selftest.php
// Checks Portal\Core\AdminHelp: every guide it names is a real help page, and the
// address rules hold. No database needed.
declare(strict_types=1);
require __DIR__ . '/../web/_core/AdminHelp.php';
use Portal\Core\AdminHelp;
$fail = 0;
$check = function (string $n, bool $ok) use (&$fail): void { echo ($ok ? '  ok    ' : '  FAIL  ') . $n . "\n"; if (!$ok) { $fail++; } };
$guides = array_unique(array_merge(array_values(AdminHelp::GUIDES), [AdminHelp::GENERAL]));
foreach ($guides as $g) {
    $file = __DIR__ . '/../web/_apps/' . $g . '.php';
    $check('A guide exists: ' . $g, is_file($file));
}
$schema = (string) file_get_contents(__DIR__ . '/../web/_sql/full_schema.sql');
foreach ($guides as $g) { $check('Guide is a registered address: ' . $g, str_contains($schema, "'" . $g . "'")); }
$check('Admin home gets the general guide', AdminHelp::guideFor('admin') === 'help/admin');
$check('A known section gets its guide', AdminHelp::guideFor('admin/users/edit') === 'help/admin-people-and-roles');
$check('An unknown admin section gets the general guide', AdminHelp::guideFor('admin/zzz') === 'help/admin');
$check('A non-admin address gets no link', AdminHelp::guideFor('calendar') === null);
$check('A look-alike address gets no link', AdminHelp::guideFor('administrators') === null);
echo $fail === 0 ? "\nAll passed\n" : "\n$fail failed\n";
exit($fail === 0 ? 0 : 1);
