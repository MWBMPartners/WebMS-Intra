# Attendance classes, round 4 fixes (22 December 2026)

Fixed: the redrawn page after any refusal keeps the version the refused page carried (finding 1); the "somebody else
changed this" page shows the stored type and event (2); the version is worked out before the counts are read (3);
emptied boxes stay empty and a refused wrong type is said to have reset typed counts (4); the API update takes the
session's row lock for every update (5); the help and API sentences say "while the service type stays the same" (6).

Not tested: the API row lock (needs two requests at the same instant; the test harness runs one worker).

Idea, not built (the owner said not to add API surface): an optional `ifVersion` on `api/attendance/update`, so an
integration could refuse to overwrite a session that changed since it read it.
