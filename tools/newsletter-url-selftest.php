<?php
// Path: tools/newsletter-url-selftest.php
/**
 * -----------------------------------------------------------------------------
 * Self-test: a newsletter block cannot carry a script address 🔒
 * -----------------------------------------------------------------------------
 * A call-to-action block stores `label|address`. HTML-escaping the address does
 * not stop `javascript:`: the browser still runs it when the button is pressed,
 * and the preview page (an administrator, perhaps a global one, looks at it)
 * used to send no content-security policy. Portal\Core\Newsletter::safeBlockUrl()
 * is the ONE rule, used when a block is saved and again when it is drawn.
 *
 * Needs no database and no server. Run: php tools/newsletter-url-selftest.php
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 *            All Rights Reserved.
 */

declare(strict_types=1);

require_once __DIR__ . '/../web/_core/Newsletter.php';

use Portal\Core\Newsletter;

$run = 0;
$failed = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$run, &$failed): void {
    $run++;
    if ($ok === false) {
        $failed++;
    }
    echo ($ok === true ? '    ok    ' : '    FAIL  ') . $what . "\n";
    if ($ok === false && $detail !== '') {
        echo '          ' . $detail . "\n";
    }
};

$refused = ['javascript:alert(1)', 'JaVaScRiPt:alert(1)', " \tjava\tscript:alert(1)", "java\nscript:alert(1)", 'data:text/html,<script>1</script>', 'vbscript:x',
    '//evil.example/x', "/\\evil.example/x", 'ftp://x/y', 'x.example/page', 'file:///etc/passwd'];
foreach ($refused as $u) {
    $out = Newsletter::safeBlockUrl($u);
    $check($out === '#', 'refused: ' . json_encode($u), 'gave ' . json_encode($out));
}
foreach (['https://example.org/a?b=1', 'HTTP://example.org', 'mailto:someone@example.org', '/events', '/calendar/event?id=3', '#', ''] as $u) {
    $out = Newsletter::safeBlockUrl($u);
    $check($out === $u, 'kept: ' . json_encode($u), 'gave ' . json_encode($out));
}

// The drawing code asks the rule too, so a block saved before the rule existed is safe.
$source = (string) file_get_contents(__DIR__ . '/../web/_core/Newsletter.php');
$check(substr_count($source, 'self::safeBlockUrl(') >= 2, 'renderBlock asks the rule for both the call-to-action and the picture');
$saver = (string) file_get_contents(__DIR__ . '/../web/_apps/newsletter/block-save.php');
$check(substr_count($saver, 'Newsletter::safeBlockUrl(') >= 2, 'block-save asks the rule for both the call-to-action and the picture');
$preview = (string) file_get_contents(__DIR__ . '/../web/_apps/newsletter/preview.php');
$check(preg_match('/header\("Content-Security-Policy: default-src \'none\'/', $preview) === 1, 'the preview page sends a policy that allows no script');

echo "\n" . $run . ' checks: ' . ($run - $failed) . ' passed, ' . $failed . " failed.\n";
exit($failed === 0 ? 0 : 1);
