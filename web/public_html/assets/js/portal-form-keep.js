/**
 * portal-form-keep.js — saved drafts and "unsaved changes" warnings (#1263 M27, A20; D-273, D-277)
 *
 * TWO JOBS, ONE FILE (a second script would have meant a second place that
 * decides what a form field is):
 *
 * 1. DRAFTS. A form marked  data-portal-draft="<name>"  has its typed boxes
 *    kept in this browser's localStorage, ENCRYPTED (AES-GCM) with the key
 *    header.php prints in <meta name="portal-draft-key"> — a random key made
 *    for the current session and printed ONLY for a signed-in member who is not
 *    on a kiosk. Consequences, by design:
 *      - no key (visitor, kiosk, signed out): no draft is ever written, and
 *        every draft this browser holds is erased (the tag is printed EMPTY then);
 *      - sign-out ends the session, so its key is gone: the form's sign-out
 *        button, and the sign-out page, also erase every draft at once;
 *      - a different session (the next sign-in) has a different key, so an
 *        older draft cannot be read and is erased as soon as any page loads
 *        (each draft carries a short fingerprint of its key, `kid`);
 *      - a draft expires after 7 days, and is erased when the form is sent.
 *    Never kept: hidden, password, file, button fields, the form token, and any
 *    box whose name looks like an anti-robot answer.
 *    Needs a secure page (crypto.subtle). Without one NOTHING is stored — never
 *    plain text.
 *
 * 2. WARNING. A form marked  data-portal-warn-unsaved  asks the browser to
 *    confirm before the page is left if a box differs from how it was drawn and
 *    the form has not been sent. (The noticeboard editor should mark its forms
 *    with this attribute rather than write its own.)
 *
 * 3. SCRIPTED EDITORS. A page whose editor is built by script and has no <form> (the
 *    noticeboard's notice editor) tells the SAME warning when it holds typing that
 *    has not been saved:  window.PortalWarnUnsaved.set('noticeboard', true)  and
 *    set(..., false) once the typing is saved or thrown away. Several editors may
 *    be named; the browser is asked to confirm while ANY of them says true. There
 *    is no second warning script (#1257, B2).
 *
 * WHAT IT CANNOT DO: the key is in the page, so a script running in the page
 * could read it with the draft; the encryption protects a draft left on a disk
 * or a shared computer, not a hostile page. A form refused by the server after
 * sending has already lost its browser draft (the prayer form and the two
 * event forms keep their own words on the server for that case).
 *
 * @package   Portal\Assets
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2025-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 */
(function () {
    'use strict';

    var PREFIX = 'portal-draft:';
    var MAX_AGE_MS = 7 * 24 * 60 * 60 * 1000;
    var SAVE_DELAY_MS = 600;

    // ------------------------------------------------------------------
    // localStorage that never throws (private windows, storage turned off)
    // ------------------------------------------------------------------
    function storageKeys() {
        var out = [];
        try {
            for (var i = 0; i < window.localStorage.length; i++) {
                var k = window.localStorage.key(i);
                if (k !== null && k.indexOf(PREFIX) === 0) { out.push(k); }
            }
        } catch (e) { /* storage unavailable */ }
        return out;
    }
    function removeKey(k) { try { window.localStorage.removeItem(k); } catch (e) { /* ignore */ } }
    function eraseAllDrafts() { storageKeys().forEach(removeKey); }

    // ------------------------------------------------------------------
    // Which boxes belong to a draft
    // ------------------------------------------------------------------
    var NEVER = /pass|csrf|token|captcha|turnstile|secret|g-recaptcha|h-captcha|cf-turnstile/i;
    function keptElements(form) {
        var out = [];
        var els = form.elements;
        for (var i = 0; i < els.length; i++) {
            var el = els[i];
            var type = (el.type || '').toLowerCase();
            if (!el.name || el.disabled) { continue; }
            if (['hidden', 'password', 'file', 'submit', 'button', 'reset', 'image'].indexOf(type) !== -1) { continue; }
            if (NEVER.test(el.name) || el.hasAttribute('data-portal-draft-skip')) { continue; }
            out.push(el);
        }
        return out;
    }
    // One entry per box in page order: name, value, ticked.
    function snapshot(form) {
        return keptElements(form).map(function (el) {
            var t = (el.type || '').toLowerCase();
            var tick = (t === 'checkbox' || t === 'radio') ? !!el.checked : null;
            return { n: el.name, v: (t === 'checkbox' || t === 'radio') ? el.value : String(el.value), c: tick };
        });
    }
    function same(a, b) { return JSON.stringify(a) === JSON.stringify(b); }
    function apply(form, snap) {
        var els = keptElements(form);
        if (els.length !== snap.length) { return false; }
        for (var i = 0; i < els.length; i++) {
            if (els[i].name !== snap[i].n) { return false; }
        }
        for (var j = 0; j < els.length; j++) {
            var el = els[j];
            var t = (el.type || '').toLowerCase();
            if (t === 'checkbox' || t === 'radio') { el.checked = snap[j].c === true; }
            else { el.value = snap[j].v; }
        }
        return true;
    }

    // ------------------------------------------------------------------
    // Warn before leaving (A20)
    // ------------------------------------------------------------------
    function watchUnsaved(form) {
        var initial = JSON.stringify(snapshot(form));
        var sending = false;
        form.addEventListener('submit', function () { sending = true; });
        window.addEventListener('beforeunload', function (ev) {
            if (sending === true) { return; }
            // Compare with how the form was drawn, so typing and then undoing it warns nobody.
            if (JSON.stringify(snapshot(form)) === initial) { return; }
            ev.preventDefault();
            ev.returnValue = '';
        });
    }

    // ------------------------------------------------------------------
    // Scripted editors (the noticeboard's drawer): one flag per name (#1257, B2)
    // ------------------------------------------------------------------
    var scripted = {};
    function anyScriptedUnsaved() {
        for (var k in scripted) {
            if (Object.prototype.hasOwnProperty.call(scripted, k) && scripted[k] === true) { return true; }
        }
        return false;
    }
    // Registered once, here, so an editor that reports before the page has finished loading is still covered.
    window.addEventListener('beforeunload', function (ev) {
        if (anyScriptedUnsaved() === false) { return; }
        ev.preventDefault();
        ev.returnValue = '';
    });
    window.PortalWarnUnsaved = {
        // name: a short word for the editor; on: true while it holds typing that has not been saved.
        set: function (name, on) { scripted[String(name)] = (on === true); },
        // True while any scripted editor says it has unsaved typing (the browser test reads this).
        any: anyScriptedUnsaved
    };

    // ------------------------------------------------------------------
    // Drafts (M27)
    // ------------------------------------------------------------------
    function b64ToBytes(s) {
        var bin = window.atob(s);
        var out = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) { out[i] = bin.charCodeAt(i); }
        return out;
    }
    function bytesToB64(buf) {
        var u = new Uint8Array(buf), s = '';
        for (var i = 0; i < u.length; i++) { s += String.fromCharCode(u[i]); }
        return window.btoa(s);
    }

    function startDrafts(keyText) {
        var subtle = window.crypto && window.crypto.subtle;
        if (!subtle || typeof window.TextEncoder === 'undefined') { return; } // never store plain text
        var rawKey;
        try { rawKey = b64ToBytes(keyText); } catch (e) { return; }
        if (rawKey.length !== 32) { return; }

        subtle.digest('SHA-256', rawKey).then(function (h) {
            var kid = bytesToB64(h).slice(0, 8);

            // A draft locked with another session's key can never be read again: erase it now.
            storageKeys().forEach(function (k) {
                try {
                    var d = JSON.parse(window.localStorage.getItem(k) || 'null');
                    if (!d || d.kid !== kid || (Date.now() - d.t) > MAX_AGE_MS) { removeKey(k); }
                } catch (e) { removeKey(k); }
            });

            return subtle.importKey('raw', rawKey, { name: 'AES-GCM' }, false, ['encrypt', 'decrypt']).then(function (key) {
                var forms = document.querySelectorAll('form[data-portal-draft]');
                for (var i = 0; i < forms.length; i++) { draftForm(forms[i], key, kid); }
            });
        }).catch(function () { /* no crypto: no drafts */ });
    }

    function draftForm(form, key, kid) {
        var name = form.getAttribute('data-portal-draft') || '';
        if (name === '') { return; }
        var storeKey = PREFIX + name;
        var subtle = window.crypto.subtle;
        var pristine = snapshot(form);
        var timer = null;

        function save() {
            var snap = snapshot(form);
            if (same(snap, pristine)) { removeKey(storeKey); return; }
            var iv = window.crypto.getRandomValues(new Uint8Array(12));
            subtle.encrypt({ name: 'AES-GCM', iv: iv }, key, new window.TextEncoder().encode(JSON.stringify({ f: name, s: snap })))
                .then(function (ct) {
                    try {
                        window.localStorage.setItem(storeKey, JSON.stringify({ v: 1, kid: kid, f: name, t: Date.now(), iv: bytesToB64(iv), ct: bytesToB64(ct) }));
                    } catch (e) { /* full or off: no draft */ }
                }).catch(function () { /* ignore */ });
        }
        function queue() { if (timer !== null) { window.clearTimeout(timer); } timer = window.setTimeout(save, SAVE_DELAY_MS); }

        // Restore, if there is a readable one that differs from what was drawn.
        var stored = null;
        try { stored = JSON.parse(window.localStorage.getItem(storeKey) || 'null'); } catch (e) { stored = null; }
        // The draft's name carries the organisation's number; a draft whose stored name is not THIS form's exact name is never restored (a member of two organisations keeps one session).
        if (stored && stored.f !== name) { stored = null; }
        if (stored && stored.kid === kid && (Date.now() - stored.t) <= MAX_AGE_MS) {
            subtle.decrypt({ name: 'AES-GCM', iv: b64ToBytes(stored.iv) }, key, b64ToBytes(stored.ct)).then(function (plain) {
                var inner = JSON.parse(new window.TextDecoder().decode(plain));
                if (!inner || inner.f !== name || !Array.isArray(inner.s)) { return; }
                var snap = inner.s;
                if (same(snap, pristine) === false && apply(form, snap) === true) { notice(form, storeKey, pristine); }
            }).catch(function () { removeKey(storeKey); });
        } else if (stored) {
            removeKey(storeKey);
        }

        form.addEventListener('input', queue);
        form.addEventListener('change', queue);
        // Sent: the draft is finished with.
        form.addEventListener('submit', function () {
            if (timer !== null) { window.clearTimeout(timer); timer = null; }
            removeKey(storeKey);
        });
    }

    function notice(form, storeKey, pristine) {
        var box = document.createElement('div');
        box.className = 'alert alert-info small d-flex align-items-center gap-2';
        box.setAttribute('role', 'status');
        box.setAttribute('data-portal-draft-notice', '');
        var text = document.createElement('span');
        text.textContent = 'Restored your unsaved text from this browser.';
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-link btn-sm p-0';
        btn.textContent = 'Discard';
        btn.addEventListener('click', function () {
            apply(form, pristine);
            removeKey(storeKey);
            box.parentNode.removeChild(box);
        });
        box.appendChild(text);
        box.appendChild(btn);
        form.parentNode.insertBefore(box, form);
    }

    // ------------------------------------------------------------------
    // Start-up
    // ------------------------------------------------------------------
    function start() {
        // Sign out: the form's own button, or any form posting to the sign-out address.
        document.addEventListener('submit', function (ev) {
            var f = ev.target;
            var who = ev.submitter;
            var out = (who && who.hasAttribute && who.hasAttribute('data-sign-out')) ||
                (f && f.getAttribute && /\/logout\/?$/.test(f.getAttribute('action') || ''));
            if (out) { eraseAllDrafts(); }
        }, true);

        var meta = document.querySelector('meta[name="portal-draft-key"]');
        if (meta !== null) {
            var key = meta.getAttribute('content') || '';
            if (key === '') { eraseAllDrafts(); }     // visitor, kiosk or signed out
            else { startDrafts(key); }
        }

        var warn = document.querySelectorAll('form[data-portal-warn-unsaved]');
        for (var i = 0; i < warn.length; i++) { watchUnsaved(warn[i]); }
    }

    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); }
    else { start(); }
})();
