# Package U2 — UK government services: class, settings, page (D-291, D-292)
Migration 514 (+ full_schema.sql). New: UkGovServices, ConnectionSwitch, UkGovFetcher, connection-card template,
admin/integrations/uk-services/{index,save,test}.php, tools/https-source-stub.php, tools/ukgov-services-selftest.php (88 checks, 12 plants).
Changed: settings save/index (lock), settings-{schema,labels,defaults}, Geocoding + Integrations sentences, os-key selftest (A08 now allows exactly UkGovServices.php), workflow + runner, RELEASE-NOTES.
Not done / for others:
- Route `help/uk-services` NOT in 514 (U4's file does not exist); U4 needs its own migration.
- Stand-in speaks plain HTTP: certificate check and https-only rule not driven. Nothing real was contacted.
- nationForPostcode() and the bankHolidays/govUkSearch/govUkContent pass-throughs are not driven by a test (only test() is).
- Daily limit uses RateLimiter: fails open on a DB error, not exact under simultaneous presses.
- settings/save.php and index.php working-tree copies had lost the committed D-289 blocks; restored from HEAD then re-applied mine.
Codex has not reviewed this.
