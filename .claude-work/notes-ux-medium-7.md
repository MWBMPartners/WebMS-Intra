# Notes — batch 7 (A19: shipped value, "Changed", "Go back") — for CHANGELOG / DEV_NOTES / FEATURES / RELEASE-NOTES

## pr-security.yml line to add (not edited by the builder)
Add after the `check_settings_typed.py` step (about line 1201 of `.github/workflows/pr-security.yml`), same shape:

      - name: 'Settings shipped values are current (hard gate, A19, #1263)'
        id: settings_defaults_current
        if: always()
        run: python3 tools/audit-checks/check_settings_defaults_current.py

(Step id starts with a letter; no `#` outside quotes in the name.)

## RELEASE-NOTES (under Unreleased)
- Settings, Advanced: a setting that no longer holds the value it shipped with now shows a "Changed" mark and the value it shipped with, and a global administrator can put it back with one press ("Go back"). An organisation's own changed value can be removed the same way. Secrets are never shown or compared.

## What was built
- `tools/settings-defaults-generate.py` writes `web/_core/data/settings-defaults.php` (generated, 568 values) from the seeds in full_schema.sql (first insert wins; a later DELETE removes; an UPDATE of tblSettings stops the tool; INSERT..SELECT and non-literal values left out; per-organisation seeds left out). Left out on purpose: seeds marked sensitive; names whose LAST part looks like a secret (token, secret, key, password-as-last-word, pem, dsn…; `auth.password.minLength` stays); values containing `://` and `push.endpointHostAllowlist` (check_outside_hosts_named.py counts hosts file by file and would need a line per host).
- `tools/audit-checks/check_settings_defaults_current.py` (hard gate): fails when a seeded key is missing from the file, a key is in it that is not seeded, a value differs, a secret-looking name is in it, or the file's text differs from what the generator writes. Imports the generator (no second copy of the reading rules).
- `web/_apps/settings/index.php`: loads the file; "Changed" badge + "Shipped value: …" (cut at 120 chars, display only) on a changed non-secret row; "Go back" button for a global administrator only, shown only when the row is changed, has a shipped value, is not delete-locked (the SAME `$deleteLocked` answer as the Delete button), and (installation rows) the shipped value passes `SettingSchema::check`.
- "Go back" is a second action on the DELETE path: `action=reset` is rewritten to `delete` before the delete block so EVERY existing refusal (all 22 lock methods, row rules, giving rule) applies with no second chain; section S's text markers still cut the same path. Inside, after the refusals: secret row (mark on the stored row) or key not in the file → refused; organisation's own row → falls through to the existing DELETE (success words "Removed this organisation's own value…"); installation row → value equal → "already holds"; `SettingSchema::refusalForRow()` on the shipped value (type, range, pickers, cross-check) → refused; UPDATE with `isSensitive = 0 AND siteID IS NULL AND settingValue = <value read>` and the row-name rule, zero rows → "changed by somebody else". Activity record `SettingsGoBack` (numbers only; no value) or `SettingsGoBackRefused`.
- Tests: `tools/settings-locks-selftest.php` section G (16 checks) + 8 plants PG1–PG5b; expected count updated (354).

## Limits, plainly
- Go back is global administrators only, for organisation rows as well (the delete path is theirs). An organisation's own administrator sees the mark but no button.
- The activity log wording for a lock refusal on a Go back says "cannot be deleted here" (the delete path's own sentence); the flash shown to the person is the family's own message.
- No SettingLimit hook exists in the general editor; a limit key with its own page is locked (refused before this code). Any other limit-like key is held only by its `SettingSchema` range — the same as a Save.
- Going back an organisation row makes it follow the INSTALLATION's current value, which may itself differ from the shipped value.
- A seed changed after install (a migration run on an old database) is not known: "shipped" means what a FRESH install seeds.
- Defence in depth for secrets: the PHP mark check and the UPDATE's `isSensitive = 0` each alone keep a secret safe (PG4a proves it); only both removed overwrite it (PG4b).
- Not run here: `install-wide-prefill-selftest.php` (needs `Dom\HTMLDocument`, PHP 8.4+; local PHP 8.3). The static `check_install_wide_prefill.py` is green. Not exercised in a real browser: the confirm dialog text and button layout.
- A stale file is caught by the check (planted: stale value, missing key, extra key, secret-looking name, text drift, changed seed — all red; restored byte-identical).

## Seen, not mine
- `check_registered_addresses.py` currently fails on `noticeboard/schedule` (another builder's in-flight noticeboard work; `web/_apps/noticeboard/schedule.php` is untracked). `web/_sql/full_schema.sql` has someone else's uncommitted changes — not staged here.
