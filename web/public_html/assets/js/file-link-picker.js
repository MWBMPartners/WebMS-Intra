/**
 * -----------------------------------------------------------------------------
 * Google's file picker for "Link a file" in Documents 📎
 * -----------------------------------------------------------------------------
 * Runs only on documents/link/google. Loads Google's own picker script, opens
 * Google's window, and when the person picks a file posts ONE thing back to the
 * portal: that file's number. The portal then asks Google about the file itself,
 * so nothing this script (or anybody editing the page in their browser) says
 * about a file's name, address or sharing is ever believed.
 *
 * Why it must run in the browser: the narrow `drive.file` permission lets the
 * portal see only files the person picks in this window, so there is no way for
 * the portal's server to list a Drive for them.
 *
 * What it cannot do: it has not been run against Google from where it was
 * written (no browser, no Google account). It follows Google's documented
 * picker calls; see the help page for what to check the first time.
 *
 * Needs, in data attributes on #fileLinkPicker: data-token (the person's
 * short-lived key), data-api-key, data-app-id, data-select-url, data-csrf.
 *
 * @package   Portal\Assets
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.0.0
 * @link      https://developers.google.com/drive/picker/guides/overview
 */
(function () {
    'use strict';

    var root = document.getElementById('fileLinkPicker');
    if (root === null) {
        return;
    }
    var button = document.getElementById('fileLinkPickerOpen');
    var status = document.getElementById('fileLinkPickerStatus');
    var token  = root.getAttribute('data-token') || '';
    var apiKey = root.getAttribute('data-api-key') || '';
    var appId  = root.getAttribute('data-app-id') || '';

    function say(text) {
        if (status !== null) {
            status.textContent = text;
        }
    }

    // 📮 Send the chosen file's NUMBER to the portal, and follow where it says to go next.
    function send(fileId) {
        say('Checking the file…');
        var body = new URLSearchParams();
        body.set('csrf_token', (window.Portal && typeof window.Portal.csrf === 'function' && window.Portal.csrf()) || root.getAttribute('data-csrf') || '');
        body.set('provider', 'google');
        body.set('itemID', fileId);
        body.set('wantJson', '1');
        fetch(root.getAttribute('data-select-url') || '', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
            body: body.toString()
        }).then(function (response) {
            return response.json();
        }).then(function (answer) {
            if (answer && typeof answer.csrfToken === 'string') {
                // The one just used is spent. Portal.writeCsrf() renews every place the page keeps it (#768).
                if (window.Portal && typeof window.Portal.writeCsrf === 'function') {
                    window.Portal.writeCsrf(answer.csrfToken);
                }
            }
            if (answer && answer.ok === true && typeof answer.next === 'string') {
                window.location.href = answer.next;
                return;
            }
            say((answer && answer.message) ? answer.message : 'That file could not be used.');
        }).catch(function () {
            say('The portal could not be reached. Please try again.');
        });
    }

    function open() {
        var picker = new window.google.picker.PickerBuilder()
            .addView(new window.google.picker.DocsView().setIncludeFolders(false).setSelectFolderEnabled(false))
            .setOAuthToken(token)
            .setDeveloperKey(apiKey)
            .setAppId(appId)
            .setCallback(function (data) {
                if (data[window.google.picker.Response.ACTION] === window.google.picker.Action.PICKED) {
                    var docs = data[window.google.picker.Response.DOCUMENTS] || [];
                    if (docs.length > 0 && typeof docs[0][window.google.picker.Document.ID] === 'string') {
                        send(docs[0][window.google.picker.Document.ID]);
                    }
                }
            })
            .build();
        picker.setVisible(true);
    }

    function ready() {
        if (button !== null) {
            button.disabled = false;
            button.addEventListener('click', open);
        }
        say('');
    }

    var script = document.createElement('script');
    script.src = 'https://apis.google.com/js/api.js';
    script.async = true;
    script.onload = function () {
        window.gapi.load('picker', { callback: ready });
    };
    script.onerror = function () {
        say('Google\'s picker could not be loaded. Check that this browser can reach Google.');
    };
    document.head.appendChild(script);
}());
