<?php
// Path: _apps/admin/transcription/index.php
/**
 * -----------------------------------------------------------------------------
 * Admin — Transcription: the queue, what it has cost, and who may change what 🗒
 * -----------------------------------------------------------------------------
 * THREE THINGS WERE WRONG HERE, and the first one made the whole feature inert.
 *
 * 1. THE "PROCESS NEXT" BUTTON WAS INSIDE THE SAVE FORM. HTML has no nested
 *    forms: a parser that meets a second `<form>` while one is open DROPS the
 *    tag and keeps its contents, so the button's owner became the outer form
 *    and pressing "Process next 5" posted the configuration to
 *    `admin/transcription/save`. Measured rather than assumed — PHP 8.4's own
 *    spec-compliant parser (`Dom\HTMLDocument`) reports ONE form in that markup
 *    and gives the button the Save form's action. So the only control anywhere
 *    that could drain the queue silently saved the settings instead, said
 *    "Transcription settings saved", and transcribed nothing. Ever.
 *
 * 2. IT SHOWED EVERY ORGANISATION'S WORK TO ANY ORGANISATION'S ADMINISTRATOR.
 *    The counts, the month's spend and the "Recent transcripts" list were read
 *    with no organisation filter at all, and that list carries recording
 *    TITLES. `App::isAdmin()` is true for an administrator of a single
 *    organisation, and an installation may serve organisations with nothing to
 *    do with one another. Everything is now read through the scoped methods on
 *    `Transcription`, which is the one place those queries live.
 *
 * 3. IT OFFERED A SAVE BUTTON TO PEOPLE WHO MAY NOT SAVE. Every setting on this
 *    page is installation-wide — one provider, one API key, paid for by whoever
 *    runs the installation — and `save.php` has refused anybody but a global
 *    administrator since 11 September 2026. Its own header says the page "was
 *    not changed, so an administrator of one organisation still sees a Save
 *    button there". They no longer do: they see what is set, and who to ask.
 *
 * WHAT A PER-ORGANISATION ADMINISTRATOR MAY STILL DO, and why that is right:
 * press "Process next". Draining their OWN organisation's queue is their
 * business, and what bounds it is the monthly budget below rather than their
 * role — which is the whole reason that budget now exists.
 *
 * @package   Portal\Admin
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.5.0
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/276
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

use Portal\Core\TranscriptRetention;
use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\InstallationSettings;
use Portal\Core\Router;
use Portal\Core\Site;
use Portal\Core\Transcription;

Auth::ensureSession();
Auth::requireLogin();
if (App::isAdmin() === false) {
    Router::renderError(403);

    return;
}

$siteId     = Site::id();
// 🏛️ EVERY field on this form is written INSTALLATION-WIDE by save.php — the
//    row with `siteID IS NULL` — so every one is read back from the
//    installation's OWN layer, never from $SETTINGS (#674).
//
//    WHY THAT MATTERS, because it is not obvious from reading either file
//    alone. $SETTINGS has already merged the installation's rows with the open
//    organisation's by the time this page runs. Filling these boxes from it
//    showed THIS ORGANISATION's value while Save wrote the INSTALLATION's, so a
//    global administrator who opened the page while in an organisation holding
//    its own override — and pressed Save without touching anything — made that
//    override everyone's. **It needed no mistake by anybody**, and it is the
//    wrong direction across a boundary between two parties: the installation's
//    administrator may be a hosting provider and the organisations its
//    customers (#668, owner 29 October 2026).
//
//    Section S of tools/transcription-pages-selftest.php proves it: with the
//    merged read put back, S04 records the installation's provider changing
//    from `openai` to `assemblyai` on a Save that touched nothing.
$installed  = InstallationSettings::layer()['transcription'] ?? [];
$settings   = $installed;
$isGlobal   = App::isRootAdmin() === true;
$enabled    = (string) ($settings['enabled'] ?? '0') === '1';
$provider   = (string) ($settings['provider'] ?? 'openai');
$language   = (string) ($settings['language'] ?? 'en');
$batch      = (int) ($settings['batchSize'] ?? 5);
$hasOaKey   = ((string) ($settings['openai']['apiKey'] ?? '')) !== '';
$oaModel    = (string) ($settings['openai']['model'] ?? 'whisper-1');
$hasAaKey   = ((string) ($settings['assemblyai']['apiKey'] ?? '')) !== '';
$localBin   = (string) ($settings['local']['binPath'] ?? '');
$localModel = (string) ($settings['local']['modelPath'] ?? '');
// 🖥️ Why the STORED program / model file cannot be used, in words (#1172). Asked
//    of the same judge the save and the run ask, so the page cannot say "fine"
//    about a path the run would refuse.
$localBinWhy   = trim($localBin) === '' ? '' : Transcription::whyLocalProgramUnusable($localBin);
$localModelWhy = trim($localModel) === '' ? '' : Transcription::whyLocalModelUnusable($localModel);

// ⚖️ TWO LAYERS, TWO DIFFERENT QUESTIONS, and the page must not confuse them.
//
//    The BOXES above show the INSTALLATION's settings, because that is what
//    Save writes (#674). But anything that says what a RUN WILL DO has to read
//    the MERGED value, because that is what `/admin/transcription/run` and
//    `recordings/transcribe` read — `run.php`'s own comment says readiness is
//    "the same question the page asks… one place decides, both ask it".
//
//    Judging readiness on the installation layer broke exactly that. With no
//    installation key but an organisation row holding one, the page said "no
//    transcription company is set up" and drew the button `disabled`, while a
//    posted run would have worked; and "Process next N" showed a different N
//    from the number a run would take. Found by the independent check of
//    30 October 2026.
$merged     = App::settings()['transcription'] ?? [];
$ready      = Transcription::providerIsReady($merged);
$batchInRun = (int) ($merged['batchSize'] ?? 5);
$differing  = [];
$flatten    = static function (array $from, string $prefix = '') use (&$flatten): array {
    $flat = [];
    foreach ($from as $key => $value) {
        $name = $prefix === '' ? (string) $key : $prefix . '.' . (string) $key;
        if (is_array($value) === true) {
            $flat = array_merge($flat, $flatten($value, $name));
            continue;
        }
        $flat[$name] = (string) $value;
    }
    return $flat;
};
$flatInstalled = $flatten($installed);
foreach ($flatten($merged) as $name => $value) {
    // Only the NAME of a differing setting is ever shown: a value here could be
    // an API key.
    if (($flatInstalled[$name] ?? null) !== $value) {
        $differing[] = $name;
    }
}

// 💳 The budget. `ProviderSpend::whyRefused()` is the ONE place the two levels
//    are weighed against each other (#993): the installation's figure in the
//    installation's currency and an organisation's own figure in ITS currency,
//    the stricter winning (#668, D-194, owner 29 October 2026). The
//    installation's own figure is the form box's value (#674); the card below
//    says what each level allows and what this month's spending counts as
//    against it, so a number on screen is always attributed to a level.
$installCap  = \Portal\Core\ProviderSpend::installationFigure($db, 'transcription');
$spendLines  = \Portal\Core\ProviderSpend::pageLines(\Portal\Core\ProviderSpend::monthSummary($db, $siteId, 'transcription', (string) ((App::settings()['transcription'] ?? [])['provider'] ?? 'openai')));
$queueStats   = Transcription::queueStatsFor($siteId);
$recent       = Transcription::recentFor($siteId, 30);

$flashMsg  = $_SESSION['flash_msg']  ?? '';
$flashType = $_SESSION['flash_type'] ?? '';
unset($_SESSION['flash_msg'], $_SESSION['flash_type']);
$csrf = Auth::csrfToken();

$pageTitle       = 'Transcription';
$pageDescription = 'Turn recordings into text you can search, and see what it has cost this month.';
$pageSection     = 'admin';
$breadcrumbs     = ['Dashboard' => Site::url(''), 'Admin' => Site::url('admin'), 'Transcription' => ''];
require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if ($flashMsg !== ''): ?>
    <div class="alert alert-<?php echo htmlspecialchars($flashType !== '' ? $flashType : 'info', ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($flashMsg, ENT_QUOTES, 'UTF-8'); ?></div>
<?php endif; ?>

<h1 class="mb-3"><i class="fa-solid fa-closed-captioning me-2"></i>Transcription</h1>

<?php // 🏛️ Every box on this page is the INSTALLATION's setting, and this says so
      //    when the organisation you are in holds a row of its own that the
      //    boxes therefore do not show. Nothing in the portal writes such a
      //    row, so its presence means somebody put it there — and everything
      //    that actually runs a transcription reads the merged value, so the
      //    difference is a real difference in behaviour, not a display quirk.
      //    Only the KEY NAMES are listed: a value here could be an API key.
      //    (#674; the boundary it protects is #668.) ?>
<?php if ($differing !== []): ?>
    <div class="alert alert-info">
        <strong>This organisation has its own value for
        <?php echo count($differing) === 1 ? 'one of these settings' : 'some of these settings'; ?>.</strong>
        The boxes below show <em>the installation's</em> settings, which is what Saving writes — so
        they are not what this organisation is currently using. The
        <?php echo count($differing) === 1 ? 'setting that differs is' : 'settings that differ are'; ?>:
        <?php foreach ($differing as $i => $name): ?><code><?php echo htmlspecialchars('transcription.' . $name, ENT_QUOTES, 'UTF-8'); ?></code><?php echo $i < count($differing) - 1 ? ', ' : ''; ?><?php endforeach; ?>.
        Nothing in the portal creates an organisation-level row for these, so one is worth looking into.
    </div>
<?php endif; ?>

<?php // 🚦 Nothing here does anything until a company has been set up. Said at
      //    the top rather than left for somebody to work out from a queue that
      //    never moves. ?>
<?php if ($ready === false): ?>
    <?php $localSetupNow = (string) ($merged['provider'] ?? 'openai') === 'local' ? Transcription::localSetup($merged) : null; ?>
    <?php if ($localSetupNow !== null): ?>
    <div class="alert alert-warning" data-local-not-ready="1">
        <strong>The local whisper.cpp route is chosen but cannot be used yet:</strong>
        <?php echo htmlspecialchars(Transcription::localSetupWords($localSetupNow['which'], $localSetupNow['why']), ENT_QUOTES, 'UTF-8'); ?>
    </div>
    <?php else: ?>
    <div class="alert alert-warning">
        <strong>No transcription company is set up yet.</strong>
        Recordings can be put in the queue, but nothing will be transcribed until
        <?php echo $isGlobal === true ? 'you choose a company below and enter its key.' : 'a global administrator chooses one and enters its key.'; ?>
    </div>
    <?php endif; ?>
<?php endif; ?>

<?php // ⏱️ A job that says "processing" but was handed over too long ago to
      //    still be running. This is what a shared host leaves behind when it
      //    kills a long request, and it is the one thing that explains a
      //    recording that never finishes, so it is said plainly. ?>
<?php if ($queueStats['stuck'] > 0): ?>
    <div class="alert alert-info">
        <strong><?php echo (int) $queueStats['stuck']; ?></strong>
        <?php echo $queueStats['stuck'] === 1 ? 'recording was' : 'recordings were'; ?>
        sent to the transcription company and never came back &mdash; most likely the request was cut
        short by the server. <?php echo $queueStats['stuck'] === 1 ? 'It' : 'They'; ?> can be sent again
        from the recording's own page. <strong>That attempt may well have been charged for</strong>, and
        nothing here can tell: the request may have died before the company was reached, while it was
        working, or after it finished and before the answer could be written down.
    </div>
<?php endif; ?>

<div class="row g-3 mb-3">
    <div class="col-md-3"><div class="card"><div class="card-body">
        <div class="small text-muted">Waiting</div>
        <div class="display-6"><?php echo (int) $queueStats['queued']; ?></div>
    </div></div></div>
    <div class="col-md-3"><div class="card"><div class="card-body">
        <div class="small text-muted">Ready to read</div>
        <div class="display-6"><?php echo (int) $queueStats['completed']; ?></div>
    </div></div></div>
    <div class="col-md-3"><div class="card"><div class="card-body">
        <div class="small text-muted">Could not be done</div>
        <div class="display-6"><?php echo (int) $queueStats['failed']; ?></div>
    </div></div></div>
    <div class="col-md-3"><div class="card"><div class="card-body">
        <div class="small text-muted">This month</div>
        <div class="h4"><?php echo htmlspecialchars($spendLines['spent'], ENT_QUOTES, 'UTF-8'); ?></div>
        <?php foreach ($spendLines['limits'] as $limitLine): ?>
            <div class="small text-muted"><?php echo htmlspecialchars($limitLine, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endforeach; ?>
        <?php if ($spendLines['refusal'] !== ''): ?>
            <div class="small text-danger mt-1" data-spend-refusal><?php echo htmlspecialchars($spendLines['refusal'], ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>
    </div></div></div>
</div>

<?php // ▶️ THE QUEUE BUTTON, IN A FORM OF ITS OWN.
      //
      //    This used to sit INSIDE the configuration form below, which is not
      //    something HTML allows: the inner tag is dropped and the button ends
      //    up owned by the outer form, so pressing it saved the settings and
      //    drained nothing. It is first on the page now, and nothing may put it
      //    back inside another form. ?>
<div class="card mb-3">
    <div class="card-header"><strong>The queue</strong></div>
    <div class="card-body">
        <?php if ((int) $queueStats['queued'] > 0): ?>
            <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/transcription/run'), ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                <button class="btn btn-outline-success" type="submit" <?php echo $ready === false ? 'disabled' : ''; ?>>
                    <i class="fa-solid fa-play me-1"></i>Process next <?php echo (int) $batchInRun; ?>
                </button>
                <div class="form-text">
                    Sends up to <?php echo (int) $batchInRun; ?> of your organisation's waiting recordings to the
                    transcription company, which charges for each one. This can take several minutes and the
                    page will wait for it. Nothing happens on its own: the queue only moves when somebody
                    presses this.
                </div>
            </form>
        <?php else: ?>
            <p class="text-muted mb-0">
                Nothing is waiting. A recording is put in the queue with the &ldquo;Transcribe&rdquo; button on
                its own page under <a href="<?php echo htmlspecialchars(Site::url('recordings'), ENT_QUOTES, 'UTF-8'); ?>">Recordings</a>.
            </p>
        <?php endif; ?>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header"><strong>Configuration</strong></div>
    <div class="card-body">
        <?php if ($isGlobal === false): ?>
            <?php // 🚧 Read-only for an administrator of one organisation, and
                  //    NOT by disabling the controls: a disabled control is not
                  //    submitted, so a half-disabled form posts gaps and Save
                  //    quietly writes defaults over somebody's choices. This
                  //    project has been caught by exactly that. There is simply
                  //    no form here. ?>
            <div class="alert alert-secondary">
                These settings apply to <strong>every organisation on this installation</strong> &mdash; one
                transcription company, one account, one bill. Only a global administrator can change them.
                Your own organisation's settings are on the main Settings page and are unaffected.
            </div>
            <div class="portal-data-list small">
                <div class="row py-1 border-bottom"><div class="col-md-4 text-muted">Switched on</div><div class="col-md-8"><?php echo $enabled === true ? 'Yes' : 'No'; ?></div></div>
                <div class="row py-1 border-bottom"><div class="col-md-4 text-muted">Company</div><div class="col-md-8"><?php
                    echo htmlspecialchars(match ($provider) {
                        'openai'     => 'OpenAI Whisper',
                        'assemblyai' => 'AssemblyAI',
                        'local'      => 'Local whisper program on this server',
                        default      => $provider,
                    }, ENT_QUOTES, 'UTF-8');
                ?></div></div>
                <div class="row py-1 border-bottom"><div class="col-md-4 text-muted">Account key</div><div class="col-md-8"><?php echo $ready === true ? 'Set' : 'Not set'; ?></div></div>
                <div class="row py-1 border-bottom"><div class="col-md-4 text-muted">Language</div><div class="col-md-8"><?php echo htmlspecialchars($language, ENT_QUOTES, 'UTF-8'); ?></div></div>
                <div class="row py-1 border-bottom"><div class="col-md-4 text-muted">Recordings per run</div><div class="col-md-8"><?php echo (int) $batchInRun; ?></div></div>
                <div class="row py-1"><div class="col-md-4 text-muted">Monthly budget</div><div class="col-md-8"><?php echo htmlspecialchars(\Portal\Core\Currency::format($installCap, \Portal\Core\Currency::ofInstallation()), ENT_QUOTES, 'UTF-8'); ?> (the installation's limit; an organisation may hold itself to less)</div></div>
            </div>
        <?php else: ?>
            <form method="post" action="<?php echo htmlspecialchars(Site::url('admin/transcription/save'), ENT_QUOTES, 'UTF-8'); ?>" class="row g-3">
                <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($csrf, ENT_QUOTES, 'UTF-8'); ?>">
                <div class="col-md-3">
                    <label class="form-label" for="tProvider">Company</label>
                    <select class="form-select" id="tProvider" name="provider">
                        <option value="openai"     <?php echo $provider === 'openai'     ? 'selected' : ''; ?>>OpenAI Whisper</option>
                        <option value="assemblyai" <?php echo $provider === 'assemblyai' ? 'selected' : ''; ?>>AssemblyAI</option>
                        <option value="local"      <?php echo $provider === 'local'      ? 'selected' : ''; ?>>Local whisper.cpp</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="tLanguage">Language</label>
                    <input type="text" class="form-control" id="tLanguage" name="language" value="<?php echo htmlspecialchars($language, ENT_QUOTES, 'UTF-8'); ?>" maxlength="10" placeholder="en">
                </div>
                <div class="col-md-2">
                    <label class="form-label" for="tBatch">Per run</label>
                    <input type="number" min="1" max="50" class="form-control" id="tBatch" name="batchSize" value="<?php echo (int) $batch; ?>">
                </div>
                <div class="col-md-3">
                    <label class="form-label" for="tCap">Monthly budget (pence)</label>
                    <input type="number" min="0" max="<?php echo (int) Transcription::HARD_MAX_CAP_PENCE; ?>" class="form-control" id="tCap" name="monthCapPence" value="<?php echo (int) $installCap; ?>">
                    <div class="form-text">
                        <?php echo htmlspecialchars(\Portal\Core\Currency::prefix(\Portal\Core\Currency::ofInstallation()), ENT_QUOTES, 'UTF-8'), number_format($installCap / 100, 2); ?> a month.
                        This is the MOST any organisation on the installation may spend; an organisation can
                        hold itself to less and can never give itself more.
                    </div>
                </div>
                <div class="col-md-3">
                    <?php
                    // 🎙️ How long a transcript is kept (#714).
                    //
                    //    WHY IT IS HERE and not on an organisation's own
                    //    settings page: a transcript is the VERBATIM words of a
                    //    recording, nothing removed one before this, and an
                    //    erasure request cannot reach one (no column says whose
                    //    words they are, and it is a record of a meeting
                    //    involving other people). So a time limit is the only
                    //    mechanism there is, and it belongs with the other
                    //    installation-wide transcription settings.
                    //
                    //    READ FROM THE INSTALLATION'S OWN LAYER, never from the
                    //    merged array (#674): a box filled from the merged
                    //    settings would show the open organisation's value while
                    //    Save writes the installation's, so one press of Save on
                    //    an untouched form would make it everybody's.
                    //    ⚠️ TWO QUESTIONS, NOT ONE, AND THE BOX USED TO ASK ONLY
                    //       THE WRONG ONE (#722, found 3 November 2026).
                    //       `installationAllows()` answers a number of DAYS and
                    //       NEVER 0: where "for ever" is stored it hands back
                    //       the hard maximum, because that is the ceiling to
                    //       compare against and to put in a form's `max`. So
                    //       this box prefilled 3650 on an installation that had
                    //       chosen "keep for ever", the "Kept for ever."
                    //       sentence below could never print, and a plain Save
                    //       over an untouched form turned for-ever into ten
                    //       years. `installationAllowsForEver()` is the other
                    //       question, and a page needs both (#668).
                    $installForEver = TranscriptRetention::installationAllowsForEver();
                    $installDays    = $installForEver === true ? 0 : TranscriptRetention::installationAllows();
                    ?>
                    <label class="form-label" for="tKeep">Keep transcripts for (days)</label>
                    <input type="number" min="0" max="<?php echo (int) TranscriptRetention::HARD_MAX_DAYS; ?>" class="form-control" id="tKeep" name="transcriptDays" value="<?php echo (int) $installDays; ?>">
                    <div class="form-text">
                        <?php echo $installDays === 0
                            ? 'Kept for ever.'
                            : 'Past ' . (int) $installDays . ' days the written-out words are deleted and the recording is kept.'; ?>
                        A transcript is everything that was said aloud, so this is the only limit on how long
                        the portal holds it. 0 means keep for ever.
                        <?php /* 🏢 #722 — the third tier, and the link is what makes it reachable:
                                 an organisation's own administrator may hold their own organisation
                                 to a SHORTER period, never a longer one. */ ?>
                        <br><a href="<?php echo htmlspecialchars(Site::url('admin/settings/transcription'), ENT_QUOTES, 'UTF-8'); ?>">An
                        organisation can choose a shorter period of its own</a>.
                    </div>
                </div>
                <div class="col-md-2 d-flex align-items-end">
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input" id="tEnabled" name="enabled" value="1" <?php echo $enabled === true ? 'checked' : ''; ?>>
                        <label class="form-check-label" for="tEnabled">Switched on</label>
                    </div>
                </div>
                <div class="col-12"><hr class="my-1"></div>
                <div class="col-md-6">
                    <h6 class="text-muted">OpenAI Whisper</h6>
                    <label class="form-label small" for="tOaKey">Account key <?php echo $hasOaKey === true ? '<span class="badge bg-success">set</span>' : ''; ?></label>
                    <input type="password" class="form-control form-control-sm" id="tOaKey" name="oa_key" placeholder="<?php echo $hasOaKey === true ? 'Leave blank to keep the one already saved' : 'sk-…'; ?>" autocomplete="off">
                    <label class="form-label small mt-2" for="tOaModel">Model</label>
                    <input type="text" class="form-control form-control-sm" id="tOaModel" name="oa_model" value="<?php echo htmlspecialchars($oaModel, ENT_QUOTES, 'UTF-8'); ?>">
                </div>
                <div class="col-md-3">
                    <h6 class="text-muted">AssemblyAI</h6>
                    <label class="form-label small" for="tAaKey">Account key <?php echo $hasAaKey === true ? '<span class="badge bg-success">set</span>' : ''; ?></label>
                    <input type="password" class="form-control form-control-sm" id="tAaKey" name="aa_key" placeholder="<?php echo $hasAaKey === true ? 'Leave blank to keep the one already saved' : ''; ?>" autocomplete="off">
                </div>
                <div class="col-md-3">
                    <h6 class="text-muted">Local</h6>
                    <label class="form-label small" for="tLocalBin">whisper.cpp program (whisper-cli)</label>
                    <input type="text" class="form-control form-control-sm" id="tLocalBin" name="local_bin" value="<?php echo htmlspecialchars($localBin, ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="form-text">The full path to whisper.cpp's whisper-cli program, for example /usr/local/bin/whisper-cli. No other program is accepted.</div>
                    <?php if ($localBinWhy !== ''): ?>
                        <div class="form-text text-danger" data-local-unusable="program"><?php echo htmlspecialchars(Transcription::localSetupWords('program', $localBinWhy), ENT_QUOTES, 'UTF-8'); ?></div>
                    <?php endif; ?>
                    <label class="form-label small mt-2" for="tLocalModel">whisper.cpp model file</label>
                    <input type="text" class="form-control form-control-sm" id="tLocalModel" name="local_model" value="<?php echo htmlspecialchars($localModel, ENT_QUOTES, 'UTF-8'); ?>">
                    <div class="form-text">The full path to a whisper.cpp model file, for example /usr/local/share/whisper/ggml-base.en.bin.</div>
                    <?php if ($localModelWhy !== ''): ?>
                        <div class="form-text text-danger" data-local-unusable="model"><?php echo htmlspecialchars(Transcription::localSetupWords('model', $localModelWhy), ENT_QUOTES, 'UTF-8'); ?></div>
                    <?php endif; ?>
                </div>
                <div class="col-12">
                    <button class="btn btn-primary" type="submit">Save</button>
                </div>
            </form>
        <?php endif; ?>
    </div>
