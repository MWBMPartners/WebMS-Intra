<?php
// Path: _apps/documents/link/_gate.php
/**
 * -----------------------------------------------------------------------------
 * The one check every "link a file" page starts with 🚪
 * -----------------------------------------------------------------------------
 * Signed in, an administrator (the same people who may upload to Documents:
 * linking is not a way round that), and linking switched on for this
 * installation. Returns nothing; refuses by showing an error page or by sending
 * the person to where they can fix it, then ends the request. Included, never
 * addressed: it has no route.
 *
 * @package   Portal\Documents
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\LinkedFiles;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() !== true) {
    Router::renderError(403);
    exit();
}
if (LinkedFiles::readyProviders() === []) {
    $_SESSION['flash_msg']  = 'Linking files from Microsoft or Google is not switched on for this installation.';
    $_SESSION['flash_type'] = 'info';
    header('Location: ' . Site::url('documents'));
    exit();
}
