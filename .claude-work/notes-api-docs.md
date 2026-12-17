# Notes for the parent: API documentation as its own app (D-250)

## CHANGELOG.md
- API documentation is now its own app ("API documentation", switch `api-docs.enabled`, shipped ON, migration 421).
  New permission "Read the API documentation" (`api.docs`, `Capabilities::API_DOCS`) shipping at a new standard role
  `api_user` ("API User", migration 420, granted to nobody). `ApiDescriptionAccess::verdict()` now takes seven facts
  (adds `designated` and `appOn`). Switched off, `/api-docs` and the signed-in path of `/openapi.json` answer 404
  (administrators too); a bearer-key request to `/openapi.json` is untouched. `AppRegistry::mayOpen('api-docs')` asks
  the permission so the menu/dashboard card is shown only to those who may open it. Admin index "API Docs" button
  hidden while the app is off. D-250 supersedes D-215 in part (back-link added to D-215's header).

## FEATURES.md
Replace the line "For signed-in administrators only, and its description `/openapi.json` for administrators and API
key holders (D-215, #1131)" with: administrators, holders of "Read the API documentation" (API User role) and, for the
description, API key holders (D-215, D-250); the app can be switched off in Admin, Apps.

## DEV_NOTES.md
- `ApiDescriptionAccess::verdict()` facts: forThePage, keySent, keyValid, signedIn, administrator, designated, appOn.
  The key path (description only) decides alone and ignores the app switch; the app switch comes next; then
  administrator-or-designated; then sign-in for a signed-out page visitor. `designated` is asked only of a signed-in
  non-administrator.
- Test `tools/api-description-access-selftest.php`: section C is now 32 hand-written rows (nobody designated, app on)
  + 13 hand-written anchors + an oracle covering all 128 combinations (the oracle is checked against the hand-written
  rows). Plants P9-P12 added (permission ignored, everyone designated, app switch ignored, app switch also closes key
  path). New people: U_DESIGNEE 939004 (holds only api_user). Section E switches the app off and on again.
- NOT RUN here: this machine has no MySQL/Docker, so the HTTP self-tests (api-description-access, capabilities,
  settings-schema, app-switch, app-offers, e2e-migrations) could not be run. Only the pure-PHP section C (via a
  scratch copy), roles-selftest and the audit scripts were run.
- D-093 (only a global administrator may hand out the role) does NOT apply to `api_user`: it covers the public
  website set-up alone.

## .claude/CLAUDE.md and .OpenAI/CONTEXT.md (pointer only, no restatement)
Add near the D-215 bullet ("The API description is for administrators and key holders (D-215, #1131)"): "…and, since
D-250, for people holding the `api.docs` permission (role `api_user`); the app `api-docs` has its own switch." Also the
"standard roles" counts: Roles::STANDARD is now 20 keys (api_user last).
