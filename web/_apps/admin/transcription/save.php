<?php
// Path: public_html/admin/transcription/save.php
/**
 * Admin — Transcription settings save.
 *
 * WHO MAY SAVE HERE
 * -----------------------------------------------------------------------------
 * Every setting this handler saves is portal-wide: it is written with nothing
 * in the siteID column, so it is the value EVERY organisation on this
 * installation uses. That includes the transcription provider, its account
 * keys, and where the local transcription program is kept on the server.
 *
 * Until 11 September 2026 the only check was App::isAdmin(), which is true for
 * an administrator of a SINGLE organisation as well as for a global
 * administrator (see web/_core/App.php). So an administrator of any one
 * organisation could send every organisation's recordings to a transcription
 * account of their choosing. The owner decided that settings affecting every
 * organisation are for a global administrator only. Anybody else is now
 * refused, is told why on screen, and nothing is saved.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.5.0
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/276
 */

declare(strict_types=1);

use Portal\Core\TranscriptRetention;
use Portal\Core\App;
use Portal\Core\InstallationSettings;
use Portal\Core\Auth;
use Portal\Core\Logger;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\Transcription;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);
    return;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
    http_response_code(400);
    exit('Bad request');
}

// 🚧 Portal-wide settings are for a global administrator only — see "WHO MAY
//    SAVE HERE" in the file header. The refusal gives the reason rather than a
//    bare "forbidden": an administrator who presses Save and is told nothing
//    assumes the portal is broken and tries again. It comes after the
//    form-token check, so a forged request from another website cannot fill
//    the activity log with refusals.
//
//    THIS USED TO SAY the page was not changed, so an administrator of one
//    organisation still saw a Save button here. That is no longer true: since
//    29 October 2026 `web/_apps/admin/transcription/index.php` shows them what
//    is set and who to ask, with no form at all — not a disabled one, because a
//    disabled control is not submitted and a half-disabled form posts gaps.
//    Section M02 of `tools/transcription-pages-selftest.php` pins that.
//
//    This refusal is still what ENFORCES the rule, and must stay: the page only
//    decides what to draw, and anything can be posted. M06 to M08 prove the
//    refusal holds on a direct post, and M09/M10 prove a global administrator
//    really can save — so the refusal is about the role and not about a form
//    that never worked.
if (App::isRootAdmin() === false) {
    Logger::activity(
        'SettingsGroupSaveRefused',
        'Refused: portal-wide settings group "transcription" may only be changed by a global administrator',
        $_SESSION['user_id'] ?? null
    );
    $_SESSION['flash_msg']  = 'These settings are portal-wide: they apply to every '
        . 'organisation on this installation, not only yours. Only a global '
        . 'administrator can change them. Your own organisation\'s settings '
        . 'are on the main Settings page and are unaffected.';
    $_SESSION['flash_type'] = 'danger';
    header('Location: ' . Site::url('admin/transcription'));
    exit();
}

$db = App::db();
$upsert = static function (mysqli $db, string $key, string $value, bool $isSensitive): void {
    if ($isSensitive === true && $value !== '' && function_exists('encrypt_setting') === true) {
        $value = encrypt_setting($value);
    }
    $sens = $isSensitive === true ? 1 : 0;
    $stmt = $db->prepare('SELECT settingID FROM tblSettings WHERE settingKey = ? AND siteID IS NULL LIMIT 1');
    if ($stmt === false) {
        return;
    }
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $stmt->bind_result($id);
    $exists = $stmt->fetch() === true;
    $stmt->close();
    if ($exists === true) {
        $u = $db->prepare('UPDATE tblSettings SET settingValue = ?, isSensitive = ?, updatedAt = NOW() WHERE settingID = ?');
        if ($u !== false) {
            $u->bind_param('sii', $value, $sens, $id);
            $u->execute();
            $u->close();
        }
    } else {
        $u = $db->prepare('INSERT INTO tblSettings (settingKey, settingValue, isSensitive, siteID, updatedAt) VALUES (?, ?, ?, NULL, NOW())');
        if ($u !== false) {
            $u->bind_param('ssi', $key, $value, $sens);
            $u->execute();
            $u->close();
        }
    }
};

// 🧪 EVERY CHECK COMES BEFORE ANY WRITE (#1172). The retention refusal below
//    used to sit after the first four writes, so a refused save still changed
//    the provider, the language and the batch size while its own message said
//    "Nothing was saved". Judging first makes that sentence true.
// 🎙️ How long a transcript is kept (#714). REFUSED rather than clamped, which
//    is #668's rule and the opposite of what the monthly cap below does: a
//    period somebody typed is a decision about how long verbatim speech is
//    kept, and silently shortening it is how a person comes to believe a limit
//    is in force when it is not. A field that did not arrive is left alone
//    (#677) rather than read as 0, which would mean "keep for ever".
$daysToWrite = null;
if (array_key_exists('transcriptDays', $_POST) === true) {
    $daysWanted = trim((string) $_POST['transcriptDays']);
    if (preg_match('/^\d+$/', $daysWanted) !== 1
        || (int) $daysWanted > TranscriptRetention::HARD_MAX_DAYS
    ) {
        Logger::activity(
            'TranscriptRetentionRefused',
            'A transcript retention period of "' . mb_substr($daysWanted, 0, 20) . '" was refused: it must '
            . 'be a whole number of days up to ' . TranscriptRetention::HARD_MAX_DAYS,
            $_SESSION['user_id'] ?? null
        );
        $_SESSION['flash_msg']  = 'How long transcripts are kept must be a whole number of days between 0 and '
            . TranscriptRetention::HARD_MAX_DAYS . ', where 0 means "keep for ever". Nothing was saved.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('admin/transcription'));
        exit();
    }
    $daysToWrite = $daysWanted; // written with the others, once every check has passed
}

