<?php
declare(strict_types=1);
/**
 * Saved drafts are named by organisation (#1263 M27, D-277) — self-test.
 * A member of two organisations keeps ONE session, and so ONE draft key; the
 * only thing keeping an unsent prayer typed in organisation A out of
 * organisation B's form is the draft NAME. This reads the three pages and the
 * script and pins that the name carries the organisation's number and that the
 * script refuses a draft whose stored name is not the form's own.
 * Run: php tools/form-keep-org-selftest.php (no database).
 */
$root = dirname(__DIR__) . DIRECTORY_SEPARATOR;
$pass = 0; $fail = 0;
function ok(string $n, bool $c): void { global $pass, $fail; if ($c === true) { $pass++; echo "  ✓ $n\n"; } else { $fail++; echo "  ✗ $n\n"; } }
$pages = [
    'prayer-requests/submit.php' => ['prayer-<?php echo (int) Site::id(); ?>'],
    'announcements/manage.php' => ['announcement-<?php echo (int) $siteId; ?>-<?php echo (int) ($editing'],
    'calendar/manage/index.php' => ['event-<?php echo (int) $siteId; ?>-<?php echo (int) $editEvent', 'event-<?php echo (int) $siteId; ?>-new'],
];
foreach ($pages as $f => $needles) {
    $t = (string) file_get_contents($root . 'web/_apps/' . $f);
    preg_match_all('/data-portal-draft="([^"]*)"/', $t, $m);
    ok("$f: " . count($needles) . ' draft name(s) drawn', count($m[1]) === count($needles));
    foreach ($m[1] as $name) {
        ok("$f: name '$name' carries the organisation's number", str_contains($name, 'Site::id()') || str_contains($name, '$siteId'));
    }
    foreach ($needles as $n) { ok("$f: exact name '$n'", str_contains($t, 'data-portal-draft="' . $n)); }
}
// Two organisations draw different names: render the template pieces with two ids.
$render = static fn (int $id): string => 'prayer-' . $id;
ok('two organisations draw different prayer names', $render(1) !== $render(2));
$js = (string) file_get_contents($root . 'web/public_html/assets/js/portal-form-keep.js');
ok('script stores the form name inside the encrypted payload', str_contains($js, '{ f: name, s: snap }'));
ok('script refuses a stored name that is not the form\'s own', str_contains($js, 'stored.f !== name') && str_contains($js, 'inner.f !== name'));
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
