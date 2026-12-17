<?php
// Path: public_html/recordings/transcript.php
/**
 * Recordings — transcript view for a single recording. Segments are
 * rendered as click-to-seek anchors that drive the audio/video player
 * back on /recordings/view via a query-string hash.
 *
 * @package   Portal\Recordings
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/276
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\Site;
use Portal\Core\Transcription;

Auth::ensureSession();
Auth::requireLogin();

$db     = App::db();
$siteId = Site::id();
$id     = (int) ($_GET['id'] ?? 0);

$row = null;
$stmt = $db->prepare(
    'SELECT t.fullText, t.jsonSegments, t.status, t.language, t.generatedAt, t.errorMsg, '
    . '       r.title '
    . 'FROM tblTranscript t INNER JOIN tblRecording r ON r.recordingID = t.recordingID '
    . 'WHERE t.recordingID = ? AND r.siteID = ? LIMIT 1'
);
if ($stmt !== false) {
    $stmt->bind_param('ii', $id, $siteId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

$segments = [];
if ($row !== null && $row['jsonSegments'] !== null) {
    $decoded = json_decode((string) $row['jsonSegments'], true);
    if (is_array($decoded) === true) {
        $segments = $decoded;
    }
}

$pageTitle       = 'Transcript';
$pageDescription = 'The words spoken in this recording, written out.';
$pageSection = 'recordings';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Recordings' => Site::url('recordings'), 'Transcript' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<h1 class="mb-3"><i class="fa-solid fa-closed-captioning me-2"></i>Transcript — <?php echo htmlspecialchars((string) ($row['title'] ?? 'unknown'), ENT_QUOTES, 'UTF-8'); ?></h1>

<?php if ($row === null): ?>
    <div class="alert alert-info">No transcript exists for this recording yet. Admin can queue one from the recording's page.</div>
<?php elseif ((string) $row['status'] !== 'completed'): ?>
    <?php // 🔒 THE PROVIDER'S OWN WORDS ARE FOR AN ADMINISTRATOR ONLY. This page
          //    is read by every member who can see the recording, and a fault's
          //    message can quote what was sent to the outside company. The
          //    status itself is put into plain words by the one place that holds
          //    them, so this page and the recording's own card never disagree. ?>
    <div class="alert alert-warning">
        <?php echo htmlspecialchars(Transcription::statusWords((string) $row['status']), ENT_QUOTES, 'UTF-8'); ?>.
        <?php if (App::isAdmin() === true && $row['errorMsg'] !== null): ?>
            <br><span class="small">Reported reason: <?php echo htmlspecialchars((string) $row['errorMsg'], ENT_QUOTES, 'UTF-8'); ?></span>
        <?php endif; ?>
    </div>
<?php else: ?>
    <p class="text-muted small">Generated <?php echo htmlspecialchars(\Portal\Core\I18n::formatMoment((string) ($row['generatedAt'] ?? ''), 'Y-m-d H:i:s'), ENT_QUOTES, 'UTF-8'); ?>
        · Language <?php echo htmlspecialchars((string) ($row['language'] ?? ''), ENT_QUOTES, 'UTF-8'); ?></p>

    <p><a href="<?php echo htmlspecialchars(Site::url('recordings/view'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo $id; ?>" class="btn btn-outline-secondary btn-sm">← Back to player</a></p>

    <div class="card">
        <div class="card-body" style="line-height:1.7;">
            <?php if (count($segments) > 0): ?>
                <?php foreach ($segments as $s):
                    $start = (float) ($s['start'] ?? 0);
                    $text  = (string) ($s['text']  ?? '');
                    // Whole seconds first: `%` on a float such as 2.5 is a deprecation
                    // notice in PHP 8.5 (it loses the fraction), and the local route
                    // and OpenAI both report fractional start times (#1172).
                    $whole = (int) floor($start);
                    $h = intdiv($whole, 3600);
                    $m = intdiv($whole % 3600, 60);
                    $sec = $whole % 60;
                    $ts = ($h > 0 ? sprintf('%d:%02d:%02d', $h, $m, $sec) : sprintf('%d:%02d', $m, $sec));
                ?>
                    <a href="<?php echo htmlspecialchars(Site::url('recordings/view'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo $id; ?>&t=<?php echo (int) $start; ?>#t=<?php echo (int) $start; ?>"
                       class="text-decoration-none text-muted small me-1"><?php echo htmlspecialchars($ts, ENT_QUOTES, 'UTF-8'); ?></a>
                    <?php echo htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); ?>
                <?php endforeach; ?>
            <?php else: ?>
                <p><?php echo nl2br(htmlspecialchars((string) ($row['fullText'] ?? ''), ENT_QUOTES, 'UTF-8')); ?></p>
            <?php endif; ?>
        </div>
    </div>
<?php endif; ?>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
