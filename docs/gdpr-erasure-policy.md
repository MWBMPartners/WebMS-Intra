# GDPR Right-to-Erasure Policy

This document describes the data categories we hold, what happens to each on
an Article 17 erasure request, and the sealed-audit posture proving compliance.

## The list, and its four decisions

The full list of every table that holds something about a person is one file:
`web/_core/personal-data-catalogue.php`. The erasure works from it. Each table
in it carries one of four decisions:

| Decision | What happens to the row | Used for |
| --- | --- | --- |
| `erase` | Deleted | Information about the person themselves |
| `unlink` | Kept; the link to the person is removed | The organisation's own work, where the person only made or handled it |
| `retain` | Kept, with the reason and the period written beside it | Records the organisation has to keep |
| `not-personal` | Nothing | Tables that only look personal, such as head counts |

`tools/audit-checks/check_personal_data_coverage.py` fails when a table that
holds personal data has no decision.

## Examples

These are examples, not the list. Where this table and the file disagree, the
file is right. `tools/audit-checks/check_docs_table_refs.py` checks that every
table named in this document exists; it cannot check what is said about it.

| Category | Tables | Treatment | Reason |
| --- | --- | --- | --- |
| **Ways of signing in** | `tblLocalAccounts`, `tblLinkedAccounts`, `tblWebAuthnCredentials`, `tblTotpBackupCodes`, `tblTrustedDevices`, `tblPasswordResets` | **Delete** | About the person and nobody else. (This row used to name two tables that do not exist. Signed-in sessions are not in the database at all: PHP keeps them as files on the server.) |
| **The person's own connections and choices** | `tblZoomAccount`, `tblPaymentMethod`, `tblPushSubscriptions`, `tblUserSmsPreference`, `tblNewsletterSubscription`, `tblUserTranslationPref` | **Delete** | Theirs alone; nothing for the organisation to keep |
| **Membership** | `tblUserSites`, `tblUserRoles` | **Delete** | Which organisation somebody belongs to, and in what role, is about them |
| **Tax declarations** (Gift Aid in the United Kingdom) | `tblGiftAidDeclaration` | **Kept, unchanged**, with the donor's name kept beside it in `tblGivingKeptDonors`, until the organisation's keep-until date - once it has confirmed how many years (with no end date until then), and never while a hold is on, the organisation's or the installation's. Its address, postcode, the network address it was made from, its signature and its notes are then emptied, and the name beside it is removed; the declaration, its dates and the account number stay. Where the date has already passed and no hold is on when the erasure runs, this happens as the erasure finishes | The organisation's evidence for tax relief claimed on the donor's gifts. This row said "Delete" until 11 October 2026 |
| **Gifts that keep the donor's name** | `tblGivingEntry`, `tblGiftAidDeclaration`, `tblGivingStatementLog`, the kept statement files, and the name and home address in `tblGivingKeptDonors` | **Kept with the donor's name** until the organisation's keep-until date - once it has confirmed how many years (with no end date until then), and never while a hold is on, the organisation's or the installation's. Then the name, address and link are removed, the declarations' address, postcode, network address, signature and notes are emptied and the kept statement files are deleted; the gift, declaration and statement records themselves stay. Where the date has already passed and no hold is on when the erasure runs, this happens as the erasure finishes. A statement file is kept only where every gift on it is kept, or where its name does not give its period; every other statement file is deleted when the erasure runs | Tax and accounting rules in most countries. By default only gifts with a tax declaration, receipt or statement; an organisation may choose every gift. See "Giving records" below |
| **Every other gift, and counted envelopes** | `tblGivingEntry`, `tblCountEnvelopes` | **Anonymise** at once (the donor's number and any typed name are removed). One exception: an envelope in a count that is not yet closed keeps its giver when the gift it will become is one that keeps the donor's name; it loses it with the rest when the keep-until date passes | The amount, date and method are the organisation's accounts. The exception exists because the gift made from such an envelope would otherwise have no donor and drop out of the tax claim |
| **Records the person only worked on** | Visitors, salvation cards, tasks and rota slots given to them; follow-up notes, payments, files, room bookings and loans they made | **Kept**; only their account number is removed | The record is somebody else's, or the organisation's. Until 11 October 2026 the first four were deleted. Pastoral and safeguarding records and children's check-ins are the exception, in the next row |
| **Pastoral and safeguarding records the person made, and children they checked in or out** | `tblCareVisit` (`visitedByID`, `visitedByName`), `tblCareCase` (`openedByID`, `openedByName`), `tblDbsChecks` (`recordedByID`, `recordedByName`), `tblKidCheckins` (`checkedInByID`, `checkedInByName`, `checkedOutByID`, `checkedOutByName`) | **Kept, with their name AND account number** as the person who made the visit, opened the case, recorded the check or checked the child in or out - including a visit they made on a case about themselves. Their account itself is still emptied, so the name is the one written on the record when it was made. Their name and number are the only things about them left on these records, unless the record is also about them (a visit on a case about them, or their own DBS check) | The owner's decisions D-016 (3 November 2026), D-110, D-111 and D-112 (10 November 2026), #703: a safeguarding record that cannot say who carried it out is worse for the people it protects. **A person asking to be erased cannot expect their name to come off these records.** **And because the number stays beside the name (D-113), anyone who can read the database or a backup can use these records to re-identify the erased person on every other record that kept their number** - an expense claim, a rate-limit record. The owner chose to keep both and say so. Until #703 the account number was removed and no name was kept; a worker erased before #703 cannot be given their name back. What a visit says about the person **cared for** is still emptied when that person asks (#709) |
| **An invitation the person accepted** | `tblInvitation` | **Delete** | It holds their own email address. One they only sent is kept |
| **Other financial records** | `tblExpenseClaims`, `tblPayment` | **Kept.** A payment loses the link to the person. An expense claim KEEPS the claimant's account number (the owner, 3 November 2026: a claim must say who was paid; the database does not allow the column to be empty either) | The organisation's accounts. The claimant's account is emptied, but the number on the claim is not anonymous if they also made pastoral visits, care cases, DBS checks or children's check-ins, which keep their name beside it (D-113). (This row used to say the link to the person is removed for both, which was untrue for claims; and it used to give one country's rule, "UK HMRC: 6-year retention required", as the reason for every customer.) |
| **Things the person wrote or made** | `tblAnnouncements`, `tblEvents`, `tblRecording`, `tblPrayerRequests` | **Kept**; the link to the person is removed. A prayer request they made from their account is kept only as the record that one was made and answered: its subject, its body, any prayer partner's note about it and the network address it was sent from are all emptied (#715). A request they sent through the anonymous prayer form is not reached, because it holds no account (#988); only a request filed by its e-mail address reaches it (#1009, D-176) | An announcement, event or recording is the organisation's; who made it is removed from the record itself. The change history keeps a copy of each change for ever (D-116), and that copy can still hold the account number; what the content says can still mention the person (#703) |
| **Attendance** | `tblEventAttendance`, `tblSmallGroupMeetingAttendance` | **Kept**; the link to the person is removed | Deleting the row would leave the register wrong for everybody else who was there |
| **The log of what people did** | `tblActivityLogs` | **Kept until the nightly clear-out deletes it** (after `audit.retentionDays` for the organisation the record was made under, 365 days unless changed, if that scheduled job has been set up; a record that belongs to no organisation follows the installation's figure). An organisation's own administrator sets its figure, within the installation's (D-118). **Where the installation has chosen to keep the activity log for ever, that is the longest any organisation may keep it, not a rule for all: nothing deletes the records of an organisation that has chosen for ever or has not chosen a number of days of its own, nor records that belong to no organisation, but an organisation that has chosen a number of days is still cleared after it** (D-117). On the person's own records the network address, browser description, request headers, session identifier, stored copy of the session and account link are cleared. **What each record says is kept as written, for as long as the record is**, so it can still name the person, give their e-mail address or give their account number: a failed sign-in, for instance, keeps the sign-in name that was typed, which is often an e-mail address (D-137, #933). Records other people made can mention them too | The organisation needs the record of what happened to run and repair the portal; who did it is not kept. **This row was missing until 27 October 2026**, which mattered because the activity log is the one erasure behaviour #626 changed: a record now has to NAME its person in `userID`, and that single column is what an erasure matches. A record made at a shared kiosk deliberately names nobody, so it is not reached — a kiosk session outlives the person at it. Records written before #626 are brought into line separately, in pieces, from the Upgrade page |
| **The account itself** | `tblUsers` | **Emptied, not deleted.** The name becomes `[Deleted User]`; email address, telephone, address, biography, map position, language, two-factor secret, calendar address and notification choices are cleared; the account is switched off and loses any administrator rights | Hundreds of records point at the account. Deleting the row would break or delete them. Most of those records lose the account NUMBER, but SOME keep it on purpose - expense claims, the person's own DBS checks, tax declarations, an approval step given to the person by name and the record of each giving statement issued. Some keep the NAME as well: gifts kept for tax (or every gift, where an organisation keeps them all), offering envelopes that will become such gifts, tax declarations and, at an organisation keeping the name, a giving statement's file where every gift on it is kept or its period cannot be told from it, with any home address held (`tblGivingKeptDonors`), until the keep-until date once one is confirmed, or longer while a hold is on; and the pastoral visits, care cases, DBS checks or children's check-ins the person made (`tblCareVisit`, `tblCareCase`, `tblDbsChecks`, `tblKidCheckins`). Separately, records kept for security and as a history of changes can mention the number, in what they describe or in a stored copy of a changed record: the activity log (`tblActivityLogs`), deleted by the nightly clear-out after `audit.retentionDays` for the organisation the record was made under (365 days unless changed) if that scheduled job has been set up - and where that period is for ever, which is so only where the installation keeps the log for ever and the organisation has not chosen a number of days of its own, nothing deletes it; the change history of records (`tblAuditTrail`, `tblAssetAudit`), which nothing clears; and rate-limit records (`tblApiRateLimits`), tidied away only when a later request of the same kind happens to trigger it, so one can stay for a long time. Neither list is every place the number may be written: free text typed about the person can mention it too. So an emptied account does not by itself make these records anonymous: the pastoral visits, care cases, DBS checks and children's check-ins keep the name beside the same number (D-113), and a kept giving record keeps it until the keep-until date |

## Workflow

1. User initiates from `/account/my-data` → `/account/erasure-request`, or from
   `/account/delete` ("Delete my account"). Both file a request; neither erases
   anything by itself. From "Delete my account" the typed phrase is the
   confirmation, so steps 2 and 3 are skipped. If the email in step 2 cannot be
   sent, an administrator can confirm the request on the person's behalf, and
   the audit trail records who did.
2. We send a confirmation email with a one-time token (24-hour expiry).
3. User clicks the link → request moves to `pending_review`.
4. Admin reviews at `/admin/erasure-requests` (one-month SLA tracked + colour-coded).
5. Admin clicks **Execute** → request status flips to `processing` (lock against
   double-execution), the `GdprEraser` walks the catalogue and writes per-table
   audit rows, then status → `completed`.
6. Per-request report at `/admin/erasure-requests/report?id=N` shows every action
   taken and verifies the **sealed audit chain**.

### An e-mail address: event suggestions and anonymous-form prayer requests sent with it (#964, D-140; #1009, D-176)

Once an anti-robot check is set up, a visitor can suggest an event without
signing in, giving a name and an e-mail address (`tblEvents.submitterName`, `submitterEmail`), and is e-mailed if it is
approved (D-134). The suggestion is not linked to any account (whether or not
the person has one), so the workflow above cannot reach it. The owner's decision (D-140, 11 November 2026): **erase on request only,
never automatically.**

1. The visitor asks the organisation by some other route. An administrator
   checks, **outside the portal**, that it really is the person who uses that
   address, then files the request on `/admin/erasure-requests` ("An e-mail
   address"), ticking a box that says so
   and writing a short note (at most 300 characters) on how they checked
   (D-148). Nothing is filed without both. The sealed audit chain records the
   statement, the note and the administrator's account number. The note is
   kept for ever, so the page tells the administrator not to put the person's
   details in it. No e-mail is sent to the address (D-149).
2. The request is filed already at `pending_review`, of kind `visitor_address`
   (`tblErasureRequest.subjectKind`), with no account number on the request:
   nothing checks whether the address also belongs to an account.
3. **Execute** runs five steps, each with its own audit line, in this order:
   `submitterName` and `submitterEmail` are emptied on every event at this
   organisation suggested **without signing in** with that address (first, so
   that a suggestion approved while the run is going has no address left to
   e-mail - this narrows, and does not close, the window in which an approval
   pressed while the run is going still e-mails the visitor: an approval that
   read the address just before this step can still write one send-log row or
   one waiting message afterwards. Admin, Integrations, Email lists only the
   last ten sends, so such a row is easily pushed off that list: if an approval
   may have been pressed while the request ran, file a fresh request for the
   address afterwards, which clears it); every **anonymous prayer request**
   sent to this organisation through the anonymous form, which links no
   account (`submitterID` empty), whose
   `submitterEmail` is that address has `submitterName`, `submitterEmail`,
   `submitterIP`, `subject`, `body` and `partnerNote` emptied - the same
   columns a member's own erasure empties on their requests (D-016, #715) -
   and the request kept (#1009, D-176). As for suggestions, a request with the
   same address that arrives after this step has run is NOT reached by this
   run and keeps its address; a fresh request for the address clears it. A
   member's own account erasure never reaches an anonymous-form request,
   because the request holds no account (#988); only this request does. An
   activity record written before
   #963 that reads exactly "Event #N submitted by anonymous" and the address, at
   this organisation and naming no account, has the address replaced by
   "[erased]" and its network address, browser, request headers, session
   fingerprint and session facts emptied (the treatment a member's own records
   get), the record kept; the approval e-mail
   still waiting in `tblMailQueue` for this organisation is deleted; and the
   address is taken out of the `tblEmailLog` record of each approval e-mail to
   it recorded under this organisation **or under no organisation** (the row
   stays). A row recorded under no organisation cannot be told apart from this
   organisation's, so it is cleared even if it was really another
   organisation's. The events and the prayer requests themselves are kept.
   Then the request is closed
   and its own copy of the address replaced.

What it deliberately does **not** reach: any account, even a member's using
the same address (what is found through a member's account is erased by that
member's own request; a request they sent through the anonymous prayer form is
not, and only this request reaches it); another
organisation's suggestions, records or mail on the same installation (D-150:
that organisation's administrator did not check who is asking, and files its
own); any other mail to the same address (only the approval e-mail's subject
is matched, `EventSuggestions::APPROVAL_SUBJECT`); and the Errors page, whose
lines carry no subject. The Errors page has no clear-out of its own: its lines
are deleted by the retention clear-out once `errors.retentionDays` has passed,
and that runs **only** from the scheduled job `cron/retention-sweep` or when a
global administrator presses Run Sweep Now on Admin → Maintenance → Retention.
Where neither happens, they stay.

What it **cannot** reach, said plainly: a send-log row recorded under another
organisation. Since #1006 (12 November 2026) an approval e-mail that waited in
the queue and was later sent by the scheduled job is recorded under the
message's own organisation whatever the route; before that, one sent through
Microsoft 365 or Google was recorded under whichever organisation the job was
working in. A row written by an earlier version can therefore still sit under
another organisation, and this request does not find it. The address is
matched exactly apart from capitals and the spaces round it: the database's own
comparison would also treat an accented address as the same, so it only finds
candidates.

### An anonymous prayer request, and the activity log (#988)

The anonymous prayer form (`/prayer-requests/anonymous`) never stores an
account on the request, and since #988 the activity records the form writes
(and the automatic assignment to a prayer partner) name nobody either - even
when a member sends it while signed in. They are written
by `Logger::activityNamingNobody()`, which keeps the record's type, words and
organisation and leaves out the account number, the session's fingerprint and
facts, the network address, the browser name and the request headers. The
request itself keeps the network address it was sent from (D-176), and only a
visitor-address request (above) empties it sooner. A request sent with no
e-mail address cannot be found by any erasure. Its network address is still
emptied by the retention clear-out once it is older than the organisation's
period for network addresses (`privacy.networkAddressDays`, a year unless
changed; D-188, #1019). The clear-out runs nightly where that scheduled job has
been set up, or when a global administrator runs it by hand on Admin,
Maintenance, Retention. Nothing empties the address where the period in force
is "keep for ever": where the organisation has chosen that for itself (which
the installation must allow), or where the installation keeps addresses for
ever and the organisation has not chosen a shorter period. The request itself
is kept, because nothing in the portal deletes a prayer request. A
signed-in member opening the form is told it is not linked to their account,
and that the network address is kept. One record
outside the form still follows the ordinary rule: where reCAPTCHA v3 is the
captcha in use and it REFUSES the request (nothing is then sent), its own
"CaptchaRejected" record names a signed-in member's account (#1017).

## Giving records

Each organisation sets its own rule at Admin, Giving records
(`/admin/settings/giving-records`):

- **which gifts keep the donor's name** (only those with a tax declaration,
  receipt or statement, or every gift);
- **for how many years**, counted from the end of the financial year of the
  donor's last kept gift;
- **its country**, which the portal uses only to SUGGEST a figure;
- **its financial year end**; and
- a **hold**, for while an audit or tax enquiry is open.

The figures the portal suggests are from research of mixed strength
(`docs/research/giving-retention/`, merged into
`web/_core/data/giving-retention-countries.json`). **None is legal fact.** The
page shows how strong each source is and asks an administrator to confirm the
figure with the organisation's own adviser.

Nothing is cleared before that confirmation, and nothing while a hold is on.
When the keep-until date has passed, the retention job removes the name, the
address, the link to the donor and the kept statement files together, and
writes a line to the original erasure's audit trail.

Four rules protect a person whose erasure stopped part way (added 12 October
2026, after two independent checks):

1. A kept name is cleared, and a donor is treated as erased, only when the
   account has really been emptied. The kept name is written near the start
   of an erasure and the account is emptied about half way through it; a run
   that stops in between leaves the person still a member.
2. The keep-until date is counted from the later of the date written on the
   kept record and the newest gift still linked to the donor there.
3. A request that is run again works the kept record out afresh, and never
   writes "[Deleted User]" over a real name. If the account was already
   emptied by the earlier run, the gifts are sorted by the wider of the rule
   recorded that day and the organisation's rule now: a later change to
   "which gifts" never takes the donor off a gift that either rule keeps,
   and only the retention job clears the kept name.
4. A request whose run has already removed or changed anything cannot be
   cancelled. Deleted records cannot be put back, and nothing records which
   gifts lost their donor. The request has to be run again to its end.

A statement the donor downloaded for themselves is kept, like the ones the
organisation issued, when every gift on it is a kept gift.

These settings can be changed only on the Giving records page (seven from migration 209, and the optional ceiling added by 234 — #687). The general
settings editor (`/settings`) refuses them, because it has neither the un-tick
nor the second tick. The one exception is the installation-wide hold, which a
global administrator sets there; the page shows it apart from the
organisation's own hold.

## Sealed audit chain

Each row in `tblErasureAudit` stores
`chainHash = SHA-256(prev.chainHash ‖ action ‖ tableName ‖ recordKey ‖ details)`.

`GdprEraser::verifyAuditChain()` re-walks the chain and confirms every link.
Editing any row breaks the chain from that row onwards. Available to compliance
auditors as a JSON download.

## SLA tracking

- `tblErasureRequest.dueBy = requestedAt + 1 month`.
- Admin queue colour-codes red when overdue, amber when fewer than 7 days remain.
- Subject email + name snapshot taken at request time so the request survives the
  user-row anonymisation step.

## Adding a table that holds personal data

Add an entry to `web/_core/personal-data-catalogue.php` (`tblNewThing` stands
for the new table's name):

```php
'tblNewThing' => [
    'decision' => 'erase',               // or unlink, retain, not-personal
    'reason'   => 'why, in plain words', // shown to whoever reviews an erasure
    'columns'  => ['userID'],            // EVERY column that names a person
    // 'period' => 'how long, and why',  // for retain only
],
```

`check_personal_data_coverage.py` fails until the table has one.

Two things the entry does not do for you, both read from
`web/_core/GdprEraser.php`:

- A person column left out of `columns` is not looked at.
- If the column that names the person has a name the portal has not used
  before, add that name to `GdprEraser::LINK_COLUMNS` as well. The comment
  there says where in the list it goes, and why the place matters.

Where one decision does not fit a table, a hand-written instruction in
`GdprEraser::catalogue()` takes its place.

A column that keeps a **network address**, raw or scrambled, also needs an
`addressKept` sentence on its entry (#1019, D-178): one sentence a member reads,
saying how long the address is kept and whether an erasure reaches it. The
privacy pages print these sentences as they stand, through
`Portal\Core\NetworkAddresses`. `check_network_address_periods.py` fails when an
address-shaped column has none; where no keeping period is built yet the
sentence says "No time limit is set yet" and the column goes on
`tools/audit-checks/network_address_period_pending.txt`, and the check fails if
the two disagree.
