# Independent check, round 2 (narrow): commit 480649a only

Fresh Opus checker, built none of it. 22 December 2026. PHP 8.3.6, MariaDB 10.11.14. Codex has not reviewed this.
## Verdict: READY
Round 1's F1 to F6 and the older holidays form fault are really fixed. No wrong answer, leak, unasked charge or change of who sees the dates. Nothing blocks.
## What I drove or read
- **BT short cut.** 30 odd inputs, then every one- and two-letter area in three shapes: only BT ever answers Northern Ireland. `BTX`, `BT1`, `B T1`, empty and look-alike letters are refused;
  `B1 1TT`, `TB1 1AA`, `S1 1BT` are not BT; ` bt1 5gs ` is. With the services off it is refused (not answered) and writes nothing; a member gets 403. The postcode was not on the page or in the activity record.
- **Paid service.** Asked only when the free one is not usable, or answered "found nothing". After a failure: not asked, not counted. The count is taken just before asking. Limit words come first.
- **Enter key, in real Chrome.** Enter in the region box and in the postcode box both posted `preview`; Ordnance Survey was asked nothing. The hidden twin is hidden by style, not
  `display:none`; it is out of the tab order, and the accessibility tree shows one "Show me the dates", not two. A crafted post of it is only the ordinary preview: a complete form changed no calendar row.
- **Saved choice, in real Chrome** (tick confirm, press Save, touch nothing else): Scotland/everyone/website and England/members came back identical, also with the Bank Holidays service off.
  Withheld: refused with the reason, row unchanged. A general list or a calendar address: refused with the reason, row unchanged (its tick or address is not refilled; round 2 did not cause that).
  A missing "who sees them" field still means members only, the narrower one. "Groups" cannot be set on a holiday calendar.
## Not blocking
1. **Wording.** For a BT postcode the page still says "only a suggestion from Ordnance Survey" (driven), but nobody was asked. Say "a suggestion" when the letters gave the answer.
2. **Test gap.** No check would notice the BT rule becoming too wide (plants 1a and 1b). The code is right. Add: `B1 1TT` is not answered Northern Ireland without asking, and `BTX` is refused.
3. Pressing Enter in the postcode box shows the dates (or asks for a country) instead of suggesting, and the typed postcode is lost. That is the stated design.
## My planted faults (separate copy)
| Fault | Caught? |
|---|---|
| 1a. Anything starting "BT", such as BTX, answers Northern Ireland | **no** (ukgov-services passed; nation-button's only red was its own plant P12, hidden by mine) |
| 1b. Any area starting with B (Birmingham, Bath) answers Northern Ireland | **no** (every check passed; the run stopped only because its own plant could not find its text) |
| 2. The hidden button removed | yes: H05 |
| 3. `$val` moved back above the saved choice | yes: D10b |
**Words.** The release notes and help are true of the code, including "the count is exact" (it is taken under a lock). Nothing claims the real services were tested.
## Runs (fresh databases)
nation-button 65/0; ukgov-services 112/0; govuk-documents 113/0; public-holidays 134/0; holiday-display 59/0; help-pages reached the end, exit 0; all 112 audit scripts passed.
Not run: the real services, MySQL, PHP 8.4/8.5, the migration harness, any browser but Chrome (its Bootstrap style sheet was blocked, so "hidden" was read, not seen).
