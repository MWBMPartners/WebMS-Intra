<?php
// Path: public_html/giving/entry-save.php
/**
 * Giving — record an entry (treasurer only).
 *
 * @package   Portal\Giving
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/266
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Giving;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();
if (Giving::canManage() === false) {
    Router::renderError(403);
    return;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

$db        = App::db();
$siteId    = Site::id();
$userId    = (int) ($_SESSION['user_id'] ?? 0);
$settings  = App::settings()['giving'] ?? [];
$currency  = \Portal\Core\Currency::ofSite();

$posted = static fn (string $key, string $default = ''): string => is_string($_POST[$key] ?? null) === true ? trim((string) $_POST[$key]) : $default;

$editId      = (int) $posted('entryID', '0');
$donorTyped  = $posted('donorName');
$nonMember   = $posted('nonMember') === '1';
$categoryId  = (int) $posted('categoryID', '0');
$amountTyped = $posted('amount');
$date        = $posted('donatedAt');
$method      = $posted('method', 'cash');
$reference   = $posted('reference');
$notes       = $posted('notes');
// 🎯 Campaign selector (#299 sub-feature 2): 0 = Auto, -1 = None, >0 = explicit
// campaign choice. Never a pledgeID — that is resolved server-side only, in
// Giving::attributeGift().
$campaignSel = (int) $posted('campaignID', '0');

if (in_array($method, ['cash','cheque','bank-transfer','card','standing-order','other'], true) === false) {
    $method = 'cash';
}

// A refusal says why and gives the treasurer back what they typed.
$refuse = static function (string $why) use ($siteId, $userId, $editId, $donorTyped, $nonMember, $categoryId, $amountTyped, $date, $method, $reference, $notes, $campaignSel): never {
    $_SESSION['giving_entry_draft'] = [
        'siteID' => $siteId, 'userID' => $userId, 'entryID' => $editId, 'donorName' => $donorTyped, 'nonMember' => $nonMember,
        'categoryID' => $categoryId, 'amount' => $amountTyped, 'donatedAt' => $date, 'method' => $method,
        'reference' => $reference, 'notes' => $notes, 'campaignID' => $campaignSel,
    ];
    $_SESSION['flash_msg']  = $why . ' Nothing was saved.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('giving/manage'));
    exit();
};

// On an edit, the gift as it is stored: its own currency and donor matter.
$existing = null;
if ($editId > 0) {
    $stmt = $db->prepare('SELECT * FROM `tblGivingEntry` WHERE `entryID` = ? AND `siteID` = ?');
    $stmt->bind_param('ii', $editId, $siteId);
    $stmt->execute();
    $existing = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($existing === null) {
        $_SESSION['flash_msg']  = 'That gift was not found. Nothing was saved.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('giving/manage'));
        exit();
    }
    // An edit keeps the currency the gift was given in (D-139).
    $currency = (string) $existing['currency'];
}

// 💷 Read by the ONE converter, Currency::parseAmount() (#1004), in the
//    currency the gift is stored in. A figure it refuses is said back with
//    the reason, and nothing is saved.
$amount = \Portal\Core\Currency::parseAmount($amountTyped, $currency);
if ($amountTyped !== '' && is_string($amount) === true) {
    $refuse('Amount: ' . $amount);
}
if (is_string($amount) === true || $amount <= 0 || $categoryId <= 0 || $date === '') {
    $refuse('Amount, category, and date are required.');
}
// A stored gift's own date is left alone by an edit that does not change it.
if ($existing === null || $date !== (string) $existing['donatedAt']) {
    $dayRefused = Giving::whyGiftDayRefused($date, date('Y-m-d'));
    if ($dayRefused !== '') {
        $refuse($dayRefused);
    }
}

// Who gave it: by account number, or an unambiguous name, or a name the
// treasurer has said is not a member's. 🛡️ Site-scoped inside.
$keepId = $existing !== null && $existing['donorID'] !== null ? (int) $existing['donorID'] : null;
$donor  = Giving::donorFromTyped($db, $siteId, $donorTyped, $nonMember, $keepId);
if (is_string($donor) === true) {
    $refuse($donor);
}
$donorId      = $donor['donorId'];
$freeTextName = $donor['name'];

// 🎯 Auto-attribution (#299 sub-feature 2) — the ONLY place this pair is
// ever derived; see Giving::attributeGift() for the full rule.
$attr         = Giving::attributeGift($siteId, $donorId, $date, $campaignSel);
$campaignBind = $attr['campaignID'];
$pledgeBind   = $attr['pledgeID'];

if ($editId > 0) {
    $before = null;
    $after  = null;
    $db->begin_transaction();
    try {
        $stmt = $db->prepare('SELECT * FROM `tblGivingEntry` WHERE `entryID` = ? AND `siteID` = ? FOR UPDATE');
        $stmt->bind_param('ii', $editId, $siteId);
        $stmt->execute();
        $before = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($before === null) {
            throw new \RuntimeException('Gift ' . $editId . ' was gone before the edit could be made');
        }
        $stmt = $db->prepare(
            'UPDATE `tblGivingEntry` SET `donorID` = ?, `donorName` = ?, `categoryID` = ?, `amountPence` = ?, `donatedAt` = ?, '
            . '`method` = ?, `reference` = ?, `notes` = ?, `campaignID` = ?, `pledgeID` = ? WHERE `entryID` = ? AND `siteID` = ?'
        );
        $stmt->bind_param(
            'isiissssiiii',
            $donorId, $freeTextName, $categoryId, $amount, $date, $method, $reference, $notes, $campaignBind, $pledgeBind, $editId, $siteId
        );
        $stmt->execute();
        $stmt->close();
        $after = array_merge($before, [
            'donorID' => $donorId, 'categoryID' => $categoryId, 'amountPence' => $amount, 'donatedAt' => $date,
            'method' => $method, 'campaignID' => $campaignBind, 'pledgeID' => $pledgeBind,
        ]);
        $db->commit();
    } catch (\Throwable $ex) {
        $db->rollback();
        Logger::exception($ex);
        $refuse('The gift could not be changed. Please try again.');
    }
    Logger::audit('tblGivingEntry', $editId, 'update', Giving::entryForAudit($before), Giving::entryForAudit($after));
    Logger::activity(
        'GivingEntryChanged',
        'Changed entry #' . $editId . ': now ' . Giving::formatAmount($amount, $currency),
        $userId
    );
    $_SESSION['flash_msg']  = 'Entry changed.';
    $_SESSION['flash_type'] = 'success';
    header('Location: ' . Site::url('giving/manage'));
    exit();
}

$entryId = 0;
$stmt = $db->prepare(
    'INSERT INTO tblGivingEntry '
    . '(siteID, donorID, donorName, categoryID, amountPence, currency, donatedAt, method, reference, notes, recordedByID, campaignID, pledgeID) '
    . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
);
if ($stmt !== false) {
    $stmt->bind_param(
        'iisiisssssiii',
        $siteId, $donorId, $freeTextName, $categoryId, $amount, $currency,
        $date, $method, $reference, $notes, $userId, $campaignBind, $pledgeBind
    );
    $stmt->execute();
    $entryId = (int) $stmt->insert_id;
    $stmt->close();
}

// #933: the entry's NUMBER and whose it is by account NUMBER, never the
//    donor's name. A name typed for somebody with no account here could never
//    be reached by an erasure once it is in the log's words; the gift's own
//    row carries it, and the giving-records rule decides how long.
//    (Worked out first, so the record's words are built from numbers and
//    fixed words alone: tools/audit-checks/check_activity_descriptions_personal.py
//    reads which names a description is built from.)
$giverWords = $donorId !== null ? 'from account #' . $donorId : ($freeTextName !== null ? 'from a giver named by hand' : 'anonymously');
Logger::activity(
    'GivingEntryRecorded',
    'Recorded ' . Giving::formatAmount($amount, $currency) . ' as entry #' . $entryId . ' ' . $giverWords,
    $userId
);

$_SESSION['flash_msg']  = 'Entry recorded.';
$_SESSION['flash_type'] = 'success';
header('Location: ' . Site::url('giving/manage'));
exit();
