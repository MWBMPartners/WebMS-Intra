<?php
// Path: public_html/photos/upload.php
/**
 * Photos — upload form. Logged-in users upload to the queue with
 * pending_approval status. Only a copy with its hidden details removed is
 * stored (#1264).
 *
 * @package   Portal\Photos
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/236
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\ImageClean;
use Portal\Core\Photos;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

$db        = App::db();
$siteId    = Site::id();
$userId    = (int) ($_SESSION['user_id'] ?? 0);
$settings  = App::settings()['photos'] ?? [];
$maxMb     = (int) ($settings['maxUploadMb'] ?? 15);
$maxBytes  = $maxMb * 1024 * 1024;

$albums = [];
$rs = $db->query('SELECT albumID, name FROM tblPhotoAlbum WHERE siteID = ' . (int) $siteId . ' ORDER BY name');
if ($rs !== false) {
    while ($r = $rs->fetch_assoc()) {
        $albums[] = $r;
    }
    $rs->free();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (Auth::verifyCsrf($_POST['csrf_token'] ?? '') === false) {
        http_response_code(400);
        exit('Bad request');
    }
    // 📸 SEVERAL FILES IN ONE POST (M18), at most MAX_PER_POST. `photo[]` is
    //    the form's field; a single `photo` (an old bookmark or script) still
    //    works. Each file goes through the SAME checks as before, on its own,
    //    and gets its own result line: one bad file never stops the good ones
    //    already stored, and never undoes them.
    $files = [];
    if (isset($_FILES['photo']) === true && is_array($_FILES['photo']['error'] ?? null) === true) {
        foreach (array_keys($_FILES['photo']['error']) as $k) {
            $files[] = [
                'name'     => is_string($_FILES['photo']['name'][$k] ?? null) === true ? $_FILES['photo']['name'][$k] : '',
                'tmp_name' => is_string($_FILES['photo']['tmp_name'][$k] ?? null) === true ? $_FILES['photo']['tmp_name'][$k] : '',
                'error'    => (int) ($_FILES['photo']['error'][$k] ?? UPLOAD_ERR_NO_FILE),
                'size'     => (int) ($_FILES['photo']['size'][$k] ?? 0),
            ];
        }
    } elseif (isset($_FILES['photo']) === true && is_array($_FILES['photo']) === true && is_scalar($_FILES['photo']['error'] ?? null) === true) {
        $files[] = [
            'name'     => is_string($_FILES['photo']['name'] ?? null) === true ? $_FILES['photo']['name'] : '',
            'tmp_name' => is_string($_FILES['photo']['tmp_name'] ?? null) === true ? $_FILES['photo']['tmp_name'] : '',
            'error'    => (int) $_FILES['photo']['error'],
            'size'     => (int) ($_FILES['photo']['size'] ?? 0),
        ];
    }
    // A slot the browser sent empty (no file chosen) is not a file.
    $files = array_values(array_filter($files, static fn (array $f): bool => $f['error'] !== UPLOAD_ERR_NO_FILE));
    if (count($files) === 0) {
        $_SESSION['flash_msg']  = 'No file uploaded.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('photos/upload'));
        exit();
    }
    if (count($files) > Photos::MAX_PER_POST) {
        $_SESSION['flash_msg']  = 'Please send at most ' . Photos::MAX_PER_POST . ' photos at a time. Nothing was uploaded.';
        $_SESSION['flash_type'] = 'danger';
        header('Location: ' . Site::url('photos/upload'));
        exit();
    }

    // The album must be one of THIS organisation's; anything else is "no album".
    $albumId = (int) ($_POST['albumID'] ?? 0) ?: null;
    if ($albumId !== null && in_array($albumId, array_map(static fn (array $a): int => (int) $a['albumID'], $albums), true) === false) {
        $albumId = null;
    }
    $caption = is_string($_POST['caption'] ?? null) === true ? trim($_POST['caption']) : '';
    $vis     = is_string($_POST['visibility'] ?? null) === true ? $_POST['visibility'] : 'inherit';
    if (in_array($vis, ['public','volunteers','staff','admin_only','inherit'], true) === false) {
        $vis = 'inherit';
    }

    // 🛡️ Never trust the client-declared MIME type ($f['type']) — finfo-sniff
    // the real type from the uploaded bytes and derive the stored extension
    // from THAT, mirroring documents/api/create.php's allowlist pattern.
    $allowedMimeExt = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    $results = [];
    $stored  = 0;
    foreach ($files as $f) {
        $label = $f['name'] !== '' ? mb_substr(basename($f['name']), 0, 80) : 'A file';
        if ($f['error'] !== UPLOAD_ERR_OK) {
            $results[] = [false, $label . ': not uploaded (' . ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE ? 'too large' : 'the upload did not finish') . ').'];
            continue;
        }
        if ($f['size'] > $maxBytes) {
            $results[] = [false, $label . ': larger than ' . $maxMb . ' MB.'];
            continue;
        }
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $sniffedMime = $finfo !== false ? finfo_file($finfo, $f['tmp_name']) : false;
        // ⚠️ No `finfo_close()` (#1003). It has done nothing since PHP 8.1 — the
        //    finfo object is freed when it goes out of scope — and PHP 8.5 deprecates
        //    it, so every upload here wrote a deprecation notice into the portal's
        //    error log. Removing it changes nothing about the type found above.
        if ($sniffedMime === false || array_key_exists($sniffedMime, $allowedMimeExt) === false) {
            $results[] = [false, $label . ': only JPEG / PNG / WebP accepted.'];
            continue;
        }
        $mime = $sniffedMime;
        $ext  = $allowedMimeExt[$sniffedMime];
        $name = 'q-' . date('Ymd_His') . '-' . bin2hex(random_bytes(6)) . '.' . $ext;
        $dst  = Photos::queueDir() . DIRECTORY_SEPARATOR . $name;
        // 🧼 Only a clean copy is kept (#1264): a phone photo carries where it
        //    was taken. One that cannot be cleaned is refused, never stored.
        //    The date it was taken is read first, because cleaning removes it.
        $taken = is_uploaded_file($f['tmp_name']) === true ? Photos::exifTakenAt($f['tmp_name']) : null;
        $clean = is_uploaded_file($f['tmp_name']) === true ? ImageClean::clean($f['tmp_name'], $mime) : null;
        if ($clean === null || $clean['status'] !== ImageClean::CLEANED || $clean['bytes'] === null) {
            // A large JPEG never lands here (its details are left out without opening it), so for a
            // PNG or WebP the useful advice is to send it as a JPEG.
            $results[] = [false, $label . ': not uploaded, because its hidden details (such as where it was taken) could not be removed. '
                . ($mime === 'image/jpeg'
                    ? 'The file may be damaged. Try saving it again and sending the new copy.'
                    : 'It may be too large, animated or damaged. Try saving it as a JPEG and sending that.')];
            continue;
        }
        if (@file_put_contents($dst, $clean['bytes']) !== strlen($clean['bytes'])) {
            if (is_file($dst) === true) {
                unlink($dst);
            }
            $results[] = [false, $label . ': could not be saved.'];
            continue;
        }

        $width = null;
        $height = null;
        $info = @getimagesize($dst);
        if ($info !== false) {
            $width  = (int) $info[0];
            $height = (int) $info[1];
        }
        $rel  = 'queue' . DIRECTORY_SEPARATOR . $name;
        $size = strlen($clean['bytes']);

        // A row that cannot be written must not leave its file behind with
        // nothing pointing at it: the file is removed and the line says so.
        $ok = false;
        try {
            $stmt = $db->prepare(
                'INSERT INTO tblPhoto (siteID, albumID, uploadedByUserID, filePath, originalFilename, '
                . 'mimeType, fileSize, widthPx, heightPx, caption, visibility, status, takenAt) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "pending_approval", ?)'
            );
            if ($stmt !== false) {
                $origName = $f['name'];
                $stmt->bind_param(
                    'iiissssiisss',
                    $siteId, $albumId, $userId, $rel, $origName, $mime, $size, $width, $height, $caption, $vis, $taken
                );
                $ok = $stmt->execute() === true;
                $stmt->close();
            }
        } catch (\Throwable $e) {
            $ok = false;
        }
        if ($ok === false) {
            if (is_file($dst) === true) {
                unlink($dst);
            }
            $results[] = [false, $label . ': could not be recorded, so it was not kept.'];
            continue;
        }
        $stored++;
        $results[] = [true, $label . ': uploaded, waiting for a moderator.'
            . ($clean['resized'] === true ? ' It was made smaller, to ' . ImageClean::MAX_EDGE . ' pixels on its longest side.' : '')];
    }

    $_SESSION['photo_upload_results'] = $results;
    $_SESSION['flash_msg']  = $stored . ' of ' . count($files) . ' photo' . (count($files) === 1 ? '' : 's') . ' uploaded.';
    $_SESSION['flash_type'] = $stored === count($files) ? 'success' : ($stored === 0 ? 'danger' : 'warning');
    header('Location: ' . Site::url('photos/upload'));
    exit();
}

$uploadResults = is_array($_SESSION['photo_upload_results'] ?? null) === true ? $_SESSION['photo_upload_results'] : [];
unset($_SESSION['photo_upload_results']);
$csrf = Auth::csrfToken();

$pageTitle   = 'Upload photo';
$pageSection = 'photos';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Photos' => Site::url('photos'), 'Upload' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if (count($uploadResults) > 0): ?>
    <ul class="list-unstyled small" data-upload-results>
        <?php foreach ($uploadResults as $line): ?>
            <li class="<?php echo $line[0] === true ? 'text-success' : 'text-danger'; ?>"><?php echo htmlspecialchars((string) $line[1], ENT_QUOTES, 'UTF-8'); ?></li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<h1 class="mb-3"><i class="fa-solid fa-upload me-2"></i>Upload photos</h1>
<p class="text-secondary">Photos are reviewed by a moderator before publishing. Hidden details, such as where a photo was taken, are removed. Very large pictures are made smaller where this server can manage it; otherwise a large JPEG keeps its full size. Up to <?php echo (int) Photos::MAX_PER_POST; ?> photos at once, each max <?php echo (int) $maxMb; ?> MB. JPEG / PNG / WebP.</p>

<form method="post" enctype="multipart/form-data" class="card"><div class="card-body row g-3">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
    <div class="col-md-6">
        <label for="f-photo" class="form-label">Photos</label>
        <input id="f-photo" type="file" class="form-control" name="photo[]" multiple accept="image/jpeg,image/png,image/webp" required>
    </div>
    <div class="col-md-6">
        <label for="f-albumID" class="form-label">Album</label>
        <select id="f-albumID" class="form-select" name="albumID">
            <option value="0">— No album (admin to assign) —</option>
            <?php foreach ($albums as $a): ?>
                <option value="<?php echo (int) $a['albumID']; ?>"><?php echo htmlspecialchars((string) $a['name'], ENT_QUOTES, 'UTF-8'); ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="col-md-8">
        <label for="f-caption" class="form-label">Caption (optional)</label>
        <input id="f-caption" type="text" class="form-control" name="caption" maxlength="500">
    </div>
    <div class="col-md-4">
        <label for="f-visibility" class="form-label">Visibility</label>
        <select id="f-visibility" class="form-select" name="visibility">
            <option value="inherit">Inherit from album</option>
            <option value="public">Public</option>
            <option value="volunteers">Volunteers</option>
            <option value="staff">Staff</option>
            <option value="admin_only">Admin only</option>
        </select>
    </div>
    <div class="col-12">
        <button class="btn btn-primary" type="submit"><i class="fa-solid fa-upload me-1"></i>Upload for review</button>
        <a href="<?php echo htmlspecialchars(Site::url('photos'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary">Cancel</a>
    </div>
</div></form>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
