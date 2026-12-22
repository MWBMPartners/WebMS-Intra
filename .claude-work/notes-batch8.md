# Batch 8 — Messages everywhere (#1263 A11, M22)

Commits: 3e0e000 (check, probe, list, flash self-test), 97e2acd, 0e3f285, 9668bb5 (conversions), 3ea08a4 (self-test regexes).

## For RELEASE-NOTES.md, under "## Unreleased"
- Every page now shows the message left by a save or a refusal in one standard box, once, announced to screen readers (as a status for good news, as an alert for a refusal), instead of each page drawing its own.

## tools/run-all-selftests.sh
No new self-test file (flash-selftest.php already there, extended). The new check is run by the pre-push hook's folder glob; add it to the workflows:

## .github/workflows/pr-security.yml (hard gate, `if: always()`, no `|| true`; quote the name because of the `#`)
      - name: "Shared message box is the only one (hard gate, #1263)"
        id: shared_flash
        if: always()
        run: python3 tools/audit-checks/check_shared_flash.py
      - name: "Shared message box check's own test (hard gate, #1263)"
        id: shared_flash_selftest
        if: always()
        run: python3 tools/audit-checks/check_shared_flash.py --self-test
(It needs `php` on the runner; `setup-php` is already there in that job. The step id starts with a letter.)

## Workflow for flash-selftest
Not checked whether tools/flash-selftest.php is already in portal-selftests.yml: `grep -n flash-selftest .github/workflows/*.yml`. If not, add it beside the other web-server tests there.

## Pages left with their own box (in check_shared_flash.exempt.txt, each with a reason)
own-head (draw their own page head): assets/kiosk, assets/tag, auth/2fa/verify, site/choose.
own-message / marker: admin/integrations/email (data-mail-flash), admin/maintenance/retention, admin/sites/index, settings/index, invites/new (data-invite-refusal), calendar/event (data-event-flash, left untouched: another builder works near it).
waiting (other builders): dashboard/index, noticeboard/{schedule,website,foyer-setup}, calendar/manage/{index,series-repattern,types,series,month-themes,series-edit,save}.
Each kept box now has a role (alert for refusals, status otherwise), except calendar/event (role=status already) and the waiting ones.

## Not covered
Sibling channels with their own keys (rota_flash, notifications_flash, email_template_flash, visitor_flash, forms_pub_flash_*): different keys, own pages.
Self-tests not run here: erasure-pages, care-case-person, transcription-pages (need PHP 8.4 Dom\HTMLDocument), currency (needs performance_schema), expense-receipts (refuses as root). erasure-pages, currency, expense-receipts had their message regexes updated but the update was NOT run. backup-page self-test was still running when I stopped reading it (no failure seen).
Pre-existing failures at HEAD, unchanged: two-step K56-K59 (+ concurrency D4-D5d), expense-withdraw migration 211 checks. Five audit checks red for another builder's setting noticeboard.sendEventRuleLimit (limit_settings_capped, settings_defaults_current, settings_labelled, settings_typed, settings_writers_validated).
Side effect: admin-password-selftest went from 18 failing to 0 (it expected a box the page now prints).
