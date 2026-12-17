<?php
// Path: _apps/noticeboard/index.php
/**
 * Noticeboard — pinboard of event posters.
 *
 * Renders the self-contained Noticeboard app (assets under
 * public_html/assets/noticeboard/) and hands it the portal's auth state +
 * data API through the window.NoticeboardHost bridge. The board itself is
 * client-side; this page only supplies identity and the API URLs.
 *
 * @package   Portal\Apps\Noticeboard
 */

declare(strict_types=1);

use Portal\Core\App;
use Portal\Core\Auth;
use Portal\Core\I18n;
use Portal\Core\NoticeboardWords;
use Portal\Core\NoticeFiles;
use Portal\Core\NoticeboardBoards;
use Portal\Core\NoticeboardColours;
use Portal\Core\NoticeboardVideo;
use Portal\Core\PublicWebsite;
use Portal\Core\Router;
use Portal\Core\Site;

Auth::ensureSession();
Auth::requireLogin();

// 📌 #1257: which board. `?board=` names one; none is the organisation's default board, so
//    the page's old address shows what it always showed. A board that is not this
//    organisation's, is archived, or this person may not open is the same 404. Before
//    migration 496 has run there is one board and the old administrator test applies.
$siteIdNow = Site::id();
$viewerId  = NoticeboardBoards::sessionViewerId();
$board     = NoticeboardBoards::boardFor($mysqli, $siteIdNow, $_GET['board'] ?? null);
if (NoticeboardBoards::ready($mysqli) === true) {
    if ($board === null || NoticeboardBoards::maySee($mysqli, $viewerId, $siteIdNow, $board) === false) {
        http_response_code(404);
        exit('Noticeboard not found');
    }
    $isAdmin = NoticeboardBoards::mayEditNotices($mysqli, $viewerId, $siteIdNow, $board);
} else {
    $isAdmin = App::isSiteAdmin();      // 4-tier site admin check
}
$boardId = $board === null ? 0 : (int) $board['boardID'];
// The board's number is added to the list address and sent with every write, but only
// once migration 496 has run (before it there is no number, and nothing changes).
$boardQuery = $boardId > 0 ? '?board=' . $boardId : '';
$otherBoards = $board === null ? [] : NoticeboardBoards::seeableBy($mysqli, $viewerId, $siteIdNow);
$csrf    = Auth::csrfToken();
$nonce   = App::cspNonce();

// 🏷️ The words this board sorts by. A COMBINED board has none of its own: it offers the union of the
//    boards it draws from (#1257, P7), so a shared notice keeps its own board's word.
$boardCategories = [];
if ($boardId > 0) {
    if ($board !== null && (string) $board['kind'] === 'aggregate') {
        $sourceIds = NoticeboardBoards::sourcesOf($mysqli, $siteIdNow, $boardId);
        foreach ($sourceIds as $sourceId) {
            foreach (NoticeboardBoards::categoryNames($mysqli, $sourceId, $siteIdNow) as $word) {
                $boardCategories[$word] = $word;
            }
        }
        $boardCategories = array_values($boardCategories);
    } else {
        $boardCategories = NoticeboardBoards::categoryNames($mysqli, $boardId, $siteIdNow);
    }
}
// 🎨 #1257 P6: this board's own colours (none chosen = today's look, exactly). Re-checked by the class.
$boardColours = NoticeboardColours::propsFor($board);
// 🪧 #1257 (B5): the board's words in the reader's language (none for English).
$boardWords = NoticeboardWords::forLocale(I18n::locale(), PORTAL_ROOT . DIRECTORY_SEPARATOR . '_lang');
// 📺 #1257 P5: who may put the board on a website or screen.
$mayShare = $board !== null && NoticeboardBoards::mayManage($mysqli, $viewerId, $siteIdNow, $board) === true;
// 🏷️ #1257 (B2, item 5): the line under the board's heading is the board's own name (the demo wording "What's on · pinned
//    this week" was a claim nothing made true). Nothing when the name only repeats the heading, or before boards exist.
$orgNameNow    = (string) (Site::branding('name') ?? 'Community Noticeboard');
$boardSubtitle = ($board !== null && mb_strtolower(trim((string) $board['name'])) !== mb_strtolower(trim($orgNameNow))) ? trim((string) $board['name']) : '';
// 📎 #1257 (B2, item 13): what an upload may be, said BEFORE a file is chosen. The words come from the same two things the
//    upload handler enforces (its own list of types and the `noticeboard.upload.maxBytes` setting, 15 MB when unset).
$uploadMax = (int) App::settings('noticeboard.upload.maxBytes');
if ($uploadMax <= 0) {
    $uploadMax = 15728640;
}
$uploadLimits = [
    'maxBytes' => $uploadMax,
    'types'    => ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'video/mp4', 'video/webm'],
    'label'    => 'PNG, JPEG, GIF or WebP pictures, or MP4 or WebM video, up to ' . (string) round($uploadMax / 1048576, 1) . ' MB',
];
// 📄 #1257 (B2): the members' PDF link is offered only where the PDF can be made (dompdf is uploaded); otherwise the address would answer 404.
$pdfOffered = NoticeFiles::pdfAvailable() === true;
$pageTitle   = 'Noticeboard';
$pageSection = 'noticeboard';
$breadcrumbs = ['Dashboard' => Site::url(''), 'Noticeboard' => ''];

