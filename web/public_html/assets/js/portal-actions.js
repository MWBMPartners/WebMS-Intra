/* =============================================================================
 * WebMS Intra — small actions an element asks for with a data- attribute
 * =============================================================================
 * Path: web/public_html/assets/js/portal-actions.js
 *
 * Four things pages need, each asked for by an attribute on the element:
 *
 *   data-portal-submit-on-change
 *       On a <select>, a tick box or a date box. When its value changes, the
 *       form it belongs to is sent. For a filter with no button of its own.
 *           <select name="status" data-portal-submit-on-change> ... </select>
 *
 *   data-portal-select-on-click
 *       On a read-only text box that holds something to copy, such as a public
 *       link. A click selects all of its text.
 *           <input type="text" readonly value="..." data-portal-select-on-click>
 *
 *   data-portal-copy="the-id-of-another-element"
 *       On a <button type="button" hidden> reading "Copy". A click puts the
 *       TEXT of the named element on the clipboard and the button says
 *       "Copied" for a moment. The button is written hidden and shown here
 *       only where the browser offers a clipboard (it does not without
 *       JavaScript, or on a page served without HTTPS); the text to copy is
 *       ordinary text and can always be selected by hand.
 *           <button type="button" data-portal-copy="embed-code" hidden>Copy</button>
 *           <pre id="embed-code"><code>...</code></pre>
 *
 *   data-portal-show-when="status=cancelled,postponed"
 *       On the wrapper (the column or card) of a field that only applies for
 *       a particular choice. It is shown only while the control of that NAME,
 *       in the same form, has one of the listed values. Several conditions
 *       are joined with ";" and must all hold:
 *           data-portal-show-when="repeatFrequency=monthly; repeatMonthlyMode=weekday"
 *       A tick box counts as its value when ticked and as empty when not.
 *       Add data-portal-show-when-filled where hiding text somebody typed
 *       would leave them unable to see what is being sent: the wrapper then
 *       stays on the page while any box in it holds text.
 *
 *       The page is written with the wrapper VISIBLE and this script hides
 *       it, so with no JavaScript every field is there. Hiding changes
 *       nothing that is sent: the fields are not disabled or emptied, so
 *       typed text survives switching back and forth, and the server decides
 *       what to keep exactly as before. `required` is lifted while hidden and
 *       put back when shown; a hidden box the browser refuses for another
 *       reason (a number below its `min`, say) shows its wrapper again.
 *       Do not put it on an element with a Bootstrap d-* display class: those
 *       are !important and beat the `hidden` attribute.
 *
 * WHY THIS FILE EXISTS (#625). These used to be written on the element itself:
 * onchange="this.form.submit()" and onclick="this.select()". Since 3 June 2026
 * (#144) the page header tells browsers to run only scripts that carry the
 * page's one-time mark (a nonce), and a browser that knows about such marks
 * then REFUSES every handler written on an element. Nothing reported it: the
 * page looked the same, and sixteen controls that send their form and three
 * "click to select" boxes simply did nothing (on the venues pages no filter
 * could be used at all, and a small group's leader could not change a member's
 * role). A script FILE from the portal's own address is allowed, so the
 * listening is done here.
 *
 * DO NOT turn one of these back into an on...="" attribute. It will look right
 * and do nothing. tools/audit-checks/check_inline_scripts_have_nonce.py fails
 * on one, and tools/page-scripts-selftest.php fails on a real page that sends
 * one.
 *
 * WHAT IT DOES NOT DO
 *   - It sends the form with form.submit(), exactly as the old handlers did.
 *     That skips the browser's own "is every required box filled in?" check and
 *     never tells anything listening for the form being sent. So a form with
 *     data-confirm would NOT ask first, and a form marked for the offline queue
 *     would not be queued. None of the forms that use this attribute has
 *     either. A form that needs them wants a button, not this attribute.
 *   - Nothing here is page-specific. A page's own behaviour stays in that
 *     page's own script (which must carry the nonce).
 *   - It reads no address and sends no request of its own.
 *
 * Loaded once, from web/_core/templates/footer.php, with `defer`. The
 * listeners sit on the document, so they also serve an element that a script
 * adds to the page later (a Copy button added later must not be hidden: only
 * the ones present when this file runs are shown by it).
 *
 * @package    Portal\Assets
 * @author     MWBM Partners Ltd (t/a MWservices)
 * @copyright  2026-present MWBM Partners Ltd (t/a MWservices). All Rights Reserved.
 * @version    1.5.0
 * @see        https://github.com/MWBMPartners/WebMS-Intra/issues/625
 * ============================================================================= */
