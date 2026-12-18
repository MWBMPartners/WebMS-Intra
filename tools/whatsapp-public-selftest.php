<?php
// Path: tools/whatsapp-public-selftest.php
/**
 * Self-test for Portal\Core\WhatsAppPublic and its two pages (public WhatsApp messages that a
 * person approves and another copies by hand). No database and no network: the rule is pure,
 * and the pages are read as source.
 *
 * Proves: what a message may hold; who may and may not decide (the writer needs the
 * organisation's AND the installation's permission to approve their own); a decided message is
 * never decided again; the handler decides inside a locked transaction and asks the rule there;
 * only an approved message is drawn as copyable text; the portal sends nothing (no outside host
 * and no web request in either page); the migration is mirrored in the install script.
 *
 * Cannot prove: two approvers racing (one worker, no second connection here), or that the
 * words of a page are true.
 *
 * Run: php tools/whatsapp-public-selftest.php   (exit 0 = all passed)
 *
 * @package   Portal\Tools
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$core = $root . '/web/_core/';
spl_autoload_register(static function (string $class) use ($core): void {
    if (str_starts_with($class, 'Portal\\Core\\') === true) {
        $file = $core . substr($class, strlen('Portal\\Core\\')) . '.php';
        if (is_file($file) === true) {
            require_once $file;
        }
    }
});

use Portal\Core\WhatsAppPublic as W;

$passed = 0;
$failed = 0;
function check(string $what, bool $ok): void
{
    global $passed, $failed;
    if ($ok === true) {
        $passed++;
        echo "  ok    $what\n";
    } else {
        $failed++;
        echo "  FAIL  $what\n";
    }
}

echo "A. The text\n";
check('A01 plain text is accepted and trimmed', W::checkText("  Hello all\n")['text'] === 'Hello all');
check('A02 empty and blank text are refused', W::checkText('')['ok'] === false && W::checkText("  \n ")['ok'] === false);
check('A03 the longest allowed is accepted, one more is not', W::checkText(str_repeat('a', W::MAX_LENGTH))['ok'] === true && W::checkText(str_repeat('a', W::MAX_LENGTH + 1))['ok'] === false);
check('A04 a control character is refused, a line break is kept', W::checkText("a\x07b")['ok'] === false && W::checkText("a\r\nb")['text'] === "a\nb");
check('A05 letters are counted, not bytes', W::checkText(str_repeat('é', W::MAX_LENGTH))['ok'] === true);

echo "B. Who may decide\n";
$pending = ['status' => W::PENDING, 'requestedByID' => 7];
check('B01 another person may decide a waiting message', W::whyNotAllowedToDecide($pending, 8, false) === '');
check('B02 the writer may not, by default', W::whyNotAllowedToDecide($pending, 7, false) !== '');
check('B03 the writer may when self-approval is allowed', W::whyNotAllowedToDecide($pending, 7, true) === '');
foreach ([W::APPROVED, W::REJECTED, W::WITHDRAWN] as $st) {
    check('B04 a ' . $st . ' message is never decided again, even by another person', W::whyNotAllowedToDecide(['status' => $st, 'requestedByID' => 7], 8, true) !== '');
}
check('B05 nobody signed in may not decide', W::whyNotAllowedToDecide($pending, 0, true) !== '');
check('B06 a message with no writer (account erased) can be decided by anyone allowed', W::whyNotAllowedToDecide(['status' => W::PENDING, 'requestedByID' => null], 8, false) === '');
check('B07 a user number 0 with no writer is still refused', W::whyNotAllowedToDecide(['status' => W::PENDING, 'requestedByID' => null], 0, false) !== '');
check('B08 self-approval is off when nothing says yes', W::selfApproveAllowed([]) === false);
check('B09 the organisation saying yes is not enough on its own', W::selfApproveAllowed(['whatsapp' => ['selfApprove' => '1']]) === false);

echo "C. The pages and the migration\n";
$idx  = (string) file_get_contents($root . '/web/_apps/admin/integrations/whatsapp-public/index.php');
$save = (string) file_get_contents($root . '/web/_apps/admin/integrations/whatsapp-public/save.php');
check('C01 the handler decides inside a transaction with the row locked', strpos($save, '$mysqli->begin_transaction') !== false
    && strpos($save, 'FOR UPDATE') !== false && strpos($save, '$mysqli->begin_transaction') < strpos($save, '$why = WhatsAppPublic::whyNotAllowedToDecide('));
check('C02 the update itself only moves a still-waiting message', str_contains($save, 'AND `status` = ?') === true);
check('C03 the handler checks the form token and the permission', str_contains($save, 'Auth::verifyCsrf(') && str_contains($save, 'Capabilities::WHATSAPP_APPROVE'));
check('C04 only an approved message is drawn as copyable text', preg_match('~WhatsAppPublic::APPROVED\):[^<]*<label[^>]*>[^<]*</label>\s*<textarea~s', $idx) === 1
    && substr_count($idx, '<textarea') === 2);
check('C05 neither page sends anything: no web request, no outside address', preg_match('~SafeFetch|curl_|file_get_contents\(\s*[\'"]https?|https?://|wa\.me~i', $idx . $save) !== 1);
check('C06 the activity lines never carry the words of a message', preg_match('~Logger::activity\([^;]*bodyText~', $save) !== 1);
check('C07 the words are printed escaped', substr_count($idx, "\$esc((string) \$p['bodyText'])") === 2);
$sql  = (string) file_get_contents($root . '/web/_sql/486_whatsapp_public_posts.sql');
$full = (string) file_get_contents($root . '/web/_sql/full_schema.sql');
check('C08 the table and its migration mark are in the install script as well', str_contains($full, 'CREATE TABLE IF NOT EXISTS `tblWhatsAppPublicPost`') && str_contains($full, "'486_whatsapp_public_posts.sql'"));
check('C09 self-approval ships OFF', preg_match("~'whatsapp\\.selfApprove',\\s+'0',\\s+'0',\\s+0~", $sql) === 1);
$cap = (string) file_get_contents($core . 'Capabilities.php');
check('C10 the permission is offered and ships to the announcement approver, administrators falling open', preg_match("~WHATSAPP_APPROVE => \\[.*?'standard' => \\['announcement_approver'\\],\\s*'globalAdminFallsOpen' => true~s", $cap) === 1);

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
