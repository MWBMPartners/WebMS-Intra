# D-250 · The API documentation is its own app, and people the organisation designates may read it

**Date:** 2026-12-17  
**Status:** in force

**Question:** D-215 limited `/api-docs` (the browsable page) and `/openapi.json` (the machine-readable description) to signed-in administrators and API key holders, and ruled out a permission because it would let an organisation point the page at a non-administrator role. The owner then asked for the documentation to be "only available to designated people who have API usage access", with Swagger UI installed as part of it and treated as a separate app.

**Answer:** (1) The API documentation is its own app, "API documentation" (Admin, Apps), shipped switched ON so nothing changes for an installation that already uses it. Switched off, `/api-docs` and the signed-in way into `/openapi.json` answer the ordinary "page not found"; a program sending an API key to `/openapi.json` is not affected, because that is how developers fetch the description. (2) A new permission, "Read the API documentation" (`api.docs`), ships pointing at a new standard role, "API User", which nobody holds until an organisation grants it. Anybody holding it may open both the page and the description, signed in. (3) Administrators and valid API keys keep the access D-215 gave them. (4) Because the permission is not limited to administrators, an organisation MAY now hand the page to a non-administrator role: that is the owner's intent. It is not one of the permissions only a global administrator may hand out (D-093 covers the public website's set-up alone), since all it reveals is documentation: the list of addresses and fields, never anybody's data.

**Rules out:** keeping the page administrators-only; making it public; a second Swagger UI viewer (the existing copy, served from this portal's own files with a CDN-first fallback, is the viewer the app switches).

**Where:** `Portal\Core\ApiDescriptionAccess` (`verdict()` now takes the permission and the app switch as facts), `Capabilities::API_DOCS`, the `api_user` role (migration 420), the app card `web/_core/apps/api-docs.php` and its switch `api-docs.enabled` (migration 421), `AppRegistry::mayOpen()` (the menu and dashboard link is shown only to those who may open it). Test: `tools/api-description-access-selftest.php`.

**Supersedes in part:** D-215. Administrators and key holders keep the access D-215 gave them, and D-215's reason for ruling out a permission (an organisation pointing the page at a non-administrator role) no longer stands: the owner wants exactly that to be possible.

---

*One decision per file, under `docs/decisions/`, so that every assistant and
every person reads the same record. Never edited — a decision taken again is
a NEW file that names the one it supersedes. See `docs/decisions/README.md`.*