(function () {
    'use strict';

    if (typeof document === 'undefined') {
        return;
    }

    // The element an event happened on, or null when it is not an element at
    // all (a click can land on the document itself).
    function elementOf(event) {
        var target = event.target;
        if (target === null || typeof target.hasAttribute !== 'function') {
            return null;
        }
        return target;
    }

    // 📨 Send the form when the choice changes.
    document.addEventListener('change', function (event) {
        var el = elementOf(event);
        if (el === null || el.hasAttribute('data-portal-submit-on-change') === false) {
            return;
        }
        // `el.form` is the form the control belongs to, wherever it sits
        // inside it. An element outside any form has none: do nothing.
        if (el.form) {
            el.form.submit();
        }
    });

    // 🖱️ Select all the text of a box when it is clicked.
    document.addEventListener('click', function (event) {
        var el = elementOf(event);
        if (el === null || el.hasAttribute('data-portal-select-on-click') === false) {
            return;
        }
        if (typeof el.select === 'function') {
            el.select();
        }
    });

    // 🙈 Show a field only while the choice it belongs to is made.
    function valueOfControl(form, name) {
        var found = form.elements.namedItem(name);
        if (found === null) {
            return null;
        }
        if (found.type === 'checkbox' || found.type === 'radio') {
            return found.checked ? found.value : '';
        }
        // A select, a box, or a set of radio buttons (a RadioNodeList, whose
        // value is the ticked one's, or empty).
        return found.value;
    }

    function holdsText(block) {
        var boxes = block.querySelectorAll('textarea, input:not([type]), input[type="text"], input[type="url"]');
        return Array.prototype.some.call(boxes, function (box) {
            return box.value.trim() !== '';
        });
    }

    function shouldShow(block, form) {
        var wanted = block.getAttribute('data-portal-show-when').split(';').every(function (condition) {
            var parts = condition.split('=');
            var value = valueOfControl(form, parts[0].trim());
            // A control that is not there cannot say "hide": show.
            return value === null || (parts[1] || '').split(',').indexOf(value) !== -1;
        });
        return wanted || (block.hasAttribute('data-portal-show-when-filled') && holdsText(block));
    }

    function setShown(block, show) {
        block.hidden = !show;
        if (show) {
            Array.prototype.forEach.call(block.querySelectorAll('[data-portal-was-required]'), function (field) {
                // Not while another wrapper around it is still hidden.
                if (field.closest('[data-portal-show-when][hidden]') === null) {
                    field.required = true;
                    field.removeAttribute('data-portal-was-required');
                }
            });
        } else {
            Array.prototype.forEach.call(block.querySelectorAll('[required]'), function (field) {
                field.required = false;
                field.setAttribute('data-portal-was-required', '');
            });
        }
    }

    function showWhatApplies(root) {
        Array.prototype.forEach.call(root.querySelectorAll('[data-portal-show-when]'), function (block) {
            var form = block.closest('form');
            if (form !== null) {
                setShown(block, shouldShow(block, form));
            }
        });
    }

    showWhatApplies(document);
    document.addEventListener('change', function (event) {
        var el = elementOf(event);
        if (el !== null && el.form) {
            showWhatApplies(el.form);
        }
    });
    // A browser coming Back to a page puts the old choices into the form.
    if (typeof window !== 'undefined') {
        window.addEventListener('pageshow', function () {
            showWhatApplies(document);
        });
    }
    // The values change only after the reset event has finished.
    document.addEventListener('reset', function () {
        setTimeout(function () { showWhatApplies(document); }, 0);
    });
    // A box the browser refuses must be on the page for it to say why.
    // `invalid` does not bubble, hence the capture.
    document.addEventListener('invalid', function (event) {
        var el = elementOf(event);
        var block = el === null ? null : el.closest('[data-portal-show-when][hidden]');
        while (block !== null) {
            setShown(block, true);
            block = block.closest('[data-portal-show-when][hidden]');
        }
    }, true);

    // 📋 Copy the text of another element, where the browser can.
    var clipboard = typeof navigator !== 'undefined' ? navigator.clipboard : null;
    if (clipboard && typeof clipboard.writeText === 'function') {
        Array.prototype.forEach.call(document.querySelectorAll('button[data-portal-copy]'), function (button) {
            button.hidden = false;
        });
        document.addEventListener('click', function (event) {
            var target = elementOf(event);
            var button = target === null ? null : target.closest('button[data-portal-copy]');
            if (button === null) {
                return;
            }
            var source = document.getElementById(button.getAttribute('data-portal-copy'));
            if (source === null) {
                return;
            }
            var say = function (words) {
                button.textContent = words;
                clearTimeout(button.portalCopyTimer);
                button.portalCopyTimer = setTimeout(function () { button.textContent = 'Copy'; }, 4000);
            };
            clipboard.writeText(source.textContent).then(function () {
                say('Copied');
            }, function () {
                // Refused by the browser. Select the text, so one keystroke
                // finishes the job, and say so rather than claiming a copy.
                var selection = window.getSelection();
                if (selection) {
                    selection.selectAllChildren(source);
                }
                say('Selected: now copy it');
            });
        });
    }
}());