// 🖥️ The local program and model file (#1172, D-231). `Transcription::localSetup()`'s
//    judges are the ONE place that decides whether a path may be run; this page
//    only asks them. A field is acted on only when it ARRIVED and differs from
//    what is stored (#677): a post with no `local_bin` used to blank the
//    program, and an unchanged value is not re-judged, so a save that touched
//    something else is never held up by a path somebody already stored. An
//    empty box is allowed and stored as empty (it switches the local route off).
//    A refusal records the REASON CODE only, never the path typed.
$storedLocal = InstallationSettings::layer()['transcription']['local'] ?? [];
$localWanted = [];
foreach ([
    'local_bin'   => ['program', 'binPath', Transcription::LOCAL_BIN_KEY],
    'local_model' => ['model', 'modelPath', Transcription::LOCAL_MODEL_KEY],
] as $field => [$which, $storedName, $settingKey]) {
    if (array_key_exists($field, $_POST) === false) {
        continue;
    }
    $typed = trim((string) $_POST[$field]);
    if ($typed === trim((string) ($storedLocal[$storedName] ?? ''))) {
        continue;
    }
    if ($typed !== '') {
        $why = $which === 'model'
            ? Transcription::whyLocalModelUnusable($typed)
            : Transcription::whyLocalProgramUnusable($typed);
        if ($why !== '') {
            Logger::activity(
                'TranscriptionSettingRefused',
                'Refused: the local transcription ' . ($which === 'model' ? 'model file' : 'program') . ' was not changed (' . $why . ')',
                $_SESSION['user_id'] ?? null
            );
            $_SESSION['flash_msg']  = 'Nothing was saved. ' . Transcription::localSetupWords($which, $why);
            $_SESSION['flash_type'] = 'danger';
            header('Location: ' . Site::url('admin/transcription'));
            exit();
        }
    }
    $localWanted[$settingKey] = $typed;
}

$provider = (string) ($_POST['provider'] ?? 'openai');
if (in_array($provider, ['openai','assemblyai','local'], true) === false) {
    $provider = 'openai';
}
$upsert($db, 'transcription.enabled',    isset($_POST['enabled']) === true ? '1' : '0', false);
$upsert($db, 'transcription.provider',   $provider, false);
$upsert($db, 'transcription.language',   substr(trim((string) ($_POST['language'] ?? 'en')), 0, 10), false);
$upsert($db, 'transcription.batchSize',  (string) max(1, min(50, (int) ($_POST['batchSize'] ?? 5))), false);

// 💳 The installation's monthly ceiling for transcription, in pence.
//
//    WRITTEN INSTALLATION-WIDE, by a global administrator only — which the
//    refusal above has already enforced. That is the point of it: one API key
//    pays for every organisation, so this is the installation's limit on what
//    any organisation may spend, not one organisation's own budget. An
//    organisation may hold itself to LESS (its own row, read only through
//    `ProviderSpend::whyRefused()`, in its own currency); it can never raise its
//    own above this (#668, #993).
//
//    Clamped to the hard maximum in code, so three tiers each hold the one
//    below: code, then the installation, then the organisation. A missing or
//    non-numeric field would read as 0 and silently stop all transcription, so
//    it falls back to what is already stored and then to the shipped default.
$capWanted = trim((string) ($_POST['monthCapPence'] ?? ''));
if (preg_match('/^\d+$/', $capWanted) === 1) {
    $upsert(
        $db,
        Transcription::CAP_KEY,
        (string) min((int) $capWanted, Transcription::HARD_MAX_CAP_PENCE),
        false
    );
}
if ($daysToWrite !== null) {
    $upsert($db, TranscriptRetention::KEY, $daysToWrite, false);
}
$upsert($db, 'transcription.openai.model', trim((string) ($_POST['oa_model'] ?? 'whisper-1')), false);
// 🖥️ Written only for a field that arrived and changed (see above).
foreach ($localWanted as $key => $value) {
    $upsert($db, $key, $value, false);
}
if (count($localWanted) > 0) {
    // Values are not recorded: a path says where things are kept on the server.
    Logger::activity(
        'TranscriptionLocalProgramChanged',
        'The local transcription program or model file was changed',
        $_SESSION['user_id'] ?? null
    );
}

$oa = trim((string) ($_POST['oa_key'] ?? ''));
if ($oa !== '') {
    $upsert($db, 'transcription.openai.apiKey', $oa, true);
}
$aa = trim((string) ($_POST['aa_key'] ?? ''));
if ($aa !== '') {
    $upsert($db, 'transcription.assemblyai.apiKey', $aa, true);
}

$_SESSION['flash_msg']  = 'Transcription settings saved.';
$_SESSION['flash_type'] = 'success';
header('Location: ' . Site::url('admin/transcription'));
exit();
