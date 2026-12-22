# Check of the public-holidays fixes, round 3 (af475e8 and 93aad08)
22 December 2026. Fresh Opus checker, built none of it. Clean worktree at 93aad08, MariaDB 10.11, PHP 8.3.
Codex has not reviewed this. Not run: MySQL, PHP 8.4/8.5, the migration harness, feed-admin, any real holiday service.
## Verdict: READY. Nothing below blocks it.
## The midnight rule (R1): right, and the least harmful choice
Measured by calling the real `parseDescribed()`; every line is Christmas Day unless it says otherwise.

| The service sends | Organisation's zone | Stored |
|---|---|---|
| midnight with `Z`, `+13:00`, `+01:00`, `+0000` | New York, London | 25, right |
| `12-24T23:00:00Z` (local midnight sent as UTC) | Paris | 25, right |
| `08-30T23:00:00Z`; `12-24T11:00:00Z` | London; Auckland | 31 August; 25, right |
| `12-24T13:00:00Z` (Sydney's midnight) | Sydney; Brisbane, Perth | 25, right; **24** (N1) |
| `12-25T05:00:00Z` (New York's midnight) | Chicago, Los Angeles | **24** (N1) |
| `12-24T23:00:00Z` (Paris's midnight) | London, winter | **24** (N1) |
| `12-25T12:00:00Z` ("noon UTC") | Auckland, summer (+13) | **26** (N1) |

- Keeping the written day at exactly midnight cannot spoil a real "local midnight sent as UTC": that is `00:00Z` only
  where local time IS UTC, and there both readings agree.
- For other times, moving to the organisation's clock is right whenever the service and the organisation share a clock.
  Keeping the written day instead would put every European, Asian and Pacific service of this kind a day early.
## Not blocking (issues or a one-line wording change)
- **N1 (LOW) A service that sends moments from a DIFFERENT zone than the organisation's can be a day out** (the bold rows).
  The text does not say whose midnight it is, so the portal cannot know. It needs a self-described service, in moments
  rather than dates, across zones. The page already says "Dates must be written like 2027-12-25", and the preview shows
  the first five days before saving. It does not say what happens to a time. Suggested words: "If the service sends times, they are read
  on your organisation's clock; check the days in the preview."
- **N2 (LOW) A lost .ics calendar followed by switching on a different kind of source gives double days.** Driven: .ics lost,
  UK list switched on, so New Year and Christmas both showed twice. The test accepts this on purpose (B9e4c: another address is
  never taken). It needs an old restore AND a change of source. Cure: delete the old calendar; no message says so.
- **N3 (wording) Paused message.** "They are not checked again until you resume it" is true. "The dates already listed stay
  as they were" leaves out that a paused calendar's dates are hidden from everybody.
- **N4 (by reading, not driven) An ordinary calendar already at the very .ics address being switched on is taken over**, taking the audience just
  chosen. That is sensible (it avoids doubles), but the message calls it "the earlier holiday calendar".
## Take-back (R2, R3): held
- **Another organisation:** with another organisation holding a calendar at the same .ics address, it was not touched; a
  new calendar was made. The look-up is by organisation and the change repeats that test.
- **Hand-made events:** one on 1 January survived every scenario. Removal only reaches rows of that one calendar.
- **`TAKEN_BACK_MARK`:** makes the next check clear that calendar's own unseen days from 1 January this year onwards, as a
  change of place does, and is then replaced by the real fingerprint. A failed or empty check removes nothing.
- **Double days:** .ics with a yearly repeat and a timed entry, columns lost, then refreshed as an ordinary calendar BEFORE
  being taken back: 5 dates before, 5 after, none doubled. The UK list lost and taken back for the same place: 6, 6, 6.
- **Paused:** driven through the real change and check; the "paused" words were shown and no scheduled check was promised.
## Planted faults (scratch copies)
- Midnight rule off: caught (six A11g checks).
- Take-back ignores the organisation in the UPDATE only: **not caught, but harmless**, because the look-up has already
  limited it to this organisation. In the look-up only, or in both: caught (B9e6).
## Runs (new databases)
holiday-sources 180/0, holiday-display 59/0, public-holidays 114/0, feed-importer 143/0 (1 skipped), feed-resolver 221/0,
event-visibility 208/0, ics-reader 396/0 (4 skipped). Every `tools/audit-checks/check_*.py` passed.
