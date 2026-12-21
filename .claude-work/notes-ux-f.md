# Notes for #1263 (UX review, group F: sign-in, account, dashboard, footer)

## RELEASE-NOTES.md (under "## Unreleased")
- The "forgot password" page now says why it came back blank: the robot check failed, or the form had expired. The wording never says whether an address has an account.
- The forgot-password and reset-password pages now show your organisation's logo, are translated (English and Welsh), and follow the system's dark mode like the sign-in page.
- The sign-in page now has the language menu, and changing language keeps the rest of the address (for example where you were heading after signing in). Passkey progress messages are translated and announced by screen readers.
- A "show password" button on the sign-in, reset-password, change-password and add-password boxes.
- Account page: a proper page heading and section headings. Dashboard: a hidden "Your apps" heading for screen readers, and the setup checklist says "Done:" or "To do:" for each step in words, not only by icon.
- Notification preferences: each switch now says whether you are told "By e-mail" or "On this device".
- Footer on every page: Help, Privacy and (when the organisation has set a support address) Contact. The version number is now shown to administrators only.
- "Skip to main content", the Display menu words, "Switch organisation" and the dashboard greeting are now translated.

## FEATURES.md
- Sign-in pages (sign-in, forgot password, reset password): translated, logo, dark mode, show-password button, language menu (sign-in).
- Footer links: Help, Privacy, Contact (support address); version for administrators only.
- Notification preferences label each choice's channel.

## DEV_NOTES.md (short)
- Three new shared templates under web/_core/templates: `auth-theme-script.php` (the one theme script for the three standalone sign-in pages), `password-reveal-button.php` + `password-reveal-script.php` (set `$revealTarget` then require the button; require the script once per page, it carries the nonce). The three sign-in pages came OFF `check_inline_scripts_have_nonce.exempt.txt` because their scripts now carry a nonce (MOST_EXEMPTIONS 19 to 16).
- `I18n::languageSwitcher()` builds each link from the CURRENT query string with only `lang` replaced (`switchQueryFor()`); each language name carries `lang="xx"`.
- The login page must not print JSON: `check_json_spenders_return_token.py` treats `json_encode` in a page that verifies the form token as "answers JSON", so the passkey words are data- attributes on the status line.
- Display menu words: `portal.js` reads `data-label-name/-on/-off/-auto` from the label span (English fallback kept).
- Notification switches: `$switchRow()`'s fourth argument is the channel ('email' or 'device'); each was checked against its sender (eventReminders, taskReminders, rotaReminders, rotaSwaps, givingStatements, approvalRequests send e-mail; pushLivestream, pushServiceReminders, pushApprovals are browser push).
- Not done / left: reset-password/save.php still returns to the reset form without a message for a mismatched or too-weak password (it redirects with the token only); a similar `?err=` code could be added there. The "Password strength" meter text is set in portal.js and is still English.