// 🔐 Board needs Canva iframes + externally-hosted poster media on THIS page only.
//    See _core/templates/header.php CSP extension contract.
$cspImgExtra   = 'https:';
$cspMediaExtra = 'https:';
// 🎬 plus the two video players a YouTube or Vimeo notice is opened in (D-271).
$cspFrameExtra = 'https://www.canva.com ' . NoticeboardVideo::frameOrigins();

require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'header.php';
?>

<?php if (PublicWebsite::mayPublish($mysqli, (int) ($_SESSION['user_id'] ?? 0), Site::id()) === true): ?>
<?php // 🌐 #493 P2a: the board's own editor cannot set the website tick (it is a generated bundle), so it lives on its own page. ?>
<p class="small mb-2"><a href="<?php echo htmlspecialchars(Site::url('noticeboard/website'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-globe me-1"></i>Choose which posters are on the public website</a></p>
<?php endif; ?>
<?php if ($board !== null && ($isAdmin === true || NoticeboardBoards::manageableBy($mysqli, $viewerId, $siteIdNow) !== [])): ?>
<?php // 🛠️ #1257 P3: the manage section, for whoever manages this board or any other. ?>
<p class="small mb-2"><a href="<?php echo htmlspecialchars(Site::url('noticeboard/manage'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-sliders me-1"></i>Manage noticeboards</a></p>
<?php endif; ?>
<?php if ($mayShare === true): ?>
<p class="small mb-2"><a class="btn btn-outline-secondary btn-sm" data-share-button href="<?php echo htmlspecialchars(Site::url('noticeboard/manage/share') . '?board=' . $boardId, ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-share-nodes me-1"></i>Put this board on a website or screen</a></p>
<?php endif; ?>
<?php if ($isAdmin === true): ?>
<?php // 📺 #493 P2b: the foyer screen's link and choice, for whoever manages the board. ?>
<p class="small mb-2"><a href="<?php echo htmlspecialchars(Site::url('noticeboard/foyer/setup'), ENT_QUOTES, 'UTF-8'); ?>"><i class="fa-solid fa-tv me-1"></i>Set up the foyer screen</a></p>
<?php endif; ?>
<?php if (count($otherBoards) > 1): ?>
<?php // 📌 #1257: a plain list of the boards this person may open. ?>
<nav class="small mb-2" aria-label="<?php echo htmlspecialchars(I18n::t('noticeboard.page.nav'), ENT_QUOTES, 'UTF-8'); ?>">
<?php foreach ($otherBoards as $one): ?>
  <?php $isHere = (int) $one['boardID'] === $boardId; ?>
  <a class="me-3<?php echo $isHere === true ? ' fw-bold' : ''; ?>" href="<?php echo htmlspecialchars(Site::url('noticeboard') . ((int) $one['isDefault'] === 1 ? '' : '?board=' . (int) $one['boardID']), ENT_QUOTES, 'UTF-8'); ?>"<?php echo $isHere === true ? ' aria-current="page"' : ''; ?>><?php echo htmlspecialchars((string) $one['name'], ENT_QUOTES, 'UTF-8'); ?></a>
<?php endforeach; ?>
</nav>
<?php endif; ?>
<!-- The board mounts full-bleed inside the portal content area. -->
<div id="noticeboard-root" style="position:relative; min-height:70vh;"></div>

