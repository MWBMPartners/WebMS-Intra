<?php
// Path: web/_core/templates/data-copy-print.php
/**
 * -----------------------------------------------------------------------------
 * A member's data copy, set out to read and print 🖨️ (#1263 M21)
 * -----------------------------------------------------------------------------
 * The same `$payload` the JSON download is built from (`account/data-export`
 * builds it ONCE and branches only at the very end: JSON, or this), so the two
 * can never disagree about what is held. Every kind of record in
 * `$payload['data']` gets a section here and nothing is left out: the test
 * (`tools/data-copy-selftest.php`) checks both ways, key by key.
 *
 * Headings are the plain words of the kind (the key set out as words; the list
 * "What else we hold" already carries `DataKinds` phrases in its own rows) and
 * never a table name. Every value is escaped; an empty kind says so; nothing is
 * drawn as a `<table>`. Print styling is `print.css`, loaded by the header.
 *
 * Needs: `$payload` (array), the page already inside header.php/footer.php.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/1263
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

/** "mailWaitingToBeSent" → "Mail waiting to be sent"; "userID" → "User ID". */
$dcpWords = static function (string $key): string {
    $spaced = (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', ' ', $key);
    $spaced = (string) preg_replace_callback('/\b([A-Z][a-z]+)\b/', static fn (array $m): string => strtolower($m[1]), $spaced);

    return ucfirst($spaced);
};

/** One value as text. Arrays are written compactly; nothing is left unescaped. */
$dcpValue = static function (mixed $value): string {
    if ($value === null) {
        return '—';
    }
    if ($value === true) {
        return 'Yes';
    }
    if ($value === false) {
        return 'No';
    }
    if (is_array($value) === true) {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    return (string) $value;
};

$dcpE = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

/** One record: label and value pairs. */
$dcpRecord = static function (array $record) use ($dcpWords, $dcpValue, $dcpE): void {
    echo '<dl class="row mb-2 border-bottom pb-2" data-copy-record>';
    foreach ($record as $name => $value) {
        echo '<dt class="col-sm-4 text-muted fw-normal">' . $dcpE($dcpWords((string) $name)) . '</dt>';
        echo '<dd class="col-sm-8 mb-1" style="word-break:break-word;">' . $dcpE($dcpValue($value)) . '</dd>';
    }
    echo '</dl>';
};

$dcpSubject = is_array($payload['subject'] ?? null) === true ? $payload['subject'] : [];
$dcpData    = is_array($payload['data'] ?? null) === true ? $payload['data'] : [];
$dcpShort   = is_array($payload['shortened'] ?? null) === true ? $payload['shortened'] : [];
?>
<div class="d-flex justify-content-between align-items-start mb-3 d-print-none">
    <h1 class="mb-1"><i class="fa-solid fa-print me-2"></i>Your data, to read or print</h1>
    <button type="button" class="btn btn-primary btn-sm" data-portal-print>Print this page</button>
</div>
<h1 class="d-none d-print-block h3">Your data</h1>
<p class="text-secondary" data-copy-intro>
    A copy of what the portal holds about you, written out in full. It is the same information as the file you can download, set out to read.
    Prepared <?php echo $dcpE((string) ($payload['exportedAt'] ?? '')); ?> for <?php echo $dcpE($dcpValue($dcpSubject['emailAddress'] ?? null)); ?>.
    This page is private to you: close it when you are done, and do not leave a printed copy where others can read it.
</p>

<?php foreach ($dcpData as $kind => $rows): ?>
    <section class="mb-4" data-copy-kind="<?php echo $dcpE((string) $kind); ?>">
        <h2 class="h5 border-bottom pb-1"><?php echo $dcpE($dcpWords((string) $kind)); ?></h2>
        <?php if (isset($dcpShort[$kind]) === true): ?>
            <p class="small text-warning" data-copy-shortened><?php echo $dcpE((string) $dcpShort[$kind]); ?></p>
        <?php endif; ?>
        <?php if (is_array($rows) === false && $rows !== null && $rows !== ''): ?>
            <?php $dcpRecord(['value' => $rows]); ?>
        <?php elseif (is_array($rows) === false || count($rows) === 0): ?>
            <p class="text-muted small mb-0">Nothing held.</p>
        <?php elseif (array_is_list($rows) === true): ?>
            <?php foreach ($rows as $row): ?>
                <?php is_array($row) === true ? $dcpRecord($row) : $dcpRecord(['value' => $row]); ?>
            <?php endforeach; ?>
        <?php else: ?>
            <?php $dcpRecord($rows); ?>
        <?php endif; ?>
    </section>
<?php endforeach; ?>

<?php // 🖨️ The print button: a listener carrying this answer's nonce (an element handler would be refused, #625). ?>
<script nonce="<?php echo htmlspecialchars(\Portal\Core\App::cspNonce(), ENT_QUOTES, 'UTF-8'); ?>">
    (function () {
        var button = document.querySelector('[data-portal-print]');
        if (button) { button.addEventListener('click', function () { window.print(); }); }
    }());
</script>