</div>

<div class="card">
    <div class="card-header"><strong>Recent transcripts</strong></div>
    <div class="card-body">
        <?php if (count($recent) === 0): ?>
            <p class="text-muted mb-0">Nothing has been transcribed for your organisation yet.</p>
        <?php else: ?>
            <div class="portal-data-list">
                <?php foreach ($recent as $t):
                    $cls = match ((string) $t['status']) {
                        'completed'  => 'success',
                        'processing' => 'info',
                        'failed'     => 'danger',
                        default      => 'secondary',
                    };
                ?>
                    <div class="row py-1 border-bottom small">
                        <div class="col-md-4"><a href="<?php echo htmlspecialchars(Site::url('recordings/view'), ENT_QUOTES, 'UTF-8'); ?>?id=<?php echo (int) $t['recordingID']; ?>"><?php echo htmlspecialchars((string) $t['title'], ENT_QUOTES, 'UTF-8'); ?></a></div>
                        <div class="col-md-2"><span class="badge bg-<?php echo htmlspecialchars($cls, ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars(Transcription::statusWords((string) $t['status']), ENT_QUOTES, 'UTF-8'); ?></span></div>
                        <div class="col-md-2 text-muted"><?php echo htmlspecialchars(\Portal\Core\PlainLabels::value((string) $t['provider']), ENT_QUOTES, 'UTF-8'); ?></div>
                        <div class="col-md-2 text-muted"><?php echo $t['durationSec'] !== null ? htmlspecialchars((string) round(((int) $t['durationSec']) / 60, 1), ENT_QUOTES, 'UTF-8') . ' min' : '&mdash;'; ?></div>
                        <div class="col-md-2 text-end text-muted"><?php echo htmlspecialchars(\Portal\Core\ProviderSpend::spendWords($t['costCurrency'] === null ? null : (string) $t['costCurrency'], $t['costMillionths'] === null ? null : (int) $t['costMillionths']), ENT_QUOTES, 'UTF-8'); ?></div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
