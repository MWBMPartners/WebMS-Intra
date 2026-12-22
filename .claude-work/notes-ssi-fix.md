# Stay signed in: fixes after the independent check (22 December 2026)

Findings 1-8 of `.claude-work/check-stay-signed-in.md`, in commits e3be... (see git log): 1 service-worker page opening, 2 lock-time age read, 3 linking rule, 4+6 backup actions and upload note, 7+8 wording.
Not done: finding 9 (message for a person with no active membership says "your organisation does not allow"; safe direction), 10 (the first session's "last used" marker), 11 (notice does not say the tick must be repeated after each sensitive change), 12 (comment in account/erasure-request.php; unused `auth.stay_signed_in_*` strings in en.php).
Left open on purpose in the backup pages: "Snapshot now", "Check snapshot", off-site "Run now".
Environment failures seen before and after: two-step K56-K59; backup-page F (3 snapshot-folder checks, running as root); sign-in-limits (3 timing checks).
Limit: the browser test is Chrome only (Safari, Firefox not measured); the restore also accepts dest `empty` + mode `navigate`, which a script's fetch cannot claim.
