# Fixes MF1 (#1263)
- Anonymous prayer form: ?err= now a fixed code (csrf, captcha, required, email, wait + m=1..15); page words it; list/unknown prints nothing. No FormKeep/drafts added (D-277). Tests M12b in tools/member-ux-selftest.php; tools/sign-in-limits-selftest.php updated to read the wording from the page.
- cy.php: 21 keys from 3509649 added. NOT checked by a Welsh speaker.
- Dashboard no-apps mailto validated with FILTER_VALIDATE_EMAIL.
- footer.php comment corrected (version still appears in health/API answers).
- RELEASE-NOTES line: Prayer request form for visitors now shows only fixed wording for its error messages; Welsh added for the new welcome, help-search and error-page words.