<script nonce="<?php echo htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8'); ?>">
  // Bridge the portal into the standalone board (see assets/noticeboard/README).
  window.NoticeboardHost = {
    mode: 'host',                                  // portal decides admin; no demo password
    isAdmin: <?php echo $isAdmin === true ? 'true' : 'false'; ?>,
    // 📌 #1257: the board this page shows (0 = before migration 496). Sent with every write.
    boardId: <?php echo $boardId; ?>,
    // 🏷️ #1257 P3: the words THIS board offers for sorting its notices (hand-edit 24); empty = the usual nine.
    categories: <?php echo json_encode($boardCategories, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>,
    // 🪧 #1257 (B5, item 27): the board's own words in the reader's language, English text => translation. Empty for English;
    //    a word with no translation is left out, so the board shows the English (Portal\Core\NoticeboardWords).
    words: <?php echo json_encode($boardWords, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT); ?>,
    csrf: <?php echo json_encode($csrf); ?>,
    // 🏷️ The board's heading is the organisation's own name, not a demo title.
    props: Object.assign(<?php echo json_encode(['colours' => $boardColours], JSON_HEX_TAG | JSON_HEX_AMP | JSON_FORCE_OBJECT); ?>, {
        boardTitle: <?php echo json_encode((string) (Site::branding('name') ?? 'Community Noticeboard'), JSON_HEX_TAG | JSON_HEX_AMP); ?>,
        // 🏷️ #1257 (B2, item 5): the board's own name, or nothing (an empty string is kept: it does not fall back to the demo line).
        boardSubtitle: <?php echo json_encode($boardSubtitle, JSON_HEX_TAG | JSON_HEX_AMP); ?>,
        // The board's footer. Privacy is the portal's own page; Contact is the
        // support address, and is left out where none has been set.
        privacyUrl: <?php echo json_encode(Site::url('privacy'), JSON_HEX_TAG | JSON_HEX_AMP); ?>,
        contactUrl: <?php
            $supportEmail = trim((string) (App::settings('portal.support.email') ?? ''));
            echo json_encode(filter_var($supportEmail, FILTER_VALIDATE_EMAIL) !== false ? 'mailto:' . $supportEmail : '', JSON_HEX_TAG | JSON_HEX_AMP);
        ?>
    }),

    // 📎 #1257 (B2, item 13): what the upload accepts (the bundle says it beside the picker, checks a chosen, dropped or pasted file against it, and the server still decides).
    uploadLimits: <?php echo json_encode($uploadLimits, JSON_HEX_TAG | JSON_HEX_AMP); ?>,
    // 📄 #1257 (B2): true only where the one-page PDF can be made here (NoticeFiles::pdfAvailable()).
    pdfAvailable: <?php echo $pdfOffered === true ? 'true' : 'false'; ?>,

    // ⏱️ How long one request may take before the person is told it did not
    //    answer. Exposed only so the browser test can shorten it; nothing else
    //    sets it.
    timeoutMs: 20000,

    // 📣 A plain line above the board (textContent, no handler, no markup).
    notice: function (id, kind, text) {
      var root = document.getElementById('noticeboard-root');
      if (!root || !root.parentNode) { return; }
      var note = document.getElementById(id);
      if (text === '') {
        if (note && note.parentNode) { note.parentNode.removeChild(note); }
        return;
      }
      if (!note) {
        note = document.createElement('div');
        note.id = id;
        note.setAttribute('role', kind === 'danger' ? 'alert' : 'status');
        root.parentNode.insertBefore(note, root);
      }
      note.className = 'alert alert-' + kind + ' small';
      note.textContent = text;
    },

    // Load the organisation's notices. It THROWS when it cannot: an empty list
    // is a real answer ("nothing is pinned"), so a failure must never look like
    // one (#1162). The board keeps showing nothing until this succeeds.
    load: async function () {
      var host = window.NoticeboardHost;
      host.notice('noticeboard-load', 'secondary', 'Loading the noticeboard…');
      try {
        const list = await host.fetchList('');
        host.notice('noticeboard-load', 'secondary', '');
        // #1257: remember, per notice, the address the SERVER chose to share it at.
        host.shares = {};
        list.forEach(function (n) {
          if (n && typeof n.id === 'string' && n.share && typeof n.share.url === 'string' && n.share.url !== '') {
            host.shares[n.id] = { url: n.share.url, isPublic: n.share.isPublic === true };
          }
        });
        return list;
      } catch (e) {
        host.notice('noticeboard-load', 'danger', 'The noticeboard could not be loaded just now. Reload the page to try again.');
        throw e;
      }
    },

    // 📋 #1257 (B2, item 11): EVERY notice of this board for the editor's list, the ended ones too (the list address's
    //    `?ended=1`, which the server honours only for this board's managers). Quiet: it never shows the loading line, and it
    //    THROWS when it cannot, so the editor falls back to the filtered wall list instead of showing an empty one.
    loadAll: function () {
      return window.NoticeboardHost.fetchList('ended=1');
    },

    // The one GET of the list address (`extra` is an extra query part such as 'ended=1'); throws on any failure.
    fetchList: async function (extra) {
      var host = window.NoticeboardHost;
      var ctl = new AbortController();
      var timer = setTimeout(function () { ctl.abort(); }, host.timeoutMs);
      try {
        var q = '<?php echo $boardQuery; ?>';
        if (extra !== '') { q += (q === '' ? '?' : '&') + extra; }
        const r = await fetch('<?php echo Router::urlForScript('api/noticeboard/list'); ?>' + q, { credentials: 'same-origin', signal: ctl.signal });
        if (r.ok !== true) { throw new Error('error ' + r.status); }
        const j = await r.json();
        if (!j || !Array.isArray(j.data)) { throw new Error('unexpected answer'); }
        return j.data;
      } finally {
        clearTimeout(timer);
      }
    },

    // 🔗 #1257: where a notice is shared. The address comes from the server's own
    //    list (a public notice has a PUBLIC address, anything else the signed-in
    //    page), never built here from this page's address. Empty answer = the
    //    board falls back to its old code.
    shares: {},
    shareUrl: function (id) {
      var one = window.NoticeboardHost.shares[id];
      return one ? one.url : '';
    },
    shareNote: function (id) {
      var one = window.NoticeboardHost.shares[id];
      if (!one) { return ''; }
      return one.isPublic === true ? 'Scan to open this notice' : 'Only signed-in members can open this link. Anyone else will be asked to sign in.';
    },

    // ⏰ #1257 (PS): where a saved notice's FULL schedule is set (end times, all day, repeats, a run of
    //    days). Only a person who may edit the board is shown the link, so a reader gets none.
    scheduleUrl: function (id) {
      var m = /^p(\d{1,9})$/.exec(String(id));
      if (!m || window.NoticeboardHost.isAdmin !== true) { return ''; }
      return '<?php echo Router::urlForScript('noticeboard/schedule'); ?>?notice=' + m[1];
    },

    // 📄 #1257 (B2): where the signed-in member's one-page PDF of a notice is, or '' when it cannot be made here
    //    (dompdf is not uploaded: the address would answer 404, so it is not offered).
    pdfUrl: function (id) {
      var m = /^p(\d{1,9})$/.exec(String(id));
      if (!m || window.NoticeboardHost.pdfAvailable !== true) { return ''; }
      return '<?php echo Router::urlForScript('noticeboard/pdf'); ?>?notice=' + m[1];
    },

    // 🔑 #1141 / #768: the form token is replaced by the server on every accepted
    //    post, so a copy captured at page load works ONCE. The live token is read
    //    at the moment of posting (Portal.csrf(), which reads every carrier) and
    //    every answer is handed to Portal.rememberCsrf() so the next post carries
    //    the replacement. `this.csrf` is only the first-ever fallback.
    liveToken: function () {
      var live = (window.Portal && typeof window.Portal.csrf === 'function') ? window.Portal.csrf() : '';
      return (typeof live === 'string' && live !== '') ? live : window.NoticeboardHost.csrf;
    },
    keepToken: function (answer) {
      if (window.Portal && typeof window.Portal.rememberCsrf === 'function') {
        window.Portal.rememberCsrf(answer);
      }
      var next = answer && answer.meta && typeof answer.meta.csrfToken === 'string' ? answer.meta.csrfToken : '';
      if (next !== '') { window.NoticeboardHost.csrf = next; }
    },

    // ONE write at a time, uploads included: each waits for the one before, so
    // the token the earlier answer handed back is the one the next post carries.
    // Two posts in flight with the same token could never both be accepted.
    saveQueue: Promise.resolve(),
    enqueue: function (job) {
      var host = window.NoticeboardHost;
      var run = host.saveQueue.then(job, job);
      host.saveQueue = run.then(function () {}, function () {});
      return run;
    },

    // One POST to the save address. RESOLVES, always: { ok:true, data } or
    // { ok:false, message }, where message is what the person is told.
    post: async function (payload, url) {
      var host = window.NoticeboardHost;
      var ctl = new AbortController();
      // #1149: a request that never answers must not leave the form waiting for
      // ever, and must not claim the change was lost: it may have arrived.
      var timer = setTimeout(function () { ctl.abort(); }, host.timeoutMs);
      try {
        const r = await fetch(url || '<?php echo Router::urlForScript('api/noticeboard/save'); ?>', {
          method: 'POST',
          credentials: 'same-origin',
          signal: ctl.signal,
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': host.liveToken() },
          body: JSON.stringify(host.boardId > 0 ? Object.assign({ board: String(host.boardId) }, payload) : payload)
        });
        const j = await r.json().catch(function () { return null; });
        host.keepToken(j);
        if (r.ok === true && j && j.status === 'ok' && j.data) { return { ok: true, data: j.data }; }
        var why = (j && typeof j.message === 'string') ? j.message : '';
        if (why === 'CSRF check failed') {
          return { ok: false, message: 'This page’s security code was used up by another tab or window. Copy anything you typed, then reload the page.' };
        }
        if (why !== '' && (r.status === 422 || r.status === 409 || r.status === 404 || r.status === 403 || r.status === 401)) {
          return { ok: false, message: why };
        }
        return { ok: false, message: 'The change may or may not have been saved (' + (why !== '' ? why : 'error ' + r.status) + '). Reload the page to check before trying again.' };
      } catch (e) {
        if (e && e.name === 'AbortError') {
          return { ok: false, message: 'The server did not answer in time. The change may or may not have been saved: reload the page to check before trying again.' };
        }
        return { ok: false, message: 'The server could not be reached. The change may or may not have been saved: reload the page to check before trying again.' };
      } finally {
        clearTimeout(timer);
      }
    },

    // Add or change ONE notice. Resolves { ok:true, poster, clientId } or
    // { ok:false, message }.
    savePoster: function (p) {
      var host = window.NoticeboardHost;
      return host.enqueue(async function () {
        var res = await host.post({ poster: p });
        if (res.ok !== true) { return res; }
        if (!res.data.poster) { return { ok: false, message: 'The change may or may not have been saved. Reload the page to check before trying again.' }; }
        // 🎬 A saved notice can come with a plain-words note (a Vimeo picture that could not be fetched).
        if (typeof res.data.notice === 'string' && res.data.notice !== '') {
          host.notice('noticeboard-picture-note', 'warning', res.data.notice);
        }
        // 📝 #1257 (B2): what the save tidied for the manager (an http:// link made https://), in plain words, shown as a line above the board.
        var notes = Array.isArray(res.data.notes) ? res.data.notes.filter(function (n) { return typeof n === 'string' && n !== ''; }) : [];
        host.notice('noticeboard-save-notes', 'info', notes.join(' '));
        return { ok: true, poster: res.data.poster, clientId: res.data.clientId };
      });
    },

    // Take ONE notice off the board, naming the version that was on screen.
    removePoster: function (p) {
      var host = window.NoticeboardHost;
      return host.enqueue(async function () {
        var res = await host.post({ remove: p.id, revision: p.revision });
        // ↩️ #1257 (B3, item 18): the answer carries the version the removal left, which "Undo" must name to put the notice back.
        return res.ok === true ? { ok: true, revision: (res.data && typeof res.data.revision === 'number') ? res.data.revision : 0 } : res;
      });
    },

    // ↩️ #1257 (B3, item 18): put a notice removed a moment ago back (the board's "Undo"). `revision` is the version the removal's
    //    answer gave. Resolves { ok:true, poster } or { ok:false, message }. The server asks again whether this person may, and brings
    //    the notice back OFF the public website (and as a draft only if it was one).
    restorePoster: function (p) {
      var host = window.NoticeboardHost;
      return host.enqueue(async function () {
        var res = await host.post({ restore: p.id, revision: p.revision });
        if (res.ok !== true) { return res; }
        if (!res.data.poster) { return { ok: false, message: 'The notice may or may not have been put back. Reload the page to check.' }; }
        return { ok: true, poster: res.data.poster };
      });
    },

    // 🔢 #1257 (B3, D-279): count one look at a notice (kind: open, link or ics). Fire and forget: it waits its turn in the same
    //    queue as the saves (one form token at a time), sends only the board's number, the notice's number and the word, never
    //    shows anything, and a failure is silent. The server records a day's total, nothing about who looked.
    count: function (kind, id) {
      var host = window.NoticeboardHost;
      if (!/^p\d{1,9}$/.test(String(id)) || (kind !== 'open' && kind !== 'link' && kind !== 'ics')) { return; }
      host.enqueue(function () {
        return host.post({ board: String(host.boardId), poster: String(id), kind: kind }, '<?php echo Router::urlForScript('api/noticeboard/count'); ?>');
      }).catch(function () {});
    },

    // 📅 #1257 (B3, item 15): where the signed-in member's calendar file for a notice is (the server's own file, which knows
    //    end times, all-day and repeats). The board asks it only for a notice with a coming date; with no answer it falls back to
    //    making a plain file in the browser.
    icsUrl: function (id) {
      var m = /^p(\d{1,9})$/.exec(String(id));
      if (!m) { return ''; }
      return '<?php echo Router::urlForScript('noticeboard/ics'); ?>?notice=' + m[1];
    },

    // 🚫 The old whole-board save. Kept ONLY so that a regenerated bundle which
    // has lost the per-notice edits fails loudly here instead of quietly keeping
    // notices in this browser's storage. It sends nothing.
    save: function () {
      window.NoticeboardHost.notice('noticeboard-save-failed', 'danger', 'This copy of the board cannot save changes. Reload the page.');
      return Promise.resolve();
    },

    // 📤 Real media upload (#363). Multipart POST so the CSRF token MUST travel
    // via the X-CSRF-TOKEN header. Joins the same queue as the saves: an upload
    // and a save racing one token was how a picture upload used to fail with
    // "CSRF check failed" (#1162). Throws on any refusal, so the board can show it.
    upload: function (file) {
      var host = window.NoticeboardHost;
      return host.enqueue(async function () {
        const fd = new FormData();
        fd.append('file', file);
        if (host.boardId > 0) { fd.append('board', String(host.boardId)); }
        const r = await fetch('<?php echo Router::urlForScript('api/noticeboard/upload'); ?>', {
          method: 'POST',
          credentials: 'same-origin',
          headers: { 'X-CSRF-Token': host.liveToken() },
          body: fd
        });
        const j = await r.json().catch(function () { return null; });
        host.keepToken(j);
        if (!r.ok || !j || j.status !== 'ok') {
          if (j && j.message === 'CSRF check failed') {
            throw new Error('this page’s security code was used up by another tab or window. Copy anything you typed, then reload the page.');
          }
          throw new Error((j && j.message) ? j.message : ('error ' + r.status));
        }
        return j.data.url;
      });
    },

    // QR for the share/deep-link panel — served by Portal\Core\Qr (or CueRCode).
    qrUrl: function (text) {
      // #1257 (B3): a public notice's QR carries ?via=qr, so the door counts a scan apart from a page view.
      var s = window.NoticeboardHost.shares, id;
      for (id in s) { if (s[id].isPublic === true && s[id].url === text) { text += (text.indexOf('?') < 0 ? '?via=qr' : '&via=qr'); break; } }
      return '<?php echo Router::urlForScript('api/noticeboard/qr'); ?>?data=' + encodeURIComponent(text);
    }
  };
</script>

<!-- Mount the board. The EVAL-FREE bundle registers the precompiled component
     and reads window.NoticeboardHost on mount. React 18.3.1 UMD is self-hosted
     under /assets/vendor/react/ and loaded before the bundle (nonce'd, deferred);
     loadReactUmd() in noeval.js short-circuits when window.React / window.ReactDOM
     pre-exist so no unpkg fetch happens. -->
<!-- #361 — self-hosted @font-face for the board's four Google-sourced
     families (hand-maintained CSS, not part of the generated bundle). Must
     load BEFORE noticeboard.css so the faces exist before anything renders
     text with them; supersedes the generated CSS's CSP-blocked Google Fonts
     @import (see the fonts-selfhost.css header). -->
<link rel="stylesheet" href="<?php echo htmlspecialchars(\Portal\Core\Asset::url('/assets/noticeboard/fonts-selfhost.css'), ENT_QUOTES, 'UTF-8'); ?>">
<link rel="stylesheet" href="<?php echo htmlspecialchars(\Portal\Core\Asset::url('/assets/noticeboard/noticeboard.css'), ENT_QUOTES, 'UTF-8'); ?>">
<!-- 🔒 #575: the bundle below can fetch Babel (a compiler) from a public server
     (unpkg.com) with NO fingerprint, but only when window.Babel is missing and a
     template uses an <x-import> of a .jsx or .tsx file. Nothing in the portal
     does, and this page's script rule would refuse the fetch anyway; this stub
     makes it impossible whatever that rule says now or later: with window.Babel
     already defined the bundle never creates the outside script tag.
     COST, said plainly: an <x-import> of .jsx now fails with the message below
     instead of failing silently in the browser (it could not run before either).
     The bundle is GENERATED outside this repository and must not be hand-edited;
     the lasting fix is a BABEL_SRI fingerprint in its source (see
     tools/audit-checks/check_cdn_sri.py, which checks this stub is still here).
     It is inline, carries the nonce, and sits BEFORE the deferred tags so it runs
     first. -->
<script nonce="<?php echo htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8'); ?>">
  window.Babel = {
    transform: function () {
      throw new Error('Templates that need compiling in the browser are not supported on this portal.');
    }
  };
</script>
<script nonce="<?php echo htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8'); ?>" src="<?php echo htmlspecialchars(\Portal\Core\Asset::url('/assets/vendor/react/react-18.3.1.production.min.js'), ENT_QUOTES, 'UTF-8'); ?>" defer></script>
<script nonce="<?php echo htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8'); ?>" src="<?php echo htmlspecialchars(\Portal\Core\Asset::url('/assets/vendor/react/react-dom-18.3.1.production.min.js'), ENT_QUOTES, 'UTF-8'); ?>" defer></script>
<script nonce="<?php echo htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8'); ?>" src="<?php echo htmlspecialchars(\Portal\Core\Asset::url('/assets/noticeboard/noticeboard.noeval.js'), ENT_QUOTES, 'UTF-8'); ?>" defer></script>

<?php
// 💡🔔 #1257 B4: the member's two small extras under the board — suggest a notice, and the opt-in alerts for THIS board.
if ($board !== null && $viewerId > 0 && (string) $board['kind'] === 'board') {
    $nbEsc = static fn (mixed $v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    if (\Portal\Core\NoticeboardSuggestions::mayPropose($mysqli, $viewerId, $siteIdNow, $board) === true) {
        echo '<p class="container mt-3"><a class="btn btn-outline-primary btn-sm" href="' . $nbEsc(Site::url('noticeboard/suggest') . '?board=' . $boardId) . '">' . $nbEsc(I18n::t('noticeboard.page.suggest')) . '</a></p>';
    }
    foreach (\Portal\Core\NoticeboardAlerts::choicesFor($mysqli, $viewerId, $siteIdNow) as $nbChoice) {
        if ($nbChoice['boardID'] === $boardId) {
            echo '<form method="post" class="container mt-3 mb-4" action="' . $nbEsc(Site::url('noticeboard/alerts')) . '"><input type="hidden" name="csrf_token" value="' . $nbEsc(Auth::csrfToken()) . '"><input type="hidden" name="board" value="' . $boardId . '"><h2 class="h6">Alerts for this board</h2>'
                . \Portal\Core\NoticeboardAlerts::formFields($nbChoice, \Portal\Core\NoticeboardAlerts::effectiveMode($mysqli, $siteIdNow), 'nb-')
                . '<button class="btn btn-sm btn-outline-secondary mt-2" type="submit">' . $nbEsc(I18n::t('noticeboard.page.save_alerts')) . '</button></form>';
        }
    }
}
?>
<?php require PORTAL_CORE . DIRECTORY_SEPARATOR . 'templates' . DIRECTORY_SEPARATOR . 'footer.php'; ?>
