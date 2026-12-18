<?php
// Path: _core/templates/sso-test-panel.php
/**
 * "Test sign-in" panel for the Microsoft 365 and Google guides 🧪
 *
 * Needs `$ssoTestProvider` ('ms365' or 'google') and `$ssoTestReady` (bool: the
 * earlier steps are filled in). Prints the last test's result once, then the
 * button (a POST with the form token to `sso-guide/test`). A test never signs
 * anybody in or changes anything (see `SsoSetupTest`).
 */

declare(strict_types=1);

use Portal\Core\Auth;
use Portal\Core\Site;
use Portal\Core\SsoSetupTest;

$ssoTestProvider = (string) ($ssoTestProvider ?? '');
$ssoTestReady    = ($ssoTestReady ?? false) === true;
$ssoResult       = SsoSetupTest::takeResult();
$ssoE            = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
// A result for the OTHER provider is not shown here (it would be taken and lost): put it back.
if ($ssoResult !== null && (string) ($ssoResult['provider'] ?? '') !== $ssoTestProvider) {
    $_SESSION[SsoSetupTest::RESULT_KEY] = $ssoResult;
    $ssoResult = null;
}
// The reason a test was not started (set by sso-guide/test), said once.
$ssoFlash = (string) ($_SESSION['flash_msg'] ?? '');
if ($ssoFlash !== '') {
    unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
}
?>
<div class="card mb-4" id="test-result">
    <div class="card-header"><h2 class="h5 mb-0"><i class="fa-solid fa-flask me-2" aria-hidden="true"></i>Test sign-in</h2></div>
    <div class="card-body">
        <?php if ($ssoFlash !== ''): ?><div class="alert alert-warning" role="alert"><?php echo $ssoE($ssoFlash); ?></div><?php endif; ?>
        <?php if ($ssoResult !== null): ?>
            <?php $ssoOk = ($ssoResult['ok'] ?? false) === true; ?>
            <div class="alert alert-<?php echo $ssoOk === true ? 'success' : 'danger'; ?>" role="status" data-sso-test-result="<?php echo $ssoOk === true ? 'ok' : 'failed'; ?>">
                <h3 class="h6 mb-1"><?php echo $ssoOk === true ? 'The test worked' : 'The test did not work'; ?></h3>
                <p class="mb-1"><?php echo $ssoE((string) ($ssoResult['words'] ?? '')); ?></p>
                <?php if ($ssoOk === true && ($ssoResult['gateReason'] ?? '') !== ''): ?>
                    <p class="mb-0" data-sso-gate-result="<?php echo $ssoE((string) $ssoResult['gateReason']); ?>"><strong>Sign-in group list</strong>
                        (judged for the organisations your own portal account belongs to; this answer comes from organisation #<?php echo (int) ($ssoResult['gateSiteID'] ?? 0); ?>):
                        <?php echo $ssoE((string) ($ssoResult['gateWords'] ?? '')); ?></p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <p>This sends you to the provider and brings you back here. It checks the settings above really work. <strong>It does not sign anybody in, create or link an account, or change a role.</strong> A test is good for ten minutes.</p>
        <form method="POST" action="<?php echo $ssoE(Site::url('admin/integrations/sso-guide/test')); ?>">
            <input type="hidden" name="csrf_token" value="<?php echo $ssoE(Auth::csrfToken()); ?>">
            <input type="hidden" name="provider" value="<?php echo $ssoE($ssoTestProvider); ?>">
            <button type="submit" class="btn btn-primary"<?php echo $ssoTestReady === true ? '' : ' disabled'; ?>><i class="fa-solid fa-flask me-1" aria-hidden="true"></i>Test sign-in</button>
            <?php if ($ssoTestReady === false): ?><span class="small text-secondary ms-2">Fill in the earlier steps first.</span><?php endif; ?>
        </form>
    </div>
</div>
