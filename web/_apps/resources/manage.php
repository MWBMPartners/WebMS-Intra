<?php
// Path: public_html/resources/manage.php
/**
 * Resource Booking — admin CRUD for resources.
 *
 * @package   Portal\Resources
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/263
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\BookingDayList;
use Portal\Core\Logger;
use Portal\Core\SettingSchema;
use Portal\Core\GeoLocation;
use Portal\Core\Site;
use Portal\Core\What3Words;

require_once PORTAL_CORE . DIRECTORY_SEPARATOR . 'partials' . DIRECTORY_SEPARATOR . 'location-input.php';

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    http_response_code(403);
    exit('Forbidden');
}

$db     = App::db();
$siteId = Site::id();
$flash  = '';
$flashType = 'info';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && Auth::verifyCsrf($_POST['csrf_token'] ?? '') === true) {
    $action = (string) ($_POST['action'] ?? 'create');
    try {
        if ($action === 'daylist') {
            // 📅 What the booking form's day list shows (D-276). Two answers:
            //    the INSTALLATION's (a global administrator only; it caps every
            //    organisation) and this organisation's own, which may be the
            //    same or narrower and is refused, with the reason, if wider.
            //    A field that did not ARRIVE is left alone, never read as empty.
            // Both fields are JUDGED before either is written, so "Nothing was
            // saved" is never untrue.
            $refused    = '';
            $newCeiling = null;
            $newChoice  = null;
            $instPosted = is_string($_POST['installationMode'] ?? null) === true && App::isRootAdmin() === true;
            if ($instPosted === true) {
                $wide = trim($_POST['installationMode']);
                // The schema's own enum check as well as the class's list (#1240's rule).
                if (in_array($wide, BookingDayList::MODES, true) === false || SettingSchema::check(BookingDayList::KEY_INSTALLATION, $wide)['ok'] !== true) {
                    $refused = 'That is not one of the choices.';
                } else {
                    $have = $db->prepare('SELECT COUNT(*) FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` IS NULL');
                    $k    = BookingDayList::KEY_INSTALLATION;
                    $n    = 0;
                    if ($have !== false) {
                        $have->bind_param('s', $k);
                        $have->execute();
                        $have->bind_result($n);
                        $have->fetch();
                        $have->close();
                    }
                    if ((int) $n < 1) {
                        $refused = 'The installation\'s setting is missing, so it cannot be changed here. Run the database upgrade first.';
                    } else {
                        $newCeiling = $wide;
                    }
                }
            }
            if ($refused === '' && is_string($_POST['orgMode'] ?? null) === true) {
                $choice  = trim($_POST['orgMode']);
                $refused = BookingDayList::whyRefused($choice, $newCeiling);
                if ($refused === '' && SettingSchema::check(BookingDayList::KEY_ORGANISATION, $choice, true)['ok'] !== true) {
                    $refused = 'That is not one of the choices.';
                }
                if ($refused !== '') {
                    Logger::activity('BookingDayListRefused', 'Refused: a choice wider than the installation allows for the booking day list', $_SESSION['user_id'] ?? null);
                } else {
                    $newChoice = $choice;
                }
            }
            if ($refused !== '') {
                $flash = $refused . ' Nothing was saved.';
                $flashType = 'danger';
            } else {
                if ($newCeiling !== null) {
                    $up = $db->prepare('UPDATE `tblSettings` SET `settingValue` = ?, `updatedAt` = NOW() WHERE `settingKey` = ? AND `siteID` IS NULL');
                    $k  = BookingDayList::KEY_INSTALLATION;
                    if ($up !== false) {
                        $up->bind_param('ss', $newCeiling, $k);
                        $up->execute();
                        $up->close();
                    }
                    Logger::activity('BookingDayListSaved', 'Changed the widest the room-booking form may show about a day\'s bookings (whole installation)', $_SESSION['user_id'] ?? null);
                }
                if ($newChoice !== null) {
                    $k   = BookingDayList::KEY_ORGANISATION;
                    $del = $db->prepare('DELETE FROM `tblSettings` WHERE `settingKey` = ? AND `siteID` = ?');
                    if ($del !== false) {
                        $del->bind_param('si', $k, $siteId);
                        $del->execute();
                        $del->close();
                    }
                    if ($newChoice !== '') {
                        $ins = $db->prepare('INSERT INTO `tblSettings` (`settingKey`, `settingValue`, `isSensitive`, `siteID`, `updatedAt`) VALUES (?, ?, 0, ?, NOW())');
                        if ($ins !== false) {
                            $ins->bind_param('ssi', $k, $newChoice, $siteId);
                            $ins->execute();
                            $ins->close();
                        }
                    }
                    Logger::activity('BookingDayListSaved', 'Changed what the room-booking form shows about a day\'s bookings', $_SESSION['user_id'] ?? null);
                }
                $flash = ($newCeiling !== null || $newChoice !== null) ? 'Saved.' : 'Nothing was changed.';
                $flashType = ($newCeiling !== null || $newChoice !== null) ? 'success' : 'info';
            }
        } elseif ($action === 'delete') {
            $id = (int) ($_POST['resourceID'] ?? 0);
            $stmt = $db->prepare('UPDATE tblResource SET isActive = 0 WHERE resourceID = ? AND siteID = ?');
            if ($stmt !== false) {
                $stmt->bind_param('ii', $id, $siteId);
                $stmt->execute();
                $stmt->close();
                $flash = 'Resource archived.';
                $flashType = 'success';
            }
        } else {
            $name        = trim((string) ($_POST['name'] ?? ''));
            $description = trim((string) ($_POST['description'] ?? ''));
            $category    = (string) ($_POST['category'] ?? 'room');
            $capacity    = (int) ($_POST['capacity'] ?? 0);
            $location    = trim((string) ($_POST['location'] ?? ''));
            $requiresApproval = isset($_POST['requiresApproval']) ? 1 : 0;
            $rate        = (string) ($_POST['hourlyRate'] ?? '');
            $buffer      = (int) ($_POST['bufferMinutes'] ?? 0);

            if (in_array($category, ['room','equipment','vehicle','other'], true) === false) {
                $category = 'other';
            }
            $cap = $capacity > 0 ? $capacity : null;
            $loc = $location !== '' ? $location : null;
            $desc = $description !== '' ? $description : null;
            // 💷 A blank box means no rate. Any other text is read by the ONE
            //    converter, Currency::parseAmount() (#1004): a figure that could
            //    not be read used to clear the rate without a word, and an absurd
            //    one wrapped through a float. A refusal is thrown to the catch
            //    below, before anything is written. Figures only (D-152).
            $ratePence = null;
            if (trim($rate) !== '') {
                $ratePence = \Portal\Core\Currency::parseAmount($rate, '');
                if (is_string($ratePence) === true) {
                    throw new \RuntimeException('Hourly rate: ' . $ratePence . ' Nothing was saved.');
                }
            }

            // 📍 #456 Chunk A — validated the same as every other new
            // location field; invalid non-empty W3W throws (caught below,
            // flashed as an error, nothing saved).
            // A map position typed but unusable is refused the same way, with
            // the reason (#1030); it used to be saved as no position, under
            // "Resource saved.".
            $positionRefusal = GeoLocation::positionRefusal($_POST['latitude'] ?? null, $_POST['longitude'] ?? null);
            if ($positionRefusal !== null) {
                throw new \RuntimeException($positionRefusal);
            }
            $geoCoords = GeoLocation::validateCoords($_POST['latitude'] ?? null, $_POST['longitude'] ?? null);
            $w3wRaw = trim((string) ($_POST['what3words'] ?? ''));
            $w3w = null;
            if ($w3wRaw !== '') {
                $w3w = GeoLocation::validateW3W($w3wRaw);
                if ($w3w === null) {
                    throw new \RuntimeException(t('location.w3w_invalid'));
                }
            }
            $resLat = $geoCoords['lat'] ?? null;
            $resLng = $geoCoords['lng'] ?? null;
            $geocodedAt = null;
            $geocodeSource = null;
            if ($w3w !== null && What3Words::isConfigured() === true) {
                $verified = What3Words::convertToCoordinates($w3w);
                if ($verified !== null && $resLat === null) {
                    $resLat = $verified['lat'];
                    $resLng = $verified['lng'];
                    $geocodedAt = gmdate('Y-m-d H:i:s');
                    $geocodeSource = 'w3w';
                }
            }
            if ($resLat !== null && $geocodeSource === null) {
                $geocodeSource = 'manual';
            }

            if ($name === '') {
                throw new \RuntimeException('Name required');
            }
            $rateCurrency = \Portal\Core\Currency::ofSite();
            $stmt = $db->prepare(
                'INSERT INTO tblResource (siteID, name, description, category, capacity, location, requiresApproval, '
                . 'hourlyRatePence, bufferMinutes, latitude, longitude, what3words, geocodedAt, geocodeSource, `currency`) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            if ($stmt !== false) {
                // 📍 #456 Chunk A: 9 -> 14 placeholders/vars (+lat[d], +lng[d], +w3w[s], +geocodedAt[s], +geocodeSource[s]).
                $stmt->bind_param(
                    'isssisiiiddssss',
                    $siteId, $name, $desc, $category, $cap, $loc, $requiresApproval, $ratePence, $buffer,
                    $resLat, $resLng, $w3w, $geocodedAt, $geocodeSource,
                    // 💷 The hire rate is in the organisation's currency today, kept on the row (D-139).
                    $rateCurrency
                );
                $stmt->execute();
                $stmt->close();
                $flash = 'Resource saved.';
                $flashType = 'success';
            }
        }
    } catch (\Throwable $e) {
        $flash = 'Error: ' . $e->getMessage();
        $flashType = 'danger';
    }
}

$rows = [];
$rStmt = $db->prepare('SELECT * FROM tblResource WHERE siteID = ? AND isActive = 1 ORDER BY category, name');
if ($rStmt !== false) {
    $rStmt->bind_param('i', $siteId);
    $rStmt->execute();
    $rs = $rStmt->get_result();
    while ($r = $rs->fetch_assoc()) {
        $rows[] = $r;
    }
    $rStmt->close();
}

$dayInstallation = BookingDayList::installationMode();
$dayOwn          = BookingDayList::ownChoice($db, $siteId);
$dayIsRoot       = App::isRootAdmin() === true;

$defaultBuffer = (int) (App::settings()['resources']['default_buffer'] ?? 15);

$pageTitle   = 'Manage Resources';
$pageSection = 'resources';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Resources' => Site::url('resources'), 'Manage' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
$csrf = Auth::csrfToken();
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h1 class="mb-0"><i class="fa-solid fa-screwdriver-wrench me-2"></i>Manage Resources</h1>
    <a href="<?php echo htmlspecialchars(Site::url('resources'), ENT_QUOTES, 'UTF-8'); ?>" class="btn btn-outline-secondary btn-sm">&larr; Resources</a>
</div>

<?php if ($flash !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($flash, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">What the booking form shows about a day</h2>
        <p class="small text-muted">When somebody picks a day, the form lists what is already booked. By default it shows only the taken times. The installation sets the widest an organisation may choose; an organisation that has chosen nothing shows only the taken times.</p>
        <form method="post" class="row g-2 align-items-end">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <input type="hidden" name="action" value="daylist">
            <?php if ($dayIsRoot === true): ?>
                <div class="col-md-5">
                    <label for="dl-inst" class="form-label small">Widest any organisation may choose (whole installation)</label>
                    <select id="dl-inst" name="installationMode" class="form-select form-select-sm">
                        <?php foreach (BookingDayList::MODES as $m): ?>
                            <option value="<?php echo htmlspecialchars($m, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $m === $dayInstallation ? ' selected' : ''; ?>><?php echo htmlspecialchars(BookingDayList::words($m), ENT_QUOTES, 'UTF-8'); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php else: ?>
                <div class="col-12 small">The installation allows up to: <strong><?php echo htmlspecialchars(BookingDayList::words($dayInstallation), ENT_QUOTES, 'UTF-8'); ?></strong>.</div>
            <?php endif; ?>
            <div class="col-md-5">
                <label for="dl-own" class="form-label small">This organisation</label>
                <select id="dl-own" name="orgMode" class="form-select form-select-sm">
                    <option value="">Taken times only (nothing chosen)</option>
                    <?php foreach (BookingDayList::MODES as $m): ?>
                        <option value="<?php echo htmlspecialchars($m, ENT_QUOTES, 'UTF-8'); ?>"<?php echo $m === $dayOwn ? ' selected' : ''; ?>><?php echo htmlspecialchars(BookingDayList::words($m), ENT_QUOTES, 'UTF-8'); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-auto"><button type="submit" class="btn btn-primary btn-sm">Save</button></div>
        </form>
    </div>
</div>

<div class="card mb-4">
    <div class="card-body">
        <h2 class="h5">Add resource</h2>
        <form method="post" class="row g-2">
            <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
            <div class="col-md-6"><label class="form-label small">Name</label><input type="text" name="name" class="form-control form-control-sm" required maxlength="255"></div>
            <div class="col-md-3"><label class="form-label small">Category</label>
                <select name="category" class="form-select form-select-sm">
                    <option value="room">Room</option>
                    <option value="equipment">Equipment</option>
                    <option value="vehicle">Vehicle</option>
                    <option value="other">Other</option>
                </select>
            </div>
            <div class="col-md-3"><label class="form-label small">Capacity (optional)</label><input type="number" name="capacity" min="0" class="form-control form-control-sm"></div>
            <div class="col-md-6"><label class="form-label small">Location</label><input type="text" name="location" class="form-control form-control-sm" maxlength="255"></div>
            <div class="col-md-3"><label class="form-label small">Hourly rate <?php echo htmlspecialchars(\Portal\Core\Currency::label(\Portal\Core\Currency::ofSite()), ENT_QUOTES, 'UTF-8'); ?> (optional)</label><input type="number" step="0.01" name="hourlyRate" min="0" class="form-control form-control-sm"></div>
            <div class="col-md-3"><label class="form-label small">Buffer minutes</label><input type="number" name="bufferMinutes" min="0" max="240" class="form-control form-control-sm" value="<?php echo $defaultBuffer; ?>"></div>
            <?php portal_location_input([
                'showAddress' => false,
                'compact'     => true,
            ]); ?>
            <div class="col-12"><label class="form-label small">Description</label><textarea name="description" class="form-control form-control-sm" rows="2"></textarea></div>
            <div class="col-12">
                <div class="form-check">
                    <input class="form-check-input" type="checkbox" id="reqApproval" name="requiresApproval">
                    <label class="form-check-label small" for="reqApproval">Requires admin approval before bookings are confirmed</label>
                </div>
            </div>
            <div class="col-12"><button type="submit" class="btn btn-primary btn-sm">Save</button></div>
        </form>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <h2 class="h5">Active resources</h2>
        <?php if (count($rows) === 0): ?>
            <p class="text-muted mb-0">None yet.</p>
        <?php else: ?>
            <div class="portal-data-list">
                <?php foreach ($rows as $r): ?>
                    <div class="row py-2 border-bottom align-items-center">
                        <div class="col-md-3"><strong><?php echo htmlspecialchars((string) $r['name'], ENT_QUOTES, 'UTF-8'); ?></strong></div>
                        <div class="col-md-2"><span class="badge bg-light text-dark"><?php echo htmlspecialchars(\Portal\Core\PlainLabels::value((string) $r['category']), ENT_QUOTES, 'UTF-8'); ?></span></div>
                        <div class="col-md-3 small text-muted">
                            <?php echo htmlspecialchars((string) ($r['location'] ?? '—'), ENT_QUOTES, 'UTF-8'); ?>
                            <?php if ($r['capacity'] !== null): ?> · cap <?php echo (int) $r['capacity']; ?><?php endif; ?>
                        </div>
                        <div class="col-md-2 small">
                            <?php if ((int) $r['requiresApproval'] === 1): ?><span class="badge bg-warning text-dark">Approval</span><?php endif; ?>
                            <?php if ($r['hourlyRatePence'] !== null): ?><?php echo htmlspecialchars(\Portal\Core\Currency::format((int) $r['hourlyRatePence'], (string) ($r['currency'] ?? '')), ENT_QUOTES, 'UTF-8'); ?>/hr<?php endif; ?>
                        </div>
                        <div class="col-md-2 text-end">
                            <form method="post" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="resourceID" value="<?php echo (int) $r['resourceID']; ?>">
                                <button type="submit" class="btn btn-outline-danger btn-sm"
                                        data-confirm="Archive this resource? It won't appear in bookings but existing reservations stay." data-confirm-destructive="true">Archive</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
