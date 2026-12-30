<?php
// Path: _core/GdprEraser.php
/**
 * -----------------------------------------------------------------------------
 * GDPR Article 17 erasure engine 🗑️🔐
 * -----------------------------------------------------------------------------
 * Right-to-erasure orchestrator. Walks the catalogue of PII-bearing tables,
 * deletes rows where lawful, anonymises rows that must be retained for a
 * legitimate-interest reason (financial records, for example).
 *
 * Every action lands in tblErasureAudit as one line, and each line carries a
 * fingerprint (SHA-256) of itself and of the line before it. Changing or
 * removing a line afterwards breaks every fingerprint that follows, and
 * verifyAuditChain() says so. What this cannot do: it is a plain fingerprint,
 * not one made with a secret key (this used to say "HMAC", which it never
 * was), so somebody able to rewrite EVERY line of a request could recompute
 * them all. It catches an edited line, not a forged trail.
 *
 * Categories:
 *   delete    — drop the row entirely (cascade FKs do the rest).
 *   anonymise — keep the row; empty the person's own account number on it,
 *               and any listed details about them. (This used to say the
 *               number was replaced by a "TOMBSTONE_ID". There is no such
 *               thing: the column is emptied.)
 *   retain    — log the retention reason, no row change (rare).
 *
 * THE POLICY: STEP BY STEP, NOT ALL-OR-NOTHING (#510, 11 October 2026)
 * -------------------------------------------------------------------
 * An erasure is a list of small steps, one per instruction, and each step is
 * saved as soon as it is done. It is NOT one transaction that either all
 * happens or all un-happens. Two reasons:
 *
 *   - One transaction over about 140 tables would hold its locks for the whole
 *     run. On shared hosting that stalls every other page for as long as it
 *     takes, and the host may kill it part way.
 *   - Part of an erasure is deleting files (rendered giving statements). A
 *     deleted file cannot be un-deleted, so "undo everything" would be a
 *     promise the code cannot keep.
 *
 * What makes step-by-step safe is that every step can be repeated: deleting
 * rows that are already gone, or emptying a column that is already empty,
 * changes nothing. So the rules are:
 *
 *   1. Every instruction writes exactly ONE line to the audit trail, including
 *      "nothing held for this person". A missing line would mean a step did
 *      not run, and nothing else could show that.
 *   2. A step that fails is written down as "failed" and the run carries on
 *      with the rest.
 *   3. If any step failed, the request goes back to "pending review" with
 *      everything on it unchanged, so it can simply be run again.
 *   4. Only when no step failed is the request closed, as the LAST thing done.
 *      The request and its audit lines are the organisation's record that the
 *      erasure was asked for and carried out, so they are never deleted. (They
 *      used to be: the table walk deleted the request it was working on, the
 *      database deleted its audit lines with it, and the run crashed.)
 *   5. If the audit trail itself cannot be written, the run STOPS: carrying on
 *      would erase things with no record of it. The request is put back to
 *      "pending review" and the caller is told plainly.
 *
 * What this cannot do: it cannot make two runs of the same request at the same
 * moment impossible (the page that calls it claims the request first, which is
 * what prevents that), and it cannot find personal information that no column
 * ties to an account - see the entries marked "retain" for that reason in
 * personal-data-catalogue.php.
 *
 * AN OPEN SESSION IS ENDED ON THE PERSON'S NEXT REQUEST. The erasure deletes
 * everything a person could sign in WITH (password, linked accounts,
 * passkeys, trusted devices, reset tokens, the calendar-feed key), so nobody
 * can sign in as them again, and it switches the account off.
 * Portal\Core\Auth::ensureSession() looks the account up on every request
 * that carries a signed-in session, and ends the session of an account that
 * is switched off (roll-out package B2a, 12 October 2026). So a device they
 * were signed in on is signed out the next time it asks for anything.
 * WHAT THIS CLASS STILL CANNOT DO: reach that device. The portal keeps
 * sessions as PHP's own files, not in a table this class can read, so a page
 * already open stays on the screen until they click again, and the session's
 * stored file is deleted then, not when the erasure runs.
 * (This paragraph used to begin "IT DOES NOT END AN OPEN SESSION". That was
 * true until the change to Auth: found by the independent check of
 * 12 October 2026, fixed the same day. tools/access-pages-selftest.php,
 * part K3, erases a signed-in person through the real pages and proves it.)
 *
 * OTHER PEOPLE'S RECORDS ARE NEVER DELETED (roll-out package A2a, Salem874's
 * decision of 11 October 2026)
 * -------------------------------------------------------------------
 * A record is deleted only when it is ABOUT the person being erased. A record
 * they merely worked on - a visitor they followed up, a task or a rota slot
 * given to them, a note they wrote, a payment they entered - is somebody
 * else's, or the organisation's. It is kept, and only their account number is
 * taken off it. Until that decision, erasing a follow-up worker deleted every
 * visitor, salvation card, task and rota slot assigned to them.
 *
 * The rule is enforced in LINK_COLUMNS and ACTOR_COLUMNS below, not left to
 * each instruction: a "delete" matched on a column that says the person acted
 * on a record is refused by construction.
 *
 * GIVING RECORDS KEEP THE DONOR'S NAME FOR A SET TIME (roll-out package A2b,
 * Salem874's decisions of 11 October 2026)
 * -------------------------------------------------------------------
 * Tax and accounting law makes most organisations keep some giving records
 * WITH the donor's name for a number of years. So an erasure keeps the name
 * and home address, in `tblGivingKeptDonors`, for the gifts the person's
 * organisation has chosen to keep identified, and takes the name off every
 * other gift at once. The account itself is still emptied. When the
 * organisation's "keep until" date has passed, the retention job calls
 * clearKeptGivingIdentity(), which removes the name, the address, the link
 * and the kept statement files together, and adds a line to this erasure's
 * audit trail. See keepGivingRecords() and Portal\Core\GivingRetention.
 *
 * NOTHING IS CLEARED before an administrator has confirmed the number of
 * years, and nothing while a hold is on. The numbers of years are the
 * portal's SUGGESTIONS from research, never legal fact; no line written here
 * says otherwise.
 *
 * @package   Portal\Core
 * @author    MWBM Partners Ltd (t/a MWservices)
 * @copyright 2026-present MWBM Partners Ltd (t/a MWservices)
 * @license   All Rights Reserved
 * @version   1.3.0
 * @link      https://github.com/MWBMPartners/webMS-Intra/issues/235
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/510
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/535
 * @link      https://github.com/MWBMPartners/WebMS-Intra/issues/574
 * -----------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace Portal\Core;

class GdprEraser
{
    public const TOMBSTONE_NAME  = '[Deleted User]';
    public const TOMBSTONE_EMAIL = 'deleted-{rid}@example.invalid';

    /**
     * Catalogue of tables touched by erasure, with the per-table action.
     * Adding a new PII-bearing table? Append it here.
     *
     * Schema entry shape:
     *   ['table' => string, 'userCol' => string, 'action' => 'delete'|'anonymise'|'retain',
     *    'nullCols' => string[]?, 'reason' => string?, 'sqlSets' => string[]?]
     *
     * `sqlSets` (anonymise only) is a list of extra `column = expression`
     * pieces added to the UPDATE, for a change that is not "empty a column":
     * cancelling a rota swap request that was still waiting, for example. Each
     * piece is FIXED TEXT WRITTEN IN THIS FILE. It is put into the statement
     * as it stands, so it must never be built from anything a person typed or
     * anything read from the database.
     *
     * `userCol` is the column matched against the person's account number. It
     * is an empty string ONLY on a 'retain' entry for a table that no column
     * ties to an account: the record is kept and the audit trail says so,
     * without pretending to have looked for the person in it.
     *
     * A fourth action, 'refuse', is never written by hand. The derived route
     * produces it when the written list asks for something this class will
     * not do (see fromPersonalDataCatalogue()), so that the fault shows up in
     * the audit trail and stops the request being closed, instead of the
     * table being passed over in silence.
     *
     * (This used to list a `cascade-only` action. Nothing ever used it, and
     * processEntry() would have refused it as unrecognised.)
     *
     * @return array<int, array<string, mixed>>
     */
    public static function catalogue(): array
    {
        // 📋 The entries written by hand, below, say HOW to erase a particular
        //    table - which column links a row to a person, and what to do with
        //    it. They are kept because several need special handling that no
        //    general rule could work out.
        $handWritten = [
            // Direct user-row anonymisation last; do dependents first.
            // NOTE: per-user event check-ins live in `tblEventAttendance`
            // (migration 116, multi-day attendance grid) — there is no
            // `tblAttendanceCheckIns` table. `tblAttendanceSessions` /
            // `tblAttendanceCounts` are aggregate headcounts by service
            // type with no per-user column, so nothing to catalogue there.
            // 📝 `notes` ADDED 2 November 2026 (#635). `userID` here is a SUBJECT
            //    column, so this instruction matches only rows that say the erased
            //    person was present: the note on such a row is a note about them,
            //    which the owner's rule of 1 November 2026 puts on the empty side.
            //    It must NOT go on the `markedByID` instruction further down - that
            //    one matches the coordinator who ticked the cell, and emptying there
            //    would wipe OTHER members' notes. Nothing in the portal writes the
            //    column today (both writers are INSERT IGNOREs in
            //    calendar/event-attendance-mark.php and neither names it), so this is
            //    a correct instruction for an import or a future page rather than a
            //    live leak. `walkinName` on this table is a hand-typed name that no
            //    catalogue entry names at all - #706.
            ['table' => 'tblEventAttendance',  'userCol' => 'userID',       'action' => 'anonymise', 'nullCols' => ['notes'], 'reason' => 'the attendance record is kept for the organisation\'s totals; your account number is removed from it, and so is any note about you on it'],
            // Expense claims live in `tblExpenseClaims`.`userID` — there is
            // no `tblExpenseClaim` (singular) table or `submittedByID` column.
            //
            // 🧾 THE CLAIMANT'S IDENTITY STAYS WITH THE CLAIM, AND THAT IS NOW
            //    A DECISION (#492 part 4, the owner, 3 November 2026). It used
            //    to be an accident of the schema, which is a different thing
            //    and a worse one: `userID` is `INT NOT NULL` here, so nobody
            //    had to decide anything, and a reader could not tell whether
            //    the position had been thought about. The owner chose to keep
            //    it: an expense claim is a financial record kept for six years
            //    because HMRC requires it, and a claim that cannot say who was
            //    paid is of little use as one. No schema change.
            //
            //    BE EXACT ABOUT WHAT THE CODE DOES, because the decision and
            //    the mechanism are not the same thing and saying "we keep it"
            //    would read as "we do not try". This instruction says
            //    `anonymise`, so the run DOES attempt to empty the column, the
            //    database REFUSES it, and the step is recorded in the sealed
            //    trail as a `skip` whose words are "nothing could be emptied:
            //    the database does not allow userID to be empty…" (measured on
            //    MySQL 8.0.36, 3 November 2026). It is also the one entry in
            //    `KNOWN_LEFT_IN_PLACE` in `tools/gdpr-eraser-selftest.php`.
            //    Nothing was changed to make the words match the decision,
            //    because an honest record of a failed attempt is worth more
            //    than a tidy one — and if the column is ever made emptiable,
            //    the decision above is what must be reconsidered first.
            //
            //    The account row itself is emptied at the end of the run, so
            //    the claim points at an account with no name on it. The NUMBER
            //    remains, which is why this is a retention decision and not a
            //    no-op - and since #703 that is NOT enough to stop the claim
            //    naming the person (D-113): if they made pastoral visits, opened
            //    care cases, recorded DBS checks or checked children in or out,
            //    those records keep their NAME beside the same number on
            //    purpose (D-016, D-110, D-111), so anyone who can read the
            //    database or a backup can match the claim back to them.
            ['table' => 'tblExpenseClaims',    'userCol' => 'userID',       'action' => 'anonymise', 'nullCols' => [], 'reason' => 'an expense claim is a financial record kept for six years because HMRC requires it, and the claimant is deliberately kept with it (the owner, 3 November 2026): a claim that cannot say who was paid is of little use as one. The database also will not allow this column to be empty, so the attempt fails and the trail records that. Your account is emptied, but the number on the claim can still be matched back to you through any record that keeps your name beside it - a pastoral, safeguarding or check-in record you made, or a giving record kept for tax (D-113)'],
            // 🧾 KEPT, since roll-out package A2b (Salem874, 11 October 2026).
            //    This line said 'anonymise' until then: every gift lost its
            //    donor at once. A gift given before the erasure but not yet
            //    claimed then dropped out of the organisation's next tax
            //    claim, because the claim matches a gift to its declaration
            //    by account number (Giving::buildHmrcCsv()), and nothing
            //    reported it.
            //
            //    By the time the walk reaches this line, keepGivingRecords()
            //    has already run: the gifts that do NOT keep the donor's name
            //    have lost their account number, so the only gifts this line
            //    can still find are the kept ones. It changes nothing; it
            //    writes down that they are kept. The retention job removes
            //    the number later (clearKeptGivingIdentity()).
            //
            //    It also said "UK HMRC requires 6-year retention", which was
            //    one country's rule stated as fact about every customer.
            ['table' => 'tblGivingEntry',       'userCol' => 'donorID',      'action' => 'retain', 'nullCols' => [], 'reason' => 'these gifts keep the donor\'s name and address for tax reasons until the organisation\'s keep-until date; see the "GivingRecords" line of this report for the date and how it was worked out. Every other gift of this person\'s has already lost their name'],
            // ✉️ A counted envelope. KEPT in the walk, like a gift, because the
            //    giving-records step has already dealt with every envelope by
            //    the time the walk gets here (unnameCountEnvelopes()): it
            //    takes the giver off all of them EXCEPT one in a count that
            //    is not yet closed whose gift, when the count is closed, will
            //    be a gift that keeps the donor's name.
            //
            //    This line first said 'anonymise' for every envelope. The
            //    independent check of 12 October 2026 pointed out what that
            //    did: closing the count afterwards made a gift with NO donor
            //    from it, so that gift dropped out of the organisation's tax
            //    claim although the same donor's other gifts were kept.
            //
            //    What it cannot do: find an envelope that names the person
            //    ONLY by a typed name (`giverName`), with no account number.
            ['table' => 'tblCountEnvelopes',    'userCol' => 'giverID',      'action' => 'retain', 'nullCols' => [], 'reason' => 'an envelope in an offering count that is not yet closed, whose gift will keep the donor\'s name for tax reasons when the count is closed; see the "CountEnvelopes" line of this report. Every other envelope of this person\'s has already lost its giver'],
            ['table' => 'tblPayment',           'userCol' => 'userID',       'action' => 'anonymise', 'nullCols' => [], 'reason' => 'Payment processor reconciliation requires retention'],
            // 🙏 #715, the owner's decision of 3 November 2026: the free text goes
            //    too. `subject` and `body` are what somebody asked to be prayed
            //    for IN THEIR OWN WORDS — often the most sensitive thing they
            //    ever typed into the portal — and `partnerNote` is a prayer
            //    partner's note ABOUT them. The row keeps its value without
            //    them: the request still shows that one was made, moderated and
            //    answered.
            //
            //    The half-measure before this was the hard part to defend: the
            //    portal already emptied their name, e-mail and address from the
            //    very same row and left what they had said.
            //
            //    ⚠️ MATCHED ON `submitterID` AND NOTHING ELSE. The two other
            //       instructions for this table (moderator, assignee) empty no
            //       text, because emptying on those would destroy SOMEBODY
            //       ELSE'S request because the person who moderated it left —
            //       #709's lesson, which is about this exact shape.
            ['table' => 'tblPrayerRequests',    'userCol' => 'submitterID',  'action' => 'anonymise', 'nullCols' => ['submitterName','submitterEmail','submitterIP','subject','body','partnerNote'], 'reason' => 'the request is kept as a record that one was made and answered; the person\'s name, address and their own words are emptied, and so is a partner\'s note about them (#715)'],
            ['table' => 'tblAnnouncements',    'userCol' => 'createdByID',  'action' => 'anonymise', 'nullCols' => [], 'reason' => 'authorship attribution detached'],
            ['table' => 'tblEvents',           'userCol' => 'createdByID',  'action' => 'anonymise', 'nullCols' => [], 'reason' => 'authorship attribution detached'],
            ['table' => 'tblRecording',        'userCol' => 'uploadedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'authorship attribution detached'],
            // #535 — a recording names TWO people: who uploaded it and who
            // presented it. Until 11 October 2026 only the line above
            // existed, so somebody who had preached and then asked to be
            // forgotten stayed linked to every recording of them. One entry
            // per column, the tblAssetStocktakes shape further down: each
            // empties its own column wherever it names this person, so a
            // recording uploaded by somebody else is still found.
            // What this does NOT do: `presenterText` is a name typed by hand
            // and may still spell the person's name. Nothing ties it to an
            // account, so it cannot be found here (#492).
            ['table' => 'tblRecording',        'userCol' => 'presenterID',  'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the recording is the organisation\'s and stays; who presented it is detached'],

            // 📝 Forms Builder (#153) — a response's answersJson is arbitrary
            // free-text and may contain any PII the form asked for; hard DELETE is
            // the only default-safe action (no per-column blanking can know which
            // answers are personal). Public (anonymous) responses carry no
            // submitterID at all, so they are outside this catalogue entry's
            // reach by design — see FormEngine's file header + help/forms.php's
            // "Privacy Note" section.
            ['table' => 'tblFormResponses',    'userCol' => 'submitterID',  'action' => 'delete'],

            // Sessions / tokens / personal devices — hard delete.
            // NOTE: PHP's own session store is file-based, not a DB table
            // (there never was a `tblSessions` row to erase).
            ['table' => 'tblTotpBackupCodes',  'userCol' => 'userID', 'action' => 'delete'],
            // 🛟 THE HOLDING TABLE FOR ROWS A RESTORE COULD NOT PUT BACK
            //    (#694, migration 233). A whole-database restore from an
            //    old-form snapshot keeps the rows a cascade was about to take,
            //    so an administrator can put them back — and one of the two
            //    tables it keeps rows from is tblTotpBackupCodes, whose rows
            //    carry a hash of somebody's single-use sign-in code.
            //
            //    So the holding table is a SECOND COPY of that material,
            //    outside the table the line above erases. Deleting by userID
            //    here is what stops an erased person's codes surviving in it.
            //    This was the condition of holding them at all (the owner was
            //    told as much when they chose to keep both kinds on
            //    31 October 2026), and it is why this table must NEVER be
            //    added to $leftBehindOnPurpose in
            //    tools/gdpr-coverage-selftest.php.
            //
            //    `delete`, not `anonymise`: a kept row with its person taken
            //    out could not be put back anywhere and tells nobody anything.
            //    A tblSettings row held here has a NULL userID and is left
            //    alone, which is right — it belongs to an organisation, not a
            //    person.
            ['table' => 'tblRestoreHeldRows',  'userCol' => 'userID', 'action' => 'delete'],
            // Correct case: `tblWebAuthnCredentials` (capital A) — MySQL on
            // Linux is case-sensitive for table names, so the previous
            // `tblWebauthnCredentials` spelling never matched and passkeys
            // were never deleted.
            ['table' => 'tblWebAuthnCredentials','userCol' => 'userID', 'action' => 'delete'],
            // Auth-residue tables (verified against data-export.php's export
            // list, which already used the correct names). `tblUsers` is
            // anonymised in place, never deleted, so no FK CASCADE ever
            // sweeps these up — without an explicit entry each survives its
            // "erased" owner's credentials/SSO links/trusted devices/reset
            // tokens indefinitely.
            ['table' => 'tblLocalAccounts',    'userCol' => 'userID', 'action' => 'delete'],
            ['table' => 'tblLinkedAccounts',   'userCol' => 'userID', 'action' => 'delete'],
            ['table' => 'tblTrustedDevices',   'userCol' => 'userID', 'action' => 'delete'],
            ['table' => 'tblRememberedSignIn', 'userCol' => 'userID', 'action' => 'delete'],
            ['table' => 'tblPasswordResets',   'userCol' => 'userID', 'action' => 'delete'],
            ['table' => 'tblUserSites',        'userCol' => 'userID', 'action' => 'delete'],
            ['table' => 'tblUserRoles',        'userCol' => 'userID', 'action' => 'delete'],
            // Roles the portal handed out (or would hand out, in preview) from Microsoft sign-in groups: a note about the holder, so it goes with them.
            ['table' => 'tblSsoGroupRoleGrant', 'userCol' => 'userID', 'action' => 'delete'],
            // The portal's note that this account was matched to the company's Microsoft people list: about the person, so it goes with them.
            ['table' => 'tblDirectorySyncPerson', 'userCol' => 'userID', 'action' => 'delete'],
            // A mapping an administrator wrote stays; only who wrote it is detached.
            ['table' => 'tblSsoGroupRoleMap',  'userCol' => 'createdByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the mapping is the organisation\'s own rule, not about the person who wrote it; who wrote it is detached'],
            // #516 — a role holding names WHO GRANTED IT (grantedByID) as
            // well as who holds it. The row above already removes every
            // holding belonging to the erased person; this second entry
            // handles the DIFFERENT case — a holding that belongs to
            // SOMEBODY ELSE, which this person happened to grant. That
            // holding stays (it is about the holder, not the granter);
            // only the "who granted it" attribution is detached.
            ['table' => 'tblUserRoles',        'userCol' => 'grantedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the holding stays (it is about the holder, not the granter); who granted it is detached'],
            // #1240 — a page of Settings handed to the person by name. The
            // same pair of cases as the two tblUserRoles entries above: their
            // own grants go; a grant they made to somebody else stays, without
            // their name on it.
            ['table' => 'tblCapabilityUserGrant', 'userCol' => 'userID', 'action' => 'delete'],
            ['table' => 'tblNoticeboardManagers', 'userCol' => 'userID', 'action' => 'delete'],
            ['table' => 'tblNoticeboardManagers', 'userCol' => 'grantedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the naming stays (it is about the person it was given to); who named them is detached'],
            ['table' => 'tblNoticeboards', 'userCol' => 'createdByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the board is the organisation\'s; only who made it is detached'],
            ['table' => 'tblNoticeboards', 'userCol' => 'updatedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the board is the organisation\'s; only who last changed it is detached'],
            ['table' => 'tblNoticeboardPosters', 'userCol' => 'createdByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the notice is the organisation\'s own work; only who made it is detached'],
            ['table' => 'tblNoticeboardPosters', 'userCol' => 'updatedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the notice is the organisation\'s own work; only who last changed it is detached'],
            ['table' => 'tblNoticeboardPosters', 'userCol' => 'suggestedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'an APPROVED notice is the organisation\'s own; only who suggested it is detached (a notice nobody approved is deleted by its own step)'],
            ['table' => 'tblCapabilityUserGrant', 'userCol' => 'grantedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the grant stays (it is about the person it was given to); who gave it is detached'],
            // #516 — a role key parked in the pen, waiting for a global
            // administrator to place it. About the person themselves, so
            // it is removed outright, the same as the holding it was
            // copied from would have been.
            ['table' => 'tblUserRolesUnplaced', 'userCol' => 'userID', 'action' => 'delete'],
            // #517 — user-group and department memberships, the same shape as
            // the two tblUserRoles entries above. The person's OWN
            // memberships go (flags included). A membership that belongs to
            // SOMEBODY ELSE, which this person happened to add, stays — it is
            // about the member, not whoever added them — and only the "who
            // added it" number (addedByID) is detached. The tblUserSites
            // delete above already removes the person's own rows through the
            // composite foreign keys; the explicit entries stay so the audit
            // trail says what happened (the #516 reasoning).
            ['table' => 'tblUserGroups',       'userCol' => 'userID', 'action' => 'delete'],
            ['table' => 'tblUserGroups',       'userCol' => 'addedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the membership stays (it is about the member, not who added them); who added it is detached'],
            ['table' => 'tblUserDepts',        'userCol' => 'userID', 'action' => 'delete'],
            ['table' => 'tblUserDepts',        'userCol' => 'addedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the membership stays (it is about the member, not who added them); who added it is detached'],
            // #517 — group and department memberships parked by migration 203,
            // waiting for a global administrator to place them. About the
            // person themselves, so removed outright.
            ['table' => 'tblUserGroupsUnplaced', 'userCol' => 'userID', 'action' => 'delete'],
            ['table' => 'tblUserDeptsUnplaced',  'userCol' => 'userID', 'action' => 'delete'],
            // #514 part P1 — the lists of who may see an outside calendar's
            // events (and, later, one date or a rule). A row naming THIS
            // person goes. The account row itself is emptied rather than
            // deleted (the tblUsers step at the end), so the table's own
            // "delete with the account" foreign key never fires, and this
            // explicit entry is what actually removes it. A row somebody
            // ELSE is on, which this person happened to add, stays, and only
            // the "who added it" number is detached — the tblUserGroups shape
            // above.
            ['table' => 'tblExternalAudienceMembers', 'userCol' => 'userID', 'action' => 'delete'],
            ['table' => 'tblExternalAudienceMembers', 'userCol' => 'createdByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the entry stays (it is about the person named on it, or about a group); who added it is detached'],
            // #514 part P7 — choices, rules and approval rows for outside
            // calendars. Each is the organisation's setting or decision, so
            // the row stays and only the person's number is detached.
            //
            // TWO entries each for the choice and rule tables, one per
            // column, on purpose: an instruction matches rows on ONE column,
            // so with a single one a choice somebody else created and this
            // person last changed would keep their number. Each entry here
            // empties its own column wherever it names this person. (When
            // this was written the derived route built one instruction per
            // table and had exactly that fault, #492; since 11 October 2026
            // it builds one per column too.)
            //
            // The approvals entry was written because `decidedByID` was not
            // then one of the names the derived route recognised, so without
            // it the table was skipped altogether — the `triggeredByID` trap
            // part P6 found. #535 added both names to LINK_COLUMNS on
            // 11 October 2026, so the derived route would now reach it too;
            // the line stays because a hand-written entry wins, and removing
            // it would change nothing but the wording of the audit line.
            ['table' => 'tblExternalEventChoices',   'userCol' => 'createdByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the choice is the organisation\'s setting and stays; who made it is detached'],
            ['table' => 'tblExternalEventChoices',   'userCol' => 'updatedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the choice is the organisation\'s setting and stays; who last changed it is detached'],
            ['table' => 'tblExternalFeedRules',      'userCol' => 'createdByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the rule is the organisation\'s setting and stays; who made it is detached'],
            ['table' => 'tblExternalFeedRules',      'userCol' => 'updatedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the rule is the organisation\'s setting and stays; who last changed it is detached'],
            ['table' => 'tblExternalEventApprovals', 'userCol' => 'decidedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the decision is the organisation\'s history and stays; who approved or declined is detached'],
            ['table' => 'tblUserSmsPreference','userCol' => 'userID', 'action' => 'delete'],
            ['table' => 'tblNewsletterSubscription','userCol' => 'userID', 'action' => 'delete'],
            ['table' => 'tblPaymentMethod',    'userCol' => 'userID', 'action' => 'delete'],
            // 🔒 KEPT, on Salem874's decision of 11 October 2026 (roll-out
            //    decision 8). This line said 'delete' until then, so a donor
            //    asking to be forgotten destroyed the organisation's evidence
            //    for tax it had already reclaimed on their gifts.
            //
            //    Not one column of a declaration changes at erasure. HOW LONG
            //    it is kept is the organisation's own setting (roll-out
            //    package A2b): this comment and the reason below used to say
            //    "six years" and name the United Kingdom's tax office, as if
            //    that were true of every customer, and noted that there was
            //    no timer and that the donor's NAME was kept nowhere. Both
            //    are put right: the name and address are kept in
            //    `tblGivingKeptDonors`, and the retention job empties the
            //    address, postcode, signature and notes here when the
            //    keep-until date has passed (clearKeptGivingIdentity()).
            //
            //    What that later step does NOT do: empty `donorID`. The
            //    database does not allow it to be empty on this table, so the
            //    row goes on pointing at an account with no name on it - which
            //    is not anonymous where the person's name is kept beside the
            //    same number elsewhere (D-113, #703).
            ['table' => 'tblGiftAidDeclaration','userCol' => 'donorID', 'action' => 'retain', 'nullCols' => [], 'reason' => 'a tax declaration is the organisation\'s evidence for tax relief claimed on a donor\'s gifts. Kept unchanged, with the donor\'s giving records, until the organisation\'s keep-until date; see the "GivingRecords" line of this report'],
            // The person's own connection to Zoom: their Zoom account's number
            // and the keys that let the portal act as them. Deleted.
            //
            // THE MEETINGS MADE THROUGH IT GO TOO, and that is on purpose
            // (Salem874, 11 October 2026). The database deletes every
            // `tblZoomMeeting` row that used this connection
            // (`fk_zm_account`, ON DELETE CASCADE). Such a meeting is a room
            // in THEIR Zoom account, which the portal can no longer open once
            // the keys are gone. Until this was written down, the written
            // list said meetings were always kept, which was untrue.
            // A meeting they merely created through SOMEBODY ELSE'S
            // connection is kept, and only their number is taken off it.
            ['table' => 'tblZoomAccount',      'userCol' => 'userID', 'action' => 'delete', 'reason' => 'the person\'s own connection to Zoom. The meetings made through it are rooms in their Zoom account and are deleted with it; a meeting they made through somebody else\'s connection is kept'],
            // 🔗 The person's own connection to Microsoft or Google for linking files (migration 337):
            //    which account it is and the encrypted keys that let the portal read their files.
            //    Theirs alone and useless without them, so deleted. The documents they LINKED are
            //    the organisation's and stay (see tblDocuments / tblDocumentLinks in the catalogue):
            //    a link is only an address, and the company decides who may open it.
            ['table' => 'tblFileLinkAccount',  'userCol' => 'userID', 'action' => 'delete', 'reason' => 'the person\'s own connection to Microsoft or Google for linking files: the account it is and the keys that let the portal read their files. Documents they linked stay, as links'],
            // The person's own connection to Microsoft Teams: the same shape as
            // Zoom's above. The links to meetings made through it go with it
            // (`fk_tm_account`, ON DELETE CASCADE): each meeting is in THEIR
            // Microsoft account, which the portal cannot reach once the keys
            // are gone. Every Teams connection is one person's (there is no
            // organisation-wide account), so nothing here reaches anybody else.
            ['table' => 'tblTeamsAccount',     'userCol' => 'userID', 'action' => 'delete', 'reason' => 'the person\'s own connection to Microsoft Teams. The links to meetings made through it are deleted with it, because each meeting is in their own Microsoft account'],
            ['table' => 'tblUserTranslationPref','userCol' => 'userID', 'action' => 'delete'],
            // 🛂 #778: the person's own choices about outside services. Theirs,
            //    and meaningless once they are gone, so deleted.
            ['table' => 'tblUserOutsideServicePref','userCol' => 'userID', 'action' => 'delete'],
            // #322 Web Push — endpoint URL + p256dh/auth keys are device
            // credentials tied to a specific browser install, not history
            // worth retaining once their owner is erased. Hard delete
            // mirrors the tblTrustedDevices/tblLocalAccounts precedent
            // immediately above, not the anonymise-and-keep pattern used
            // for content/authorship tables.
            ['table' => 'tblPushSubscriptions','userCol' => 'userID', 'action' => 'delete'],
            // #303 Phase 2 — discipleship per-user tables: the person's own
            // enrolments and progress, deleted.
            // (This used to say the "who enrolled / marked / revoked"
            // numbers on OTHER people's rows "self-heal" through the
            // database's ON DELETE SET NULL. They never did: that rule only
            // acts when an account ROW is deleted, and an erasure empties
            // the account and keeps the row. Those three columns now have
            // instructions of their own, in the #492 block further down.)
            ['table' => 'tblPathwayEnrolments','userCol' => 'userID', 'action' => 'delete'],
            ['table' => 'tblPathwayProgress',  'userCol' => 'userID', 'action' => 'delete'],
            // Kids ministry — a child profile links to exactly ONE parent
            // (`parentUserID`; no multi-guardian junction table exists), so
            // erasing the parent erases the child's profile (name,
            // allergies, medical notes, pickup names). `tblKidCheckins` has
            // `ON DELETE CASCADE` from `tblKidProfiles`.`childID`, so
            // deleting the profile here also sweeps its check-in history —
            // no separate catalogue entry is needed for `tblKidCheckins`.
            // 🛑 CHANGED 11 September 2026, on the owner's explicit decision.
            //    This used to DELETE the child's record outright.
            //
            //    A parent's right to be forgotten is their own. It is not their
            //    child's, and it is not the right of a second parent or carer
            //    who never agreed to it. A child in current safeguarding
            //    arrangements must not disappear from the register because one
            //    adult closed their account - group leaders and other parents
            //    may still depend on that record existing.
            //
            //    So the parent link is emptied and the child's record stays.
            //    It is still removed on a time limit in the ordinary way.
            //
            //    NOTE: pickupAuthorisedNames is free text and may still name
            //    the departing parent. That is NOT handled here and is tracked
            //    separately - emptying it wholesale would remove every OTHER
            //    authorised adult too, which would be unsafe.
            ['table' => 'tblKidProfiles',      'userCol' => 'parentUserID', 'action' => 'anonymise', 'nullCols' => ['parentUserID']],
            // A child's check-in names TWO helpers: who checked the child in
            // and who checked them out. The check-in is the child's record
            // and stays. One instruction per column (the tblAssetStocktakes
            // shape), so a check-in made by somebody else and checked OUT by
            // this person is still found.
            //
            // The note above ("no separate catalogue entry is needed") was
            // written when the child's profile was deleted and its check-ins
            // went with it. The profile is kept now, so the check-ins are
            // too, and until 11 October 2026 nothing took a helper's number
            // off them. Neither column has a link to the account table, so
            // nothing but these two lines ever would.
            // What this does NOT do: `pickupName` is a name typed by hand and
            // may spell this person's name. Nothing ties it to an account.
            //
            // 🧾 BOTH HELPERS ARE KEPT NOW (#703, the owner's decision D-111,
            //    10 November 2026, extending D-016): who handed a child over,
            //    and to whom, stays answerable after the helper leaves. From
            //    11 October 2026 until #703 these two lines DETACHED the helper
            //    ("anonymise"); D-111 rules that out. Each is a "retain" now,
            //    and the helper's NAME is on the row (`checkedInByName`,
            //    `checkedOutByName`, migration 272), written by
            //    `kids/checkin-do.php` and `kids/checkout.php` from the
            //    helper's own account, because the account itself is still
            //    emptied and its number alone would point at "[Deleted User]".
            //    Nothing in this list empties either name. The account number
            //    stays too, and D-113 says what that costs: through these rows
            //    an erased helper can be re-identified on their other records.
            ['table' => 'tblKidCheckins',      'userCol' => 'checkedInByID',  'action' => 'retain',    'nullCols' => [], 'reason' => 'children you checked in keep your name and your account number as the helper who checked them in, '
                . 'even after your account is erased (decision D-111): who handed a child over must stay answerable. '
                . 'Nothing else about you is on them unless the record is also about you. Through that number, anyone who can read the database or a backup can match your other kept records '
                . '- an expense claim, for instance - back to you (D-113)'],
            ['table' => 'tblKidCheckins',      'userCol' => 'checkedOutByID', 'action' => 'retain',    'nullCols' => [], 'reason' => 'children you checked out keep your name and your account number as the helper who checked them '
                . 'out, even after your account is erased (decision D-111): who handed a child over, and to whom, must '
                . 'stay answerable. Nothing else about you is on them unless the record is also about you. Through that number, anyone who can read the database or a backup can match your other kept records '
                . '- an expense claim, for instance - back to you (D-113)'],

            // #257 Pastoral Care Register. personUserID is the case SUBJECT
            // (the person being cared for) — anonymise rather than delete so
            // pastoral/safeguarding continuity is preserved for the
            // remaining team, matching tblPrayerRequests' "body preserved,
            // PII blanked" convention immediately above. nullCols also blanks
            // personName defensively even though the app never populates it
            // while personUserID is set (see tblCareCase's column comment).
            // openedByID is the STAFF author who logged the case. It was
            // detached until #703, mirroring tblAnnouncements/tblEvents/
            // tblRecording above; since the owner's decision D-110 it is KEPT,
            // with the opener's name on `openedByName` (see its line below).
            //
            // tblCareVisit: a pastoral visit names who MADE it (`visitedByID`,
            // and since migration 272 `visitedByName`) and who its follow-up
            // was given to (`followUpAssignedToID`). The visit and its notes
            // describe the person being cared for, not the visitor, so they
            // stay with the case.
            //
            // 🧾 WHO MADE THE VISIT IS KEPT (#703, the owner's decision D-016,
            //    3 November 2026; it "rules out unlinking the worker"). A
            //    pastoral or safeguarding record that cannot say who carried it
            //    out is worse for the people it protects than one that keeps a
            //    worker's name. So `visitedByID` gets a "retain" instruction,
            //    and nothing anywhere empties `visitedByName`.
            //
            //    THE NAME IS WHAT IS KEPT, NOT JUST THE NUMBER. The worker's own
            //    account row is still emptied by the `tblUsers` step at the
            //    end of this list, so their number on its own would point at
            //    "[Deleted User]". `visitedByName` is written when the visit is
            //    made (`_apps/care/visit-save.php`), so the name survives the
            //    account without depending on any step of the erasure.
            //
            //    D-112 (the owner, 10 November 2026): this holds UNIFORMLY,
            //    including a visit the worker made on their OWN case - their
            //    name stays as the visitor even though that case's notes and
            //    subject are emptied when they are erased. No special case.
            //    Section 19 of `tools/gdpr-eraser-selftest.php` pins it.
            //
            //    D-113 (the owner, 10 November 2026): the account NUMBER stays
            //    beside the name, on purpose, and the portal says so. The cost:
            //    anyone who can read the database or a backup can match that
            //    number to the name here, and so re-identify the erased worker
            //    on every other record that kept their number (an expense
            //    claim, a rate-limit record). The owner declined dropping the
            //    number. Do not "fix" it by emptying the number - that is a NEW
            //    decision, not a tidy-up.
            //
            //    `followUpAssignedToID` is NOT covered by D-016 and is still
            //    detached: being GIVEN a follow-up is not making the visit or
            //    recording a check. (Nothing writes that column today — #708.)
            //
            // 🛑 WHAT THIS USED TO DO, so nobody puts it back.
            //    Until 11 October 2026 `visitedByID` could not be empty, and
            //    a "retain" instruction left the number in place - pointing at
            //    an emptied account, so it told a safeguarding review nothing.
            //    Migration 208 then made the column emptiable and this list
            //    emptied it (11 October to #703), which D-016 rules out. Both
            //    were wrong in opposite ways, and the cure for the first is
            //    the NAME column, not emptying the number. Before 11 October,
            //    the table had no instruction at all, and every erasure's
            //    sealed audit trail said "no column ties a row of this table to
            //    an account", which was untrue.
            //    `tools/gdpr-coverage-selftest.php` (section 23) and section 3b
            //    of `tools/gdpr-eraser-selftest.php` fail if the worker is
            //    unlinked again.
            // tblCareAccessLog is different: a "who viewed this case" audit
            // row attributed to a since-erased viewer carries no independent
            // value once that identity is gone (unlike the visit notes,
            // which describe the CASE SUBJECT, not the viewer), so the rows
            // for this erasure subject are hard-deleted — mirrors the
            // tblAssetOwners/tblAssetKioskPins hard-delete precedent above.
            // Deleting only WHERE viewerID = ? never touches other staff's
            // access-log rows or the case/visit history itself.
            // 🧬 #709: THE NOTES OF A PASTORAL VISIT, reached through the case.
            //
            //    This is the only instruction in the whole list that finds its
            //    rows through another table, and it exists because there is no
            //    honest alternative. A visit's notes describe the person being
            //    cared for. The only account numbers on the row are the worker
            //    who made the visit and the worker its follow-up was given to -
            //    so hanging the notes off either of those, which is the obvious
            //    thing to do, would empty the safeguarding notes of every visit
            //    that worker ever made (other people's records, on a request
            //    that was never theirs) and reach not one note about the person
            //    who asked. The subject is one table up, on
            //    `tblCareCase.personUserID`.
            //
            // 🛑 IT MUST STAY ABOVE THE TWO `tblCareCase` INSTRUCTIONS BELOW.
            //    They empty `personUserID` - the very column this one matches
            //    through. Run after them and this look-up finds nothing, every
            //    note stays, and the trail says "nothing held for this person":
            //    a complete failure that reads exactly like success. The run
            //    refuses rather than allowing that (whyParentLookUpUnsafe())
            //    and
            //    `tools/gdpr-coverage-selftest.php` pins the position, so
            //    moving this line down turns the step red instead of silent.
            //
            //    What it does NOT touch: `visitedByID`, `visitedByName`,
            //    `followUpAssignedToID` (each has its own instruction below, or
            //    is kept on purpose: #703), the date, the
            //    kind of visit, the follow-up date, or `caseID` itself - the
            //    visit stays attached to its case, because a note-less visit on
            //    a known case is a record and a detached one is rubble.
            [
                'table'      => 'tblCareVisit',
                'userCol'    => '',
                'action'     => 'anonymise',
                'nullCols'   => ['notes'],
                'subjectVia' => [
                    'childCol'  => 'caseID',
                    'parent'    => 'tblCareCase',
                    'parentKey' => 'caseID',
                    'personCol' => 'personUserID',
                ],
                'reason'     => 'the note on a pastoral visit describes the person the case is about, so it is '
                    . 'emptied on their own erasure; the visit, its date and its kind stay with the case, and a '
                    . 'visit on somebody else\'s case is untouched',
            ],
            // 🤝 #715, the owner's decision of 3 November 2026: `summary` goes
            //    with `personName`. The split before this was the thing that
            //    could not be justified — #709 carefully empties a visit note
            //    ("Ces says the ward is noisy") while leaving the case summary
            //    ("Ces is in hospital") on the parent row. Both are a third
            //    party's words about the erased person's health or
            //    circumstances. The case, who opened it, when and its status
            //    all stay, so the organisation keeps its record that care was
            //    given.
            ['table' => 'tblCareCase',       'userCol' => 'personUserID', 'action' => 'anonymise', 'nullCols' => ['personName','summary'], 'reason' => 'the case is kept for pastoral and safeguarding continuity; the person\'s name and what the case says about them are emptied, as the visit notes already are (#715)'],
            // 🧾 WHO OPENED THE CASE IS KEPT (#703, the owner's decision D-110,
            //    10 November 2026, extending D-016). Until #703 this line
            //    detached them ("authorship attribution detached"). The name is
            //    `openedByName` (migration 272), written by `care/case-save.php`,
            //    because the opener's own account is still emptied.
            ['table' => 'tblCareCase',       'userCol' => 'openedByID',   'action' => 'retain',    'nullCols' => [], 'reason' => 'pastoral care cases you opened keep your name and your account number as the person who opened '
                . 'them, even after your account is erased (decision D-110): a pastoral record must still say who opened '
                . 'it. Nothing else about you is on them unless the record is also about you. Through that number, anyone who can read the database or a backup can match your other kept records '
                . '- an expense claim, for instance - back to you (D-113)'],

            // 🚪 Room bookings (#715, the owner's decision of 3 November 2026).
            //    `purpose` is the person's own stated reason for wanting the
            //    room and `declineReason` is somebody else's note about why
            //    they were refused. Both go when the person who BOOKED it is
            //    erased; the booking itself stays, so the room's history is
            //    intact.
            //
            //    ✅ THE TEXT IS EMPTIED NOW (#723, the owner, 3 November 2026).
            //       It was not, until that decision, and the reason was a guard
            //       rather than an oversight: `bookedByID` was in BOTH
            //       `LINK_COLUMNS` and `ACTOR_COLUMNS`, and the coverage test
            //       refuses `nullCols` on an actor column — emptying a column
            //       on an actor-matched instruction is a blanket `= NULL` over
            //       every matched row, which is how one person's request
            //       destroys a third party's details. That guard exists because
            //       seven tables were once set to delete a whole row on such a
            //       column, so it was NOT weakened to get this.
            //
            //       What changed is the CLASSIFICATION, which was wrong: a
            //       booking is made BY the person it is about, so every row
            //       `bookedByID` matches is the booker's own. `bookedByID` has
            //       left `ACTOR_COLUMNS` and stayed in `LINK_COLUMNS`.
            //       `approvedByID` STAYS an actor column, and that pair is
            //       exactly why the two lists exist: emptying text on an
            //       approver's number would wipe the purpose of every booking
            //       they ever approved.
            //
            //       Rejected, so nobody re-opens it: a separate "who it is for"
            //       column. It models reality better — a booking can be made on
            //       somebody else's behalf — but it is a schema change plus
            //       every writer and reader, and nothing writes a booking for
            //       anybody but its maker.
            //
            //       BOTH LINK COLUMNS ARE WRITTEN OUT HERE ON PURPOSE:
            //       registering a table in this hand-written list makes
            //       `fromPersonalDataCatalogue()` SKIP IT ENTIRELY, so leaving
            //       `approvedByID` to the deriver would silently drop it.
            //
            //    ⚠️ `declineReason` IS NAMED IN `nullCols` AND CAN NEVER MATCH,
            //       because nothing writes it: the decline branch of
            //       `_apps/resources/action.php` sets only status, approvedByID
            //       and approvedAt, and there is no form field for it. The
            //       limit is recorded rather than the column dropped (the
            //       #708 precedent), so that a decline reason stored in future
            //       is already reached. The booker's own `notes` are KEPT by
            //       the owner's decision of 3 November 2026, recorded in the
            //       catalogue's `notEmptiedHere` (#723) - and marked
            //       `needsReview` there (#724), so the person handling a
            //       request decides line by line whether to empty them. The
            //       reason below says exactly that, and NOT "they stay"
            //       (#926 round 2: the first rewording promised the notes
            //       would stay, which a Data Controller's decision can undo).
            //
            //    🧑 THE `reason` BELOW IS READ BY MEMBERS (#926): Request
            //       erasure and My data print it beside the row, as the
            //       explanation of what will happen to their booking. Until
            //       #926 this note sat inside it, so a member was shown "CAN
            //       NEVER MATCH … resources/action.php …" - true, and
            //       meaningless to the person reading it. Developer notes go
            //       in this comment; the reason says what happens to the
            //       member's record, in their words. Section B of
            //       tools/erasure-pages-selftest.php pins the rendered row.
            ['table' => 'tblResourceBooking', 'userCol' => 'bookedByID',   'action' => 'anonymise', 'nullCols' => ['purpose', 'declineReason'], 'reason' => 'the booking is kept so the room\'s history is intact; who booked it is detached, and so is their stated reason for wanting the room. Any notes typed on the booking are kept unless the person handling your request decides they should be removed'],
            ['table' => 'tblResourceBooking', 'userCol' => 'approvedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'somebody else\'s booking stays; who approved it is detached'],
            // 🧾 #703, D-016: KEPT, number and name. See the long note above
            //    the #709 instruction. The reason is the sentence a worker
            //    reads on "Request data erasure", so it says plainly what
            //    they cannot expect.
            ['table' => 'tblCareVisit',      'userCol' => 'visitedByID',          'action' => 'retain',    'nullCols' => [], 'reason' => 'pastoral visits you made keep your name and your account number as the person who made them, '
                . 'even after your account is erased (decision D-016): a pastoral or safeguarding record must still say '
                . 'who carried it out. Nothing else about you is on them unless the record is also about you. Through that number, anyone who can read the database or a backup can match your other kept records '
                . '- an expense claim, for instance - back to you (D-113)'],
            ['table' => 'tblCareVisit',      'userCol' => 'followUpAssignedToID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the pastoral visit and its notes are kept with the case; who its follow-up was given to is detached'],
            ['table' => 'tblCareAccessLog',  'userCol' => 'viewerID',     'action' => 'delete'],

            // 🛡️ DBS (safeguarding) checks, #703 and the owner's decision
            //    D-016. Until #703 this table was left to the derived route,
            //    which kept the check (`userID`, the person it is about) and
            //    DETACHED who recorded it (`recordedByID`), because every
            //    "acted on it" column on a kept table gets an "empty it"
            //    instruction there. D-016 keeps the name of whoever recorded a
            //    safeguarding check, so the table is written out here instead.
            //
            //    BOTH INSTRUCTIONS ARE WRITTEN OUT ON PURPOSE: a table named in
            //    this hand-written list is SKIPPED ENTIRELY by
            //    `fromPersonalDataCatalogue()`, so leaving the person's own
            //    checks to the deriver would silently drop their "keep" line
            //    (the `tblResourceBooking` note above says the same).
            //
            //    The recorder's NAME is `recordedByName`, written when the
            //    check is recorded (`_apps/admin/safeguarding/dbs-save.php`),
            //    because the recorder's own account is emptied by the
            //    `tblUsers` step and their number alone would point at
            //    "[Deleted User]". Nothing in this list empties it.
            ['table' => 'tblDbsChecks',      'userCol' => 'userID',       'action' => 'retain',    'nullCols' => [], 'reason' => 'Safeguarding record. Kept and flagged, never quietly removed (how long it is kept: as required by safeguarding policy)'],
            ['table' => 'tblDbsChecks',      'userCol' => 'recordedByID', 'action' => 'retain',    'nullCols' => [], 'reason' => 'DBS checks you recorded keep your name and your account number as the person who recorded them, '
                . 'even after your account is erased (decision D-016): a safeguarding check must still say who carried it '
                . 'out. Nothing else about you is on them unless the record is also about you. Through that number, anyone who can read the database or a backup can match your other kept records '
                . '- an expense claim, for instance - back to you (D-113)'],

            // #393 Asset Tracker. tblAssetFoundReports is deliberately
            // NOT catalogued here — it's filled by the public, anonymous
            // "I found this" form (reporterName/reporterContact are free
            // text, never tied to a portal userID), so there is no
            // per-user column to match against for an erasure request —
            // same reasoning as the tblAttendanceSessions/Counts note at
            // the top of this method. tblAssetOwners IS a hard delete
            // (not anonymise) because an ownership row with its userID
            // nulled is meaningless — an "owner" row that owns nothing is
            // just clutter, unlike e.g. an authorship attribution which
            // stays useful once detached.
            ['table' => 'tblAssetOwners',               'userCol' => 'userID',               'action' => 'delete'],
            // 📞 THE BORROWER'S OWN CONTACT DETAILS ARE EMPTIED NOW (#492
            //    part 2, the owner, 3 November 2026). They were not, until
            //    that decision, and the reason was a guard rather than an
            //    oversight.
            //
            //    WHAT IS REALLY THERE. The loan form's "Contact details
            //    (optional)" box is shown whichever kind of borrower is
            //    chosen — only the three PICKERS are hidden by
            //    `assets/loan.php` — and `AssetRegister::createLoanRequest()`
            //    stores whatever is in it regardless of `counterpartyType`.
            //    So on a loan whose borrower IS an account holder, that box
            //    routinely holds that MEMBER's own telephone number or e-mail
            //    address, and an erasure used to empty the account number
            //    while leaving their telephone number on the row beside it.
            //
            //    WHAT CHANGED IS THE CLASSIFICATION, NOT THE GUARD.
            //    `counterpartyUserID` was in `ACTOR_COLUMNS`, and
            //    `processEntry()` empties a non-account column in `nullCols`
            //    with a plain `= NULL` on EVERY row the instruction matched —
            //    so `tools/gdpr-coverage-selftest.php` refuses that pairing
            //    outright, and it is right to: text emptied on an ACTOR's
            //    number is a third party's data destroyed on a request that
            //    was never theirs. The previous builder tried adding the
            //    column to `nullCols` and that gate caught it. The guard was
            //    NOT weakened to get this. Instead `counterpartyUserID` has
            //    left `ACTOR_COLUMNS` and stayed in `LINK_COLUMNS`, because a
            //    loan's counterparty is the person the loan is ABOUT — the
            //    borrower or the lender — and every row it matches is theirs.
            //    `approvedByID` and `requestedByID` STAY actor columns, and
            //    that pair is exactly why the two lists exist.
            //
            //    `counterpartyName` IS NAMED BELOW AND CAN NEVER MATCH, which
            //    is recorded rather than hidden (#708's precedent, and #723's
            //    `declineReason` three days earlier). It is the free-text name
            //    of a borrower who has no account, and
            //    `createLoanRequest()`'s own switch fills exactly ONE of
            //    `counterpartyUserID` / `counterpartyOrgID` /
            //    `counterpartyName` per loan, so a row this instruction finds
            //    always has that name empty already. `cascadeKitCheckout()`
            //    copies the pair from the parent loan together, so it keeps
            //    that exclusivity. Naming it costs nothing and means a future
            //    writer that filled both would already be reached.
            //
            //    🧑 That note lived in the `reason` below until #926, which a
            //       member reads on Request erasure and My data beside their
            //       loan. It stays here, where a reviewer reads it; the reason
            //       says only what happens to the member's record.
            ['table' => 'tblAssetLoans',                'userCol' => 'counterpartyUserID',   'action' => 'anonymise', 'nullCols' => ['counterpartyName', 'counterpartyContact'], 'reason' => 'the loan is kept so the asset\'s custody chain is intact — which item went out, when, and when it came back; who borrowed or lent it is detached, and so are the contact details typed about them'],
            ['table' => 'tblAssetLicenseAssignments',   'userCol' => 'userID',               'action' => 'anonymise', 'nullCols' => [], 'reason' => 'seat-assignment history retained for licence compliance; assignee identity detached'],
            // 🌐 #938 (D-164): the scrambled network address on the person's
            //    own asset changes is emptied too. It used to stay, and the
            //    reason said so truthfully (#703 round 8): it is salted with
            //    this installation's key, so whoever holds the key can match
            //    it against an address. An "acted on it" column cannot
            //    normally carry `nullCols` (the coverage test refuses it);
            //    this column is on ACTOR_OWN_REQUEST_COLUMNS, which says why
            //    it is the actor's own and nobody else's.
            ['table' => 'tblAssetAudit',                'userCol' => 'actorUserID',          'action' => 'anonymise', 'nullCols' => ['ipHash'], 'reason' => 'changes you made to equipment records: the equipment\'s change history is kept for ever (the owner\'s decision D-116). Your account number and the scrambled form of the network address each change came from are removed from these entries; what each entry recorded is kept as written, so it can still mention you'],
            // #404 Phase 2 Pass 2 (#410). tblAssetScanLog rows are retained
            // for scan-volume analytics (item.php's sparkbar) even after
            // the scanning user is erased — only the actor attribution is
            // detached, mirroring tblAssetAudit immediately above.
            // 🌐 #1065 (D-178): this used to say there was "no separate PII
            //    column here to null out", because ipHash and userAgentHash
            //    are salted hashes rather than the raw values. A salted hash
            //    is still the person's: this installation's key matches it
            //    against any address or browser it is given. So both are
            //    emptied on the person's own scans now, on the same
            //    ACTOR_OWN_REQUEST_COLUMNS ground as tblAssetAudit above. A
            //    public scan made without signing in has no account number
            //    and is not reached; it goes with the rest of the scan log
            //    after `assets.scan_log_retention_days`.
            ['table' => 'tblAssetScanLog',              'userCol' => 'actorUserID',          'action' => 'anonymise', 'nullCols' => ['ipHash', 'userAgentHash'], 'reason' => 'the record that a piece of equipment was scanned is kept for counting how often it is scanned; your account number, and the scrambled form of the network address and browser each scan came from, are removed from it'],
            // #392 Phase 3 (#411/#412/#414). tblAssetKioskPins IS a hard
            // delete (not anonymise) — same rationale as tblAssetOwners
            // above: a PIN tied to an erased user is meaningless, and
            // `pinHash` is credential-shaped data that must not linger.
            // tblAssetStocktakeItems/tblAssetStocktakes/tblAssetValueHistory
            // are retained-and-anonymised — stocktake results and
            // valuation history stay useful as asset-register history
            // once the actor/starter/closer/recorder identity is
            // detached, same convention as tblAssetAudit/tblAssetScanLog
            // immediately above. tblAssetStocktakes carries TWO per-user
            // columns (startedByID, closedByID) — this catalogue entry
            // shape supports only one userCol per row, so both get their
            // own entry rather than a combined one.
            ['table' => 'tblAssetKioskPins',            'userCol' => 'userID',               'action' => 'delete'],
            ['table' => 'tblAssetStocktakeItems',       'userCol' => 'scannedByID',          'action' => 'anonymise', 'nullCols' => [], 'reason' => 'stocktake scan history retained for audit-trail continuity; scanner identity detached'],
            ['table' => 'tblAssetStocktakes',           'userCol' => 'startedByID',          'action' => 'anonymise', 'nullCols' => [], 'reason' => 'stocktake run history retained; starter identity detached'],
            ['table' => 'tblAssetStocktakes',           'userCol' => 'closedByID',           'action' => 'anonymise', 'nullCols' => [], 'reason' => 'stocktake run history retained; closer identity detached'],
            ['table' => 'tblAssetValueHistory',         'userCol' => 'recordedByID',         'action' => 'anonymise', 'nullCols' => [], 'reason' => 'valuation/depreciation history retained for the value dashboard; recorder identity detached'],

            // 🏛️ Venue Bookings (#429). The register's own history — the
            // hire schedule, effective-dated default-hours windows, and
            // import-wizard batch runs — is retained exactly like the
            // authorship-attribution entries above; only the acting user's
            // identity is detached, mirroring tblAssetAudit/tblAssetScanLog.
            // All three FK columns are already nullable (ON DELETE SET
            // NULL), so processEntry()'s anonymise path (SET userCol =
            // NULL) is a straightforward UPDATE with no schema constraint
            // to work around.
            ['table' => 'tblVenueBookings',         'userCol' => 'updatedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'booking history retained for the venue hire schedule; last-editor identity detached'],
            ['table' => 'tblVenueUsageTypeWindows', 'userCol' => 'createdByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'effective-dated default-hours history retained; author identity detached'],
            ['table' => 'tblVenueImportBatches',    'userCol' => 'createdByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'CSV/XLSX import-wizard batch history retained for audit trail; uploader identity detached'],

            // 📊 Reports Builder (#156). A saved report DEFINITION (registry
            // keys + literal filter values) is retained — it is metadata
            // about a query, not personal data about anyone other than its
            // author — only the authorship attribution is detached, mirroring
            // tblAnnouncements/tblEvents/tblRecording above. (`updatedByID`
            // used to "ride along" in this instruction's own list; see the
            // note just above the two lines below for why it no longer does.)
            // RESIDUAL RISK (documented, not mechanically solvable): an admin
            // may have typed personal data — a name, an email address — into
            // a FILTER VALUE inside the JSON definition (e.g. `donorName eq
            // "Jane Smith"`). That is admin-authored free text of the same
            // class as tblTasks.description, which existing erasure doesn't
            // scrub either. Report OUTPUT itself is never stored anywhere, so
            // there is no separate "results" table to catalogue.
            //
            // Two instructions since 11 October 2026 (#492). The single
            // one this replaced matched on `createdByID` and emptied
            // `updatedByID` only on those rows, so a report somebody else
            // created and this person last changed kept their number.
            ['table' => 'tblAttendanceReportFormats', 'userCol' => 'updatedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'attendance report formats retained (the organisation\'s own design, not personal data); who last saved it is detached'],
            ['table' => 'tblAttendanceReportFormatVersions', 'userCol' => 'updatedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'earlier versions of attendance report formats retained so one can be used again; who saved it is detached'],
            ['table' => 'tblReportDefinitions', 'userCol' => 'createdByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'saved report definitions retained (metadata, not personal data); authorship attribution detached'],
            ['table' => 'tblReportDefinitions', 'userCol' => 'updatedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'saved report definitions retained (metadata, not personal data); who last changed it is detached'],
            // 👥 Small Groups (#150). The membership row is the subject's
            // OWN personal data (which group, which role) so it is hard
            // DELETEd, not retained — unlike the attendance/authorship
            // rows below, which stay for the GROUP's own continuity with
            // only the subject's identity detached (mirrors
            // tblEventAttendance / tblAssetAudit convention above).
            ['table' => 'tblSmallGroupMembers',           'userCol' => 'userID',       'action' => 'delete'],
            ['table' => 'tblSmallGroupMembers',           'userCol' => 'addedByID',    'action' => 'anonymise', 'nullCols' => [], 'reason' => 'membership rows retained for the group; assigner identity detached'],
            ['table' => 'tblSmallGroupMeetingAttendance', 'userCol' => 'userID',       'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the group\'s attendance record is kept for its totals; your account number is removed from it'],
            ['table' => 'tblSmallGroupMeetingAttendance', 'userCol' => 'markedByID',   'action' => 'anonymise', 'nullCols' => [], 'reason' => 'roll history retained; recorder identity detached'],
            ['table' => 'tblSmallGroupMeetings',          'userCol' => 'recordedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'meeting history retained; recorder identity detached'],
            ['table' => 'tblSmallGroups',                 'userCol' => 'createdByID',  'action' => 'anonymise', 'nullCols' => [], 'reason' => 'group retained for the congregation; creator identity detached'],

            // 🏠 #809 — A GROUP'S MEETING PLACE IS ITS NAMED HOST'S HOME (D-120,
            //    D-123, D-124), AND ERASING THAT HOST EMPTIES IT (D-122, as D-124
            //    amends it). Matched on `hostUserID`, which says WHOSE HOME the
            //    place is — the row's SUBJECT, a link column and never an actor
            //    column — so emptying the address on it empties this person's
            //    own home and nobody else's. A group or home with another host
            //    is never matched; a place marked "not anybody's home" (D-128)
            //    has no host, so no erasure ever reaches it. The rows stay: the
            //    group goes on, and a past meeting held in a listed home still
            //    points at it and says "a place no longer recorded".
            //
            //    `placeMapAgreed` is NOT NULL, so it cannot be "emptied"; the
            //    agreement is set back to 0 by a fixed `sqlSets` piece, because
            //    an agreement with nobody to have given it is not one. On the
            //    usual place `countryCode` is NOT NULL too and stays: it is a
            //    country, not an address.
            //
            //    `placeEnteredByID` only records who TYPED a place in — usually
            //    a leader, for somebody else's home (D-124). It is an ACTOR
            //    column: erasing that person removes the link and empties NOTHING,
            //    because the home is not theirs.
            ['table' => 'tblSmallGroups', 'userCol' => 'hostUserID', 'action' => 'anonymise',
             'nullCols' => ['addressLine1', 'addressLine2', 'city', 'region', 'postcode', 'latitude', 'longitude', 'what3words'],
             'sqlSets' => ['`placeMapAgreed` = 0', '`notAHome` = 0'],
             'reason' => 'a small group that usually met in your home: the group is kept, and your home address and your agreement to a map of it are emptied from it (D-122, D-124)'],
            ['table' => 'tblSmallGroups', 'userCol' => 'placeEnteredByID', 'action' => 'anonymise', 'nullCols' => [],
             'reason' => 'a small group meeting place you typed in for a group: the place is somebody else\'s and stays; that you typed it in is detached'],
            ['table' => 'tblSmallGroupPlaces', 'userCol' => 'hostUserID', 'action' => 'anonymise',
             'nullCols' => ['placeLabel', 'addressLine1', 'addressLine2', 'city', 'region', 'postcode', 'countryCode', 'latitude', 'longitude', 'what3words'],
             'sqlSets' => ['`placeMapAgreed` = 0', '`notAHome` = 0', '`isActive` = 0'],
             'reason' => 'your home, listed as a place a small group takes turns meeting in: its address, its name and your agreement to a map of it are emptied and it is taken off the group\'s list; a meeting held there is kept and says it met somewhere no longer recorded (D-122, D-123, D-124)'],
            ['table' => 'tblSmallGroupPlaces', 'userCol' => 'placeEnteredByID', 'action' => 'anonymise', 'nullCols' => [],
             'reason' => 'a home you typed in for a small group: it is somebody else\'s and stays; that you typed it in is detached'],

            // 🔁 THE SECOND "WHO DID IT" COLUMN (#492; built 11 October 2026
            //    on Salem874's decision for every such column: keep the
            //    record, clear who did it).
            //
            //    An instruction matches rows on ONE column. Each table below
            //    already had an instruction, on a different column, so this
            //    one was only ever reached when the same row happened to
            //    match there too. A gift somebody else gave and this person
            //    RECORDED kept their number; so did an event they last
            //    edited, a prayer request given to them, a booking they
            //    entered. One instruction per column puts that right. (For
            //    tables with no hand-written instruction the same is done by
            //    fromPersonalDataCatalogue(), from the columns the written
            //    list names.)
            //
            //    Every one is a column that says what the person DID to a
            //    record that is not theirs, and every one may be empty.
            //
            //    Six columns were left out when this block was written, and
            //    pinned by name in the test, because nothing was to be
            //    guessed. Salem874 decided all six on 12 October 2026:
            //      - five could not be emptied because the database forbade
            //        it. Migration 208 lifted that, and they are cleared like
            //        the rest: who gave somebody a licence seat, who asked
            //        for an asset loan, who processed somebody's leaving, who
            //        made a room booking, who asked for a rota swap;
            //      - tblInvitation.acceptedByID is the invited person's own
            //        account, so an accepted invitation is DELETED with them
            //        (the written list says "erase"; see LINK_COLUMNS).
            //
            //    What is still NOT reached, and pinned in the test:
            //    `tblWorkflowSteps.assigneeValue`. It is text, and it holds
            //    an account number only when a step of an approval route is
            //    given to one named person. It does not say who DID
            //    something; it says who MUST. Emptying it would leave a step
            //    nobody can approve, so what the step should become is a
            //    decision, and none has been taken.
            ['table' => 'tblAnnouncements',           'userCol' => 'updatedByID',      'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the announcement is the organisation\'s and stays; who last changed it is detached'],
            ['table' => 'tblEvents',                  'userCol' => 'updatedByID',      'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the event is the organisation\'s and stays; who last changed it is detached'],
            ['table' => 'tblEvents',                  'userCol' => 'moderatedByID',    'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the event is the organisation\'s and stays; who approved or declined it is detached'],
            // Two the database does not link to the account table, so nothing
            // found them until the independent check of 12 October 2026. An
            // event somebody sent in while signed in carries no typed name or
            // address (those are only stored for somebody NOT signed in), so
            // the number is all there is to clear. Nothing writes
            // `statusChangedByID` today; it is cleared for the day something
            // does.
            ['table' => 'tblEvents',                  'userCol' => 'submittedByID',    'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the event is kept; who sent it in for the calendar is detached'],
            ['table' => 'tblEvents',                  'userCol' => 'statusChangedByID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the event is the organisation\'s and stays; who last changed its status is detached'],
            // 🧹 THE FAULT RECORD AND THE AUDIT TRAIL (#635, 2 November 2026).
            //    Both are "unlink" in the written list, and both name a column
            //    holding something other than an account number - an address, a
            //    browser name, a copy of the request's headers. The derived route
            //    only ever emits `nullCols => []`, so those columns were named as
            //    personal and emptied by nothing: #626 on the activity log, twice
            //    over.
            //
            //    WHY THESE ARE HAND-WRITTEN RATHER THAN DERIVED, which is the whole
            //    reason this block exists. A `nullCols` entry belongs to ONE
            //    instruction, and the derived route has no way to say which. For
            //    tblErrors that matters: the table has TWO link columns, and
            //    processEntry() empties a non-link column on EVERY row its
            //    instruction matched. Put these three on the `resolvedByID`
            //    instruction and an erasure would blank an unrelated visitor's
            //    address, browser and headers from every fault the erased
            //    administrator had ever ticked off. They belong to `userID` alone.
            //
            //    A hand-written entry WINS OVER THE DERIVED ONE FOR THE WHOLE TABLE,
            //    so both of tblErrors' link columns are written out here. Dropping
            //    the second line would silently stop `resolvedByID` being detached.
            //
            //    LIMIT, recorded rather than left to be discovered: Logger's
            //    `errorPlatform()` takes its `userID` from the caller and defaults
            //    to null, and about five of some 250 call sites pass one. So this
            //    reaches almost none of a person's own fault records. It is right,
            //    and it is not much. `errorDetail` (a full backtrace) and
            //    `requestURL` are kept, and both are explained in the catalogue's
            //    entry for this table (notEmptiedHere). `requestURL` keeps only
            //    parameter names and short numbers from the query (#1094).
            ['table' => 'tblErrors',                  'userCol' => 'userID',           'action' => 'anonymise', 'nullCols' => ['visitorIP', 'userAgent', 'requestHeaders'], 'reason' => 'the fault record is kept for running and repairing the portal; the account, the address it came from, the browser name and the copied headers all go'],
            ['table' => 'tblErrors',                  'userCol' => 'resolvedByID',     'action' => 'anonymise', 'nullCols' => [], 'reason' => 'somebody else\'s fault record stays; who marked it resolved is detached'],
            // tblAuditTrail has ONE link column, so there is no wrong-instruction
            // risk here: `userID` is the actor, the account that made the change,
            // and an address on such a row can only be theirs.
            //    What this does NOT reach, written down because the table looks
            //    covered: `oldValue`, `newValue` and `changeSet` hold json_encode()
            //    of the whole row, so a change to the person's own account leaves
            //    their name, e-mail and address in the trail (#706); and a row
            //    ABOUT them is named by (tableName, recordID), which matches no
            //    column at all (#707).
            // 🗣️ #703 round 8: this said "the audit trail is kept for running and repairing the portal;
            //    the account and the address the change came from both go" - true of the two columns,
            //    but silent that the history is kept for ever (D-116) and that what an entry recorded
            //    stays. The tblAssetAudit reason said "actor identity detached" while its `ipHash`
            //    (AssetRegister::ipHash(), salted with this installation's key) was not emptied;
            //    #938 (D-164) empties it now.
            ['table' => 'tblAuditTrail',              'userCol' => 'userID',           'action' => 'anonymise', 'nullCols' => ['ipAddress'], 'reason' => 'changes you made to records: the change history is kept for ever (the owner\'s decision D-116). Your account number and the network address each change came from are removed from these entries; which record changed, and what it held before and after, are kept as written, so an entry can still name you or give your account number (an entry about your own account, or your membership of an organisation, department, user group or role, has those values emptied by a separate step)'],
            ['table' => 'tblEventAttendance',         'userCol' => 'markedByID',       'action' => 'anonymise', 'nullCols' => [], 'reason' => 'somebody else\'s attendance record stays; who marked it is detached'],
            // 🎁 #970 item 1: a gift the person recorded for THEMSELVES matches
            //    this instruction too (its `recordedByID` and `donorID` are both
            //    theirs), and was counted here under "somebody else's gift ...
            //    who entered it is detached". inventory() now leaves such rows
            //    out of EVERY "acted on it" count - worked out from the other
            //    instructions on the same table, see ownedElsewhere() - so the
            //    gift is counted, and worded, only on the person's own gift
            //    rows. The erasure still empties `recordedByID` on every row.
            ['table' => 'tblGivingEntry',             'userCol' => 'recordedByID',     'action' => 'anonymise', 'nullCols' => [], 'reason' => 'somebody else\'s gift is a financial record and stays, with its donor, amount and date; who entered it is detached'],
            ['table' => 'tblPrayerRequests',          'userCol' => 'moderatorID',      'action' => 'anonymise', 'nullCols' => [], 'reason' => 'somebody else\'s prayer request stays; who moderated it is detached'],
            ['table' => 'tblPrayerRequests',          'userCol' => 'assignedToUserID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'somebody else\'s prayer request stays; who it was given to is detached, so it is unassigned'],
            ['table' => 'tblPathwayEnrolments',       'userCol' => 'enrolledByID',     'action' => 'anonymise', 'nullCols' => [], 'reason' => 'somebody else\'s enrolment stays; who enrolled them is detached'],
            ['table' => 'tblPathwayProgress',         'userCol' => 'markedByID',       'action' => 'anonymise', 'nullCols' => [], 'reason' => 'somebody else\'s progress stays; who marked the step is detached'],
            ['table' => 'tblPathwayProgress',         'userCol' => 'revokedByID',      'action' => 'anonymise', 'nullCols' => [], 'reason' => 'somebody else\'s progress stays; who revoked the step is detached'],
            ['table' => 'tblAssetLoans',              'userCol' => 'approvedByID',     'action' => 'anonymise', 'nullCols' => [], 'reason' => 'loan history retained for the asset\'s custody chain; who approved the loan is detached'],
            ['table' => 'tblAssetLoans',              'userCol' => 'requestedByID',    'action' => 'anonymise', 'nullCols' => [], 'reason' => 'loan history retained for the asset\'s custody chain; who asked for the loan is detached'],
            ['table' => 'tblAssetLicenseAssignments', 'userCol' => 'releasedByID',     'action' => 'anonymise', 'nullCols' => [], 'reason' => 'seat-assignment history retained for licence compliance; who released the seat is detached'],
            ['table' => 'tblAssetLicenseAssignments', 'userCol' => 'linkedByID',       'action' => 'anonymise', 'nullCols' => [], 'reason' => 'seat-assignment history retained for licence compliance; who gave out the seat is detached'],
            ['table' => 'tblVenueBookings',           'userCol' => 'createdByID',      'action' => 'anonymise', 'nullCols' => [], 'reason' => 'booking history retained for the venue hire schedule; who entered the booking is detached'],
            // 📝 A CHILD'S EVENT REGISTRATION. Three columns, three different
            //    people, and which one the DELETE goes on is the whole point
            //    (#492 part 3, the owner, 3 November 2026).
            //
            //    The row holds a child's name, date of birth, allergies and
            //    medical notes, so deleting it on request is right — it is the
            //    purpose. What was wrong was finding it through
            //    `submittedByUserID`, which records only whoever was signed in
            //    when the form was sent, with no test of their relationship to
            //    the child. A volunteer may enter one at a welcome desk, over
            //    the telephone or from a paper form, so erasing that volunteer
            //    DELETED a child's registration, and that child's family had
            //    asked for nothing.
            //
            //    Migration 246 adds `registeredForUserID`, which says whose
            //    record it is, and the delete goes on THAT. The submitter is
            //    now merely detached, exactly as the reviewer always was. For
            //    rows that existed before the migration the two columns hold
            //    the same number (the owner's decision: whoever typed one is
            //    treated as the person it is for, which is true of anyone who
            //    registered themselves), so nothing changed for them.
            //
            //    THE DELETE COMES FIRST, deliberately. Where somebody
            //    registered themselves both columns name them, and the row is
            //    going anyway, so the two lines below never look at it. The
            //    end state is the same in either order — neither later line
            //    empties the column this one matches on — but the audit trail
            //    reads honestly this way round, and #709's trap is the general
            //    rule: never let one step empty the column another step looks
            //    rows up by.
            //
            //    ALL THREE LINES ARE WRITTEN OUT HERE ON PURPOSE. Registering
            //    a table in this hand-written list makes
            //    `fromPersonalDataCatalogue()` SKIP IT ENTIRELY, so leaving
            //    either of the other two to the deriver would silently drop
            //    it. And the derived route picks the column to delete on by
            //    its place in LINK_COLUMNS, so it would have to be trusted to
            //    pick between three — hand-written, each column can only do
            //    what its own line says.
            //
            //    `tblEventRegistrations` has accordingly LEFT
            //    DELETE_ON_ACTOR_COLUMN: nothing is deleted here because of
            //    what somebody DID any more.
            ['table' => 'tblEventRegistrations',      'userCol' => 'registeredForUserID', 'action' => 'delete', 'reason' => 'the registration is this person\'s own record — their name, date of birth, allergies and medical notes — so the whole row goes'],
            ['table' => 'tblEventRegistrations',      'userCol' => 'submittedByUserID', 'action' => 'anonymise', 'nullCols' => [], 'reason' => 'a registration this person only TYPED IN stays, with the registered person\'s details, because it is not theirs to erase; who submitted it is detached (#492 part 3)'],
            ['table' => 'tblEventRegistrations',      'userCol' => 'reviewedByID',     'action' => 'anonymise', 'nullCols' => [], 'reason' => 'somebody else\'s registration stays; who reviewed it is detached'],

            // 🤝 OTHER PEOPLE'S RECORDS, AND THE ORGANISATION'S WORK
            //    (roll-out package A2a; Salem874's decision, 11 October 2026).
            //
            //    Until then all five of these tables were DELETED, on the
            //    column naming the worker. Erasing a follow-up worker removed
            //    every visitor and every salvation card they had been given,
            //    every task and rota slot assigned to them, and every swap
            //    request sent to them. None of those is theirs.
            //
            //    One instruction per column, because an instruction matches
            //    rows on ONE column: a task somebody else created and this
            //    person was given would otherwise be missed.
            //
            // A visitor record is about the VISITOR. Three columns can name
            // the erased person, and they mean three different things:
            //   convertedUserID  the visitor later became a member, and this
            //                    IS that member. The record is their own
            //                    (name, email, telephone, notes): deleted.
            //                    Until now nothing found it at all.
            //   assignedToID     who follows the visitor up: emptied.
            //   createdByID      who typed the record in: emptied.
            // The delete comes first, so the other two never look at a row
            // that is about to go. What this cannot do: a visitor record
            // about the erased person that was never tied to their account
            // cannot be found.
            ['table' => 'tblVisitor',          'userCol' => 'convertedUserID', 'action' => 'delete', 'reason' => 'this person\'s own visitor record, from before they had an account'],
            ['table' => 'tblVisitor',          'userCol' => 'assignedToID',    'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the visitor\'s record is about the visitor and stays; who was following them up is detached, so the visitor is unassigned'],
            ['table' => 'tblVisitor',          'userCol' => 'createdByID',     'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the visitor\'s record is about the visitor and stays; who entered it is detached'],
            ['table' => 'tblTasks',            'userCol' => 'assignedToID',    'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the task is the organisation\'s work and stays; who it was given to is detached, so it is unassigned'],
            ['table' => 'tblTasks',            'userCol' => 'createdByID',     'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the task is the organisation\'s work and stays; who created it is detached'],
            ['table' => 'tblRotaSlot',         'userCol' => 'assignedToID',    'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the rota slot is the organisation\'s and stays; who was filling it is detached, so the slot is unfilled'],
            ['table' => 'tblRotaSlot',         'userCol' => 'createdByID',     'action' => 'anonymise', 'nullCols' => [], 'reason' => 'the rota slot is the organisation\'s and stays; who created it is detached'],
            // A swap request belongs to whoever ASKED for the swap. One
            // aimed at the erased person is kept, with their number taken
            // off it. If it was still waiting for their answer it is
            // CANCELLED, because nobody is left to answer it and a request
            // left waiting would hold the asker's slot in limbo. One already
            // accepted or declined keeps its status: that is history.
            //
            // 🛑 THE CANCEL IS NOT A NICETY. The page that answers a swap
            //    (web/_apps/rota/swap-respond.php) treats a waiting request
            //    with NO target as an OPEN swap that anybody may accept. A
            //    request aimed at one person, left waiting with its target
            //    emptied, would become exactly that. Cancelling it is what
            //    stops an erasure quietly turning "could YOU cover me?" into
            //    "could anybody?".
            //
            // A request the erased person MADE (`requestedByID`) is handled
            // the same way since 12 October 2026 (Salem874's decision;
            // migration 208 lets the column be empty): the request is kept,
            // who asked is detached, and one still waiting is cancelled,
            // because nobody is left who wanted the swap.
            // What this does NOT do: `requestMessage` is the asker's own
            // words and is kept as written.
            ['table' => 'tblRotaSwapRequest',  'userCol' => 'targetUserID',    'action' => 'anonymise', 'nullCols' => [],
             'sqlSets' => ["`status` = IF(`status` = 'pending', 'cancelled', `status`)"],
             'reason' => 'the swap request belongs to whoever asked for it and stays; the person it was aimed at is detached, and a request still waiting for their answer is cancelled'],
            ['table' => 'tblRotaSwapRequest',  'userCol' => 'requestedByID',   'action' => 'anonymise', 'nullCols' => [],
             'sqlSets' => ["`status` = IF(`status` = 'pending', 'cancelled', `status`)"],
             'reason' => 'the record that a swap was asked for stays; who asked is detached, and a request still waiting is cancelled because nobody is left who wanted it'],

            // Final step — anonymise the user row itself rather than delete,
            // so foreign keys with ON DELETE SET NULL don't cascade-blow
            // historical attributions we wanted to keep.
            // NOTE: `address`, `passwordHash`, `msAccountID` and
            // `googleAccountID` are NOT columns on tblUsers (the real
            // address field is `displayAddress`; credentials live in
            // tblLocalAccounts; SSO links live in tblLinkedAccounts — both
            // now hard-deleted above), so referencing them here made the
            // whole UPDATE fail to prepare and this final step never ran.
            // 📍 #456 Chunk B — `displayPhone`/`latitude`/`longitude`/
            // `what3words` (migration 181) added to nullCols alongside the
            // pre-existing PII columns: the member's own map pin is exactly
            // the kind of PII this final anonymise step exists to remove.
            // `visibilityCoords` is a NOT NULL ENUM (default 'private') so
            // it cannot be nulled via this generic mechanism — with lat/
            // lng/what3words all NULL there is nothing left for that tier
            // to gate, so leaving its value untouched here is harmless.
            // (This used to add that "Delete my account" reset it to
            // 'private' through a list of its own. That page no longer
            // changes the account at all; see fileRequest().)
            //
            // 🖼️ `displayBio` added on 11 October 2026 (roll-out package A2a):
            //    the biography a member writes about themselves for the
            //    directory was left on the emptied account. `avatarPath` and
            //    `displayPhoto` are NOT in this list on purpose: each may
            //    name an image file, and eraseProfileImages() empties them
            //    only once that file is dealt with. Emptying them here would
            //    lose the only record of where the file is.
            //
            // 🔑 `isAdmin`, `isRootAdmin` and `totpEnabled` are switched off
            //    since the same day. "Delete my account" used to empty the
            //    account by its own short list, which did switch them off;
            //    that page now files an ordinary erasure request, so this is
            //    the only place left that can. An account that names nobody
            //    should not still be counted as an administrator.
            //
            // 🧾 THE ACTIVITY LOG (#626, 27 October 2026; the owner's
            //    decision, taken before roll-out).
            //
            //    Until this entry existed, an erasure emptied ONLY the account
            //    number on a person's activity records — because the written
            //    list marks this table "unlink", and the derived route gives
            //    such a table one instruction per ACCOUNT column and empties
            //    nothing else. Everything that makes the record identify a
            //    person stayed: the address the request came from, the
            //    browser's name, the request's headers, the fingerprint of the
            //    browser session, and the short list of facts about the
            //    session — which held the very account number the erasure had
            //    just emptied in the column beside it. An address and a
            //    browser name together identify a household; the headers can
            //    hold far more than that.
            //
            //    The written list named all five as what makes this table
            //    personal, so the portal was not doing what its own list said.
            //
            //    WHY A HAND-WRITTEN ENTRY. `nullCols` is the only way to empty
            //    a column that is not itself a link to an account, and the
            //    derived route never sets it. A hand-written entry wins over
            //    the derived one for the whole table, so this one must keep
            //    doing everything the derived one did: it matches on `userID`
            //    and processEntry() always empties the matched column too, so
            //    the link is still cut.
            //
            //    WHAT IS NOT TOUCHED. The record itself stays — what happened,
            //    when, and under which organisation. That is the point of
            //    keeping an activity log at all. Only rows carrying THIS
            //    person's number are changed; a row about somebody else is
            //    not read.
            //
            //    WHY THIS IS ENOUGH, AND WHAT HAD TO BE FIXED ELSEWHERE TO
            //    MAKE IT SO. An instruction matches ONE COLUMN: here `userID`.
            //    That was not enough when this was first written, because
            //    Logger::activity() took the account number as an OPTIONAL
            //    argument and roughly half its callers left it out — including
            //    Auth.php's 'LoginLocal' line, which runs after the session
            //    already holds the account. Those records had an EMPTY userID
            //    column and session facts saying `"userID": <the person>`, so
            //    an erasure went straight past them.
            //
            //    The answer was NOT to make the erasure chase them. Matching
            //    on the session fingerprint would have meant guessing, and a
            //    shared machine means one fingerprint is not proof of one
            //    person — which is exactly how this eraser has wiped other
            //    people's records before. The fault was that the record did
            //    not name its person, so that is what was fixed:
            //    Logger::activity() now fills the column from the session,
            //    and ActivityLogCleaner brings older records into line (or
            //    clears them, where the person has already been erased).
            //
            //    So one rule covers every record of somebody signed in as
            //    themselves, and this instruction is the whole of it. **If
            //    you are tempted to add a second way of finding a person's
            //    activity records, the fault is almost certainly that
            //    something wrote a record without naming them — fix that
            //    instead.**
            //
            //    ONE KIND IS STILL NOT REACHED: a record made at a shared
            //    kiosk. Its session names the member by `kioskUserID` and
            //    nothing fills the column from that, because a kiosk session
            //    outlives the person at it. What a shared device's record
            //    means is the owner's decision; see Logger::activity().
            //
            //    THE ONE THING THIS COSTS, said plainly. The monthly sign-ins
            //    figure (admin/reports/data.php) links a password sign-in to
            //    the code page through `sessionID`. With the fingerprint gone,
            //    an erased person's password-and-code sign-ins count twice in
            //    that figure. That cost was already written down in that file
            //    as though this change had been made — the comment said the
            //    eraser blanked `sessionID` and it did not — so the figure's
            //    own notes have described this behaviour all along. Keeping
            //    the fingerprint to protect a count, on records that are
            //    supposed to stop identifying somebody, is the wrong way
            //    round.
            //
            //    Tried and rejected: adding these five to the written list's
            //    `columns` and hoping the derived route would deal with them.
            //    It does not — it only looks there for columns that ARE
            //    account numbers, which is why all five were named in the
            //    list and still left alone for months.
            ['table' => 'tblActivityLogs', 'userCol' => 'userID', 'action' => 'anonymise',
             'nullCols' => ['requestHeaders', 'sessionID', 'visitorIP', 'userAgent', 'sessionDataSnapshot'],
             // 🗣️ #703 round 6: this said "everything that could point it back at
             //    the person is removed". Untrue, read from the code that writes the
             //    log (not measured on an erased account): a record's description is
             //    kept as written, and some descriptions name the person. So the
             //    sentence says what is removed AND what stays, and how the log is
             //    cleared (the nightly clear-out, `log_sweep_tables()`).
             //    #933 changed WHICH descriptions those are: 41 writers that put a
             //    person's details in the words now write numbers - the two
             //    examples this comment used to give, an event registration's
             //    "(<their full name>)" and a sign-in provider's e-mail address on
             //    `AccountLink` / `AccountUnlink`, are among them. What still keeps
             //    a name or address in its words ON PURPOSE is exactly the
             //    name-bearing entries of `ON_PURPOSE` in
             //    tools/audit-checks/check_activity_descriptions_personal.py, plus
             //    D-138: a failed or rate-limited sign-in and the matching "count
             //    cleared" record (the sign-in name typed, D-137); a refused child
             //    collection (the name typed, kids/checkout.php); the
             //    organisation's support e-mail address when an administrator
             //    changes it (`PortalAddressSaved` - an organisation's setting,
             //    but it can be a person's own mailbox, and it is not a D-138
             //    label); and an organisation's own labels such as a task's title
             //    (D-138). That is the deliberate list, not a promise that nothing
             //    else does: the gate's header says what it cannot see, and
             //    records written before #933 still say what they said. Records
             //    other people made still give a person's NUMBER ("Added user #N
             //    to site #M", admin/sites/users.php). The sentence's example is
             //    therefore a failed sign-in.
             // 🗣️ #940 (D-117, D-118, D-119): the activity log may now be kept
             //    for ever, by the installation's choice or, where the
             //    installation allows it, an organisation's; and an
             //    organisation's own administrator sets its period, within the
             //    installation's. A record that belongs to no organisation
             //    (its organisation removed - `fk_logs_site` is ON DELETE SET
             //    NULL) is swept by the installation's figure (`log_sweep()`).
             //    And #933: what a record SAYS can still give a name or an
             //    e-mail address (the kept cases above), so it says "your
             //    e-mail address" and that the words last as long as the
             //    record - which under "for ever" is for ever.
             'reason' => 'the record of what happened is kept for running and repairing the portal, until the activity log '
                 . 'is cleared: the nightly clear-out deletes it after the period set for the organisation it was recorded '
                 . 'under (a year unless changed; that organisation\'s own administrator sets it, within the limit for the '
                 . 'whole installation), or after the installation\'s period for a record that belongs to no organisation, '
                 . 'if that scheduled job has been set up. Where the installation has chosen to keep the activity log for '
                 . 'ever, that is the longest any organisation may keep it, not a rule for all: nothing deletes the records '
                 . 'of an organisation that has chosen for ever or has not chosen a number of days of its own, nor records '
                 . 'that belong to no organisation, but an organisation that has chosen a number of days is still cleared '
                 . 'after it. Removed from your own records: your account number, the address the request came from, the browser\'s name, '
                 . 'the request\'s headers, the session\'s fingerprint and the facts about the session. What each record '
                 . 'says is kept as it was written for as long as the record is, so it can still name you, give your e-mail '
                 . 'address or give your account number - a failed attempt to sign in, for instance, keeps the '
                 . 'sign-in name that was typed, which is often an e-mail address. Records other people made can '
                 . 'also mention you'],

            // 📅 `calendarToken` and `notifyPrefs` are cleared since the same
            //    day. The token is the key inside the person's private
            //    calendar-feed address, and the feed looks an account up by
            //    it without asking whether the account is still active
            //    (Portal\Core\Ical). Left in place, that address went on
            //    answering after the erasure. `notifyPrefs` is the person's
            //    own choices about what they are sent.
            // `totpLastStep` (#624) is the time step of the last authenticator
            // code this account used. It is emptied with `totpSecret`.
            ['table' => 'tblUsers', 'userCol' => 'userID', 'action' => 'anonymise',
             'nullCols' => ['emailAddress','phoneNumber','displayAddress','displayPhone','displayBio','latitude','longitude','what3words','locale','totpSecret','totpLastStep','calendarToken','notifyPrefs'],
             'overrides' => ['fullName' => self::TOMBSTONE_NAME, 'isActive' => 0, 'isAdmin' => 0, 'isRootAdmin' => 0, 'totpEnabled' => 0],
             // 🗣️ #703, D-113: this is the sentence a member reads about their own
             //    account on My data and Request erasure (a hand-written entry is
             //    what inventory() shows; the catalogue's own reason for tblUsers
             //    is never shown, because fromPersonalDataCatalogue() skips a table
             //    written out here). It said "user row retained for historical FK
             //    integrity; PII removed", which told a worker nothing about the
             //    number that stays, or what it can still be matched to.
             // 🧾 #703 round 5: TWO statements, and neither is presented as the
             //    whole set. The first lists what is KEPT ON PURPOSE (measured in
             //    round 4). The second is about records kept for SECURITY and as a
             //    HISTORY OF CHANGES, which can mention the number in what they
             //    describe or in a stored copy of a changed row - the independent
             //    check found it in the activity log, in other records' change
             //    history and in rate-limit buckets, and no list of tables can name
             //    every such place, so the sentence says so. Each clearing rule is
             //    READ FROM THE CODE: `audit.retentionDays` sweeps tblActivityLogs
             //    only (`log_sweep_tables()` in `_apps/cron/_retention-sweep.php`);
             //    nothing deletes from tblAuditTrail or tblAssetAudit; and
             //    `RateLimiter::recordHit()` tidies about one call in 64, and only
             //    when a later request of the same kind arrives. The same content
             //    is in the catalogue, privacy/policy.php and the policy doc, and
             //    section 23 of the coverage test pins each place WHOLE.
             // 📜 #940 (D-117): the activity log may be kept for ever by the
             //    installation's or the organisation's choice, so its clause
             //    says "unless ... chosen to keep it for ever", and names the
             //    organisation the record was made under (each is swept by its
             //    own organisation's figure).
             'reason' => 'your account is kept as an empty shell so that the records pointing at it do not break: '
                 . 'your name becomes "[Deleted User]", and your e-mail address, telephone, address, biography, map '
                 . 'position, language, sign-in secrets, calendar link and notification choices are emptied. Most '
                 . 'records lose your account number. Some keep it on purpose: your expense claims, your own DBS '
                 . 'checks, your tax declarations, an approval step given to you by name and the record of each giving '
                 . 'statement issued to you. Some keep your name as well: gifts kept for tax (or every gift, where an '
                 . 'organisation keeps them all), offering envelopes that will become such gifts, your tax declarations and '
                 . 'a giving statement\'s file at an organisation keeping your name, where every gift on it is kept or its period '
                 . 'cannot be told from it - with any home address held for you, until the '
                 . 'organisation\'s keep-until date if it has confirmed one, or longer while a hold is on (what is shown for '
                 . 'your gifts says which of yours, and until when) - and any pastoral visits, care cases, DBS checks or '
                 . 'children\'s check-ins you made (D-016, '
                 . 'D-110, D-111). Separately, records kept for '
                 . 'security and as a history of changes can mention your account number, in what they describe or in '
                 . 'a stored copy of a record that was changed: the activity log, deleted by the nightly clear-out after '
                 . 'the period set for the organisation it was recorded under (a year unless changed), if that scheduled job '
                 . 'has been set up - and where that period is for ever, which is so only where the installation keeps the '
                 . 'log for ever and the organisation has not chosen a number of days of its own, nothing deletes it; the '
                 . 'change history of records, which nothing clears; and rate-limit records, tidied away only '
                 . 'when a later request of the same kind happens to trigger it, so one can stay for a long time. '
                 . 'Neither list is every place your number may be written: anything typed about you can mention it '
                 . 'too. Through that number and the names kept beside it, anyone who can read the database or a backup '
                 . 'can match these records back to you (D-113)'],
        ];

        // 📚 Everything else comes from the one written list of where
        //    personal information lives: _core/personal-data-catalogue.php.
        //
        //    Before this, the two were separate, and they drifted. When the
        //    difference was measured on 11 September 2026, 77 of the 126 tables
        //    holding personal information were in neither the erasure list nor
        //    the download. Two were found by accident.
        //
        //    Reading from the same list means a table can no longer be in one
        //    and missing from the other, and the automatic check
        //    (check_personal_data_coverage.py) refuses to let a new table go
        //    unsorted.
        return array_merge($handWritten, self::fromPersonalDataCatalogue($handWritten));
    }

    /**
     * 🔗 Every column name in this portal that ties a record to a person.
     *
     * THE ONE LIST. It existed four times until 11 October 2026 (#535): here;
     * a private copy of the first 21 names inside fromPersonalDataCatalogue();
     * and two more copies in tools/gdpr-coverage-selftest.php. The copies
     * drifted, exactly as copies do. `presenterID` and `moderatedByID` were
     * here and not in the private copy, so the tables that used them were
     * passed over without a word. Everything now reads this constant.
     *
     * THE ORDER MATTERS. The first seven names mean "this record is ABOUT the
     * person". Every name after them means "the person ACTED on this record,
     * or is merely named on it" (those are repeated in ACTOR_COLUMNS). When a
     * table has both kinds, the derived route matches on the first name it
     * finds, so the person the record concerns wins. Add an "about" name
     * after `leaderID`, and an "acted on it" name at the end.
     *
     * 🛑 `assignedToID` AND `targetUserID` USED TO BE IN THE FIRST GROUP, and
     *    that is how an erasure came to delete other people's records. A
     *    visitor "assigned to" a follow-up worker is not about the worker; nor
     *    is a task, a rota slot, a salvation card, or a swap request aimed at
     *    them. Both names moved to the second group on 11 October 2026
     *    (Salem874's decision), so a "delete" matched on either is now refused
     *    by construction. Do not move them back.
     *
     * Being on this list also decides how a column is emptied. processEntry()
     * empties a listed column only on the rows where it names THIS person. A
     * person column missing from the list is treated as free text and emptied
     * on every matched row, other people's numbers included.
     *
     * @var string[]
     */
    public const LINK_COLUMNS = [
        // Records ABOUT the person.
        'userID', 'memberID', 'donorID', 'submitterID', 'recipientUserID',
        'convertedUserID', 'leaderID',
        // `personUserID` - who a pastoral or wellbeing case is ABOUT - added
        // on 2 November 2026 by #709. It was on NEITHER list, although the
        // database links it to the account table and a hand-written
        // instruction has always matched on it, so nothing could judge whether
        // it named the subject of a row or somebody who acted on one. #709
        // needs that answer: it is the column a visit's notes are reached
        // through, and reaching them through an ACTOR column instead would
        // empty a third party's safeguarding notes. It is in this first group
        // because a case is about the person being cared for. It is on exactly
        // one table, `tblCareCase`, and no catalogue entry lists it among its
        // own columns, so adding it builds no new derived instruction.
        'personUserID',
        // `registeredForUserID` — who an event registration is FOR — added on
        // 3 November 2026 by #492 part 3, with migration 246. It is in this
        // first group because a registration IS that person's record: their
        // name, date of birth, allergies and medical notes. It exists because
        // `submittedByUserID` records only who TYPED the form, and an erasure
        // deletes a registration rather than merely unnaming it, so erasing a
        // volunteer who registered somebody else's child deleted that child's
        // registration. It is on exactly one table,
        // `tblEventRegistrations`, which has hand-written instructions, so
        // adding it builds no new derived instruction.
        'registeredForUserID',
        // `acceptedByID` moved UP here on 12 October 2026 (Salem874's
        // decision). It is on one table, tblInvitation, and it is not "who
        // did something to somebody else's record": it is the account of the
        // person the invitation was FOR, and that row holds their own email
        // address. An accepted invitation is deleted with its person.
        'acceptedByID',
        // `giverID` (roll-out package A2b): who a counted envelope was FROM.
        // The envelope is about the giver, not something they did to
        // somebody else's record. It is here, in the first group, so that it
        // is emptied only where it names this person.
        'giverID',
        // The person ACTED on this, or is merely named on it.
        'assignedToID', 'targetUserID',
        'uploadedByUserID', 'approverID', 'reviewedByID', 'startedByID',
        'submittedByUserID', 'createdByID', 'updatedByID',
        'parentUserID', 'counterpartyUserID', 'recordedByID',
        'approvedByID', 'assignedByID', 'cancelledByID',
        'addedByID', 'markedByID', 'openedByID', 'closedByID',
        'moderatedByID', 'moderatorID', 'presenterID', 'scannedByID',
        'bookedByID', 'requestedByID', 'revokedByID',
        'counter1ID', 'counter2ID', 'offboardedByID', 'rehiredByID',
        'grantedByID', 'enrolledByID', 'linkedByID', 'releasedByID',
        'processedByID',
        // Five added by #535 on 11 October 2026. Each was already used by a
        // hand-written instruction or a table, and none was on any list:
        // who opened a pastoral file, who changed or scanned an asset, who
        // uploaded a recording, who pressed Refresh on an outside calendar,
        // and who approved or declined one of its events.
        'viewerID', 'actorUserID', 'uploadedByID', 'triggeredByID', 'decidedByID',
        // Two more, added the same day after the independent check: who made
        // a pastoral visit, and who its follow-up was assigned to. Neither
        // was on any list, which is how the audit trail came to say that no
        // column tied a pastoral visit to an account.
        'visitedByID', 'followUpAssignedToID',
        // Eleven more (roll-out package A2a, 11 October 2026). Each is on a
        // table that had no instruction at all, so the person's number stayed
        // on it for ever: who acted on an approval step, wrote a follow-up
        // note, prepared a service plan, posted a project update, sent a
        // message to an event's people, operated the song-licence log,
        // imported a bank statement, matched a bank line, entered an expense
        // payment, and checked a child in or out.
        'actedByID', 'contactedByID', 'preparedByID', 'postedByID', 'sentByID',
        'operatorID', 'importedByID', 'matchedByID', 'paidByID',
        'checkedInByID', 'checkedOutByID',
        // Two more, found by the test that puts the person's number in every
        // column the database links to an account: who carried out a piece
        // of maintenance, and who a prayer request was given to.
        'performedByUserID', 'assignedToUserID',
        // Four more, found by the independent check of 12 October 2026. The
        // database does not link any of them to the account table, and none
        // was on this list, so neither the eraser nor its test could see
        // them: who sent an event in for the calendar, who last changed an
        // event's status, who marked an error as dealt with, and who ran a
        // database upgrade. The real-database test now also looks for person
        // columns by the SHAPE OF THEIR NAME, so a column the database does
        // not link can no longer hide.
        'submittedByID', 'statusChangedByID', 'resolvedByID', 'executedByID',
        // #809 (D-124): whose HOME a small group's meeting place is — the
        // row's subject — and who typed it in, an actor (ACTOR_COLUMNS).
        'hostUserID', 'placeEnteredByID',
    ];

    /**
     * ⚠️ Columns that say the person ACTED on a record, rather than that the
     *     record is about them.
     *
     * This distinction is the difference between removing somebody's name and
     * destroying somebody else's records.
     *
     * Seven tables were set to "delete the whole row" while the only thing
     * tying them to a person was one of these columns. Had those links simply
     * been switched on to improve coverage, asking to be forgotten would have:
     * deleted a venue invoice PAYMENT because of who typed it in; deleted a
     * small group's attendance register because of who took it; deleted a room
     * booking because of who approved it; and deleted a child's profile because
     * of who their parent was. Financial records and other people's records,
     * destroyed on one person's request.
     *
     * So a table whose ONLY link is one of these keeps the record and drops
     * the name. The derived route refuses to build a "delete" on one of these
     * columns unless the table is in DELETE_ON_ACTOR_COLUMN below, and
     * `tools/gdpr-coverage-selftest.php` applies the same rule to the
     * hand-written instructions.
     *
     * @var string[]
     */
    public const ACTOR_COLUMNS = [
        // The administrator who cancelled somebody else's project pledge.
        'cancelledByID',
        // Being GIVEN a record to work on, or being the person a request is
        // aimed at, is not the record being about you. These two were classed
        // as "about the person" until 11 October 2026; see LINK_COLUMNS.
        'assignedToID', 'targetUserID',
        'uploadedByUserID', 'approverID', 'reviewedByID', 'startedByID',
        'submittedByUserID', 'createdByID', 'updatedByID',
        'parentUserID', 'recordedByID',
        // 🔁 `counterpartyUserID` LEFT THIS LIST on 3 November 2026 (#492
        //    part 2), on the owner's decision, and for the same reason
        //    `bookedByID` left it on the same day (#723). It holds the account
        //    of the person an item was lent TO or borrowed FROM — the person
        //    the loan is ABOUT — so it is a LINK column and not an actor
        //    column. The difference is load-bearing: while it was here, the
        //    guard refused `nullCols` on it, so the telephone number or e-mail
        //    address typed into the loan's "Contact details" box could not be
        //    emptied on an erasure request, even where it was the erased
        //    member's own.
        //
        //    `approvedByID` AND `requestedByID` STAY actor columns, and that
        //    is the half that stops real harm: emptying text on an APPROVER's
        //    number is a blanket `= NULL` over every loan they ever approved,
        //    which destroys the borrower's details on somebody else's record.
        //    This list's own docblock gives "who APPROVED it" as its example.
        //
        //    It is on exactly ONE table, `tblAssetLoans` (measured in
        //    `full_schema.sql`: `counterpartyUserID` appears in one CREATE
        //    TABLE, one KEY and one FOREIGN KEY, all of them that table's), so
        //    nothing else changes meaning.
        'approvedByID', 'assignedByID',
        // A further twenty-one found by Codex on 11 September 2026. Every one
        // of them names somebody who DID something to a record rather than
        // somebody the record is about.
        'addedByID', 'markedByID', 'openedByID', 'closedByID',
        'moderatedByID', 'moderatorID', 'presenterID', 'scannedByID',
        // 🔁 `bookedByID` LEFT THIS LIST on 3 November 2026 (#723), on the
        //    owner's decision. A room booking is made BY the person it is
        //    about, so it is a LINK column and not an actor column — and the
        //    difference is load-bearing: while it was here, the guard refused
        //    `nullCols` on it, so the booker's stated reason and the note
        //    refusing them could not be emptied on an erasure request.
        //    `approvedByID` STAYS, and that pair is the whole point of these
        //    two lists: emptying text on an APPROVER's number is a blanket
        //    `= NULL` over every booking they approved, which destroys other
        //    people's records. This list's own docblock already gave "deleted
        //    a room booking because of who APPROVED it" as its example,
        //    naming `approvedByID` and never this column.
        'requestedByID', 'revokedByID',
        'counter1ID', 'counter2ID', 'offboardedByID', 'rehiredByID',
        'grantedByID', 'enrolledByID', 'linkedByID', 'releasedByID',
        'processedByID',
        // The five #535 added to LINK_COLUMNS. All five say what somebody DID.
        'viewerID', 'actorUserID', 'uploadedByID', 'triggeredByID', 'decidedByID',
        // And the two pastoral-visit names: making a visit, and being given
        // its follow-up, are things a person DID or was asked to do.
        'visitedByID', 'followUpAssignedToID',
        // The eleven added by roll-out package A2a. Every one says what
        // somebody DID to a record that is not theirs.
        'actedByID', 'contactedByID', 'preparedByID', 'postedByID', 'sentByID',
        'operatorID', 'importedByID', 'matchedByID', 'paidByID',
        'checkedInByID', 'checkedOutByID',
        'performedByUserID', 'assignedToUserID',
        'submittedByID', 'statusChangedByID', 'resolvedByID', 'executedByID',
        // #809 (D-124): who TYPED a small group's meeting place in. Usually a
        // leader, for a member's home; the home is the HOST's (`hostUserID`,
        // a link column and NOT here), so erasing the typist must empty
        // nothing of it — which this list's guard on `nullCols` enforces.
        'placeEnteredByID',
    ];

    /**
     * 🌐 The ONE list of columns that record the REQUEST the actor themselves
     *    made — the scrambled network address and browser it came from — on a
     *    table whose only account column is an "acted on it" one (#938,
     *    #1065; D-164, D-178).
     *
     * `tools/gdpr-coverage-selftest.php` refuses any `nullCols` on an
     * instruction matched by an ACTOR_COLUMNS column, and it is right to: a
     * note or a contact detail on such a row is usually about somebody else,
     * and `= NULL` on every row the actor touched would destroy it. These
     * columns are the one shape where that reasoning does not hold. Each one
     * is written by the SAME request that wrote the actor's number
     * (`AssetRegister::audit()` and `AssetRegister::recordScan()` hash the
     * address and browser of the request in hand), so on a row matched by the
     * actor's number it is the actor's own request and nobody else's. That is
     * why `tblAuditTrail.ipAddress` is emptied on its actor's rows already:
     * its `userID` is the actor too, it is simply not on ACTOR_COLUMNS.
     *
     * One honest limit, said here because the column does not say it: a change
     * made at a kiosk is attributed to the person who typed their PIN, and the
     * address on that row is the kiosk's. Emptying it loses the organisation's
     * kiosk address from that person's rows, which is no one else's personal
     * data, and D-164 asks for every asset change the person made.
     *
     * Table => columns. The coverage test pins this list WHOLE, so a column
     * cannot be added to it quietly to get past the guard.
     *
     * @var array<string, list<string>>
     */
    public const ACTOR_OWN_REQUEST_COLUMNS = [
        'tblAssetAudit'   => ['ipHash'],
        'tblAssetScanLog' => ['ipHash', 'userAgentHash'],
    ];

    /**
     * 🎁 Every organisation holding a giving record of this person's: a gift,
     *    a tax declaration, a giving statement, or a counted envelope (the
     *    gift made from it when the count is closed may be one that keeps the
     *    donor's name). FIXED TEXT, four `?`, each the person's account
     *    number, in that order.
     *
     * THE ONE LIST (#970 item 2), read by the keep step (keepGivingRecords())
     * and by givingOutlook(), which used to hold its own copy without the
     * giving statements.
     */
    private const GIVING_SITES_SQL = 'SELECT siteID FROM tblGivingEntry WHERE donorID = ? '
        . 'UNION SELECT siteID FROM tblGiftAidDeclaration WHERE donorID = ? '
        . 'UNION SELECT siteID FROM tblGivingStatementLog WHERE donorID = ? '
        . 'UNION SELECT cs.siteID FROM tblCountEnvelopes ce INNER JOIN tblCountSessions cs ON cs.countSessionID = ce.countSessionID '
        . 'WHERE ce.giverID = ?';

    /**
     * 🗣️ What each "acted on it" column means, in the words a member reads
     *    (#1018). Used only by the instructions fromPersonalDataCatalogue()
     *    makes for a second or later actor column, whose reason used to print
     *    the column's name in backticks. A column not listed here reads "the
     *    person who dealt with it", which is true of every actor column; a
     *    listed one says more. Never put a column name in the words.
     *
     * @var array<string, string> Column => "the person who ..." ending.
     */
    private const ACTOR_COLUMN_WORDS = [
        'createdByID'    => 'made it',
        'updatedByID'    => 'last changed it',
        'revokedByID'    => 'withdrew it',
        'grantedByID'    => 'gave it',
        'offboardedByID' => 'recorded somebody leaving',
        'rehiredByID'    => 'recorded somebody coming back',
    ];

    /**
     * 🛑 The ONLY tables where a whole row may be deleted because of a column
     *     that says the person acted on it. Each one was looked at on purpose
     *     and carries its reason. Adding to this list should feel uncomfortable.
     *
     * Everywhere else, "they acted on it" means the record stays and only
     * their number goes. This list is read by fromPersonalDataCatalogue() and
     * by tools/gdpr-coverage-selftest.php, so the rule and its test cannot
     * disagree about the exceptions.
     *
     * @var array<string, string> Table name => why deleting is right here.
     */
    public const DELETE_ON_ACTOR_COLUMN = [
        // 🪦 `tblEventRegistrations` LEFT THIS LIST on 3 November 2026 (#492
        //    part 3, migration 246). Its entry read "A child's medical
        //    details; deletion is the purpose", which was true of the row and
        //    missed the question this list is actually about: deletion on WHICH
        //    column. It was deleted on `submittedByUserID` — whoever typed the
        //    form in — so erasing a volunteer who had registered somebody
        //    else's child deleted that child's registration. The cure was not
        //    an exception but a column that says whose record it is,
        //    `registeredForUserID`, which is in LINK_COLUMNS' first group. The
        //    delete goes on that, so no exception is needed and this list is
        //    one shorter. See the instructions for this table above.
        // One line saying "this person opened this pastoral file". It is about
        // the person's own actions and nothing else, so it goes with them. The
        // pastoral case, and the notes of every visit, stay. It is listed here
        // because #535 put `viewerID` among the "acted on it" names.
        'tblCareAccessLog'      => 'A line saying this person opened a file; the pastoral case and its notes stay',
    ];

    /**
     * 🏁 Tables the table walk must never touch, because execute() deals with
     *     them itself as its LAST step (closeRequest()).
     *
     * `tblErasureRequest` is the request being worked on. The walk used to
     * delete it part way through (#510): the database then deleted every audit
     * line with it, the next audit line had no request to belong to, and the
     * run crashed with the person half erased and the record of it gone.
     *
     * Tried and rejected: giving it an ordinary 'anonymise' instruction.
     * processEntry() always empties the matched column, so `userID` would be
     * emptied in the middle of the run. If a later step then failed, the
     * erasure page would find no account on the request and it could never be
     * run again.
     *
     * The same goes for `processedByID` on OTHER people's requests, which
     * names the erased person when they were the administrator who handled
     * one. closeRequest() empties that too, in the same last step, rather
     * than an instruction of its own: an instruction on this table would
     * break the rule above, and would show the person a second, confusing
     * line for this table under "what we hold about you".
     *
     * @var string[]
     */
    public const FINAL_STEP_TABLES = ['tblErasureRequest'];

    /**
     * ⏱️ How long a request must have shown no sign of a run before it may be
     *    put back from "processing" (putBackStuckRequest()).
     *
     * A quarter of an hour. A run refreshes its sign of life at least once a
     * minute (stillGoing()), and a web host kills a page long before fifteen
     * minutes, so a request this quiet has no run behind it.
     */
    public const STUCK_AFTER_MINUTES = 15;

    /**
     * 🧪 Tables with no single column that can be matched against a person,
     *     which a dedicated step erases instead. Table name => that step.
     *
     * The derived route leaves these alone on purpose.
     * tools/gdpr-coverage-selftest.php proves each step exists, is called
     * from execute() before the table walk, and has a matching block in the
     * data export.
     *
     * @var array<string, string>
     */
    public const DEDICATED_STEP_TABLES = [
        // #498: a list entry only means "this person" together with its tableName.
        'tblDemoDataRegister' => 'eraseDemoDataRegisterEntries',
        // #592: a person is in these three only as an e-mail ADDRESS, in a
        // list of addresses separated by commas. No account number is there
        // to match on. The mail queue's two tables are handled by one step
        // (a waiting message and its attached files go together).
        'tblMailQueue'        => 'eraseMailQueueMessages',
        'tblMailQueueFiles'   => 'eraseMailQueueMessages',
        // #234: the send log. It has always had this step; it had no entry
        // in the written list, so nothing would have noticed the step being
        // removed.
        'tblEmailLog'         => 'eraseEmailLogRecipients',
        // #1064 (D-199): a merge's side rows say which account was merged into
        // which, and the duplicate's holds the addresses it had when merged. The
        // generic walk would DELETE them by account number, which would lose the
        // map a retried erasure needs to find what was merged in. Listed here
        // so that the walk keeps off it. The step named is NOT what empties
        // the side rows' addresses: it deals with the merged-in ACCOUNT rows.
        // The addresses are emptied when the request closes (closeRequest()),
        // after every search by them has succeeded, which
        // tools/gdpr-coverage-selftest.php section 10b pins and
        // tools/account-merge-selftest.php I18e drives; the two account
        // numbers stay.
        'tblAccountMergeSide' => 'eraseMergeRecords',
    ];

    /**
     * 📚 Turn the written list of personal data into erasure instructions.
     *
     * The written list says WHICH tables hold personal information and WHAT
     * should happen to each. This works out HOW: which column ties a row to a
     * person, and which of the eraser's own actions matches the decision.
     *
     * The four decisions map like this:
     *
     *   erase        -> delete     remove the rows outright
     *   unlink       -> anonymise  keep the row, empty the column naming the person
     *   retain       -> retain     keep it, and record in the audit trail that it
     *                              was kept and why
     *   not-personal -> skipped    nothing to do
     *
     * A table already handled by hand is left alone: the hand-written entry
     * wins, because it was written for a reason. So are the tables in
     * FINAL_STEP_TABLES and DEDICATED_STEP_TABLES.
     *
     * ONE INSTRUCTION PER PERSON COLUMN (#492, 11 October 2026). An
     * instruction matches rows on one column. The derived route used to build
     * ONE instruction per table, matched on the first person column the list
     * named, and emptied the others only on the rows that matched there. So a
     * room-hire poster somebody else created and this person last changed
     * kept their number. Now:
     *
     *   unlink   one "empty it" instruction for EVERY person column listed;
     *   erase    delete on the first, then "empty it" for every OTHER listed
     *            column that says the person acted on the record (their own
     *            rows go; rows they merely worked on stay);
     *   retain   kept on the first, then "empty it" for every other listed
     *            "acted on it" column. The record that must be kept is not
     *            touched: only the number of whoever HANDLED it goes.
     *
     * So for a table handled here, naming a person column in the written
     * list is all it takes for that column to be dealt with.
     *
     * EVERY OTHER TABLE GETS AN INSTRUCTION. Until 11 October 2026 (#535) a
     * table marked "erase" or "unlink" whose listed columns held no name this
     * method recognised was simply passed over: no instruction, no audit
     * line, nothing. Eight tables were in that state while the written list
     * promised they were dealt with. Now such a table gets a 'refuse'
     * instruction, which processEntry() writes down as a failed step. The
     * written list has to be made true instead (give the table a real person
     * column, or mark it "retain" with the honest reason), and
     * tools/gdpr-coverage-selftest.php fails until it is.
     *
     * @param array<int, array<string, mixed>> $handWritten Already-handled entries.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function fromPersonalDataCatalogue(array $handWritten): array
    {
        $file = __DIR__ . DIRECTORY_SEPARATOR . 'personal-data-catalogue.php';

        // 🛑 REFUSE, rather than quietly erasing less. Both of these used to
        //    `return []`, which looks harmless and is not: the written
        //    instructions would still run, every table that depends on the
        //    derived route would be left untouched, and the request would be
        //    recorded as COMPLETED. A person told their data was erased, with
        //    most of it still there, is the worst outcome this class has.
        //
        //    So an erasure stops here instead. The caller turns this into a
        //    failed step and puts the request back to 'pending_review', which
        //    is the behaviour for any other reason a run cannot finish — see
        //    the @throws note on eraseUser(). Found by the Codex review of
        //    this file, 27 October 2026.
        //
        //    catalogueSummary() below is deliberately NOT like this: it only
        //    counts entries for showing on a page, erases nothing, and a page
        //    that cannot show a count should not take the portal down.
        if (is_readable($file) === false) {
            throw new \RuntimeException(
                'the list of where personal information lives (_core/personal-data-catalogue.php) '
                . 'could not be read, so an erasure would miss every table that depends on it. '
                . 'Nothing was erased in this step. Restore that file and run the request again.'
            );
        }
        $catalogue = require $file;
        if (is_array($catalogue) === false) {
            throw new \RuntimeException(
                'the list of where personal information lives (_core/personal-data-catalogue.php) '
                . 'did not give back a list, so an erasure would miss every table that depends on '
                . 'it. Nothing was erased in this step.'
            );
        }

        $alreadyHandled = [];
        foreach ($handWritten as $entry) {
            $alreadyHandled[(string) ($entry['table'] ?? '')] = true;
        }

        $entries = [];

        foreach ($catalogue as $table => $meta) {
            $table = (string) $table;
            if (isset($alreadyHandled[$table]) === true
                || in_array($table, self::FINAL_STEP_TABLES, true) === true
                || isset(self::DEDICATED_STEP_TABLES[$table]) === true
            ) {
                continue;
            }

            $decision = (string) ($meta['decision'] ?? '');
            if ($decision === 'not-personal') {
                continue;
            }

            $columns = (array) ($meta['columns'] ?? []);
            $reason  = (string) ($meta['reason'] ?? '');

            // Which columns tie a row to a person? Every name on the one
            // shared list that this table has, in that list's order. The
            // FIRST is the one a delete or a "keep" matches on: "about the
            // person" names come first on the list, so they win over "acted
            // on it" names.
            $links = array_values(array_intersect(self::LINK_COLUMNS, $columns));
            $link  = $links[0] ?? '';

            // The "acted on it" columns beyond the first: each gets its own
            // "empty it" instruction after a delete or a keep (see this
            // method's docblock). Built here once, used by both branches.
            $alsoActedOn = [];
            foreach (array_slice($links, 1) as $other) {
                if (in_array($other, self::ACTOR_COLUMNS, true) === true) {
                    $alsoActedOn[] = [
                        'table'    => $table,
                        'userCol'  => $other,
                        'action'   => 'anonymise',
                        'nullCols' => [],
                        // 🗣️ #1018: a member reads this reason on Request
                        //    erasure and My data. It used to name the column
                        //    in backticks ("only who handled it
                        //    (`grantedByID`) is detached"), which means
                        //    nothing to them. The column is `$other`, named
                        //    here and in the audit trail (processEntry()
                        //    writes userCol), never in the words.
                        'reason'   => 'somebody else\'s record of this kind is kept as it is; only the link to you, as the '
                            . 'person who ' . (self::ACTOR_COLUMN_WORDS[$other] ?? 'dealt with it') . ', is removed',
                    ];
                }
            }

            if ($decision === 'retain') {
                // Nothing is changed. The point of the entry is that the audit
                // trail records the decision.
                //
                // The matched column used to be written here as `userID` for
                // every kept table. Three of the four have no such column, so
                // the look-up failed and the audit line said "table missing"
                // about a table that exists and a record that was kept. Now it
                // is the table's real person column, or empty when the table
                // has none - and processEntry() then says so instead of
                // looking.
                $entries[] = [
                    'table'    => $table,
                    'userCol'  => $link,
                    'action'   => 'retain',
                    'nullCols' => [],
                    'reason'   => $reason . (isset($meta['period']) === true
                        // Was ' (kept for ' . period . ')', which read "kept for
                        // as required by safeguarding policy" for half the list.
                        ? ' (how long it is kept: ' . (string) $meta['period'] . ')'
                        : ''),
                ];
                foreach ($alsoActedOn as $entry) {
                    $entries[] = $entry;
                }
                continue;
            }

            if ($link === '') {
                // The written list promises to erase or unlink this table and
                // names no column that could find the person in it. Refuse
                // out loud rather than pass over it (see this method's
                // docblock). Event registrations were once the worst example;
                // they now record who submitted them (migration 191).
                $entries[] = [
                    'table'    => $table,
                    'userCol'  => '',
                    'action'   => 'refuse',
                    'nullCols' => [],
                    'reason'   => 'the written list says "' . $decision . '" but names no column that '
                        . 'ties this table to an account, so the person cannot be found in it',
                ];
                continue;
            }

            if ($decision === 'erase') {
                // 🛑 Never delete a whole row because of a column that only
                //    says the person ACTED on it, unless the table is one of
                //    the reviewed exceptions. Refused here, by construction,
                //    so that a careless "erase" in the written list cannot
                //    destroy somebody else's record.
                if (in_array($link, self::ACTOR_COLUMNS, true) === true
                    && isset(self::DELETE_ON_ACTOR_COLUMN[$table]) === false
                ) {
                    $entries[] = [
                        'table'    => $table,
                        'userCol'  => $link,
                        'action'   => 'refuse',
                        'nullCols' => [],
                        'reason'   => 'the written list says "erase", but the only link to a person is `'
                            . $link . '`, which says they acted on the record. Deleting it would destroy '
                            . 'somebody else\'s record',
                    ];
                    continue;
                }

                $entries[] = [
                    'table'    => $table,
                    'userCol'  => $link,
                    'action'   => 'delete',
                    'nullCols' => [],
                    'reason'   => $reason,
                ];
                foreach ($alsoActedOn as $entry) {
                    $entries[] = $entry;
                }
                continue;
            }

            // 'unlink' - keep what was made, remove who made it. One
            //  instruction for EVERY person column the list names, each
            //  matching on its own column.
            //
            //  (This used to be one instruction, matched on the first column
            //  and emptying the rest "only on those rows". The comment here
            //  said that stopped a second column still naming the person. It
            //  did the opposite for any row that matched the second column
            //  and not the first: #492.)
            foreach ($links as $column) {
                $entries[] = [
                    'table'    => $table,
                    'userCol'  => $column,
                    'action'   => 'anonymise',
                    'nullCols' => [],
                    'reason'   => $reason,
                ];
            }
        }

        return $entries;
    }

    /**
     * 🔍 Which of a table's columns the database will actually allow to be empty.
     *
     * Asked of the database rather than read from the schema file, because the
     * database is what will refuse. A schema file can be out of step with a
     * customer's actual database - an upgrade that half ran, a column somebody
     * changed by hand - and being wrong here means an erasure request stops
     * part way through.
     *
     * Answers are remembered for the life of the request. An erasure walks more
     * than a hundred tables, and asking the same question twice for each of
     * them would be wasteful on shared hosting.
     *
     * Returns an empty list if the question cannot be asked at all. That is the
     * safe direction: nothing is emptied, nothing throws, and the audit trail
     * records that nothing could be done.
     *
     * @param \mysqli $db    Open database connection.
     * @param string  $table The table to ask about.
     *
     * @return string[] Column names that are allowed to be empty.
     */
    private static function nullableColumns(\mysqli $db, string $table): array
    {
        static $remembered = [];

        if (isset($remembered[$table]) === true) {
            return $remembered[$table];
        }

        $columns = [];

        try {
            $stmt = $db->prepare(
                'SELECT COLUMN_NAME FROM information_schema.COLUMNS '
                . 'WHERE TABLE_SCHEMA = DATABASE() '
                . '  AND TABLE_NAME = ? '
                . "  AND IS_NULLABLE = 'YES'"
            );
            if ($stmt !== false) {
                $stmt->bind_param('s', $table);
                $stmt->execute();
                $result = $stmt->get_result();
                while ($row = $result->fetch_assoc()) {
                    $columns[] = (string) $row['COLUMN_NAME'];
                }
                $stmt->close();
            }
        } catch (\Throwable $e) {
            // Deliberately swallowed. An empty list means "empty nothing",
            // which is safe; the caller writes that fact into the audit trail.
            $columns = [];
        }

        $remembered[$table] = $columns;

        return $columns;
    }

    /**
     * 📏 How many tables the written list covers, and how they break down.
     *
     * Used by the erasure page so an administrator can see the scale of what is
     * about to happen before they agree to it.
     *
     * @return array<string, int>
     */
    public static function catalogueSummary(): array
    {
        $file = __DIR__ . DIRECTORY_SEPARATOR . 'personal-data-catalogue.php';
        if (is_readable($file) === false) {
            return [];
        }
        $catalogue = require $file;
        if (is_array($catalogue) === false) {
            return [];
        }

        $counts = [];
        foreach ($catalogue as $meta) {
            $decision = (string) ($meta['decision'] ?? 'unknown');
            $counts[$decision] = ($counts[$decision] ?? 0) + 1;
        }
        return $counts;
    }

    /**
     * 🗑️ Run the erasure for one request.
     *
     * The caller must have moved the request to `processing` first (this
     * class does not claim a request; the erasure page does, so that two
     * administrators cannot run the same one at once).
     *
     * The order, and why:
     *   1. Read the person's email address, while the account still has it.
     *   2. The Demo Data step (#498). It stops everything by itself if it
     *      fails, and puts the request back; see its own docblock.
     *   2b. The giving-records step (keepGivingRecords()). It copies the
     *      donor's name and address to where they are kept for tax reasons,
     *      so it MUST run before the walk empties the account, and it too
     *      stops everything if it fails.
     *   3. Every instruction in catalogue(), then the dedicated steps
     *      (giving statements, the email send log, the person's photo). A
     *      step that fails is written down and the rest still run.
     *   4. LAST, the request itself: closed if no step failed, put back to
     *      `pending_review` untouched if any did.
     *
     * While it works it refreshes the request's "a run is going" moment about
     * once a minute (stillGoing()), which is what lets a request whose run
     * was killed by the web host be told apart from one still running.
     *
     * It used to return true or false for "did anything change", and its only
     * caller ignored the answer and reported success whatever had happened.
     *
     * @param int      $requestId     The erasure request being carried out.
     * @param int      $userId        The account to erase.
     * @param int|null $processedByID The administrator who pressed the button.
     *   Not recorded on the request when it is the person being erased.
     *
     * @return array{changed: bool, steps: int, failed: int} `changed`: at
     *   least one row or file was deleted or emptied. `steps`: how many steps
     *   ran. `failed`: how many of them could not be done; 0 means the request
     *   is now `completed`, anything else means it is back at `pending_review`.
     *
     * @throws \RuntimeException When the run had to stop before the end (the
     *   audit trail could not be written, or the request could not be put
     *   back). The message says, in plain words, what state the request is in.
     */
    public static function execute(int $requestId, int $userId, ?int $processedByID = null): array
    {
        self::allowTimeForTheRun();

        $db = App::db();

        // 🧑‍⚖️ #724 — THE LINES A PERSON HAS TO DECIDE ABOUT, CHECKED FIRST, AND
        //    NOTHING IS CHANGED IF ANY IS STILL UNDECIDED.
        //
        //    THE POSITION IS LOAD-BEARING, and it is #709's ordering trap in a
        //    new place. The table walk EMPTIES the account columns these rows
        //    are found by (`bookedByID`, `presenterID`, `userID` …), so a check
        //    made after the walk would find nothing to review — every time —
        //    and the review page would go blank the moment a run had been
        //    attempted, leaving a request that could never be finished. Before
        //    anything changes, a refusal costs a retry; after the walk it would
        //    cost the rows for ever.
        //
        //    It is deliberately NOT a step among the others: it returns here,
        //    so a refusal leaves the person's records exactly as they were.
        //
        //    ⚠️ NO LINE IS WRITTEN WHEN THE REVIEW HAS NOTHING OUTSTANDING.
        //       The review is not one of the catalogue's instructions, so
        //       "every instruction writes one line" (rule 1 of THE POLICY at
        //       the top of this file) does not reach it, and a line per clean
        //       run would shift every step count in
        //       tools/gdpr-eraser-selftest.php for no fact that the closing
        //       line does not already imply: `closeRequest()` asks the same
        //       question again inside the transaction that closes the request,
        //       so a CLOSED request cannot have an undecided line.
        // 🔀 #1064 round 5: a request naming an account that was MERGED AWAY.
        //    Its records now belong to the account it was merged into, and an
        //    erasure of that account follows the merge; an erasure of this
        //    number alone would reach only its kept history and leave the
        //    person's live records behind, reported as done. No page can file
        //    one (the person cannot sign in to it, and offboarding refuses it
        //    through AccountGuard), so only a row written by hand reaches
        //    here. Refused before anything changes, with the number to use.
        try {
            $mergedIntoAccount = AccountMerge::survivorOf($db, $userId);
        } catch (\Throwable $e) {
            throw self::stopped($db, $requestId, $e);
        }
        if ($mergedIntoAccount !== null) {
            try {
                self::asOneStep(
                    $db,
                    static fn (): string => self::refuseMergedAway($db, $requestId, $mergedIntoAccount)
                );
            } catch (\Throwable $e) {
                throw self::stopped($db, $requestId, $e);
            }
            self::putBackToPendingReview($db, $requestId);

            return ['changed' => false, 'steps' => 1, 'failed' => 1, 'handWorkOnly' => []];
        }

        // 🔐 The only administrator. Asked here as well as when the request was
        //    filed, because the other administrator may have left since, and
        //    asked before anything is changed: the walk below switches the
        //    account off and clears its rights, and after that there would be
        //    nobody to press the button that puts it right.
        try {
            $lastAdministrator = self::whyLastAdministrator($userId, $db);
            if ($lastAdministrator !== null) {
                self::asOneStep($db, static fn (): string => self::refuseLastAdministrator($db, $requestId));
            }
        } catch (\Throwable $e) {
            throw self::stopped($db, $requestId, $e);
        }
        if ($lastAdministrator !== null) {
            self::putBackToPendingReview($db, $requestId);

            return ['changed' => false, 'steps' => 1, 'failed' => 1, 'handWorkOnly' => []];
        }

        $notReviewedYet = ErasureReview::whyNotReadyToClose($db, $requestId, $userId);
        if ($notReviewedYet !== '') {
            try {
                self::asOneStep(
                    $db,
                    static fn (): string => self::refuseUntilReviewed($db, $requestId, $notReviewedYet)
                );
            } catch (\Throwable $e) {
                throw self::stopped($db, $requestId, $e);
            }
            $status = self::putBackToPendingReview($db, $requestId);
            if ($status !== 'pending_review') {
                throw new \RuntimeException(
                    'Erasure request #' . $requestId . ' was not run, because lines of free text are waiting for '
                    . 'somebody to decide about them, and the request could NOT be put back to pending review '
                    . 'afterwards. It has to be set back by hand before it can be run again. Nothing was erased.'
                );
            }

            return [
                'changed' => false,
                'steps'   => 1,
                'failed'  => 1,
                // Nothing for anybody to do OUTSIDE the portal: the work left
                // is a decision made INSIDE it, on the review page. Keeping
                // this empty is what stops "Dealt with by hand" closing such a
                // request — `finishByHand()` requires every failure of the run
                // to be one no further run can clear, and this one clears the
                // moment somebody decides.
                'handWorkOnly' => [],
            ];
        }
        // 🗂️ The table a decision is kept in arrives with migration 242, and
        //    files reach a server before anybody presses "Run migrations"
        //    (#694). The check above answers "ready" in that case ON PURPOSE,
        //    because refusing would block every erasure on such a server — the
        //    blocked-recovery shape of #697. What it must not do is pass in
        //    silence, so the run records that the review could not be checked.
        $reviewUncheckable = ErasureReview::decisionsTableExists($db) === false;

        // 📧 #234 — the address has to be read BEFORE the table walk empties
        //    it on the account row; the email-log step needs it to search by.
        try {
            $erasedEmail = self::addressToScrub($db, $requestId, $userId);
            // 🔀 #1064 (D-199): every account number merged INTO this one is
            //    the same person. History under those numbers is never
            //    reassigned by a merge, so the erasure follows the merge: each
            //    merged-in number is walked below as well, and mail to the
            //    address each held when it was merged is found by that address.
            //    Read ONCE, here, before anything changes.
            $mergedIn = AccountMerge::mergedIntoWithAddresses($db, $userId);
            // 📧 Round 5: EVERY other address the merge machinery recorded for
            //    this person, because mail was sent to each: this account's
            //    address before somebody else changed it (D-200; the start notice
            //    of any merge request went there, completed or not), and each
            //    merged-in account's address at merge and before such a change.
            //    The send log and the mail queue keep a recipient only as text,
            //    so each is searched by each address.
            //    Round 12: each address ONCE whatever its capitals (as
            //    `AccountMerge::heldByOthers()` compares them), so one address
            //    is never searched, or counted as skipped, twice.
            $otherAddresses = [];
            $seenAddress    = [mb_strtolower($erasedEmail) => true];
            foreach (array_merge(self::earlierAddressOf($db, $userId), self::replacedAddressesOf($db, $requestId, $userId), ...array_values($mergedIn)) as $address) {
                if ($address !== '' && isset($seenAddress[mb_strtolower($address)]) === false) {
                    $seenAddress[mb_strtolower($address)] = true;
                    $otherAddresses[] = $address;
                }
            }
            // 🚫 Round 7: NEVER an address another account holds NOW. An
            //    address the person gave up can be taken by somebody else, and
            //    mail to it is then indistinguishable from theirs: searching it
            //    destroyed a different person's waiting mail and send-log line
            //    (measured by the independent check, for people never merged).
            //    Such an address is left out, and a line says so.
            $takenAddresses = AccountMerge::heldByOthers($db, $otherAddresses, array_merge([$userId], array_keys($mergedIn)));
            $otherAddresses = array_values(array_diff($otherAddresses, $takenAddresses));
            // 🚫 Round 11: the SAME rule for the main address. On a later run
            //    it comes from the request (the account row holds the made-up
            //    one), and the request's address can have passed to another
            //    account in between: searching it erased that account's
            //    send-log line (measured by the independent check). It is
            //    counted with the others in the closing line, and its two
            //    steps are replaced by two lines saying it was skipped on
            //    purpose (round 12: they used to run with no address and
            //    record "no email address is known", which was untrue).
            $mainAddressTaken = false;
            if ($erasedEmail !== '' && AccountMerge::heldByOthers($db, [$erasedEmail], array_merge([$userId], array_keys($mergedIn))) !== []) {
                $takenAddresses[] = $erasedEmail;
                $mainAddressTaken = true;
            }
            // 🚩 Round 7: an account the merge record says was merged into this
            //    one but which is no longer as the merge closed it. Only a
            //    hand-written change can do that now; its old records may be
            //    this person's or somebody else's, so it is a FAILED step that
            //    says which account, never a silent skip.
            $reopenedIn = AccountMerge::reopenedInto($db, $userId);
        } catch (\Throwable $e) {
            throw self::stopped($db, $requestId, $e);
        }

        // 🧪 #498 — the Demo Data page's list entries for this person. Runs
        //    BEFORE the catalogue, because it finds membership entries through
        //    the person's tblUserSites rows and the catalogue deletes those.
        //    Deliberately OUTSIDE the try below: on a failure it puts the
        //    request back and throws its own carefully worded message, and
        //    that behaviour was settled over five review rounds.
        $changed = self::eraseDemoDataRegisterEntries($requestId, $userId) > 0;

        // 🧾 The giving records an organisation keeps WITH the donor's name
        //    for tax reasons (roll-out package A2b). BEFORE the catalogue,
        //    because it reads the name and address and the catalogue's last
        //    instruction empties them. Outside the try below for the same
        //    reason as the Demo Data step: if it fails it puts the request
        //    back and throws its own message, and NOTHING after it runs. A
        //    failed step normally lets a run carry on; here that would empty
        //    the account and destroy the very name this step exists to keep.
        if (self::keepGivingRecords($requestId, $userId) === true) {
            $changed = true;
        }

        $steps  = 2; // the Demo Data step and the giving-records step; each succeeded or we would not be here
        $failed = 0;
        $status = '';

        try {
            // Each step runs inside its own small transaction (see
            // asOneStep()), so what a step changed and the audit line that
            // says so are saved together or not at all.
            $outcomes = [];
            $lastBeat = time();
            // 🗂️ #724: the database is behind the files, so the review could
            //    not be checked. A line rather than a failure: a failure would
            //    stop every erasure on a server waiting for its upgrade, and
            //    this run is otherwise perfectly able to do its work.
            if ($reviewUncheckable === true) {
                $outcomes[] = self::asOneStep(
                    $db,
                    static fn (): string => self::noteReviewNotChecked($db, $requestId)
                );
            }
            // ✉️ #592 — mail still WAITING to be sent to this person, and
            //    then (#234) their address in the send log. Both find the
            //    person by the e-mail address read above, not by an account
            //    number. BEFORE the catalogue: once an erasure has started,
            //    nothing more should be sent to the person, and the mail
            //    job may run at any moment.
            //    (The send-log step used to run after the catalogue. Nothing
            //    in it depends on the order; it moved up so that every step
            //    that works by address sits in one place, where
            //    tools/gdpr-coverage-selftest.php looks for it.)
            if ($mainAddressTaken === true) {
                $outcomes[] = self::asOneStep($db, static fn (): string => self::noteMainAddressTaken($db, $requestId, 'tblMailQueue', 'the mail queue'));
                $outcomes[] = self::asOneStep($db, static fn (): string => self::noteMainAddressTaken($db, $requestId, 'tblEmailLog', 'the send log'));
            } else {
                $outcomes[] = self::asOneStep($db, static fn (): string => self::eraseMailQueueMessages($requestId, $erasedEmail));
                $outcomes[] = self::asOneStep($db, static fn (): string => self::eraseEmailLogRecipients($requestId, $erasedEmail));
            }
            // 🔀 #1064: the same two steps for every address this person held
            //    before (D-200) and each MERGED-IN account held when it was
            //    merged (its own row now holds a placeholder, so its current
            //    address would find nothing). Those remembered addresses are
            //    emptied only when the request closes (`closeRequest()`), so a
            //    run that fails anywhere leaves them for the next run to search
            //    by again (round 9). Only when there is such an address, so an
            //    ordinary erasure's steps are unchanged.
            foreach ($otherAddresses as $formerAddress) {
                $outcomes[] = self::asOneStep($db, static fn (): string => self::eraseMailQueueMessages($requestId, $formerAddress));
                $outcomes[] = self::asOneStep($db, static fn (): string => self::eraseEmailLogRecipients($requestId, $formerAddress));
            }
            if ($takenAddresses !== []) {
                $taken = count($takenAddresses);
                $outcomes[] = self::asOneStep($db, static fn (): string => self::noteAddressesTaken($db, $requestId, $taken));
            }
            if ($reopenedIn !== []) {
                $outcomes[] = self::asOneStep($db, static fn (): string => self::refuseReopenedMerge($db, $requestId, $reopenedIn));
            }
            // 🗺️ #1067 (D-209) — the remembered map positions of the addresses
            //    held for this person. BEFORE the walk AND BEFORE
            //    the merged-in accounts' details are emptied, and that is
            //    load-bearing (#709's ordering trap): the walk empties
            //    `displayAddress`, the hosts' meeting-place addresses and their
            //    link to the host, and `eraseMergeRecords()` empties a merged-in
            //    account's own address, which are the only way to find these
            //    rows — nothing on a remembered position says whose it is. Run
            //    after either it would find nothing and write "none".
            //
            //    IT THROWS ON A FAILURE, where every other step above and below
            //    answers STEP_FAILED. A failed step lets the walk carry on and
            //    empty the addresses, so the next run would find nothing and
            //    the request would close as "completed" with the positions
            //    still there: the silent-success shape. Thrown, the outer catch
            //    stops the run, puts the request back and nothing after this
            //    point has run. A SECOND run that finds nothing is therefore
            //    correct: the first run's step committed, with its audit line,
            //    before any later step could fail.
            //
            //    It is NOT in DEDICATED_STEP_TABLES, on purpose (the #707
            //    precedent, eraseAuditTrailAboutPerson()): that list means "the
            //    whole table is erased by a step and handed over in the data
            //    copy", and here only the matching rows go while every other
            //    row is kept for the D-182 period.
            // 📬 Mailercloud: this person's address, if it was ever sent to an
            //    organisation's Mailercloud list, is removed THERE first. Before
            //    the walk deletes the row that remembers which address was sent.
            //    It THROWS on a failure (like the step below): a failed step
            //    would let the walk carry on, the row would be deleted, and the
            //    request would close as completed with the person still in an
            //    outside company's list.
            $outcomes[] = self::asOneStep(
                $db,
                static fn (): string => self::eraseMailercloudContacts($db, $requestId, array_merge([$userId], array_keys($mergedIn)))
            );
            $outcomes[] = self::asOneStep(
                $db,
                static fn (): string => self::eraseRememberedMapPositions($db, $requestId, array_merge([$userId], array_keys($mergedIn)))
            );
            // 🖼️ D-282: the private ORIGINALS of the pictures this person uploaded to a noticeboard (they still hold
            //    where the photo was taken) are deleted; the cleaned posters stay. BEFORE the walk, because the walk
            //    empties `createdByID`, the only thing that says whose an upload is, and a later run would then find
            //    nothing while the originals were still on disk. It THROWS on a failure, like the steps above.
            $outcomes[] = self::asOneStep(
                $db,
                static fn (): string => self::eraseNoticeboardOriginals($db, $requestId, array_merge([$userId], array_keys($mergedIn)))
            );
            // 💡 #1257 B4: notices this person SUGGESTED that nobody approved yet are theirs alone, so they are deleted with their
            //    pictures. BEFORE the walk for the same reason as above: the walk empties `suggestedByID`, the only thing saying
            //    whose a suggestion is. An approved notice is the organisation's and only loses the number.
            $outcomes[] = self::asOneStep(
                $db,
                static fn (): string => self::eraseNoticeboardSuggestions($db, $requestId, array_merge([$userId], array_keys($mergedIn)))
            );
            if ($mergedIn !== []) {
                $outcomes[] = self::asOneStep($db, static fn (): string => self::eraseMergeRecords($requestId, array_keys($mergedIn)));
            }
            // 📜 #707 — the values an audit-trail row kept ABOUT this person.
            //    BEFORE the walk, and that is load-bearing: it finds rows about
            //    their MEMBERSHIPS by looking the membership rows up, and the
            //    walk DELETES those. Run after it and that half matches nothing
            //    while the audit line still says the step ran — #709's ordering
            //    trap in a new place.
            //
            //    #717 made that MORE load-bearing, not less: the step now looks
            //    up FOUR membership tables (tblUserSites, tblUserDepts,
            //    tblUserGroups, tblUserRoles) and the walk deletes the person's
            //    rows from every one of them, each with `'action' => 'delete'`
            //    on `userID`. So there are now four ways for a reordering to
            //    make this step quietly find nothing.
            $outcomes[] = self::asOneStep($db, static fn (): string => self::eraseAuditTrailAboutPerson($requestId, $userId));
            foreach (array_keys($mergedIn) as $mergedId) {
                $outcomes[] = self::asOneStep($db, static fn (): string => self::eraseAuditTrailAboutPerson($requestId, $mergedId));
            }
            // 🔀 #1064 round 5: ONE walk, each instruction run for this account
            //    and then for every account merged into it before the NEXT
            //    instruction. Two walks one after the other broke #709's guard:
            //    the second walk's care-visit step matches through tblCareCase,
            //    which the FIRST walk had already changed, so the guard rightly
            //    refused it and the run failed. Interleaved, every look-up through
            //    a parent table happens before any instruction for that table, on
            //    both numbers, exactly as the pinned order means it to. The
            //    account ROW is skipped for a merged-in number: the merge emptied
            //    and closed it, and the erasure's made-up address is per request,
            //    so a second account given it would break the address column's
            //    unique key.
            foreach (self::catalogue() as $entry) {
                $outcomes[] = self::asOneStep(
                    $db,
                    static fn (): string => self::processEntry($db, $requestId, $userId, $entry)
                );
                if ((string) $entry['table'] !== 'tblUsers') {
                    foreach (array_keys($mergedIn) as $mergedId) {
                        $outcomes[] = self::asOneStep(
                            $db,
                            static fn (): string => self::processEntry($db, $requestId, $mergedId, $entry)
                        );
                    }
                }
                $lastBeat = self::stillGoing($db, $requestId, $lastBeat);
            }
            // 🧾 Giving statements (#440 Q5): the rendered PDFs, then the
            //    address each was mailed to. Two steps, two audit lines.
            $giving = self::asOneStep($db, static fn (): array => self::eraseGivingStatementFiles($requestId, $userId));
            foreach ($giving as $outcome) {
                $outcomes[] = $outcome;
            }
            // 🖼️ The person's photo: the image file, and the two columns on
            //    the account that say where it is.
            $outcomes[] = self::asOneStep($db, static fn (): string => self::eraseProfileImages($requestId, $userId));
            // ⏳ Giving records that were ALREADY past their keep-until date
            //    when this run met them. Cleared here, after the walk,
            //    because the routine that clears refuses until the account
            //    has really been emptied, and one instruction of the walk is
            //    what empties it. (They were first cleared inside the
            //    giving-records step, before the account was emptied. That
            //    is exactly the order the guard now forbids.)
            foreach (self::$dueAtErasure as $keptDonorId) {
                $outcomes[] = self::clearGivingRecordDueAtErasure($db, $requestId, $keptDonorId);
            }
            self::$dueAtErasure = [];

            foreach ($outcomes as $outcome) {
                $steps++;
                if ($outcome === self::STEP_FAILED) {
                    $failed++;
                } elseif ($outcome === self::STEP_CHANGED) {
                    $changed = true;
                }
            }

            if ($failed === 0) {
                self::closeRequest($db, $requestId, $userId, $processedByID, $steps, 0, [], count($takenAddresses));

                return [
                    'changed' => $changed,
                    'steps'   => $steps,
                    'failed'  => 0,
                    // Nothing failed, so nothing is left for anybody to do by
                    // hand. Present on BOTH return paths so a caller never has
                    // to test whether the key is there (#710).
                    'handWorkOnly' => [],
                ];
            }

            // At least one step failed. The request goes back exactly as it
            // was - account number, name, address and notes all still on it -
            // so that running it again finds the person and the address.
            $status = self::putBackToPendingReview($db, $requestId);
            self::logAudit(
                $db,
                $requestId,
                'failed',
                'tblErasureRequest',
                null,
                $failed . ' of ' . $steps . ' steps failed, so the request was not closed. '
                . self::statusSentence($status)
            );
        } catch (\Throwable $e) {
            throw self::stopped($db, $requestId, $e);
        }

        if ($status !== 'pending_review') {
            throw new \RuntimeException(
                'Erasure request #' . $requestId . ': ' . $failed . ' of ' . $steps . ' steps failed. '
                . self::statusSentence($status)
            );
        }

        return [
            'changed' => $changed,
            'steps'   => $steps,
            'failed'  => $failed,
            // 🖐️ The steps whose only remaining answer is work outside the
            //    portal (#710). `finishByHand()` compares its SIZE with
            //    `failed`: equal means every failure of this run is permanent
            //    and the request can be closed with a record of who did the
            //    work; anything else means something recoverable also failed
            //    and running the request again is still the right answer.
            'handWorkOnly' => self::$onlyHandWorkLeft,
            // #1064 round 8: for `finishByHand()`'s closing line.
            'addressesNotSearched' => count($takenAddresses),
        ];
    }

    /**
     * The least time a run is given (#591). A run does dozens of statements and
     * file deletions; PHP's usual 30 seconds could cut it off on slower
     * hosting, leaving the request at "processing". The same figure as the
     * database upgrade asks for. A host that will not allow the change keeps
     * its own limit, and the request can be put back and run again.
     */
    public const RUN_SECONDS = 900;

    /** Ask PHP for enough time, without the autoloader (some self-tests load this class by hand). */
    private static function allowTimeForTheRun(): void
    {
        if (class_exists(__NAMESPACE__ . '\\TimeLimit') === false) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'TimeLimit.php';
        }
        TimeLimit::atLeast(self::RUN_SECONDS);
    }

    /**
     * 🚫 The line written when an earlier address of this person's is held by
     *    another account now (#1064 round 7). A count, never the address.
     */
    private static function noteAddressesTaken(\mysqli $db, int $requestId, int $taken): string
    {
        self::logAudit(
            $db,
            $requestId,
            'skip',
            'tblEmailLog',
            null,
            $taken . ' address(es) this person held before are another account\'s now, so the send log and the mail '
            . 'queue were not searched by them: mail to those addresses cannot be told from mail to whoever holds them now'
        );

        return self::STEP_UNCHANGED;
    }

    /**
     * 🚩 The failed step when an account merged into this one has been changed
     *    since (#1064 round 7). Account numbers only. Not recorded as hand work:
     *    `self::$onlyHandWorkLeft` has ONE writer by a standing rule (#710), so
     *    this stays an ordinary failure until a person has looked.
     *
     * @param list<int> $reopened
     */
    private static function refuseReopenedMerge(\mysqli $db, int $requestId, array $reopened): string
    {
        self::logAudit(
            $db,
            $requestId,
            'failed',
            'tblAccountMergeSide',
            null,
            'account(s) #' . implode(', #', $reopened) . ' were merged into this one, but have been changed since, so '
            . 'they may be somebody else\'s now: nothing under their numbers was erased. A person must look at them '
            . 'before this request can be completed'
        );

        return self::STEP_FAILED;
    }

    /**
     * 🔀 The one line a run writes when its account was merged away (#1064
     *    round 5). Account numbers only; nothing is changed.
     */
    private static function refuseMergedAway(\mysqli $db, int $requestId, int $survivor): string
    {
        self::logAudit(
            $db,
            $requestId,
            'failed',
            'tblAccountMergeSide',
            null,
            'refused before anything was changed: this account was merged into account #' . $survivor . ', which now '
            . 'holds the person\'s records. Nothing was erased under this request. File the erasure request for account #'
            . $survivor . ': its erasure reaches everything that was this account\'s as well.'
        );

        return self::STEP_FAILED;
    }

    /**
     * 🛑 The one line a run writes when erasing this account would leave the
     *    portal, or an organisation, with no switched-on administrator. Nothing
     *    is changed, and the line says what to do first.
     */
    private static function refuseLastAdministrator(\mysqli $db, int $requestId): string
    {
        self::logAudit(
            $db,
            $requestId,
            'failed',
            'tblUsers',
            null,
            'refused before anything was changed: this account is the only switched-on administrator of the portal, or '
            . 'of an organisation it administers, and erasing it would leave nobody who can open Admin. Make somebody '
            . 'else an administrator first (Admin, Users, or the organisation\'s own Users page), then run the request again.'
        );

        return self::STEP_FAILED;
    }

    /**
     * 🧑‍⚖️ Write down that the run was refused because free text is waiting for
     *    a person to decide about it (#724), and count as a failed step.
     *
     * The words matter as much as the refusal. Somebody reading this on the
     * request's report has just pressed Execute and been told nothing happened,
     * so the line says WHAT is waiting, WHO can deal with it, and WHERE — and,
     * because the role may be held by nobody on a fresh installation, how a
     * global administrator puts that right.
     *
     * It never quotes the text being judged: `$why` is composed in
     * `ErasureReview` out of table names, column names and counts.
     */
    private static function refuseUntilReviewed(\mysqli $db, int $requestId, string $why): string
    {
        self::logAudit(
            $db,
            $requestId,
            'failed',
            'tblErasureRequest',
            null,
            'refused before anything was changed: ' . $why . '. These lines of free text are the ones no rule '
            . 'decides, so a person holding the Data Controller role has to look at each and choose — empty it, '
            . 'or keep it — on ' . ErasureReview::PAGE_ROUTE . '. Nothing has been erased, and the request is '
            . 'back at pending review: run it again once they have. If NOBODY holds that role, a global '
            . 'administrator grants it on the roles page (Admin, Roles); it is the one role a global '
            . 'administrator is not given automatically, on purpose, because the person answerable for personal '
            . 'data may not be the person who runs the installation.'
        );

        return self::STEP_FAILED;
    }

    /**
     * 🗂️ Write down that the review could not be checked, because this
     *    database has not had migration 242 (#724).
     *
     * A `skip`, not a failure, and the difference is deliberate: a failure here
     * would refuse every erasure on a server whose files are ahead of its
     * database, which is the blocked-recovery shape #697 records. The honest
     * half is that the line says so, so nobody reads a completed request as
     * proof that the free text was looked at.
     */
    private static function noteReviewNotChecked(\mysqli $db, int $requestId): string
    {
        self::logAudit(
            $db,
            $requestId,
            'skip',
            ErasureReview::DECISIONS_TABLE,
            null,
            'the lines of free text that need a person\'s decision were NOT checked on this run: the table a '
            . 'decision is kept in is not in this database yet, so this portal\'s database upgrade (Admin, '
            . 'Upgrade) has not been run since the files were updated. The erasure itself ran normally. Run the '
            . 'upgrade, then open the review page for this request to deal with any such lines.'
        );

        return self::STEP_UNCHANGED;
    }

    /**
     * ✍️ The ONE way anything outside this class adds a line to a request's
     *    audit trail — used by `ErasureReview` (#724).
     *
     * `logAudit()` stays private, because it is where the chained fingerprint
     * is worked out and there must be exactly one of those. This wrapper exists
     * so the review's decisions land on the SAME chain, in the same shape, and
     * `verifyAuditChain()` still answers for them.
     *
     * ⚠️ IT ACCEPTS ONLY THE REVIEW'S OWN FOUR WORDS. A general "write me any
     *    line" door would let a caller write a line claiming a request was
     *    closed, or that a step ran, into the one record nobody can correct
     *    afterwards. `closeRequest()` is private for the same reason, and
     *    #710's docblock says plainly why that matters.
     *
     * @throws \RuntimeException For any other action word, or when the trail
     *   cannot be written (the caller then saves nothing — see
     *   `ErasureReview::record()`, which has the write inside a transaction).
     */
    public static function logReviewLine(
        \mysqli $db,
        int $requestId,
        string $action,
        string $table,
        ?string $recordKey,
        string $details
    ): void {
        if (in_array($action, ['anonymise', 'retain', 'skip', 'failed'], true) === false) {
            throw new \RuntimeException(
                'A review line may only be written as "anonymise", "retain", "skip" or "failed"; "'
                . $action . '" was asked for and nothing was written.'
            );
        }
        self::logAudit($db, $requestId, $action, $table, $recordKey, $details);
    }

    /**
     * 🔗 Run one step so that its change and its audit line are saved together.
     *
     * Without this, a step's change was saved the moment it was made and its
     * audit line a moment later. If that second write failed, the run stopped
     * with something erased and no record of it; and because the step had
     * already been done, running the request again found nothing and wrote
     * "nothing held". The trail then lacked a change that really happened,
     * for ever. (The Demo Data step met the same hole first: #498, round 5.)
     *
     * One transaction PER STEP, never one for the whole run: see "THE POLICY"
     * at the top of this file for why not.
     *
     * What this cannot do: bring back a deleted file. If the audit line for
     * the giving-statement PDFs cannot be written, the files are already gone
     * and the trail will not say so.
     *
     * @template T
     * @param callable(): T $step
     * @return T
     *
     * @throws \Throwable Whatever the step threw, after undoing its change.
     */
    private static function asOneStep(\mysqli $db, callable $step): mixed
    {
        if ($db->begin_transaction() === false) {
            throw new \RuntimeException('a transaction could not be started: ' . $db->error);
        }
        try {
            $outcome = $step();
            if ($db->commit() === false) {
                throw new \RuntimeException('the step could not be saved: ' . $db->error);
            }

            return $outcome;
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $rollbackProblem) {
                error_log('[WebMS-Intra] GdprEraser: rollback of one erasure step failed: ' . $rollbackProblem->getMessage());
            }
            throw $e;
        }
    }

    /** What one step did. Returned by processEntry() and the dedicated steps. */
    private const STEP_CHANGED   = 'changed';
    private const STEP_UNCHANGED = 'unchanged';
    private const STEP_FAILED    = 'failed';

    /**
     * 📧 The email address to search the send log for.
     *
     * Normally the address on the account. On a SECOND run of the same
     * request (after a step failed the first time) the account row has
     * already been emptied and holds only the made-up `deleted-…` address, so
     * the address is taken from the request instead. That is why a request is
     * left completely untouched until every step has succeeded.
     *
     * An address that changed after the request was filed is not lost: the
     * erasure's account step keeps the address it replaces on the request
     * (`replacedEmail`, round 11 of #1064), and `execute()` searches by that
     * too. Neither this address nor that one is searched when ANOTHER account
     * holds it now (round 11: the request's address can pass to somebody else
     * between two runs); `execute()` decides that, and says so.
     *
     * @return string The address, or '' when none is known. Never a made-up
     *   `deleted-…` address.
     */
    private static function addressToScrub(\mysqli $db, int $requestId, int $userId): string
    {
        $read = static function (string $sql, int $id) use ($db): string {
            $stmt = $db->prepare($sql);
            if ($stmt === false) {
                throw new \RuntimeException('the address could not be read: ' . $db->error);
            }
            $stmt->bind_param('i', $id);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_row();
            $stmt->close();

            return (string) ($row[0] ?? '');
        };

        $address = $read('SELECT emailAddress FROM tblUsers WHERE userID = ? LIMIT 1', $userId);
        if ($address === '' || self::isTombstoneAddress($address) === true) {
            $address = $read('SELECT subjectEmail FROM tblErasureRequest WHERE requestID = ? LIMIT 1', $requestId);
        }

        return self::isTombstoneAddress($address) === true ? '' : $address;
    }

    /** Is this one of the made-up addresses an erasure leaves behind? */
    private static function isTombstoneAddress(string $address): bool
    {
        $pattern = str_replace(preg_quote('{rid}', '/'), '\d+', preg_quote(self::TOMBSTONE_EMAIL, '/'));

        return preg_match('/^' . $pattern . '$/', $address) === 1;
    }

    /**
     * 🏁 The last step: close the request, and take the person's details off it.
     *
     * Only ever called when every step before it succeeded.
     *
     * The request row STAYS. It is the organisation's record that an erasure
     * was asked for, when, and that it was done. What goes is what identifies
     * the person: the account number, the name, the notes, the confirmation
     * token, and the email address (replaced, because the column may not be
     * empty, with that row's own `deleted-<request number>` address). Decided
     * by Salem874's standing recommendation for #510: a request that still
     * shows the address of somebody who asked to be forgotten has not
     * forgotten them.
     *
     * The same is done to every OTHER request from the same account, matched
     * on the account number and never on the text of an address. One of those
     * still open (somebody pressed the button twice) is closed with this one,
     * with a line in its own audit trail saying what did the work: left open
     * it would point at nobody and could never be run.
     *
     * "Still open" includes one stuck at `processing`. It did not until
     * 11 October 2026: such a request had its account number cleared and was
     * then left at "processing" for ever, with no line to say why.
     *
     * A request from the same account at ANOTHER organisation is closed too
     * (the account is one account, emptied everywhere), but its line is
     * worded differently. It used to send that organisation's administrator
     * to "that request's report", which they cannot open: each organisation
     * sees only its own requests.
     *
     * Last, wherever the erased person was the ADMINISTRATOR who handled
     * somebody else's request, their number is taken off it
     * (`processedByID`). The request, its outcome and its dates all stay.
     * For the same reason the administrator is not recorded on this request
     * when they are the person being erased.
     *
     * The closing audit line and the changes to the request are ONE
     * transaction, so the trail can never say "closed" about a request that
     * is not, nor the other way round.
     *
     * @throws \Throwable If anything here fails. Nothing is then changed, and
     *   execute() puts the request back to `pending_review`.
     */
    /**
     * 🖐️ Finish a request whose only remaining work is work done by hand, and
     *    record who said so (#710).
     *
     * Answers an array: `done` (true when the request is now closed),
     * `outcome` (a word for the caller to act on) and `steps` / `failed` /
     * `handWorkOnly` exactly as `execute()` reports them.
     *
     * -------------------------------------------------------------------------
     * WHY THIS EXISTS
     * -------------------------------------------------------------------------
     * #709 introduced a step that can refuse PERMANENTLY and CORRECTLY: when an
     * earlier run cut the link a parent-matched step looks through, no number of
     * further runs will reach those rows, and the honest answer is to say so
     * rather than write "nothing held for this person" over a safeguarding note
     * that is still there.
     *
     * But `execute()` closes a request only when NOTHING failed, so such a
     * request could never be closed — and it could not be cancelled either,
     * because `runHasChangedAnything()` is true, correctly, since earlier steps
     * really did change records. An administrator who had done exactly the right
     * thing was left with a request that read as unfinished for ever, and no
     * action that resolved it.
     *
     * -------------------------------------------------------------------------
     * IT RUNS THE REQUEST ONE FINAL TIME. THAT IS THE DESIGN.
     * -------------------------------------------------------------------------
     * The obvious shape — ask whether a step WOULD refuse, then close — answers
     * the wrong question. It says nothing about whether some OTHER step still
     * has work left, so it would close a request with real work outstanding.
     *
     * So this calls `execute()` and judges what actually happened. You cannot
     * close a request by hand without the portal having just tried everything it
     * can, which is also why there is no "force close": the only way through is
     * a run in which every single failure is permanent.
     *
     * -------------------------------------------------------------------------
     * THE RECORD IS THE FEATURE, NOT A SIDE EFFECT
     * -------------------------------------------------------------------------
     * The risk this has to avoid is becoming a button that closes any request
     * nobody has acted on. So `closeRequest()` stays private and this is the
     * ONLY way to reach it other than a clean run.
     *
     * THE LINE AND THE CLOSE ARE IN ONE TRANSACTION, and they were not at
     * first. The line was written here, before `closeRequest()` opened its
     * transaction, so it COMMITTED immediately (nothing in `web/_core` touches
     * autocommit) — and `closeRequest()` throws deliberately when a transaction
     * cannot be started or committed. On that path the sealed trail
     * permanently said "closed after work done outside the portal" about a
     * request still at `pending_review`, and a second press wrote a second such
     * line. This docblock claimed there was no route to one without the other;
     * an independent check found the route. The facts are passed into
     * `closeRequest()` now and the line is written inside its transaction, so
     * the claim is true because of the transaction rather than in spite of it.
     *
     * The line is composed from FACTS — who pressed it, when, which steps cannot
     * run and why — and NOT from anything typed in. A box asking an
     * administrator what they did by hand would invite them to describe what
     * they did to a safeguarding note, which would put that note's content into
     * `tblErasureAudit`: a table deliberately absent from the personal-data
     * catalogue (#510 rule 7d) and never erased. That is the #708 lesson in a
     * new place.
     *
     * @param int      $requestId     The request to finish.
     * @param int      $userId        The account being erased.
     * @param int|null $processedByID The administrator pressing the button.
     *
     * @return array{done: bool, outcome: string, steps: int, failed: int, handWorkOnly: array<string, string>}
     */
    public static function finishByHand(int $requestId, int $userId, ?int $processedByID = null): array
    {
        $outcome = self::execute($requestId, $userId, $processedByID);
        $failed  = (int) $outcome['failed'];
        $hand    = (array) ($outcome['handWorkOnly'] ?? []);

        // ✅ It simply finished. `execute()` has already closed it, and there was
        //    nothing for anybody to do by hand after all — which is worth
        //    saying rather than reporting a hand-work close that did not happen.
        if ($failed === 0) {
            return [
                'done'         => true,
                'outcome'      => 'finished-normally',
                'steps'        => (int) $outcome['steps'],
                'failed'       => 0,
                'handWorkOnly' => [],
            ];
        }

        // ⛔ Something recoverable also failed. Running the request again is
        //    still the right answer, so this must NOT close it. `count()` and
        //    not `!== []`: one permanent refusal beside two broken steps must
        //    not be read as "all permanent".
        if ($hand === [] || count($hand) !== $failed) {
            return [
                'done'         => false,
                'outcome'      => 'other-failures',
                'steps'        => (int) $outcome['steps'],
                'failed'       => $failed,
                'handWorkOnly' => $hand,
            ];
        }

        // 🔒 THE LINE IS WRITTEN INSIDE `closeRequest()`'S TRANSACTION, not here.
        //    Written here it was COMMITTED before that transaction opened
        //    (nothing in web/_core touches autocommit), so a `closeRequest()`
        //    that threw — it throws deliberately when a transaction cannot be
        //    started or committed — left the sealed trail permanently saying
        //    "closed after work done outside the portal" about a request still
        //    at pending_review, and a second press wrote a second such line.
        //    Three places claimed there was no route to one without the other;
        //    an independent check found the route. Passing the facts in is what
        //    makes that claim true.
        self::closeRequest(
            App::db(),
            $requestId,
            $userId,
            $processedByID,
            (int) $outcome['steps'],
            $failed,
            array_keys($hand),
            (int) ($outcome['addressesNotSearched'] ?? 0)
        );

        return [
            'done'         => true,
            'outcome'      => 'closed-by-hand',
            'steps'        => (int) $outcome['steps'],
            'failed'       => $failed,
            'handWorkOnly' => $hand,
        ];
    }

    private static function closeRequest(
        \mysqli $db,
        int $requestId,
        int $userId,
        ?int $processedByID,
        int $steps,
        int $handWorkSteps = 0,
        array $handWorkTables = [],
        int $addressesNotSearched = 0
    ): void
    {
        if ($db->begin_transaction() === false) {
            throw new \RuntimeException('a transaction could not be started: ' . $db->error);
        }

        try {
            // 🧑‍⚖️ #724 — THE ONE PLACE A REQUEST IS CLOSED ASKS THE SAME
            //    QUESTION AGAIN, inside the transaction that closes it. The
            //    refusal at the top of `execute()` is what an administrator
            //    actually meets, with a line telling them what to do; this is
            //    the structural rule, so that no route to a close can skip it —
            //    `finishByHand()` reaches this method directly, and anything
            //    added later would reach it too.
            //
            //    IT IS REACHABLE, but only narrowly: a row carrying reviewable
            //    free text can be WRITTEN while a run is going (a booking made
            //    in the next room), and a run that has already passed that
            //    table would not have seen it. Then this refuses, the request
            //    goes back, the new line shows on the review page, and the next
            //    run closes.
            //
            //    ✅ IT IS EXERCISED NOW (#735, 4 November 2026), and the
            //       reason it was not is worth keeping, because the reasoning
            //       was wrong rather than the conclusion merely out of date.
            //       This comment used to say no end-to-end test could reach it
            //       "because the test harness runs one request at a time".
            //       That is true and it does not follow: ONE run is
            //       SEQUENTIAL — top check, every step, then this close — so a
            //       row that appears anywhere in the middle of that one run
            //       reaches this ask. It needs no second request, no second
            //       connection and no second process.
            //
            //       Section S of `tools/erasure-review-selftest.php` makes the
            //       row appear with a database TRIGGER on `tblErasureAudit`,
            //       which every step writes to. Deleting this ask makes that
            //       request close as COMPLETED with the person's own words
            //       still in the row — measured, and that is the harm, not a
            //       tidiness point.
            $notReviewedYet = ErasureReview::whyNotReadyToClose($db, $requestId, $userId);
            if ($notReviewedYet !== '') {
                throw new \RuntimeException(
                    'the request cannot be closed: ' . $notReviewedYet . '. A person holding the Data '
                    . 'Controller role has to decide about each of those lines on ' . ErasureReview::PAGE_ROUTE
                    . ' first. Nothing was closed.'
                );
            }

            // Which organisation this request belongs to, to word the lines
            // on other requests correctly.
            $stmt = $db->prepare('SELECT siteID FROM tblErasureRequest WHERE requestID = ? LIMIT 1');
            $stmt->bind_param('i', $requestId);
            $stmt->execute();
            $ownSite = (int) ($stmt->get_result()->fetch_row()[0] ?? 0);
            $stmt->close();

            // Other requests from this account that are still open.
            $others = [];
            $stmt = $db->prepare(
                "SELECT requestID, siteID FROM tblErasureRequest WHERE userID = ? AND requestID <> ? "
                . "AND status IN ('pending_confirmation', 'pending_review', 'processing') ORDER BY requestID"
            );
            $stmt->bind_param('ii', $userId, $requestId);
            $stmt->execute();
            $rs = $stmt->get_result();
            while ($r = $rs->fetch_row()) {
                $others[(int) $r[0]] = (int) $r[1];
            }
            $stmt->close();

            // Requests this person HANDLED as an administrator. Done before
            // the status update below, which writes the administrator of
            // THIS run onto this request.
            //    #1064 round 6: and requests handled under a number MERGED INTO
            //    this one — the same person, whose handling D-199 kept under the
            //    old number — exactly as for their own number. An ordinary
            //    erasure cleared it; a merged one left it.
            $handlerIds = array_values(array_unique(array_merge([$userId], AccountMerge::mergedInto($db, $userId))));
            $stmt = $db->prepare('UPDATE tblErasureRequest SET processedByID = NULL WHERE processedByID IN ('
                . implode(', ', array_fill(0, count($handlerIds), '?')) . ')');
            $stmt->bind_param(str_repeat('i', count($handlerIds)), ...$handlerIds);
            $stmt->execute();
            $handled = (int) $stmt->affected_rows;
            $stmt->close();

            // 📧 #1064 round 9: every address this person, and each account
            //    merged into it, held BEFORE its current one is emptied HERE,
            //    at the close, and nowhere earlier. These are what the mail
            //    queue and send-log steps search by. Emptied by a step, a run
            //    that failed anywhere (the send-log search included) went back
            //    for another run with them already gone, so the next run never
            //    searched by them again and closed as "none failed" with the
            //    mail still there (measured by the independent check, for a
            //    person never merged as well as for a merged-in address). Here
            //    they go only with a request every step of which succeeded, or
            //    which an administrator has finished by hand, in the same
            //    transaction as the close. The request's own two addresses
            //    (the one it was filed with, and `replacedEmail`, the one the
            //    account held when the erasure replaced it) are emptied with
            //    the rest of the request's details just below.
            $addressesEmptied = 0;
            $stmt = $db->prepare('UPDATE `tblUsers` SET `earlierEmails` = NULL WHERE `earlierEmails` IS NOT NULL AND `userID` IN ('
                . implode(', ', array_fill(0, count($handlerIds), '?')) . ')');
            $stmt->bind_param(str_repeat('i', count($handlerIds)), ...$handlerIds);
            $stmt->execute();
            $addressesEmptied += (int) $stmt->affected_rows;
            $stmt->close();
            // Only the MERGED-IN accounts' side rows, exactly as the step that
            // did this before round 9: the person's own side row (the kept side
            // of a merge) records no address, and nothing else is touched.
            $mergedInIds = array_values(array_diff($handlerIds, [$userId]));
            if ($mergedInIds !== []) {
                $stmt = $db->prepare('UPDATE `tblAccountMergeSide` SET `formerEmail` = NULL, `formerEarlierEmails` = NULL '
                    . 'WHERE (`formerEmail` IS NOT NULL OR `formerEarlierEmails` IS NOT NULL) AND `userID` IN ('
                    . implode(', ', array_fill(0, count($mergedInIds), '?')) . ')');
                $stmt->bind_param(str_repeat('i', count($mergedInIds)), ...$mergedInIds);
                $stmt->execute();
                $addressesEmptied += (int) $stmt->affected_rows;
                $stmt->close();
            }

            // 🖐️ The hand-work line FIRST, inside this transaction, so it and
            //    the close stand or fall together (#710).
            //
            //    THE ADMINISTRATOR'S NUMBER IS GUARDED THE SAME WAY the status
            //    update below guards it: an administrator closing THEIR OWN
            //    erasure request must not have their account number written
            //    into `tblErasureAudit`, which is deliberately absent from the
            //    personal-data catalogue (#510 rule 7d) and is never erased —
            //    that would put the number straight back, for ever. A first
            //    version wrote it unconditionally, ten lines above the guard it
            //    ignored, and an independent check found it.
            if ($handWorkSteps > 0) {
                $whoDidIt = $processedByID === null || $processedByID === $userId
                    ? 'an administrator (not named here: they are the person being erased)'
                    : 'administrator #' . (string) $processedByID;
                self::logAudit(
                    $db,
                    $requestId,
                    'by hand',
                    'tblErasureRequest',
                    null,
                    'closed after work done outside the portal, by ' . $whoDidIt . '. '
                    . $handWorkSteps . ' of ' . $steps . ' step(s) cannot be completed by any number '
                    . 'of further runs and were dealt with by hand'
                    . ($handWorkTables === [] ? '' : ': ' . implode(', ', $handWorkTables))
                    . '. Every other step ran and did not fail.'
                );
            }

            self::logAudit(
                $db,
                $requestId,
                'completed',
                'tblErasureRequest',
                null,
                // 🪧 The first sentence has to be TRUE OF BOTH WAYS IN (#710).
                //    It said "All N steps ran and none failed" unconditionally,
                //    which a close after work done by hand would have made a
                //    plain untruth in the sealed trail — the one record nobody
                //    can correct afterwards.
                ($handWorkSteps === 0
                    ? 'All ' . $steps . ' steps ran and none failed.'
                    : 'All ' . $steps . ' steps ran; ' . $handWorkSteps . ' could not be completed by any '
                        . 'number of further runs and were dealt with outside the portal (see the line '
                        . 'above). No other step failed.')
                // 🚫 #1064 round 8: an address this person held before that is
                //    another account's now is deliberately NOT searched (mail
                //    to it cannot be told from the new holder's), and that step
                //    counts as "not failed". Without this the closing line read
                //    as though every trace had been reached.
                . ($addressesNotSearched === 0 ? '' : ' ' . $addressesNotSearched . ' address(es) this person held '
                    . 'before are another account\'s now, so mail sent to them was NOT searched or erased.')
                . ' The request is closed, and the account number, '
                . 'name, email address and notes are cleared from it'
                . ($others === [] ? '.' : ' and from ' . count($others) . ' other open request(s) from the same account.')
                . ($handled === 0 ? '' : ' On ' . $handled . ' other request(s) that this person handled as an '
                    . 'administrator, who handled it is cleared; those requests are otherwise unchanged.')
                // 🪧 Round 10: this said the emptied addresses were ones "the
                //    mail steps searched by", directly after the sentence saying
                //    some were NOT searched, and the emptied list includes those.
                //    So it says only what is true of every one of them.
                . ($addressesEmptied === 0 ? '' : ' The record of the addresses held before by this account and any '
                    . 'merged into it is emptied (' . $addressesEmptied . ' row(s)).')
            );
            foreach ($others as $otherId => $otherSite) {
                self::logAudit(
                    $db,
                    $otherId,
                    'completed',
                    'tblErasureRequest',
                    null,
                    $otherSite === $ownSite
                        ? 'Closed together with erasure request #' . $requestId . ', which erased the same account. '
                            . 'The steps are listed on that request\'s report.'
                        // Another organisation's administrator reads this
                        // line. They cannot open the report of a request
                        // that is not their organisation's, so they are not
                        // sent to it, and are not given its number.
                        : 'Closed: this account was erased under a request handled by another organisation on this '
                            . 'installation. All ' . $steps . ' steps ran'
                            . ($handWorkSteps === 0
                                ? ' and none failed'
                                : ', with ' . $handWorkSteps . ' dealt with outside the portal')
                            . ', so nothing more needs doing '
                            . 'here. The list of steps is kept by the organisation that handled it.'
                );
            }

            // Status first, while `userID` can still find the open ones.
            // The administrator is not written down when they ARE the person
            // being erased: that would put their number straight back.
            $recordedAdmin = $processedByID === $userId ? null : $processedByID;
            $stmt = $db->prepare(
                "UPDATE tblErasureRequest SET status = 'completed', processedAt = NOW(), processedByID = ? "
                . "WHERE requestID = ? OR (userID = ? AND status IN ('pending_confirmation', 'pending_review', 'processing'))"
            );
            $stmt->bind_param('iii', $recordedAdmin, $requestId, $userId);
            $stmt->execute();
            $stmt->close();

            // Then the person's details, on every request from this account.
            [$before, $after] = explode('{rid}', self::TOMBSTONE_EMAIL);
            $stmt = $db->prepare(
                'UPDATE tblErasureRequest SET subjectName = NULL, notes = NULL, confirmToken = NULL, replacedEmail = NULL, '
                . 'subjectEmail = CONCAT(?, requestID, ?), userID = NULL WHERE userID = ? OR requestID = ?'
            );
            $stmt->bind_param('ssii', $before, $after, $userId, $requestId);
            $stmt->execute();
            $stmt->close();

            if ($db->commit() === false) {
                throw new \RuntimeException('closing the request could not be saved: ' . $db->error);
            }
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $rollbackProblem) {
                error_log('[WebMS-Intra] GdprEraser: rollback failed while closing erasure #' . $requestId . ': ' . $rollbackProblem->getMessage());
            }
            throw $e;
        }
    }

    /**
     * ↩️ Put a request back from `processing` to `pending_review`, the only
     *    state the erasure page will run one from.
     *
     * A new small helper on purpose. eraseDemoDataRegisterEntries() has its
     * own copy of this statement, and it is left exactly as it is: that
     * method's behaviour was settled over five review rounds (#498).
     *
     * @return string The request's status afterwards, read back from the
     *   database rather than assumed ('' if it could not be read). Anything
     *   other than 'pending_review' means the put-back did not happen.
     */
    private static function putBackToPendingReview(\mysqli $db, int $requestId): string
    {
        try {
            $stmt = $db->prepare("UPDATE tblErasureRequest SET status = 'pending_review' WHERE requestID = ? AND status = 'processing'");
            if ($stmt === false) {
                return '';
            }
            $stmt->bind_param('i', $requestId);
            $stmt->execute();
            $stmt->close();

            $stmt = $db->prepare('SELECT status FROM tblErasureRequest WHERE requestID = ? LIMIT 1');
            if ($stmt === false) {
                return '';
            }
            $stmt->bind_param('i', $requestId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_row();
            $stmt->close();

            return (string) ($row[0] ?? '');
        } catch (\Throwable $e) {
            error_log('[WebMS-Intra] GdprEraser: could not put erasure #' . $requestId . ' back to pending_review: ' . $e->getMessage());

            return '';
        }
    }

    /**
     * 💓 Show that this run is still going, about once a minute.
     *
     * Refreshes `tblErasureRequest.claimedAt`. That moment is what
     * putBackStuckRequest() reads to tell a run the web host killed from one
     * that is still working.
     *
     * Counted in exact seconds (PHP's time()), and written as a moment in UTC
     * (UTC_TIMESTAMP()), so the two nights a year the clocks change cannot
     * move it. A time on the server's own clock would jump an hour on the
     * spring night and make a live run look fifteen minutes dead.
     *
     * A failure here is swallowed on purpose. This is only a sign of life: if
     * it cannot be written, the worst outcome is that the request can be put
     * back a little sooner, and every step is safe to repeat. Stopping an
     * erasure half way because its heartbeat failed would be far worse. (A
     * database not yet upgraded to migration 208 has no such column, and the
     * erasure page refuses to start a run there in the first place.)
     *
     * @param int $lastBeat When the last sign of life was written (time()).
     *
     * @return int When the most recent one was written.
     */
    private static function stillGoing(\mysqli $db, int $requestId, int $lastBeat): int
    {
        if (time() - $lastBeat < 60) {
            return $lastBeat;
        }
        try {
            $stmt = $db->prepare("UPDATE tblErasureRequest SET claimedAt = UTC_TIMESTAMP() WHERE requestID = ? AND status = 'processing'");
            if ($stmt !== false) {
                $stmt->bind_param('i', $requestId);
                $stmt->execute();
                $stmt->close();
            }
        } catch (\Throwable $e) {
            error_log('[WebMS-Intra] GdprEraser: could not refresh the sign of life for erasure #' . $requestId . ': ' . $e->getMessage());
        }

        return time();
    }

    /**
     * ↩️ Put back a request that is stuck at "processing" because its run
     *    stopped without finishing (the web host killed the page, say).
     *
     * Until 11 October 2026 nothing in the portal could do this. The erasure
     * page only runs a request that is at "pending review", so a stuck one
     * stayed stuck until somebody edited the database by hand.
     *
     * It is put back ONLY when all of this is true, checked by the database
     * in one statement so that two administrators cannot both succeed:
     *   - it belongs to the organisation given (another organisation's
     *     request is "not found", never "not yours");
     *   - it is at "processing";
     *   - it has shown no sign of a run for STUCK_AFTER_MINUTES. An empty
     *     `claimedAt` counts as "no run": that is every request that was
     *     already stuck before this column existed.
     *
     * Both sides of that comparison are moments in UTC; see stillGoing() for
     * why not the server's clock.
     *
     * Putting it back and the audit line that says so are saved together or
     * not at all. Nothing is erased or un-erased here: every step of a run is
     * safe to repeat, so the next run simply does whatever is left.
     *
     * What this cannot do: prove that no run is going. A run that went a
     * full quarter of an hour without finishing one step would look dead. If
     * that ever happened and the request were run again, two runs would do
     * the same repeatable steps; nothing would be lost, but two closing lines
     * would be written.
     *
     * @return string 'put-back' when it was put back; otherwise why not:
     *   'not-found', 'not-processing' or 'still-going'.
     *
     * @throws \Throwable If the database refuses. Nothing is then changed.
     */
    public static function putBackStuckRequest(int $requestId, int $siteId): string
    {
        $db = App::db();

        $moved = self::asOneStep($db, static function () use ($db, $requestId, $siteId): bool {
            $stmt = $db->prepare(
                "UPDATE tblErasureRequest SET status = 'pending_review', claimedAt = NULL "
                . "WHERE requestID = ? AND siteID = ? AND status = 'processing' "
                . 'AND (claimedAt IS NULL OR claimedAt < DATE_SUB(UTC_TIMESTAMP(), INTERVAL '
                . self::STUCK_AFTER_MINUTES . ' MINUTE))'
            );
            if ($stmt === false) {
                throw new \RuntimeException('the request could not be put back: ' . $db->error);
            }
            $stmt->bind_param('ii', $requestId, $siteId);
            $stmt->execute();
            $moved = (int) $stmt->affected_rows === 1;
            $stmt->close();

            if ($moved === true) {
                self::logAudit(
                    $db,
                    $requestId,
                    'put-back',
                    'tblErasureRequest',
                    null,
                    'Put back to pending review by an administrator. It had been at "processing" with no sign of a '
                    . 'run for more than ' . self::STUCK_AFTER_MINUTES . ' minutes, which means its run stopped before '
                    . 'it finished. Nothing was erased or undone by this. Every step is safe to repeat, so running the '
                    . 'request again does whatever is left.'
                );
            }

            return $moved;
        });
        if ($moved === true) {
            return 'put-back';
        }

        // It was not put back. Say why, from the request as it really is.
        $stmt = $db->prepare('SELECT status FROM tblErasureRequest WHERE requestID = ? AND siteID = ? LIMIT 1');
        if ($stmt === false) {
            throw new \RuntimeException('the request could not be read: ' . $db->error);
        }
        $stmt->bind_param('ii', $requestId, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        if ($row === null) {
            return 'not-found';
        }

        return (string) $row[0] === 'processing' ? 'still-going' : 'not-processing';
    }

    /**
     * 📨 File an erasure request for a signed-in person.
     *
     * THE ONE WAY A REQUEST IS FILED. Two pages offer it - "Request data
     * erasure" (/account/erasure-request) and "Delete my account"
     * (/account/delete/confirm) - and both call this, so they cannot drift
     * apart.
     *
     * 🛑 "Delete my account" used to be a SECOND way to empty an account. It
     *    ran its own short list of statements and never touched this class,
     *    so it was reviewed by nobody, wrote no audit trail, and left behind
     *    everything its list did not name. Salem874 decided on 11 October
     *    2026 that there is one route only: that page now files a request
     *    here, like any other, and an administrator's run of the request
     *    (execute()) is the only thing that ever empties an account.
     *
     * HOW A REQUEST GETS CONFIRMED. Before an administrator can run a
     * request, somebody has to have confirmed that it really is the
     * person's. There are FOUR ways, and only four:
     *
     *   1. $alreadyConfirmed = false (the "Request data erasure" page). The
     *      request starts at "pending confirmation" and the person is
     *      emailed a link; clicking it (/account/erasure-confirm) moves the
     *      request to "pending review".
     *   2. $alreadyConfirmed = true ("Delete my account"). On that page the
     *      person is signed in and has just typed DELETE MY ACCOUNT, and
     *      that IS the confirmation (Salem874, 11 October 2026). The request
     *      starts at "pending review", with the moment it was confirmed, and
     *      NO email is sent: there is nothing left to confirm. Pass true
     *      only from a page that has itself checked such a typed phrase.
     *   3. confirmOnBehalf(): an administrator, for a request stuck at way 1
     *      because the email never arrived.
     *   4. $alreadyConfirmed = true from offboarding (#569). When somebody
     *      LEAVES and an administrator chooses to erase their details,
     *      `_apps/offboarding/do.php` files the request already confirmed.
     *      There is no typed phrase and no link to click, because this is not
     *      the person asking: it is the ORGANISATION deciding about somebody
     *      who has left, which is a different thing the law also allows.
     *
     *      WAY 2's RULE THEREFORE NO LONGER DESCRIBES EVERY CALLER, and this
     *      entry exists because an independent check found the docblock
     *      claiming it did. Read way 2's last sentence as what it is: the rule
     *      for a page where the PERSON is asking. Where the organisation is
     *      deciding, what stands in for the typed phrase is the offboarding
     *      itself — an administrator has filled in a reason, chosen a date and
     *      confirmed a destructive action, and `tblOffboarding` records who.
     *
     *      WHAT IS WEAKER HERE, said plainly: `fileRequest()` writes no audit
     *      line of its own, so unlike confirmOnBehalf() the erasure trail does
     *      not name who decided. The offboarding record does
     *      (`offboardedByID`, and the step log), but somebody reading only the
     *      erasure trail cannot see it. Worth closing when the erasure trail
     *      is next worked on.
     *
     * What this cannot do: with way 1, if the email cannot be sent the
     * request waits until an administrator confirms it (way 3); `mailed`
     * says which happened so the page can tell the person the truth. It
     * also does not stop somebody filing twice; closeRequest() closes any
     * extra ones when the first is carried out.
     *
     * @param bool $alreadyConfirmed See "HOW A REQUEST GETS CONFIRMED".
     *
     * @return array{requestID: int, email: string, mailed: bool, confirmed: bool}
     *   `email` is the address on the account now. `mailed`: a mail service
     *   accepted the confirmation link for it (always false when
     *   `confirmed`, and false for a message that was only kept in the mail
     *   queue to be sent later).
     *
     * @throws \RuntimeException When the account cannot be found or the
     *   request cannot be saved. Nothing is then filed.
     */
    public static function fileRequest(int $siteId, int $userId, bool $alreadyConfirmed = false): array
    {
        $db = App::db();

        // 🔐 The backstop for every page that files a request. The pages ask
        //    first, so that they can show the reason.
        $lastAdministrator = self::whyLastAdministrator($userId, $db);
        if ($lastAdministrator !== null) {
            throw new \RuntimeException($lastAdministrator);
        }

        $stmt = $db->prepare('SELECT fullName, emailAddress FROM tblUsers WHERE userID = ? LIMIT 1');
        if ($stmt === false) {
            throw new \RuntimeException('the account could not be read: ' . $db->error);
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($user === null) {
            throw new \RuntimeException('there is no account #' . $userId . ' to file an erasure request for');
        }
        // 🔀 #1064 round 5: an account that was merged away holds none of the
        //    person's live records any more; the account it was merged into
        //    does, and an erasure of that one follows the merge.
        $survivor = AccountMerge::survivorOf($db, $userId);
        if ($survivor !== null) {
            throw new \RuntimeException('account #' . $userId . ' was merged into account #' . $survivor
                . ', which now holds the person\'s records; file the erasure request for account #' . $survivor);
        }
        $email = (string) $user['emailAddress'];
        $name  = (string) ($user['fullName'] ?? '');
        // A confirmed request carries no token: there is no link to click,
        // and a token left on it would be a second, unneeded way in.
        $token  = $alreadyConfirmed === true ? null : bin2hex(random_bytes(32));
        $status = $alreadyConfirmed === true ? 'pending_review' : 'pending_confirmation';

        $stmt = $db->prepare(
            'INSERT INTO tblErasureRequest (siteID, userID, subjectEmail, subjectName, confirmToken, status, confirmedAt, dueBy) '
            . 'VALUES (?, ?, ?, ?, ?, ?, IF(? = 1, NOW(), NULL), DATE_ADD(NOW(), INTERVAL 1 MONTH))'
        );
        if ($stmt === false) {
            throw new \RuntimeException('the erasure request could not be saved: ' . $db->error);
        }
        $confirmedFlag = $alreadyConfirmed === true ? 1 : 0;
        $stmt->bind_param('iissssi', $siteId, $userId, $email, $name, $token, $status, $confirmedFlag);
        $stmt->execute();
        $requestId = (int) $stmt->insert_id;
        $stmt->close();

        if ($alreadyConfirmed === true) {
            return ['requestID' => $requestId, 'email' => $email, 'mailed' => false, 'confirmed' => true];
        }

        // The confirmation link, from PortalAddress, the one place that
        // decides the address in a link the portal sends out (#500): the
        // address an administrator set, and only while none is set the
        // address the person is using right now. It used to be built from
        // the request's host name alone, which the browser chooses, and this
        // link carries a secret. No address is built in: with none to give,
        // no e-mail is sent, and the caller tells the person so.
        $mailed     = false;
        $confirmUrl = PortalAddress::absolute('account/erasure-confirm?token=' . $token, $siteId);
        if ($confirmUrl !== '') {
            $body = '<p>Hi ' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . ',</p>'
                . '<p>We received a request to erase your personal data on the portal.</p>'
                . '<p>If this was you, click below to confirm. The link expires in 24 hours.</p>'
                . '<p><a href="' . htmlspecialchars($confirmUrl, ENT_QUOTES, 'UTF-8') . '">Confirm erasure request</a></p>'
                . '<p>Nothing is erased until you confirm and an administrator has reviewed the request. '
                . 'Until then your account carries on working as it does now.</p>'
                . '<p>If you didn\'t make this request you can safely ignore this email.</p>';
            try {
                // ⏳ THE MAIL QUEUE (#592). Two things changed here.
                //    Use-by: 23 hours from now, on the database's own UTC
                //    clock. The link works for "one day" on the database
                //    server's clock (account/erasure-confirm.php), and on
                //    the night the clocks go forward that day is 23 hours
                //    long, so 23 is the longest length that is never past
                //    the link's own end. A message kept in the queue is
                //    never sent after that: it would carry a dead link.
                //    And `mailed` is true only when a mail service TOOK the
                //    message. Mailer::send() also answers true for one it
                //    has only kept, and the page then told the person "we
                //    have sent an email" about a message that was waiting.
                //    A kept one counts as not mailed: the person is told to
                //    ask an administrator, which works either way, and the
                //    e-mail, if it does arrive in time, still works too.
                $useBy  = (string) ($db->query("SELECT DATE_FORMAT(UTC_TIMESTAMP() + INTERVAL 82800 SECOND, '%Y-%m-%d %H:%i:%s') AS useBy")->fetch_assoc()['useBy'] ?? 'not known');
                $mailed = Mailer::send($email, 'Confirm your data erasure request', $body, [], ['expiresAt' => $useBy]) === true
                    && Mailer::lastOutcome() === Mailer::OUTCOME_SENT;
            } catch (\Throwable $e) {
                // The request is saved either way; the caller tells the
                // person that the email did not go.
                error_log('[WebMS-Intra] GdprEraser: the confirmation email for erasure #' . $requestId . ' could not be sent: ' . $e->getMessage());
            }
        }

        return ['requestID' => $requestId, 'email' => $email, 'mailed' => $mailed, 'confirmed' => false];
    }

    /**
     * 🔐 Why this account may not be erased because nobody would be left to
     *    administer the portal or one of its organisations; null when it may.
     *
     * The rule itself is AccountGuard::whyWouldLeaveNoAdministrator(), the one
     * the pages that switch an account off already ask. What is described to it
     * is what an erasure does to an account: switched off, both portal-wide
     * flags cleared, every membership gone.
     *
     * AN ORDINARY MEMBER IS ANSWERED BEFORE THAT RULE IS ASKED. Erasure is a
     * legal right, so somebody who holds no administrator flag anywhere must
     * not be able to meet this refusal, whatever else is true of the portal.
     *
     * Asked when a request is filed AND again when it is run: the other
     * administrator may have left in between. An account that is already
     * switched off (offboarded, or half erased by an earlier run) is not an
     * administrator anybody is relying on, and is not refused.
     *
     * @return string|null The sentence to show, or null to go ahead.
     */
    public static function whyLastAdministrator(int $userId, ?\mysqli $db = null): ?string
    {
        // A page that only files a request passes no connection of its own.
        $db ??= App::db();
        $stmt = $db->prepare(
            'SELECT 1 FROM `tblUsers` `u` WHERE `u`.`userID` = ? AND `u`.`isActive` = 1 AND (`u`.`isAdmin` = 1 OR `u`.`isRootAdmin` = 1 '
            . 'OR EXISTS (SELECT 1 FROM `tblUserSites` `us` WHERE `us`.`userID` = `u`.`userID` AND `us`.`isActive` = 1 '
            . 'AND (`us`.`isSiteAdmin` = 1 OR `us`.`isSiteRootAdmin` = 1)))'
        );
        if ($stmt === false) {
            throw new \RuntimeException('it could not be read whether the account is an administrator\'s: ' . $db->error);
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $holdsAdministratorRights = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        if ($holdsAdministratorRights === false) {
            return null;
        }

        // Loaded by name as well as by the autoloader: this class is also
        // loaded on its own (tests, one-off scripts) where there is none.
        if (class_exists(AccountGuard::class) === false) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'AccountGuard.php';
        }

        $why = AccountGuard::whyWouldLeaveNoAdministrator(
            $db,
            $userId,
            ['isActive' => 0, 'isAdmin' => 0, 'isRootAdmin' => 0, 'allMembershipsOff' => true]
        );
        if ($why === null) {
            return null;
        }

        return 'Nothing was done. This is the only switched-on administrator of the portal, or of an organisation it '
            . 'administers, so erasing the account would leave nobody who can open Admin. Appoint another administrator '
            . 'first: on Admin, Users, press Edit beside the person and tick Admin (or Root Admin for the whole portal); '
            . 'for one organisation of several, use that organisation\'s Users page under Admin, Organisations. '
            . 'Then ask for the erasure again.';
    }

    /**
     * 🔎 The person's own request at this organisation that is already on its
     *    way to an administrator, if there is one.
     *
     * "On its way" means confirmed and not yet finished: at "pending review"
     * or "processing". One still waiting for its emailed link does not count;
     * it may never be confirmed.
     *
     * For "Delete my account". A second press of its button (a double-click,
     * or the Back button) used to file a second request, or, worse, to answer
     * "Nothing was changed. Please try again." about a press that HAD filed
     * one: the form token is used up by the first press, so the second fails
     * its token test. The page asks this first and says "already recorded".
     *
     * Reads only. It is given the signed-in person's own number by the page.
     *
     * @return int|null The newest such request's number, or null.
     */
    public static function openRequestFor(int $siteId, int $userId): ?int
    {
        $stmt = App::db()->prepare(
            "SELECT requestID FROM tblErasureRequest WHERE siteID = ? AND userID = ? "
            . "AND status IN ('pending_review', 'processing') ORDER BY requestID DESC LIMIT 1"
        );
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('ii', $siteId, $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();

        return $row === null ? null : (int) $row[0];
    }

    /**
     * ✅ Confirm a waiting request on the person's behalf (an administrator).
     *
     * A request filed from "Request data erasure" waits at "pending
     * confirmation" until the person clicks the link emailed to them. If that
     * email could not be sent, or never arrived, nobody could move the
     * request on: the page told the person to ask an administrator, and an
     * administrator had no way to help. This is that way.
     *
     * The email step exists to show the request really is the person's. An
     * administrator who confirms in its place is saying THEY have checked
     * that, and the audit trail records exactly that claim and who made it,
     * by account number. It records the claim; it cannot test it.
     *
     * Done only when, in one statement:
     *   - the request belongs to the organisation given (another
     *     organisation's is "not found", never "not yours");
     *   - it is still at "pending confirmation".
     * The change and its audit line are saved together or not at all. The
     * emailed link stops working, because the token is cleared.
     *
     * What this cannot do: carry the request out. It moves it to "pending
     * review", where an administrator still has to press Execute. And the
     * administrator's account number stays in this audit line even if that
     * administrator is later erased: the trail is sealed, so no line in it
     * is ever rewritten.
     *
     * @return string 'confirmed'; otherwise why not: 'not-found' or
     *   'not-waiting'.
     *
     * @throws \Throwable If the database refuses. Nothing is then changed.
     */
    public static function confirmOnBehalf(int $requestId, int $siteId, int $adminId): string
    {
        $db = App::db();

        $confirmed = self::asOneStep($db, static function () use ($db, $requestId, $siteId, $adminId): bool {
            $stmt = $db->prepare(
                "UPDATE tblErasureRequest SET status = 'pending_review', confirmedAt = NOW(), confirmToken = NULL "
                . "WHERE requestID = ? AND siteID = ? AND status = 'pending_confirmation'"
            );
            if ($stmt === false) {
                throw new \RuntimeException('the request could not be confirmed: ' . $db->error);
            }
            $stmt->bind_param('ii', $requestId, $siteId);
            $stmt->execute();
            $confirmed = (int) $stmt->affected_rows === 1;
            $stmt->close();

            if ($confirmed === true) {
                self::logAudit(
                    $db,
                    $requestId,
                    'confirmed-on-behalf',
                    'tblErasureRequest',
                    null,
                    'Confirmed on the person\'s behalf by the administrator with account #' . $adminId . ', who states that '
                    . 'they checked the person\'s identity and that the request is the person\'s own. The person did not '
                    . 'confirm it from the link emailed to them. Nothing has been erased by this: the request is now at '
                    . 'pending review, and an administrator still has to run it.'
                );
            }

            return $confirmed;
        });
        if ($confirmed === true) {
            return 'confirmed';
        }

        $stmt = $db->prepare('SELECT status FROM tblErasureRequest WHERE requestID = ? AND siteID = ? LIMIT 1');
        if ($stmt === false) {
            throw new \RuntimeException('the request could not be read: ' . $db->error);
        }
        $stmt->bind_param('ii', $requestId, $siteId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();

        return $row === null ? 'not-found' : 'not-waiting';
    }

    /**
     * 💬 What to tell somebody straight after their request has been filed.
     *
     * One place for the words, for both pages that file a request. Each of
     * the three messages says what has happened, what (if anything) the
     * person has to do, and that NOTHING IS ERASED YET - the old "Delete my
     * account" page emptied the account on the spot and signed the person
     * out, and somebody used to that must not think it has just happened
     * again.
     *
     * @param array{requestID: int, email: string, mailed: bool, confirmed: bool} $filed
     *   What fileRequest() returned.
     *
     * @return array{message: string, type: string} `type` is the colour of
     *   the message box: 'info' or 'warning'.
     */
    public static function whatHappensNext(array $filed): array
    {
        if ($filed['confirmed'] === true) {
            // "Delete my account": confirmed by the typed phrase, so there
            // is no email and nothing more for the person to do.
            return [
                'type'    => 'info',
                'message' => 'Your request is recorded, and nothing has been erased yet. You confirmed it by typing '
                    . 'the words, so there is no email to wait for and nothing more for you to do. An administrator '
                    . 'now reviews the request and carries it out, within one month. Until that happens your account '
                    . 'works exactly as it does now.',
            ];
        }
        if ($filed['mailed'] === true) {
            return [
                'type'    => 'info',
                'message' => 'Your request is recorded, and nothing has been erased yet. We have sent an email to '
                    . $filed['email'] . ': open it and click the link within 24 hours to confirm that the request is '
                    . 'yours. An administrator then reviews it and carries it out, within one month. Until that '
                    . 'happens your account works exactly as it does now.',
            ];
        }

        return [
            'type'    => 'warning',
            'message' => 'Your request is recorded, but the email asking you to confirm it could not be sent to '
                . $filed['email'] . ', so it is waiting. Nothing has been erased and your account works exactly as it '
                . 'does now. Please ask an administrator to confirm it for you: they can do that from their list of '
                . 'erasure requests, once they have checked that the request is yours. Tell them it is erasure '
                . 'request #' . $filed['requestID'] . '.',
        ];
    }

    /** A request about somebody's ACCOUNT: every request filed before #964, and every one filed by a member. */
    public const KIND_ACCOUNT = 'account';

    /**
     * A request filed by an administrator for an e-mail ADDRESS, to reach the
     * event suggestions made without signing in (#964, D-140) and the prayer
     * requests sent through the anonymous form (#1009, D-176) with that
     * address. Neither is linked to any account, so nothing found through an
     * account can reach them; the address itself MAY belong to an account (a
     * member who used the anonymous form while signed in has one, #988), and
     * nothing here checks. Stored in `tblErasureRequest.subjectKind`; the
     * value is still called `visitor_address` because changing it would change
     * the stored data, not because every such address is a visitor's.
     */
    public const KIND_VISITOR_ADDRESS = 'visitor_address';

    /**
     * 🧾 File an erasure request for an e-mail address (#964, D-140; #1009, D-176).
     *
     * -------------------------------------------------------------------------
     * WHO THIS IS FOR
     * -------------------------------------------------------------------------
     * Somebody who is not signed in can suggest an event, giving a name and an
     * e-mail address (`calendar/submit-save.php`). The suggestion is not
     * linked to any account (whether or not the person has one), so an
     * ordinary erasure — which finds a person through their account number —
     * can never reach those two columns, nor the approval e-mail D-134 sends to
     * that address. The same is true of a prayer request sent through the
     * anonymous form (`prayer-requests/anonymous-save.php`), which stores a
     * name, an e-mail address and the network address it came from and NO
     * account, even for a member who was signed in (#988) - so that member's
     * own erasure, which matches `submitterID`, cannot reach it either. D-176
     * (12 November 2026): this same request reaches those too. D-140 (the owner, 11 November 2026): erase them on request,
     * never automatically; an administrator files the request by e-mail
     * address, after checking OUTSIDE the portal that it really is that person.
     *
     * -------------------------------------------------------------------------
     * HOW THE CHECK IS RECORDED, AND WHY NOT MORE
     * -------------------------------------------------------------------------
     * D-148 (the owner, 12 November 2026): the administrator has to tick a box
     * saying they checked AND write a short note on HOW (for example "replied
     * from that address"); without both nothing is filed. The request's sealed
     * audit trail then records the statement, the note and who made them, by
     * account number, as `confirmOnBehalf()` records its claim. It records the
     * claim; it cannot test it.
     *
     * ⚠️ THE NOTE IS KEPT FOR EVER. It goes into `tblErasureAudit`, which is
     *    never erased and is deliberately absent from the personal-data
     *    catalogue (#510 rule 7d). So it is held to VISITOR_NOTE_MAX
     *    characters, and the page tells the administrator, beside the box, not
     *    to put the person's details in it. A first build had no note at all,
     *    for exactly that reason; D-148 chose the record of HOW over that risk,
     *    and the length limit and the warning are how the risk is kept small.
     *    Nothing here can tell whether a note names somebody: that is the
     *    administrator's care, said to them where they type it.
     *
     * NO confirming e-mail is sent to the address (D-149). The administrator
     * has already been in touch; D-134 allows the address to be used for the
     * approval e-mail alone; and sending one would write the address into the
     * send log again moments before the erasure takes it out.
     *
     * -------------------------------------------------------------------------
     * WHAT IT DOES
     * -------------------------------------------------------------------------
     * Files the request already confirmed — at `pending_review`, with no
     * confirmation link — because the check the link stands for is the one the
     * administrator has just stated. Nothing is erased here: an administrator
     * still presses Execute on the list.
     *
     * A second request for the same address at the same organisation, while
     * one is still waiting or running, is refused with that one's number,
     * matched by MailQueue::listHasAddress() (capitals ignored, spaces round
     * it ignored). The read of the open requests and the insert are in ONE
     * transaction, the read taken `FOR UPDATE`.
     *
     * ⚠️ TWO PRESSES AT ONCE DO NOT SIMPLY QUEUE. A first version of this said
     *    they "queue behind each other"; the independent check measured two
     *    simultaneous filings and got ERROR 1213, a DEADLOCK: each holds the
     *    gap lock its `FOR UPDATE` read took and each insert waits for the
     *    other's, so the database gives one of them up. That one is now tried
     *    ONCE more, from the start, and by then the other has committed, so the
     *    second try is refused as "already-open" (or files, if the other was
     *    for a different address). If the second try ALSO fails, the error goes
     *    to the caller and the page says "could not be filed, try again" -
     *    nothing was filed by that press either way.
     *
     * @param int    $siteId           The organisation the administrator is in (`Site::id()`).
     * @param string $address          The address as typed. Spaces round it are dropped.
     * @param bool   $checkedOffPortal True only when the "I have checked" box was ticked.
     * @param int    $adminId          Who is filing it.
     * @param string $howChecked       The administrator's note on how they checked (D-148).
     *   Spaces round it are dropped; it must not be empty and must be at most
     *   VISITOR_NOTE_MAX characters. Runs of white space, line breaks
     *   included, are made one space, so the trail holds one line.
     *
     * @return array{outcome: string, requestID: int} `outcome` is 'filed',
     *   'not-checked', 'no-note', 'note-too-long', 'not-an-address' or
     *   'already-open'; `requestID` is the new request, or the open one, or 0.
     *
     * @throws \Throwable If the database refuses. Nothing is then filed.
     */
    public static function fileVisitorAddressRequest(int $siteId, string $address, bool $checkedOffPortal, int $adminId, string $howChecked = ''): array
    {
        if ($checkedOffPortal !== true) {
            return ['outcome' => 'not-checked', 'requestID' => 0];
        }
        $note = trim((string) preg_replace('/\s+/u', ' ', $howChecked));
        if ($note === '') {
            return ['outcome' => 'no-note', 'requestID' => 0];
        }
        if (mb_strlen($note) > self::VISITOR_NOTE_MAX) {
            return ['outcome' => 'note-too-long', 'requestID' => 0];
        }
        $address = trim($address);
        if ($address === '' || mb_strlen($address) > 255 || filter_var($address, FILTER_VALIDATE_EMAIL) === false
            || self::isTombstoneAddress($address) === true
        ) {
            return ['outcome' => 'not-an-address', 'requestID' => 0];
        }

        $db   = App::db();
        $kind = self::KIND_VISITOR_ADDRESS;

        $file = static fn (): array => self::asOneStep($db, static function () use ($db, $siteId, $address, $adminId, $kind, $note): array {
            $stmt = $db->prepare(
                'SELECT `requestID`, `subjectEmail` FROM `tblErasureRequest` '
                . 'WHERE `siteID` = ? AND `subjectKind` = ? AND `status` IN (\'pending_review\', \'processing\') '
                . 'ORDER BY `requestID` FOR UPDATE'
            );
            if ($stmt === false) {
                throw new \RuntimeException('the open requests could not be read: ' . $db->error);
            }
            $stmt->bind_param('is', $siteId, $kind);
            $stmt->execute();
            $open = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            foreach ($open as $row) {
                if (MailQueue::listHasAddress((string) $row['subjectEmail'], $address) === true) {
                    return ['outcome' => 'already-open', 'requestID' => (int) $row['requestID']];
                }
            }

            $stmt = $db->prepare(
                'INSERT INTO `tblErasureRequest` (`siteID`, `userID`, `subjectEmail`, `subjectName`, `confirmToken`, '
                . '`status`, `confirmedAt`, `dueBy`, `subjectKind`) '
                . 'VALUES (?, NULL, ?, NULL, NULL, \'pending_review\', NOW(), DATE_ADD(NOW(), INTERVAL 1 MONTH), ?)'
            );
            if ($stmt === false) {
                throw new \RuntimeException('the erasure request could not be saved: ' . $db->error);
            }
            $stmt->bind_param('iss', $siteId, $address, $kind);
            $stmt->execute();
            $requestId = (int) $stmt->insert_id;
            $stmt->close();

            self::logAudit(
                $db,
                $requestId,
                'filed',
                'tblErasureRequest',
                null,
                'Filed by the administrator with account #' . $adminId . ' for an e-mail address, to reach the event '
                . 'suggestions and the anonymous-form prayer requests sent with it, whether or not the address also '
                . 'belongs to an account (D-140, D-176). The administrator states that they '
                . 'checked, outside the portal, that the request comes from the person who uses this address, and '
                . 'noted how (D-148): "' . $note . '". No e-mail was sent to it (D-149). Nothing has been erased by '
                . 'this: the request is at pending review, and an administrator still has to run it. It reaches this '
                . 'organisation (D-150): the name and address given with event suggestions here, the name, address, '
                . 'network address and words of anonymous prayer requests sent here with it, activity records '
                . 'written before #963 that quote the address, and the approval e-mails sent to it - including a '
                . 'send-log row recorded under no organisation, which cannot be told apart from this one\'s; no '
                . 'account is touched, even one using the same address.'
            );

            return ['outcome' => 'filed', 'requestID' => $requestId];
        });

        try {
            return $file();
        } catch (\mysqli_sql_exception $e) {
            // 1213: this press lost a deadlock with another (see the
            // docblock). Its transaction was rolled back by asOneStep(), so
            // nothing of it was saved; try once more, from the start.
            if ((int) $e->getCode() !== 1213) {
                throw $e;
            }

            return $file();
        }
    }

    /** The longest note on how a visitor was checked (D-148). It is kept for ever, so it is kept short. */
    public const VISITOR_NOTE_MAX = 300;

    /**
     * 🗑️ Carry out a request filed for an e-mail address (#964, D-140; #1009, D-176).
     *
     * The caller must have moved the request to `processing` first, exactly as
     * for `execute()` (process.php's claim). This refuses — changing nothing —
     * any request that is not a visitor-address request at `processing`.
     *
     * -------------------------------------------------------------------------
     * FIVE STEPS, EACH WITH ITS OWN AUDIT LINE, AND NOTHING ELSE
     * -------------------------------------------------------------------------
     *   1. The suggestions: `submitterName` and `submitterEmail` are emptied on
     *      every event at this organisation suggested WITHOUT signing in with
     *      this address. The event itself — its name, times, place, status,
     *      who approved it — is the organisation's and is kept.
     *      FIRST, which NARROWS - does not close - the window in which an
     *      approval pressed while the run is going still e-mails the visitor.
     *      An approval that reads the row AFTER this step commits finds no
     *      address and sends nothing. But `EventSuggestions::tellSuggesterApproved()`
     *      reads the address with a plain read, and `Mailer::send()` can take
     *      seconds before it writes its send-log row (or keeps the message in
     *      the queue). So an approval that read the address just BEFORE this
     *      step committed can still write ONE send-log row, or one waiting
     *      message, after steps 3 and 4 have passed. Admin, Integrations,
     *      Email's "Recent sends" shows only the last ten sends, so such a
     *      row is quickly pushed off it and cannot be relied on to show it;
     *      if an approval may have been pressed while the request ran, a
     *      fresh request for the address clears it. Holding the event row locked across a mail send to close
     *      the window was rejected: a send can wait on a mail server for a long
     *      time, and every edit of that event would wait with it.
     *   2. The anonymous prayer requests (#1009, D-176): every prayer request
     *      at this organisation sent through the anonymous form (linked to no
     *      account, `submitterID IS NULL`) whose `submitterEmail` IS this address has
     *      the name, the address and the network address it was sent from
     *      emptied, AND the visitor's own words (`subject`, `body`) and a
     *      prayer partner's note about them (`partnerNote`) - exactly what a
     *      member's own erasure empties on their requests (D-016, #715;
     *      VISITOR_PRAYER_NULL_COLS). The row stays: the organisation's record
     *      that a request was made and prayed for. A request sent without an
     *      e-mail address cannot be found this way at all, and is not.
     *   3. The activity log: a record written before #963 by the public form
     *      read "Event #N submitted by anonymous <address>". Such a record at
     *      this organisation, naming nobody's account, whose address IS this
     *      one, has the address replaced by "[erased]" AND its network address,
     *      browser, request headers, session fingerprint and session facts
     *      emptied - the treatment a member's own records get; the record
     *      stays.
     *   4. The mail queue: a waiting approval e-mail to this address, kept for
     *      this organisation, is deleted, so it can never be sent afterwards.
     *      BEFORE the send log, for the same reason `execute()` puts it first:
     *      it waits for a run of the mail job to finish, so anything that run
     *      writes into the send log is there for step 5 to clean.
     *   5. The send log: the address is taken out of the record of each
     *      approval e-mail to it, and that row's reason text emptied. The row
     *      stays — it is the organisation's record that a message was sent.
     *      A row recorded under NO organisation is treated as this one's, so
     *      it is cleared even if it was really another organisation's; and a
     *      row recorded under ANOTHER organisation is not reached. A queued
     *      approval e-mail the scheduled job later sends through Microsoft
     *      365 or Google is recorded under the message's own organisation
     *      since #1006 (12 November 2026); before that it was recorded under
     *      whichever organisation the job was working in, so a row written
     *      by an earlier version may still sit under another organisation
     *      and is not reached.
     *
     * -------------------------------------------------------------------------
     * WHAT IT DELIBERATELY DOES NOT DO
     * -------------------------------------------------------------------------
     * - It touches NO ACCOUNT and no row found through one — even when a member
     *   uses the same address. The person who asked MAY have an account: a
     *   request a member sent through the anonymous prayer form while signed in
     *   carries none (#988), so this request is the only route to it, and the
     *   address it is filed for is then usually theirs (#1009 round 2 tells
     *   administrators to file it for them). What is found THROUGH an account
     *   is left to that member's own erasure, which is checked by the e-mail
     *   link sent to them; a request by address reaching an account would let an
     *   administrator's say-so empty a member's records. Nothing here looks the
     *   address up in tblUsers, so nothing here may say it has no account (the
     *   filed line said so until #1009 round 3).
     * - It reaches only THIS ORGANISATION's suggestions, prayer requests and
     *   mail. Another
     *   organisation on the same installation may be a different party whose
     *   administrator did not check who is asking (the one-install,
     *   many-organisations rule); that organisation files its own request.
     * - It looks only at the approval e-mail (EventSuggestions::APPROVAL_SUBJECT),
     *   the one message the portal sends because of a suggestion (D-134). Any other mail to
     *   the same address is somebody's own and is left alone.
     * - It does not look at the Errors page: a mail server's refusal there has
     *   no subject, so nothing says it was about the approval e-mail. The
     *   Errors page has no clear-out of its own: its lines are deleted by the
     *   retention clear-out (`run_retention_sweep()` -> `log_sweep('errors')`,
     *   once `errors.retentionDays` has passed), which runs only from the
     *   scheduled job `cron/retention-sweep` or when a global administrator
     *   presses Run Sweep Now on Admin, Maintenance, Retention. Where neither
     *   happens, they stay.
     * - Its address match is EXACT apart from capitals and the spaces round it
     *   (the database's comparison would also let `josé@` match `jose@` under
     *   this schema's collation, so the database only finds candidates and
     *   PHP decides, as `eraseEmailLogRecipients()` does).
     *
     * Like `execute()`, a failed step puts the request back to pending review
     * untouched, so running it again finds the address; every step is safe to
     * repeat. It never needs the free-text review (#724). Step 2 does empty
     * somebody's own words, but the review exists to decide which lines of a
     * MEMBER's free text are about them; an anonymous prayer request is the
     * visitor's own words about their own request by construction, which is
     * what D-016 empties without a review for a member's requests too.
     *
     * @param int      $requestId     The request, at `processing`.
     * @param int|null $processedByID The administrator who pressed Execute.
     *
     * A REFUSAL IS ANSWERED, NOT THROWN (#1032): when the run cannot begin at
     * all (the request cannot be read, is not a request for an address at
     * "processing", or holds no address), the request is put back to pending
     * review and `refused` says why. Nothing has been erased. It used to throw,
     * and the page then said the run had "stopped part way", with the request
     * left at "processing".
     *
     * @return array{changed: bool, steps: int, failed: int, handWorkOnly: array<string, string>, refused?: string, status?: string}
     *   As `execute()`; `handWorkOnly` is always empty. `status` is the request's
     *   status after a refusal ('' when it could not be read).
     *
     * @throws \RuntimeException When the run had to stop part way; the message
     *   says where it was left.
     */
    public static function executeVisitorAddress(int $requestId, ?int $processedByID = null): array
    {
        self::allowTimeForTheRun();

        $db = App::db();

        try {
            $stmt = $db->prepare(
                'SELECT `siteID`, `subjectEmail`, `subjectKind`, `status` FROM `tblErasureRequest` WHERE `requestID` = ? LIMIT 1'
            );
            if ($stmt === false) {
                throw new \RuntimeException((string) $db->error);
            }
            $stmt->bind_param('i', $requestId);
            $stmt->execute();
            $request = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        } catch (\Throwable $e) {
            return self::refuseVisitorRun(
                $db,
                $requestId,
                false,
                'Erasure request #' . $requestId . ' could not be read, and nothing was changed.'
            );
        }
        if ($request === null
            || (string) $request['subjectKind'] !== self::KIND_VISITOR_ADDRESS
            || (string) $request['status'] !== 'processing'
        ) {
            return self::refuseVisitorRun(
                $db,
                $requestId,
                $request !== null,
                'Erasure request #' . $requestId . ' is not a request for an e-mail address that is being '
                . 'carried out, so nothing was changed.'
            );
        }
        $siteId  = (int) $request['siteID'];
        $address = trim((string) $request['subjectEmail']);
        if ($address === '' || self::isTombstoneAddress($address) === true) {
            return self::refuseVisitorRun(
                $db,
                $requestId,
                true,
                'Erasure request #' . $requestId . ' holds no address to search for, so nothing was changed.'
            );
        }

        $subject = EventSuggestions::APPROVAL_SUBJECT;
        $steps   = 0;
        $failed  = 0;
        $changed = false;
        $status  = '';
        try {
            $outcomes   = [];
            $outcomes[] = self::asOneStep($db, static fn (): string => self::eraseSuggesterDetails($db, $requestId, $address, $siteId));
            $outcomes[] = self::asOneStep($db, static fn (): string => self::eraseAnonymousPrayerRequests($db, $requestId, $address, $siteId));
            $outcomes[] = self::asOneStep($db, static fn (): string => self::eraseVisitorActivityRecords($db, $requestId, $address, $siteId));
            $outcomes[] = self::asOneStep($db, static fn (): string => self::eraseMailQueueMessages($requestId, $address, $subject, $siteId));
            $outcomes[] = self::asOneStep($db, static fn (): string => self::eraseEmailLogRecipients($requestId, $address, $subject, $siteId));
            foreach ($outcomes as $outcome) {
                $steps++;
                if ($outcome === self::STEP_FAILED) {
                    $failed++;
                } elseif ($outcome === self::STEP_CHANGED) {
                    $changed = true;
                }
            }

            if ($failed === 0) {
                self::closeVisitorAddressRequest($db, $requestId, $processedByID, $steps);

                return ['changed' => $changed, 'steps' => $steps, 'failed' => 0, 'handWorkOnly' => []];
            }

            $status = self::putBackToPendingReview($db, $requestId);
            self::logAudit(
                $db,
                $requestId,
                'failed',
                'tblErasureRequest',
                null,
                $failed . ' of ' . $steps . ' steps failed, so the request was not closed. ' . self::statusSentence($status)
            );
        } catch (\Throwable $e) {
            throw self::stopped($db, $requestId, $e);
        }

        if ($status !== 'pending_review') {
            throw new \RuntimeException(
                'Erasure request #' . $requestId . ': ' . $failed . ' of ' . $steps . ' steps failed. ' . self::statusSentence($status)
            );
        }

        return ['changed' => $changed, 'steps' => $steps, 'failed' => $failed, 'handWorkOnly' => []];
    }

    /**
     * 🚫 A visitor-address run that never began (#1032): put the request back to
     *    waiting, note it on the request's report where there is one, and answer
     *    with the reason. Nothing has been erased. The put-back only moves a
     *    request still at "processing".
     *
     * @return array{changed: bool, steps: int, failed: int, handWorkOnly: array<string, string>, refused: string, status: string}
     */
    private static function refuseVisitorRun(\mysqli $db, int $requestId, bool $exists, string $why): array
    {
        $status = self::putBackToPendingReview($db, $requestId);
        if ($exists === true) {
            try {
                self::asOneStep($db, static function () use ($db, $requestId): void {
                    self::logAudit($db, $requestId, 'skip', 'tblErasureRequest', null,
                        'the run was refused before it began, so nothing was erased');
                });
            } catch (\Throwable $e) {
                error_log('[WebMS-Intra] GdprEraser: could not note the refusal of erasure #' . $requestId . ': ' . get_class($e));
            }
        }

        return ['changed' => false, 'steps' => 0, 'failed' => 0, 'handWorkOnly' => [], 'refused' => $why, 'status' => $status];
    }

    /**
     * ⏳ The requests of this organisation that have stood at "processing" with no
     *    sign of a run for STUCK_AFTER_MINUTES (#591): the ones the list explains.
     *    The same test as putBackStuckRequest(). Empty when the question cannot be
     *    asked (a database not yet upgraded has no `claimedAt`), so the list still
     *    opens.
     *
     * @return list<int>
     */
    public static function stuckRequestIds(int $siteId): array
    {
        try {
            $db   = App::db();
            $stmt = $db->prepare(
                "SELECT `requestID` FROM `tblErasureRequest` WHERE `siteID` = ? AND `status` = 'processing' "
                . 'AND (`claimedAt` IS NULL OR `claimedAt` < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . self::STUCK_AFTER_MINUTES . ' MINUTE))'
            );
            if ($stmt === false) {
                return [];
            }
            $stmt->bind_param('i', $siteId);
            $stmt->execute();
            $ids = array_map(static fn (array $r): int => (int) $r['requestID'], $stmt->get_result()->fetch_all(MYSQLI_ASSOC));
            $stmt->close();

            return $ids;
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * 📅 Step 1 of a visitor-address request (#964): empty the name and the
     *    address a visitor gave when suggesting an event.
     *
     * Every event at this organisation suggested WITHOUT signing in
     * (`submittedByID IS NULL`; a signed-in suggestion stores no address at
     * all) whose `submitterEmail` IS this address, capitals and the spaces
     * round it aside. Deleted events and every status — waiting, approved,
     * turned down — are included: the details are on the row whatever became
     * of it. An event copied in from an outside calendar is never a suggestion
     * (`externalFeedID IS NULL`).
     *
     * The LIKE only finds candidates, with `\`, `%` and `_` escaped; the exact
     * comparison is made here, row by row, and each row is emptied by its own
     * number. `FOR UPDATE` holds the rows because this runs inside the step's
     * own transaction (asOneStep()). `updatedAt` is written back as it was:
     * nobody changed the event, and the date it was last edited should still
     * say when somebody did.
     *
     * Exactly one audit line, including when nothing matched. A failure is a
     * FAILED step, not a crash; the fault's own words are not recorded,
     * because a database's refusal can quote the value it was handed.
     *
     * @return string One of the STEP_ constants.
     */
    private static function eraseSuggesterDetails(\mysqli $db, int $requestId, string $address, int $siteId): string
    {
        $like    = '%' . addcslashes($address, '\\%_') . '%';
        $wanted  = mb_strtolower(trim($address));
        $emptied = 0;
        $problem = false;
        try {
            $find = $db->prepare(
                'SELECT `eventID`, `submitterEmail` FROM `tblEvents` '
                . 'WHERE `siteID` = ? AND `submittedByID` IS NULL AND `externalFeedID` IS NULL '
                . 'AND `submitterEmail` LIKE ? FOR UPDATE'
            );
            $find->bind_param('is', $siteId, $like);
            $find->execute();
            $rows = $find->get_result()->fetch_all(MYSQLI_ASSOC);
            $find->close();

            $clear = $db->prepare(
                'UPDATE `tblEvents` SET `submitterName` = NULL, `submitterEmail` = NULL, `updatedAt` = `updatedAt` '
                . 'WHERE `eventID` = ? AND `submittedByID` IS NULL'
            );
            foreach ($rows as $row) {
                if ($wanted === '' || mb_strtolower(trim((string) $row['submitterEmail'])) !== $wanted) {
                    continue; // a longer address that merely contains it, or one differing by more than capitals
                }
                $eventId = (int) $row['eventID'];
                $clear->bind_param('i', $eventId);
                $clear->execute();
                $emptied++;
            }
            $clear->close();
        } catch (\Throwable $e) {
            $problem = true;
        }

        if ($problem === true) {
            self::logAudit($db, $requestId, 'failed', 'tblEvents', null, 'the name and address given with event suggestions could not be emptied; run the request again');

            return self::STEP_FAILED;
        }
        if ($emptied > 0) {
            self::logAudit(
                $db,
                $requestId,
                'anonymise',
                'tblEvents',
                $emptied . ' events',
                'the name and e-mail address given with an event suggestion at this organisation, made without signing '
                . 'in, emptied on ' . $emptied . ' event(s); the events themselves and everything else on them are kept'
            );

            return self::STEP_CHANGED;
        }
        self::logAudit($db, $requestId, 'none', 'tblEvents', null, 'no event suggested at this organisation without signing in carries this address');

        return self::STEP_UNCHANGED;
    }

    /**
     * The columns a visitor-address request empties on an anonymous prayer
     * request (#1009, D-176): the same list the catalogue's tblPrayerRequests
     * instruction empties on a MEMBER's own requests (`submitterID`), so a
     * visitor's request is treated exactly as a member's is (D-016, #715).
     * Kept as its own constant because that instruction lives inside
     * catalogue(); tools/gdpr-coverage-selftest.php fails if the two differ.
     */
    public const VISITOR_PRAYER_NULL_COLS = ['submitterName', 'submitterEmail', 'submitterIP', 'subject', 'body', 'partnerNote'];

    /**
     * 🙏 Step 2 of a visitor-address request (#1009, D-176): the anonymous
     *    prayer requests sent to this organisation with this address.
     *
     * `prayer-requests/anonymous-save.php` stores a visitor's name, e-mail
     * address and network address on the request (`submitterName`,
     * `submitterEmail`, `submitterIP`). It stores no account - not even for a
     * member who is signed in (#988) - so an ordinary erasure, which finds a
     * person through their account, can never reach them. D-176 (the owner,
     * 12 November 2026): the same request by e-mail address as an event
     * suggestion (D-140, D-148 to D-150) reaches them, and the network
     * address, kept until then, is emptied by it.
     *
     * EXACTLY THESE ROWS: at this organisation (D-150); sent WITHOUT an
     * account (`submitterID IS NULL`, in BOTH statements, so a member's own
     * request can never be reached through a visitor request whatever it
     * holds); whose `submitterEmail` IS this address, capitals and the spaces
     * round it aside. The LIKE only finds candidates (`\`, `%` and `_`
     * escaped); the exact comparison is made here, row by row, and each row is
     * emptied by its own number, as eraseSuggesterDetails() does.
     *
     * WHAT IS EMPTIED: VISITOR_PRAYER_NULL_COLS - the name, the address, the
     * network address, the visitor's own words and a partner's note about
     * them. That is exactly what a member's own erasure empties on their
     * requests (D-016: "empty a person's own words about themselves"); a
     * first reading of D-176 that emptied only the three contact columns
     * would have left the very half-measure the catalogue's own note on this
     * table calls hard to defend. WHAT STAYS: the row, its organisation,
     * kind, status, when it was made and answered, and who moderated it and
     * who was given it to pray for - the organisation's own record.
     * `updatedAt` is written back as it was.
     *
     * WHAT IT CANNOT REACH: a request sent without an e-mail address. Nothing
     * on it says whose it is, so a request by address cannot find it. Its
     * network address is not kept for ever on that account, though: the
     * retention clear-out empties `submitterIP` once it is older than the
     * organisation's network-address period (NetworkAddressRetention::PLACES,
     * D-188, #1019). It runs as the nightly scheduled job where that has been
     * set up, or when a global administrator runs it by hand on Admin,
     * Maintenance, Retention. Nothing empties it where the period in force
     * for the organisation is "keep for ever": its own choice of that where
     * the installation allows it, or the installation's "keep for ever" when
     * the organisation has chosen no shorter period. The request itself
     * stays: nothing under web/ deletes a prayer request (no DELETE of
     * tblPrayerRequests anywhere).
     *
     * Exactly one audit line, including when nothing matched. A failure is a
     * FAILED step, not a crash; the fault's own words are not recorded.
     *
     * @return string One of the STEP_ constants.
     */
    private static function eraseAnonymousPrayerRequests(\mysqli $db, int $requestId, string $address, int $siteId): string
    {
        $like    = '%' . addcslashes($address, '\\%_') . '%';
        $wanted  = mb_strtolower(trim($address));
        $emptied = 0;
        $problem = false;
        try {
            $find = $db->prepare(
                'SELECT `requestID`, `submitterEmail` FROM `tblPrayerRequests` '
                . 'WHERE `siteID` = ? AND `submitterID` IS NULL AND `submitterEmail` LIKE ? FOR UPDATE'
            );
            $find->bind_param('is', $siteId, $like);
            $find->execute();
            $rows = $find->get_result()->fetch_all(MYSQLI_ASSOC);
            $find->close();

            $emptiedCols = implode(', ', array_map(static fn (string $c): string => '`' . $c . '` = NULL', self::VISITOR_PRAYER_NULL_COLS));
            $clear       = $db->prepare(
                'UPDATE `tblPrayerRequests` SET ' . $emptiedCols . ', `updatedAt` = `updatedAt` '
                . 'WHERE `requestID` = ? AND `submitterID` IS NULL'
            );
            foreach ($rows as $row) {
                if ($wanted === '' || mb_strtolower(trim((string) $row['submitterEmail'])) !== $wanted) {
                    continue; // not this address: a longer one containing it, or one differing by more than capitals
                }
                $prayerId = (int) $row['requestID'];
                $clear->bind_param('i', $prayerId);
                $clear->execute();
                $emptied++;
            }
            $clear->close();
        } catch (\Throwable $e) {
            $problem = true;
        }

        if ($problem === true) {
            self::logAudit($db, $requestId, 'failed', 'tblPrayerRequests', null, 'the name, address and words of anonymous prayer requests could not be emptied; run the request again');

            return self::STEP_FAILED;
        }
        if ($emptied > 0) {
            self::logAudit(
                $db,
                $requestId,
                'anonymise',
                'tblPrayerRequests',
                $emptied . ' requests',
                'the name, e-mail address, network address, own words and any prayer partner\'s note emptied on '
                . $emptied . ' prayer request(s) sent to this organisation through the anonymous form, which links no account; the requests '
                . 'themselves are kept (D-176, D-016)'
            );

            return self::STEP_CHANGED;
        }
        self::logAudit($db, $requestId, 'none', 'tblPrayerRequests', null, 'no anonymous prayer request sent to this organisation carries this address');

        return self::STEP_UNCHANGED;
    }

    /**
     * The columns emptied on a visitor's old activity record (#964 round 3):
     * the same list the catalogue's tblActivityLogs instruction empties on a
     * member's own records. Kept as its own constant because that instruction
     * lives inside catalogue(); the coverage test fails if the two differ.
     */
    public const VISITOR_ACTIVITY_NULL_COLS = ['requestHeaders', 'sessionID', 'visitorIP', 'userAgent', 'sessionDataSnapshot'];

    /** The ONE wording the public form used, before #963, for a visitor's suggestion. Matched exactly. */
    private const PRE_963_SUGGESTION_RECORD = '/^Event #(\d+) submitted by anonymous (.*)$/su';

    /**
     * 🧾 Step 3 of a visitor-address request (#964): the activity records the
     *    public form wrote BEFORE #963, which quote the visitor's address.
     *
     * Until #963 `calendar/submit-save.php` recorded a visitor's suggestion as
     * `Event #N submitted by anonymous <address>` (established by
     * `git show 6043f25a^:web/_apps/calendar/submit-save.php`, the
     * `Logger::activity('EventSubmitted', …)` line). The record names no account
     * (`userID` is empty: the visitor was not signed in), so no ordinary erasure
     * reaches it, and the activity log keeps a description as written for as
     * long as it keeps the record - for ever where that is the choice (#932).
     *
     * EXACTLY THAT RECORD AND NOTHING ELSE: `activityType` 'EventSubmitted', at
     * this organisation (D-150), naming no account, whose WHOLE description is
     * that fixed sentence AND whose address part IS this address (capitals and
     * the spaces round it aside, as every other step here). A description that
     * merely mentions the address somewhere is somebody else's words and is
     * left alone - matching free text by an address would reach records about
     * other things. The LIKE only finds candidates; the pattern decides.
     *
     * The address is replaced by "[erased]", the word the send log uses, AND
     * the five columns that tie the record to a browser are emptied:
     * `requestHeaders`, `sessionID`, `visitorIP`, `userAgent`,
     * `sessionDataSnapshot` - exactly the columns the catalogue's own
     * `tblActivityLogs` instruction empties on a member's records (`nullCols`
     * there; VISITOR_ACTIVITY_NULL_COLS here must stay the same list, and
     * tools/gdpr-coverage-selftest.php compares them). A first version
     * rewrote the description alone, which left event #N tied to the
     * visitor's network address and browser - the independent check measured
     * it. The record, its event number, its type, its organisation and its
     * time stay: the organisation's record that a suggestion was made.
     *
     * Exactly one audit line, including when nothing matched; a failure is a
     * FAILED step, and the fault's own words are not recorded.
     *
     * @return string One of the STEP_ constants.
     */
    private static function eraseVisitorActivityRecords(\mysqli $db, int $requestId, string $address, int $siteId): string
    {
        $like     = 'Event #% submitted by anonymous %' . addcslashes($address, '\\%_') . '%';
        $wanted   = mb_strtolower(trim($address));
        $type     = 'EventSubmitted';
        $replaced = 0;
        $problem  = false;
        try {
            $find = $db->prepare(
                'SELECT `logID`, `activityDescription` FROM `tblActivityLogs` '
                . 'WHERE `activityType` = ? AND `siteID` = ? AND `userID` IS NULL AND `activityDescription` LIKE ? FOR UPDATE'
            );
            $find->bind_param('sis', $type, $siteId, $like);
            $find->execute();
            $rows = $find->get_result()->fetch_all(MYSQLI_ASSOC);
            $find->close();

            $emptied = implode(', ', array_map(static fn (string $c): string => '`' . $c . '` = NULL', self::VISITOR_ACTIVITY_NULL_COLS));
            $write   = $db->prepare(
                'UPDATE `tblActivityLogs` SET `activityDescription` = ?, ' . $emptied . ' WHERE `logID` = ? AND `userID` IS NULL'
            );
            foreach ($rows as $row) {
                if (preg_match(self::PRE_963_SUGGESTION_RECORD, (string) $row['activityDescription'], $m) !== 1
                    || $wanted === '' || mb_strtolower(trim($m[2])) !== $wanted
                ) {
                    continue; // another sentence, or another address
                }
                $text  = 'Event #' . $m[1] . ' submitted by anonymous [erased]';
                $logId = (int) $row['logID'];
                $write->bind_param('si', $text, $logId);
                $write->execute();
                $replaced++;
            }
            $write->close();
        } catch (\Throwable $e) {
            $problem = true;
        }

        if ($problem === true) {
            self::logAudit($db, $requestId, 'failed', 'tblActivityLogs', null, 'the address could not be taken out of the activity records of a suggestion; run the request again');

            return self::STEP_FAILED;
        }
        if ($replaced > 0) {
            self::logAudit(
                $db,
                $requestId,
                'anonymise',
                'tblActivityLogs',
                $replaced . ' records',
                'the address taken out of ' . $replaced . ' activity record(s) of a suggestion made without signing in, '
                . 'written before #963 as "submitted by anonymous" and the address, and their network address, browser, '
                . 'request headers, session fingerprint and session facts emptied; the records are kept'
            );

            return self::STEP_CHANGED;
        }
        self::logAudit($db, $requestId, 'none', 'tblActivityLogs', null, 'no activity record of a suggestion at this organisation quotes this address');

        return self::STEP_UNCHANGED;
    }

    /**
     * 🏁 Close a visitor-address request (#964): the closing line and the
     *    change to the request in ONE transaction, as `closeRequest()` does.
     *
     * Only THIS request is closed. `closeRequest()` also closes the person's
     * other open requests and clears them, matched on the ACCOUNT number; a
     * visitor has none, and matching other requests on the text of an address
     * is exactly what that method refuses to do. A second open request for the
     * same address cannot normally exist (`fileVisitorAddressRequest()` refuses
     * one); if one did, running it finds nothing and clears its own copy.
     *
     * The address goes from the request — replaced, because the column may not
     * be empty, with that row's own made-up `deleted-<number>` address — for
     * the same reason as `closeRequest()`: a request that still shows the
     * address of somebody who asked to be forgotten has not forgotten them.
     *
     * @throws \Throwable If anything fails. Nothing is then changed, and the
     *   caller puts the request back.
     */
    private static function closeVisitorAddressRequest(\mysqli $db, int $requestId, ?int $processedByID, int $steps): void
    {
        if ($db->begin_transaction() === false) {
            throw new \RuntimeException('a transaction could not be started: ' . $db->error);
        }
        try {
            self::logAudit(
                $db,
                $requestId,
                'completed',
                'tblErasureRequest',
                null,
                'All ' . $steps . ' steps ran and none failed. The request is closed, and the e-mail address is '
                . 'cleared from it.'
            );
            [$before, $after] = explode('{rid}', self::TOMBSTONE_EMAIL);
            $kind = self::KIND_VISITOR_ADDRESS;
            $stmt = $db->prepare(
                "UPDATE `tblErasureRequest` SET `status` = 'completed', `processedAt` = NOW(), `processedByID` = ?, "
                . '`subjectName` = NULL, `notes` = NULL, `confirmToken` = NULL, `subjectEmail` = CONCAT(?, `requestID`, ?) '
                . "WHERE `requestID` = ? AND `status` = 'processing' AND `subjectKind` = ?"
            );
            $stmt->bind_param('issis', $processedByID, $before, $after, $requestId, $kind);
            $stmt->execute();
            $closed = (int) $stmt->affected_rows === 1;
            $stmt->close();
            if ($closed === false) {
                throw new \RuntimeException('the request was no longer being carried out, so it was not closed');
            }
            if ($db->commit() === false) {
                throw new \RuntimeException('closing the request could not be saved: ' . $db->error);
            }
        } catch (\Throwable $e) {
            try {
                $db->rollback();
            } catch (\Throwable $rollbackProblem) {
                error_log('[WebMS-Intra] GdprEraser: rollback failed while closing erasure #' . $requestId . ': ' . $rollbackProblem->getMessage());
            }
            throw $e;
        }
    }

    /** One plain sentence saying where a request was left, from its real status. */
    private static function statusSentence(string $status): string
    {
        if ($status === 'pending_review') {
            return 'The request is back at pending review with the person\'s details still on it and every address '
                . 'it searches by still recorded, so it can be run again.';
        }

        return 'The request could NOT be put back to pending review'
            . ($status === '' ? '' : ' (its status is "' . $status . '")')
            . ', so it has to be set back by hand before it can be run again.';
    }

    /**
     * 🛑 The run has to stop. Put the request back, and build the message.
     *
     * Reached when something threw outside a step's own guard. processEntry()
     * and the dedicated steps catch a failing data statement themselves and
     * record it, so in practice this means the audit trail could not be
     * written - and erasing more with no record of it would be worse than
     * stopping.
     */
    private static function stopped(\mysqli $db, int $requestId, \Throwable $cause): \RuntimeException
    {
        // Abandon anything half done on this connection (closeRequest() may
        // have left a transaction open), so the put-back is not part of it.
        try {
            $db->rollback();
        } catch (\Throwable $ignored) {
            // Nothing was open, or the connection has gone; the put-back
            // below then fails too and the message says so.
        }

        $status = self::putBackToPendingReview($db, $requestId);
        error_log('[WebMS-Intra] GdprEraser: erasure #' . $requestId . ' stopped before it finished: '
            . get_class($cause) . ': ' . $cause->getMessage());

        return new \RuntimeException(
            'Erasure request #' . $requestId . ' stopped before it finished (' . $cause->getMessage() . '). '
            // Was "Nothing was lost: every step already done is recorded".
            // Not quite true: statement PDFs deleted just before the stop
            // cannot be un-deleted, and if their audit line is what failed
            // there is no record of them (see asOneStep()).
            . 'Every step is safe to repeat. Each step already done is in the audit trail, with one possible '
            . 'exception: giving-statement files deleted just before the stop. '
            . self::statusSentence($status),
            0,
            $cause
        );
    }

    /**
     * 🔢 Will an ANONYMISE instruction leave the person's account number on
     *    the rows it changes? (#927)
     *
     * THE ONE RULE, asked by processEntry() when it decides whether to empty
     * the link, and by inventory() when it words the row a member reads. It
     * exists because the two used to be separate: the step kept the number
     * wherever the database refuses to empty the column (an expense claim's
     * `userID`), while Request erasure labelled every anonymise row "kept,
     * with some details about you removed" - true word by word, and read as
     * "nothing links it to me any more", which is not true of a claim (D-113).
     *
     *   - A row found through its PARENT (#709) holds no number of the
     *     person's: what links it to them is on the parent. False.
     *   - The account row itself (`tblUsers`) IS the number; it stays, with
     *     its details replaced. True.
     *   - Otherwise the number stays exactly when the database will not let
     *     the column be empty (`$canBeEmptied` is the database's own answer,
     *     nullableColumns(), never the schema file's).
     *
     * @param array<string, mixed>|null $via     The instruction's `subjectVia`, or null.
     * @param list<string>              $canBeEmptied
     */
    private static function anonymiseKeepsNumber(string $table, string $col, ?array $via, array $canBeEmptied): bool
    {
        if ($via !== null) {
            return false;
        }
        if ($table === 'tblUsers') {
            return true;
        }

        return in_array($col, $canBeEmptied, true) === false;
    }

    /**
     * 🧾 The columns of `$table` through which a person OWNS a row, other than
     *    the "acted on it" column `$actorCol` (#970, round 2 of its check).
     *
     * Worked out from catalogue() itself, never typed: every other instruction
     * on the same table that matches directly on a column that is NOT an
     * "acted on it" column (not in ACTOR_COLUMNS, not parent-matched). Such a
     * row is counted, and worded, on that instruction's own line, so
     * inventory() leaves it out of the "acted on it" count, whose words say
     * "somebody else's". Measured cases: a gift recorded for oneself
     * (`tblGivingEntry`: `recordedByID` beside `donorID`), a giving statement
     * a treasurer issued to themselves (`tblGivingStatementLog`: `createdByID`
     * beside `donorID`), a leadership assignment somebody made of themselves
     * (`tblLeadershipAssignments`: `createdByID` beside `userID`).
     *
     * USED FOR THE COUNT ONLY. The erasure matches on whereForEntry() alone,
     * so the "acted on it" column is still emptied on the person's own rows.
     *
     * @return list<string> Plain column names (each checked to be one).
     */
    private static function ownedElsewhere(string $table, string $actorCol): array
    {
        if (in_array($actorCol, self::ACTOR_COLUMNS, true) === false) {
            return [];
        }
        // Built once per request: catalogue() reads the written list from
        // disk, and inventory() asks this for every "acted on it" line.
        static $ownBy = null;
        if ($ownBy === null) {
            $ownBy = [];
            foreach (self::catalogue() as $other) {
                $col = (string) ($other['userCol'] ?? '');
                if ($col === '' || isset($other['subjectVia']) === true || in_array($col, self::ACTOR_COLUMNS, true) === true
                    || preg_match('/\A[A-Za-z0-9_]+\z/', $col) !== 1
                ) {
                    continue;
                }
                $ownBy[(string) $other['table']][$col] = true;
            }
        }

        return array_keys($ownBy[$table] ?? []);
    }

    /**
     * 🗣️ The words beside one inventory() row: what the erasure will do to
     *    those records, as a member reads it on Request erasure and My data.
     *
     * THE ONE PLACE (#927). Worked out from the row's `action` AND its
     * `keepsNumber`, so a row that keeps the account number can never be
     * labelled as though nothing about the person stays: the label and the
     * erasure ask the same rule (anonymiseKeepsNumber()). Request erasure used
     * to hold its own map of action to words, which is how "kept, with some
     * details about you removed" came to sit beside an expense claim that
     * keeps the claimant's number on purpose (D-113).
     *
     * FRAMING (#927 check round 1). Request erasure prints these words after
     * "row(s) will be", which makes them about the future. My data printed
     * them bare, under "What we hold", so a record the portal still holds read
     * as "deleted" and an un-erased expense claim as "kept, with some details
     * about you removed" - untrue about the PRESENT, in the reassuring
     * direction. `$ifErased` asks for the words framed as what WOULD happen
     * ("would be deleted if you ask to be erased"). One word list, two frames:
     * a page that lists what is held now must pass true.
     *
     * @param array{action: string, keepsNumber?: bool} $row
     */
    public static function inventoryWords(array $row, bool $ifErased = false): string
    {
        $words = match ((string) $row['action']) {
            'delete'    => 'deleted',
            'anonymise' => ($row['keepsNumber'] ?? true) === true
                ? 'kept, with some details about you removed but still carrying your account number'
                // Unchanged from the page's own map before #927: true of every
                // row that does NOT keep the number, which is the only change.
                : 'kept, with some details about you removed',
            'retain'    => 'kept',
            default     => 'dealt with as set out beside it',
        };
        if ($ifErased === false) {
            return $words;
        }

        // A comma before "if" when the words hold one, so the condition does
        // not read as part of the last clause ("...your account number if you
        // ask...").
        return 'would be ' . $words . (str_contains($words, ',') === true ? ',' : '') . ' if you ask to be erased';
    }

    /**
     * "What we hold about you" — JSON-serialisable inventory built by
     * querying every catalogue table for rows referencing the user.
     * Used by /account/my-data and /account/erasure-request.
     *
     * The person's own erasure requests are added at the end, by hand. They
     * used to appear because the table walk had an instruction for
     * `tblErasureRequest`; #510 took that instruction away (it deleted the
     * request being carried out), and for a few hours on 11 October 2026 a
     * person could no longer see here that they had asked to be erased.
     *
     * What this cannot show: a kept table that no column ties to an account
     * (see catalogue()), and a request already carried out - its account
     * number has been cleared, so nothing links it to anybody.
     *
     * Each row says, in `keepsNumber`, whether the records it counts will
     * still carry the person's ACCOUNT NUMBER after the erasure (#927), so a
     * page can word the row truthfully: inventoryWords() is the ONE place that
     * turns a row into the words beside it.
     *
     * A READ THAT FAILS IS NEVER ANSWERED AS "NONE" (#1012 check round 1).
     * Every read here used to sit in a `catch (\Throwable)` that skipped the
     * row, so ANY database failure - not only a missing table - made the kind
     * of record vanish from the list, which reads exactly like "nothing held".
     * Now only error 1146 (no such table: the app that makes those records is
     * not installed) means none and is skipped. Any other failure gives a row
     * of its own, made by unreadInventoryRow(): `rows` is null, `couldNotRead`
     * is true and `note` says in words that the records could not be read.
     * Both pages that print this list show that row as such.
     *
     * @return array<int, array{table: string, kind: string, rows: int|null, action: string, reason: string, keepsNumber: bool, couldNotRead?: true, note?: string}>
     */
    public static function inventory(int $userId): array
    {
        // 🔀 #1064 (D-199): the account AND every account merged into it are the
        //    same person, and a merge never reassigns history, so what is held
        //    about them is the sum of all of them. Rows that say the same thing
        //    (same table, action, reason and whether the number is kept) are
        //    added together; anything else is listed as it comes.
        $ids = array_merge([$userId], AccountMerge::mergedInto(App::db(), $userId));
        if (count($ids) === 1) {
            return self::inventoryOf($userId);
        }
        $merged = [];
        foreach ($ids as $id) {
            foreach (self::inventoryOf($id) as $row) {
                $key = json_encode([$row['table'] ?? '', $row['action'] ?? '', $row['reason'] ?? '', $row['keepsNumber'] ?? null]);
                if (isset($merged[$key]) === true && isset($row['rows']) === true && is_int($row['rows']) === true
                    && is_int($merged[$key]['rows'] ?? null) === true) {
                    $merged[$key]['rows'] += $row['rows'];
                } elseif (isset($merged[$key]) === false) {
                    $merged[$key] = $row;
                } else {
                    $merged[$key . '#' . count($merged)] = $row;
                }
            }
        }

        return array_values($merged);
    }

    /** What `inventory()` counts for ONE account number. */
    private static function inventoryOf(int $userId): array
    {
        $db = App::db();
        $out = [];
        // 🎁 #703 round 8: a person's own gifts and envelopes are counted by
        //    what the erasure WILL do with them - some keep the name, some
        //    lose it - not by the instruction's single "retain" line, whose
        //    reason describes the state AFTER the giving step has run.
        $outlook = null;
        foreach (self::catalogue() as $entry) {
            $table = (string) $entry['table'];
            $col   = (string) $entry['userCol'];
            $giving = ['tblGivingEntry' => ['donorID', 'gifts', 'envelopes'], 'tblCountEnvelopes' => ['giverID', 'envelopes', 'gifts'],
                'tblGiftAidDeclaration' => ['donorID', 'declarations', null]];
            if (isset($giving[$table]) === true && $giving[$table][0] === $col) {
                try {
                    $outlook ??= self::givingOutlook($userId);
                    [, $mine, $other] = $giving[$table];
                    foreach (self::givingRows($table, $outlook[$mine], $other === null ? 0 : $outlook[$other]['keep']) as $row) {
                        $out[] = $row;
                    }
                } catch (\Throwable $problem) {
                    // A giving table missing (the app not installed): nothing
                    // to show, as for any other table below. Any other
                    // failure is said, never shown as none (#1012).
                    if (self::isNoSuchTable($problem) === false) {
                        $out[] = self::unreadInventoryRow($entry);
                    }
                }
                continue;
            }
            // 🧬 A parent-matched instruction has no column of its own, so it
            //    is counted through its parent (#709). Without this the person
            //    asking what is held about them would be shown everything
            //    EXCEPT the rows only this form can reach - a pastoral visit's
            //    notes among them - which is the opposite of the point.
            //
            //    The clause comes from the same builder the erasure itself
            //    uses, so the count and the change cannot disagree about which
            //    rows are the person's.
            $via   = isset($entry['subjectVia']) === true && is_array($entry['subjectVia']) === true
                ? (array) $entry['subjectVia']
                : null;
            $where = self::whereForEntry($col, $via);
            if ($where === '') {
                // Either a kept table that no column ties to an account, or an
                // instruction whose parent match could not be built. Neither
                // can be counted, and a count of 0 would be a claim, not a
                // measurement.
                continue;
            }
            try {
                $count = 0;
                // 🛡️ #1012: the DBS checks ABOUT this person are counted by
                //    asking dbsChecksAboutYou(), the ONE place they are read,
                //    so when the read works this number IS the number of rows
                //    the full data copy hands over. When it fails, this list
                //    shows a "could not be read" row (below) and the copy
                //    refuses to answer, so neither says "none". (The checks
                //    this person RECORDED, the `recordedByID` instruction, are
                //    counted below as usual.)
                $stmt = false;
                if ($table === 'tblDbsChecks' && $col === 'userID' && $via === null) {
                    $count = count(self::dbsChecksAboutYou($userId));
                } elseif ($table === 'tblCareCase' && $col === 'personUserID' && $via === null) {
                    // 💛 #1015 (D-184): the care cases ABOUT this person, and
                    //    below the visits on them, counted by asking
                    //    careCasesAboutYou(), the ONE place they are read, so
                    //    My data's numbers ARE the numbers the copy hands over.
                    $count = count(self::careCasesAboutYou($userId));
                } elseif ($table === 'tblCareVisit' && $via !== null && (string) ($via['parent'] ?? '') === 'tblCareCase'
                    && (string) ($via['personCol'] ?? '') === 'personUserID'
                ) {
                    $count = array_sum(array_map(static fn (array $case): int => count($case['visits']), self::careCasesAboutYou($userId)));
                } else {
                    // #970: an "acted on it" row that is ALSO the person's own
                    // (a gift they recorded for themselves, a giving statement
                    // a treasurer issued to themselves) is counted on the row
                    // for their own records, so it is left out here, where the
                    // words say "somebody else's". COUNT ONLY: the erasure's
                    // own clause is whereForEntry(), untouched.
                    if ($via === null && (string) $entry['action'] === 'anonymise') {
                        foreach (self::ownedElsewhere($table, $col) as $ownCol) {
                            $where = '(' . $where . ') AND (`' . $ownCol . '` IS NULL OR `' . $ownCol . '` <> ?)';
                        }
                    }
                    $stmt = $db->prepare('SELECT COUNT(*) FROM `' . $table . '` WHERE ' . $where);
                }
                if ($stmt !== false) {
                    $marks = substr_count($where, '?');
                    $stmt->bind_param(str_repeat('i', $marks), ...array_fill(0, $marks, $userId));
                    $stmt->execute();
                    $stmt->bind_result($count);
                    $stmt->fetch();
                    $stmt->close();
                }
                if ($count > 0) {
                    $action = (string) $entry['action'];
                    $out[] = [
                        'table'       => $table,
                        // 🗣️ #1138 item 9: the kind of record in words a member can read
                        //    (DataKinds is the ONE place a table becomes words). `table`
                        //    stays beside it for the machine-readable download.
                        'kind'        => DataKinds::words($table, $col),
                        'rows'        => (int) $count,
                        'action'      => $action,
                        'reason'      => (string) ($entry['reason'] ?? ''),
                        // #927: asked of the rule processEntry() follows, with
                        // the database's own answer about which columns may be
                        // empty - not of the instruction's name or reason.
                        'keepsNumber' => match ($action) {
                            'delete'    => false,
                            'anonymise' => self::anonymiseKeepsNumber($table, $col, $via, self::nullableColumns($db, $table)),
                            default     => true,
                        },
                    ];
                }
            } catch (\Throwable $problem) {
                // Table missing (app not installed): none, so skipped. Any
                // other failure is a row of its own saying the records could
                // not be read (#1012): it used to be skipped too, which read
                // exactly like "nothing held".
                if (self::isNoSuchTable($problem) === false) {
                    $out[] = self::unreadInventoryRow($entry);
                }
            }
        }

        // 🗑️ The person's own erasure requests, with the state each is in.
        //    Listed as 'anonymise', the word used here for "the row is kept
        //    and what identifies you is cleared" - which is what
        //    closeRequest() does to it.
        try {
            $states = [];
            $total  = 0;
            $stmt   = $db->prepare('SELECT status, COUNT(*) FROM tblErasureRequest WHERE userID = ? GROUP BY status ORDER BY status');
            if ($stmt !== false) {
                $stmt->bind_param('i', $userId);
                $stmt->execute();
                $rs = $stmt->get_result();
                while ($r = $rs->fetch_row()) {
                    $states[] = (int) $r[1] . ' ' . str_replace('_', ' ', (string) $r[0]);
                    $total   += (int) $r[1];
                }
                $stmt->close();
            }
            if ($total > 0) {
                $out[] = [
                    'table'       => 'tblErasureRequest',
                    'kind'        => DataKinds::words('tblErasureRequest'),
                    'rows'        => $total,
                    'action'      => 'anonymise',
                    'reason'      => 'Your request to be erased (' . implode(', ', $states) . '). The record that it was asked '
                        . 'for, and when, is kept; your name, email address and notes are cleared from it once the '
                        . 'erasure is done.',
                    // closeRequest() empties the account number on it too.
                    'keepsNumber' => false,
                ];
            }
        } catch (\Throwable $problem) {
            // The table is missing (a database older than the erasure
            // feature). There is then no request to show. Any other failure
            // is said, never shown as none (#1012).
            if (self::isNoSuchTable($problem) === false) {
                // keepsNumber FALSE, as the read path above says: closeRequest()
                // empties the account number on a request (#1012 check round 2).
                $out[] = self::unreadInventoryRow([
                    'table'  => 'tblErasureRequest',
                    'action' => 'anonymise',
                    'reason' => 'Your requests to be erased, if you have made any.',
                ], false);
            }
        }

        return $out;
    }

    /** The words beside an inventory() row whose records could not be read (#1012). */
    public const INVENTORY_COULD_NOT_READ = 'These records could not be read just now, so whether we hold any, and how many, '
        . 'is not known. Please try again later.';

    /**
     * 🚧 An inventory() row for a kind of record that could not be read
     *    (#1012). `rows` is null - not 0, which would be a claim - and
     *    `couldNotRead` and `note` say so. `keepsNumber` is what the caller
     *    knows without the database (the erasure-request row passes false,
     *    as its read path does: closeRequest() empties the number); with
     *    nothing given it is true for a kept or anonymised kind, the cautious
     *    reading, because anonymiseKeepsNumber() needs the database that has
     *    just failed. The pages show the note rather than inventoryWords()
     *    for such a row, so this value is never worded on a page.
     *
     * @param array<string, mixed> $entry       A catalogue() instruction (table, action, reason).
     * @param bool|null            $keepsNumber Known by the caller, or null for the cautious default.
     * @return array{table: string, rows: null, action: string, reason: string, keepsNumber: bool, couldNotRead: true, note: string}
     */
    private static function unreadInventoryRow(array $entry, ?bool $keepsNumber = null): array
    {
        $action = (string) ($entry['action'] ?? '');

        return [
            'table'        => (string) $entry['table'],
            'kind'         => DataKinds::words((string) $entry['table'], (string) ($entry['userCol'] ?? '')),
            'rows'         => null,
            'action'       => $action,
            'reason'       => (string) ($entry['reason'] ?? ''),
            'keepsNumber'  => $keepsNumber ?? ($action !== 'delete'),
            'couldNotRead' => true,
            'note'         => self::INVENTORY_COULD_NOT_READ,
        ];
    }

    /** Is this failure MySQL's "no such table" (1146), the one that means nothing is held? */
    private static function isNoSuchTable(\Throwable $problem): bool
    {
        return $problem instanceof \mysqli_sql_exception && $problem->getCode() === 1146;
    }

    /**
     * 🧾 The records that carry this person's name as the WORKER who made
     *    them, listed WITHOUT anything else from the record (#929, the
     *    owner's decisions D-142 and D-151, 11 and 12 November 2026).
     *
     * WHY THIS EXISTS. Since #703 (D-016, D-110, D-111, D-112, D-113) a
     * pastoral visit, a pastoral care case, a DBS (safeguarding) check and a
     * child's check-in or check-out KEEP the name and account number of the
     * worker who made them, even after that worker is erased. Those records
     * are therefore part of what the portal holds about the worker, and a
     * worker's own data download left them out. But almost every one is ABOUT
     * somebody else - the person being cared for, the person whose DBS check
     * it is, or a child - so handing the worker the record would hand them a
     * third party's details. (Not always somebody else: under D-112 a worker
     * can make a visit on their own case, or record their own DBS check. The
     * rule below is the same for those; the words in `about` say "usually".)
     *
     * D-142's answer, and the whole rule here: list each record by its KIND,
     * its DATE and a fixed sentence saying the person's name is on it.
     *   - Never the other person's name, never notes, never any text somebody
     *     typed. Each query below SELECTS only the date and the organisation,
     *     so nothing else can leak however the rest of this method changes.
     *   - Never the record's NUMBER (decided in #929): a number lets whoever
     *     holds the list - the worker, or anybody it is passed to - open that
     *     exact record on its page, or match it against another copy.
     *   - The DAY only, never the time to the second (#929 check round 1).
     *     D-142 says "its date", and a time to the second next to the
     *     organisation's name nearly identifies the record by itself - the
     *     same reason the number is left out. The day is the first ten
     *     characters of the stored reading, cut as TEXT: it is never turned
     *     into a moment, because nothing records which clock it was read on,
     *     and on the night the clocks go forward at 23:00 (America/Nuuk) a
     *     round trip through strtotime() moves a 23:30 reading to the NEXT
     *     day. Section O of `tools/erasure-pages-selftest.php` plants exactly
     *     that round trip and goes red.
     *   - A case's category, a visit's kind and a DBS check's type and dates
     *     are left out too: each says something about the other person.
     *
     * THE ONE PLACE these records are listed and worded. Both downloads ask it
     * - My data (`account/my-data`, page and JSON) and the full data copy
     * (`account/data-export`) - so the two cannot disagree. The reason a
     * record is KEPT is still the instruction line in catalogue(), shown
     * beside the counts by inventory() and worded by inventoryWords().
     * `tools/audit-checks/check_worker_records_listed.py` fails when a
     * catalogue() "retain" instruction on a worker's column (`...ByID`) is not
     * listed here, or when this lists a column that is not such an
     * instruction.
     *
     * WHICH ORGANISATIONS (D-151). Only records in organisations the person
     * can open here are listed - the same rule as `SiteGate`
     * (`Site::organisationsFor()`: an ACTIVE membership of an ACTIVE
     * organisation; with one organisation only, every record is). A record
     * anywhere else - an organisation the person has left, or one that has
     * been switched off while they are still a member - is COUNTED, never
     * listed: `notListed` holds the count and `notListedWords` says it, in
     * words true of both cases. A DBS check is listed WHATEVER the
     * organisation, because `tblDbsChecks` has no organisation column at all
     * (it is about a person, not an organisation - see
     * `admin/safeguarding/dbs.php`); working one out from the checked person's
     * memberships would read that person's details to decide, which is the
     * thing this method exists not to do.
     *
     * WHEN SOMETHING CANNOT BE READ, nothing is answered as "none":
     *   - The person's organisations cannot be read: records held by an
     *     organisation are neither listed nor counted (listing them would
     *     hand over another organisation's records - the fail-OPEN direction),
     *     and their kinds go into `couldNotRead`. DBS checks, which belong to
     *     no organisation, are still listed.
     *   - One kind cannot be read: that kind goes into `couldNotRead`. The
     *     ONE exception is error 1146, "no such table": the app that makes
     *     those records is not installed, so there are none.
     * The page says so whenever `couldNotRead` is not empty.
     *
     * WHAT IT CANNOT DO: it matches on the account NUMBER only. A record whose
     * number was emptied before #703 kept names carries no number to match.
     *
     * @return array{about: string, records: list<array{kind: string, what: string, day: string|null, organisation: string|null, yourPart: string}>, notListed: int, notListedWords: string|null, couldNotRead: list<string>}
     */
    public static function recordsCarryingYourName(int $userId): array
    {
        $db = App::db();

        // 🗂️ One entry per kind of record. `sql` returns the date as stored
        //    (`onDate`) and the record's organisation (`siteID`, `siteName`),
        //    and NOTHING ELSE - no number, no name, no text. Every identifier
        //    is backticked (the reserved-word rule, #718). `heldBy` says
        //    whether the record belongs to an organisation.
        $kinds = [
            'care-visit' => [
                'what'     => 'Pastoral care visit',
                'yourPart' => 'Your name and account number are on this record as the person who made the visit.',
                'heldBy'   => true,
                'sql'      => 'SELECT v.`visitedAt` AS `onDate`, c.`siteID` AS `siteID`, s.`siteName` AS `siteName` '
                    . 'FROM `tblCareVisit` v JOIN `tblCareCase` c ON c.`caseID` = v.`caseID` '
                    . 'LEFT JOIN `tblSites` s ON s.`siteID` = c.`siteID` WHERE v.`visitedByID` = ?',
            ],
            'care-case-opened' => [
                'what'     => 'Pastoral care case',
                'yourPart' => 'Your name and account number are on this record as the person who opened the case.',
                'heldBy'   => true,
                'sql'      => 'SELECT c.`openedAt` AS `onDate`, c.`siteID` AS `siteID`, s.`siteName` AS `siteName` '
                    . 'FROM `tblCareCase` c LEFT JOIN `tblSites` s ON s.`siteID` = c.`siteID` WHERE c.`openedByID` = ?',
            ],
            'dbs-check-recorded' => [
                'what'     => 'DBS (safeguarding) check',
                'yourPart' => 'Your name and account number are on this record as the person who recorded the check.',
                // `tblDbsChecks` has NO organisation column, so a DBS check is
                // listed whatever the organisation: see "WHICH ORGANISATIONS".
                'heldBy'   => false,
                'sql'      => 'SELECT d.`recordedAt` AS `onDate`, NULL AS `siteID`, NULL AS `siteName` '
                    . 'FROM `tblDbsChecks` d WHERE d.`recordedByID` = ?',
            ],
            'child-checked-in' => [
                'what'     => 'Child\'s check-in',
                'yourPart' => 'Your name and account number are on this record as the helper who checked the child in.',
                'heldBy'   => true,
                // The child's profile is joined for its ORGANISATION only.
                'sql'      => 'SELECT k.`checkedInAt` AS `onDate`, p.`siteID` AS `siteID`, s.`siteName` AS `siteName` '
                    . 'FROM `tblKidCheckins` k JOIN `tblKidProfiles` p ON p.`childID` = k.`childID` '
                    . 'LEFT JOIN `tblSites` s ON s.`siteID` = p.`siteID` WHERE k.`checkedInByID` = ?',
            ],
            'child-checked-out' => [
                'what'     => 'Child\'s check-out',
                'yourPart' => 'Your name and account number are on this record as the helper who checked the child out.',
                'heldBy'   => true,
                'sql'      => 'SELECT k.`checkedOutAt` AS `onDate`, p.`siteID` AS `siteID`, s.`siteName` AS `siteName` '
                    . 'FROM `tblKidCheckins` k JOIN `tblKidProfiles` p ON p.`childID` = k.`childID` '
                    . 'LEFT JOIN `tblSites` s ON s.`siteID` = p.`siteID` WHERE k.`checkedOutByID` = ?',
            ],
        ];

        $out = [
            // "Usually" because of D-112: a worker's own case, or a DBS check
            // they recorded for themselves, is about them. "Not recorded
            // against any one organisation", never "held by no organisation"
            // (#1012 check round 2): `tblDbsChecks` has no organisation column,
            // but admin/safeguarding/dbs.php shows a member's checks to the
            // administrators of EVERY organisation they belong to
            // (memberScopeSql() in AccountGuard), and a global administrator sees
            // them all - so in practice several organisations can see one.
            'about'          => 'These records carry your name because you made them. They are usually about somebody '
                . 'else - a person being cared for, a person whose DBS check was recorded, or a child - so each is '
                . 'listed only by its kind, the day it was made and the organisation that holds it (a DBS check is '
                . 'not recorded against any one organisation, so none is given for it), and nothing else from the '
                . 'record is given (decision D-142). They keep your name and account number even if you are '
                . 'erased (decisions D-016, D-110 and D-111).',
            'records'        => [],
            'notListed'      => 0,
            'notListedWords' => null,
            'couldNotRead'   => [],
        ];

        // 🏢 The organisations the person can open here, asked exactly as
        //    SiteGate asks. null means "every organisation": one only.
        //    `$ownUnknown` is the fail-CLOSED answer when they cannot be read.
        $own        = null;
        $ownUnknown = false;
        if (Site::isMultisiteEnabled() === true) {
            try {
                $own = [];
                foreach (Site::organisationsFor($userId, $db) as $org) {
                    $own[(int) $org['siteID']] = true;
                }
            } catch (\Throwable $problem) {
                $own        = [];
                $ownUnknown = true;
            }
        }

        foreach ($kinds as $kind => $spec) {
            if ($ownUnknown === true && $spec['heldBy'] === true) {
                // Not knowing which organisations are the person's is not
                // "all of them" and not "none of them": say it, list nothing.
                $out['couldNotRead'][] = $kind;
                continue;
            }
            $rows = null;
            try {
                $stmt = $db->prepare($spec['sql']);
                if ($stmt !== false) {
                    $stmt->bind_param('i', $userId);
                    $result = $stmt->execute() === true ? $stmt->get_result() : false;
                    $rows   = $result === false ? null : $result->fetch_all(MYSQLI_ASSOC);
                    $stmt->close();
                }
            } catch (\Throwable $problem) {
                // 1146: the table does not exist, because the app that makes
                // these records is not installed. Then there are none. Any
                // other failure is reported below, never answered as "none".
                if ($problem instanceof \mysqli_sql_exception && $problem->getCode() === 1146) {
                    continue;
                }
                $rows = null;
            }
            if ($rows === null) {
                $out['couldNotRead'][] = $kind;
                continue;
            }
            foreach ($rows as $row) {
                $siteId = $row['siteID'] === null ? null : (int) $row['siteID'];
                if ($own !== null && $siteId !== null && isset($own[$siteId]) === false) {
                    $out['notListed']++;
                    continue;
                }
                $out['records'][] = [
                    'kind'         => $kind,
                    'what'         => $spec['what'],
                    // The DAY, cut from the stored text: see "The DAY only".
                    'day'          => $row['onDate'] === null ? null : substr((string) $row['onDate'], 0, 10),
                    'organisation' => $siteId === null ? null : (string) ($row['siteName'] ?? ''),
                    'yourPart'     => $spec['yourPart'],
                ];
            }
        }

        // Oldest first; a record with no date goes last. Then the kind, then
        // the organisation's name (none, for a DBS check, sorts first). Two
        // entries still tied are identical in every field shown, so which
        // comes first cannot be seen; before the organisation was a key, the
        // same kind on the same day in two organisations came out in the
        // database's own order (#929 check round 2).
        usort($out['records'], static function (array $a, array $b): int {
            $byDay = strcmp((string) ($a['day'] ?? '9999'), (string) ($b['day'] ?? '9999'));
            if ($byDay !== 0) {
                return $byDay;
            }
            $byKind = strcmp($a['kind'], $b['kind']);

            return $byKind !== 0 ? $byKind : strcmp((string) ($a['organisation'] ?? ''), (string) ($b['organisation'] ?? ''));
        });

        // D-151: counted, with a sentence saying who can tell them. Worded to
        // be true both for an organisation the person has LEFT and for one
        // that has been SWITCHED OFF while they are still a member (#929
        // check round 1: "organisations you no longer belong to" was untrue
        // of the second).
        if ($out['notListed'] > 0) {
            $out['notListedWords'] = $out['notListed'] === 1
                ? '1 more record of these kinds carries your name in an organisation you cannot open here. It is not '
                    . 'listed; the organisation that holds it can tell you about it.'
                : $out['notListed'] . ' more records of these kinds carry your name in organisations you cannot open '
                    . 'here. They are not listed; the organisation that holds each one can tell you about it.';
        }

        return $out;
    }

    /**
     * 🛡️ The DBS (safeguarding) checks ABOUT this person - the ones recorded
     *    FOR them, `tblDbsChecks.userID` - as their own data copy hands them
     *    over (#1012).
     *
     * WHY THIS EXISTS. Those checks are kept when the person is erased (the
     * catalogue's `retain` instruction on `userID`), and My data COUNTED them,
     * but until #1012 the full data copy (`account/data-export`) never read
     * the rows. Measured on commit 1cbbe72a: the copy's only mention of
     * `tblDbsChecks` was its header's #929 list, and no query in it read the
     * table. So a member asking for a copy of their data was not given their
     * own safeguarding checks.
     *
     * THE ONE PLACE these rows are read, for BOTH answers: the full data copy
     * hands over what this returns, and `inventory()` counts the same rows by
     * asking this method rather than writing its own `COUNT(*)`. So when the
     * read works, My data's number IS the number of rows in the copy. When it
     * fails, neither says "none": the copy refuses to answer (this throws),
     * and My data shows the row as "could not be read".
     *
     * WHICH COLUMNS, and why. Everything about the check itself, as stored:
     *   - `dbsCheckID`: the record's own number, so the member can name it
     *     when asking the organisation about it. (#929 left the number out of
     *     a WORKER's list because those records are about somebody else; this
     *     record is about the member.)
     *   - `dbsType` (basic, standard, enhanced, or enhanced with the barred
     *     list - the level of the check), `referenceNumber` (the certificate's
     *     own reference, printed on the certificate the member holds, and
     *     already shown to them on `account/safeguarding`), `issuedDate`,
     *     `expiresAt`, `status`, `recordedAt` (when it was written into the
     *     portal, handed over as `recordedAtServerTime` - see TIMES) and
     *     `notes`.
     *   - `notes` is included because it is written about this check, so it
     *     is the member's data. No page writes it today: the one INSERT,
     *     `_apps/admin/safeguarding/dbs-save.php`, names no `notes` column, so
     *     whatever is there was put in by hand.
     * LEFT OUT, on purpose:
     *   - `recordedByID` and `recordedByName`: WHO recorded the check is
     *     another person (a worker), and this copy leaves out every "who did
     *     this to you" column - `grantedByID` on roles, `addedByID` on groups,
     *     `moderatorID` on prayer requests and the rest - for that reason.
     *     The member's own safeguarding page does not show the recorder
     *     either. The worker's name stays ON the record (D-016, D-110 to
     *     D-113); it is just not handed to the person the check is about.
     *     The owner's decision D-154 (12 November 2026) rules out giving the
     *     recorder's name or number in the member's copy.
     *   - `userID`: it is the member themselves, already the copy's subject.
     *   - An organisation: `tblDbsChecks` has NO organisation column (a DBS
     *     check is about a person, not an organisation - see
     *     `admin/safeguarding/dbs.php`), so there is none to give.
     *
     * TIMES are handed over exactly as stored - a DATE as `YYYY-MM-DD`, the
     * DATETIME `recordedAt` as `YYYY-MM-DD HH:MM:SS` - and never turned into a
     * moment, because a round trip through strtotime() moves a reading inside
     * the hour a clock change skips (#777). WHICH CLOCK: the one writer,
     * `_apps/admin/safeguarding/dbs-save.php`, does not name `recordedAt`, so
     * the column's `DEFAULT CURRENT_TIMESTAMP` fills it - the DATABASE
     * SERVER's own clock, in its session's time zone, which the portal does
     * not set. Not UTC, and not the organisation's clock. So the key is
     * `recordedAtServerTime`, as the e-mail send log's `recordedAtServerTime`
     * in the same copy says the same thing about its own column.
     *
     * FAILURES: error 1146 (no such table - a database from before the
     * safeguarding feature) means none are held, so the answer is an empty
     * list. Any other database error is NOT answered as "none": it is thrown,
     * as every other part of the data copy does, because a copy that quietly
     * left the checks out is the fault #1012 fixes.
     *
     * @return list<array{dbsCheckID: int, dbsType: string, referenceNumber: string|null, issuedDate: string, expiresAt: string, status: string, recordedAtServerTime: string, notes: string|null}>
     */
    public static function dbsChecksAboutYou(int $userId): array
    {
        $db = App::db();
        try {
            // Every identifier backticked (the reserved-word rule, #718). The
            // column list IS the decision above: nothing not named here can
            // reach the copy, however the rest of this file changes.
            $stmt = $db->prepare(
                'SELECT `dbsCheckID`, `dbsType`, `referenceNumber`, `issuedDate`, `expiresAt`, `status`, `recordedAt`, `notes` '
                . 'FROM `tblDbsChecks` WHERE `userID` = ? ORDER BY `dbsCheckID`'
            );
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
        } catch (\mysqli_sql_exception $failure) {
            // (Named `$failure`, not `$problem`: section O of
            //  tools/erasure-pages-selftest.php plants a fault by finding the
            //  1146 test as written in recordsCarryingYourName() exactly once
            //  in this file, so a second copy of that text would stop it.)
            if ($failure->getCode() === 1146) {
                return [];
            }
            throw $failure;
        }

        $out = [];
        foreach ($rows as $row) {
            $out[] = [
                'dbsCheckID'      => (int) $row['dbsCheckID'],
                'dbsType'         => (string) $row['dbsType'],
                'referenceNumber' => $row['referenceNumber'] === null ? null : (string) $row['referenceNumber'],
                'issuedDate'      => (string) $row['issuedDate'],
                'expiresAt'       => (string) $row['expiresAt'],
                'status'          => (string) $row['status'],
                'recordedAtServerTime' => (string) $row['recordedAt'],
                'notes'           => $row['notes'] === null ? null : (string) $row['notes'],
            ];
        }

        return $out;
    }

    /**
     * 💛 The pastoral care cases ABOUT this person - `tblCareCase.personUserID`
     *    - and the visits on them, as their own data copy hands them over
     *    (#1015, the owner's decision D-184, 13 November 2026).
     *
     * WHY THIS EXISTS. My data counted these cases (through the catalogue's
     * `personUserID` instruction) and the visits on them (through the
     * parent-matched `tblCareVisit` instruction, #709), but the full data copy
     * (`account/data-export`) never read either - the shape #1012 fixed for
     * DBS checks.
     *
     * THE ONE PLACE these rows are read, for BOTH answers: the copy hands over
     * what this returns, and `inventory()` counts the cases and the visits by
     * asking this method, so when the read works My data's numbers ARE the
     * numbers in the copy. When it fails, neither says "none": this throws,
     * and My data shows the row as "could not be read".
     *
     * WHICH COLUMNS (D-184). For each case: the organisation it is kept by
     * (its name, read from `tblSites`), the member's name as typed on the case
     * (`personName`), the category, the summary a worker wrote about their
     * circumstances (the owner chose to include it, knowing it may mention
     * family by name), the status, and the opened and closed readings. For
     * each visit on the case: only its date and kind.
     * LEFT OUT, on purpose (D-184's "rules out"):
     *   - who opened the case (`openedByID`, `openedByName`), as D-154 leaves
     *     out who recorded a DBS check;
     *   - the case's own number (`caseID`);
     *   - the visiting worker (`visitedByID`, `visitedByName`), the visit's
     *     notes (they can name other people), and the follow-up date and who
     *     it was given to.
     *
     * TIMES are handed over as stored, never turned into a moment (#777):
     * `openedAt` and `visitedAt` are filled by the column's `DEFAULT
     * CURRENT_TIMESTAMP` - the DATABASE SERVER's own clock - so their keys
     * say `ServerTime`; the visit is handed over as its DAY only (D-184 says
     * "its date"), cut as text. `closedAt` is written by no page today, so
     * which clock it is on is not known and its key says `AsStored`.
     *
     * FAILURES: error 1146 (no such table - the care feature not installed)
     * means none; any other database error is thrown, never answered "none".
     *
     * @return list<array{organisation: string, yourNameOnTheCase: string|null, category: string, summary: string|null, status: string, openedAtServerTime: string, closedAtAsStored: string|null, visits: list<array{day: string, kind: string}>}>
     */
    public static function careCasesAboutYou(int $userId): array
    {
        $db = App::db();
        try {
            // Every identifier backticked (#718). The column lists ARE the
            // decision above: nothing not named here can reach the copy.
            $stmt = $db->prepare(
                'SELECT c.`caseID`, COALESCE(s.`siteName`, \'\') AS `siteName`, c.`siteID`, c.`personName`, c.`category`, c.`summary`, '
                . 'c.`status`, c.`openedAt`, c.`closedAt` FROM `tblCareCase` c LEFT JOIN `tblSites` s ON s.`siteID` = c.`siteID` '
                . 'WHERE c.`personUserID` = ? ORDER BY c.`caseID`'
            );
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $cases = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            // The visits are read only when there is a case to put them
            // with: a person with no case has no visit about them, and a read
            // that cannot change the answer is a read that can only fail it.
            $visits = [];
            $stmt   = $cases === [] ? false : $db->prepare(
                'SELECT v.`caseID`, v.`visitedAt`, v.`kind` FROM `tblCareVisit` v INNER JOIN `tblCareCase` c ON c.`caseID` = v.`caseID` '
                . 'WHERE c.`personUserID` = ? ORDER BY v.`visitedAt`, v.`visitID`'
            );
            if ($stmt !== false) {
                $stmt->bind_param('i', $userId);
                $stmt->execute();
                foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $visit) {
                    $visits[(int) $visit['caseID']][] = ['day' => substr((string) $visit['visitedAt'], 0, 10), 'kind' => (string) $visit['kind']];
                }
                $stmt->close();
            }
        } catch (\mysqli_sql_exception $failure) {
            // Asked through isNoSuchTable(), not written out: section P of
            // tools/erasure-pages-selftest.php plants a fault into
            // dbsChecksAboutYou()'s own 1146 test by finding it exactly once.
            if (self::isNoSuchTable($failure) === true) {
                return [];
            }
            throw $failure;
        }

        $out = [];
        foreach ($cases as $case) {
            // The case number is used only to put each visit with its case;
            // it is not handed over (D-184).
            $out[] = [
                'organisation'       => (string) $case['siteName'] !== '' ? (string) $case['siteName'] : 'organisation #' . (int) $case['siteID'],
                'yourNameOnTheCase'  => $case['personName'] === null ? null : (string) $case['personName'],
                'category'           => (string) $case['category'],
                'summary'            => $case['summary'] === null ? null : (string) $case['summary'],
                'status'             => (string) $case['status'],
                'openedAtServerTime' => (string) $case['openedAt'],
                'closedAtAsStored'   => $case['closedAt'] === null ? null : (string) $case['closedAt'],
                'visits'             => $visits[(int) $case['caseID']] ?? [],
            ];
        }

        return $out;
    }

    /**
     * Verify the audit chain for one request. Returns true when intact,
     * false on any broken link. Lets compliance prove no row was edited.
     */
    public static function verifyAuditChain(int $requestId): bool
    {
        $db = App::db();
        $stmt = $db->prepare('SELECT auditID, action, tableName, recordKey, details, chainHash FROM tblErasureAudit WHERE requestID = ? ORDER BY auditID');
        if ($stmt === false) {
            return false;
        }
        $stmt->bind_param('i', $requestId);
        $stmt->execute();
        $rs = $stmt->get_result();
        $prev = '';
        while ($r = $rs->fetch_assoc()) {
            $expected = self::hashRow($prev, (string) $r['action'], (string) $r['tableName'], (string) ($r['recordKey'] ?? ''), (string) ($r['details'] ?? ''));
            if (hash_equals($expected, (string) $r['chainHash']) === false) {
                $stmt->close();
                return false;
            }
            $prev = (string) $r['chainHash'];
        }
        $stmt->close();
        return true;
    }

    // -------------------------------------------------------------------------
    // internals
    // -------------------------------------------------------------------------

    /**
     * 🧱 Carry out ONE instruction, and write exactly ONE line about it to the
     *    audit trail.
     *
     * Every path through this method ends in one logAudit() call, and none of
     * those calls sits inside a try. That is deliberate: a data statement that
     * fails is caught here and recorded as a failed step, while a failure to
     * WRITE THE RECORD is left to travel up to execute(), which stops the run.
     * The two used to share one try, so a failed audit write was "recorded" by
     * a second audit write, which failed the same way and crashed the page.
     *
     * The lines it can write:
     *   none       nothing is held for this person in this table
     *   delete     rows deleted
     *   anonymise  the person's number, and any listed details, emptied
     *   partial    some emptied; some left because the database forbids it
     *   retain     kept on purpose, with the reason
     *   skip       nothing could be done and nothing needed to be (the table
     *              is not in this database; or no column may be emptied)
     *   failed     it should have been done and was not
     *
     * @param array<string, mixed> $entry One instruction from catalogue().
     *
     * @return string One of the STEP_ constants.
     */
    /**
     * 🧬 THE ONE TEST of whether an instruction may find its rows through a
     *    PARENT table, and the ONE place a refusal is worded (#709).
     *
     * Every other instruction in catalogue() says "this table, this column,
     * this person's number". Some rows do not work that way. A pastoral visit
     * (`tblCareVisit`) carries notes ABOUT the person being cared for, but the
     * only account numbers on the row are the WORKER who made the visit and
     * the worker its follow-up was given to. The person the notes are about is
     * named one table up, on `tblCareCase.personUserID`.
     *
     * So this form exists: match the child's rows by looking the subject up on
     * the parent.
     *
     *     'subjectVia' => [
     *         'childCol'  => 'caseID',        // the link on the row being changed
     *         'parent'    => 'tblCareCase',   // the table one step up
     *         'parentKey' => 'caseID',        // the parent's own key
     *         'personCol' => 'personUserID',  // who the parent's row is ABOUT
     *     ],
     *
     * ⚠️ WHY THIS IS GUARDED AS TIGHTLY AS IT IS. The obvious shortcut - hang
     *    the notes off `visitedByID` instead - is the most destructive thing
     *    that could be done here. It would empty the safeguarding notes of
     *    every visit the erased WORKER ever made, which are a THIRD PARTY's
     *    records about people who never asked for anything, and it would still
     *    not reach a single note about the person who did ask. The same
     *    mistake is available one table up: point `personCol` at
     *    `tblCareCase.openedByID` and it empties the notes of every case that
     *    worker opened. That is the one condition below that stops real harm;
     *    the rest stop nonsense.
     *
     * The rules, and why each is a refusal rather than a best effort:
     *
     *   1. `personCol` must say who the parent's row is ABOUT, never who acted
     *      on it. This is the harm above. LINK_COLUMNS minus ACTOR_COLUMNS is
     *      exactly "about the person", and it is asked of those two lists so
     *      that a column reclassified later is judged by the new answer.
     *   2. `userCol` must be empty. An instruction that named a column on the
     *      child as well would have two possible WHERE clauses and no way to
     *      choose between them. Refusing ambiguity is cheaper than picking.
     *   3. The action must be `anonymise`. Deleting a child row because of who
     *      the parent is about is a far bigger hammer than anything needs
     *      today, and a parent link is one indirection further from the
     *      evidence that the row really is the person's. If a delete is ever
     *      genuinely wanted, that is a decision to take deliberately.
     *   4. `nullCols` must name something. Without the account link the other
     *      instructions drop, an empty `nullCols` leaves nothing to change at
     *      all, so the instruction is a no-op that reads like coverage.
     *   5. All four names must be plain identifiers. They are written in code
     *      and never come from a request, so this cannot be reached by input -
     *      it is here to make that plain, and to catch a typo before it
     *      becomes a prepared statement.
     *
     * Public so that `tools/gdpr-coverage-selftest.php` asks THIS method
     * rather than keeping its own copy of the rule.
     *
     * @param array<string, mixed> $entry One instruction from catalogue().
     *
     * @return string '' when there is nothing wrong - INCLUDING when the
     *   instruction does not use this form at all. Otherwise one plain
     *   sentence saying what is wrong, fit for the audit trail.
     */
    public static function whyParentMatchUnusable(array $entry): string
    {
        if (isset($entry['subjectVia']) === false) {
            return '';
        }
        $via = $entry['subjectVia'];
        if (is_array($via) === false) {
            return 'the instruction\'s `subjectVia` is not a list of the four names it needs';
        }

        foreach (['childCol', 'parent', 'parentKey', 'personCol'] as $needed) {
            $value = (string) ($via[$needed] ?? '');
            if ($value === '') {
                return 'the instruction matches through a parent table but does not say its `' . $needed . '`';
            }
            if (preg_match('/\A[A-Za-z0-9_]+\z/', $value) !== 1) {
                return 'the instruction\'s `' . $needed . '` is not a plain table or column name';
            }
        }

        if ((string) ($entry['userCol'] ?? '') !== '') {
            return 'the instruction matches through a parent table AND names `'
                . (string) $entry['userCol'] . '` on the row itself, so there are two ways to find '
                . 'the rows and no way to choose between them';
        }

        if ((string) ($entry['action'] ?? '') !== 'anonymise') {
            return 'only an "anonymise" instruction may match through a parent table; this one is "'
                . (string) ($entry['action'] ?? '') . '"';
        }

        if ((array) ($entry['nullCols'] ?? []) === []) {
            return 'the instruction matches through a parent table but names no column to empty, so it '
                . 'would change nothing while reading as coverage';
        }

        $personCol = (string) $via['personCol'];
        if (in_array($personCol, self::LINK_COLUMNS, true) === false) {
            return 'the parent column `' . $personCol . '` is not a known account column, so it cannot be '
                . 'relied on to say who the parent\'s row is about';
        }
        if (in_array($personCol, self::ACTOR_COLUMNS, true) === true) {
            return 'the parent column `' . $personCol . '` says who ACTED on the parent\'s row, not who it '
                . 'is about, so matching through it would empty a third party\'s records and reach none of '
                . 'this person\'s own';
        }

        return '';
    }

    /**
     * 🔎 THE ONE PLACE the "which rows belong to this person" clause is
     *    written, for both shapes of instruction (#709).
     *
     * Three readers ask it - the probe that decides whether the table holds
     * anything, the statement that makes the change, and `inventory()`, which
     * shows the person what is held about them - so they cannot drift apart.
     * Whichever shape it returns, it binds exactly ONE value, the account
     * number, which is what lets the binding code stay as it was.
     *
     * FIXED TEXT: every name in it is written in code, in catalogue() or in
     * the hand-written list, and `whyParentMatchUnusable()` has already
     * refused anything that is not a plain identifier.
     *
     * @param string                    $userCol A column on the row itself, or
     *   '' when the subject is found through a parent.
     * @param array<string, mixed>|null $via     The instruction's `subjectVia`,
     *   or null when it has none.
     *
     * @return string The clause, or '' when neither shape can be built - which
     *   a caller must treat as "cannot look", never as "nothing held".
     */
    public static function whereForEntry(string $userCol, ?array $via): string
    {
        if ($via !== null) {
            foreach (['childCol', 'parent', 'parentKey', 'personCol'] as $needed) {
                $value = (string) ($via[$needed] ?? '');
                if ($value === '' || preg_match('/\A[A-Za-z0-9_]+\z/', $value) !== 1) {
                    return '';
                }
            }

            return '`' . (string) $via['childCol'] . '` IN (SELECT `' . (string) $via['parentKey']
                . '` FROM `' . (string) $via['parent'] . '` WHERE `' . (string) $via['personCol'] . '` = ?)';
        }

        if ($userCol === '') {
            return '';
        }

        return '`' . $userCol . '` = ?';
    }

    /**
     * 📝 How a parent-matched step describes its own reach in the audit trail.
     *
     * Written into every line that step produces, including the "nothing held"
     * one. Without it a trail reading "nothing held for this person" gives no
     * clue that the look-up went through another table at all, which is the
     * one thing a reader needs to know to judge whether it looked in the right
     * place.
     *
     * @param array<string, mixed>|null $via The instruction's `subjectVia`.
     */
    private static function matchedThrough(?array $via): string
    {
        if ($via === null) {
            return '';
        }

        return 'matched through `' . (string) ($via['parent'] ?? '?') . '`.`'
            . (string) ($via['personCol'] ?? '?') . '`';
    }

    /**
     * ⛔ Can this step still TRUST a look-up through its parent table? (#709)
     *
     * THIS IS THE TRAP THE WHOLE FEATURE TURNS ON, and it was live before the
     * feature existed. The parent's own instruction empties the very column
     * this one matches through: `tblCareCase.personUserID` is set to NULL by
     * the `tblCareCase` step. Run the child's step after it and the look-up
     * finds nothing, every note stays exactly where it was, and the audit
     * trail says "nothing held for this person" - a silent, complete failure
     * that reads like success. In the hand-written list as it stood, the
     * parent's instruction came FIRST, so a parent-matched instruction added
     * in the obvious place would have done nothing at all.
     *
     * The order is also pinned by `tools/gdpr-coverage-selftest.php`, which
     * fails if a parent-matched instruction appears after any instruction for
     * its parent table. BOTH are needed: the test judges the list, this judges
     * the run, and only this one survives somebody calling the steps in a
     * different order.
     *
     * 🕰️ THERE ARE TWO WAYS THE LINK CAN BE GONE, AND THE FIRST VERSION OF
     *    THIS GUARD ONLY SAW ONE OF THEM. It asked "was the parent changed in
     *    THIS run", and a request whose step failed is put back to
     *    `pending_review` and RUN AGAIN - so on that second run the parent's
     *    change was not "from this run", the step was allowed, the link was
     *    already gone, and the step wrote "nothing held for this person" and
     *    the request closed as COMPLETED with the notes still in it. One
     *    transient error on one step was enough: the walk carries on, so the
     *    parent's step still cut the link. That is the silent, permanent
     *    failure this guard exists to prevent, reached THROUGH the guard.
     *
     *    An earlier version asked about the request's WHOLE history instead,
     *    which refused on every second run and meant such a request could
     *    never be completed at all (section 6 of the eraser test found that).
     *    Neither alone is right, so this asks all three questions:
     *
     *      - the parent has not been changed at all  -> the link is intact
     *      - it was changed EARLIER IN THIS RUN      -> an ordering mistake,
     *        recoverable by putting the instruction back in its place
     *      - it was changed BY AN EARLIER RUN        -> the link is gone for
     *        good, and the answer depends on whether this step had already
     *        given a trustworthy answer BEFORE that happened
     *
     *    "A trustworthy answer" is any line from this step - `anonymise`,
     *    `partial` or `none` - written BEFORE the parent's first change. A
     *    `none` from before the change really does mean the person held
     *    nothing here; a `none` from after it means only that the look-up
     *    could no longer see. That distinction is why the comparison is on
     *    `auditID` and not on the mere existence of a line.
     *
     *    Where no trustworthy answer exists, the rows CANNOT be reached by
     *    re-running, so the step fails and SAYS they need checking by hand.
     *    A request that needs a human look is worse than one that just works
     *    and far better than one that reports success it has not earned.
     *
     * 📏 DELIBERATELY COARSE about WHICH column was emptied. It asks whether
     *    the parent table was changed, not whether the one column was, because
     *    the audit trail records the table and not the column - `tblCareCase`
     *    carries two instructions and a line from either looks the same. So it
     *    can refuse when the link it needs is in fact untouched. Refusing is
     *    the recoverable direction; missing is not.
     *
     * A trail that cannot be read refuses, for the same reason.
     *
     * @param string $child  The table this instruction empties.
     * @param string $parent The table it finds the person through.
     *
     * @return string Empty when the look-up can be trusted. Otherwise the
     *   reason, in words, ready to be written into the audit trail. It is
     *   written in this file and is therefore never truncated - see the note
     *   on the 250-character cuts further down.
     */
    /**
     * 🔍 Is this table in the database we are connected to?
     *
     * `SHOW TABLES LIKE`, not a blanket try/catch around a query: the question
     * is "is it there", and a try/catch would answer "yes" for a table that is
     * there and unreadable for some other reason (#694's rule).
     *
     * The name is a plain identifier - every caller either types it in this
     * file or has had it through the parent-match rule - but it is bound as a
     * parameter all the same, because `SHOW TABLES LIKE` takes one.
     *
     * Answers FALSE when it cannot tell, which makes the one caller treat the
     * table as absent and SKIP. That is the quieter direction, so the caller
     * reaches here only when it already knows something is missing.
     */
    private static function tableIsPresent(\mysqli $db, string $table): bool
    {
        try {
            $stmt = $db->prepare('SHOW TABLES LIKE ?');
            if ($stmt === false) {
                return false;
            }
            $stmt->bind_param('s', $table);
            $stmt->execute();
            $there = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();

            return $there;
        } catch (\Throwable $ignored) {
            return false;
        }
    }

    private static function whyParentLookUpUnsafe(
        \mysqli $db,
        int $requestId,
        string $child,
        array $via
    ): string {
        $parent     = (string) ($via['parent'] ?? '');
        $unreadable = 'the audit trail of this request could not be read, so whether the link this step '
            . 'matches through is still intact is unknown. Refusing is the recoverable answer';

        // 🔎 How THIS instruction's own audit lines are told apart from any
        //    other instruction for the same table. `tblCareVisit` carries
        //    THREE instructions - the note, and the two that detach the
        //    workers - and all three write `tableName = 'tblCareVisit'`, so
        //    asking "has this table a line" would accept a line written by a
        //    different instruction entirely. Only a parent-matched step says
        //    HOW it reached its rows, so that sentence is the discriminator.
        //    Today the pinned order happens to make the two readings agree;
        //    nothing pins where the OTHER two instructions sit relative to the
        //    parent, so moving one of them above it - harmless in itself,
        //    because neither matches through the parent - would otherwise have
        //    made this guard allow a step it must refuse.
        $ownLine = self::matchedThrough($via);

        // 🧹 Closed on EVERY path, the throw included. An earlier version left
        //    these open when the trail could not be read.
        $first = null;
        $done  = null;
        try {
            // 1️⃣ When was the parent FIRST changed in this request? `MIN`, not
            //    "does a line exist", because everything below compares this
            //    step's own lines against the moment the link went.
            $first = $db->prepare(
                'SELECT COALESCE(MIN(auditID), 0) AS firstChange FROM tblErasureAudit '
                . "WHERE requestID = ? AND tableName = ? AND action IN ('anonymise', 'partial')"
            );
            if ($first === false) {
                return $unreadable;
            }
            $first->bind_param('is', $requestId, $parent);
            $first->execute();
            $firstChange = (int) ($first->get_result()->fetch_assoc()['firstChange'] ?? 0);

            // ✅ Nothing has touched the parent, so the link is still there.
            if ($firstChange === 0) {
                return '';
            }

            // ⛔ Changed earlier in THIS run: the instructions are in the wrong
            //    order. Recoverable, and the message says how.
            if ($firstChange > self::$runStartedAfterAuditId) {
                return '`' . $parent . '` was changed earlier in this same run, so the link this step matches '
                    . 'through may already be gone and a look-up now could wrongly report that nothing is '
                    . 'held. This step must come BEFORE every instruction for that table';
            }

            // 2️⃣ Changed by an EARLIER run. Had this step already answered
            //    while the link was still intact?
            //
            // ⚠️ `'failed'` IS DELIBERATELY NOT IN THIS LIST, and adding it
            //    puts the whole fault back. A probe that could not run logs
            //    `failed` with details that BEGIN "could not look for this
            //    person (matched through ...)" - so it carries the very
            //    sentence the clause below matches on, and its `auditID` is
            //    below the parent's change. Count it and run 2 would allow the
            //    step, find nothing, write "nothing held for this person", and
            //    close the request as completed with the note still in it.
            //    `'skip'` is out for a different reason: it means the rows WERE
            //    found and deliberately left, so "check them by hand" is still
            //    the right answer later. Only an action that means "this step
            //    reached its rows and dealt with them" belongs here. Section 19
            //    has a case for the `failed` line specifically.
            //    `details LIKE` is the only way to ask this, because the trail
            //    records the table and not the instruction. The pattern cannot
            //    be one that never matches: `matchedThrough()` builds both this
            //    and the sentence written into every line of such a step, so
            //    case 3 of section 19 reads a REAL via line back through this
            //    clause and a pattern that stopped matching turns that check
            //    red rather than quietly refusing everything.
            //
            //    ON WILDCARDS, precisely, because a draft of this comment said
            //    something false. The rule is `/\A[A-Za-z0-9_]+\z/`, which
            //    ALLOWS an underscore - and `_` matches any single character in
            //    `LIKE`. `%` cannot appear. So a name with an underscore makes
            //    this pattern match slightly MORE than it should: it could
            //    accept a line from another instruction whose names differ from
            //    these only where the underscores are. That direction allows a
            //    step rather than refusing one, so it is escaped below rather
            //    than argued away. Neither `tblCareCase` nor `personUserID`
            //    has an underscore today, which is exactly why the looseness
            //    would not have been noticed.
            $done = $db->prepare(
                'SELECT 1 FROM tblErasureAudit WHERE requestID = ? AND tableName = ? '
                . "AND action IN ('anonymise', 'partial', 'none') AND auditID < ? "
                . 'AND details LIKE ? LIMIT 1'
            );
            if ($done === false) {
                return $unreadable;
            }
            // 🛡️ `_` is a single-character wildcard, and the identifier rule
            //    allows it. Escaped with a backslash, which is MySQL's and
            //    MariaDB's default escape character for `LIKE`.
            $ownLineLike = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $ownLine) . '%';
            $done->bind_param('isis', $requestId, $child, $firstChange, $ownLineLike);
            $done->execute();
            if ($done->get_result()->fetch_row() !== null) {
                // ✅ It ran while the link was intact, so its answer stands and
                //    there is nothing left for it to do.
                return '';
            }

            // 🏷️ THE ONE PLACE THIS REFUSAL IS RECOGNISED (#710). The step is
            //    recorded in `self::$onlyHandWorkLeft` as well as described,
            //    because this is the ONLY refusal in the whole routine that no
            //    number of further runs can clear — and `finishByHand()` has
            //    to be able to tell it from every other kind of failure
            //    WITHOUT matching on the words. The two other answers this
            //    method gives are both recoverable: an ordering mistake (fix
            //    the list and run again) and "the trail could not be read"
            //    (try again).
            self::$onlyHandWorkLeft[$child] = self::HAND_WORK_SENTENCE;

            return '`' . $parent . '` was changed by an EARLIER run of this request, so the link this step '
                . 'matches through is gone and nothing can be found through it now. This step never '
                . 'completed while that link was intact, so running the request again will NOT reach these '
                . 'rows: ' . self::HAND_WORK_SENTENCE;
        } catch (\Throwable $e) {
            error_log('[WebMS-Intra] GdprEraser: could not read the audit trail of erasure #'
                . $requestId . ' to check the order of a parent-matched step: ' . $e->getMessage());

            return $unreadable;
        } finally {
            // 🚫 No `return` in here: returning from `finally` is deprecated in
            //    PHP 8.6 and would swallow the answer above (#705).
            //
            // 🧯 And nothing in here may THROW. Under
            //    `MYSQLI_REPORT_STRICT | MYSQLI_REPORT_ERROR` - which is what
            //    `DbServer::connect()` sets, and it takes BOTH - `close()` can
            //    throw, and a throw from `finally` replaces the answer this
            //    method had already worked out. That would turn one step's
            //    refusal into a whole run stopping, which is the shape #694
            //    was bitten by: a fault escaping with the transaction open.
            foreach ([$first, $done] as $statement) {
                if ($statement instanceof \mysqli_stmt === false) {
                    continue;
                }
                try {
                    $statement->close();
                } catch (\Throwable $ignored) {
                    // Nothing to do and nothing to say: the answer above
                    // stands, and the connection is closed with the request.
                }
            }
        }
    }

    private static function processEntry(\mysqli $db, int $requestId, int $userId, array $entry): string
    {
        $table  = (string) $entry['table'];
        $col    = (string) $entry['userCol'];
        $action = (string) $entry['action'];
        $reason = (string) ($entry['reason'] ?? '');

        // 🧬 Does this instruction find its rows through a PARENT table (#709)?
        //    Read first, because it changes what every step below asks the
        //    database, and refused first, because a malformed one must never
        //    reach a statement.
        $via = isset($entry['subjectVia']) === true && is_array($entry['subjectVia']) === true
            ? (array) $entry['subjectVia']
            : null;
        if (isset($entry['subjectVia']) === true) {
            $whyNotViaParent = self::whyParentMatchUnusable($entry);
            if ($whyNotViaParent !== '') {
                // 📏 NOT truncated: this reason is written in this file, so its
                //    length is ours and the 250-character cut is for fault text
                //    whose length nobody controls. Cutting it sliced the words
                //    `personUserID` in half once already (#709).
                self::logAudit(
                    $db,
                    $requestId,
                    'failed',
                    $table,
                    null,
                    'refused, nothing was changed: ' . $whyNotViaParent
                );

                return self::STEP_FAILED;
            }

            // ⛔ The order, and whether an earlier run has already taken the
            //    link away. See whyParentLookUpUnsafe() - this is the fault
            //    that would otherwise be silent and permanent, and the second
            //    of its two shapes was reached THROUGH the first version of
            //    this guard.
            //
            //    NOT truncated, for the reason given at the call above.
            $whyLookUpUnsafe = self::whyParentLookUpUnsafe(
                $db,
                $requestId,
                $table,
                $via
            );
            if ($whyLookUpUnsafe !== '') {
                self::logAudit(
                    $db,
                    $requestId,
                    'failed',
                    $table,
                    null,
                    'refused, nothing was changed: ' . $whyLookUpUnsafe . '.'
                );

                return self::STEP_FAILED;
            }
        }

        // 🛑 An instruction this class will not carry out. STOP, do not guess.
        //
        //    This used to be a plain "else" further down, which meant anything
        //    that was not "delete" was quietly treated as "anonymise" -
        //    including a typo, and including any new action somebody added
        //    later. For a record the law says to KEEP, that would have
        //    destroyed the very thing that had to be preserved, and reported
        //    success. Then it became a "skip", which let the request be closed
        //    as complete with the table untouched. It is a FAILED step now:
        //    refusing is always recoverable, and guessing is not.
        if ($action !== 'delete' && $action !== 'anonymise' && $action !== 'retain') {
            self::logAudit(
                $db,
                $requestId,
                'failed',
                $table,
                null,
                $action === 'refuse'
                    ? 'refused, nothing was changed: ' . $reason
                    : 'refused: unrecognised instruction "' . $action . '" - nothing was changed'
            );

            return self::STEP_FAILED;
        }

        // 🔒 A kept table that no column ties to an account. There is nothing
        //    to look the person up by, so say that, rather than run a look-up
        //    that cannot work and report its failure as "table missing".
        //    A parent-matched instruction is exempt: it genuinely has no column
        //    of its own, and `whereForEntry()` below builds its look-up instead.
        if ($col === '' && $via === null) {
            if ($action !== 'retain') {
                self::logAudit($db, $requestId, 'failed', $table, null, 'refused, nothing was changed: the instruction names no column to find the person by');

                return self::STEP_FAILED;
            }
            self::logAudit(
                $db,
                $requestId,
                'retain',
                $table,
                null,
                'kept, and not searched: no column ties a row of this table to an account, so it cannot be '
                . 'known whether it holds anything for this person. ' . ($reason !== '' ? $reason : 'no reason recorded')
            );

            return self::STEP_UNCHANGED;
        }

        // Does this table hold anything for this person?
        $held    = false;
        $problem = null;
        $errno   = 0;
        $where = self::whereForEntry($col, $via);
        if ($where === '') {
            // Neither shape could be built. Never read as "nothing held".
            self::logAudit($db, $requestId, 'failed', $table, null, 'refused, nothing was changed: the '
                . 'instruction gives no usable way to find this person\'s rows');

            return self::STEP_FAILED;
        }
        $lookedBy = $via !== null ? self::matchedThrough($via) : 'looked by `' . $col . '`';
        try {
            $stmt = $db->prepare('SELECT 1 FROM `' . $table . '` WHERE ' . $where . ' LIMIT 1');
            if ($stmt === false) {
                $problem = (string) $db->error;
                $errno   = (int) $db->errno;
            } else {
                $stmt->bind_param('i', $userId);
                $stmt->execute();
                $held = $stmt->get_result()->fetch_row() !== null;
                $stmt->close();
            }
        } catch (\Throwable $e) {
            $problem = $e->getMessage();
            $errno   = $e instanceof \mysqli_sql_exception ? (int) $e->getCode() : 0;
        }
        if ($problem !== null) {
            // MySQL error 1146 is "this table does not exist": an app that is
            // not installed, or a database not yet upgraded. Nothing can be
            // held in a table that is not there, so that is a skip.
            //
            // EVERYTHING ELSE IS A FAILED STEP. This used to say
            // "table-missing" for any problem at all - a column that does not
            // exist, a lock that timed out - which was untrue, and let a
            // request be closed with the table never looked at.
            if ($errno === 1146) {
                // 🧬 A parent-matched step names TWO tables, and only one of
                //    them being missing is safe (#709). `$table` is the CHILD,
                //    so "table-missing" against it was untrue whenever it was
                //    the PARENT that had gone - and, far worse, it was a SKIP:
                //    the child's rows may be sitting there with every word of
                //    the note in them, unmatchable because the table that says
                //    whose they are is absent, and the request would close as
                //    completed having never looked. So the child's absence is
                //    still a skip (nothing can be held in a table that is not
                //    there) and the parent's absence is a FAILED step.
                //
                //    Asked of the database rather than read out of the error
                //    message, which is a sentence MySQL and MariaDB are free to
                //    word differently.
                if ($via !== null && self::tableIsPresent($db, $table) === true) {
                    self::logAudit($db, $requestId, 'failed', $table, null, 'refused, nothing was changed: `'
                        . (string) ($via['parent'] ?? '?') . '` - the table this step finds the person through - '
                        . 'is not in this database, so these rows cannot be matched to anybody. This table itself '
                        . 'is present and may still hold their records. The database probably needs its upgrade '
                        . 'running first');

                    return self::STEP_FAILED;
                }
                self::logAudit($db, $requestId, 'skip', $table, null, 'table-missing');

                return self::STEP_UNCHANGED;
            }
            self::logAudit($db, $requestId, 'failed', $table, null, mb_substr('could not look for this person (' . $lookedBy . '): ' . $problem, 0, 250));

            return self::STEP_FAILED;
        }

        if ($held === false) {
            // Written down, not passed over: without this line nothing could
            // show that the step ran at all (#510).
            self::logAudit($db, $requestId, 'none', $table, null, 'nothing held for this person (' . $lookedBy . ')');

            return self::STEP_UNCHANGED;
        }

        // 🔒 KEEP means keep. Handled FIRST, and explicitly.
        //
        //    Some records must be kept even after somebody asks to be
        //    forgotten: Gift Aid declarations, financial records, safeguarding
        //    records. Each is kept deliberately, with a reason, and the fact
        //    that it was kept is written into the audit trail - so the
        //    organisation can show exactly what it did and why, rather than
        //    quietly keeping things.
        if ($action === 'retain') {
            self::logAudit(
                $db,
                $requestId,
                'retain',
                $table,
                null,
                // Was 'kept as the law requires: ', in front of whatever the
                // reason said - including "as required by safeguarding
                // policy", which is a policy, not a law. The reason itself
                // says what the grounds are.
                'kept on purpose: ' . ($reason !== '' ? $reason : 'no reason recorded')
            );

            return self::STEP_UNCHANGED;
        }

        // Values bound before the one the WHERE clause uses. Only the
        // anonymise path adds any; declared here so every path has it.
        $extraBind = [];
        // Columns that had to be left alone because the database forbids
        // emptying them. Only the anonymise path adds any.
        $refused = [];

        // Empty unless one of the two branches below fills it. An action that
        // is neither was refused at the top of this method; if that guard were
        // ever removed, an empty statement fails to prepare and is recorded as
        // a failed step, so "anonymise" can never become the catch-all again.
        $sql = '';

        if ($action === 'delete') {
            $sql = 'DELETE FROM `' . $table . '` WHERE ' . $where;
        } elseif ($action === 'anonymise') {
            $nulls = (array) ($entry['nullCols'] ?? []);
            $overrides = (array) ($entry['overrides'] ?? []);

            // 🚫 Only empty a column the database allows to be empty.
            //
            //    Emptying a column the database refuses throws, and because that
            //    happens part way through a request, the person is left with some
            //    of their information removed, some of it still there, and no
            //    record of which was which. A half-finished erasure is worse than
            //    one that never started.
            //
            //    This note used to say "thirteen of these columns are marked in
            //    the schema as never allowed to be empty - `createdByID` on the
            //    venue register, the asset register, invoices and several more".
            //    That is no longer true and the example was the clearest case
            //    against it: migration 192 made every one of them nullable (the
            //    count is deliberately not repeated - the old wording said
            //    thirteen and the migration has fourteen `MODIFY COLUMN` lines,
            //    which is how a number in a comment goes wrong),
            //    and `full_schema.sql` now declares
            //    `createdByID INT DEFAULT NULL COMMENT 'Empty once this person has
            //    asked to be forgotten'`. The GUARD is still right, for a reason
            //    the old wording hid: a customer's database is what refuses, and
            //    it can be out of step with the schema file - an upgrade that half
            //    ran, a column somebody changed by hand. Keep the guard; do not
            //    trust a list of names in a comment.
            //
            //    Asked of the database itself rather than assumed from the
            //    schema file, because the database is what will actually refuse.
            $canBeEmptied = self::nullableColumns($db, $table);

            $sets = [];
            foreach ($nulls as $c) {
                $c = (string) $c;
                if (in_array($c, $canBeEmptied, true) === false) {
                    $refused[] = $c;
                    continue;
                }

                // 👥 Empty this column ONLY where it names THIS person.
                //
                //    It used to be emptied outright on every matching row, and
                //    that quietly removed other people. A venue created by
                //    Ann and later edited by Ben carries both names. Ann asks
                //    to be forgotten, the row matches on her, and Ben's name
                //    was wiped as well - on a request that was never his, and
                //    with nothing recording that it had happened.
                //
                //    Asking "is this column this person?" for each column
                //    separately means only their own name goes.
                if (in_array($c, self::LINK_COLUMNS, true) === true) {
                    $sets[]      = '`' . $c . '` = IF(`' . $c . '` = ?, NULL, `' . $c . '`)';
                    $extraBind[] = $userId;
                    continue;
                }

                // Not a link to an account - free text describing whoever the
                // row is about, such as a name typed in by hand. This is a PLAIN
                // unconditional `= NULL`, on EVERY row the instruction matched.
                //
                // ⚠️ SO A NON-LINK `nullCols` ENTRY IS ONLY SAFE WHERE THE
                //    MATCHED COLUMN IS THE ROW'S SUBJECT. The line above reads
                //    "the row was matched on this person, so it does belong to
                //    them" - true when `userCol` says who the row is ABOUT, and
                //    false when it says who ACTED on it. Match on an actor and
                //    this empties a THIRD PARTY's name, address or telephone from
                //    every row that actor ever touched, on a request that was
                //    never theirs.
                //
                //    That is why #635 (2 November 2026) hand-wrote tblErrors'
                //    two instructions instead of leaving them derived: the three
                //    diagnostic columns belong to the `userID` instruction alone,
                //    and on `resolvedByID` they would have blanked an unrelated
                //    visitor's address from every fault the erased administrator
                //    had ticked off. It is also why SEVERAL tables keep a personal
                //    column on purpose - tblLiveChatMessages, tblEventRSVPInvites,
                //    tblVenues' caretaker and tblKidCheckins' pickup name -
                //    each recorded with its reason in `notEmptiedHere`. (A small
                //    group's meeting place was on this list until #809: it now
                //    names its HOST, and the `hostUserID` instructions empty it,
                //    matched on the person whose home it is.) No count is given: an earlier
                //    version of this comment said four and there were five. When you add a
                //    non-link column here, check what `userCol` MEANS first.
                $sets[] = '`' . $c . '` = NULL';
            }
            foreach ($overrides as $c => $v) {
                if (is_int($v) === true) {
                    $sets[] = '`' . $c . '` = ' . (int) $v;
                } else {
                    $v = str_replace('{rid}', (string) $requestId, (string) $v);
                    $sets[] = '`' . $c . "` = '" . $db->real_escape_string($v) . "'";
                }
            }
            // Extra fixed pieces written in catalogue() (see the `sqlSets`
            // note there). Added exactly as written: never built from input.
            foreach ((array) ($entry['sqlSets'] ?? []) as $piece) {
                $sets[] = (string) $piece;
            }
            // For tblUsers, the user-row anonymisation also nulls the email/etc.
            if ($table === 'tblUsers') {
                $madeUp = "'" . $db->real_escape_string(str_replace('{rid}', (string) $requestId, self::TOMBSTONE_EMAIL)) . "'";
                // 📧 #1064 round 11: the address being replaced is kept ON THE
                //    REQUEST first (`replacedEmail`), in this step's own
                //    transaction, so a later run of the same request can still
                //    search by it: the account row will not hold it, and it may
                //    differ from the address the request was filed with (it
                //    changed after filing). Round 10 appended it to the
                //    account's earlier-address list instead, and an account
                //    whose list was nearly full could then NEVER be erased
                //    ("Data too long"; measured by the independent check). A
                //    VARCHAR(255) beside the request always fits, because it
                //    holds one address the size of the column it came from.
                //    Never overwritten by a made-up address on a later run, nor
                //    by another request's (round 12).
                //    Done just before the statement below, inside its guard, so
                //    a failure is this step's failure like any other.
                $sets[] = '`emailAddress` = ' . $madeUp;
                $sql = 'UPDATE `' . $table . '` SET ' . implode(', ', array_unique($sets)) . ' WHERE ' . $where;
                // The address may not be empty, so it was "refused" above -
                // but the line just above REPLACES it with a made-up one. It
                // is therefore not left in place, and the audit line must not
                // say it was. (It always did, on every erasure, until the
                // real-database test read the trail on 11 October 2026.)
                $refused = array_values(array_diff($refused, ['emailAddress']));
            } elseif ($via !== null) {
                // 🧬 A PARENT-MATCHED instruction has no account link of its own
                //    to drop, and the link it DOES have must survive (#709).
                //
                //    `childCol` is how the row belongs to its parent -
                //    `tblCareVisit.caseID`. Emptying it would detach a
                //    safeguarding record from the case it belongs to, which is
                //    not anonymising anything: it destroys the record's
                //    meaning while leaving every word of it in the database.
                //    It is `NOT NULL` in the schema as well, so the statement
                //    would simply fail - but the reason it must not be emptied
                //    is the first one, and a schema can be changed.
                //
                //    So the columns named in `nullCols` are the whole of the
                //    change here. `whyParentMatchUnusable()` refuses an
                //    instruction that names none, which is what stops this
                //    branch producing an empty SET.
                if ($sets === []) {
                    // Every column this instruction wanted to empty was refused
                    // by the database. There is no account link to fall back on
                    // here, so nothing at all can be done - and saying so is the
                    // whole point: a step that changed nothing must never read as
                    // a step that had nothing to change.
                    self::logAudit(
                        $db,
                        $requestId,
                        'skip',
                        $table,
                        null,
                        mb_substr(
                            'nothing could be emptied (' . self::matchedThrough($via) . '): the database '
                            . 'does not allow ' . implode(', ', $refused) . ' to be empty. The rows were '
                            . 'found, and they are still exactly as they were.',
                            0,
                            250
                        )
                    );

                    return self::STEP_UNCHANGED;
                }

                $sql = 'UPDATE `' . $table . '` SET ' . implode(', ', $sets) . ' WHERE ' . $where;
            } else {
                // Anonymise = drop the link to the person as well, where the
                // database allows it to be dropped. Asked of
                // anonymiseKeepsNumber(), which is ALSO what inventory() asks
                // to word the label a member reads on Request erasure and My
                // data (#927), so the label and this step are one rule.
                if (self::anonymiseKeepsNumber($table, $col, null, $canBeEmptied) === false) {
                    $sets[] = '`' . $col . '` = NULL';
                } else {
                    $refused[] = (string) $col;
                }

                // Nothing left to change. Say so plainly rather than running an
                // UPDATE with an empty SET, which is not valid SQL anyway.
                if ($sets === []) {
                    self::logAudit(
                        $db,
                        $requestId,
                        'skip',
                        $table,
                        null,
                        // 🗣️ #703, D-113: this line used to end "so the row no
                        //    longer names anybody". That is not true once a
                        //    worker's name is kept beside the same number on
                        //    the records they made (D-016, D-110, D-111), or a
                        //    donor's on a kept giving record, and this line is
                        //    what an administrator reads in the erasure report.
                        'nothing could be emptied: the database does not allow '
                        . implode(', ', $refused) . ' to be empty, so the account '
                        . 'number stays on the row. The account itself has been '
                        . 'emptied, but the number can still be matched back to the '
                        . 'person through any record that keeps their name beside it '
                        . '(D-113). See migration 192.'
                    );

                    return self::STEP_UNCHANGED;
                }

                $sql = 'UPDATE `' . $table . '` SET ' . implode(', ', $sets) . ' WHERE ' . $where;
            }
        }

        // The data statement, guarded. Its failure is a failed STEP; the run
        // carries on with the next table.
        $affected = 0;
        $problem  = null;
        try {
            if ($table === 'tblUsers') {
                self::keepReplacedAddressOnRequest($db, $requestId, $userId);
            }
            $stmt = $db->prepare($sql);
            if ($stmt === false) {
                $problem = (string) $db->error;
            } else {
                // 📌 One value for each "is this column this person?" test,
                //    then the one the WHERE clause matches on. All whole
                //    numbers, so the letters are simply that many i's. Built
                //    from the same list that produced the SQL, so the two
                //    cannot fall out of step.
                $bindValues   = $extraBind;
                $bindValues[] = $userId;
                $stmt->bind_param(str_repeat('i', count($bindValues)), ...$bindValues);
                $stmt->execute();
                $affected = (int) $stmt->affected_rows;
                $stmt->close();
            }
        } catch (\Throwable $e) {
            $problem = $e->getMessage();
        }
        if ($problem !== null) {
            self::logAudit($db, $requestId, 'failed', $table, null, mb_substr($problem, 0, 250));

            return self::STEP_FAILED;
        }

        // 📝 Anything that had to be left alone is written down in the same
        //    line, so the organisation can show exactly what it did and what
        //    it could not do. Quietly leaving a link in place would be the
        //    worst outcome: it looks like a completed erasure and is not one.
        //    (This used to be a second, separate line written BEFORE the
        //    change was made, so it stayed in the trail even when the change
        //    then failed.)
        //    A parent-matched step also says HOW it reached the rows, on every
        //    line including this one. Without it the trail gives no clue that
        //    the look-up went through another table, which is the one thing a
        //    reader needs in order to judge whether it looked in the right
        //    place (#709).
        //
        // 📏 IT GOES FIRST, AND IT IS NOT TRUNCATED. Both were got wrong in the
        //    first version. It was written at the END of the line and the whole
        //    line cut to 250 characters - so on the one instruction that uses
        //    this form the reason ran long and the words `personUserID` were
        //    sliced in half, losing exactly the fact nothing else records.
        //    `details` is a TEXT column and the ordinary lines here have never
        //    been truncated; the 250-character cuts in this method are on
        //    FAULT messages, whose length nobody controls. A reason written in
        //    this file is not one of those.
        $how = $via !== null ? self::matchedThrough($via) . '. ' : '';
        if ($refused !== []) {
            self::logAudit(
                $db,
                $requestId,
                'partial',
                $table,
                (string) $affected . ' rows',
                $how . 'left in place because the database does not allow them to be empty: '
                . implode(', ', $refused) . '. ' . $reason
            );
        } else {
            self::logAudit($db, $requestId, $action, $table, (string) $affected . ' rows', $how . $reason);
        }

        return $affected > 0 ? self::STEP_CHANGED : self::STEP_UNCHANGED;
    }

    /**
     * 🧍 THE ONE DEFINITION of "this account has been emptied by an erasure",
     *    as a piece of SQL about a row of `tblUsers`.
     *
     * Three things, all of them: the account is switched off, its name is the
     * made-up one, and its address is the made-up one. One instruction of
     * the table walk sets all three in one statement, so an account can never
     * show only some of them because a run stopped.
     *
     * THAT INSTRUCTION IS NOT THE LAST. It comes about half way through the
     * walk, and more of the walk and four further steps follow it. So an
     * account that shows all three HAS been emptied, but its request may
     * still be unfinished (a later step failed, or the run was stopped).
     * This comment used to say "the last instruction" and "run to the end".
     * That mistaken belief is where the fault described at "1b" in
     * keepGivingRecordsAtSite() came from.
     *
     * Everything that treats a donor as ERASED asks this, and nothing else:
     * the guard that clears a kept name, the tax claim file, the statements
     * list, and Portal\Core\Giving::isErasedDonor(). "A kept row exists" is
     * NOT the same question: the kept row is written near the start of an
     * erasure and the account is emptied about half way through it, and a
     * run can stop in between.
     *
     * FIXED TEXT: `$alias` is the name a query gives `tblUsers`, always
     * written in code.
     */
    public static function emptiedAccountSql(string $alias): string
    {
        return '(' . $alias . '.isActive = 0 AND ' . $alias . ".fullName = '" . self::TOMBSTONE_NAME . "' AND "
            . $alias . ".emailAddress LIKE '" . str_replace('{rid}', '%', self::TOMBSTONE_EMAIL) . "')";
    }

    /** Has this account been emptied by an erasure? See emptiedAccountSql(). False when it cannot be read. */
    public static function accountIsEmptied(\mysqli $db, int $userId): bool
    {
        try {
            $stmt = $db->prepare('SELECT 1 FROM tblUsers u WHERE u.userID = ? AND ' . self::emptiedAccountSql('u') . ' LIMIT 1');
            if ($stmt === false) {
                return false;
            }
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $emptied = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();

            return $emptied;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Has any run of this request already CHANGED something: deleted a row,
     * emptied a column, deleted a file, or kept a donor's name?
     *
     * The erasure page asks before it CANCELS a request. Once this is true a
     * cancel cannot be made safe, because nothing a run does can be put
     * back: rows are deleted, and the gifts that lost their donor are not
     * listed anywhere. A run that stops part way leaves the person with
     * some of their records gone, and about half way through the walk the
     * account itself is emptied. The request has to be run again to its end
     * instead.
     *
     * It reads the request's own audit trail. Every step that changes
     * something writes its line in the same transaction as the change, so a
     * change with no line cannot exist (deleted FILES are the one exception:
     * see asOneStep()).
     *
     * WHAT WAS WRONG (found by the narrow check of 12 October 2026): the
     * first version of this, givingStepHasRun() below, asked only about the
     * giving records. A person with no giving records whose run had stopped
     * after deleting their organisation membership could be cancelled, and
     * was then a member no longer with a request that said nothing happened.
     *
     * @return bool True as well when the trail cannot be read: the cautious
     *   answer, which refuses the cancel.
     */
    public static function runHasChangedAnything(int $requestId): bool
    {
        return self::givingStepHasRun($requestId) === true
            || self::trailHasLine($requestId, "action IN ('delete', 'anonymise', 'partial')") === true;
    }

    /**
     * Has a run of this request already dealt with the person's giving
     * records (kept some, or taken the donor off some)? One part of
     * runHasChangedAnything(), kept apart because "retain" means "a name was
     * written to the kept-names table" only for these two labels; for every
     * other table it means nothing was touched.
     */
    public static function givingStepHasRun(int $requestId): bool
    {
        return self::trailHasLine($requestId, "tableName IN ('GivingRecords', 'CountEnvelopes') AND action IN ('retain', 'anonymise')");
    }

    /**
     * Does a request's audit trail hold a line that matches? True as well
     * when the trail cannot be read.
     *
     * FIXED TEXT: `$where` is written in code by the two callers above.
     */
    private static function trailHasLine(int $requestId, string $where): bool
    {
        try {
            $stmt = App::db()->prepare('SELECT 1 FROM tblErasureAudit WHERE requestID = ? AND ' . $where . ' LIMIT 1');
            if ($stmt === false) {
                // Cannot tell: say it has, so that the cancel is refused.
                return true;
            }
            $stmt->bind_param('i', $requestId);
            $stmt->execute();
            $found = $stmt->get_result()->fetch_row() !== null;
            $stmt->close();

            return $found;
        } catch (\Throwable $e) {
            // Cannot tell, for the same reason and with the same answer.
            error_log('[WebMS-Intra] GdprEraser: could not read the audit trail of erasure #' . $requestId . ': ' . $e->getMessage());

            return true;
        }
    }

    /**
     * The dates of the gifts THIS run took the donor off, organisation by
     * organisation, for the statement-file step that follows in the same run.
     * Null for an organisation means "an earlier run had already sorted the
     * gifts there, so it is not known". Emptied at the start of every run.
     *
     * @var array<int, string[]|null>
     */
    private static array $unkeptGiftDates = [];

    /**
     * 📍 The last audit line of this request BEFORE this run started (#709).
     *
     * Only `whyParentLookUpUnsafe()` reads it, to tell "the parent was changed
     * EARLIER IN THIS RUN" from "an earlier run changed it". Those two need
     * different answers, which is why the mark exists: a run with a failed
     * step puts the request back to `pending_review` and it is RUN AGAIN, so
     * the trail of a second run already holds the first run's lines. An
     * earlier version of the guard read the whole trail and so refused the
     * parent-matched step on every later run, and the request could never be
     * completed - measured, section 6 of `tools/gdpr-eraser-selftest.php` went
     * red on exactly that.
     *
     * 0 means "nothing is known about where this run began". Every line then
     * reads as belonging to this run, so the guard reports an ordering mistake
     * rather than letting the step proceed. That is the safe default for a
     * caller that did not set it - but note it is the WRONG REASON for the
     * right refusal, which is why nothing relies on 0 except as a backstop.
     */
    private static int $runStartedAfterAuditId = 0;

    /**
     * The organisations whose gifts THIS run sorted by "every gift keeps the
     * donor's name", for the envelope step that follows in the same run.
     * Emptied at the start of every run.
     *
     * @var int[]
     */
    private static array $everyGiftSites = [];

    /**
     * 🧾 Keep what the organisation must keep of a donor's giving records, and
     *    take the donor's name off the rest (roll-out package A2b).
     *
     * For each organisation where the person has gifts, a tax declaration,
     * a giving statement or a named envelope in a count, in ONE transaction
     * with its audit line:
     *
     *   1. read that organisation's rule (Portal\Core\GivingRetention);
     *   2. work out which gifts keep the donor's name, and the last of them;
     *   3. if anything is kept, write the name and home address to
     *      `tblGivingKeptDonors` (a row an earlier run left is worked out
     *      again: see "A LATER RUN" below);
     *   4. take the account number and any typed name off every OTHER gift.
     *
     * Then, once for all organisations, the giver comes off every counted
     * envelope except one in a count that is not yet closed whose gift will
     * be a kept gift (unnameCountEnvelopes()).
     *
     * The kept gifts, the declarations and the statement records are not
     * touched: they keep the account number, and the name now lives in the
     * kept row. The account is emptied later in the run, as it always was.
     *
     * A LATER RUN WORKS THE KEPT ROW OUT AGAIN, AND NEVER WRITES A MADE-UP
     * NAME OVER A REAL ONE. A request can be run more than once (a step
     * failed, or the host killed the page, and it was run again). What the
     * account looks like by then depends on WHERE the earlier run stopped:
     *
     *   - It stopped AFTER the account was emptied (the walk empties it about
     *     half way through; a later step failed, or the run was stopped).
     *     The account now says "[Deleted User]", the donor IS erased, and
     *     the kept row holds the only copy of the name. The name and address
     *     on the row are left exactly as they are; the gifts and envelopes
     *     are sorted by the WIDER of the rule stored on the row and today's
     *     setting, and the stored rule is not changed; and the row is never
     *     emptied here, only by the retention job under its guard.
     *   - It stopped BEFORE the account was emptied (inside this step, or
     *     earlier in the walk). The account still holds the real name, and
     *     the person may have gone on giving in between. This run is the
     *     erasure: the name and address are read again from the account,
     *     and today's rule sorts the gifts, as on a first run.
     *
     *   - It kept a name and then CLEARED it (#941). Beside a live account
     *     the row is worked out again from the start, as on a first run, and
     *     re-used if anything must be kept; beside an emptied account it stays
     *     cleared, and any gift still carrying the number loses it. The reasons
     *     are at 1c in keepGivingRecordsAtSite().
     *
     *   In the first two cases the counts are worked out again: which gifts are kept,
     *   the last of them, how many, and any gift recorded since the earlier
     *   run that is not kept loses its donor. The date is never moved
     *   EARLIER than the one already recorded.
     *
     * This comment used to say that on a second run "the account has already
     * been emptied" and that a row that exists "is left exactly as it is".
     * The first is not always true, and the second meant a gift recorded
     * between two runs was never counted, so its donor's name was due to be
     * cleared a year early (found by the independent check, 12 October 2026).
     *
     * IF THIS STEP FAILS THE WHOLE ERASURE STOPS HERE. The request goes back
     * to "pending review" and the caller is told. The walk that follows
     * empties the account; letting it run after this step failed would
     * destroy the name with nowhere holding it.
     *
     * A record whose keep-until date has ALREADY passed is cleared at the END
     * of the same run, after the account has been emptied, by the same
     * routine the retention job uses, so it is held to the same conditions
     * (the account emptied, no hold, a confirmed number of years, the date
     * passed). Without that, an organisation that never switched the
     * scheduled job on would keep such a name for ever. (It used to be
     * cleared inside this step. The clearing now refuses while the account
     * still names the person, and this step runs before that.)
     *
     * What this cannot do:
     *   - Keep a name that is already gone. An account emptied before this
     *     feature existed has only "[Deleted User]" left; the kept row is
     *     then written with an empty name and the line says so.
     *   - Find a gift that names the donor only by a typed name with no
     *     account number (`donorName` on a row with no `donorID`, #492).
     *   - Know which gifts were really claimed for tax. Nothing records that,
     *     so a gift is treated as kept when a declaration or a statement of
     *     the donor's covers its date.
     *   - Run on a database that has not had migration 209. It checks for the
     *     kept-names table before anything else and stops the run if it is
     *     missing, for EVERYBODY, with the advice to run the upgrade. (It
     *     first met the missing table only when the person had giving
     *     records; anybody else's erasure carried on and emptied the account
     *     before a later step failed.)
     *
     * @return bool Whether anything was changed: a gift or an envelope lost
     *   its donor.
     *
     * @throws \RuntimeException When the step could not be completed. The
     *   message says what state the request is in.
     */
    private static function keepGivingRecords(int $requestId, int $userId): bool
    {
        $db      = App::db();
        $changed = false;
        $doing   = 'checking that this database has been upgraded for this version';
        self::$unkeptGiftDates = [];
        // 📍 Where this run begins in the audit trail (#709). Read only by
        //    whyParentLookUpUnsafe(), to tell a change made earlier in THIS
        //    run from one an earlier run made - the two need different
        //    answers. Nothing is known if it cannot be read, and 0 makes that
        //    guard refuse rather than let a step proceed.
        self::$runStartedAfterAuditId = 0;
        try {
            $mark = $db->prepare('SELECT COALESCE(MAX(auditID), 0) AS n FROM tblErasureAudit WHERE requestID = ?');
            if ($mark !== false) {
                $mark->bind_param('i', $requestId);
                $mark->execute();
                self::$runStartedAfterAuditId = (int) ($mark->get_result()->fetch_assoc()['n'] ?? 0);
                $mark->close();
            }
        } catch (\Throwable $ignored) {
            self::$runStartedAfterAuditId = 0;
        }
        self::$everyGiftSites  = [];
        self::$dueAtErasure    = [];
        self::$onlyHandWorkLeft = [];

        try {
            // The table the kept names go in. Asked for BEFORE anything else
            // and for everybody, donor or not: a database without it has not
            // had migration 209, and no erasure should start on one.
            $probe = $db->query('SELECT 1 FROM tblGivingKeptDonors LIMIT 0');
            if ($probe instanceof \mysqli_result) {
                $probe->free();
            }

            $doing = 'finding which organisations hold giving records for this person';
            $sites = [];
            $stmt  = $db->prepare(
                // #970 item 2: the ONE list of organisations, which
                // givingOutlook() reads too (see GIVING_SITES_SQL).
                self::GIVING_SITES_SQL . ' ORDER BY siteID'
            );
            if ($stmt === false) {
                throw new \RuntimeException((string) $db->error);
            }
            $stmt->bind_param('iiii', $userId, $userId, $userId, $userId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_row()) {
                $sites[] = (int) $row[0];
            }
            $stmt->close();

            if ($sites === []) {
                // Written down, like every other step: without a line nothing
                // could show that this step ran at all.
                self::asOneStep($db, static function () use ($db, $requestId): bool {
                    self::logAudit($db, $requestId, 'none', 'GivingRecords', null, 'no giving records are held for this person');

                    return true;
                });
            }

            $dueNow = [];
            foreach ($sites as $siteId) {
                $doing   = 'keeping the giving records at organisation #' . $siteId;
                $outcome = self::asOneStep(
                    $db,
                    static fn (): array => self::keepGivingRecordsAtSite($db, $requestId, $userId, $siteId)
                );
                if ($outcome['changed'] === true) {
                    $changed = true;
                }
                if ($outcome['due'] !== null) {
                    $dueNow[] = $outcome['due'];
                }
            }

            // ✉️ Counted envelopes, AFTER every organisation's kept row is
            //    written, because which envelopes keep their giver depends on
            //    those rows.
            $doing = 'taking the giver off counted envelopes';
            if (self::asOneStep($db, static fn (): bool => self::unnameCountEnvelopes($db, $requestId, $userId)) === true) {
                $changed = true;
            }

            // A record whose keep-until date has ALREADY passed is cleared at
            // the END of the run, by clearGivingRecordDueAtErasure(): the routine
            // that clears refuses until the account has really been emptied,
            // which the walk that follows this step does. The numbers are
            // kept on the class for it.
            self::$dueAtErasure = $dueNow;
        } catch (\Throwable $e) {
            // Abandon anything half done, so the two writes below are not
            // part of a transaction that is about to be thrown away.
            try {
                $db->rollback();
            } catch (\Throwable $ignored) {
                // Nothing was open, or the connection has gone.
            }

            $problem = ($e instanceof \mysqli_sql_exception ? 'Error ' . (int) $e->getCode() . ': ' : '') . $e->getMessage();
            // A database that has not had migration 209 has no table to keep
            // the name in. Say what to do, not just what went wrong.
            $advice = $e instanceof \mysqli_sql_exception && (int) $e->getCode() === 1146
                ? ' The database has not been upgraded for this version: run the database upgrade, then run this request again.'
                : '';

            try {
                self::logAudit(
                    $db,
                    $requestId,
                    'failed',
                    'GivingRecords',
                    null,
                    mb_substr('Erasure stopped while ' . $doing . '; nothing after this step was done in this run, '
                        . 'so the account was not touched by it. ' . $problem . $advice, 0, 600)
                );
            } catch (\Throwable $auditProblem) {
                error_log('[WebMS-Intra] GdprEraser: could not record the stopped erasure #' . $requestId . ': ' . $auditProblem->getMessage());
            }

            $status = self::putBackToPendingReview($db, $requestId);
            error_log('[WebMS-Intra] GdprEraser: erasure #' . $requestId . ' stopped while ' . $doing . ': ' . $problem);

            throw new \RuntimeException(
                'Erasure request #' . $requestId . ' stopped before it finished, while ' . $doing . ' (' . $problem . '). Nothing after this '
                . 'step was done in this run, so the account was not touched by it. Every step is safe to repeat.'
                . $advice . ' ' . self::statusSentence($status),
                0,
                $e
            );
        }

        return $changed;
    }

    /**
     * The kept records that were ALREADY past their keep-until date when this
     * run met them. execute() clears them as its last act before closing the
     * request, once the account has been emptied.
     *
     * @var int[]
     */
    private static array $dueAtErasure = [];

    /**
     * 🏷️ The words that mean "no number of further runs will reach these rows"
     *    (#710). ONE owner, so the refusal, the message an administrator reads
     *    and the in-app help cannot drift apart.
     */
    private const HAND_WORK_SENTENCE = 'they must be checked by hand';

    /**
     * 🖐️ The steps of THIS run whose only remaining answer is work done outside
     *    the portal: table name => why. Emptied at the start of every run.
     *
     * WHY A LIST AND NOT A SENTENCE MATCH. `finishByHand()` has to know whether
     * EVERY failure of the run it just made was permanent. Reading the audit
     * trail for the refusal's words would find a line from an OLDER run too,
     * and would then offer to close a request whose latest run failed for a
     * quite different reason — a real hole, which is why it is collected here,
     * at the one branch that produces it, in the same way `$dueAtErasure` is.
     *
     * @var array<string, string>
     */
    private static array $onlyHandWorkLeft = [];

    /**
     * 🎁 The rule that SORTS a donor's gifts at one organisation into "keeps
     * the name" and "loses it": today's setting, or "every gift" when an
     * earlier run kept a row on that rule beside an account that has already
     * been emptied (the reasoning is in keepGivingRecordsAtSite(), 1b).
     *
     * ONE place (#703 round 8), asked by the keep step and by givingOutlook(),
     * so what a member is told will happen to their gifts is worked out by
     * the rule that will do it. `$keptRow` is that organisation's
     * tblGivingKeptDonors row for the donor, or null; a row already cleared
     * is not a reason to widen anything.
     *
     * @param array<string, mixed>|null $keptRow
     */
    private static function sortingScope(string $todayScope, ?array $keptRow, bool $accountEmptied): string
    {
        if ($keptRow !== null && ($keptRow['clearedAt'] ?? null) === null && $accountEmptied === true
            && (string) ($keptRow['scope'] ?? '') === GivingRetention::SCOPE_ALL) {
            return GivingRetention::SCOPE_ALL;
        }

        return $todayScope;
    }

    /**
     * Whether an account counts as already emptied, for the giving step: the
     * made-up name OR the made-up address is enough (WIDER on purpose than
     * emptiedAccountSql() - keepGivingRecordsAtSite(), 1b, says why). A
     * missing account counts as emptied. One place, for the keep step and
     * givingOutlook() (#703 round 8).
     *
     * @param array<string, mixed>|null $account
     */
    private static function accountEmptiedForGiving(?array $account): bool
    {
        return $account === null
            || (string) ($account['fullName'] ?? '') === self::TOMBSTONE_NAME
            || self::isTombstoneAddress((string) ($account['emailAddress'] ?? '')) === true;
    }

    /**
     * 🎁 What one organisation holds of a donor's giving, sorted by `$scope`:
     * their gifts (all, the kept ones, the last kept), tax declarations and
     * statement records (how many, the newest), and the named envelopes in
     * counts not closed yet that will become kept gifts (how many, the
     * newest service date). The keep step reads these once and decides from
     * them; givingOutlook() asks the same function, so what a member is told
     * and what the erasure does are worked out from one reading (#703 round
     * 9). FIXED SQL; the numbers are bound.
     *
     * @return array{gifts: array<string, mixed>, declarations: array<string, mixed>,
     *               statements: array<string, mixed>, envelopes: array<string, mixed>}
     */
    private static function givingFactsAt(\mysqli $db, int $siteId, int $userId, string $scope): array
    {
        $one = static function (string $sql) use ($db, $siteId, $userId): array {
            $stmt = $db->prepare($sql);
            if ($stmt === false) {
                throw new \RuntimeException((string) $db->error);
            }
            $stmt->bind_param('ii', $siteId, $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            return is_array($row) === true ? $row : [];
        };
        $kept = GivingRetention::keptGiftSql($scope, 'e');

        return [
            'gifts' => $one(
                'SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN ' . $kept . ' THEN 1 ELSE 0 END), 0) AS kept, '
                . 'MAX(CASE WHEN ' . $kept . ' THEN e.donatedAt END) AS lastKept '
                . 'FROM tblGivingEntry e WHERE e.siteID = ? AND e.donorID = ?'
            ),
            'declarations' => $one('SELECT COUNT(*) AS n, MAX(validFrom) AS newest FROM tblGiftAidDeclaration WHERE siteID = ? AND donorID = ?'),
            'statements'   => $one('SELECT COUNT(*) AS n, MAX(toDate) AS newest FROM tblGivingStatementLog WHERE siteID = ? AND donorID = ?'),
            // Named envelopes in a count that is not closed yet, whose gift
            // will be a kept gift when it is (see unnameCountEnvelopes()).
            'envelopes' => $one(
                'SELECT COUNT(*) AS n, MAX(cs.serviceDate) AS newest FROM tblCountEnvelopes ce '
                . 'INNER JOIN tblCountSessions cs ON cs.countSessionID = ce.countSessionID '
                . 'WHERE cs.siteID = ? AND ce.giverID = ? AND ' . self::keptEnvelopeWhere($scope)
            ),
        ];
    }

    /**
     * Whether an organisation keeps NOTHING of a donor's under the rule the
     * facts were sorted by: no kept gift, no declaration, no statement, no
     * envelope that will become a kept gift - and no earlier run's kept row
     * beside an emptied account (keepGivingRecordsAtSite(), 1b). One test, for
     * the keep step and givingOutlook() (#703 round 9).
     *
     * @param array{gifts: array<string, mixed>, declarations: array<string, mixed>,
     *              statements: array<string, mixed>, envelopes: array<string, mixed>} $facts
     */
    private static function keepsNothing(array $facts, bool $keptAlready): bool
    {
        return $keptAlready === false && (int) ($facts['gifts']['kept'] ?? 0) === 0 && (int) ($facts['declarations']['n'] ?? 0) === 0
            && (int) ($facts['statements']['n'] ?? 0) === 0 && (int) ($facts['envelopes']['n'] ?? 0) === 0;
    }

    /**
     * The date a donor's kept records at one organisation are counted from,
     * and how it was worked out, in words: the last kept gift (or the
     * service date of a kept envelope in an open count, if later); with
     * neither, the newest statement or declaration; and never EARLIER than a
     * date an earlier run recorded (`$earlierRow`, that run's kept row, or
     * null). One place, for the keep step and givingOutlook(), which then
     * both ask GivingRetention::stateFor() whether that date has passed
     * (#703 round 9).
     *
     * @param array{gifts: array<string, mixed>, declarations: array<string, mixed>,
     *              statements: array<string, mixed>, envelopes: array<string, mixed>} $facts
     * @param array<string, mixed>|null $earlierRow
     * @return array{date: string, from: string}
     */
    private static function keptCountedFrom(array $facts, ?array $earlierRow): array
    {
        $gifts        = $facts['gifts'];
        $envelopes    = $facts['envelopes'];
        $lastGift = max(($gifts['lastKept'] ?? null) !== null ? (string) $gifts['lastKept'] : '', ($envelopes['newest'] ?? null) !== null ? (string) $envelopes['newest'] : '');
        $from     = 'last such gift ' . GivingRetention::dateInWords($lastGift);
        if ($lastGift === '') {
            $lastGift = max((string) ($facts['statements']['newest'] ?? ''), (string) ($facts['declarations']['newest'] ?? ''));
            $from     = 'no gift is kept, so it is counted from the newest statement or declaration, ' . GivingRetention::dateInWords($lastGift);
        }
        if ($earlierRow !== null && (string) $earlierRow['lastGiftDate'] > $lastGift) {
            $lastGift = (string) $earlierRow['lastGiftDate'];
            $from     = 'the date recorded by the earlier run, ' . GivingRetention::dateInWords($lastGift);
        }

        return ['date' => $lastGift, 'from' => $from];
    }

    /**
     * The test for "this named envelope will keep its giver", as SQL for a
     * query that calls tblCountEnvelopes `ce` and tblCountSessions `cs`: its
     * count is not closed yet, and the gift it becomes when the count is
     * closed will keep the donor's name under `$scope`. A closed count's
     * envelope always loses its giver - its gift is already among the gifts.
     * FIXED TEXT. One place, for the keep step's count and givingOutlook()
     * (#703 round 8).
     */
    private static function keptEnvelopeWhere(string $scope): string
    {
        return "cs.status <> 'closed' AND " . GivingRetention::keptWhenSql($scope, 'cs.siteID', 'ce.giverID', 'cs.serviceDate');
    }

    /**
     * 🎁 What an erasure WOULD do with a person's own gifts, offering
     * envelopes and tax declarations, counted before it runs. This is what My
     * data and Request erasure show (inventory()).
     *
     * #703 round 8: those pages used to count every gift WHERE donorID = ?
     * and call the lot "kept", with a reason saying every other gift had
     * "already lost" the name. Round 9: they then said a gift "will keep your
     * name" where the SAME run takes it off - an organisation that has
     * confirmed its years, with no hold, where the keep-until date has
     * already passed: the keep step answers "due" and
     * clearGivingRecordDueAtErasure() clears the name before the run ends.
     * Round 10: the states are kept ORGANISATION BY ORGANISATION, with each
     * organisation's name, and a hold says whose it is (the organisation's
     * own, the whole installation's, or both), because inventory() covers
     * every organisation that holds any of the person's giving - whether or
     * not they are a member there - and a merged list of states read as
     * though every one applied "at this organisation". Round 11: the
     * organisations where gifts or envelopes LOSE the name by the rule are
     * named too (`ruleAt`).
     *
     * So the outlook asks, organisation by organisation, the keep step's own
     * reading and rules - sortingScope(), givingFactsAt(), keepsNothing(),
     * keptCountedFrom() and GivingRetention::stateFor() - and sorts every
     * record into one of: KEPT (with the state that says until when),
     * LOST BECAUSE THE RULE DOES NOT KEEP IT, or LOST BECAUSE IT IS ALREADY
     * DUE.
     *
     * WHAT IT CANNOT PREDICT, said plainly (measured against the real erasure
     * in the checks of rounds 8 and 9; these are the only disagreements found
     * once "due" is counted):
     *   - an organisation where an earlier run's kept row has already been
     *     CLEARED, beside an EMPTIED account: the keep step then takes the
     *     donor off every gift still carrying the number (#941, case b of
     *     keepGivingRecordsAtSite()'s 1c), while this counts by today's rule.
     *     A member is not shown that: an emptied account is switched off, and
     *     Auth ends the session of a switched-off account on its next request.
     *     (Until #941 this disagreed beside a LIVE account too - the keep step
     *     returned early and changed nothing, so gifts this counted as losing
     *     the name kept it. The keep step now works such a row out again from
     *     the start, by today's rule with no earlier row, which is exactly how
     *     this counts it: sortingScope() and keptCountedFrom() are given no
     *     row for a cleared one. Section 23 of tools/gdpr-eraser-selftest.php
     *     holds the two to the same numbers);
     *   - a clearing that FAILS at the end of the run (a file that cannot be
     *     deleted, say): the name then stays until the request is run again.
     *     "Due" is counted as lost, which is what a run that succeeds does.
     *
     * @return array<string, array{keep: int, loseRule: int, loseDue: int,
     *               kept: list<array{site: string, siteId: int, n: int, scope: string, state: string}>,
     *               dueAt: list<string>, ruleAt: list<string>}> Keyed 'gifts', 'envelopes', 'declarations'.
     */
    public static function givingOutlook(int $userId): array
    {
        $db    = App::db();
        $empty = ['keep' => 0, 'loseRule' => 0, 'loseDue' => 0, 'kept' => [], 'dueAt' => [], 'ruleAt' => []];
        $out   = ['gifts' => $empty, 'envelopes' => $empty, 'declarations' => $empty];
        $count = static function (string $sql) use ($db, $userId): int {
            $stmt = $db->prepare($sql);
            if ($stmt === false) {
                throw new \RuntimeException((string) $db->error);
            }
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $n = 0;
            $stmt->bind_result($n);
            $stmt->fetch();
            $stmt->close();

            return (int) $n;
        };

        $totals = [
            'gifts'        => $count('SELECT COUNT(*) FROM tblGivingEntry WHERE donorID = ?'),
            'envelopes'    => $count('SELECT COUNT(*) FROM tblCountEnvelopes WHERE giverID = ?'),
            'declarations' => $count('SELECT COUNT(*) FROM tblGiftAidDeclaration WHERE donorID = ?'),
        ];
        if (array_sum($totals) === 0) {
            return $out;
        }

        $stmt = $db->prepare('SELECT fullName, emailAddress FROM tblUsers WHERE userID = ?');
        if ($stmt === false) {
            throw new \RuntimeException((string) $db->error);
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $account = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        $emptied = self::accountEmptiedForGiving(is_array($account) === true ? $account : null);

        // The organisations holding something of theirs, in a FIXED order
        // (by name, then number), so the words come out the same from
        // whichever organisation the person is looking from.
        $sites = [];
        $stmt  = $db->prepare(
            // #970 item 2: the keep step's own list (GIVING_SITES_SQL), so an
            // organisation where the person has only a giving statement is
            // looked at here too. It changes no count today - the outlook
            // counts gifts, envelopes and declarations, and such an
            // organisation has none - but two lists of "where this person
            // has giving records" were one edit from disagreeing.
            'SELECT x.siteID, COALESCE(s.siteName, \'\') AS siteName FROM ('
            . self::GIVING_SITES_SQL
            . ') x LEFT JOIN tblSites s ON s.siteID = x.siteID ORDER BY siteName, x.siteID'
        );
        if ($stmt === false) {
            throw new \RuntimeException((string) $db->error);
        }
        $stmt->bind_param('iiii', $userId, $userId, $userId, $userId);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_row()) {
            $sites[] = [(int) $row[0], (string) $row[1] !== '' ? (string) $row[1] : 'organisation #' . (int) $row[0]];
        }
        $stmt->close();

        foreach ($sites as [$siteId, $siteName]) {
            $stmt = $db->prepare('SELECT scope, lastGiftDate, clearedAt FROM tblGivingKeptDonors WHERE siteID = ? AND donorID = ?');
            if ($stmt === false) {
                throw new \RuntimeException((string) $db->error);
            }
            $stmt->bind_param('ii', $siteId, $userId);
            $stmt->execute();
            $keptRow = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            $keptRow = is_array($keptRow) === true ? $keptRow : null;
            $live    = $keptRow !== null && $keptRow['clearedAt'] === null;

            $rule  = GivingRetention::ruleForSite($siteId);
            $scope = self::sortingScope((string) $rule['scope'], $keptRow, $emptied);
            $facts = self::givingFactsAt($db, $siteId, $userId, $scope);
            $state = '';
            if (self::keepsNothing($facts, $live === true && $emptied === true) === false) {
                $state = (string) GivingRetention::stateFor($rule, self::keptCountedFrom($facts, $live === true ? $keptRow : null)['date'])['state'];
            }
            // Whose hold: the words differ, and an installation-wide hold is
            // not this organisation's to lift. And what happens once it IS
            // lifted (round 12): the same rule asked with no hold - not-due,
            // not-confirmed or due - so a record already past its date is not
            // promised a keep-until date that has gone.
            if ($state === 'on-hold') {
                $own    = ($rule['holdOwn'] ?? false) === true;
                $wide   = ($rule['holdEverybody'] ?? false) === true;
                $lifted = (string) GivingRetention::stateFor(
                    ['hold' => false] + $rule,
                    self::keptCountedFrom($facts, $live === true ? $keptRow : null)['date']
                )['state'];
                $state  = ($own === true && $wide === true ? 'on-hold-both' : ($wide === true ? 'on-hold-installation' : 'on-hold')) . ':' . $lifted;
            }

            // Which organisations will take the name off some of this
            // person's gifts or envelopes BY THE RULE (round 11): the lost-by-
            // rule row names them, as the kept rows do.
            $stmt = $db->prepare(
                'SELECT COUNT(*) FROM tblCountEnvelopes ce INNER JOIN tblCountSessions cs ON cs.countSessionID = ce.countSessionID '
                . 'WHERE cs.siteID = ? AND ce.giverID = ?'
            );
            if ($stmt === false) {
                throw new \RuntimeException((string) $db->error);
            }
            $stmt->bind_param('ii', $siteId, $userId);
            $stmt->execute();
            $envelopesHere = 0;
            $stmt->bind_result($envelopesHere);
            $stmt->fetch();
            $stmt->close();
            if ((int) ($facts['gifts']['total'] ?? 0) - (int) ($facts['gifts']['kept'] ?? 0) > 0) {
                $out['gifts']['ruleAt'][] = $siteName;
            }
            if ((int) $envelopesHere - (int) ($facts['envelopes']['n'] ?? 0) > 0) {
                $out['envelopes']['ruleAt'][] = $siteName;
            }

            foreach ([
                'gifts'        => (int) ($facts['gifts']['kept'] ?? 0),
                'envelopes'    => (int) ($facts['envelopes']['n'] ?? 0),
                'declarations' => (int) ($facts['declarations']['n'] ?? 0),
            ] as $kind => $kept) {
                if ($kept === 0) {
                    continue;
                }
                if ($state === 'due') {
                    $out[$kind]['loseDue'] += $kept;
                    $out[$kind]['dueAt'][]  = $siteName;
                    continue;
                }
                $out[$kind]['keep']  += $kept;
                $out[$kind]['kept'][] = ['site' => $siteName, 'siteId' => $siteId, 'n' => $kept, 'scope' => $scope, 'state' => $state];
            }
        }
        foreach ($totals as $kind => $total) {
            $out[$kind]['loseRule'] = max(0, $total - $out[$kind]['keep'] - $out[$kind]['loseDue']);
        }

        return $out;
    }

    /**
     * The rows inventory() shows for a person's own gifts, envelopes or tax
     * declarations: one for those that keep the name and one for those that
     * lose it, each worded for what is true of THAT person (#703 rounds 8 to
     * 10). A row with no records is left out.
     *
     * The words follow the facts, not a fixed sentence: "for tax reasons"
     * only where a declaration or statement is the reason (under "every
     * gift" it is not); "until the keep-until date" only where the
     * organisation has confirmed its years and no hold is on; a hold says
     * whose it is; and a record already past its date is LOST, as the
     * erasure that clears it as it runs does.
     *
     * EVERY ORGANISATION IS NAMED (round 10), in the outlook's fixed order,
     * and no part says "this organisation": the rows cover every organisation
     * the person belongs to, and are read from any one of them.
     *
     * @param array{keep: int, loseRule: int, loseDue: int, kept: list<array<string, mixed>>, dueAt: list<string>, ruleAt: list<string>} $outlook
     * @param int $otherKeep How many of the OTHER kind will keep the name (gifts and envelopes speak for each other:
     *                       an envelope that will keep the name becomes a gift that does).
     * @return list<array{table: string, kind: string, rows: int, action: string, reason: string, keepsNumber: bool}>
     */
    private static function givingRows(string $table, array $outlook, int $otherKeep = 0): array
    {
        $kind = match ($table) {
            'tblGivingEntry'    => 'gift',
            'tblCountEnvelopes' => 'envelope',
            default             => 'declaration',
        };
        $why = static fn (string $scope): string => match (true) {
            $kind === 'declaration'                 => 'as the evidence for tax relief claimed on your gifts',
            $scope === GivingRetention::SCOPE_ALL   => 'because the organisation keeps the giver\'s name on every gift',
            default                                 => 'for tax reasons, because a tax declaration or giving statement of yours covers its date',
        };
        // A hold is "<whose>:<what happens once it is lifted>" (round 12): a hold
        // is not an upper limit, and what follows it depends on the rule
        // without it - kept until the date, kept with no end date, or (the date
        // having passed) the name goes as the erasure runs or at the next
        // clear-out.
        $until = static function (string $state): string {
            [$hold, $lifted] = array_pad(explode(':', $state, 2), 2, '');
            $held = match ($hold) {
                'on-hold'              => ['for as long as the organisation\'s hold is on', 'once it is lifted', 'while the hold is on'],
                'on-hold-installation' => ['for as long as the hold on the whole installation is on', 'once whoever runs it lifts it', 'while that hold is on'],
                'on-hold-both'         => ['for as long as the organisation\'s hold or the hold on the whole installation is on', 'once both are lifted', 'while either hold is on'],
                default                => null,
            };
            if ($held === null) {
                return match ($hold) {
                    'not-due'       => 'until the organisation\'s keep-until date',
                    'not-confirmed' => 'with no end date yet: the organisation has not confirmed how many years it keeps such records, and nothing is cleared until it does',
                    default         => 'with no date it could be cleared on worked out, so nothing is cleared',
                };
            }
            $after = match ($lifted) {
                'not-due'       => 'until the organisation\'s keep-until date',
                'not-confirmed' => 'with no end date until the organisation confirms how many years it keeps such records',
                'due'           => 'the name goes - as the erasure runs, or at the next nightly clear-out after that if that scheduled job has been '
                    . 'set up - because the keep-until date has already passed',
                default         => 'with no date it could be cleared on worked out',
            };

            return $held[0] . ', and ' . $held[1] . ', ' . $after . ': nothing is cleared ' . $held[2];
        };
        $noun  = static fn (int $n): string => $n . ' ' . $kind . ($n === 1 ? '' : 's');
        $names = static fn (array $list): string => count($list) <= 1
            ? (string) ($list[0] ?? '')
            : implode(', ', array_slice($list, 0, -1)) . ' and ' . $list[count($list) - 1];

        $rows = [];
        if ($outlook['keep'] > 0) {
            $parts = [];
            foreach ($outlook['kept'] as $at) {
                $parts[] = 'At ' . $at['site'] . ': ' . $noun((int) $at['n']) . ', ' . $why((string) $at['scope']) . ', ' . $until((string) $at['state']) . '.';
            }
            $rows[] = [
                'table'       => $table,
                'kind'        => DataKinds::words($table),
                'rows'        => $outlook['keep'],
                'action'      => 'retain',
                'keepsNumber' => true,
                'reason' => match ($kind) {
                    'gift'     => 'these gifts will keep your name, and any home address held for you is kept with them. ',
                    'envelope' => 'offering envelopes in a count that is not closed yet: when it is closed each becomes a gift that keeps '
                        . 'your name, and any home address held for you is kept with it. ',
                    default    => 'your tax declarations stay unchanged, with your name kept beside them. ',
                } . implode(' ', $parts),
            ];
        }
        $lost = $outlook['loseRule'] + $outlook['loseDue'];
        if ($lost > 0) {
            $causes = [];
            if ($outlook['loseRule'] > 0) {
                $causes[] = ($outlook['loseDue'] > 0 ? $outlook['loseRule'] . ' ' : '') . match ($kind) {
                    'gift'     => 'because no tax declaration or giving statement of yours covers their date, and '
                        . $names($outlook['ruleAt']) . ' keep' . (count($outlook['ruleAt']) === 1 ? 's' : '') . ' the giver\'s name only on gifts one covers',
                    'envelope' => 'because at ' . $names($outlook['ruleAt']) . ' the count it was in is closed (its gift is among your '
                        . 'gifts), or the gift it will become will not keep your name',
                    default    => 'because no organisation is keeping your giving records',
                };
            }
            if ($outlook['loseDue'] > 0) {
                $causes[] = ($outlook['loseRule'] > 0 ? $outlook['loseDue'] . ' ' : '') . 'because at '
                    . $names(array_values(array_unique($outlook['dueAt']))) . ' the keep-until date for them has already passed and no '
                    . 'hold is on, so the erasure takes your name off as it runs';
            }
            $rows[] = [
                'table'       => $table,
                'kind'        => DataKinds::words($table),
                'rows'        => $lost,
                'action'      => 'anonymise',
                // #927: a gift or envelope that loses the name loses the
                // account number with it (the keep step empties `donorID` /
                // `giverID`); a tax declaration CANNOT lose it (the database
                // does not allow `donorID` to be empty there), as its reason says.
                'keepsNumber' => $kind === 'declaration',
                'reason' => match ($kind) {
                    'gift'     => 'these gifts keep their amount, date and method and will lose your name, ',
                    'envelope' => 'offering envelopes that will lose your name, ',
                    // A declaration has no name column: the name is kept on
                    // the kept-donor row beside it (tblGivingKeptDonors), and
                    // clearKeptGivingIdentity() empties both.
                    default    => 'your tax declarations stay, with their dates and your account number, but the name kept beside them is '
                        . 'removed and the address and postcode, the network address each was made from, the signature and any notes on '
                        . 'them are emptied, ',
                } . implode('; ', $causes)
                    . ($kind !== 'declaration' && $outlook['keep'] === 0 && $otherKeep === 0
                        ? '. None of your gifts' . ($kind === 'envelope' ? ' or envelopes' : '') . ' will keep your name'
                        : ''),
            ];
        }

        return $rows;
    }

    /**
     * 🏢 The giving-records step for ONE organisation. Runs inside the
     *    transaction keepGivingRecords() opened, and writes exactly one audit
     *    line. Anything it throws undoes what it did here and stops the run.
     *
     * It does the same work whether or not an earlier run has been here:
     * count what is kept, write or bring up to date the kept row, take the
     * donor off every gift that is not kept. See keepGivingRecords() for what
     * differs on a later run, and why.
     *
     * No line it writes holds the donor's name.
     *
     * (This docblock was lost in #703 round 9, when the helpers above were
     * added by cutting up to this function's signature; restored in round 10
     * from 87d01592. A docblock must sit directly above its function.)
     *
     * @return array{changed: bool, due: ?int} `due`: the kept row's number
     *   when its keep-until date has already passed and nothing but the
     *   account not being emptied yet holds the clearing back; otherwise null.
     */
    private static function keepGivingRecordsAtSite(\mysqli $db, int $requestId, int $userId, int $siteId): array
    {
        $rule  = GivingRetention::ruleForSite($siteId);
        $where = 'organisation #' . $siteId;
        $one   = static function (string $sql, string $types, array $values) use ($db): ?array {
            $stmt = $db->prepare($sql);
            if ($stmt === false) {
                throw new \RuntimeException((string) $db->error);
            }
            $stmt->bind_param($types, ...$values);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            return $row;
        };
        $plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
        // 🗣️ WHAT A KEPT ROW HOLDS, in words, read from the row itself (#941
        //    check rounds 2 and 3). The ONE place this step says what is or was
        //    on a kept row: the line after a write reads the row back, and the
        //    line when an earlier run's row is emptied reads it BEFORE the
        //    emptying. '' and NULL - and whitespace - count alike as nothing,
        //    so a row an older version wrote with '' reads truly. Never the
        //    name or the address themselves.
        $holds = static function (?array $row): string {
            $hasName = trim((string) ($row['fullName'] ?? '')) !== '';
            $hasHome = trim((string) ($row['address'] ?? '')) !== '';

            return ($hasName === true ? 'the name' : 'no name') . ' and ' . ($hasHome === true ? 'a home address' : 'no home address');
        };

        // 1. The row an earlier run left, if any. Locked, so two runs cannot
        //    both decide there is no row and both write one. Its name and
        //    address are read too, only so step 4 can say what it held.
        $existing = $one(
            'SELECT `keptDonorID`, `scope`, `lastGiftDate`, `clearedAt`, `fullName`, `address` FROM `tblGivingKeptDonors` '
            . 'WHERE `siteID` = ? AND `donorID` = ? FOR UPDATE',
            'ii',
            [$siteId, $userId]
        );

        // 1b. The account, as it is now. "Already emptied" is deliberately
        //     WIDER here than emptiedAccountSql(): either the made-up name or
        //     the made-up address is enough, because the mistakes to avoid
        //     at this point are writing "[Deleted User]" over a real name and
        //     re-deciding what an already-erased donor's record keeps.
        //     (Read BEFORE the cleared-row question below since #941, because
        //     the answer to that question depends on it.)
        $account = $one('SELECT fullName, emailAddress, displayAddress FROM tblUsers WHERE userID = ?', 'i', [$userId]);
        $emptiedAlready = self::accountEmptiedForGiving($account);

        // 1c. 🧹 A KEPT ROW THAT HAS ALREADY BEEN CLEARED (#941). Two cases,
        //     told apart by the account, and they need opposite answers.
        //
        //     WHAT WAS WRONG. This step used to return at once for ANY cleared
        //     row, writing "Nothing was changed". A row is cleared beside a
        //     LIVE account by step 4 below: a run that stopped before the
        //     account was emptied is run again, nothing needs the name any
        //     more (the organisation narrowed its rule, say), so the name goes
        //     and every gift loses its donor - and the run then stops again.
        //     The person is still a member and may go on giving. On the next
        //     run the early return left every gift recorded since carrying
        //     their account number, with no kept row to say why and nothing
        //     that would ever clear it, and the request then closed as
        //     COMPLETED. Measured by the independent check of #703 round 9:
        //     a giver kept 4 gifts naming them after a completed request.
        //     Section 23 of tools/gdpr-eraser-selftest.php reaches it with the
        //     real code - two stopped runs and a changed rule - and no
        //     hand-written state.
        //
        //     (a) BESIDE A LIVE ACCOUNT the row is worked out AGAIN FROM THE
        //         START, as a first run would, and if anything must be kept it
        //         is kept on the same row (the database allows one row per
        //         organisation and donor), its clearing undone. Chosen, and
        //         not "take the name off everything", for three reasons:
        //           - this method's own rule, in keepGivingRecords(): when an
        //             earlier run stopped BEFORE the account was emptied, "this
        //             run is the erasure", and today's rule sorts the gifts as
        //             on a first run. A cleared row beside a live account is
        //             exactly what such a run leaves;
        //           - the clearing was about the records held THEN. A gift
        //             made since, under a tax declaration made since, is tax
        //             evidence the organisation must keep for a statutory
        //             period, and taking the donor off it cannot be undone -
        //             the direction D-032 calls dangerous;
        //           - the erasure keeps what a record must keep and nothing
        //             else, which is the shape of D-016 (and of D-111 for a
        //             safeguarding record); here the record is a tax claim.
        //         Everything NOT kept loses the donor in this run, and what is
        //         kept is cleared by the retention job at its keep-until date,
        //         as for any other erased donor - so a completed request no
        //         longer leaves a gift naming them with nothing to clear it.
        //
        //     (b) BESIDE AN EMPTIED ACCOUNT the row stays cleared, and no name
        //         is written again: the account names nobody, so there is no
        //         name to keep ("never a made-up name over a real one"). The
        //         clearing that emptied this row (clearKeptGivingIdentity(),
        //         the only thing that clears beside an emptied account - step 4
        //         never does, see keepsNothing()) took the donor off every gift
        //         there at that moment. A gift that still carries the number
        //         now was recorded against the emptied account since; nothing
        //         keeps it, so it loses the donor here. (The portal's own gift
        //         form matches a donor by an active membership, which the
        //         erasure deletes, so none is expected - read, not measured -
        //         but a completed request must not depend on that.)
        //
        //     A TAX DECLARATION recorded against the emptied account since is
        //     the same case (#970, item 3): the clearing emptied the address,
        //     postcode, network address, signature and notes on every
        //     declaration there at that moment, and one written since kept
        //     them, with nothing keeping it. Its personal details are emptied
        //     here exactly as clearKeptGivingIdentity() empties them (the same
        //     five columns); `donorID` stays, because the database does not
        //     allow it to be empty there. A declaration already emptied is
        //     matched too and changes nothing. THIS IS A SAFEGUARD FOR A STATE
        //     THE PORTAL IS NOT KNOWN TO PRODUCE: the one writer of a
        //     declaration, `_apps/giving/gad-save.php`, records it for the
        //     member who is signed in, and an emptied account cannot sign in.
        //     A declaration against an emptied account would have to come
        //     from somewhere else (an import, a restore, a hand edit); a
        //     completed request must not depend on none ever doing so.
        //
        //     NOT CHANGED: the statement records beside a cleared row in case
        //     (b). Their mailed-to address and file were emptied by the same
        //     clearing, and `donorID` cannot be emptied on them.
        $reopenKeptDonorId = null;
        if ($existing !== null && $existing['clearedAt'] !== null) {
            if ($emptiedAlready === true) {
                self::$unkeptGiftDates[$siteId] = null;
                $stmt = $db->prepare('UPDATE `tblGivingEntry` SET `donorID` = NULL, `donorName` = NULL WHERE `siteID` = ? AND `donorID` = ?');
                if ($stmt === false) {
                    throw new \RuntimeException((string) $db->error);
                }
                $stmt->bind_param('ii', $siteId, $userId);
                $stmt->execute();
                $strays = (int) $stmt->affected_rows;
                $stmt->close();
                // #970 item 3: a declaration written since keeps its address
                // otherwise. Only rows still holding something are changed,
                // so the count is the declarations that really lost details.
                $stmt = $db->prepare(
                    'UPDATE `tblGiftAidDeclaration` SET `address` = NULL, `postcode` = NULL, `acceptedIP` = NULL, `signaturePath` = NULL, `notes` = NULL '
                    . 'WHERE `siteID` = ? AND `donorID` = ? AND (`address` IS NOT NULL OR `postcode` IS NOT NULL OR `acceptedIP` IS NOT NULL '
                    . 'OR `signaturePath` IS NOT NULL OR `notes` IS NOT NULL)'
                );
                if ($stmt === false) {
                    throw new \RuntimeException((string) $db->error);
                }
                $stmt->bind_param('ii', $siteId, $userId);
                $stmt->execute();
                $strayDeclarations = (int) $stmt->affected_rows;
                $stmt->close();
                $changedHere = $strays > 0 || $strayDeclarations > 0;
                self::logAudit(
                    $db,
                    $requestId,
                    $changedHere === true ? 'anonymise' : 'retain',
                    'GivingRecords',
                    $where,
                    'Giving records at ' . $where . ' were already dealt with by an earlier run, and the name and address '
                    . 'kept then have since been cleared. '
                    . ($changedHere === false
                        ? 'Nothing was changed.'
                        : ($strays === 0 ? '' : $plural($strays, 'gift', 'gifts') . ' recorded against the emptied account since then '
                            . ($strays === 1 ? 'keeps' : 'keep') . ' the amount, date and method and no longer '
                            . ($strays === 1 ? 'names' : 'name') . ' the donor. ')
                        . ($strayDeclarations === 0 ? '' : $plural($strayDeclarations, 'tax declaration', 'tax declarations')
                            . ' recorded against it since then ' . ($strayDeclarations === 1 ? 'has' : 'have') . ' had the home address, '
                            . 'network address, signature and notes emptied; ' . ($strayDeclarations === 1 ? 'it keeps' : 'they keep')
                            . ' the account number, which the database does not allow to be empty there. ')
                        . 'Nothing there keeps the donor\'s name any more.')
                );

                return ['changed' => $changedHere, 'due' => null];
            }
            // (a): a first run, except that the row is re-used.
            $reopenKeptDonorId = (int) $existing['keptDonorID'];
            $existing          = null;
        }
        $earlierRun = $existing !== null;

        // 🛑 AN EARLIER RUN KEPT A NAME HERE, AND THE ACCOUNT IS ALREADY
        //    EMPTIED. The walk empties the account about half way through a
        //    run, so a run that stops after that leaves exactly this. The
        //    donor IS erased; the kept row is the only copy of their name,
        //    and what it keeps was decided on the day the account was
        //    emptied. So this run:
        //      - sorts the gifts (and the envelopes) by the WIDER of the rule
        //        stored on the kept row and today's setting: if either says
        //        "every gift", every gift is kept. Never by a narrower rule
        //        than either;
        //      - never changes that stored rule;
        //      - never takes the "nothing to keep" branch below. If nothing
        //        is linked any more the row is left for the retention job,
        //        which clears it only under its guard (no hold, a confirmed
        //        figure, the date passed).
        //    WHAT WAS WRONG (found by the narrow check of 12 October 2026):
        //    the first version of "work the row out again" sorted by today's
        //    setting in every case. An organisation that kept every gift,
        //    with a hold on, had a donor's run stop after the account was
        //    emptied; "which gifts" was then narrowed; and running the
        //    request again emptied the kept name at once, hold or no hold.
        //    The first fix then sorted by the STORED rule alone, which was
        //    the same fault the other way round: stored "tax gifts only",
        //    widened to "every gift", and a gift matched to the erased donor
        //    afterwards lost its donor on the later run, though the same gift
        //    kept it for a donor whose erasure had finished (found by the
        //    re-check of 12 October 2026). A donor taken off a gift cannot
        //    be put back, so the wider rule wins.
        //    When the account is NOT yet emptied, today's rule is the right
        //    one: this run is the erasure, as a first run would be.
        $keptAlready = $earlierRun === true && $emptiedAlready === true;

        // 2. Which gifts keep the name, and the last of them. The same piece
        //    of SQL decides here and in the update further down.
        //    `$scope` is the rule that SORTS. Beside an emptied account it is
        //    the wider of the two (1b); it is only ever WRITTEN to the row
        //    when the account is not yet emptied, where it is today's.
        //    #703 round 8: worked out by sortingScope(), which givingOutlook()
        //    asks too, so what My data says will happen to a member's gifts
        //    and what this step does cannot disagree.
        $scope = self::sortingScope((string) $rule['scope'], $existing, $emptiedAlready);
        if ($scope === GivingRetention::SCOPE_ALL) {
            // For the envelope step that follows all the organisations.
            self::$everyGiftSites[] = $siteId;
        }
        $kept  = GivingRetention::keptGiftSql($scope, 'e');
        // #703 round 9: the facts are read by givingFactsAt(), which
        // givingOutlook() (what My data shows) asks too - one reading, not two.
        $facts        = self::givingFactsAt($db, $siteId, $userId, $scope);
        $gifts        = $facts['gifts'];
        $declarations = $facts['declarations'];
        $statements   = $facts['statements'];
        $envelopes    = $facts['envelopes'];

        $keptGifts        = (int) $gifts['kept'];
        $otherGifts       = (int) $gifts['total'] - $keptGifts;
        $declarationCount = (int) $declarations['n'];
        $statementCount   = (int) $statements['n'];
        $envelopeCount    = (int) $envelopes['n'];
        $scopeWords       = $scope === GivingRetention::SCOPE_ALL
            ? 'this organisation keeps the donor\'s name on every gift'
            // #939 / D-167: the words come from GivingRetention, the one place that
            // says what covers a gift, and say "receipt" only for an organisation
            // that has said it issues them. The keep rule itself is unchanged.
            : 'this organisation keeps the donor\'s name only on ' . GivingRetention::receiptedGiftWords($rule['issuesReceipts'] === true);

        // The dates of the gifts about to lose their donor, for the
        // statement-file step later in this run: a statement the donor made
        // for themselves is kept only when none of these falls inside it. On
        // a later run the gifts the EARLIER run took the donor off cannot be
        // listed any more, so "not known" is recorded instead. The same is
        // true beside a row an earlier run kept and then cleared (#941, 1c):
        // that run took the donor off gifts this one cannot list.
        if ($earlierRun === true || $reopenKeptDonorId !== null) {
            self::$unkeptGiftDates[$siteId] = null;
        } else {
            $dates = [];
            $stmt  = $db->prepare('SELECT DISTINCT e.donatedAt FROM tblGivingEntry e WHERE e.siteID = ? AND e.donorID = ? AND NOT ' . $kept);
            if ($stmt === false) {
                throw new \RuntimeException((string) $db->error);
            }
            $stmt->bind_param('ii', $siteId, $userId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_row()) {
                $dates[] = (string) $row[0];
            }
            $stmt->close();
            self::$unkeptGiftDates[$siteId] = $dates;
        }

        // 3. Every gift that is NOT kept loses the donor at once.
        $stmt = $db->prepare(
            'UPDATE tblGivingEntry e SET e.donorID = NULL, e.donorName = NULL WHERE e.siteID = ? AND e.donorID = ? AND NOT ' . $kept
        );
        if ($stmt === false) {
            throw new \RuntimeException((string) $db->error);
        }
        $stmt->bind_param('ii', $siteId, $userId);
        $stmt->execute();
        $emptied = (int) $stmt->affected_rows;
        $stmt->close();
        if ($emptied !== $otherGifts) {
            // The count and the update use one rule, so they can only differ
            // if a gift was recorded between the two. Stop and undo, rather
            // than write a line that does not match what was done.
            throw new \RuntimeException('the gifts at ' . $where . ' changed while they were being sorted (' . $otherGifts
                . ' counted, ' . $emptied . ' changed); nothing was kept or changed there');
        }
        $otherWords = $otherGifts === 0
            ? 'No other gift of theirs is held there.'
            : $plural($otherGifts, 'other gift keeps', 'other gifts keep') . ' the amount, date and method and no longer '
                . ($otherGifts === 1 ? 'names' : 'name') . ' the donor.';

        // 4. Nothing to keep. (Never for a record already kept beside an
        //    emptied account: see 1b.)
        if (self::keepsNothing($facts, $keptAlready) === true) {
            if ($earlierRun === true) {
                // An earlier run kept a name here and nothing needs it any
                // more. The name and address go; the row stays as the record.
                $stmt = $db->prepare(
                    'UPDATE tblGivingKeptDonors SET fullName = NULL, address = NULL, postcode = NULL, keptGiftCount = 0, '
                    . 'clearedAt = UTC_TIMESTAMP() WHERE keptDonorID = ?'
                );
                if ($stmt === false) {
                    throw new \RuntimeException((string) $db->error);
                }
                $keptDonorId = (int) $existing['keptDonorID'];
                $stmt->bind_param('i', $keptDonorId);
                $stmt->execute();
                $stmt->close();
            }
            self::logAudit(
                $db,
                $requestId,
                'anonymise',
                'GivingRecords',
                $where,
                'Giving records at ' . $where . ': nothing has to be kept with the donor\'s name. '
                . $plural($emptied, 'gift keeps', 'gifts keep') . ' the amount, date and method and no longer '
                . ($emptied === 1 ? 'names' : 'name') . ' the donor. Why: ' . $scopeWords . ', and this donor has none of those there.'
                // #941 check round 3: said what the earlier row HELD, read at
                // step 1 inside this transaction, before the update above
                // empties it. It used to say "a name and address" whatever the
                // row held (measured: printed over a row with no address).
                . ($earlierRun === true ? ' The record an earlier run kept here held ' . $holds($existing)
                    . '; nothing needs it any more, so it was emptied.' : '')
                // #941: the row stays cleared; nothing is written to it. What
                // the cleared row once held cannot be read any more, so the
                // sentence does not say.
                . ($reopenKeptDonorId !== null ? ' An earlier run had kept a record here and later emptied it, while the '
                    . 'account still named the person; nothing needs one now either, so nothing was kept again.' : '')
            );

            return ['changed' => $emptied > 0 || $earlierRun === true, 'due' => null];
        }

        // 5. The date everything is counted from: the last kept gift (or the
        //    service date of a kept envelope in an open count, if later), or,
        //    with neither, the newest statement or declaration. On a later
        //    run it is never moved EARLIER than the date already recorded.
        ['date' => $lastGift, 'from' => $from] = self::keptCountedFrom($facts, $earlierRun === true ? $existing : null);

        // 6. The name and home address, as they are now (the account was
        //    read at 1b).
        $name     = $emptiedAlready === true ? null : (string) $account['fullName'];
        $declared = $one(
            // `REGEXP '[^[:space:]]'`: an address with something in it that
            // is not white space. It was `address <> ''`, which a tab or a
            // line break alone passes - then blankIsNone() below made it NULL
            // and the account's address was never tried (#941 check round 3).
            "SELECT `address`, `postcode` FROM `tblGiftAidDeclaration` WHERE `siteID` = ? AND `donorID` = ? "
            . "AND `address` REGEXP '[^[:space:]]' "
            . 'ORDER BY `validFrom` DESC, `declarationID` DESC LIMIT 1',
            'ii',
            [$siteId, $userId]
        );
        $address  = $declared !== null ? (string) $declared['address'] : ($emptiedAlready === true ? null : ($account['displayAddress'] ?? null));
        $postcode = $declared !== null && $declared['postcode'] !== null ? (string) $declared['postcode'] : null;
        // 🕳️ AN EMPTY VALUE IS NO VALUE, AND IS STORED AS NULL (#941 check
        //    round 2). The account's `displayAddress` is written as '' whenever
        //    a member saves their directory entry with the address box blank,
        //    so '' reached this row as an "address" that holds nothing. NULL is
        //    what "nothing kept" means everywhere else on this row (the
        //    clearing writes NULL), so a blank is stored as NULL, and anything
        //    that reads the row then needs only one test. Whitespace counts as
        //    blank too. The audit line below reads the row back rather than
        //    trusting these variables, so it treats '' and NULL alike as well,
        //    for a row an older version wrote.
        $blankIsNone = static fn (?string $v): ?string => ($v === null || trim($v) === '') ? null : $v;
        $name        = $blankIsNone($name);
        $address     = $blankIsNone($address);
        $postcode    = $blankIsNone($postcode);

        if ($reopenKeptDonorId !== null) {
            // #941 (1c, case a): the row an earlier run kept and then cleared,
            // brought back into use by THIS request, which is the one erasing
            // the person. Written as a first run writes a new row: this run's
            // name, address, rule, date and count, its own request number (the
            // clearing line went on the earlier request's trail, and the line
            // written when this name is cleared must go on this one's), and a
            // new `createdAt`, because this erasure made this record. Emptying
            // `clearedAt` is what puts the row back in front of the retention
            // job, which is the only thing that will ever clear it.
            $keptDonorId = $reopenKeptDonorId;
            $stmt = $db->prepare(
                'UPDATE `tblGivingKeptDonors` SET `erasureRequestID` = ?, `fullName` = ?, `address` = ?, `postcode` = ?, `scope` = ?, '
                . '`lastGiftDate` = ?, `keptGiftCount` = ?, `createdAt` = UTC_TIMESTAMP(), `clearedAt` = NULL WHERE `keptDonorID` = ?'
            );
            if ($stmt === false) {
                throw new \RuntimeException((string) $db->error);
            }
            $stmt->bind_param('isssssii', $requestId, $name, $address, $postcode, $scope, $lastGift, $keptGifts, $keptDonorId);
            $stmt->execute();
            $stmt->close();
        } elseif ($earlierRun === false) {
            $stmt = $db->prepare(
                'INSERT INTO tblGivingKeptDonors (siteID, donorID, erasureRequestID, fullName, address, postcode, scope, lastGiftDate, keptGiftCount, createdAt) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())'
            );
            if ($stmt === false) {
                throw new \RuntimeException((string) $db->error);
            }
            $stmt->bind_param('iiisssssi', $siteId, $userId, $requestId, $name, $address, $postcode, $scope, $lastGift, $keptGifts);
            $stmt->execute();
            $keptDonorId = (int) $stmt->insert_id;
            $stmt->close();
        } else {
            // 🛑 NEVER a made-up name over a real one. When the account has
            //    already been emptied, the three columns that hold the
            //    donor's details are not in the statement at all.
            $keptDonorId = (int) $existing['keptDonorID'];
            if ($emptiedAlready === true) {
                // Nor is the stored rule: "which gifts kept the name on the
                // day" must stay what it was on the day.
                $stmt = $db->prepare('UPDATE tblGivingKeptDonors SET lastGiftDate = ?, keptGiftCount = ? WHERE keptDonorID = ?');
                if ($stmt === false) {
                    throw new \RuntimeException((string) $db->error);
                }
                $stmt->bind_param('sii', $lastGift, $keptGifts, $keptDonorId);
            } else {
                // The earlier run stopped before the account was emptied.
                // THIS request is the one
                // that is erasing the person now, so the row is tied to it:
                // the line written when the name is cleared goes on the trail
                // of the request that really did the erasing. (The earlier
                // one may be a different request, since cancelled, or gone.)
                $stmt = $db->prepare(
                    'UPDATE tblGivingKeptDonors SET erasureRequestID = ?, fullName = ?, address = ?, postcode = ?, scope = ?, '
                    . 'lastGiftDate = ?, keptGiftCount = ? WHERE keptDonorID = ?'
                );
                if ($stmt === false) {
                    throw new \RuntimeException((string) $db->error);
                }
                $stmt->bind_param('isssssii', $requestId, $name, $address, $postcode, $scope, $lastGift, $keptGifts, $keptDonorId);
            }
            $stmt->execute();
            $stmt->close();
        }

        // 7. The line. Dates in words; never the donor's name.
        $state = GivingRetention::stateFor($rule, $lastGift);
        $what  = [];
        if ($keptGifts > 0) {
            $what[] = $plural($keptGifts, 'gift', 'gifts');
        }
        if ($declarationCount > 0) {
            $what[] = $plural($declarationCount, 'tax declaration', 'tax declarations');
        }
        if ($statementCount > 0) {
            $what[] = $plural($statementCount, 'giving statement', 'giving statements');
        }
        if ($envelopeCount > 0) {
            $what[] = $plural($envelopeCount, 'envelope in a count that is not yet closed', 'envelopes in a count that is not yet closed');
        }
        $total = $keptGifts + $declarationCount + $statementCount + $envelopeCount;
        $list  = $what === [] ? '' : (count($what) > 1 ? implode(', ', array_slice($what, 0, -1)) . ' and ' . end($what) : $what[0]);

        $line = $earlierRun === true
            ? 'Giving records at ' . $where . ' were already dealt with by an earlier run, and were worked out again by this one. '
            : 'Giving records at ' . $where . ': ';
        if ($what === []) {
            // Only reachable for a record already kept beside an emptied
            // account (1b): everything else with nothing to keep left at 4.
            $line .= 'Nothing there now keeps this donor\'s name. What the earlier run kept is left '
                . 'in place all the same: only the retention job removes it, '
                . ($state['state'] === 'unreadable'
                    ? 'and THE KEEP-UNTIL DATE COULD NOT BE WORKED OUT from this organisation\'s settings, so nothing will be '
                        . 'cleared until that is put right.'
                    : 'after ' . GivingRetention::dateInWords($state['keepUntil']) . '.');
        } elseif ($state['state'] === 'unreadable') {
            $line .= ucfirst($list) . ' ' . ($total === 1 ? 'keeps' : 'keep')
                . ' the donor\'s details on this record. THE KEEP-UNTIL DATE COULD NOT BE WORKED OUT from this '
                . 'organisation\'s settings, so nothing will be cleared until that is put right.';
        } else {
            $line .= ($earlierRun === true ? ucfirst($list) : $list) . ' ' . ($total === 1 ? 'keeps' : 'keep')
                . ' the donor\'s details on this record until ' . GivingRetention::dateInWords($state['keepUntil'])
                . '. After that date the retention job removes them.';
        }
        $line .= ' ' . $otherWords . ' Why these: ' . $scopeWords . '.';
        if ($keptAlready === true && $scope !== (string) $rule['scope']) {
            $line .= ' (That is the rule that was in force when the name was kept. The organisation has changed its '
                . 'setting since, which does not change what an already-erased donor\'s record keeps.)';
        } elseif ($keptAlready === true && $scope !== (string) $existing['scope']) {
            $line .= ' (The name was first kept under the narrower rule. The organisation keeps the name on every gift '
                . 'now, and for an already-erased donor the wider of the two is used. The rule recorded with the name '
                . 'is not changed.)';
        }
        if ($state['state'] !== 'unreadable') {
            $years = (int) $rule['years'];
            $line .= ' How the date was worked out: ' . $from . '; '
                . ($state['usedFallback'] === true
                    ? 'no financial year end is set, so one year after that was used (' . GivingRetention::dateInWords($state['countedFrom'])
                        . '), which may keep the record up to a year longer than needed'
                    : 'financial year ends ' . GivingRetention::yearEndInWords((string) $rule['yearEnd'])
                        . ' (' . GivingRetention::dateInWords($state['countedFrom']) . ')')
                . '; plus ' . $years . ' ' . ($years === 1 ? 'year' : 'years') . '.';
        }
        $line .= ' ' . GivingRetention::figureSentence($rule);
        if ($rule['hold'] !== false) {
            $line .= ' A hold is switched on (an audit or enquiry is open), so nothing will be cleared until it is switched off.';
        }
        // 🗣️ WHAT WAS KEPT, READ BACK FROM THE ROW AS STORED (#941 check rounds
        //    1 and 2). These sentences used to say where the name and address
        //    CAME FROM, and that went wrong two rounds running: first "both read
        //    from the account" when the address was the declaration's; then
        //    "the home address from the account" over an account address of ''
        //    (stored as an empty address), and "none is held" when one WAS held
        //    - at another organisation. Each was a branch reasoning about the
        //    inputs. So the line no longer says where anything came from: it
        //    says what the row now HOLDS, read back after the write, '' and
        //    NULL alike counting as nothing. It cannot disagree with the row,
        //    and it never names the donor or prints the address.
        if ($reopenKeptDonorId !== null) {
            $line .= ' An earlier run had kept a record here and later emptied it, while the account still named '
                . 'the person; that run then stopped before the account was emptied. Its clearing was about the records held '
                . 'then, so this run worked them out again from the start, as a first run does, for what has to be kept now.';
        } elseif ($earlierRun === true) {
            $line .= $emptiedAlready === true
                ? ' The account had already been emptied, so what the earlier run kept was left as it is: nothing was overwritten.'
                : ' The earlier run stopped before the account was emptied, so what is kept was worked out again from the '
                    . 'account and the records as they are now.';
        } elseif ($emptiedAlready === true) {
            $line .= ' This account had ALREADY been emptied before this run, so no name could be recorded.';
        }
        $stored = $one('SELECT `fullName`, `address` FROM `tblGivingKeptDonors` WHERE `keptDonorID` = ?', 'i', [$keptDonorId]);
        $line  .= ' Kept on this record: ' . $holds($stored) . '.';

        self::logAudit($db, $requestId, 'retain', 'GivingRecords', $where, $line);

        return ['changed' => $emptied > 0, 'due' => $state['state'] === 'due' ? $keptDonorId : null];
    }

    /**
     * ✉️ Take the giver off the person's counted envelopes, except the ones
     *    whose gift will be a kept gift. One audit line. Runs inside the
     *    transaction keepGivingRecords() opened, after every organisation's
     *    kept row has been written.
     *
     * An envelope is the counting sheet, not the financial record: the
     * gift-log line made from it when the count is CLOSED is that
     * (giving/count/close.php, which copies the envelope's giver onto the
     * gift). So:
     *
     *   - an envelope in a CLOSED count loses its giver. Its gift is already
     *     in the gift log, where it was sorted like any other gift;
     *   - an envelope in a count that is NOT yet closed loses its giver too,
     *     UNLESS the gift it will become is one that keeps the donor's name:
     *     that organisation is keeping this donor's name, and it keeps every
     *     gift, or a tax declaration or statement of the donor's covers the
     *     count's service date. Then the giver stays, so that closing the
     *     count makes a gift the tax claim can still match.
     *
     * A kept envelope's giver is taken off later, with everything else, by
     * clearKeptGivingIdentity(); and its service date counts as a gift date
     * when the keep-until date is worked out
     * (Portal\Core\GivingRetention::stateOfKeptRow()).
     *
     * What this cannot do: an envelope that names the person only by a typed
     * name, with no account number, cannot be found.
     *
     * @return bool Whether any envelope lost its giver.
     */
    private static function unnameCountEnvelopes(\mysqli $db, int $requestId, int $userId): bool
    {
        // FIXED TEXT: the same question the gift-sorting asks, put to the
        // envelope's organisation, giver and service date.
        //
        // "Every gift" is true of an organisation when the rule stored on
        // the kept row says so, OR when this run sorted that organisation's
        // gifts by "every gift" (today's rule, or the wider of the two
        // beside an emptied account: keepGivingRecordsAtSite(), 1b). The
        // numbers in the list are organisation numbers read from the
        // database by this run, never anything typed.
        $everyGiftHere = self::$everyGiftSites === []
            ? ''
            : ' OR cs.siteID IN (' . implode(', ', array_map('intval', self::$everyGiftSites)) . ')';
        $keptEnvelope = "(cs.countSessionID IS NOT NULL AND cs.status <> 'closed' AND k.keptDonorID IS NOT NULL AND (k.scope = '"
            . GivingRetention::SCOPE_ALL . "'" . $everyGiftHere . ' OR '
            . GivingRetention::keptWhenSql(GivingRetention::SCOPE_RECEIPTED, 'cs.siteID', 'ce.giverID', 'cs.serviceDate') . '))';
        $joins = 'tblCountEnvelopes ce '
            . 'LEFT JOIN tblCountSessions cs ON cs.countSessionID = ce.countSessionID '
            . 'LEFT JOIN tblGivingKeptDonors k ON k.siteID = cs.siteID AND k.donorID = ce.giverID AND k.clearedAt IS NULL ';

        $kept = 0;
        $stmt = $db->prepare('SELECT COUNT(*) FROM ' . $joins . 'WHERE ce.giverID = ? AND ' . $keptEnvelope);
        if ($stmt === false) {
            throw new \RuntimeException((string) $db->error);
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $stmt->bind_result($kept);
        $stmt->fetch();
        $stmt->close();

        $stmt = $db->prepare('UPDATE ' . $joins . 'SET ce.giverID = NULL, ce.giverName = NULL WHERE ce.giverID = ? AND NOT ' . $keptEnvelope);
        if ($stmt === false) {
            throw new \RuntimeException((string) $db->error);
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $unnamed = (int) $stmt->affected_rows;
        $stmt->close();

        $keptWords = (int) $kept . ' envelope(s) in a count that is not yet closed keep the giver, because the gift made from each '
            . 'when the count is closed is one that keeps the donor\'s name; the retention job takes the giver off with the rest';
        if ($unnamed > 0) {
            self::logAudit($db, $requestId, 'anonymise', 'CountEnvelopes', $unnamed . ' rows',
                'counted envelopes no longer name the giver; each keeps its amount' . ((int) $kept > 0 ? '. ' . $keptWords : ''));
        } elseif ((int) $kept > 0) {
            self::logAudit($db, $requestId, 'retain', 'CountEnvelopes', (int) $kept . ' rows', $keptWords);
        } else {
            self::logAudit($db, $requestId, 'none', 'CountEnvelopes', null, 'no counted envelope names this person');
        }

        return $unnamed > 0;
    }

    /**
     * One record that was already past its keep-until date at erasure, as a
     * step of the run. clearKeptGivingIdentity() writes its own line when it
     * clears. When it cannot (a kept file would not delete), that is a FAILED
     * step, written down here, so the request is not closed and the next run
     * tries again. Any other answer (a hold switched on a moment ago, say)
     * simply leaves the record for the retention job.
     *
     * @return string One of the STEP_ constants.
     */
    private static function clearGivingRecordDueAtErasure(\mysqli $db, int $requestId, int $keptDonorId): string
    {
        $answer = self::clearKeptGivingIdentity($keptDonorId);
        if ($answer === 'cleared') {
            return self::STEP_CHANGED;
        }
        if ($answer !== 'failed') {
            return self::STEP_UNCHANGED;
        }

        return self::asOneStep($db, static function () use ($db, $requestId): string {
            self::logAudit($db, $requestId, 'failed', 'GivingRecords', null,
                'a giving record that was already past its keep-until date could not be cleared (the reason is in the '
                . 'server\'s error log). Nothing of it was changed; running the request again tries once more.');

            return self::STEP_FAILED;
        });
    }

    /**
     * ⏳ Remove a donor's name, address and link from the giving records one
     *    organisation was keeping, because the keep-until date has passed.
     *
     * Called by the retention job (web/_apps/cron/_retention-sweep.php), and
     * at the end of an erasure run, by clearGivingRecordDueAtErasure(), for a
     * record already past its date.
     *
     * 🛑 THE GUARD IS IN HERE, NOT IN THE CALLERS. Nothing is cleared unless
     *    Portal\Core\GivingRetention::stateOfKeptRow() answers "due", which
     *    needs all FOUR: the donor's account has really been emptied; no
     *    hold; a number of years an administrator has confirmed; and a
     *    keep-until date that has passed at the LAST place on Earth to reach
     *    a date (not merely where the organisation is: see
     *    GivingRetention::timezoneOfSite(), #604), counted
     *    from the LATER of the date on the kept row and the newest gift still
     *    linked to the donor. A caller cannot clear early by forgetting a
     *    test, because there is no test for it to forget.
     *
     *    The first of the four was missing until the independent check of
     *    12 October 2026: a kept row is written near the start of an erasure
     *    and the account is emptied about half way through it, and a run
     *    that stopped in between left a kept row beside a live member, which
     *    this routine would then have cleared, gifts and declaration
     *    included.
     *
     * 🔒 THE DECISION IS MADE INSIDE THE TRANSACTION, WITH THE ROWS LOCKED.
     *    It used to be made before the transaction began, and the files
     *    were deleted before it too. A gift recorded for the donor in that
     *    gap lost its donor, and the name was cleared, although the gift
     *    made the record no longer due (found by the narrow check of 12
     *    October 2026, with a second connection holding the gap open). Now
     *    the kept row and the donor's gifts at that organisation are locked
     *    first, the rule and the state are read again, and nothing is
     *    deleted or changed unless the answer is still "due".
     *
     * What goes, together:
     *   - the kept statement PDFs for that donor at that organisation;
     *   - the account number and any typed name on their gifts there;
     *   - the giver on any counted envelope of theirs there;
     *   - the address, postcode, signature, sender address and notes on
     *     their tax declarations there;
     *   - the file path on their statement records there;
     *   - the name, address and postcode on the kept row, which is stamped
     *     with the moment and stays as the record that this happened.
     * NO ROW IS DELETED, and no amount, date or method changes.
     *
     * The line is added to the ORIGINAL erasure request's audit trail, so one
     * report tells the whole story of that person's erasure.
     *
     * THE FILES GO FIRST, the rows second, both after the decision. A file
     * cannot be un-deleted, so the order is chosen for the failure it leaves
     * behind: if the rows then
     * cannot be changed, files that were due anyway are gone and the next run
     * finishes the job. The other order could leave the rows saying
     * "cleared" with a PDF naming the donor still on disk, and nothing would
     * ever look at it again. A file that cannot be deleted stops this record
     * being cleared at all; the next run tries again.
     *
     * What this cannot do:
     *   - Empty `donorID` on a declaration or a statement record. The
     *     database does not allow it there. The account it points at names
     *     nobody, and the line says so.
     *   - Bring a name back.
     *   - Notice a hold switched on, or a figure un-confirmed, in the
     *     instant after the rule is read again: the settings are not locked.
     *   - Hold a new gift back on a database server set to "read committed".
     *     The lock on the gap a new gift would go into exists at MySQL's
     *     default setting ("repeatable read"), which is what the portal
     *     runs on.
     *   - Lock the counted envelopes. A count being closed makes a gift,
     *     and that gift is held back by the lock on the gifts.
     *   - Tell the organisation that owns the records, when the erasure
     *     request was filed at a different organisation: the line is on that
     *     request's trail. The job also writes one activity-log line per
     *     organisation for that reason.
     *
     * @param int         $keptDonorId The row of `tblGivingKeptDonors`.
     * @param string|null $today       `YYYY-MM-DD`. Null means today's date at the last place on Earth to reach it. For tests.
     *
     * @return string 'cleared', or why not: 'not-erased' (the account has not
     *   been emptied: no run of the erasure got that far), 'on-hold', 'not-confirmed',
     *   'not-due', 'unreadable' (the date could not be worked out),
     *   'already-cleared', 'gone' (no such row), or 'failed' (a file or a
     *   write failed; the reason is in the error log and nothing was cleared
     *   in the database).
     */
    public static function clearKeptGivingIdentity(int $keptDonorId, ?string $today = null): string
    {
        $db = App::db();

        try {
            $stmt = $db->prepare('SELECT siteID, donorID, erasureRequestID, lastGiftDate, clearedAt FROM tblGivingKeptDonors WHERE keptDonorID = ?');
            if ($stmt === false) {
                throw new \RuntimeException((string) $db->error);
            }
            $stmt->bind_param('i', $keptDonorId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        } catch (\Throwable $e) {
            error_log('[WebMS-Intra] GdprEraser: kept giving record #' . $keptDonorId . ' could not be read: ' . $e->getMessage());

            return 'failed';
        }
        if ($row === null) {
            return 'gone';
        }
        if ($row['clearedAt'] !== null) {
            return 'already-cleared';
        }

        $siteId  = (int) $row['siteID'];
        $donorId = (int) $row['donorID'];
        $rule    = GivingRetention::ruleForSite($siteId);
        $state   = GivingRetention::stateOfKeptRow($db, $rule, $siteId, $donorId, (string) $row['lastGiftDate'], $today);

        // A first look, with nothing locked. It only saves work: most
        // records are not due, and this answers for them at once. It is NOT
        // the decision. That is made again inside the transaction below.
        if ($state['state'] !== 'due') {
            return $state['state'];
        }

        try {
            return self::asOneStep($db, static function () use ($db, $keptDonorId, $siteId, $donorId, $today): string {
                // 🔒 Lock the kept row, then the donor's gifts at this
                //    organisation, and only THEN decide.
                $stmt = $db->prepare('SELECT erasureRequestID, lastGiftDate, clearedAt FROM tblGivingKeptDonors WHERE keptDonorID = ? FOR UPDATE');
                $stmt->bind_param('i', $keptDonorId);
                $stmt->execute();
                $now = $stmt->get_result()->fetch_assoc();
                $stmt->close();
                if ($now === null || $now['clearedAt'] !== null) {
                    return 'already-cleared';
                }
                // The lock covers the rows that are there AND the gap a new
                // gift for this donor would go into, so nobody can record one
                // between the decision below and the update that follows it.
                $stmt = $db->prepare('SELECT entryID FROM tblGivingEntry WHERE siteID = ? AND donorID = ? FOR UPDATE');
                $stmt->bind_param('ii', $siteId, $donorId);
                $stmt->execute();
                $stmt->get_result()->free();
                $stmt->close();

                // 🛑 THE GUARD. The rule and the state are read again, now
                //    that nothing can change under them.
                $rule  = GivingRetention::ruleForSite($siteId);
                $state = GivingRetention::stateOfKeptRow($db, $rule, $siteId, $donorId, (string) $now['lastGiftDate'], $today);
                if ($state['state'] !== 'due') {
                    return $state['state'];
                }

                // Never clear with nowhere to write that it was done.
                if ($now['erasureRequestID'] === null) {
                    error_log('[WebMS-Intra] GdprEraser: kept giving record #' . $keptDonorId . ' is due, but the erasure request it '
                        . 'belongs to no longer exists, so there is no audit trail to record the clearing on. Nothing was cleared.');

                    return 'failed';
                }
                $requestId = (int) $now['erasureRequestID'];

                // The files, only now that the decision is final.
                $gone = 0;
                foreach (self::statementFilesOf($donorId, $siteId) as $path) {
                    if (@unlink($path) === false) {
                        error_log('[WebMS-Intra] GdprEraser: kept giving record #' . $keptDonorId . ' is due, but a kept statement '
                            . 'file could not be deleted (' . basename($path) . '). Nothing was cleared; the next run tries again.');

                        return 'failed';
                    }
                    $gone++;
                }

                $count = static function (string $table) use ($db, $siteId, $donorId): int {
                    $n    = 0;
                    $stmt = $db->prepare('SELECT COUNT(*) FROM `' . $table . '` WHERE siteID = ? AND donorID = ?');
                    $stmt->bind_param('ii', $siteId, $donorId);
                    $stmt->execute();
                    $stmt->bind_result($n);
                    $stmt->fetch();
                    $stmt->close();

                    return (int) $n;
                };
                $gifts        = $count('tblGivingEntry');
                $declarations = $count('tblGiftAidDeclaration');

                foreach ([
                    'UPDATE tblGivingEntry SET donorID = NULL, donorName = NULL WHERE siteID = ? AND donorID = ?',
                    'UPDATE tblGiftAidDeclaration SET address = NULL, postcode = NULL, acceptedIP = NULL, signaturePath = NULL, '
                        . 'notes = NULL WHERE siteID = ? AND donorID = ?',
                    'UPDATE tblGivingStatementLog SET pdfPath = NULL, emailedTo = NULL WHERE siteID = ? AND donorID = ?',
                    // An envelope kept in a count that was still open at the
                    // erasure. Its gift, if the count has been closed since,
                    // is one of the gifts above.
                    'UPDATE tblCountEnvelopes ce INNER JOIN tblCountSessions cs ON cs.countSessionID = ce.countSessionID '
                        . 'SET ce.giverID = NULL, ce.giverName = NULL WHERE cs.siteID = ? AND ce.giverID = ?',
                ] as $sql) {
                    $stmt = $db->prepare($sql);
                    $stmt->bind_param('ii', $siteId, $donorId);
                    $stmt->execute();
                    $stmt->close();
                }
                $stmt = $db->prepare(
                    'UPDATE tblGivingKeptDonors SET fullName = NULL, address = NULL, postcode = NULL, clearedAt = UTC_TIMESTAMP() '
                    . 'WHERE keptDonorID = ? AND clearedAt IS NULL'
                );
                $stmt->bind_param('i', $keptDonorId);
                $stmt->execute();
                $stmt->close();

                $years = (int) $rule['years'];
                self::logAudit(
                    $db,
                    $requestId,
                    'anonymise',
                    'GivingRecords',
                    'organisation #' . $siteId,
                    'The keep-until date for this donor\'s giving records at organisation #' . $siteId . ' was '
                    . GivingRetention::dateInWords($state['keepUntil']) . ' and has passed. The name and address were removed from '
                    . $gifts . ' ' . ($gifts === 1 ? 'gift' : 'gifts') . ', ' . $declarations . ' tax '
                    . ($declarations === 1 ? 'declaration' : 'declarations') . ' and the record that held them, and '
                    . $gone . ' kept statement ' . ($gone === 1 ? 'file was' : 'files were') . ' deleted. Amounts, dates and '
                    . 'methods are kept, and no record was deleted. The tax declarations and statement records still carry '
                    . 'the account number, because the database does not allow it to be empty there; the account it '
                    // 🗣️ #703, D-113: it said "points at names nobody", untrue where the
                    //    person's name is kept beside the same number on a pastoral,
                    //    safeguarding or check-in record they made. This line is read in
                    //    the erasure report.
                    . 'points at has no name on it, though the number can still be matched back to the person through any '
                    . 'record that keeps their name beside it (D-113). Worked out from: last gift ' . GivingRetention::dateInWords((string) $state['countedFromGift']) . '; '
                    . ($state['usedFallback'] === true
                        ? 'no financial year end set, so one year after it was used'
                        : 'financial year ends ' . GivingRetention::yearEndInWords((string) $rule['yearEnd']))
                    . '; ' . $years . ' ' . ($years === 1 ? 'year' : 'years') . ', confirmed'
                    . ((string) $rule['confirmedOn'] !== '' ? ' on ' . GivingRetention::dateInWords((string) $rule['confirmedOn']) : '') . '.'
                );

                return 'cleared';
            });
        } catch (\Throwable $e) {
            error_log('[WebMS-Intra] GdprEraser: kept giving record #' . $keptDonorId . ' could not be cleared: ' . $e->getMessage());

            return 'failed';
        }
    }

    /**
     * 📄 Is one rendered statement PDF kept with the tax evidence?
     *
     * Only asked about a file at an organisation that IS keeping the donor's
     * name. See eraseGivingStatementFiles() for the rule and its reasons.
     *
     * @param string $scope    The rule that organisation applied: 'receipted' or 'all'.
     * @param string $fileName `statement-{donor}-{from}_{to}.pdf`.
     */
    private static function statementFileIsKept(\mysqli $db, int $siteId, int $donorId, string $scope, string $fileName): bool
    {
        // 🧹 RUBBLE IS NEVER TAX EVIDENCE, and this comes FIRST, before the
        //    scope test (#721, 3 November 2026).
        //
        //    An independent check found that the widened glob did its job — it
        //    FOUND the stray `…-12-31.pdf.part-a1b2c3d4e5f6` an interrupted run
        //    left — and then this method KEPT it. Two ways round:
        //
        //      - with the keep set to "every gift", the first line below
        //        answered "kept" for anything at all; and
        //      - with it set to "receipted gifts only", the `-4` chop for
        //        `.pdf` left the period as `2026-01-01_2026-12-31.pdf.part-…`,
        //        which does not parse, so the "a name that gives no period is
        //        kept" fallback applied — to a file that is not a statement.
        //
        //    Measured on the real method by reflection: the real statement was
        //    `kept=no` and the part file `kept=YES`. Worse, the step then
        //    COUNTED it and told the administrator it had been "kept with the
        //    donor's giving records as tax evidence" — a half-written file
        //    holding the donor's name, home address and every gift.
        //
        //    A file carrying `Pdf::PART_MARK` is a write that never finished.
        //    It is evidence of nothing and is always deleted.
        if (str_contains($fileName, Pdf::PART_MARK) === true) {
            return false;
        }

        if ($scope === GivingRetention::SCOPE_ALL) {
            return true;
        }
        // 🔀 #1064 round 5: the number in the NAME may be an account merged
        //    into this donor (statementFilesOf() finds those too); the period
        //    follows whichever number it is. The records are still asked by
        //    `$donorId`, where the merge moved them.
        $prefix = preg_match('/^statement-(\d+)-/', $fileName, $own) === 1 ? 'statement-' . $own[1] . '-' : 'statement-' . $donorId . '-';
        $period = substr($fileName, strlen($prefix), -4);
        // The month and day are held to 00-12 and 00-31 (#891, #892): that is
        // every day the old statement pages could put in a name (they checked
        // with strtotime(), which accepts 31 February and month 00 but refuses
        // month 13 and day 32), and it is the range the comparison below is
        // MEASURED to answer the same on every engine. Outside it the engines
        // disagree again, so such a name -- which only a person could have
        // typed -- takes the no-period answer below.
        if (str_starts_with($fileName, $prefix) === false
            || preg_match('/^(\d{4}-(?:0\d|1[0-2])-(?:[0-2]\d|3[01]))_(\d{4}-(?:0\d|1[0-2])-(?:[0-2]\d|3[01]))$/', $period, $m) !== 1
        ) {
            // The name does not give a period, so it cannot be matched to a
            // statement record. Kept: see eraseGivingStatementFiles().
            return true;
        }

        $stmt = $db->prepare('SELECT 1 FROM tblGivingStatementLog WHERE siteID = ? AND donorID = ? AND periodKey = ? LIMIT 1');
        if ($stmt === false) {
            throw new \RuntimeException((string) $db->error);
        }
        $stmt->bind_param('iis', $siteId, $donorId, $period);
        $stmt->execute();
        $issued = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        if ($issued === true) {
            return true;
        }

        // A statement the donor made for themselves ("my statement"), with no
        // statement record behind it. Kept when EVERY gift on it is a kept
        // gift: at least one gift in its period still carries the donor, and
        // none of the gifts this run took the donor off falls inside it.
        //
        // `>= ? AND <= ?`, NEVER `BETWEEN ? AND ?` (#891, #892). The period
        // comes from a FILE NAME, and a file written before the statement
        // pages checked their dates can name a day that does not exist
        // ('2025-02-31'). BETWEEN answers that differently by engine -- none of
        // the donor's gifts on MySQL 8.0/8.4, some on MySQL 9.7 and MariaDB
        // (measured) -- so "is any gift on it still the donor's?" got two
        // answers, and a file listing only kept gifts was DELETED on 8.0/8.4
        // and kept elsewhere. Plain `>=` and `<=` give the same rows on all
        // four (measured: 8.0.36, 8.4.11, 9.7.4, MariaDB 11.4.13, for every
        // month 00-12 and day 00-31 tried: 29, 30 and 31 February, 31 April,
        // 31 June, month 00, day 00), and they put an impossible day exactly
        // where the text comparison of the unkept dates below puts it, so the
        // two halves of this rule agree. (Month 13 or day 32 is where they stop
        // agreeing -- the pattern above keeps those out.)
        // REJECTED (round 2 of the check): treating such a period as "no
        // period" and keeping the file. That KEPT a file listing a gift that
        // had lost the donor's name -- and counted it as tax evidence --
        // where every engine had deleted it before.
        [, $from, $to] = $m;
        $linked = 0;
        $stmt   = $db->prepare('SELECT COUNT(*) FROM `tblGivingEntry` WHERE `siteID` = ? AND `donorID` = ? AND `donatedAt` >= ? AND `donatedAt` <= ?');
        if ($stmt === false) {
            throw new \RuntimeException((string) $db->error);
        }
        $stmt->bind_param('iiss', $siteId, $donorId, $from, $to);
        $stmt->execute();
        $stmt->bind_result($linked);
        $stmt->fetch();
        $stmt->close();
        if ((int) $linked === 0) {
            return false;
        }
        foreach (self::$unkeptGiftDates[$siteId] ?? [] as $date) {
            // Dates written YYYY-MM-DD compare as text in calendar order.
            if ($date >= $from && $date <= $to) {
                return false;
            }
        }

        // Either no gift in its period lost the donor in this run, or an
        // EARLIER run sorted the gifts and which ones it took the donor off
        // is no longer known. Kept in both cases: keeping can be put right.
        return true;
    }

    /**
     * 📁 The rendered statement PDFs on disk for one donor: at one
     *    organisation, or at every one when `$siteId` is null.
     *
     * The organisation is the FOLDER's name and the donor's account number is
     * in the file's (see Portal\Core\Giving::renderStatementPdf()). Both are
     * whole numbers here, so nothing typed by anybody reaches the pattern.
     *
     * @return string[] Full paths.
     */
    private static function statementFilesOf(int $donorId, ?int $siteId = null): array
    {
        $base = PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . 'giving'
              . DIRECTORY_SEPARATOR . 'statements';
        if (is_dir($base) === false) {
            return [];
        }
        // 🧹 `*.pdf*` AND NOT `*.pdf`, deliberately (#721, 3 November 2026).
        //
        //    `Pdf::writeOrWhyNot()` writes under a temporary name and renames
        //    (#711), so a process killed in between leaves
        //    `statement-7-2026.pdf.part-a1b2c3d4e5f6` behind. The old pattern
        //    did not match that, so an erasure request did NOT reach it — and
        //    a giving statement holds the donor's name, home address and every
        //    gift they have made. Before #711 the same crash left a TRUNCATED
        //    `statement-7-2026.pdf`, which did match and was erased, so this
        //    was a narrow regression in erasure reach taken in exchange for not
        //    destroying good files.
        //
        //    The donor's number is still bounded by the dashes either side, so
        //    donor 7's pattern cannot reach donor 70's file. The nightly sweep
        //    (`Pdf::sweepPartFiles()`) removes such files within a day anyway;
        //    this is what reaches one the MOMENT an erasure runs, which is the
        //    half with a privacy consequence.
        // 🔀 #1064 round 5: a merge MOVES the donor's gifts, kept-donor rows and
        //    statement records to the kept account but cannot rename the PDFs,
        //    which are named by the number they were made for. So the files of
        //    every account merged into this one are this donor's files too: the
        //    erasure judges them by THIS donor's records (where the gifts now
        //    are) and the keep-until clearing removes them with this donor's.
        //    Renaming them at merge time was rejected: a rename that fails half
        //    way leaves files no rule can find, and following costs nothing.
        $all = [];
        foreach (array_merge([$donorId], AccountMerge::mergedInto(App::db(), $donorId)) as $number) {
            $found = glob($base . DIRECTORY_SEPARATOR . ($siteId === null ? '*' : (string) $siteId) . DIRECTORY_SEPARATOR
                . 'statement-' . (int) $number . '-*.pdf*');
            if ($found !== false) {
                $all = array_merge($all, $found);
            }
        }

        return $all;
    }

    /**
     * 🧾 Giving statements: the rendered PDFs for this person, across every
     *    organisation (the organisation is in the folder name, not the file
     *    name - see Portal\Core\Giving::renderStatementPdf()), then the
     *    address each statement was mailed to
     *    (`tblGivingStatementLog.emailedTo`, SEC-02).
     *
     * A STATEMENT FILE FOR KEPT GIFTS IS KEPT (Salem874, 11 October 2026). It
     * is a copy of what the donor was given, and a copy cannot be made again
     * once the account is emptied. So a file is kept, until the retention job
     * removes it with the names, when BOTH are true:
     *
     *   - that organisation is keeping this donor's name (keepGivingRecords()
     *     wrote a kept row there earlier in this run, or on an earlier one);
     *   - EVERY gift on the file is a kept gift. That is so when the
     *     organisation keeps the name on every gift; when its statement log
     *     has a row for this donor and exactly this period (under the "tax
     *     gifts only" rule a statement record is what makes its period's
     *     gifts kept gifts); and, for a statement the donor made for
     *     themselves from "my statement", when at least one gift in its
     *     period still carries the donor and none of the gifts this run took
     *     the donor off falls inside it.
     *
     * Every other file is deleted, as all of them used to be: a file at an
     * organisation that keeps nothing of this donor's, and a self-made
     * statement that lists a gift which has just lost the donor's name (it
     * would name them against that gift). A file whose name does not give a
     * period cannot be sorted either way; it is KEPT, because keeping is the
     * mistake that can be put right.
     *
     * (A self-made statement was first ALWAYS deleted. The owner's reason
     * for keeping statement files, that a copy cannot be made again, applies
     * to it too when everything on it is tax evidence; the independent check
     * of 12 October 2026 said so.)
     *
     * What this cannot do: on a LATER run of a request whose first run had
     * already sorted an organisation's gifts, it is no longer known which
     * gifts lost the donor. A self-made statement there is kept if any gift
     * in its period still carries the donor, even if another gift on it did
     * not keep the name.
     *
     * The statement-log ROW stays: its amounts and period are kept like
     * `tblGivingEntry`'s. Not a catalogue() entry, because
     * `tblGivingStatementLog.donorID` may not be empty, so the generic
     * instructions do not fit.
     *
     * Two steps, each with exactly one audit line, including "nothing held".
     * A file that could not be deleted, or an update that failed, is a FAILED
     * step. Both used to be passed over in silence: the PDF with the person's
     * name on it stayed on disk and the erasure was reported complete. If it
     * cannot be found out which files to keep, NO file is deleted and the
     * step fails.
     *
     * @return string[] Two STEP_ constants: the files, then the addresses.
     */
    private static function eraseGivingStatementFiles(int $requestId, int $userId): array
    {
        $db = App::db();

        $removed = 0;
        $stuck   = 0;
        $kept    = 0;
        $problem = null;
        try {
            // Where this donor's name is being kept, and under which rule.
            $keptAt = [];
            $stmt   = $db->prepare('SELECT siteID, scope FROM tblGivingKeptDonors WHERE donorID = ? AND clearedAt IS NULL');
            if ($stmt === false) {
                throw new \RuntimeException((string) $db->error);
            }
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $keptAt[(int) $row['siteID']] = (string) $row['scope'];
            }
            $stmt->close();

            // Sort every file BEFORE deleting any, so a failure part way
            // through the sorting cannot leave some deleted on a guess.
            $delete = [];
            foreach (self::statementFilesOf($userId) as $path) {
                $folder = basename(dirname($path));
                $siteId = ctype_digit($folder) === true ? (int) $folder : 0;
                if (isset($keptAt[$siteId]) === true
                    && self::statementFileIsKept($db, $siteId, $userId, $keptAt[$siteId], basename($path)) === true
                ) {
                    $kept++;
                    continue;
                }
                $delete[] = $path;
            }
            foreach ($delete as $path) {
                if (@unlink($path) === true) {
                    $removed++;
                } else {
                    $stuck++;
                }
            }
        } catch (\Throwable $e) {
            $problem = $e->getMessage();
        }
        $keptWords = $kept . ' rendered statement PDF(s) kept with the donor\'s giving records as tax evidence, until the '
            . 'keep-until date on the "GivingRecords" line of this report, when the retention job removes them';
        // Not a real table name — deliberately NOT `tblXxx`-shaped so
        // check_php_table_refs.py doesn't need an allowlist entry for
        // this filesystem-only sweep's audit label.
        if ($problem !== null) {
            self::logAudit($db, $requestId, 'failed', 'GivingStatementPdfFiles', null, mb_substr('it could not be found out which rendered statement PDFs must be kept, so none was deleted: ' . $problem, 0, 250));
            $files = self::STEP_FAILED;
        } elseif ($stuck > 0) {
            self::logAudit($db, $requestId, 'failed', 'GivingStatementPdfFiles', (string) $removed . ' file(s)', $stuck . ' rendered statement PDF(s) could not be deleted and are still on disk');
            $files = self::STEP_FAILED;
        } elseif ($removed > 0) {
            self::logAudit($db, $requestId, 'delete', 'GivingStatementPdfFiles', (string) $removed . ' file(s)', 'rendered statement PDF(s) deleted: no giving record that keeps this donor\'s name needs them'
                . ($kept > 0 ? '. ' . $keptWords : ''));
            $files = self::STEP_CHANGED;
        } elseif ($kept > 0) {
            self::logAudit($db, $requestId, 'retain', 'GivingStatementPdfFiles', (string) $kept . ' file(s) kept', $keptWords);
            $files = self::STEP_UNCHANGED;
        } else {
            self::logAudit($db, $requestId, 'none', 'GivingStatementPdfFiles', null, 'no rendered statement PDF found for this person');
            $files = self::STEP_UNCHANGED;
        }

        // 🔐 SEC-02 — whatever happened to the files above, the raw mailed-to
        // address is not tax evidence and must not survive an erasure in
        // `tblGivingStatementLog.emailedTo`. Null it (prepared, donor-scoped) while keeping
        // the row's totals/period for the run-history/audit trail.
        $nulled  = 0;
        $problem = null;
        try {
            $stmt = $db->prepare('UPDATE tblGivingStatementLog SET emailedTo = NULL WHERE donorID = ?');
            if ($stmt === false) {
                $problem = (string) $db->error;
            } else {
                $stmt->bind_param('i', $userId);
                $stmt->execute();
                $nulled = (int) $stmt->affected_rows;
                $stmt->close();
            }
        } catch (\Throwable $e) {
            $problem = $e->getMessage();
        }
        if ($problem !== null) {
            self::logAudit($db, $requestId, 'failed', 'tblGivingStatementLog', null, mb_substr('the mailed-to address could not be emptied: ' . $problem, 0, 250));
            $addresses = self::STEP_FAILED;
        } elseif ($nulled > 0) {
            self::logAudit($db, $requestId, 'anonymise', 'tblGivingStatementLog', (string) $nulled . ' rows', 'the address each statement was mailed to is emptied; the statement record, its totals and its period are kept');
            $addresses = self::STEP_CHANGED;
        } else {
            self::logAudit($db, $requestId, 'none', 'tblGivingStatementLog', null, 'no mailed-to address held for this person');
            $addresses = self::STEP_UNCHANGED;
        }

        return [$files, $addresses];
    }

    /**
     * ✉️ #592 — take the erased person out of the MAIL QUEUE: mail that is
     *    still waiting to be sent (`tblMailQueue`, `tblMailQueueFiles`).
     *
     * A waiting message for that person alone is deleted, with any files
     * attached to it. In a message that is also for other people, their
     * address is taken off the list, so it is not sent to them, and the
     * message's last error is emptied (a mail server's refusal can name an
     * address). MailQueue::eraseAddress() does the work and holds the rules
     * for matching an address: an entry counts only when it IS the address,
     * never when a longer address merely contains it.
     *
     * Exactly one audit line, including when there was nothing to do. A
     * failure is a FAILED step, not a crash. A database that has not been
     * upgraded to hold the queue (error 1146, "no such table") holds no
     * waiting mail, and that is said rather than counted as a failure.
     *
     * WHEN A RUN OF THE MAIL JOB IS STILL WORKING after the wait (20
     * seconds). The person's waiting mail is taken out all the same, so no
     * later run can send it, and the step is counted as FAILED on purpose:
     * that run may write the address into the send log after the next step
     * has cleaned it. A failed step leaves the request at "pending review",
     * and running it again finishes the job (nothing is left in the queue,
     * and the send log is cleaned once more). WHAT WAS WRONG: the step used
     * to change nothing in that case, and the next run of the job sent the
     * erased person their waiting message.
     * WHAT THE ADMINISTRATOR SEES THEN: the erasure ends with "1 of N steps
     * failed, so the request was not closed", the request is back in the
     * list at pending review, and the audit trail's line for tblMailQueue
     * says why and says to run it again.
     *
     * What this cannot do: stop a message that a run of the mail job is
     * handing to the mail server at this very moment; take the person's
     * name out of the BODY of a message that is also for other people (the
     * body is stored encrypted and is not read here); or bring back the
     * attached files of a deleted message if the audit line cannot then be
     * written (the row is put back by the step's own undo, and is then
     * failed for its missing file: it is never sent without it).
     *
     * @return string One of the STEP_ constants.
     */
    private static function eraseMailQueueMessages(int $requestId, string $email, ?string $onlySubject = null, ?int $onlySiteId = null): string
    {
        $db = App::db();

        // 🎯 #964 (D-140): for a request filed by e-mail address (D-176: not
        //    always a visitor's), only the approval e-mail for an event
        //    suggestion, kept for this organisation. See
        //    executeVisitorAddress() for why, and MailQueue::eraseAddress().
        $visitor = $onlySubject !== null;

        if ($email === '') {
            self::logAudit($db, $requestId, 'none', 'tblMailQueue', null, 'no email address is known for this person, so the mail queue was not searched');

            return self::STEP_UNCHANGED;
        }
        try {
            $done = MailQueue::eraseAddress($db, $email, $onlySubject, $onlySiteId);
        } catch (\Throwable $e) {
            if ($e instanceof \mysqli_sql_exception && (int) $e->getCode() === 1146) {
                self::logAudit($db, $requestId, 'skip', 'tblMailQueue', null, 'the mail queue is not in this database yet (it has not been upgraded), so no mail is waiting');

                return self::STEP_UNCHANGED;
            }
            self::logAudit($db, $requestId, 'failed', 'tblMailQueue', null, mb_substr('the person could not be taken out of the mail queue: ' . $e->getMessage(), 0, 250));

            return self::STEP_FAILED;
        }
        if ($done['runWasWorking'] === true) {
            // Done, but NOT FINISHED: see the note above this method.
            self::logAudit(
                $db,
                $requestId,
                'failed',
                'tblMailQueue',
                $done['deleted'] . ' deleted, ' . $done['changed'] . ' changed',
                'not finished: a run of the mail job was still working after ' . MailQueue::ERASURE_WAITS_SECONDS . ' seconds. Waiting mail for this person was taken out all the same, '
                . 'so no later run can send it. A message that run was handing over at that moment could not be stopped, and the run may have written the address into the send log since. '
                . 'Run this erasure again: it then cleans the send log once more'
            );

            return self::STEP_FAILED;
        }
        if ($done['deleted'] + $done['changed'] > 0) {
            self::logAudit(
                $db,
                $requestId,
                $done['deleted'] > 0 ? 'delete' : 'anonymise',
                'tblMailQueue',
                $done['deleted'] . ' deleted, ' . $done['changed'] . ' changed',
                $visitor === true
                    ? 'waiting "your event suggestion has been approved" e-mails to this address, kept for this organisation, deleted (or the address taken off one also for somebody else); no other waiting mail was looked at'
                    : 'waiting mail for this person alone deleted, with its attached files; their address taken off waiting mail that is also for other people'
            );

            return self::STEP_CHANGED;
        }
        self::logAudit(
            $db,
            $requestId,
            'none',
            'tblMailQueue',
            null,
            $visitor === true
                ? 'no "your event suggestion has been approved" e-mail to this address is waiting to be sent for this organisation'
                : 'no mail is waiting to be sent to this person\'s address'
        );

        return self::STEP_UNCHANGED;
    }

    /**
     * 📧 #234 — take the erased person's address out of the email send log
     *    (`tblEmailLog.toRecipients`).
     *
     * Not a catalogue() entry: that column is a list of addresses separated
     * by commas (one send can have many recipients, see Mailer), not a single
     * account number the generic instructions can match. The row and its
     * other columns (provider, status, subject, HTTP code) are kept.
     *
     * ONLY AN ENTRY THAT IS EXACTLY THIS ADDRESS IS REPLACED.
     *
     * 🛑 It used to run one statement over the whole table:
     *    `REPLACE(toRecipients, address, '[erased]') WHERE toRecipients LIKE
     *    '%address%'`. That replaced the text wherever it appeared, including
     *    inside a longer address: erasing `ann@x.org` turned somebody else's
     *    `joann@x.org` into `jo[erased]`. And because `_` and `%` mean "any
     *    character" in a LIKE, an address containing one also matched
     *    look-alikes. A third person's address was being damaged on a request
     *    that was never theirs.
     *
     * Now the LIKE is only a first filter (with those characters escaped) to
     * avoid reading the whole log. Each candidate list is split on commas
     * here, and an entry is replaced only when, with the spaces around it
     * removed, it equals the address. Capital letters are ignored, as they
     * are when mail is delivered. Each changed row is written back by its
     * own key.
     *
     * The address comes from execute(), which reads it before the table walk
     * empties it (see addressToScrub()).
     *
     * Exactly one audit line, including when there was nothing to do. A
     * failed read or update is a FAILED step, not a crash.
     *
     * THE REASON TEXT GOES TOO (#592). A mail server's refusal names the
     * address it refused ("550 no such user <a@b>"), and the portal keeps
     * those words in two places: the send log's `errorDetail`, and the
     * Errors page (`tblErrors.errorDetail`, for the lines the mail code
     * writes: MAIL_ERROR_PLATFORMS). WHAT WAS WRONG: only the recipient
     * list was changed, so after an erasure the address was still in both,
     * and the audit line said it had been removed. Now:
     *   - every send-log row whose recipient list held the address has its
     *     reason text emptied (the status, the reply number and the short
     *     reason word are kept);
     *   - every Errors-page line written by the mail code whose detail
     *     names the address BY ITSELF has its detail emptied. A line that
     *     names a LONGER address which merely contains it (joann@… for
     *     ann@…) is somebody else's and is left alone, as it is in the
     *     recipient list. (The first version emptied those too, and counted
     *     them in the audit line as lines "naming the address".)
     * This step runs AFTER the mail queue's step, which waits for any run
     * of the mail job to end (MailQueue::eraseAddress()), so a line a run
     * was writing at that moment is here to be cleaned.
     *
     * What this cannot do: an entry of the RECIPIENT LIST written as
     * `Name <address>` is not matched. Mailer writes plain addresses only,
     * so none is expected. In an error line, "by itself" is judged on the
     * characters either side of the address: a letter A to Z, a digit or
     * one of `. _ % + -` before it, or a letter, a digit, a hyphen or a
     * further `.name` after it, makes it part of a longer address. A longer
     * address that differs only by a letter outside A to Z in front (an
     * accented one) is not told apart, and its line is emptied too. And a
     * send-log row for a message to SOMEBODY ELSE whose refusal happened
     * to name this address is not found (its recipient list does not hold
     * it).
     *
     * @return string One of the STEP_ constants.
     */
    private static function eraseEmailLogRecipients(int $requestId, string $email, ?string $onlySubject = null, ?int $onlySiteId = null): string
    {
        // (The list of names is MAIL_ERROR_PLATFORMS, declared just below this method.)
        $db = App::db();

        // 🎯 #964 (D-140): for a request filed by e-mail address (D-176: not
        //    always a visitor's), only the send-log rows of the approval e-mail
        //    for an event suggestion. A row is this
        //    organisation's when its `siteID` says so, OR when it names no
        //    organisation at all - Mailer writes NULL for a message sent
        //    outside any organisation, and that cannot be told apart from
        //    "this one". A row naming ANOTHER organisation is left alone: that
        //    organisation's administrator did not check who is asking.
        //    The Errors page is NOT looked at for such a request: a mail server's
        //    refusal there carries no subject, so nothing says it was about
        //    the approval e-mail rather than a member's own mail to the same
        //    address. Those lines are deleted only by the retention clear-out
        //    (`run_retention_sweep()` -> `log_sweep('errors')`, once
        //    `errors.retentionDays` has passed), which runs from the scheduled
        //    job `cron/retention-sweep` or a global administrator's Run Sweep
        //    Now on Admin, Maintenance, Retention - the Errors page itself has
        //    no clear-out. The audit line says so.
        $visitor = $onlySubject !== null;

        if ($email === '') {
            self::logAudit($db, $requestId, 'none', 'tblEmailLog', null, 'no email address is known for this person, so the send log was not searched');

            return self::STEP_UNCHANGED;
        }

        // `\`, `%` and `_` are escaped so the filter looks for the address as
        // written. (Backslash is the LIKE escape character unless a server
        // has NO_BACKSLASH_ESCAPES switched on; the exact comparison below is
        // what decides, so a filter that is too wide costs time, not
        // correctness.)
        $like        = '%' . addcslashes($email, '\\%_') . '%';
        $wanted      = mb_strtolower($email);
        $replacement = '[erased]';

        $affected   = 0;
        $errorLines = 0;
        $problem    = null;
        try {
            $read = $db->prepare('SELECT emailLogID, toRecipients, subject, siteID FROM tblEmailLog WHERE toRecipients LIKE ?');
            if ($read === false) {
                $problem = (string) $db->error;
            } else {
                $read->bind_param('s', $like);
                $read->execute();
                $candidates = $read->get_result()->fetch_all(MYSQLI_ASSOC);
                $read->close();

                $write = null;
                foreach ($candidates as $row) {
                    if ($visitor === true
                        && ((string) $row['subject'] !== $onlySubject
                            || ($row['siteID'] !== null && (int) $row['siteID'] !== $onlySiteId))
                    ) {
                        continue; // not the approval e-mail, or another organisation's row
                    }
                    $entries = explode(',', (string) $row['toRecipients']);
                    $changed = false;
                    foreach ($entries as $i => $entry) {
                        $bare = trim($entry);
                        if ($bare !== '' && mb_strtolower($bare) === $wanted) {
                            // Keeps whatever spaces were around the entry, so
                            // the rest of the list reads exactly as before.
                            $entries[$i] = str_replace($bare, $replacement, $entry);
                            $changed     = true;
                        }
                    }
                    if ($changed === false) {
                        continue; // a longer address that merely contains it
                    }
                    if ($write === null) {
                        $write = $db->prepare("UPDATE tblEmailLog SET toRecipients = ?, errorDetail = '' WHERE emailLogID = ?");
                        if ($write === false) {
                            $problem = (string) $db->error;
                            break;
                        }
                    }
                    $list = implode(',', $entries);
                    $id   = (int) $row['emailLogID'];
                    $write->bind_param('si', $list, $id);
                    $write->execute();
                    $affected++;
                }
                if ($write instanceof \mysqli_stmt) {
                    $write->close();
                }
            }
            // 🧹 The Errors page: lines the mail code wrote that name the
            //    address BY ITSELF. The LIKE only finds the candidates; the
            //    test below decides, line by line, as the loop above does for
            //    the recipient list. REJECTED: one UPDATE with the LIKE. It
            //    emptied lines about other people whose longer address
            //    happens to contain this one.
            if ($problem === null && $visitor === false) {
                $platforms = self::MAIL_ERROR_PLATFORMS;
                $marks     = implode(',', array_fill(0, count($platforms), '?'));
                $find      = $db->prepare('SELECT errorID, errorDetail FROM tblErrors WHERE errorPlatform IN (' . $marks . ') AND errorDetail LIKE ?');
                $find->bind_param(str_repeat('s', count($platforms)) . 's', ...array_merge($platforms, [$like]));
                $find->execute();
                $lines = $find->get_result()->fetch_all(MYSQLI_ASSOC);
                $find->close();

                $alone = '/(?<![A-Za-z0-9._%+\-])' . preg_quote($email, '/') . '(?![A-Za-z0-9\-]|\.[A-Za-z0-9])/i';
                $clean = $db->prepare("UPDATE tblErrors SET errorDetail = '' WHERE errorID = ?");
                foreach ($lines as $line) {
                    if (preg_match($alone, (string) $line['errorDetail']) !== 1) {
                        continue; // a longer address that merely contains it: somebody else's line
                    }
                    $errorId = (int) $line['errorID'];
                    $clean->bind_param('i', $errorId);
                    $clean->execute();
                    $errorLines++;
                }
                $clean->close();
            }
        } catch (\Throwable $e) {
            $problem = $e->getMessage();
        }
        if ($problem !== null) {
            self::logAudit($db, $requestId, 'failed', 'tblEmailLog', null, mb_substr('the address could not be removed from the send log: ' . $problem, 0, 250));

            return self::STEP_FAILED;
        }
        if ($affected + $errorLines > 0) {
            self::logAudit(
                $db,
                $requestId,
                'anonymise',
                'tblEmailLog',
                $affected . ' rows, ' . $errorLines . ' error lines',
                $visitor === true
                    ? 'the address taken out of the send log\'s record of each "your event suggestion has been approved" e-mail to it, and the reason text of those rows emptied; provider/status/subject/httpCode kept. No other row was changed, and the Errors page was not looked at: its lines are deleted only by the retention clear-out (the scheduled retention job, or Run Sweep Now on Admin, Maintenance, Retention)'
                    : 'recipient address taken out of the send log and the reason text of those rows emptied; the detail of mail error lines naming the address emptied; provider/status/subject/httpCode kept'
            );

            return self::STEP_CHANGED;
        }
        self::logAudit(
            $db,
            $requestId,
            'none',
            'tblEmailLog',
            null,
            $visitor === true
                ? 'the send log holds no "your event suggestion has been approved" e-mail to this address for this organisation. The Errors page was not looked at: its lines are deleted only by the retention clear-out (the scheduled retention job, or Run Sweep Now on Admin, Maintenance, Retention)'
                : 'the send log holds no message to this person\'s address, and no mail error line names it'
        );

        return self::STEP_UNCHANGED;
    }

    /**
     * @var list<string> The names the mail code gives its lines on the Errors
     *      page (`tblErrors.errorPlatform`) when a message does not go:
     *      'SMTP' (Mailer::logSmtp()), 'Graph' (Mailer::sendViaGraph()) and
     *      'Gmail' (MailerGoogle::send()). Such a line can quote a mail
     *      service's own words, which can name a recipient's address, so
     *      eraseEmailLogRecipients() looks through exactly these.
     *      Declared here, not in Mailer, so that this class does not need
     *      the mail code loaded to carry out an erasure.
     */
    private const MAIL_ERROR_PLATFORMS = ['SMTP', 'Graph', 'Gmail'];

    /**
     * 🖼️ The person's photo: delete the image file, then empty the two columns
     *    on their account that say where it is (`avatarPath`, `displayPhoto`).
     *
     * Until 11 October 2026 an erasure left both columns, and any file they
     * named, exactly as they were, on an account that otherwise named nobody.
     *
     * WHY THIS IS A STEP OF ITS OWN and not two more columns on the account
     * instruction. Emptying a column is the easy half. If the column were
     * emptied first and the file then could not be deleted, the photo would
     * still be on disk with nothing left pointing at it, and the next run
     * could not find it. So here the file goes first, and a column is
     * emptied only once its file is dealt with. A file that cannot be dealt
     * with is a FAILED step: both columns stay, the request is not closed,
     * and the next run finds the file again.
     *
     * WHAT IT WILL DELETE, AND WHAT IT REFUSES TO. A path stored in a
     * database column is not to be trusted with the right to delete files.
     * So a file is deleted only when ALL of this is true:
     *   - it is a real file inside this portal's own `_uploads` folder, after
     *     every `..` and shortcut in the path has been followed;
     *   - its name ends like an image (PROFILE_IMAGE_TYPES);
     *   - no OTHER account names the same file. Then it is somebody else's
     *     photo as well: it is kept, and only this person's link goes.
     * A file that exists anywhere else (the portal's code, the web folder,
     * another person's giving statement) is never deleted here. It is
     * reported as a failed step so that a person looks at it.
     *
     * An address on another service (the picture a Microsoft or Google
     * sign-in supplies) is not a file on this server. The link is emptied
     * and nothing is deleted.
     *
     * What this cannot do: delete a photo held by that other service; find a
     * copy of the file that some other page made; or delete a file that
     * lives outside `_uploads`. It notices another account using the same
     * file only when that account's column holds exactly the same text; the
     * same file written two ways (`a.jpg` and `_uploads/a.jpg`) would not be
     * noticed. The one page that stores a file is a member's own
     * profile photo (#798, `ProfilePhoto`): `displayPhoto` then names a file
     * in `_uploads/profile-photos/`. `avatarPath` is only ever filled with an
     * address by single sign-on. A path put there by hand or by an import is
     * dealt with by the same rules.
     *
     * Exactly one audit line. It never contains the path, which may itself
     * spell the person's name.
     *
     * @return string One of the STEP_ constants.
     */
    private static function eraseProfileImages(int $requestId, int $userId): string
    {
        $db = App::db();

        $deleted = 0; // files removed from disk
        $shared  = 0; // files kept because another account uses them too
        $links   = 0; // columns that named something and are now emptied
        $problem = null;

        try {
            $stmt = $db->prepare('SELECT avatarPath, displayPhoto FROM tblUsers WHERE userID = ? LIMIT 1');
            if ($stmt === false) {
                throw new \RuntimeException((string) $db->error);
            }
            $stmt->bind_param('i', $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc() ?? [];
            $stmt->close();

            // Each stored value once, even when both columns hold the same.
            $values = array_values(array_unique(array_filter(
                [trim((string) ($row['avatarPath'] ?? '')), trim((string) ($row['displayPhoto'] ?? ''))],
                static fn (string $value): bool => $value !== ''
            )));
            $links = count(array_filter(
                [$row['avatarPath'] ?? null, $row['displayPhoto'] ?? null],
                static fn ($value): bool => $value !== null
            ));

            foreach ($values as $value) {
                $found = self::locateProfileImage($value);
                if ($found['where'] === 'elsewhere') {
                    throw new \RuntimeException(
                        'this account\'s photo points at a file that exists but is not an image in the portal\'s '
                        . 'uploads folder, so it was not deleted. Somebody needs to look at it: remove the file by '
                        . 'hand if it is the person\'s photo, then run the request again'
                    );
                }
                if ($found['where'] !== 'uploads') {
                    continue; // an address on another service, or no file at all
                }

                // Is it somebody else's photo too?
                $stmt = $db->prepare('SELECT COUNT(*) FROM tblUsers WHERE userID <> ? AND (avatarPath = ? OR displayPhoto = ?)');
                if ($stmt === false) {
                    throw new \RuntimeException((string) $db->error);
                }
                $stmt->bind_param('iss', $userId, $value, $value);
                $stmt->execute();
                $alsoUsed = (int) ($stmt->get_result()->fetch_row()[0] ?? 0);
                $stmt->close();
                if ($alsoUsed > 0) {
                    $shared++;
                    continue;
                }

                if (@unlink($found['path']) === false) {
                    throw new \RuntimeException('this account\'s photo file could not be deleted and is still on disk');
                }
                $deleted++;
            }

            if ($links > 0) {
                $stmt = $db->prepare('UPDATE tblUsers SET avatarPath = NULL, displayPhoto = NULL WHERE userID = ?');
                if ($stmt === false) {
                    throw new \RuntimeException((string) $db->error);
                }
                $stmt->bind_param('i', $userId);
                $stmt->execute();
                $stmt->close();
            }
        } catch (\Throwable $e) {
            $problem = $e->getMessage();
        }

        // Not a real table name, like 'GivingStatementPdfFiles' above.
        if ($problem !== null) {
            self::logAudit($db, $requestId, 'failed', 'ProfileImageFiles', (string) $deleted . ' file(s)', mb_substr($problem . '. The links to it are left on the account so the next run can find it.', 0, 400));

            return self::STEP_FAILED;
        }
        if ($links === 0) {
            self::logAudit($db, $requestId, 'none', 'ProfileImageFiles', null, 'the account names no photo');

            return self::STEP_UNCHANGED;
        }
        self::logAudit(
            $db,
            $requestId,
            $deleted > 0 ? 'delete' : 'anonymise',
            'ProfileImageFiles',
            (string) $deleted . ' file(s)',
            'the account\'s photo: ' . $deleted . ' image file(s) deleted from the uploads folder; the links to a photo '
            . 'are emptied on the account'
            . ($shared === 0 ? '' : '; ' . $shared . ' file(s) kept because another account uses the same one')
            . ($deleted === 0 && $shared === 0
                ? '. No file was found in the uploads folder (the photo was an address on another service, or its file '
                    . 'was already gone)'
                : '')
        );

        return self::STEP_CHANGED;
    }

    /**
     * 📧 Every address this account has held before its current one
     *    (`tblUsers.earlierEmails`, D-200; round 6 of #1064). A merge request's
     *    start notice is sent to each, so an erasure looks for that mail by
     *    each. The list is emptied only when the request closes
     *    (`closeRequest()`), so every run of a request reads it whole.
     *
     * @return list<string>
     */
    private static function earlierAddressOf(\mysqli $db, int $userId): array
    {
        $stmt = $db->prepare('SELECT `earlierEmails` AS `earlier` FROM `tblUsers` WHERE `userID` = ? LIMIT 1');
        if ($stmt === false) {
            throw new \RuntimeException((string) $db->error);
        }
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $earlier = $stmt->get_result()->fetch_assoc()['earlier'] ?? null;
        $stmt->close();

        return AccountMerge::addressList($earlier);
    }

    /**
     * 📧 The addresses the account held when an erasure replaced them
     *    (`tblErasureRequest.replacedEmail`, rounds 11 and 12 of #1064), from
     *    THIS request and EVERY other request for the same account. An account
     *    can have two open requests (`fileRequest()` allows it, and
     *    `closeRequest()` closes the others with the one that finishes); the
     *    replaced address is kept on whichever request's run replaced it, so a
     *    run of the OTHER request must read it too, or it closes without ever
     *    searching by it (measured by the independent check, round 12). Never
     *    a made-up `deleted-…` address. Searched by on every run until the
     *    request closes.
     *
     * @return list<string>
     */
    private static function replacedAddressesOf(\mysqli $db, int $requestId, int $userId): array
    {
        $stmt = $db->prepare('SELECT DISTINCT `replacedEmail` AS `a` FROM `tblErasureRequest` '
            . 'WHERE (`requestID` = ? OR `userID` = ?) AND `replacedEmail` IS NOT NULL');
        if ($stmt === false) {
            throw new \RuntimeException((string) $db->error);
        }
        $stmt->bind_param('ii', $requestId, $userId);
        $stmt->execute();
        $out = [];
        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $address = trim((string) $row['a']);
            if ($address !== '' && filter_var($address, FILTER_VALIDATE_EMAIL) !== false
                && self::isTombstoneAddress($address) === false) {
                $out[] = $address;
            }
        }
        $stmt->close();

        return $out;
    }

    /**
     * 🚫 The two lines written in place of the main address's two mail steps
     *    when another account holds that address now (round 12 of #1064). The
     *    address IS known; it is not searched on purpose. Never the address.
     */
    private static function noteMainAddressTaken(\mysqli $db, int $requestId, string $table, string $words): string
    {
        self::logAudit($db, $requestId, 'skip', $table, null, 'the address this request was filed with is another '
            . 'account\'s now, so ' . $words . ' was not searched by it: mail to it cannot be told from mail to whoever '
            . 'holds it now');

        return self::STEP_UNCHANGED;
    }

    /**
     * 📧 Keep, on the request, the address the erasure's account step is about
     *    to replace (round 11 of #1064). Runs inside that step's transaction,
     *    so the two land together or not at all. Skipped when the account
     *    holds no address, or ANY request's made-up address (round 12: the
     *    first version compared only with THIS request's, so a run of a second
     *    open request stored the first's made-up address over nothing, and a
     *    later run's would have replaced the real one). So a real address,
     *    once kept, is never overwritten by a made-up one.
     */
    private static function keepReplacedAddressOnRequest(\mysqli $db, int $requestId, int $userId): void
    {
        $madeUpPattern = str_replace('{rid}', '%', self::TOMBSTONE_EMAIL);
        $stmt = $db->prepare(
            'UPDATE `tblErasureRequest` `r` JOIN `tblUsers` `u` ON `u`.`userID` = ? '
            . 'SET `r`.`replacedEmail` = `u`.`emailAddress` '
            . "WHERE `r`.`requestID` = ? AND COALESCE(`u`.`emailAddress`, '') <> '' AND `u`.`emailAddress` NOT LIKE ?"
        );
        if ($stmt === false) {
            throw new \RuntimeException((string) $db->error);
        }
        $stmt->bind_param('iis', $userId, $requestId, $madeUpPattern);
        $stmt->execute();
        $stmt->close();
    }

    /**
     * 🔀 #1064 (D-199): empty the personal details on each account row MERGED
     *    INTO this one (round 8). The walk skips such a row (see execute()), and
     *    the merge emptied it when it closed it, but something can be written
     *    onto it after that: a save already on its way from the duplicate's own
     *    session when the merge committed. The pages that write a person's own
     *    details re-check under the account row's lock, and this is the
     *    backstop that does not depend on every writer doing so: it empties the
     *    SAME columns the account's own erasure instruction empties (read from
     *    `catalogue()`, so the two cannot drift), plus the two photo columns and
     *    the earlier-address list, and applies that instruction's switched-off
     *    values. Two things are left as the merge set them: the e-mail column,
     *    which holds the merged-account marker (`AccountMerge::stillClosedSql()`
     *    and every reader of the merge rely on it), and the name, which goes back
     *    to `AccountMerge::CLOSED_NAME`, so the row still reads as a merged
     *    account. Only a row still closed is touched: one that has been reopened
     *    is refused by its own step.
     *
     *    A photo FILE goes first, through `eraseProfileImages()`, which deals
     *    with the file and only then empties the two columns, so a file that
     *    cannot be deleted leaves the columns for the next run to find (round 9;
     *    the round-8 version emptied the columns first).
     *
     *    The ADDRESSES recorded for a merged-in account (the side row's
     *    `formerEmail` and `formerEarlierEmails`) are NOT emptied here: they are
     *    what the mail steps search by, so they stay until the request closes
     *    (`closeRequest()`), and a run that fails anywhere leaves them for the
     *    next run to search again (round 9).
     *
     * @param list<int> $mergedIds The merged-in account numbers (still closed).
     */
    private static function eraseMergeRecords(int $requestId, array $mergedIds): string
    {
        $db = App::db();
        $ids = array_values(array_filter(array_map('intval', $mergedIds), static fn (int $id): bool => $id > 0));
        if ($ids === []) {
            self::logAudit($db, $requestId, 'none', 'tblUsers', null, 'no account was merged into this one');

            return self::STEP_UNCHANGED;
        }
        $emptied = 0;
        try {
            $in   = implode(', ', array_fill(0, count($ids), '?'));
            [$set, $anyHeld] = self::mergedRowEmptying();
            // Which rows hold anything at all, read once BEFORE anything is
            // changed, so each row is counted once (round 10: a row with a
            // photo AND other details was counted twice).
            $stmt = $db->prepare('SELECT `u`.`userID`, (`u`.`avatarPath` IS NOT NULL OR `u`.`displayPhoto` IS NOT NULL) AS `hasPhoto` '
                . 'FROM `tblUsers` `u` WHERE `u`.`userID` IN (' . $in . ') AND ' . AccountMerge::stillClosedSql('`u`')
                . ' AND (' . $anyHeld . ')');
            if ($stmt === false) {
                throw new \RuntimeException((string) $db->error);
            }
            $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
            $stmt->execute();
            $holding = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            $emptied = count($holding);
            // 🖼️ The photo files first, one merged-in account at a time.
            foreach ($holding as $row) {
                if ((int) $row['hasPhoto'] === 1
                    && self::eraseProfileImages($requestId, (int) $row['userID']) === self::STEP_FAILED) {
                    return self::STEP_FAILED;
                }
            }
            $stmt = $db->prepare('UPDATE `tblUsers` `u` SET ' . $set . ' WHERE `u`.`userID` IN (' . $in . ') AND '
                . AccountMerge::stillClosedSql('`u`') . ' AND (' . $anyHeld . ')');
            if ($stmt === false) {
                throw new \RuntimeException((string) $db->error);
            }
            $stmt->bind_param(str_repeat('i', count($ids)), ...$ids);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $e) {
            // Never the fault's own words: they could quote a detail.
            self::logAudit($db, $requestId, 'failed', 'tblUsers', null, 'the details on an account merged into this one '
                . 'could not be emptied; running the request again will find them');

            return self::STEP_FAILED;
        }
        if ($emptied === 0) {
            self::logAudit($db, $requestId, 'none', 'tblUsers', null, 'no detail was held on an account merged into this one');

            return self::STEP_UNCHANGED;
        }
        self::logAudit($db, $requestId, 'anonymise', 'tblUsers', (string) $emptied . ' row(s)', 'the details written onto '
            . 'the closed account(s) merged into this one are emptied (' . $emptied . ' row(s)); they stay closed as merged accounts');

        return self::STEP_CHANGED;
    }

    /**
     * The SET list and the "anything still held" test for a merged-in account
     * row (round 8 of #1064): every column the account's own erasure
     * instruction empties, except the e-mail column (the merged-account
     * marker), plus the two photo columns and the earlier-address list (which
     * the instruction leaves to `closeRequest()`); that instruction's switched-off
     * values, except the name, which is `AccountMerge::CLOSED_NAME`. Read from
     * `catalogue()` so a column added to the instruction is emptied here too.
     *
     * @return array{0: string, 1: string}
     */
    private static function mergedRowEmptying(): array
    {
        $entry = null;
        foreach (self::catalogue() as $candidate) {
            if (($candidate['table'] ?? '') === 'tblUsers' && ($candidate['userCol'] ?? '') === 'userID'
                && ($candidate['action'] ?? '') === 'anonymise') {
                $entry = $candidate;
                break;
            }
        }
        if ($entry === null) {
            throw new \RuntimeException('the account erasure instruction is missing');
        }
        $cols = array_values(array_unique(array_merge(
            array_values(array_diff((array) ($entry['nullCols'] ?? []), ['emailAddress'])),
            ['avatarPath', 'displayPhoto', 'earlierEmails']
        )));
        $set  = [];
        $held = [];
        foreach ($cols as $col) {
            $set[]  = '`u`.`' . $col . '` = NULL';
            $held[] = '`u`.`' . $col . '` IS NOT NULL';
        }
        $overrides = (array) ($entry['overrides'] ?? []);
        $overrides['fullName'] = AccountMerge::CLOSED_NAME;
        foreach ($overrides as $col => $value) {
            $literal = is_int($value) === true ? (string) $value : "'" . str_replace("'", "''", (string) $value) . "'";
            $set[]   = '`u`.`' . $col . '` = ' . $literal;
            $held[]  = 'NOT (`u`.`' . $col . '` <=> ' . $literal . ')';
        }

        return [implode(', ', $set), implode(' OR ', $held)];
    }

    /**
     * 🖼️ Delete ONE profile photo file that no account names any more, by the
     *    same rule as `eraseProfileImages()` (#1064: the account merge closes the
     *    duplicate and empties its photo columns, after which nothing could ever
     *    find the file again).
     *
     * Only an image inside the portal's uploads folder is ever deleted
     * (`locateProfileImage()`); a file still named by any account is kept. True
     * when there is nothing left to delete (gone, an address on another service,
     * or still in use), false when a file that should go could not be deleted or
     * is outside the uploads folder. Never says the path.
     */
    public static function deleteUnusedProfileImage(\mysqli $db, string $value): bool
    {
        $value = trim($value);
        if ($value === '') {
            return true;
        }
        $found = self::locateProfileImage($value);
        if ($found['where'] === 'elsewhere') {
            return false;
        }
        if ($found['where'] !== 'uploads') {
            return true;
        }
        $stmt = $db->prepare('SELECT COUNT(*) FROM tblUsers WHERE avatarPath = ? OR displayPhoto = ?');
        $stmt->bind_param('ss', $value, $value);
        $stmt->execute();
        $stillUsed = (int) ($stmt->get_result()->fetch_row()[0] ?? 0);
        $stmt->close();
        if ($stillUsed > 0) {
            return true;
        }

        return @unlink($found['path']) === true;
    }

    /**
     * 📂 The endings a profile photo's file name may have. A file with any
     *    other ending is never deleted by eraseProfileImages(), whatever a
     *    column says, so a path that wanders onto a document or a statement
     *    cannot take it with it.
     *
     * @var string[]
     */
    private const PROFILE_IMAGE_TYPES = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'bmp', 'heic', 'svg'];

    /**
     * 🔎 Work out what a stored photo value points at. Deletes nothing.
     *
     * @return array{where: string, path: string} `where` is one of:
     *   'remote'    an address on another service (anything with a scheme,
     *               or starting `//`);
     *   'uploads'   an image file inside this portal's `_uploads` folder:
     *               `path` is its real location, and it may be deleted;
     *   'elsewhere' a file that exists but is not that. Never deleted;
     *   'missing'   nothing was found.
     */
    private static function locateProfileImage(string $value): array
    {
        if (preg_match('#^(?:[a-z][a-z0-9+.\-]*:|//)#i', $value) === 1) {
            return ['where' => 'remote', 'path' => ''];
        }

        $relative = ltrim(str_replace('\\', '/', $value), '/');
        $uploads  = realpath(PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads');
        if ($relative === '' || str_contains($relative, "\0") === true) {
            return ['where' => 'missing', 'path' => ''];
        }
        $relative = str_replace('/', DIRECTORY_SEPARATOR, $relative);

        // Where the value could mean. `displayPhoto` is a path under
        // `_uploads`; `avatarPath` is a path under the web folder (Avatar).
        // The web folder is looked in ONLY to notice a file that is there:
        // nothing in it is ever deleted.
        $candidates = [
            PORTAL_ROOT . DIRECTORY_SEPARATOR . '_uploads' . DIRECTORY_SEPARATOR . $relative,
            PORTAL_ROOT . DIRECTORY_SEPARATOR . $relative,
        ];
        $webFolder = (string) ($_SERVER['DOCUMENT_ROOT'] ?? '');
        if ($webFolder !== '') {
            $candidates[] = rtrim($webFolder, '/\\') . DIRECTORY_SEPARATOR . $relative;
        }

        $elsewhere = false;
        foreach ($candidates as $candidate) {
            // realpath() follows every `..` and shortcut, so what is tested
            // below is where the file REALLY is, not what the text says.
            $real = realpath($candidate);
            if ($real === false || is_file($real) === false) {
                continue;
            }
            $isImage   = in_array(strtolower(pathinfo($real, PATHINFO_EXTENSION)), self::PROFILE_IMAGE_TYPES, true);
            $inUploads = $uploads !== false && str_starts_with($real, $uploads . DIRECTORY_SEPARATOR) === true;
            if ($isImage === true && $inUploads === true) {
                return ['where' => 'uploads', 'path' => $real];
            }
            $elsewhere = true;
        }

        return ['where' => $elsewhere === true ? 'elsewhere' : 'missing', 'path' => ''];
    }


    /**
     * 📜 Empty the values an audit-trail row kept ABOUT this person (#707).
     *
     * WHY THIS EXISTS AT ALL. `tblAuditTrail.userID` is the ACTOR — whoever
     * made a change. The record that was CHANGED is named by a pair,
     * `(tableName, recordID)`, with no account column at all. So a row saying
     * "somebody edited tblUsers id 4211" — an edit to the erased person's own
     * account, by anybody — matched no column any instruction could look at,
     * and was reachable by NOTHING. Combined with the values it keeps, that
     * mattered: `Logger::audit()` records whatever the caller hands it, and
     * the convention is the whole new row for a creation and the whole old row
     * for a deletion — so a person's details sat in the trail after an
     * erasure, in a row nothing could find.
     *
     * BE EXACT ABOUT WHICH DETAILS, because the first version of this said
     * "telephone number and home address" and an independent check measured it
     * false. Exactly two call sites audit `tblUsers`
     * (`_apps/users/api/create.php` and `update.php`), and between them they
     * pass `userID`, `fullName`, `emailAddress` and three yes/no flags — no
     * telephone, no address. Nothing audits a DELETE of `tblUsers` anywhere, so
     * "the whole old row" is theoretical for this table too. **A name and an
     * e-mail address is what is really in there**, which is quite enough to
     * matter and did not need overstating.
     *
     * WHAT IT DOES, AND WHAT IT DELIBERATELY DOES NOT. The owner decided on
     * 2 November 2026: ANONYMISE, not delete. The three value columns are
     * emptied; everything that makes the row an audit record — who acted, when,
     * which table, which record, what kind of change — is kept. An audit
     * trail's worth is "who changed what, when", and that survives in full;
     * what goes is the part that is the person's own data. Deleting the row
     * would destroy the evidence that their account was changed at all, which
     * is often exactly what somebody asks an audit trail.
     *
     * It is NOT a tidy-up of a decision somebody already made: before this,
     * nothing emptied these columns for anybody.
     *
     * WHY IT IS NOT IN DEDICATED_STEP_TABLES, which is where a reader would
     * look for it first.
     *
     * ⚠️ THE FIRST VERSION OF THIS PARAGRAPH GAVE A FALSE REASON, and an
     *    independent check disproved it by measurement. It claimed that
     *    registering a table there makes fromPersonalDataCatalogue() SKIP it,
     *    so `tblAuditTrail` would lose the instruction that unlinks the actor
     *    and empties `ipAddress`. That cannot happen: this table's instruction
     *    is HAND-WRITTEN (see `$handWritten` above), and
     *    fromPersonalDataCatalogue() already skips every hand-written table
     *    through its own `$alreadyHandled` list. Registering it was tried:
     *    222 instructions before and after, the same entry, the same
     *    `nullCols`. Nothing was lost.
     *
     * The REAL reason is better, because it is both true and enforced: with
     * the table registered, `tools/gdpr-coverage-selftest.php` fails its check
     * that every table erased by a dedicated step is erased, in time, and
     * EXPORTED. This step empties three columns of a kept row; it does not
     * erase the table, and the download does not report it. So the constant
     * would be claiming something about this table that is not true.
     *
     * Either way the step is additional to the ordinary instruction rather
     * than a replacement for it, so it is called directly from the run,
     * exactly as eraseProfileImages() is while `tblUsers` keeps its own.
     *
     * 🛑 THE ORDER MATTERS, and it is #709's trap in a new place. The second
     *    half of the WHERE finds rows about the person's MEMBERSHIPS by looking
     *    their `tblUserSites` rows up — and the catalogue walk DELETES those
     *    rows. Run this after the walk and that half silently matches nothing,
     *    while the audit line still says the step ran. So it is called BEFORE
     *    the walk. The first half (`tblUsers`) does not care about order.
     *
     * WHAT IT STILL CANNOT REACH, said plainly because an overstated
     * guarantee is worse than none. Two things:
     *
     *   - A row about some OTHER record whose values happen to quote this
     *     person — an announcement whose text names them, say. Nothing on such
     *     a row says the person is in it, so only a search of the values
     *     themselves would find it, and that would also match a namesake.
     *   - A row about their DEPARTMENT, GROUP or ROLE membership.
     *     `tblUserDepts`, `tblUserGroups` and `tblUserRoles` are all audited
     *     (see Departments.php, UserGroups.php, Roles.php) and none is in the
     *     WHERE below. An independent check measured this rather than taking
     *     the word for it. It costs nothing identifying today — those payloads
     *     carry account NUMBERS and no names (#518), and the account itself is
     *     emptied by the walk — but the day a writer puts a name in one of
     *     them, #707 is back in a table this step does not cover. Tracked as
     *     #717, because nothing here would notice.
     *
     * Re-running is safe: the WHERE asks for a row that still has a value, so
     * a second run matches nothing and reports that nothing changed.
     *
     * @return string One of STEP_CHANGED, STEP_UNCHANGED or STEP_FAILED.
     */
    private static function eraseAuditTrailAboutPerson(int $requestId, int $userId): string
    {
        $db      = App::db();
        $emptied = 0;
        $problem = null;

        try {
            $emptied = self::emptyChangeHistoryAbout($db, $userId);
        } catch (\Throwable $e) {
            // Never the fault's own words: a message about a failed UPDATE can
            // quote the value it was writing over, which is the thing being
            // erased.
            $problem = 'the change history about this person could not be emptied';
        }

        return self::auditTrailAboutPersonOutcome($db, $requestId, $emptied, $problem);
    }

    /**
     * 🧾 Empty the recorded VALUES of every change-history row about one
     *    account and its memberships — the #707 rule, in ONE place.
     *
     * Asked by the erasure step above and by the account merge (#1064), which
     * empties the duplicate's own details in the same transaction and must not
     * leave copies of them here where no later erasure of the kept account can
     * reach them. Opens no transaction; throws on a database fault, so a caller
     * inside one rolls it back.
     *
     * @return int How many rows held something and are now emptied.
     */
    public static function emptyChangeHistoryAbout(\mysqli $db, int $userId): int
    {
        {
            $stmt = $db->prepare(
                'UPDATE tblAuditTrail SET oldValue = NULL, newValue = NULL, changeSet = NULL '
                . "WHERE ((tableName = 'tblUsers' AND recordID = ?) "
                . "OR (tableName = 'tblUserSites' "
                . 'AND recordID IN (SELECT userSiteID FROM tblUserSites WHERE userID = ?)) '
                // 🧩 The three other membership tables (#717). Each is audited
                //    by its own class — Departments, UserGroups and Roles —
                //    and none was reached when this step was written, which
                //    meant "every row about this person" was not true and had
                //    to be corrected in several places.
                //
                //    BE HONEST ABOUT WHAT THIS EARNS TODAY: those payloads
                //    carry account numbers and no names, a deliberate choice
                //    recorded under #518, and the account itself is emptied by
                //    the main walk. So after an erasure they already said
                //    "account 4211 was added to department 7", where 4211
                //    has no name on it any more - though it is NOT anonymous
                //    where the person's name is kept beside the same number on
                //    a pastoral, safeguarding or check-in record they made, or
                //    a kept giving record (D-113, #703). No NAME was left in
                //    these payloads themselves. What
                //    this closes is the day somebody adds a NAME to one of
                //    those payloads: #707's fault would be back in a table
                //    nothing covered, and nothing would have noticed.
                //
                //    The guard that makes this stay true is in
                //    `tools/gdpr-coverage-selftest.php`: it compares the set of
                //    membership tables anything audits against the set this
                //    step reaches, so a fourth one cannot be added silently.
                . "OR (tableName = 'tblUserDepts' "
                . 'AND recordID IN (SELECT userDeptID FROM tblUserDepts WHERE userID = ?)) '
                . "OR (tableName = 'tblUserGroups' "
                . 'AND recordID IN (SELECT userGroupID FROM tblUserGroups WHERE userID = ?)) '
                . "OR (tableName = 'tblUserRoles' "
                . 'AND recordID IN (SELECT userRoleID FROM tblUserRoles WHERE userID = ?))) '
                // Only a row that still holds something. BE HONEST ABOUT WHAT
                // THIS EARNS: it is belt-and-braces, not the thing that makes
                // the count truthful. MySQL's affected_rows already counts only
                // rows whose values really changed (the connection sets no
                // CLIENT_FOUND_ROWS), so NULL -> NULL counts 0 with or without
                // this clause — measured by an independent check, which removed
                // it and saw all 258 checks still pass. It is kept because it
                // says the intent plainly and narrows the UPDATE, not because
                // anything depends on it.
                . 'AND (oldValue IS NOT NULL OR newValue IS NOT NULL OR changeSet IS NOT NULL)'
            );
            if ($stmt === false) {
                throw new \RuntimeException((string) $db->error);
            }
            $stmt->bind_param('iiiii', $userId, $userId, $userId, $userId, $userId);
            if ($stmt->execute() === false) {
                $failure = new \RuntimeException((string) $stmt->error);
                $stmt->close();
                throw $failure;
            }
            $emptied = (int) $stmt->affected_rows;
            $stmt->close();

            return $emptied;
        }
    }

    /**
     * 📬 Remove this person's contact from every Mailercloud list it was sent
     * to (see Mailercloud). THROWS when a removal fails, so the request is put
     * back and run again.
     *
     * @param list<int> $userIds This account and every account merged into it.
     * @return string STEP_CHANGED or STEP_UNCHANGED.
     */
    private static function eraseMailercloudContacts(\mysqli $db, int $requestId, array $userIds): string
    {
        try {
            foreach (['SecretSettings', 'SafeFetch', 'Mailercloud'] as $needed) {
                if (class_exists(__NAMESPACE__ . '\\' . $needed) === false) {
                    require_once __DIR__ . DIRECTORY_SEPARATOR . $needed . '.php';
                }
            }
            $removed = Mailercloud::removeNowForErasure($db, $userIds);
        } catch (\Throwable $e) {
            throw new \RuntimeException('the Mailercloud list contact held for this person could not be removed');
        }
        self::logAudit(
            $db,
            $requestId,
            $removed > 0 ? 'delete' : 'none',
            'tblMailercloudMember',
            $removed > 0 ? $removed . ' rows' : null,
            'Mailercloud list contacts for this person (their address, sent to an organisation\'s Mailercloud list for the newsletter): '
            . ($removed > 0 ? $removed . ' removed from Mailercloud' : 'none held')
        );

        return $removed > 0 ? self::STEP_CHANGED : self::STEP_UNCHANGED;
    }

    /**
     * 🗺️ Delete the remembered map positions whose address matches an address
     * held for this person (#1067, D-209) — their directory address, a Gift
     * Aid declaration's address, and the address of any small group meeting
     * place they are the named host of — for this account and for every
     * account merged into it (D-199).
     *
     * Nothing on a remembered position says whose it is, so the rows are found
     * by rebuilding every key the held addresses could have been filed under
     * (`Geocoder::rememberedKeysFor()`, the ONE place keys are made) and
     * deleting those (`Geocoder::forgetRemembered()`).
     *
     * A SHARED ADDRESS (a household, a church hall) IS DELETED TOO, home and
     * public kind alike. A remembered position is a memo the whole
     * installation shares and nobody owns: the other person's own address and
     * their own stored map position are not touched, and the next look-up of
     * that address asks the map service again. D-209 says "any remembered
     * position whose address matches"; do not "fix" this into a sharing check.
     *
     * DELIBERATELY NOT SOURCES: `tblGivingKeptDonors` (a copy made by this
     * same erasure from the declaration or the account, so its text is already
     * a candidate); `tblSalvationCards.address` and
     * `tblEvents.locationAddress` (nothing records whose address it is);
     * venues, the organisation's address, resources and asset locations
     * (places, not people); a small group place the person only ENTERED
     * (`placeEnteredByID` is the named host's home, not theirs); an address
     * the person held before and changed, or typed and looked up without
     * saving (nothing records it — the keeping period removes it). A look-up
     * limited to a country code the portal does not list is not reached
     * either (see Geocoder::rememberedKeysFor()).
     *
     * ⚠️ IT THROWS, with fixed words, when a read or the delete fails — see
     * the comment at its call in execute() for why. Never the database's own
     * words: a key is a fingerprint of a home. The audit line names no address
     * and no key (`tblErasureAudit` is sealed and never erased, #510 rule 7d).
     *
     * @param list<int> $userIds This account and every account merged into it.
     *
     * @return string STEP_CHANGED or STEP_UNCHANGED.
     */
    private static function eraseRememberedMapPositions(\mysqli $db, int $requestId, array $userIds): string
    {
        try {
            // The portal's own loader finds these classes; two self-tests load
            // the eraser by hand without it (the house pattern, see
            // `ActivityLogRetention::needSettingLimit()`), so each is asked for
            // first and read from this folder only when it is not there.
            foreach (['AddressFingerprint', 'SecretSettings', 'Countries', 'GeoLocation', 'Geocoder'] as $needed) {
                if (class_exists(__NAMESPACE__ . '\\' . $needed) === false) {
                    require_once __DIR__ . DIRECTORY_SEPARATOR . $needed . '.php';
                }
            }
            $keys         = [];
            $homeKeysMade = AddressFingerprint::hasInstallationKey();
            foreach (self::rememberedMapAddressesOf($db, $userIds) as $address => $countries) {
                $made = Geocoder::rememberedKeysFor((string) $address, $countries);
                foreach ($made['keys'] as $key) {
                    $keys[$key] = true;
                }
                $homeKeysMade = $made['homeKeysMade'];
            }
            $gone     = Geocoder::forgetRemembered($db, array_map('strval', array_keys($keys)));
            $oldLost  = Geocoder::replacedKeyLost($db);
        } catch (\Throwable $e) {
            throw new \RuntimeException('the remembered map positions held for this person could not be deleted');
        }

        $words = 'Remembered map positions whose address matches an address held for this person (their directory '
            . 'address, a Gift Aid declaration, a small group meeting place they are the named host of): '
            . ($gone > 0 ? $gone . ' deleted' : 'none found');
        if ($homeKeysMade === false) {
            $words .= '. Positions remembered for a home could not be looked for, because the installation\'s secret '
                . 'key could not be read; any such position is removed when unused for the keeping period';
        }
        if ($oldLost === true) {
            // "IF any": a key change made on the portal empties the home rows
            // itself, so there is usually nothing under the old key.
            $words .= '. The installation\'s secret key has been replaced: if any position was remembered for a home '
                . 'under an old key that is no longer held, it could not be looked for, and it is removed when unused '
                . 'for the keeping period';
        }
        self::logAudit($db, $requestId, $gone > 0 ? 'delete' : 'none', 'tblGeocodeCache', $gone > 0 ? $gone . ' rows' : null, $words);

        return $gone > 0 ? self::STEP_CHANGED : self::STEP_UNCHANGED;
    }

    /**
     * 🖼️ Delete the private original of every noticeboard picture these accounts uploaded (D-282).
     *
     * A cleaned picture is what the board serves; the original is kept privately
     * (`ImageClean::originalPathFor()`) and still carries hidden details such as
     * where the photo was taken, often somebody's home. When the uploader is
     * erased those originals go; the cleaned poster stays (it is the
     * organisation's notice). Another person's original is never touched: the
     * rows are found by the uploader's account number alone. A missing file is
     * the ordinary case (a picture stored as sent has no original).
     *
     * ⚠️ IT THROWS, with fixed words, when a read or a delete fails: a failed step
     * lets the walk empty `createdByID`, a later run could no longer find the
     * files, and the request would close as completed with an original on disk.
     * The audit line names no file.
     *
     * @param list<int> $userIds This account and every account merged into it.
     *
     * @return string STEP_CHANGED or STEP_UNCHANGED.
     */
    private static function eraseNoticeboardOriginals(\mysqli $db, int $requestId, array $userIds): string
    {
        $gone = 0;
        try {
            if (class_exists(__NAMESPACE__ . '\\ImageClean') === false) {
                require_once __DIR__ . DIRECTORY_SEPARATOR . 'ImageClean.php';
            }
            $userIds = array_values(array_unique(array_map('intval', $userIds)));
            $marks   = implode(', ', array_fill(0, count($userIds), '?'));
            $stmt    = $db->prepare('SELECT `storedName` FROM `tblNoticeboardUploads` WHERE `createdByID` IN (' . $marks . ')');
            if ($stmt === false) {
                throw new \RuntimeException('read');
            }
            $stmt->bind_param(str_repeat('i', count($userIds)), ...$userIds);
            $stmt->execute();
            $names = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();
            foreach ($names as $n) {
                $original = ImageClean::originalPathFor((string) $n['storedName']);
                if (is_file($original) === true) {
                    if (@unlink($original) === false) {
                        throw new \RuntimeException('unlink');
                    }
                    $gone++;
                }
            }
        } catch (\Throwable $e) {
            throw new \RuntimeException('the private originals of this person\'s noticeboard pictures could not all be deleted');
        }
        self::logAudit(
            $db,
            $requestId,
            $gone > 0 ? 'delete' : 'none',
            'NoticeboardPictureOriginals',
            $gone > 0 ? $gone . ' file(s)' : null,
            'The private originals (which may hold where a photo was taken) of noticeboard pictures this person uploaded: '
            . ($gone > 0 ? $gone . ' deleted' : 'none found') . '. The cleaned pictures on the board stay.'
        );

        return $gone > 0 ? self::STEP_CHANGED : self::STEP_UNCHANGED;
    }

    /**
     * 💡 Delete the noticeboard suggestions of these accounts that nobody has approved, with their files (#1257 B4).
     * THROWS (fixed words) on a failure; the audit line names no title and no file.
     *
     * @param list<int> $userIds
     * @return string STEP_CHANGED or STEP_UNCHANGED.
     */
    private static function eraseNoticeboardSuggestions(\mysqli $db, int $requestId, array $userIds): string
    {
        // Loaded by hand as eraseNoticeboardOriginals() does: the self-test of this class has no autoloader.
        foreach (['ImageClean', 'NoticeboardSuggestions'] as $needed) {
            if (class_exists(__NAMESPACE__ . '\\' . $needed) === false) {
                require_once __DIR__ . DIRECTORY_SEPARATOR . $needed . '.php';
            }
        }
        $gone = NoticeboardSuggestions::eraseUnfinishedOf($db, $userIds);
        self::logAudit(
            $db,
            $requestId,
            $gone > 0 ? 'delete' : 'none',
            'NoticeboardSuggestions',
            $gone > 0 ? $gone . ' row(s)' : null,
            'Noticeboard notices this person suggested that no manager had approved yet, with their pictures: ' . ($gone > 0 ? $gone . ' deleted' : 'none found')
            . '. Approved notices stay, with the person detached.'
        );

        return $gone > 0 ? self::STEP_CHANGED : self::STEP_UNCHANGED;
    }

    /**
     * 📍 The address texts held for these accounts that an address look-up may
     * have been made from, in every form the look-up pages build them (#1067).
     * Reads only; THROWS on a failed read.
     *
     * - `tblUsers.displayAddress`: the directory's "Look up coordinates"
     *   button sends the box's text with LF line breaks, trimmed and cut at
     *   500 characters; the stored copy has CR LF. Both the stored text and
     *   the browser's form (CR LF folded, trimmed, cut) are returned, because
     *   the cut falls in a different place on the two. (Geocoder folds the
     *   spacing in the key, so the line breaks themselves no longer matter.)
     * - `tblSmallGroups` and `tblSmallGroupPlaces` where the person is the
     *   named HOST: the parts joined the way `GeoLocation::formatAddress()`
     *   does, which both the save page and the "Look up" button use.
     * - `tblGiftAidDeclaration` where the person is the donor: the address
     *   with its postcode, and the address alone.
     *
     * Each text comes with the country codes stored beside it (#1124): a small
     * group or meeting place keeps the country its look-up was limited to,
     * which need not be in the portal's own list. The other sources keep none.
     *
     * @param list<int> $userIds
     * @return array<string, list<string>> Text (once, never empty) to country codes.
     */
    private static function rememberedMapAddressesOf(\mysqli $db, array $userIds): array
    {
        $userIds = array_values(array_unique(array_map('intval', $userIds)));
        if ($userIds === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($userIds), '?'));
        $types = str_repeat('i', count($userIds));
        $read  = static function (string $sql) use ($db, $marks, $types, $userIds): array {
            $stmt = $db->prepare(str_replace('{IDS}', $marks, $sql));
            if ($stmt === false) {
                throw new \RuntimeException('the held addresses could not be read');
            }
            $stmt->bind_param($types, ...$userIds);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
            $stmt->close();

            return $rows;
        };

        $found = [];
        $add   = static function (?string $text, ?string $country = null) use (&$found): void {
            $text = trim((string) $text);
            if ($text === '') {
                return;
            }
            $found[$text] ??= [];
            $country = trim((string) $country);
            if ($country !== '' && in_array($country, $found[$text], true) === false) {
                $found[$text][] = $country;
            }
        };

        foreach ($read('SELECT `displayAddress` AS `a` FROM `tblUsers` WHERE `userID` IN ({IDS})') as $row) {
            $stored = trim((string) $row['a']);
            $add($stored);
            $add(mb_substr(trim(str_replace("\r\n", "\n", $stored)), 0, 500));
        }
        foreach (['tblSmallGroups', 'tblSmallGroupPlaces'] as $table) {
            foreach ($read(
                'SELECT `addressLine1`, `addressLine2`, `city`, `region`, `postcode`, `countryCode` FROM `' . $table . '` WHERE `hostUserID` IN ({IDS})'
            ) as $row) {
                $add(GeoLocation::formatAddress([
                    'line1'    => trim((string) $row['addressLine1']),
                    'line2'    => trim((string) $row['addressLine2']),
                    'city'     => trim((string) $row['city']),
                    'region'   => trim((string) $row['region']),
                    'postcode' => trim((string) $row['postcode']),
                ]), (string) ($row['countryCode'] ?? ''));
            }
        }
        foreach ($read('SELECT `address`, `postcode` FROM `tblGiftAidDeclaration` WHERE `donorID` IN ({IDS})') as $row) {
            $add((string) $row['address']);
            $add(GeoLocation::formatAddress(['line1' => trim((string) $row['address']), 'postcode' => trim((string) $row['postcode'])]));
        }

        return $found;
    }

    /** The audit line and step answer for eraseAuditTrailAboutPerson(). */
    private static function auditTrailAboutPersonOutcome(\mysqli $db, int $requestId, int $emptied, ?string $problem): string
    {
        if ($problem !== null) {
            self::logAudit($db, $requestId, 'failed', 'tblAuditTrail', null, $problem . '. The rows are '
                . 'unchanged, so running the request again will find them.');

            return self::STEP_FAILED;
        }
        if ($emptied === 0) {
            self::logAudit($db, $requestId, 'none', 'tblAuditTrail', null, 'the change history holds no '
                . 'recorded value about this person\'s account or any of their memberships');

            return self::STEP_UNCHANGED;
        }
        self::logAudit(
            $db,
            $requestId,
            'anonymise',
            'tblAuditTrail',
            (string) $emptied . ' row(s)',
            'the change history: ' . $emptied . ' row(s) about this person\'s account or memberships had their '
            . 'before-and-after values emptied. Who made each change, when, and which record it was remain, '
            . 'so the trail still shows that the account was changed'
        );

        return self::STEP_CHANGED;
    }

    /**
     * 🧪 Delete the Demo Data page's list entries that point at this person
     *    (#498).
     *
     * tblDemoDataRegister is the Demo Data page's list of the rows it created
     * (web/_apps/admin/maintenance/demo-data.php). An entry is a table name and
     * a row number, with no name or text. But an entry naming this person's
     * own account (tblUsers) or one of their memberships (tblUserSites) still
     * points straight at them: a made-up demo person can be edited into a
     * real one and kept. A number that identifies somebody is personal data
     * even with nothing beside it, so those entries are deleted.
     *
     * WHY THIS IS NOT A catalogue() ENTRY. The generic instructions match ONE
     * column against the person's number. Here the number is in rowID, and it
     * only means "this person" together with tableName. Matching rowID alone
     * would also delete the entry for, say, announcement number 7 whenever
     * person number 7 is erased. That would delete nothing real, but it would
     * quietly take a demo announcement off the list, so Wipe would never
     * remove it and nothing would show it was still there.
     *
     * WHY IT RUNS BEFORE THE CATALOGUE. Membership entries are found through
     * the person's rows in tblUserSites, and the catalogue deletes those rows.
     *
     * Deleting an entry is always the safe direction for the Demo Data page:
     * Wipe never deletes a row that is not on the list. The account row itself
     * is kept and emptied by the catalogue's last step, as for anybody.
     *
     * What it does NOT touch: entries for announcements. An announcement is
     * the organisation's content, not information about its author (the
     * catalogue unlinks the author and keeps the announcement).
     *
     * The matching export is the 'demoDataRegister' block in
     * web/_apps/auth/account/data-export.php.
     *
     * WHY A FAILURE STOPS THE WHOLE ERASURE. The first version of this step
     * wrote a failure to the audit trail and let the erasure carry on. Codex
     * found (14 September 2026) that this turned a passing problem, such as a
     * lock held for a moment, into a permanent one. The membership entries are
     * found through the person's tblUserSites rows, and the catalogue deletes
     * those rows a moment later. After a failed attempt the entries were still
     * on the list, but nothing linked the person to them any more, so running
     * the erasure again could never find them.
     * Now any failure is written to the audit trail, the request is put back
     * from 'processing' to 'pending_review' (the only state the erasure page,
     * web/_apps/admin/erasure/process.php, will run a request from), and an
     * exception is thrown. This is the first thing execute() erases, so
     * nothing has been erased at that point, and running the request again
     * starts from exactly the same position and finds every entry.
     *
     * ROUND 5 (15 September 2026, Codex). That first fix still had a gap: the
     * DELETE and the audit line that recorded it were two separate statements,
     * neither inside a transaction with the other. If the audit write itself
     * failed - for example a lock wait timeout on tblErasureAudit, which this
     * table's own chained-hash design means every request writes to in order -
     * the DELETE had already happened, but nothing said so, and the request
     * still had to be put back to pending_review for the reset to help at all.
     * A retry then found the entries already gone and deleted nothing, so the
     * audit trail permanently lacked a deletion that genuinely occurred - not
     * a false negative that self-heals on retry, but a hole that stays.
     * The fix: the DELETE and its 'delete' audit line are now ONE transaction.
     * Either both happen (committed together) or neither does (rolled back
     * together), so the audit trail can never end up missing a deletion that
     * really happened, and a retry after any failure finds every entry again,
     * exactly as before this row of work.
     *
     * WHAT WAS TRIED AND REJECTED FOR ROUND 5:
     *   - The brief's literal wording ("report that those entries were already
     *     removed" after a successful delete whose audit write then failed).
     *     Rejected because, with the delete and its audit line as one
     *     transaction, a failed audit write UNDOES the delete - so "nothing was
     *     erased" is what actually happened, and is the honest thing to report.
     *     The only genuinely unknown case is a failure during COMMIT itself,
     *     which is reported as unconfirmed rather than either "erased" or
     *     "not erased" (see "What this cannot do" below).
     *   - Swallowing an audit-write failure and carrying on regardless.
     *     Rejected because the catalogue's own processEntry() calls to
     *     logAudit() are not guarded either, so the very next one would meet
     *     the same lock and fail the same way, leaving the request stuck with
     *     only part of the person erased and no way to tell how much.
     *   - Catching the exception in web/_apps/admin/erasure/process.php
     *     instead. Rejected: that is outside this change, and would not make
     *     the delete and its audit line succeed or fail together, which is the
     *     actual fault being fixed.
     *   - Retrying the audit write in a loop before giving up. Rejected: each
     *     attempt can wait the database's full lock-wait limit (50 seconds by
     *     default), which only makes the request sit at 'processing' for
     *     longer before the reset that is meant to free it.
     *   - Writing a 'failed' audit line and THEN putting the request back, even
     *     when the audit trail itself is what failed. Measured (round 5
     *     testing, lock-wait limit set to 3 seconds for the test): this order
     *     took roughly 6 seconds before the reset, because it waited out one
     *     lock-wait timeout on the real audit line and then a second one on
     *     the 'failed' line, which fails the same way for the same reason.
     *     Skipping the second attempt and going straight to the reset measured
     *     about 3 seconds, with the same safe result (nothing erased, request
     *     back at pending_review). Every extra second spent at 'processing' is
     *     a second in which a web server or hosting time limit can kill this
     *     PHP process before the reset runs at all, which is the exact fault
     *     being fixed - so a 'failed' line is written for every OTHER kind of
     *     failure (starting the transaction, the DELETE itself, saving), but
     *     not when the audit trail is what failed.
     *
     * The one failure that does NOT stop it is MySQL error 1146, "table does
     * not exist", and ONLY when it comes from the DELETE itself. A database
     * not yet upgraded to migration 194 has no list, so the list holds nothing
     * about anybody; that is recorded as 'skip' with 'table-missing', the same
     * words processEntry() uses, and the erasure carries on. If the SKIP line
     * itself cannot be written (the audit table has the same problem it always
     * might), that stops the step like any other audit-write failure above -
     * error 1146 from a query that is not the DELETE is not "the list does not
     * exist", it is "the audit trail does not exist", which is a different and
     * much more serious problem and must not be waved through as harmless.
     *
     * What this cannot do:
     *   - If putting the request back fails too (for example the connection
     *     has gone), the request stays at 'processing' and has to be set back
     *     by hand. The exception's message now says plainly which of the two
     *     happened, rather than always claiming the reset worked; the earlier
     *     version of this code said the request was back at pending review
     *     even on the runs where the reset itself had failed.
     *   - A failure during COMMIT leaves it genuinely unknown whether the
     *     DELETE was saved or not. The thrown message says so, and says that
     *     running the request again will delete whatever, if anything,
     *     remains - which is safe either way, because a second DELETE against
     *     rows that are already gone simply affects nothing.
     *   - begin_transaction() silently commits any transaction a caller
     *     already had open on this connection. The only caller of this method,
     *     execute(), calls it first, before opening any transaction of its
     *     own, so this never discards work belonging to something else.
     *   - While the audit write is waiting on a lock, the tblDemoDataRegister
     *     rows being deleted, and the person's tblUserSites rows the DELETE's
     *     subquery reads, stay locked for up to the database's lock-wait
     *     limit (50 seconds by default) before this method gives up.
     *   - After a failure while writing to the audit trail specifically
     *     (rather than to the request row), no 'failed' audit line is written
     *     at all, for the timing reason explained above. The reason for the
     *     stop is still in the PHP error log, and in the thrown exception's
     *     message, which the portal records in tblErrors.
     *
     * @param int $requestId The erasure request, for the audit trail.
     * @param int $userId    The person being erased.
     *
     * @return int List entries deleted. 0 when there were none, or when the
     *   table does not exist yet (written to the audit trail as a skip).
     *
     * @throws \RuntimeException On any other failure, after recording it where
     *   the audit trail itself still works, and attempting to put the request
     *   back to 'pending_review' - the exception message says whether that
     *   attempt succeeded.
     */
    private static function eraseDemoDataRegisterEntries(int $requestId, int $userId): int
    {
        $db = App::db();

        // Which part was running when something failed. It decides three
        // things below: whether MySQL error 1146 means "the list does not
        // exist yet" (only when it comes from the DELETE itself - the same
        // error from the audit write means "the AUDIT TRAIL does not exist",
        // a much more serious problem, and must not be waved through as
        // harmless); what the thrown message says was lost; and whether a
        // 'failed' audit line is even attempted (see "WHAT WAS TRIED AND
        // REJECTED FOR ROUND 5" in this method's docblock for why not, when
        // the audit trail itself is what failed).
        $stage        = 'start';
        $deleted      = 0;
        $tableMissing = false;
        // A SEPARATE flag from "$problem is empty", not "$problem === ''",
        // because an exception with an empty message (unlikely, but not
        // impossible) would otherwise look exactly like success below.
        $failed  = false;
        $problem = '';

        try {
            if ($db->begin_transaction() === false) {
                // Only reached if the driver is not set to throw (it is, see
                // bootstrap.php's mysqli_report(MYSQLI_REPORT_STRICT), but
                // this method already guards every other non-throwing case,
                // so it stays consistent rather than assuming that config).
                throw new \RuntimeException('a transaction could not be started: ' . $db->error);
            }
            try {
                $stage = 'delete';
                $stmt  = $db->prepare(
                    "DELETE FROM tblDemoDataRegister WHERE (tableName = 'tblUsers' AND rowID = ?) "
                    . "OR (tableName = 'tblUserSites' AND rowID IN (SELECT userSiteID FROM tblUserSites WHERE userID = ?))"
                );
                if ($stmt === false) {
                    throw new \mysqli_sql_exception((string) $db->error, (int) $db->errno);
                }
                $stmt->bind_param('ii', $userId, $userId);
                if ($stmt->execute() === false) {
                    $failure = new \mysqli_sql_exception((string) $stmt->error, (int) $stmt->errno);
                    $stmt->close();
                    throw $failure;
                }
                $deleted = (int) $stmt->affected_rows;
                $stmt->close();

                // The DELETE and its audit line are now ONE transaction (round
                // 5 of #498) - see this method's docblock for why. Only write
                // the line when something was actually deleted; an empty
                // delete needs no audit entry, same as before this change.
                if ($deleted > 0) {
                    $stage = 'audit';
                    self::logAudit(
                        $db,
                        $requestId,
                        'delete',
                        'tblDemoDataRegister',
                        (string) $deleted . ' rows',
                        'Demo Data list entries pointing at this person\'s account or memberships deleted; entries for announcements kept'
                    );
                }

                $stage = 'commit';
                if ($db->commit() === false) {
                    throw new \RuntimeException('the deletion could not be saved: ' . $db->error);
                }
                $stage = 'done';
            } catch (\Throwable $inner) {
                // Undo FIRST, before anything below (the 'failed' audit line,
                // the reset) runs - those must survive outside this
                // transaction, or they would be thrown away by the rollback
                // along with everything else.
                try {
                    $db->rollback();
                } catch (\Throwable $rollbackProblem) {
                    error_log('[WebMS-Intra] GdprEraser: rollback failed for erasure #' . $requestId . ': ' . $rollbackProblem->getMessage());
                }
                throw $inner;
            }
        } catch (\mysqli_sql_exception $e) {
            if ($stage === 'delete' && (int) $e->getCode() === 1146) {
                $tableMissing = true;
            } else {
                $failed  = true;
                $problem = 'Error ' . (int) $e->getCode() . ': ' . $e->getMessage();
            }
        } catch (\Throwable $e) {
            $failed  = true;
            $problem = get_class($e) . ': ' . $e->getMessage();
        }

        if ($tableMissing === true) {
            // A database not yet upgraded to migration 194 has no list at
            // all, so there is nothing about anybody to delete. Recorded the
            // same way processEntry() records a genuinely missing table.
            try {
                self::logAudit($db, $requestId, 'skip', 'tblDemoDataRegister', null, 'table-missing');
                return 0;
            } catch (\Throwable $e) {
                // Writing even the SKIP line failed - the audit trail itself
                // has a problem, which is not "table-missing" any more, so
                // fall through to the same stopped-and-reset handling as any
                // other failure below.
                $stage   = 'skip-audit';
                $failed  = true;
                $problem = ($e instanceof \mysqli_sql_exception ? 'Error ' . (int) $e->getCode() . ': ' : get_class($e) . ': ') . $e->getMessage();
            }
        }

        if ($failed === false) {
            return $deleted;
        }

        $where = [
            'start'      => 'before the Demo Data list entries could be deleted',
            'delete'     => 'while deleting the Demo Data list entries',
            'audit'      => 'while recording the deletion of the Demo Data list entries in the audit trail',
            'commit'     => 'while saving the deletion of the Demo Data list entries',
            'skip-audit' => 'while recording in the audit trail that the Demo Data list does not exist yet',
        ][$stage] ?? 'at an unexpected point';
        $outcome = $stage === 'commit'
            // Only COMMIT leaves it genuinely unconfirmed: everything up to
            // and including the audit write succeeded, but whether the
            // database actually saved it is unknown. Every other stage
            // rolled back cleanly, so "nothing was erased" is simply true.
            ? 'it could not be confirmed whether the Demo Data list entries were deleted; running the request again deletes any that remain'
            : 'nothing was erased';

        // Record the stop, UNLESS the audit trail itself is what failed: a
        // second write to the same table would very likely fail the same
        // way, and waiting for it (up to the database's lock-wait limit, 50
        // seconds by default) only delays the reset below, which is the part
        // that actually has to happen. Measured in round 5 testing: writing
        // the 'failed' line first, then resetting, took about 6 seconds with
        // a 3-second lock-wait limit (two timeouts back to back); skipping
        // straight to the reset took about 3 seconds for the same safe
        // result. See "WHAT WAS TRIED AND REJECTED FOR ROUND 5" above.
        if ($stage === 'audit' || $stage === 'skip-audit') {
            error_log('[WebMS-Intra] GdprEraser: erasure #' . $requestId . ' stopped ' . $where . ' (' . $problem . '); no failure line was written, because the audit trail is what failed');
        } else {
            try {
                self::logAudit(
                    $db,
                    $requestId,
                    'failed',
                    'tblDemoDataRegister',
                    null,
                    mb_substr('Erasure stopped ' . $where . ': ' . $outcome . '; putting the request back to pending_review. ' . $problem, 0, 250)
                );
            } catch (\Throwable $auditProblem) {
                error_log('[WebMS-Intra] GdprEraser: could not record the stopped erasure #' . $requestId . ': ' . $auditProblem->getMessage());
            }
        }

        // Put the request back so it can be run again - and say HONESTLY in
        // the thrown message whether that actually worked, rather than
        // always claiming it did (the fault this exact line fixes: the
        // earlier version of this code reported "back at pending review"
        // even on the runs where this UPDATE itself had failed).
        $putBack = false;
        try {
            $reset = $db->prepare("UPDATE tblErasureRequest SET status = 'pending_review' WHERE requestID = ? AND status = 'processing'");
            if ($reset !== false) {
                $reset->bind_param('i', $requestId);
                $reset->execute();
                $putBack = ((int) $reset->affected_rows === 1);
                $reset->close();
            }
        } catch (\Throwable $resetProblem) {
            error_log('[WebMS-Intra] GdprEraser: could not put erasure #' . $requestId . ' back to pending_review: ' . $resetProblem->getMessage());
        }

        throw new \RuntimeException(
            'Erasure request #' . $requestId . ' stopped ' . $where . ', so ' . $outcome . ' (' . $problem . '). '
            . ($putBack === true
                ? 'The request is back at pending review, so it can be run again.'
                : 'The request could NOT be put back to pending review, so it has to be set back by hand before it can be run again.')
        );
    }

    /**
     * ✍️ Add one line to a request's audit trail, chained to the line before.
     *
     * THROWS if the line cannot be written. It used to do nothing at all when
     * its statement could not be prepared, so an erasure could carry on with
     * no record being kept and nobody the wiser. Callers do not catch this:
     * execute() does, once, and stops the run.
     *
     * @throws \RuntimeException|\mysqli_sql_exception When the trail cannot be
     *   read or written.
     */
    private static function logAudit(\mysqli $db, int $requestId, string $action, string $table, ?string $recordKey, string $details): void
    {
        // Read the tail hash to chain on.
        $prev = '';
        $stmt = $db->prepare('SELECT chainHash FROM tblErasureAudit WHERE requestID = ? ORDER BY auditID DESC LIMIT 1');
        if ($stmt === false) {
            throw new \RuntimeException('the erasure audit trail could not be read: ' . $db->error);
        }
        $stmt->bind_param('i', $requestId);
        $stmt->execute();
        $stmt->bind_result($prev);
        $stmt->fetch();
        $stmt->close();

        $hash = self::hashRow($prev ?? '', $action, $table, $recordKey ?? '', $details);
        $ins = $db->prepare('INSERT INTO tblErasureAudit (requestID, action, tableName, recordKey, details, chainHash) VALUES (?, ?, ?, ?, ?, ?)');
        if ($ins === false) {
            throw new \RuntimeException('the erasure audit trail could not be written: ' . $db->error);
        }
        $ins->bind_param('isssss', $requestId, $action, $table, $recordKey, $details, $hash);
        if ($ins->execute() === false) {
            $problem = (string) $ins->error;
            $ins->close();
            throw new \RuntimeException('the erasure audit trail could not be written: ' . $problem);
        }
        $ins->close();
    }

    /**
     * Per-row hash function. Pipe-delimited so collisions across fields
     * are not possible without an actual collision in SHA-256.
     */
    private static function hashRow(string $prev, string $action, string $table, string $recordKey, string $details): string
    {
        return hash('sha256', $prev . '|' . $action . '|' . $table . '|' . $recordKey . '|' . $details);
    }
}
