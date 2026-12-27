# U3 check follow-ups (not built, and why)

Codex has not reviewed this. Nothing here contacted the real GOV.UK.

## Done in this round
- Hostile GOV.UK words (script, img onerror, right-to-left mark) are now proved shown as text on /documents, as administrator and member (checks G05; two faults planted and caught, P14/P15).
- A pasted GOV.UK address with a query part (after ?) gets no check button, and a hand-made post says so truthfully (G06, G07; P16/P17).

## Left for later
- **A limit on "Check for changes" (not built).** `UkGovServices` keeps its daily-limit mechanism private (`takePlacesLook()`, `placesBucket()`, tied to OS Places), and another agent is editing that file. A GOV.UK limit would need a public, service-neutral "take one look today" method there (same locked transaction on the organisation's row, a bucket per service and a figure per service). Then `GovUkDocuments::recheck()` would call it before asking. Needs the owner's figure too.
- **"Moved" in practice (Gate 0).** The library reader needs a title; real redirect answers may carry none, so a moved page would read "not in a form this portal can safely read" and keep the old facts. Safe. Settle when real answers are saved.
- **401/403 wording (Gate 0).** U1's shared words say "The service refused the key", though GOV.UK uses no key. Shared across services, so not changed here.
